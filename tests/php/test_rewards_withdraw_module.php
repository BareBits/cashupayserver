<?php
/**
 * Rewards withdrawals + mint reserve (includes/rewards_withdraw.php), the
 * parts that need no payout:
 *
 *   0. Schema: the new stores / rewards_accounts columns and the
 *      rewards_withdrawals table exist on a fresh install.
 *   1. Settings: defaults; parseWithdrawMin (whole sats on a sat store, two
 *      decimals on a fiat one, blank = none, refusals); parseReserveSats;
 *      setWithdrawSettings refuses while rewards are off; assertStoreCanEnable
 *      throws the mint exception for a store without a mint.
 *   2. The reserve is TIED to the switch: reserveSats() is 0 while
 *      withdrawals are off, the stored figure while they are on and the store
 *      has a mint; reserveMintUnits converts for a fiat mint and throws
 *      without a rate.
 *   3. Liquidity math: feeBufferSats, maxPayoutSats.
 *   4. Destinations: Lightning address, BOLT11 (amount / amountless),
 *      `lightning:` prefix, LUD-01 bech32 LNURL (the spec vector), CLINK
 *      noffer, garbage.
 *   5. Ledger: debitWithdrawal guards the balance and bumps withdrawn_micro;
 *      several withdrawals per account (no invoice key); refundWithdrawal is
 *      idempotent per withdrawal id; storeTotals / formatAccountForApi carry
 *      the withdrawn figure.
 *   6. Availability on a paid invoice: off → null; no account → null; a
 *      device that never paid under the account → deviceBlocked with the
 *      figures zeroed; the offered maximum is min(balance, mint balance −
 *      fee buffer); the minimum gates the button; a fiat rewards currency
 *      prices through the stub provider and a missing rate hides the offer;
 *      accountOffer() with the minimum ignored (the operator's payout).
 *   7. Reserve fill decision: shortfall ≥ invoice → fill; smaller shortfall
 *      or withdrawals off → no fill; frontMintStep moves the mint first.
 *   8. Auto-cashout sweep: the reserve stays in the mint (the LNURL callback
 *      asks for balance − reserve − fee buffer), a reserve at or above the
 *      balance means no attempt, a fiat mint without a rate is skipped with
 *      'reserve_rate'.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require __DIR__ . '/mock_lnurl_host.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_withdraw.php';
require_once dirname(__DIR__, 2) . '/app/includes/lightning_address.php';
require_once dirname(__DIR__, 2) . '/app/includes/store_ln_addresses.php';
require_once dirname(__DIR__, 2) . '/app/includes/rates.php';

use Cashu\Proof;
use Cashu\WalletStorage;

final class StubPriceProvider implements PriceProvider {
    public static array $prices = ['USD' => 100000.0];
    public function getName(): string { return 'stub'; }
    public function getBtcPrice(string $currency): ?float { return self::$prices[strtoupper($currency)] ?? null; }
}
ExchangeRates::$testProviders = ['stub' => new StubPriceProvider()];

function has_col(string $table, string $col): bool {
    $r = Database::fetchOne("SELECT COUNT(*) AS n FROM pragma_table_info('{$table}') WHERE name = ?", [$col]);
    return (int)($r['n'] ?? 0) > 0;
}
function has_table(string $t): bool {
    return Database::fetchOne("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]) !== null;
}
function expect_invalid(callable $fn, string $what, string $class = InvalidArgumentException::class): void {
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        fail("$what: expected $class, got " . get_class($e) . ': ' . $e->getMessage());
    }
    fail("$what: expected $class");
}
/** Give a store a local (offline) spendable balance the wallet reads back. */
function seed_balance(string $mintUrl, int $amount, string $unit = 'sat'): void {
    $storage = new WalletStorage(Database::getDbPath(), $mintUrl, $unit);
    $storage->storeProofs([
        new Proof('00ad268c4d1f5826', $amount, bin2hex(random_bytes(16)), '02' . str_repeat('00', 32)),
    ]);
}
function store_row(string $id): array { return Database::fetchOne("SELECT * FROM stores WHERE id = ?", [$id]); }
/** A real rate outage: no provider answer AND no cached / last-good rate. */
function rate_outage(bool $on): void {
    StubPriceProvider::$prices = $on ? [] : ['USD' => 100000.0];
    if ($on) {
        Config::set('rate_usd', null);
        Config::set('rate_lastgood_usd', null);
    }
}
function settled_invoice(string $id, string $storeId, ?string $accountId, string $amount, string $currency, array $extra = []): array {
    $now = time();
    Database::insert('invoices', [
        'id' => $id, 'store_id' => $storeId, 'currency' => $currency, 'amount' => $amount, 'amount_sats' => 1000,
        'payment_rail' => 'mint', 'settled_rail' => 'mint', 'status' => 'Settled', 'paid_at' => $now - 30,
        'created_at' => $now - 600, 'expiration_time' => $now + 3000, 'exchange_rate' => 100000.0,
        'rewards_account_id' => $accountId, 'rewards_claimed_at' => $accountId !== null ? $now - 30 : null,
    ] + $extra);
    return Database::fetchOne("SELECT * FROM invoices WHERE id = ?", [$id]);
}

