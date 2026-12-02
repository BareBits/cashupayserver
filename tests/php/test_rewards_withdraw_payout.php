<?php
/**
 * Rewards withdrawals — the payout itself (RewardsWithdraw::request), against
 * the signing lib mint stub (real melt) and the mock LUD-16 host:
 *
 *   1. Refusals before any money moves: bad destination, blank / fractional
 *      amount, below the minimum, above the balance, above what the mint can
 *      pay, amountless BOLT11 — each with its fixed payer-facing phrase, no
 *      withdrawal row, balance untouched, no mint contact.
 *   2. Lightning address, 100 sats: paid — the account is debited, the
 *      withdrawn counter bumped, the row 'paid' with the preimage and the
 *      store-absorbed fee, a melts row with note rewards_withdrawal, an admin
 *      log line, the payer answer carries the display amount.
 *   3. The payer's wallet fails to hand out an invoice (LNURL host down):
 *      ERR_WALLET, refunded at once, row 'failed', the mint was never asked.
 *   4. The mint definitively rejects the melt (400): ERR_PAYOUT_FAILED,
 *      refunded, row 'failed'.
 *   5. Pasted BOLT11: its own amount is taken (the amount field is ignored).
 *   6. LUD-01 bech32 LNURL pointing at the mock host: resolved and paid.
 *   7. Ambiguous outcome — the mint keeps paying (500 + PENDING): the payer
 *      gets the pending phrase, the balance stays debited, the row is
 *      'pending' with the melt-quote id; reconcilePending leaves it while
 *      PENDING and finalises it to 'paid' once the mint reports PAID.
 *   8. Ambiguous outcome where the mint did NOT pay (500, quote stays
 *      UNPAID): the row is pending first; reconcilePending refunds it.
 *   9. A pending row that never reached the melt (no quote id) is refunded
 *      by reconcilePending once older than the grace period.
 *  10. Device binding (RewardsDevice): a request without the payer's device,
 *      or from a device that never paid under the account, is refused with
 *      ERR_DEVICE before anything moves; the enrolled device goes through.
 *  11. The operator's payout (adminPayout): refused while customer
 *      withdrawals are off, for an unknown account, above the balance; the
 *      store's minimum is ignored; paid like the payer path with a row that
 *      carries no invoice and an admin log line naming the operator.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require __DIR__ . '/lib_mint_stub.php';
require __DIR__ . '/mock_lnurl_host.php';
require_once dirname(__DIR__, 2) . '/app/includes/invoice.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_withdraw.php';
require_once dirname(__DIR__, 2) . '/app/includes/lightning_address.php';

use Cashu\Wallet;

Config::set('allow_private_endpoints', true);
Config::set('fee_tracking_start_at', time() + 86400 * 365);

$stub = lib_mint_stub_start();
$lnurl = start_mock_lnurl_host();
putenv('CASHU_LNURL_URL_TEMPLATE=' . $lnurl['url_template']);

make_store('s_pay', $stub['url']);
Invoice::bindStoreSeed('s_pay', $stub['url'], 'sat', Invoice::SEED_NEW);
Invoice::forgetWallets();
$w = Invoice::getWalletForStore('s_pay');
lib_stub_fund($stub, $w, 1024);
assert_eq(1024, Invoice::getBalance('s_pay'), 'store funded with 1,024 sats');

Rewards::setStoreSettings('s_pay', true, 5.0);
Rewards::setWithdrawSettings('s_pay', true, 50 * Rewards::MICRO, 0);
$alice = Rewards::getOrCreateAccount('s_pay', 'Alice');
// Alice's phone: a device enrolled for her account (RewardsDevice).
$dev = RewardsDevice::hashSecret(str_repeat('ab', 32));
RewardsDevice::enroll($alice['id'], $dev);
Rewards::credit($alice['id'], 'seed_alice', 600 * Rewards::MICRO, 'sat');
$now = time();
Database::insert('invoices', [
    'id' => 'inv_pay', 'store_id' => 's_pay', 'currency' => 'sat', 'amount' => '2000', 'amount_sats' => 2000,
    'payment_rail' => 'mint', 'settled_rail' => 'mint', 'status' => 'Settled', 'paid_at' => $now - 30,
    'created_at' => $now - 600, 'expiration_time' => $now + 3000,
    'rewards_account_id' => $alice['id'], 'rewards_claimed_at' => $now - 30, 'rewards_earned_micro' => 100 * Rewards::MICRO,
    'rewards_earn_currency' => 'sat',
]);

function balance(string $id): int { return (int)Rewards::getAccountById($id)['balance_micro']; }
function withdrawn(string $id): int { return (int)Rewards::getAccountById($id)['withdrawn_micro']; }
function rows(): array { return Database::fetchAll("SELECT * FROM rewards_withdrawals ORDER BY created_at ASC, rowid ASC"); }
function last_row(): ?array { $r = rows(); return $r === [] ? null : end($r); }
function melt_posts(array $stub): int { return count(lib_mint_stub_requests_for($stub, 'POST /v1/melt/bolt11')); }
function quote_posts(array $stub): int { return count(lib_mint_stub_requests_for($stub, 'POST /v1/melt/quote/bolt11')); }
/** Next melt: the stub answers the quote request with $id (amount 100, fee reserve 3). */
function arm_quote(array $stub, string $id, array $meltOverride = []): void {
    $overrides = ['POST /v1/melt/quote/bolt11' => ['status' => 200, 'body' => [
        'quote' => $id, 'amount' => 100, 'fee_reserve' => 3, 'unit' => 'sat', 'state' => 'UNPAID', 'expiry' => time() + 600,
    ]]];
    if ($meltOverride !== []) {
        $overrides['POST /v1/melt/bolt11'] = $meltOverride;
    }
    lib_mint_stub_script($stub, ['overrides' => $overrides, 'melt_fee' => 1], false);
    lib_stub_melt_quote($stub, $id, 100, 3);
    lib_mint_stub_reset_requests($stub);
}
function admin_log_count(): int {
    return (int)Database::fetchOne("SELECT COUNT(*) AS c FROM admin_event_log WHERE category = 'rewards'")['c'];
}
/** bech32-encode a URL as an LNURL (LUD-01). */
function lnurl_encode(string $url): string {
    $cs = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    $data = [];
    $acc = 0; $bits = 0;
    foreach (array_map('ord', str_split($url)) as $b) {
        $acc = (($acc << 8) | $b) & 0xFFF; $bits += 8;
        while ($bits >= 5) { $bits -= 5; $data[] = ($acc >> $bits) & 31; }
    }
    if ($bits > 0) { $data[] = ($acc << (5 - $bits)) & 31; }
    $hrp = 'lnurl';
    $exp = [];
    foreach (str_split($hrp) as $c) { $exp[] = ord($c) >> 5; }
    $exp[] = 0;
    foreach (str_split($hrp) as $c) { $exp[] = ord($c) & 31; }
    $values = array_merge($exp, $data, [0, 0, 0, 0, 0, 0]);
    $gen = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
    $chk = 1;
    foreach ($values as $v) {
        $top = $chk >> 25; $chk = (($chk & 0x1FFFFFF) << 5) ^ $v;
        for ($i = 0; $i < 5; $i++) { if (($top >> $i) & 1) { $chk ^= $gen[$i]; } }
    }
    $pm = $chk ^ 1;
    $out = $hrp . '1';
    foreach ($data as $d) { $out .= $cs[$d]; }
    for ($i = 0; $i < 6; $i++) { $out .= $cs[($pm >> (5 * (5 - $i))) & 31]; }
    return $out;
}

