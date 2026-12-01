<?php
/**
 * SwapPoller with rows whose provider is no longer registered.
 *
 * Zeus and Boltz were removed after both suspended service in August 2026;
 * installs that used them can still hold pending swap_attempts (customer
 * swaps) and sweep_attempts (auto-cashout) rows naming them. Nothing can
 * poll, claim or cancel those rows ever again, so the first cron tick must
 * finish them (transaction.failed, with a clear error_message, through the
 * normal context handlers) instead of throwing "Unknown provider in DB row"
 * on every tick forever — the behaviour this test pins down.
 */
declare(strict_types=1);
require __DIR__ . '/../php/harness.php';
fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/config.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/factory.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/poller.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/auto_melt.php';

assert_false(SwapProviderFactory::hasProviders(), 'precondition: stock registry is empty');

make_store('store_orphan');
// Operator notifications on, so the sweep context's failure e-mail is observable.
Config::set('notifications_enabled', true);
Config::set('notifications_auto_cashout_enabled', true);
Config::set('notifications_to_email', 'ops@example.test');
Database::update('stores', ['notifications_enabled' => 1], 'id = ?', ['store_orphan']);
$t = time() - 600;

Database::insert('invoices', [
    'id' => 'inv_orphan_zeus', 'store_id' => 'store_orphan', 'status' => 'New',
    'amount' => '50000', 'currency' => 'sat', 'amount_sats' => 50000,
    'payment_rail' => 'swap', 'created_at' => $t, 'expiration_time' => time() + 3600,
]);
$swapRow = [
    'invoice_id' => 'inv_orphan_zeus', 'store_id' => 'store_orphan',
    'provider' => 'zeus', 'network' => 'mainnet', 'swap_id_external' => 'zeus-sw-1',
    'status' => 'swap.created', 'preimage_hash_hex' => 'aa', 'claim_pubkey_hex' => 'bb',
    'claim_privkey_hex' => 'cc', 'refund_pubkey_hex' => 'dd',
    'lockup_address' => 'bc1q...', 'timeout_block_height' => 900000,
    'claim_leaf_script_hex' => 'ee', 'refund_leaf_script_hex' => 'ff',
    'lightning_invoice' => 'lnbc1...', 'target_onchain_amount_sats' => 50000,
    'invoice_amount_sats' => 50300, 'merchant_address' => 'bc1q...',
    'merchant_address_index' => 0, 'created_at' => $t, 'updated_at' => $t,
];
Database::insert('swap_attempts', $swapRow);

Database::insert('sweep_attempts', [
    'store_id' => 'store_orphan',
    'provider' => 'boltz', 'network' => 'mainnet', 'swap_id_external' => 'boltz-sw-2',
    'status' => 'transaction.mempool', 'preimage_hash_hex' => 'aa', 'claim_pubkey_hex' => 'bb',
    'claim_privkey_hex' => 'cc', 'refund_pubkey_hex' => 'dd',
    'lockup_address' => 'bc1q...', 'timeout_block_height' => 900000,
    'claim_leaf_script_hex' => 'ee', 'refund_leaf_script_hex' => 'ff',
    'lightning_invoice' => 'lnbc1...', 'target_onchain_amount_sats' => 20000,
    'invoice_amount_sats' => 20200, 'merchant_address' => 'bc1qmerchant',
    'merchant_address_index' => 3, 'balance_sats_at_create' => 25000,
    'quote_total_cost_sats' => 200, 'created_at' => $t, 'updated_at' => $t,
]);