// ---------- 0. schema ----------
foreach (['rewards_withdraw_enabled', 'rewards_withdraw_min_micro', 'rewards_reserve_sats'] as $c) {
    assert_true(has_col('stores', $c), "stores.$c exists");
}
assert_true(has_col('rewards_accounts', 'withdrawn_micro'), 'rewards_accounts.withdrawn_micro exists');
assert_true(has_table('rewards_withdrawals'), 'rewards_withdrawals table exists');

// ---------- 1. settings ----------
make_store('s_sat', 'https://mint-sat.invalid');
make_store('s_usd', 'https://mint-usd.invalid');
Database::update('stores', ['default_currency' => 'USD', 'price_provider_primary' => 'stub', 'price_provider_secondary' => 'stub'], 'id = ?', ['s_usd']);
make_store('s_nomint', null);

assert_eq(['enabled' => false, 'minMicro' => 0, 'reserveSats' => 0], Rewards::withdrawSettingsFromRow(store_row('s_sat')), 'defaults: off, no minimum, no reserve');
assert_eq(['enabled' => false, 'minMicro' => 0, 'reserveSats' => 0], Rewards::withdrawSettingsFromRow(null), 'null row reads as off');

assert_eq(0, Rewards::parseWithdrawMin('', 'sat'), 'blank minimum = none');
assert_eq(0, Rewards::parseWithdrawMin(' 0 ', 'USD'), '0 = none');
assert_eq(250 * Rewards::MICRO, Rewards::parseWithdrawMin('250', 'sat'), 'whole sats');
assert_eq(1500000, Rewards::parseWithdrawMin('1.50', 'USD'), 'two decimals on a fiat store');
assert_eq(2000000, Rewards::parseWithdrawMin('2', 'usd'), 'whole fiat units');
expect_invalid(fn() => Rewards::parseWithdrawMin('12.5', 'sat'), 'fractional sats refused');
expect_invalid(fn() => Rewards::parseWithdrawMin('1.234', 'USD'), 'three decimals refused');
expect_invalid(fn() => Rewards::parseWithdrawMin('-1', 'USD'), 'negative refused');
expect_invalid(fn() => Rewards::parseWithdrawMin('abc', 'sat'), 'letters refused');
expect_invalid(fn() => Rewards::parseWithdrawMin('1e3', 'sat'), 'exponent refused');