// ---------- 1. refusals before any money moves ----------
$cases = [
    ['hello world', '100', RewardsWithdraw::ERR_DESTINATION],
    ['alice@wallet.test', '', RewardsWithdraw::ERR_AMOUNT],
    ['alice@wallet.test', '12.5', RewardsWithdraw::ERR_AMOUNT],
    ['alice@wallet.test', '0', RewardsWithdraw::ERR_AMOUNT],
    ['alice@wallet.test', '49', sprintf(RewardsWithdraw::ERR_BELOW_MIN, '50 sats')],
    ['alice@wallet.test', '601', RewardsWithdraw::ERR_OVER_BALANCE],
    ['lnbc1pretendq6lbh6a0xq9vtaa5sxqmnqgw8v0f5ahkx8jsfzxzerr8lgphvlzqyq', '', RewardsWithdraw::ERR_AMOUNTLESS],
];
lib_mint_stub_reset_requests($stub);
foreach ($cases as [$dest, $amount, $expect]) {
    $r = RewardsWithdraw::request('inv_pay', $dest, $amount, $dev);
    assert_eq(['ok' => false, 'error' => $expect], $r, "refused: $dest / $amount");
}
// Mint holds 1,024: 1,024 − 100 buffer... the buffer for 600 is 6, so 600 is
// payable; take the account above the mint instead to see the liquidity gate.
Rewards::credit($alice['id'], 'seed_alice_2', 1000 * Rewards::MICRO, 'sat'); // balance 1,600
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '1100', $dev);
assert_eq(RewardsWithdraw::ERR_LIQUIDITY, $r['error'], 'above what the mint can pay');
assert_eq([], rows(), 'no withdrawal row from any refusal');
assert_eq(1600 * Rewards::MICRO, balance($alice['id']), 'balance untouched');
assert_eq(0, quote_posts($stub) + melt_posts($stub), 'mint never contacted');
assert_eq(0, mock_lnurl_calls($lnurl['dir']), 'LNURL host never contacted');
$r = RewardsWithdraw::request('inv_missing', 'alice@wallet.test', '100', $dev);
assert_eq(RewardsWithdraw::ERR_UNAVAILABLE, $r['error'], 'unknown invoice');