// A row for a provider that IS registered must still be driven normally —
// it proves the new branch only fires for unknown names.
final class StillHereProvider implements SwapProvider {
    public static int $statusCalls = 0;
    public function getName(): string { return 'stillhere'; }
    public function isReachable(string $network): bool { return true; }
    public function getReversePairInfo(string $network): SwapPairInfo { throw new RuntimeException('unused'); }
    public function createReverseSwap(string $network, int $onchainAmountSats, string $claimPublicKeyHex, string $preimageHashHex): SwapCreateResult { throw new RuntimeException('unused'); }
    public function getSwapStatus(string $network, string $swapId): ?SwapStatus {
        self::$statusCalls++;
        return new SwapStatus('swap.created', null, null, ['status' => 'swap.created']);
    }
    public function broadcastTx(string $network, string $rawTxHex): string { throw new RuntimeException('unused'); }
    public function cancelInvoice(string $network, string $swapId): void {}
}
Database::insert('invoices', [
    'id' => 'inv_still_here', 'store_id' => 'store_orphan', 'status' => 'New',
    'amount' => '50000', 'currency' => 'sat', 'amount_sats' => 50000,
    'payment_rail' => 'swap', 'created_at' => $t, 'expiration_time' => time() + 3600,
]);
Database::insert('swap_attempts', array_merge($swapRow, [
    'invoice_id' => 'inv_still_here', 'provider' => 'stillhere', 'swap_id_external' => 'still-1',
]));
SwapProviderFactory::setRegistry(['stillhere' => new StillHereProvider()]);

// ---------- customer swaps ----------
$res = SwapPoller::pollPending(0, 20);
assert_eq(2, $res['polled'], 'both customer rows were visited');
assert_eq(0, $res['errors'], 'the orphan row is finished cleanly, not as an exception');

$orphan = Database::fetchOne("SELECT * FROM swap_attempts WHERE swap_id_external = 'zeus-sw-1'");
assert_eq('transaction.failed', $orphan['status'], 'orphan customer row is terminal');
assert_eq('swap provider no longer available: zeus', $orphan['error_message'], 'error names the vanished provider');
$inv = Database::fetchOne("SELECT status, additional_status FROM invoices WHERE id = 'inv_orphan_zeus'");
assert_eq('Invalid', $inv['status'], 'the parent invoice is invalidated through the normal context handler');
assert_eq('PaidLate', $inv['additional_status'], 'same additional_status as every other invalid swap');

$alive = Database::fetchOne("SELECT * FROM swap_attempts WHERE swap_id_external = 'still-1'");
assert_eq('swap.created', $alive['status'], 'a registered provider row is driven normally');
assert_eq(1, StillHereProvider::$statusCalls, 'the registered provider was actually polled');
assert_null($alive['error_message'], 'no error on the registered provider row');

// ---------- auto-cashout sweeps ----------
$sweepRes = SwapPoller::pollPending(0, 20, new SweepSwapSettlement());
assert_eq(1, $sweepRes['polled'], 'the sweep row was visited');
assert_eq(0, $sweepRes['errors'], 'finished cleanly');
$sweep = Database::fetchOne("SELECT * FROM sweep_attempts WHERE swap_id_external = 'boltz-sw-2'");
assert_eq('transaction.failed', $sweep['status'], 'orphan sweep row is terminal');
assert_eq('swap provider no longer available: boltz', $sweep['error_message'], 'error names the vanished provider');
$notice = Database::fetchOne(
    "SELECT COUNT(*) AS c, MAX(body) AS body FROM notification_queue WHERE store_id = 'store_orphan'"
);
assert_eq(1, (int)$notice['c'], 'the operator is told the sweep failed, like any other invalid sweep');
assert_true(str_contains((string)$notice['body'], 'swap provider no longer available: boltz'), 'the e-mail names the cause');

// ---------- the next tick leaves the finished rows alone ----------
$again = SwapPoller::pollPending(0, 20);
assert_eq(1, $again['polled'], 'only the live row is polled on the next tick');
assert_eq(0, $again['errors'], 'still no errors');
assert_eq(0, SwapPoller::pollPending(0, 20, new SweepSwapSettlement())['polled'], 'terminal sweep row is skipped');

SwapProviderFactory::setRegistry(null);
echo "OK test_poller_unknown_provider\n";