assert_eq(0, Rewards::parseReserveSats(''), 'blank reserve = none');
assert_eq(50000, Rewards::parseReserveSats(' 50000 '), 'whole sats reserve');
expect_invalid(fn() => Rewards::parseReserveSats('12.5'), 'fractional reserve refused');
expect_invalid(fn() => Rewards::parseReserveSats('-5'), 'negative reserve refused');
expect_invalid(fn() => Rewards::parseReserveSats('99999999999999999999'), 'absurd reserve refused');

expect_invalid(fn() => Rewards::setWithdrawSettings('s_sat', true, 0, 0), 'enabling withdrawals needs rewards on');
Rewards::setWithdrawSettings('s_sat', false, 100 * Rewards::MICRO, 5000);
assert_eq(['enabled' => false, 'minMicro' => 100 * Rewards::MICRO, 'reserveSats' => 5000], Rewards::withdrawSettingsFromRow(store_row('s_sat')), 'off: minimum and reserve still stored');
Rewards::setStoreSettings('s_sat', true, 5.0);
Rewards::setWithdrawSettings('s_sat', true, 100 * Rewards::MICRO, 5000);
assert_eq(['enabled' => true, 'minMicro' => 100 * Rewards::MICRO, 'reserveSats' => 5000], Rewards::withdrawSettingsFromRow(store_row('s_sat')), 'on after rewards enabled');
expect_invalid(fn() => Rewards::setWithdrawSettings('s_sat', true, -1, 0), 'negative minimum refused on save');

Rewards::setStoreSettings('s_nomint', true, 1.0);
expect_invalid(fn() => RewardsWithdraw::assertStoreCanEnable(store_row('s_nomint')), 'no mint → needs-mint exception', RewardsWithdrawNeedsMint::class);
RewardsWithdraw::assertStoreCanEnable(store_row('s_sat')); // no throw
// The stored switch can still be flipped on a mint-less store (the UI refuses
// first); isEnabled then stays false because there is nothing to pay from.
Rewards::setWithdrawSettings('s_nomint', true, 0, 1000);
assert_false(RewardsWithdraw::isEnabledForStore('s_nomint'), 'no mint → not live');
assert_eq(0, RewardsWithdraw::reserveSats(store_row('s_nomint')), 'no mint → no reserve applies');

// ---------- 2. reserve tied to the switch ----------
assert_true(RewardsWithdraw::isEnabledForStore('s_sat'), 'live: rewards on + switch on + mint');
assert_eq(5000, RewardsWithdraw::reserveSats(store_row('s_sat')), 'reserve applies while live');
assert_eq(5000, RewardsWithdraw::reserveMintUnits(store_row('s_sat')), 'sat mint: reserve in sats');
Rewards::setWithdrawSettings('s_sat', false, 100 * Rewards::MICRO, 5000);
assert_false(RewardsWithdraw::isEnabledForStore('s_sat'), 'switch off → not live');
assert_eq(0, RewardsWithdraw::reserveSats(store_row('s_sat')), 'switch off → reserve inert (tied)');
Rewards::setWithdrawSettings('s_sat', true, 100 * Rewards::MICRO, 5000);
Rewards::setStoreSettings('s_sat', false, null);
assert_eq(0, RewardsWithdraw::reserveSats(store_row('s_sat')), 'rewards off → reserve inert');
Rewards::setStoreSettings('s_sat', true, 5.0);

// Fiat mint: the reserve converts at the rate; no rate → throws.
make_store('s_usdmint', 'https://mint-usdmint.invalid', 'usd');
Database::update('stores', ['default_currency' => 'USD', 'price_provider_primary' => 'stub', 'price_provider_secondary' => 'stub'], 'id = ?', ['s_usdmint']);
Rewards::setStoreSettings('s_usdmint', true, 2.0);
Rewards::setWithdrawSettings('s_usdmint', true, 0, 10000); // 10,000 sats = $10.00 at $100k
assert_eq(1000, RewardsWithdraw::reserveMintUnits(store_row('s_usdmint')), 'fiat mint: 10,000 sats reserve = 1,000 cents');
rate_outage(true);
expect_invalid(fn() => RewardsWithdraw::reserveMintUnits(store_row('s_usdmint')), 'no rate → throws', Throwable::class);
rate_outage(false);