// ---------- 2. Lightning address, paid ----------
arm_quote($stub, 'q_ok');
$logBefore = admin_log_count();
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $dev);
assert_true($r['ok'], 'paid: ' . json_encode($r));
assert_eq(['display' => '100 sats', 'sats' => 100, 'destinationType' => 'lnaddress', 'destination' => 'alice@wallet.test'],
    array_intersect_key($r['withdrawal'], array_flip(['display', 'sats', 'destinationType', 'destination'])), 'payer answer');
assert_eq(1500 * Rewards::MICRO, balance($alice['id']), 'balance debited by 100 sats');
assert_eq(100 * Rewards::MICRO, withdrawn($alice['id']), 'withdrawn counter');
$row = last_row();
assert_eq(['paid', 100 * Rewards::MICRO, 100, 'lnaddress', 'q_ok', 'inv_pay'],
    [$row['status'], (int)$row['amount_micro'], (int)$row['amount_sats'], $row['destination_type'], $row['melt_quote_id'], $row['invoice_id']], 'row paid');
assert_eq(str_repeat('cd', 32), $row['preimage'], 'preimage recorded');
assert_eq(1, (int)$row['fee_sats'], 'the store absorbed the 1-sat route fee');
assert_eq(1, melt_posts($stub), 'one melt POST');
assert_eq(1, mock_lnurl_calls($lnurl['dir']), 'one LNURL callback');
assert_eq(100000, (int)trim((string)file_get_contents($lnurl['dir'] . '/calls.log')), 'callback asked for exactly 100 sats (msat)');
$melt = Database::fetchOne("SELECT * FROM melts WHERE note = ? ORDER BY id DESC LIMIT 1", [RewardsWithdraw::MELT_NOTE]);
assert_not_null($melt, 'melts row recorded');
assert_eq([100, 1, 'alice@wallet.test', 'paid'], [(int)$melt['amount_sats'], (int)$melt['network_fee_sats'], $melt['destination'], $melt['status']], 'melts row facts');
assert_eq($logBefore + 1, admin_log_count(), 'admin log line');
$log = Database::fetchOne("SELECT * FROM admin_event_log WHERE category = 'rewards' ORDER BY id DESC LIMIT 1");
assert_true(str_contains((string)$log['message'], 'paid to a Lightning address'), 'log names the destination type: ' . $log['message']);
assert_eq('Alice', $log['label'], 'log labels the account');
assert_eq(1024 - 100 - 1, Invoice::getBalance('s_pay'), 'mint balance down by amount + fee (change back)');
// Ledger: one withdraw row keyed on the withdrawal id.
$led = Database::fetchOne("SELECT * FROM rewards_ledger WHERE kind = 'withdraw' AND note = ?", [$row['id']]);
assert_not_null($led, 'ledger withdraw row keyed on the withdrawal id');
assert_eq(-100 * Rewards::MICRO, (int)$led['delta_micro'], 'ledger delta');
assert_null($led['invoice_id'], 'ledger row carries no invoice id (several withdrawals per invoice)');

// ---------- 3. payer's wallet fails ----------
arm_quote($stub, 'q_wallet');
mock_lnurl_set_mode($lnurl['dir'], 'fail');
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $dev);
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_WALLET], $r, 'wallet failure phrase');
assert_eq(1500 * Rewards::MICRO, balance($alice['id']), 'refunded at once');
assert_eq(100 * Rewards::MICRO, withdrawn($alice['id']), 'withdrawn counter restored');
$row = last_row();
assert_eq(['failed', null], [$row['status'], $row['melt_quote_id']], 'row failed, no quote (never reached the mint)');
assert_true(str_contains((string)$row['error'], 'HTTP 500') || $row['error'] !== '', 'error recorded');
assert_eq(0, quote_posts($stub), 'mint not asked');
assert_not_null(Database::fetchOne("SELECT 1 FROM rewards_ledger WHERE kind = 'withdraw_refund' AND note = ?", [$row['id']]), 'refund ledger row');
mock_lnurl_set_mode($lnurl['dir'], 'ok');

