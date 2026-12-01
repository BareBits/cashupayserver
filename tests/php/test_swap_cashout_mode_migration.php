<?php
/**
 * Database::migrateSwapCashoutMode — the one-off that moves stores off the
 * swap auto-cashout mode (auto_melt_use_swap = 1) now that no swap provider is
 * registered (Zeus and Boltz both suspended service in August 2026).
 *
 *   - It runs when the config marker is absent and flips every FORCE_SWAP row
 *     to FORCE_LIGHTNING, leaving the rest of the row alone.
 *   - It writes the marker, so a later initialize() does NOT flip a store that
 *     is deliberately put back on swap mode (a future provider).
 *   - A fresh database gets the marker on first initialize() (nothing to flip).
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/config.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/auto_melt.php';

const MARKER = Database::SWAP_CASHOUT_MODE_RESET_KEY;

function mode_of(string $storeId): int {
    return (int)Database::fetchOne("SELECT auto_melt_use_swap FROM stores WHERE id = ?", [$storeId])['auto_melt_use_swap'];
}
function marker_row(): ?array {
    return Database::fetchOne("SELECT value FROM config WHERE key = ?", [MARKER]) ?: null;
}

// Fresh database: the marker is written by the first initialize().
assert_not_null(marker_row(), 'a fresh database carries the marker after initialize()');

make_store('store_swap_mode', 'https://mint.example');
make_store('store_ln_mode', 'https://mint.example');
make_store('store_legacy_mode', 'https://mint.example');
Database::update('stores', ['auto_melt_use_swap' => SwapAutoMelt::FORCE_SWAP, 'auto_melt_enabled' => 1, 'auto_melt_threshold' => 7777], 'id = ?', ['store_swap_mode']);
Database::update('stores', ['auto_melt_use_swap' => SwapAutoMelt::FORCE_LIGHTNING], 'id = ?', ['store_ln_mode']);
Database::update('stores', ['auto_melt_use_swap' => SwapAutoMelt::INHERIT], 'id = ?', ['store_legacy_mode']);

// With the marker present, initialize() leaves the swap-mode store alone
// (this is the "future provider put it back on purpose" case).
Database::initialize();
assert_eq(SwapAutoMelt::FORCE_SWAP, mode_of('store_swap_mode'), 'marker present → no flip');

// Simulate an install upgrading from before the marker existed.
Database::delete('config', 'key = ?', [MARKER]);
assert_null(marker_row(), 'marker removed');
Database::initialize();

assert_eq(SwapAutoMelt::FORCE_LIGHTNING, mode_of('store_swap_mode'), 'swap-mode store moved to Lightning');
assert_eq(SwapAutoMelt::FORCE_LIGHTNING, mode_of('store_ln_mode'), 'Lightning-mode store untouched');
assert_eq(SwapAutoMelt::INHERIT, mode_of('store_legacy_mode'), 'legacy -1 row untouched (resolves to Lightning already)');
$row = Database::fetchOne("SELECT auto_melt_enabled, auto_melt_threshold FROM stores WHERE id = ?", ['store_swap_mode']);
assert_eq(1, (int)$row['auto_melt_enabled'], 'enable flag untouched: the store still sweeps, now over Lightning');
assert_eq(7777, (int)$row['auto_melt_threshold'], 'threshold untouched');
$marker = marker_row();
assert_not_null($marker, 'marker written by the migration');
assert_true(is_int(json_decode((string)$marker['value'], true)), 'marker value is the run timestamp');
assert_eq('lightning', SwapAutoMelt::modeForStore(Config::getStore('store_swap_mode')), 'cron now resolves the Lightning sweep for it');

// Idempotent: running again with the marker present flips nothing new.
Database::update('stores', ['auto_melt_use_swap' => SwapAutoMelt::FORCE_SWAP], 'id = ?', ['store_swap_mode']);
Database::initialize();
assert_eq(SwapAutoMelt::FORCE_SWAP, mode_of('store_swap_mode'), 'second run is a no-op');

echo "OK test_swap_cashout_mode_migration\n";