// ---------- 3. liquidity math ----------
assert_eq(2, RewardsWithdraw::feeBufferSats(0), 'buffer floor 2');
assert_eq(2, RewardsWithdraw::feeBufferSats(150), '1% of 150 rounds up to 2');
assert_eq(20, RewardsWithdraw::feeBufferSats(2000), '1% of 2,000');
assert_eq(100, RewardsWithdraw::feeBufferSats(50000), 'buffer cap 100');
assert_eq(0, RewardsWithdraw::maxPayoutSats(0), 'empty mint pays nothing');
assert_eq(0, RewardsWithdraw::maxPayoutSats(2), '2 sats cannot carry a payout');
assert_eq(990, RewardsWithdraw::maxPayoutSats(1000), '1,000 sats carries 990 (+10 buffer)');
assert_eq(99900, RewardsWithdraw::maxPayoutSats(100000), 'buffer capped at 100');

// ---------- 4. destinations ----------
$d = RewardsWithdraw::classifyDestination(' alice@wallet.test ');
assert_eq(['lnaddress', 'alice@wallet.test', null], [$d['type'], $d['value'], $d['amountSats']], 'Lightning address');
$bolt11 = 'lnbc1000n1pretendq6lbh6a0xq9vtaa5sxqmnqgw8v0f5ahkx8jsfzxzerr8lgphvlzqyq';
$d = RewardsWithdraw::classifyDestination(strtoupper($bolt11));
assert_eq(['bolt11', $bolt11, 100], [$d['type'], $d['value'], $d['amountSats']], 'BOLT11 (upper-cased) with its 100-sat amount');
assert_true(str_contains($d['display'], '…'), 'bolt11 display is shortened');
$d = RewardsWithdraw::classifyDestination('lightning:' . $bolt11);
assert_eq('bolt11', $d['type'], 'lightning: prefix tolerated');
$d = RewardsWithdraw::classifyDestination('lnbc1pretendq6lbh6a0xq9vtaa5sxqmnqgw8v0f5ahkx8jsfzxzerr8lgphvlzqyq');
assert_eq(['bolt11', 0], [$d['type'], $d['amountSats']], 'amountless BOLT11 classifies with amount 0');
// LUD-01 spec vector.
$lnurl = 'LNURL1DP68GURN8GHJ7UM9WFMXJCM99E3K7MF0V9CXJ0M385EKVCENXC6R2C35XVUKXEFCV5MKVV34X5EKZD3EV56NYD3HXQURZEPEXEJXXEPNXSCRVWFNV9NXZCN9XQ6XYEFHVGCXXCMYXYMNSERXFQ5FNS';
assert_eq('https://service.com/api?q=3fc3645b439ce8e7f2553a69e5267081d96dcd340693afabe04be7b0ccd178df', RewardsWithdraw::decodeLnurl($lnurl), 'LUD-01 vector decodes');
$d = RewardsWithdraw::classifyDestination('lightning:' . $lnurl);
assert_eq(['lnurl', 'https://service.com/api?q=3fc3645b439ce8e7f2553a69e5267081d96dcd340693afabe04be7b0ccd178df'], [$d['type'], $d['value']], 'LNURL classifies to its URL');
assert_null(RewardsWithdraw::decodeLnurl(substr($lnurl, 0, -1) . 'Q'), 'bad checksum refused');
assert_null(RewardsWithdraw::classifyDestination('lnurl1qqqqqqq'), 'short/invalid lnurl refused');
$noffer = 'noffer1qvqsyqjqxuurvwpcxc6rvvrxxsurqep5vfjk2wf4v33nsenrxumnyvesxfnrswfkvycrwdp3x93xydf5xg6rzce4vv6xgdfh8quxgct9x5erxvspremhxue69uhhgetnwskhyetvv9ujumrfva58gmnfdenjuur4vgqzpccxc30wpf78wf2q78wg3vq008fd8ygtl4qy06gstpye3h5unc47xmee6z';
$d = RewardsWithdraw::classifyDestination($noffer);
assert_eq(['noffer', $noffer], [$d['type'], $d['value']], 'CLINK noffer');
assert_null(RewardsWithdraw::classifyDestination('noffer1qqqqq'), 'broken noffer refused');
foreach (['', 'hello', 'alice@', '@wallet.test', 'nostr+walletconnect://abc', 'https://example.com/pay', 'ln bc1 with spaces', str_repeat('a', 5000)] as $bad) {
    assert_null(RewardsWithdraw::classifyDestination($bad), 'refused: ' . substr($bad, 0, 30));
}