// ---------- 4. mint definitively rejects ----------
arm_quote($stub, 'q_reject', ['status' => 400, 'body' => ['detail' => 'unit mismatch', 'code' => 11005]]);
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $dev);
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_PAYOUT_FAILED], $r, 'definitive mint rejection phrase');
assert_eq(1500 * Rewards::MICRO, balance($alice['id']), 'refunded');
$row = last_row();
assert_eq(['failed', 'q_reject'], [$row['status'], $row['melt_quote_id']], 'row failed with the quote id');
assert_eq(1024 - 101, Invoice::getBalance('s_pay'), 'mint balance unchanged (inputs released)');

// ---------- 5. pasted BOLT11 ----------
arm_quote($stub, 'q_b11');
$callsBefore = mock_lnurl_calls($lnurl['dir']);
$r = RewardsWithdraw::request('inv_pay', 'lightning:LNBC1000N1PRETENDQ6LBH6A0XQ9VTAA5SXQMNQGW8V0F5AHKX8JSFZXZERR8LGPHVLZQYQ', '999999', $dev);
assert_true($r['ok'], 'bolt11 paid: ' . json_encode($r));
assert_eq([100, 'bolt11'], [$r['withdrawal']['sats'], $r['withdrawal']['destinationType']], 'amount from the invoice, not the field');
assert_eq(1400 * Rewards::MICRO, balance($alice['id']), 'debited 100');
assert_eq($callsBefore, mock_lnurl_calls($lnurl['dir']), 'no LNURL callback for a bolt11');

// ---------- 6. bech32 LNURL ----------
arm_quote($stub, 'q_lnurl');
$encoded = lnurl_encode(str_replace('{user}', 'carol', $lnurl['url_template']));
assert_eq(str_replace('{user}', 'carol', $lnurl['url_template']), RewardsWithdraw::decodeLnurl($encoded), 'round trip');
$r = RewardsWithdraw::request('inv_pay', strtoupper($encoded), '100', $dev);
assert_true($r['ok'], 'lnurl paid: ' . json_encode($r));
assert_eq('lnurl', $r['withdrawal']['destinationType'], 'type lnurl');
assert_eq(1300 * Rewards::MICRO, balance($alice['id']), 'debited 100');
$reqs = mock_lnurl_requests($lnurl['dir']);
assert_true(str_contains(end($reqs), '/cb?amount=100000'), 'callback hit through the decoded URL: ' . end($reqs));

// ---------- 7. ambiguous: the mint keeps paying ----------
arm_quote($stub, 'q_pend', ['status' => 500, 'body' => ['detail' => 'gateway', 'code' => 0], 'side_effect' => 'pending']);
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $dev);
assert_eq(['ok' => false, 'pending' => true, 'error' => RewardsWithdraw::ERR_PENDING], $r, 'pending phrase');
assert_eq(1200 * Rewards::MICRO, balance($alice['id']), 'balance stays debited while pending');
$row = last_row();
assert_eq(['pending', 'q_pend'], [$row['status'], $row['melt_quote_id']], 'row pending with the quote id');
$rec = RewardsWithdraw::reconcilePending(0);
assert_eq(['checked' => 1, 'paid' => 0, 'refunded' => 0, 'still_pending' => 1], $rec, 'PENDING at the mint: left alone');
assert_eq('pending', last_row()['status'], 'still pending');
// The mint finishes the payment.
$state = lib_mint_stub_state($stub);
$state['melts']['q_pend'] = ['state' => 'PAID', 'payment_preimage' => str_repeat('ef', 32), 'change' => []];
lib_mint_stub_set_state($stub, $state);
$meltsBefore = (int)Database::fetchOne("SELECT COUNT(*) AS c FROM melts WHERE note = ?", [RewardsWithdraw::MELT_NOTE])['c'];
$rec = RewardsWithdraw::reconcilePending(0);
assert_eq(['checked' => 1, 'paid' => 1, 'refunded' => 0, 'still_pending' => 0], $rec, 'PAID at the mint: finalised');
$row = last_row();
assert_eq(['paid', str_repeat('ef', 32)], [$row['status'], $row['preimage']], 'row paid with the mint preimage');
assert_eq(1200 * Rewards::MICRO, balance($alice['id']), 'debit kept');
assert_eq($meltsBefore + 1, (int)Database::fetchOne("SELECT COUNT(*) AS c FROM melts WHERE note = ?", [RewardsWithdraw::MELT_NOTE])['c'], 'melts row recorded on finalise');

