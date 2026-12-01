<?php
/**
 * admin.php — the rewards withdrawals half (includes/rewards_withdraw.php),
 * over real HTTP (php -S + cookie jar):
 *
 *   1. POST save_rewards_settings with the withdrawal fields: refused with
 *      needsMint on a store without a mint (nothing saved); refused while
 *      rewards are off; validation refusals (fractional sats, bad reserve)
 *      save nothing — not even the rewards half; a valid save persists
 *      switch + minimum (in the rewards currency) + reserve and echoes them;
 *      a save WITHOUT the withdrawal fields (wizard / inline enable) leaves
 *      them untouched; the fiat store takes a two-decimal minimum.
 *   2. GET ?api=dashboard carries the `rewards` withdrawal facts (switch,
 *      live flag, minimum, reserve, mint balance, mintConfigured).
 *   3. GET ?api=rewards_accounts rows carry `withdrawn`; the CSV has the
 *      Withdrawn column.
 *   4. Store admin scope: a store admin may save the settings of a granted
 *      store, not of another one.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
require __DIR__ . '/http_driver.php';
$dataDir = fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/auth.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_withdraw.php';

use Cashu\Proof;
use Cashu\WalletStorage;

Auth::setAdminPassword('admin-pw-1234');
Config::set('allow_private_endpoints', false);
Config::set('last_external_cron_at', time());
Config::set('rate_usd', ['rate' => 100000.0, 'timestamp' => time(), 'provider' => 'stub']);
Config::set('rate_lastgood_usd', ['rate' => 100000.0, 'timestamp' => time(), 'provider' => 'stub']);

make_store('store_w_sat', 'https://mint.example');
Database::update('stores', ['name' => 'Sat shop', 'default_currency' => 'sat'], 'id = ?', ['store_w_sat']);
make_store('store_w_usd', 'https://mint-usd.example');
Database::update('stores', ['name' => 'Dollar shop', 'default_currency' => 'USD'], 'id = ?', ['store_w_usd']);
make_store('store_w_nomint', null);
Database::update('stores', ['name' => 'Mintless', 'default_currency' => 'sat'], 'id = ?', ['store_w_nomint']);
Rewards::setStoreSettings('store_w_nomint', true, 1.0);
Rewards::setStoreSettings('store_w_usd', true, 2.0);
// 3,000 sats sit in the sat store's mint wallet (offline read by the dashboard).
(new WalletStorage(Database::getDbPath(), 'https://mint.example', 'sat'))->storeProofs([
    new Proof('00ad268c4d1f5826', 3000, bin2hex(random_bytes(16)), '02' . str_repeat('00', 32)),
]);
$alice = Rewards::getOrCreateAccount('store_w_usd', 'Alice');
Rewards::credit($alice['id'], 'inv_seed_alice', 2500000, 'USD');
Rewards::debitWithdrawal($alice['id'], 'rww_seed', 1000000, 'USD'); // withdrawn 1.00, balance 1.50
Auth::createUser('shopadmin', 'shopadminpw1', Auth::ROLE_STORE_ADMIN, ['store_w_usd']);

$srv = HttpDriver::start($dataDir);
function login(HttpDriver $srv, string $user, string $pw): string {
    $r = $srv->post('/admin.php', ['action' => 'login', 'username' => $user, 'password' => $pw]);
    assert_eq(200, $r['status'], "$user login: " . $r['body']);
    return json_decode($r['body'], true)['csrfToken'] ?? '';
}
function post_json(HttpDriver $srv, string $tok, array $post, int $expect): array {
    $r = $srv->post('/admin.php', $post, ['X-CSRF-Token' => $tok]);
    assert_eq($expect, $r['status'], json_encode($post) . ' -> ' . substr($r['body'], 0, 300));
    return json_decode($r['body'], true) ?? [];
}
function get_json(HttpDriver $srv, string $path, int $expect = 200): array {
    $r = $srv->get($path);
    assert_eq($expect, $r['status'], "GET $path -> " . substr($r['body'], 0, 300));
    return json_decode($r['body'], true) ?? [];
}
function wsettings(string $storeId): array { return Rewards::withdrawSettingsFromRow(Config::getStore($storeId)); }

$tok = login($srv, 'admin', 'admin-pw-1234');

// ---------- 1. save_rewards_settings ----------
// No mint: refused with the needsMint flag, nothing saved (rewards half included).
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_nomint', 'enabled' => '1', 'percent' => '3',
    'withdraw_enabled' => '1', 'withdraw_min' => '10', 'reserve_sats' => '1000'], 400);
assert_eq(true, $j['needsMint'] ?? null, 'needsMint flag');
assert_true(str_contains((string)$j['error'], 'Cashu mint'), 'error names the mint: ' . $j['error']);
assert_eq(1.0, (float)Config::getStore('store_w_nomint')['rewards_percent'], 'rewards half not saved either');
assert_eq(['enabled' => false, 'minMicro' => 0, 'reserveSats' => 0], wsettings('store_w_nomint'), 'nothing saved');
// Rewards off + withdrawals on: refused.
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '0', 'percent' => '1',
    'withdraw_enabled' => '1', 'withdraw_min' => '', 'reserve_sats' => ''], 400);
assert_true(str_contains((string)$j['error'], 'Enable rewards'), 'needs rewards on: ' . $j['error']);
assert_false(isset($j['needsMint']), 'not a mint problem');
// Validation refusals save nothing at all.
foreach ([
    ['withdraw_min' => '12.5', 'reserve_sats' => '100', 'what' => 'fractional sats minimum'],
    ['withdraw_min' => '10', 'reserve_sats' => '12.5', 'what' => 'fractional reserve'],
    ['withdraw_min' => 'abc', 'reserve_sats' => '', 'what' => 'letters'],
    ['withdraw_min' => '-5', 'reserve_sats' => '', 'what' => 'negative'],
] as $bad) {
    $j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '1', 'percent' => '2',
        'withdraw_enabled' => '1', 'withdraw_min' => $bad['withdraw_min'], 'reserve_sats' => $bad['reserve_sats']], 400);
    assert_true($j['error'] !== '', $bad['what'] . ' refused');
    assert_false(Rewards::forStore('store_w_sat')['enabled'], $bad['what'] . ': rewards half not saved');
    assert_eq(['enabled' => false, 'minMicro' => 0, 'reserveSats' => 0], wsettings('store_w_sat'), $bad['what'] . ': nothing saved');
}
// Valid save.
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '1', 'percent' => '2',
    'withdraw_enabled' => '1', 'withdraw_min' => '250', 'reserve_sats' => '5000'], 200);
assert_eq(['enabled' => true, 'percent' => 2, 'currency' => 'sat', 'live' => true,
    'withdrawEnabled' => true, 'withdrawLive' => true, 'withdrawMinMicro' => 250 * Rewards::MICRO, 'reserveSats' => 5000], $j['settings'], 'settings echoed');
assert_eq(['enabled' => true, 'minMicro' => 250 * Rewards::MICRO, 'reserveSats' => 5000], wsettings('store_w_sat'), 'persisted');
// A save without the withdrawal fields leaves them alone.
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '1', 'percent' => '2.5'], 200);
assert_eq(['enabled' => true, 'minMicro' => 250 * Rewards::MICRO, 'reserveSats' => 5000], wsettings('store_w_sat'), 'untouched by a rewards-only save');
assert_eq(2.5, $j['settings']['percent'], 'percent updated');
// Switch off keeps the stored figures (the reserve becomes inert).
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '1', 'percent' => '2.5',
    'withdraw_enabled' => '0', 'withdraw_min' => '250', 'reserve_sats' => '5000'], 200);
assert_eq(['enabled' => false, 'minMicro' => 250 * Rewards::MICRO, 'reserveSats' => 5000], wsettings('store_w_sat'), 'off, figures kept');
assert_false($j['settings']['withdrawLive'], 'not live');
post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '1', 'percent' => '2.5',
    'withdraw_enabled' => '1', 'withdraw_min' => '250', 'reserve_sats' => '5000'], 200);
// Fiat store: two-decimal minimum in USD.
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_usd', 'enabled' => '1', 'percent' => '2',
    'withdraw_enabled' => '1', 'withdraw_min' => '1.25', 'reserve_sats' => '0'], 200);
assert_eq(1250000, $j['settings']['withdrawMinMicro'], 'fiat minimum 1.25 USD in micro');
$j = post_json($srv, $tok, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_usd', 'enabled' => '1', 'percent' => '2',
    'withdraw_enabled' => '1', 'withdraw_min' => '1.234', 'reserve_sats' => '0'], 400);
assert_true(str_contains((string)$j['error'], 'decimal'), 'three decimals refused on a fiat store');

// ---------- 2. dashboard payload ----------
$d = get_json($srv, '/admin.php?api=dashboard&store_id=store_w_sat');
$rw = $d['rewards'];
assert_eq([true, true, '250', 'sat', 5000, 5000, true, 3000, '0 sats'],
    [$rw['withdrawEnabled'], $rw['withdrawLive'], $rw['withdrawMin'], $rw['withdrawMinCurrency'], $rw['reserveSats'],
     $rw['reserveActiveSats'], $rw['mintConfigured'], $rw['mintBalanceSats'], $rw['withdrawnDisplay']], 'sat store withdrawal facts');
$d = get_json($srv, '/admin.php?api=dashboard&store_id=store_w_usd');
$rw = $d['rewards'];
assert_eq([true, '1.25', 'USD', 0, '1.00 USD'], [$rw['withdrawEnabled'], $rw['withdrawMin'], $rw['withdrawMinCurrency'], $rw['reserveSats'], $rw['withdrawnDisplay']], 'fiat store facts');
$d = get_json($srv, '/admin.php?api=dashboard&store_id=store_w_nomint');
assert_eq([false, false, 0], [$d['rewards']['mintConfigured'], $d['rewards']['withdrawLive'], $d['rewards']['mintBalanceSats']], 'mintless store facts');

// ---------- 3. accounts list + CSV ----------
$j = get_json($srv, '/admin.php?api=rewards_accounts&store_id=store_w_usd');
assert_eq(['1.00', 1000000, '1.50'], [$j['accounts'][0]['withdrawn'], $j['accounts'][0]['withdrawnMicro'], $j['accounts'][0]['balance']], 'row carries withdrawn');
$r = $srv->get('/admin.php?api=export_rewards_csv&store_id=store_w_usd');
assert_eq(200, $r['status'], 'csv');
$lines = array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $r['body'])), fn($l) => trim($l) !== ''));
$head = str_getcsv($lines[0], ',', '"', '');
assert_eq('Withdrawn', $head[7], 'Withdrawn column after Spent');
$row = str_getcsv($lines[1], ',', '"', '');
assert_eq(['Alice', '1.500000', '1.000000'], [$row[1], $row[3], $row[7]], 'Alice balance + withdrawn cells');

// ---------- 4. store admin scope ----------
$srv->newSession();
$tok2 = login($srv, 'shopadmin', 'shopadminpw1');
$j = post_json($srv, $tok2, ['action' => 'save_rewards_settings', 'store_id' => 'store_w_usd', 'enabled' => '1', 'percent' => '2',
    'withdraw_enabled' => '1', 'withdraw_min' => '2', 'reserve_sats' => '700'], 200);
assert_eq([2000000, 700], [$j['settings']['withdrawMinMicro'], $j['settings']['reserveSats']], 'store admin saves a granted store');
$r = $srv->post('/admin.php', ['action' => 'save_rewards_settings', 'store_id' => 'store_w_sat', 'enabled' => '1', 'percent' => '2',
    'withdraw_enabled' => '0', 'withdraw_min' => '', 'reserve_sats' => ''], ['X-CSRF-Token' => $tok2]);
assert_eq(403, $r['status'], 'store admin cannot touch another store: ' . $r['body']);
assert_eq(['enabled' => true, 'minMicro' => 250 * Rewards::MICRO, 'reserveSats' => 5000], wsettings('store_w_sat'), 'other store untouched');

echo "test_admin_rewards_withdraw_api: ok\n";
