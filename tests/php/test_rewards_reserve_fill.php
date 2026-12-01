<?php
/**
 * The rewards mint reserve at invoice creation (RewardsWithdraw::shouldFill /
 * frontMintStep through Invoice::create), with the mock mint and the mock
 * LUD-16 host. The store lists its Lightning address FIRST and the mint
 * LAST, so without the reserve every invoice goes to the destination.
 *
 *   1. Withdrawals off (reserve stored but inert): LNURL serves; no fill row.
 *   2. Withdrawals on, reserve 5,000, mint empty: an invoice of 1,000 sats
 *      goes to the MINT first — attempt log: an informational mint row that
 *      names the reserve, then the mint quote; the LNURL host is not asked.
 *   3. Same, invoice of 5,001 sats (above the shortfall): LNURL serves.
 *   4. Boundary: an invoice exactly equal to the shortfall fills.
 *   5. Mint holds 4,500 (shortfall 500): 500 fills, 501 does not.
 *   6. Reserve met: back to the normal order.
 *   7. Interplay with the Cashu maximum: a BLOCK or DEFER decision stands —
 *      no fill above the maximum.
 *   8. Fee-redirected invoice: left alone (the fee owns the rail; gate only).
 *   9. The mint cannot quote: the fill falls through to the LNURL destination
 *      (invoice still created, rail lnaddress).
 *  10. Long-lived refresh: a lapsed invoice re-sourced while the mint is
 *      short goes to the mint first.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require __DIR__ . '/mock_mint_stub.php';
require __DIR__ . '/mock_lnurl_host.php';
require_once dirname(__DIR__, 2) . '/app/includes/invoice.php';
require_once dirname(__DIR__, 2) . '/app/includes/rail_order.php';
require_once dirname(__DIR__, 2) . '/app/includes/cashu_limit.php';
require_once dirname(__DIR__, 2) . '/app/includes/invoice_attempts.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_withdraw.php';
require_once dirname(__DIR__, 2) . '/app/includes/store_ln_addresses.php';

use Cashu\Proof;
use Cashu\WalletStorage;

Config::set('allow_private_endpoints', true);
Config::set('fee_tracking_start_at', time() + 86400 * 365);

$lnurl = start_mock_lnurl_host();
putenv('CASHU_LNURL_URL_TEMPLATE=' . $lnurl['url_template']);
$mint = start_mock_mint(['quotes' => [], 'quote_ttl' => 600]);

$store = 'store_fill';
make_store($store, $mint['url']);
StoreLnAddresses::replaceForStore($store, [
    ['type' => 'lnaddress', 'address' => 'merchant@fill-wallet.test', 'supports_verify' => 1],
]);
RailOrder::setLnOrder($store, 'lnaddress,strike,nwc,noffer,swap,cashu');
Rewards::setStoreSettings($store, true, 2.0);

function attempts(string $invoiceId): array {
    return array_map(fn(array $r): array => [$r['rail'], $r['outcome']], InvoiceAttempts::listForInvoice($invoiceId));
}
function fill_rows(string $invoiceId): array {
    return array_values(array_filter(InvoiceAttempts::listForInvoice($invoiceId),
        fn(array $r) => str_contains((string)$r['detail'], 'rewards reserve')));
}
function set_mint_balance(string $mintUrl, int $sats): void {
    Database::query("DELETE FROM cashu_proofs");
    if ($sats > 0) {
        $storage = new WalletStorage(Database::getDbPath(), $mintUrl, 'sat');
        $storage->storeProofs([new Proof('00ad268c4d1f5826', $sats, bin2hex(random_bytes(16)), '02' . str_repeat('00', 32))]);
    }
}
function store_row(string $id): array { return Database::fetchOne("SELECT * FROM stores WHERE id = ?", [$id]); }

// ---------- 1. withdrawals off: reserve inert ----------
Rewards::setWithdrawSettings($store, false, 0, 5000);
$inv = Invoice::create($store, ['amount' => 1000, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], 'off: LNURL serves');
assert_eq([], fill_rows($inv['id']), 'no fill row');
assert_eq([['lnurl', 'ok']], attempts($inv['id']), 'plain walk');

// ---------- 2. on, mint empty, 1,000 sats: mint first ----------
Rewards::setWithdrawSettings($store, true, 0, 5000);
set_mint_balance($mint['url'], 0);
$calls = mock_lnurl_calls($lnurl['dir']);
$inv = Invoice::create($store, ['amount' => 1000, 'currency' => 'sat']);
assert_eq('mint', $inv['payment_rail'], 'reserve short by 5,000: the mint serves a 1,000-sat invoice');
assert_eq([['mint', 'ok'], ['mint', 'ok']], attempts($inv['id']), 'fill row + mint quote row');
$fill = fill_rows($inv['id']);
assert_eq(1, count($fill), 'one fill row');
assert_true(str_contains((string)$fill[0]['detail'], 'mint balance 0 of 5000 sats reserve'), 'detail names balance and reserve: ' . $fill[0]['detail']);
assert_true(str_contains((string)$fill[0]['detail'], 'invoice 1000 sats'), 'detail names the invoice size');
assert_eq($calls, mock_lnurl_calls($lnurl['dir']), 'LNURL host not asked');
assert_null(Database::fetchOne("SELECT receive_errors FROM invoices WHERE id = ?", [$inv['id']])['receive_errors'], 'nothing payer-facing');

// ---------- 3. above the shortfall: normal order ----------
$inv = Invoice::create($store, ['amount' => 5001, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], '5,001 sats > 5,000 shortfall: LNURL serves (no overshoot)');
assert_eq([], fill_rows($inv['id']), 'no fill row');

// ---------- 4. boundary ----------
$inv = Invoice::create($store, ['amount' => 5000, 'currency' => 'sat']);
assert_eq('mint', $inv['payment_rail'], 'exactly the shortfall fills');

// ---------- 5. partially filled mint ----------
set_mint_balance($mint['url'], 4500);
$inv = Invoice::create($store, ['amount' => 500, 'currency' => 'sat']);
assert_eq('mint', $inv['payment_rail'], 'shortfall 500: a 500-sat invoice fills');
$inv = Invoice::create($store, ['amount' => 501, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], 'shortfall 500: a 501-sat invoice keeps the normal order');

// ---------- 6. reserve met ----------
set_mint_balance($mint['url'], 5000);
$inv = Invoice::create($store, ['amount' => 100, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], 'reserve met: LNURL serves');
assert_eq([], fill_rows($inv['id']), 'no fill row');

// ---------- 7. Cashu maximum stands ----------
set_mint_balance($mint['url'], 0);
CashuLimit::set($store, 500, true);
$inv = Invoice::create($store, ['amount' => 1000, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], 'BLOCK above the maximum: no fill, LNURL serves');
assert_eq([], fill_rows($inv['id']), 'no fill row under BLOCK');
assert_eq([['lnurl', 'ok']], attempts($inv['id']), 'LNURL served first; the mint step (and its size row) was never reached');
CashuLimit::set($store, 500, false);
$inv = Invoice::create($store, ['amount' => 1000, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], 'DEFER above the maximum: no fill, LNURL serves');
assert_eq([], fill_rows($inv['id']), 'no fill row under DEFER');
$inv = Invoice::create($store, ['amount' => 400, 'currency' => 'sat']);
assert_eq('mint', $inv['payment_rail'], 'below the maximum the fill applies again');
CashuLimit::set($store, null, true);

// ---------- 8. fee-redirected invoice ----------
// The fill is gated on no fee owning the Lightning rail ($feeLightning ===
// null in Invoice::create); the fee-owned walk itself is pinned by the
// test_fee_redirect_* files, so nothing to drive here.

// ---------- 9. the mint cannot quote: fall through ----------
mock_mint_update_state($mint['dir'], ['quote_create_fail' => true]);
$inv = Invoice::create($store, ['amount' => 1000, 'currency' => 'sat']);
assert_eq('lnaddress', $inv['payment_rail'], 'mint down: the fill falls through to LNURL');
assert_eq([['mint', 'ok'], ['mint', 'failed'], ['lnurl', 'ok']], attempts($inv['id']), 'fill row, failed quote, lnurl ok');
mock_mint_update_state($mint['dir'], ['quote_create_fail' => false]);

// ---------- 10. long-lived refresh ----------
set_mint_balance($mint['url'], 5000); // reserve met at creation → LNURL
$inv = Invoice::create($store, ['amount' => 1000, 'currency' => 'sat', 'long_lived' => true, 'expiration_minutes' => 600]);
assert_eq('lnaddress', $inv['payment_rail'], 'created on LNURL while the reserve is met');
set_mint_balance($mint['url'], 0); // the mint was swept / paid out meanwhile
Database::update('invoices', ['ln_expires_at' => time() - 10], 'id = ?', [$inv['id']]);
$res = Invoice::refreshLightning($inv['id']);
assert_true(!empty($res['ok']), 'refresh ok: ' . json_encode(array_intersect_key($res, array_flip(['ok', 'reason']))));
$after = Invoice::getById($inv['id']);
assert_eq('mint', $after['payment_rail'], 'refreshed onto the mint to fill the reserve');
$refreshFill = array_values(array_filter(InvoiceAttempts::listForInvoice($inv['id']),
    fn(array $r) => $r['context'] === 'refresh' && str_contains((string)$r['detail'], 'rewards reserve')));
assert_eq(1, count($refreshFill), 'refresh fill row');

echo "test_rewards_reserve_fill: ok\n";