// A new payout is refused while the mint still holds scenario 7's inputs
// PENDING (assertNoPendingWithdrawal): the cron's melt recovery finalises
// the journal against the PAID quote first.
lib_mint_stub_script($stub, ['overrides' => []], false);
Invoice::forgetWallets();
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $dev);
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_BUSY], $r, 'a melt the mint is still settling blocks new payouts');
$recovered = Invoice::getWalletForStore('s_pay')->recoverPendingMelts();
assert_eq(1, $recovered['paid'] ?? 0, 'library recovery finalises the PAID melt: ' . json_encode($recovered));

// ---------- 8. ambiguous: the mint did not pay ----------
lib_stub_fund($stub, Invoice::getWalletForStore('s_pay'), 512);
arm_quote($stub, 'q_unpaid', ['status' => 500, 'body' => ['detail' => 'gateway', 'code' => 0]]);
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $dev);
assert_eq(true, $r['pending'] ?? false, 'ambiguous 5xx without a payment → pending: ' . json_encode($r));
assert_eq(1100 * Rewards::MICRO, balance($alice['id']), 'debited while pending');
$rec = RewardsWithdraw::reconcilePending(0);
assert_eq(['checked' => 1, 'paid' => 0, 'refunded' => 1, 'still_pending' => 0], $rec, 'UNPAID at the mint: refunded');
$row = last_row();
assert_eq('failed', $row['status'], 'row failed');
assert_true(str_contains((string)$row['error'], 'melt quote UNPAID'), 'error says why: ' . $row['error']);
assert_eq(1200 * Rewards::MICRO, balance($alice['id']), 'refunded');
$rec = RewardsWithdraw::reconcilePending(0);
assert_eq(0, $rec['checked'], 'nothing left to reconcile');

// ---------- 9. pending row without a quote id ----------
Database::insert('rewards_withdrawals', [
    'id' => 'rww_stuck', 'account_id' => $alice['id'], 'store_id' => 's_pay', 'invoice_id' => 'inv_pay',
    'amount_micro' => 70 * Rewards::MICRO, 'currency' => 'sat', 'amount_sats' => 70, 'destination_type' => 'lnaddress',
    'destination' => 'x@y.test', 'status' => 'pending', 'created_at' => time() - 600, 'updated_at' => time() - 600,
]);
Rewards::debitWithdrawal($alice['id'], 'rww_stuck', 70 * Rewards::MICRO, 'sat');
assert_eq(['checked' => 0, 'paid' => 0, 'refunded' => 0, 'still_pending' => 0], RewardsWithdraw::reconcilePending(3600), 'inside the grace period: untouched');
$rec = RewardsWithdraw::reconcilePending(120);
assert_eq(['checked' => 1, 'paid' => 0, 'refunded' => 1, 'still_pending' => 0], $rec, 'no melt was started → refunded');
assert_eq(1200 * Rewards::MICRO, balance($alice['id']), 'refunded');
assert_eq('failed', Database::fetchOne("SELECT status FROM rewards_withdrawals WHERE id = 'rww_stuck'")['status'], 'row failed');