// ---------- 5. ledger ----------
$alice = Rewards::getOrCreateAccount('s_sat', 'Alice');
Rewards::credit($alice['id'], 'seed_alice', 1000 * Rewards::MICRO, 'sat');
assert_true(Rewards::debitWithdrawal($alice['id'], 'rww_1', 300 * Rewards::MICRO, 'sat'), 'first debit');
assert_true(Rewards::debitWithdrawal($alice['id'], 'rww_2', 300 * Rewards::MICRO, 'sat'), 'second debit (no invoice key to collide on)');
assert_false(Rewards::debitWithdrawal($alice['id'], 'rww_3', 500 * Rewards::MICRO, 'sat'), 'short balance refused by the guard');
$a = Rewards::getAccountById($alice['id']);
assert_eq([400 * Rewards::MICRO, 600 * Rewards::MICRO], [(int)$a['balance_micro'], (int)$a['withdrawn_micro']], 'balance 400, withdrawn 600');
assert_eq(2, (int)Database::fetchOne("SELECT COUNT(*) AS c FROM rewards_ledger WHERE account_id = ? AND kind = 'withdraw'", [$alice['id']])['c'], 'two withdraw rows');
assert_true(Rewards::refundWithdrawal($alice['id'], 'rww_2', 300 * Rewards::MICRO, 'sat'), 'refund');
assert_false(Rewards::refundWithdrawal($alice['id'], 'rww_2', 300 * Rewards::MICRO, 'sat'), 'refund is idempotent per withdrawal id');
$a = Rewards::getAccountById($alice['id']);
assert_eq([700 * Rewards::MICRO, 300 * Rewards::MICRO], [(int)$a['balance_micro'], (int)$a['withdrawn_micro']], 'refund restores balance and withdrawn counter');
assert_eq(300 * Rewards::MICRO, Rewards::storeTotals('s_sat')['withdrawnMicro'], 'store totals carry withdrawn');
$fmt = Rewards::formatAccountForApi(Rewards::listAccounts('s_sat')[0], store_row('s_sat'));
assert_eq(['300', 300 * Rewards::MICRO], [$fmt['withdrawn'], $fmt['withdrawnMicro']], 'API row carries withdrawn');
assert_false(Rewards::debitWithdrawal($alice['id'], 'rww_x', 0, 'sat'), 'zero debit refused');

// ---------- 6. availability ----------
Rewards::setWithdrawSettings('s_sat', true, 0, 0);
$inv = settled_invoice('inv_a', 's_sat', $alice['id'], '2000', 'sat');
// Alice's device (RewardsDevice): enrolled for her account; without it (or
// with a stranger's) the block says deviceBlocked and shows no figures.
$dev = RewardsDevice::hashSecret(str_repeat('11', 32));
RewardsDevice::enroll($alice['id'], $dev);
$blocked = RewardsWithdraw::availability($inv, null, null);
assert_not_null($blocked, 'no device: block present');
assert_eq([false, true, 'device not enrolled', 'Alice', 0, '0 sats', '0', 0],
    [$blocked['available'], $blocked['deviceBlocked'], $blocked['reason'], $blocked['username'], $blocked['balanceMicro'], $blocked['balanceDisplay'], $blocked['maxAmount'], $blocked['maxSats']],
    'no device → blocked, balance withheld');
