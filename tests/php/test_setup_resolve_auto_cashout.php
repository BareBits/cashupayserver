<?php
/**
 * SetupFlow::resolveAutoCashout — which rail sweeps the mint balance.
 *
 * Called at the end of the rail screens (so a Back through the Lightning
 * screen cannot leave a stale answer): a Lightning destination enables the
 * Lightning sweep, anything else leaves auto-cashout off. The on-chain sweep
 * (a submarine swap to the store's xpub) is never chosen any more — no swap
 * provider is registered since Zeus and Boltz suspended service in August
 * 2026 — even for the store shape that used to pick it (mint + swaps flag +
 * xpub), and the mode column is always written as the Lightning mode.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/config.php';
require_once dirname(__DIR__, 2) . '/app/includes/setup_flow.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/config.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/auto_melt.php';
require_once dirname(__DIR__, 2) . '/app/includes/swap/factory.php';

const XPUB = 'xpub6CUGRUonZSQ4TWtTMmzXdrXDtypWKiKrhko4egpiMZbpiaQL2jkwSB1ic';

assert_false(SwapProviderFactory::hasProviders(), 'precondition: the stock install registers no swap provider');

/** @return array{enabled:int, useSwap:int} */
function melt_state(string $storeId): array {
    $row = Database::fetchOne(
        "SELECT auto_melt_enabled, auto_melt_use_swap FROM stores WHERE id = ?",
        [$storeId]
    );
    return ['enabled' => (int)$row['auto_melt_enabled'], 'useSwap' => (int)$row['auto_melt_use_swap']];
}

function give_xpub(string $storeId): void {
    Database::update('stores', [
        'onchain_address_mode' => 'xpub',
        'onchain_xpub' => XPUB,
    ], 'id = ?', [$storeId]);
}

// --- 1. A Lightning destination enables the Lightning sweep ---------------

make_store('store_ln', 'https://mint.example');
give_xpub('store_ln');
SwapsConfig::setStoreOverride('store_ln', SwapsConfig::FORCE_ON);
StoreLnAddresses::replaceForStore('store_ln', ['merchant@strike.me']);

assert_eq('lightning', SetupFlow::resolveAutoCashout('store_ln'), 'a Lightning address enables the sweep');
assert_eq(
    ['enabled' => 1, 'useSwap' => SwapAutoMelt::FORCE_LIGHTNING],
    melt_state('store_ln'),
    'Lightning mode is forced, not left to inherit'
);

// A CLINK noffer counts as a destination just like an LNURL address does.
make_store('store_noffer', 'https://mint.example');
StoreLnAddresses::replaceForStore('store_noffer', [[
    'address' => 'noffer1qvqsyqjqxuurvwpcxc6rvvrxxsurqep5vfjk2wf4v33nsenrxumnyvesxfnrswfkvycrw'
        . 'dp3x93xydf5xg6rzce4vv6xgdfh8quxgct9x5erxvspremhxue69uhhgetnwskhyetvv9ujumrfv'
        . 'a58gmnfdenjuur4vgqzpccxc30wpf78wf2q78wg3vq008fd8ygtl4qy06gstpye3h5unc47xmee6z',
    'type' => StoreLnAddresses::TYPE_NOFFER,
]]);
assert_eq('lightning', SetupFlow::resolveAutoCashout('store_noffer'), 'a noffer is a payout destination too');

// --- 2. The store shape that used to sweep via a swap now stays off -------
// Mint + swaps flag + xpub, no Lightning destination: there is no provider to
// run the swap, so auto-cashout is off and the mode column is Lightning (the
// cron's SwapAutoMelt::modeForStore must agree, so nothing ever tries a swap).

make_store('store_swap', 'https://mint.example');
give_xpub('store_swap');
SwapsConfig::setStoreOverride('store_swap', SwapsConfig::FORCE_ON);

assert_eq('off', SetupFlow::resolveAutoCashout('store_swap'), 'mint + swaps flag + xpub no longer sweeps on-chain');
assert_eq(
    ['enabled' => 0, 'useSwap' => SwapAutoMelt::FORCE_LIGHTNING],
    melt_state('store_swap'),
    'auto-cashout off, mode column written as Lightning'
);
assert_eq(
    'lightning',
    SwapAutoMelt::modeForStore(Config::getStore('store_swap')),
    'the persisted state never resolves to a swap sweep at cron time'
);

// A row that somehow still carries the swap mode is rewritten on resolve.
Database::update('stores', ['auto_melt_use_swap' => SwapAutoMelt::FORCE_SWAP], 'id = ?', ['store_swap']);
SetupFlow::resolveAutoCashout('store_swap');
assert_eq(SwapAutoMelt::FORCE_LIGHTNING, melt_state('store_swap')['useSwap'], 'a stale swap mode is overwritten');

// --- 3. Every other shape without a Lightning destination is off too ------

make_store('store_no_swaps', 'https://mint.example');
give_xpub('store_no_swaps');
SwapsConfig::setStoreOverride('store_no_swaps', SwapsConfig::FORCE_OFF);
assert_eq('off', SetupFlow::resolveAutoCashout('store_no_swaps'), 'no Lightning destination means nowhere to sweep');
assert_eq(0, melt_state('store_no_swaps')['enabled'], 'auto-cashout is disabled');

make_store('store_no_xpub', 'https://mint.example');
SwapsConfig::setStoreOverride('store_no_xpub', SwapsConfig::FORCE_ON);
assert_eq('off', SetupFlow::resolveAutoCashout('store_no_xpub'), 'no on-chain destination: off');

make_store('store_static', 'https://mint.example');
Database::update('stores', [
    'onchain_address_mode' => 'static',
    'onchain_static_address' => 'bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4',
], 'id = ?', ['store_static']);
SwapsConfig::setStoreOverride('store_static', SwapsConfig::FORCE_ON);
assert_eq('off', SetupFlow::resolveAutoCashout('store_static'), 'a static address: off');

make_store('store_no_mint');
Database::update('stores', ['mint_url' => null], 'id = ?', ['store_no_mint']);
give_xpub('store_no_mint');
assert_eq('off', SetupFlow::resolveAutoCashout('store_no_mint'), 'no mint: off');

make_store('store_no_seed', 'https://mint.example');
Database::update('stores', ['seed_phrase' => null], 'id = ?', ['store_no_seed']);
give_xpub('store_no_seed');
assert_eq('off', SetupFlow::resolveAutoCashout('store_no_seed'), 'a mint without a seed: off');

// --- 4. Re-running is idempotent and reflects the current state ----------
// The wizard calls this once, but going Back and re-answering must not leave
// a stale rail behind.

assert_eq('off', SetupFlow::resolveAutoCashout('store_no_swaps'), 'repeat call is stable');
SwapsConfig::setStoreOverride('store_no_swaps', SwapsConfig::FORCE_ON);
assert_eq(
    'off',
    SetupFlow::resolveAutoCashout('store_no_swaps'),
    'turning the swaps flag on later changes nothing: there is no provider to sweep through'
);
StoreLnAddresses::replaceForStore('store_no_swaps', ['later@strike.me']);
assert_eq(
    'lightning',
    SetupFlow::resolveAutoCashout('store_no_swaps'),
    'adding a Lightning destination later enables the Lightning sweep'
);

// --- 5. Unknown store ids are inert --------------------------------------

assert_eq('off', SetupFlow::resolveAutoCashout('store_missing'), 'an unknown store resolves to off');

echo "ok\n";