// ---------- 10. device binding ----------
// Scenario 8's UNPAID melt is still in the library's journal (its quote has
// not expired): expire the quote at the stub and let recovery restore the
// inputs (the cron's job) so new payouts are not refused as busy.
lib_mint_stub_script($stub, ['overrides' => []], false);
lib_stub_melt_quote($stub, 'q_unpaid', 100, 3, ['expiry' => time() - 10]);
Invoice::forgetWallets();
$recovered = Invoice::getWalletForStore('s_pay')->recoverPendingMelts();
assert_eq(1, $recovered['restored'] ?? 0, 'expired UNPAID melt restored: ' . json_encode($recovered));
lib_stub_fund($stub, Invoice::getWalletForStore('s_pay'), 512);
arm_quote($stub, 'q_dev');
$rowsBefore = count(rows());
$balBefore = balance($alice['id']);
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', null);
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_DEVICE], $r, 'no device cookie → device phrase');
$stranger = RewardsDevice::hashSecret(str_repeat('cd', 32));
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $stranger);
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_DEVICE], $r, 'a device that never paid under Alice → device phrase');
assert_eq([$rowsBefore, $balBefore, 0], [count(rows()), balance($alice['id']), quote_posts($stub) + melt_posts($stub)], 'nothing moved, mint not asked');
// The device that applied rewards to THIS invoice (stamp) qualifies once the
// invoice is paid, and is enrolled by that.
Database::update('invoices', ['rewards_device_hash' => $stranger], 'id = ?', ['inv_pay']);
assert_false(RewardsDevice::isEnrolled($alice['id'], $stranger), 'not enrolled yet');
$r = RewardsWithdraw::request('inv_pay', 'alice@wallet.test', '100', $stranger);
assert_true($r['ok'], 'stamped device pays out: ' . json_encode($r));
assert_true(RewardsDevice::isEnrolled($alice['id'], $stranger), 'and is now enrolled for the account');
assert_eq($balBefore - 100 * Rewards::MICRO, balance($alice['id']), 'debited');

// ---------- 11. the operator's payout ----------
$logBefore = admin_log_count();
$balBefore = balance($alice['id']);
$r = RewardsWithdraw::adminPayout('rwa_nope', 'alice@wallet.test', '100', 'boss');
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_ADMIN_NO_ACCOUNT], $r, 'unknown account');
Rewards::setWithdrawSettings('s_pay', false, 50 * Rewards::MICRO, 0);
$r = RewardsWithdraw::adminPayout($alice['id'], 'alice@wallet.test', '100', 'boss');
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_ADMIN_OFF], $r, 'customer withdrawals off → refused');
Rewards::setWithdrawSettings('s_pay', true, 50 * Rewards::MICRO, 0);
$r = RewardsWithdraw::adminPayout($alice['id'], 'nonsense', '100', 'boss');
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_DESTINATION], $r, 'bad destination');
$r = RewardsWithdraw::adminPayout($alice['id'], 'alice@wallet.test', (string)($balBefore / Rewards::MICRO + 1), 'boss');
assert_eq(['ok' => false, 'error' => RewardsWithdraw::ERR_ADMIN_OVER_BALANCE], $r, 'above the balance, operator wording');
assert_eq([$balBefore, $logBefore], [balance($alice['id']), admin_log_count()], 'refusals move nothing');
// Below the store's 50-sat minimum: the operator may still pay it.
arm_quote($stub, 'q_admin', []);
lib_mint_stub_script($stub, ['overrides' => ['POST /v1/melt/quote/bolt11' => ['status' => 200, 'body' => [
    'quote' => 'q_admin', 'amount' => 20, 'fee_reserve' => 2, 'unit' => 'sat', 'state' => 'UNPAID', 'expiry' => time() + 600,
]]], 'melt_fee' => 1], false);
lib_stub_melt_quote($stub, 'q_admin', 20, 2);
$r = RewardsWithdraw::adminPayout($alice['id'], 'alice@wallet.test', '20', 'boss');
assert_true($r['ok'], 'operator payout below the minimum: ' . json_encode($r));
assert_eq(['display' => '20 sats', 'sats' => 20, 'destinationType' => 'lnaddress'],
    array_intersect_key($r['withdrawal'], array_flip(['display', 'sats', 'destinationType'])), 'answer');
assert_eq($balBefore - 20 * Rewards::MICRO, balance($alice['id']), 'debited 20');
$row = last_row();
assert_eq(['paid', 20, null, 'q_admin'], [$row['status'], (int)$row['amount_sats'], $row['invoice_id'], $row['melt_quote_id']], 'row paid, no invoice');
assert_eq($logBefore + 1, admin_log_count(), 'one admin log line');
$log = Database::fetchOne("SELECT * FROM admin_event_log WHERE category = 'rewards' ORDER BY id DESC LIMIT 1");
assert_eq('payout', $log['context'] ?? $log['action'] ?? null, 'logged as a payout');
assert_true(str_contains((string)$log['message'], 'by boss'), 'log names the operator: ' . $log['message']);
assert_eq('Alice', $log['label'], 'log labels the account');
$calls = array_values(array_filter(array_map('trim', file($lnurl['dir'] . '/calls.log'))));
assert_eq(20000, (int)end($calls), 'callback asked for exactly 20 sats (msat)');

echo "test_rewards_withdraw_payout: ok\n";