$blocked = RewardsWithdraw::availability($inv, null, RewardsDevice::hashSecret(str_repeat('22', 32)));
assert_eq([false, true], [$blocked['available'], $blocked['deviceBlocked']], 'unknown device → blocked');
assert_null(RewardsWithdraw::availability(settled_invoice('inv_noacct', 's_sat', null, '2000', 'sat')), 'no account tied → nothing to show');
assert_null(RewardsWithdraw::availability(settled_invoice('inv_tip', 's_sat', $alice['id'], '2000', 'sat', ['tip_jar_id' => 'jar_x'])), 'tip jar → nothing');
$pending = settled_invoice('inv_new', 's_sat', $alice['id'], '2000', 'sat');
Database::update('invoices', ['status' => 'New', 'paid_at' => null], 'id = ?', ['inv_new']);
assert_null(RewardsWithdraw::availability(Database::fetchOne("SELECT * FROM invoices WHERE id = 'inv_new'")), 'not settled → nothing');

// Empty mint: the block exists but nothing is available.
$av = RewardsWithdraw::availability($inv, null, $dev);
assert_not_null($av, 'block present');
assert_false($av['available'], 'empty mint → not available');
assert_eq('mint cannot cover a payout', $av['reason'], 'reason names the mint');
assert_eq(['Alice', 'sat', true, '700 sats'], [$av['username'], $av['currency'], $av['satCurrency'], $av['balanceDisplay']], 'account facts');

// Mint holds 500: the offer is capped by the mint (500 - 5 buffer = 495).
seed_balance('https://mint-sat.invalid', 500);
$av = RewardsWithdraw::availability($inv, null, $dev);
assert_true($av['available'], 'available once the mint can pay');
assert_eq([495, 495 * Rewards::MICRO, '495', '495 sats'], [$av['maxSats'], $av['maxMicro'], $av['maxAmount'], $av['maxDisplay']], 'offer capped by the mint');
// Mint holds 5,500: the whole balance (700) is on offer.
seed_balance('https://mint-sat.invalid', 5000);
$av = RewardsWithdraw::availability($inv, null, $dev);
assert_eq([700, 700 * Rewards::MICRO], [$av['maxSats'], $av['maxMicro']], 'whole balance when the mint can carry it');
// Minimum above the offer hides the button; at the offer shows it.
Rewards::setWithdrawSettings('s_sat', true, 701 * Rewards::MICRO, 0);
$av = RewardsWithdraw::availability($inv, null, $dev);
assert_false($av['available'], 'minimum above the balance → hidden');
assert_eq('balance below minimum', $av['reason'], 'reason');
assert_eq('701 sats', $av['minDisplay'], 'minimum displayed');
Rewards::setWithdrawSettings('s_sat', true, 700 * Rewards::MICRO, 0);
assert_true(RewardsWithdraw::availability($inv, null, $dev)['available'], 'minimum at the balance → shown');
// The operator's payout ignores the minimum: accountOffer(false) is available
// under a 701-sat minimum the payer could not clear.
Rewards::setWithdrawSettings('s_sat', true, 701 * Rewards::MICRO, 0);
$offer = RewardsWithdraw::accountOffer(Rewards::getAccountById($alice['id']), store_row('s_sat'), false);
assert_eq([true, false, 700, '701 sats'], [$offer['available'], $offer['deviceBlocked'], $offer['maxSats'], $offer['minDisplay']], 'accountOffer ignores the minimum when told to');
assert_false(RewardsWithdraw::accountOffer(Rewards::getAccountById($alice['id']), store_row('s_sat'), true)['available'], 'and honours it otherwise');
// Minimum the balance clears but the mint cannot: hidden with the mint reason.

