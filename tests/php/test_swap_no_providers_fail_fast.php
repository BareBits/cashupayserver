<?php
/**
 * The submarine-swap rail with no registered provider — the stock install
 * since Zeus and Boltz suspended service in August 2026 — fails immediately:
 *
 *   - SwapProviderFactory ships an empty registry (no provider classes exist
 *     any more), so hasProviders() is false and the default order is empty.
 *   - Invoice::create's swap step records exactly ONE failed attempt row with
 *     Invoice::NO_PROVIDERS_REASON and no provider label, creates no
 *     swap_attempts row and makes no quote fetch; the walk then continues
 *     exactly as it does when every provider rejects: on-chain fallback under
 *     strict mode, on-chain-only when there is no mint, the strict phrase in
 *     receive_errors, the mint never queried.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/invoice.php';
require_once dirname(__DIR__, 2) . '/app/includes/invoice_attempts.php';
require_once dirname(__DIR__, 2) . '/app/includes/onchain/provider.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/config.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/factory.php';

$xpub = 'xpub69uEaVYoN1mZyMon8qwRP41YjYyevp3YxJ68ymBGV7qmXZ9rsbMy9kBZnLNPg3TLjKd2EnMw5BtUFQCGrTVDjQok859LowMV2SEooseLCt1';

// Keep on-chain allocation off the network (best-effort tip read).
OnchainProviderFactory::$testProvider = new class implements BlockchainProvider {
    public function addressTransactions(string $address, ?int $sinceHeight = null): array { return []; }
    public function currentTipHeight(): int { return 800000; }
};

// ---------- the registry really is empty ----------
assert_false(SwapProviderFactory::hasProviders(), 'stock registry has no provider');
assert_eq([], SwapProviderFactory::knownProviderNames(), 'no known provider names');
assert_eq([], SwapsConfig::DEFAULT_PROVIDER_ORDER, 'built-in provider order is empty');
assert_eq([], SwapProviderFactory::rankedForStore(null, 'mainnet', 100000), 'ranking an empty registry yields nothing');
foreach (['zeus', 'boltz'] as $gone) {
    assert_null(SwapProviderFactory::byName($gone), "{$gone} is not a provider any more");
    assert_false(
        file_exists(dirname(__DIR__, 2) . "/app/includes/swap/{$gone}_provider.php"),
        "{$gone}_provider.php is deleted"
    );
}

function set_xpub(string $store, string $xpub): void {
    Database::query(
        "UPDATE stores SET onchain_address_mode='xpub', onchain_xpub=?, onchain_network='mainnet', onchain_address_type='P2WPKH' WHERE id=?",
        [$xpub, $store]
    );
}

function swap_attempt_rows(string $invoiceId): array {
    return Database::fetchAll(
        "SELECT * FROM invoice_rail_attempts WHERE invoice_id = ? AND rail = 'swap' ORDER BY id",
        [$invoiceId]
    );
}

// ---------- 1: strict store with a (never queried) mint → on-chain fallback ----------
$s1 = 'store_strict_no_providers';
make_store($s1, 'http://127.0.0.1:9'); // mint configured but must never be queried
set_xpub($s1, $xpub);
Database::query("UPDATE stores SET swaps_enabled=1, strict_no_mint_fallback=1 WHERE id=?", [$s1]);

$t0 = microtime(true);
$inv = Invoice::create($s1, ['amount' => 100000, 'currency' => 'sat']);
$elapsed = microtime(true) - $t0;
assert_eq('onchain', $inv['payment_rail'], 'strict swap failure degrades to the on-chain rail');
assert_not_null($inv['onchain_address'], 'on-chain address allocated');
assert_null($inv['bolt11'], 'no bolt11 on the on-chain-only invoice');
assert_null($inv['mint_url'], 'no mint involved');
assert_true($elapsed < 5.0, "fail-fast: no network round-trip (took {$elapsed}s)");

$errors = json_decode((string)$inv['receive_errors'], true);
assert_eq(['swap'], array_values(array_unique(array_column($errors, 'type'))), 'only the swap failure is recorded in receive_errors');
assert_eq('a Lightning invoice could not be created for this amount', $errors[0]['reason'], 'payer-facing phrase unchanged');

$rows = swap_attempt_rows($inv['id']);
assert_eq(1, count($rows), 'exactly one swap attempt row');
assert_eq(InvoiceAttempts::FAILED, $rows[0]['outcome'], 'the attempt is a failure');
assert_null($rows[0]['label'], 'no provider label: there was no provider');
assert_eq('a Lightning invoice could not be created for this amount', $rows[0]['reason'], 'attempt reason is the payer phrase');
assert_true(
    str_starts_with((string)$rows[0]['detail'], Invoice::NO_PROVIDERS_REASON),
    'attempt detail names the cause: ' . $rows[0]['detail']
);
assert_true(str_contains((string)$rows[0]['detail'], '[strict mode: no mint fallback]'), 'strict suffix kept');

$mintTouched = Database::fetchOne("SELECT COUNT(*) AS c FROM mint_reliability WHERE mint_url = ?", ['http://127.0.0.1:9']);
assert_eq(0, (int)$mintTouched['c'], 'strict mode still never queries the mint');
$swapRows = Database::fetchOne("SELECT COUNT(*) AS c FROM swap_attempts WHERE store_id = ?", [$s1]);
assert_eq(0, (int)$swapRows['c'], 'no swap_attempts row for the failed step');

// ---------- 2: non-strict store with no mint → on-chain-only, one attempt row ----------
$s2 = 'store_lenient_no_providers';
make_store($s2); // no mint
set_xpub($s2, $xpub);
Database::query("UPDATE stores SET swaps_enabled=1, strict_no_mint_fallback=0 WHERE id=?", [$s2]);

$inv2 = Invoice::create($s2, ['amount' => 100000, 'currency' => 'sat']);
assert_eq('onchain', $inv2['payment_rail'], 'no mint and no provider: on-chain only');
assert_null($inv2['bolt11'], 'no Lightning invoice without a mint');
$rows2 = swap_attempt_rows($inv2['id']);
assert_eq(1, count($rows2), 'one swap attempt row in lenient mode too');
assert_eq(Invoice::NO_PROVIDERS_REASON, $rows2[0]['detail'], 'no strict suffix outside strict mode');
$errors2 = json_decode((string)$inv2['receive_errors'], true) ?: [];
assert_eq([], array_filter($errors2, fn($e) => $e['type'] === 'swap'), 'lenient mode shows the payer no swap error');

// ---------- 3: swaps off → the swap step is not even reached ----------
$s3 = 'store_swaps_off';
make_store($s3);
set_xpub($s3, $xpub);
Database::query("UPDATE stores SET swaps_enabled=0 WHERE id=?", [$s3]);
$inv3 = Invoice::create($s3, ['amount' => 100000, 'currency' => 'sat']);
assert_eq('onchain', $inv3['payment_rail'], 'on-chain only');
assert_eq(0, count(swap_attempt_rows($inv3['id'])), 'no swap attempt row when the rail is off');

// ---------- 4: a legacy stored order naming the dead providers changes nothing ----------
SwapsConfig::setStoreProviderOrder($s1, ['zeus', 'boltz']);
$inv4 = Invoice::create($s1, ['amount' => 100000, 'currency' => 'sat']);
assert_eq('onchain', $inv4['payment_rail'], 'legacy provider order: still fails fast to on-chain');
$rows4 = swap_attempt_rows($inv4['id']);
assert_eq(1, count($rows4), 'still exactly one attempt row');
assert_null($rows4[0]['label'], 'no label even with a legacy order');

OnchainProviderFactory::$testProvider = null;
echo "OK test_swap_no_providers_fail_fast\n";