Database::query("DELETE FROM cashu_proofs");
Rewards::setWithdrawSettings('s_sat', true, 0, 0);
// Switch off → null.
Rewards::setWithdrawSettings('s_sat', false, 0, 0);
assert_null(RewardsWithdraw::availability($inv, null, $dev), 'switch off → nothing to show');
Rewards::setWithdrawSettings('s_sat', true, 0, 0);

// Fiat rewards currency: $1.50 balance = 1,500 sats; mint holds 5,500 → whole balance.
Rewards::setStoreSettings('s_usd', true, 2.0);
Rewards::setWithdrawSettings('s_usd', true, 0, 0);
$bob = Rewards::getOrCreateAccount('s_usd', 'Bob');
Rewards::credit($bob['id'], 'seed_bob', 1500000, 'USD');
seed_balance('https://mint-usd.invalid', 5500);
$invB = settled_invoice('inv_b', 's_usd', $bob['id'], '10.00', 'USD');
$devB = RewardsDevice::hashSecret(str_repeat('33', 32));
RewardsDevice::enroll($bob['id'], $devB);
$av = RewardsWithdraw::availability($invB, null, $devB);
assert_true($av['available'], 'fiat: available');
assert_eq([1500, 1500000, '1.50', '1.50 USD', 'USD', false], [$av['maxSats'], $av['maxMicro'], $av['maxAmount'], $av['maxDisplay'], $av['currency'], $av['satCurrency']], 'fiat offer = whole balance');
// Mint holds only 1,000 sats: offer 990 sats = $0.99.
Database::query("DELETE FROM cashu_proofs");
seed_balance('https://mint-usd.invalid', 1000);
$av = RewardsWithdraw::availability($invB, null, $devB);
assert_eq([990, 990000, '0.99'], [$av['maxSats'], $av['maxMicro'], $av['maxAmount']], 'fiat offer capped by the mint, floored to the cent');
rate_outage(true);
$av = RewardsWithdraw::availability($invB, null, $devB);
assert_false($av['available'], 'no rate → hidden');
assert_eq('no rate', $av['reason'], 'reason: no rate');
rate_outage(false);

// ---------- 7. reserve fill decision ----------
Database::query("DELETE FROM cashu_proofs");
Rewards::setWithdrawSettings('s_sat', true, 0, 5000);
seed_balance('https://mint-sat.invalid', 1000);
assert_eq(4000, RewardsWithdraw::shortfallSats(store_row('s_sat')), 'shortfall = reserve - balance');
assert_true(RewardsWithdraw::shouldFill(store_row('s_sat'), 4000), 'invoice equal to the shortfall fills');
assert_true(RewardsWithdraw::shouldFill(store_row('s_sat'), 1), 'small invoice fills');
assert_false(RewardsWithdraw::shouldFill(store_row('s_sat'), 4001), 'invoice above the shortfall keeps the normal order (no overshoot)');
assert_false(RewardsWithdraw::shouldFill(store_row('s_sat'), 0), 'unknown sat value never fills');
seed_balance('https://mint-sat.invalid', 4000);
assert_eq(0, RewardsWithdraw::shortfallSats(store_row('s_sat')), 'reserve full → no shortfall');
assert_false(RewardsWithdraw::shouldFill(store_row('s_sat'), 1), 'reserve full → no fill');
Rewards::setWithdrawSettings('s_sat', false, 0, 5000);
Database::query("DELETE FROM cashu_proofs");
assert_false(RewardsWithdraw::shouldFill(store_row('s_sat'), 100), 'switch off → never fills');
Rewards::setWithdrawSettings('s_sat', true, 0, 5000);
$steps = [['kind' => 'direct', 'destinations' => [1]], ['kind' => 'swap'], ['kind' => 'mint']];
assert_eq([['kind' => 'mint'], ['kind' => 'direct', 'destinations' => [1]], ['kind' => 'swap']], RewardsWithdraw::frontMintStep($steps), 'frontMintStep moves the mint first');
assert_eq([['kind' => 'swap']], RewardsWithdraw::frontMintStep([['kind' => 'swap']]), 'no mint step: unchanged');
assert_true(str_contains(RewardsWithdraw::fillDetail(store_row('s_sat'), 100), '5000 sats reserve'), 'detail names the reserve');

// ---------- 8. auto-cashout sweep leaves the reserve ----------
$lnurl = start_mock_lnurl_host();
putenv('CASHU_LNURL_URL_TEMPLATE=' . $lnurl['url_template']);
Database::update('stores', ['auto_melt_enabled' => 1, 'auto_melt_threshold' => 1], 'id = ?', ['s_sat']);
StoreLnAddresses::replaceForStore('s_sat', [['type' => 'lnaddress', 'address' => 'ops@sweep.test', 'supports_verify' => null]]);
// Balance 8,000 above a 5,000 reserve: the sweep asks the LNURL host for
// 3,000 − 30 (fee buffer) = 2,970 sats. The melt itself then fails at the
// unreachable mint, which is fine — the callback amount is the assertion.
seed_balance('https://mint-sat.invalid', 8000);
$before = mock_lnurl_calls($lnurl['dir']);
$res = LightningAddress::checkAutoMelt() ?? [];
$mine = array_values(array_filter($res, fn($r) => $r['store_id'] === 's_sat'));
assert_eq(1, count($mine), 'sweep processed the store');
$calls = array_values(array_filter(explode("\n", (string)@file_get_contents($lnurl['dir'] . '/calls.log'))));
assert_eq($before + 1, count($calls), 'one LNURL callback');
assert_eq(2970 * 1000, (int)end($calls), 'callback asked for balance − reserve − fee buffer (msat)');
// Reserve at/above the balance: nothing to sweep, no host contact.
Rewards::setWithdrawSettings('s_sat', true, 0, 9000);
$res = LightningAddress::checkAutoMelt() ?? [];
assert_eq(0, count(array_filter($res, fn($r) => $r['store_id'] === 's_sat')), 'reserve above balance → store not swept');
assert_eq($before + 1, mock_lnurl_calls($lnurl['dir']), 'no further LNURL callback');
// Switch off: the whole balance is swept again (8,000 − 80).
Rewards::setWithdrawSettings('s_sat', false, 0, 9000);
LightningAddress::checkAutoMelt();
$calls = array_values(array_filter(explode("\n", (string)@file_get_contents($lnurl['dir'] . '/calls.log'))));
assert_eq(7920 * 1000, (int)end($calls), 'withdrawals off → reserve inert → full sweep');
// Fiat mint without a rate: skipped with reserve_rate, no host contact.
Database::update('stores', ['auto_melt_enabled' => 0], 'id = ?', ['s_sat']);
Database::update('stores', ['auto_melt_enabled' => 1, 'auto_melt_threshold' => 1], 'id = ?', ['s_usdmint']);
StoreLnAddresses::replaceForStore('s_usdmint', [['type' => 'lnaddress', 'address' => 'ops@sweep-usd.test', 'supports_verify' => null]]);
seed_balance('https://mint-usdmint.invalid', 5000, 'usd');
rate_outage(true);
$n = mock_lnurl_calls($lnurl['dir']);
$res = LightningAddress::checkAutoMelt() ?? [];
$usd = array_values(array_filter($res, fn($r) => $r['store_id'] === 's_usdmint'));
assert_eq(1, count($usd), 'fiat store reported');
assert_eq('reserve_rate', $usd[0]['skipped'] ?? null, 'fiat mint without a rate is skipped (reserve cannot be valued)');
assert_eq($n, mock_lnurl_calls($lnurl['dir']), 'no LNURL callback for the skipped store');
rate_outage(false);

echo "test_rewards_withdraw_module: ok\n";
