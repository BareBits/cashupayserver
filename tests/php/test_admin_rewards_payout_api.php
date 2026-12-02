<?php
/**
 * admin.php — the operator's rewards payout (RewardsWithdraw::adminPayout),
 * over real HTTP (php -S + cookie jar). The store's mint is the signing lib
 * stub (a REAL melt); the customer's wallet is the mock LUD-16 host.
 *
 *   1. GET ?api=rewards_accounts: each store carries `withdrawLive`, each
 *      account `devices` (how many browsers may self-withdraw).
 *   2. GET ?api=rewards_payout_offer: the account's balance, the mint-capped
 *      maximum with the store's minimum IGNORED, the device count; 404 for an
 *      unknown account; a store admin is refused on a store they do not hold.
 *   3. POST rewards_payout: refused without login (401/302) and without CSRF;
 *      404 unknown account; 400 while customer withdrawals are off; 400 bad
 *      destination / above balance; a store admin on another store → 403.
 *   4. A payout BELOW the store's minimum goes through: 200 with the paid
 *      amount and the new balance; the account is debited; the
 *      rewards_withdrawals row has no invoice; the admin log line names the
 *      operator; one melt at the mint, one LNURL callback.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
require __DIR__ . '/lib_mint_stub.php';
require __DIR__ . '/mock_lnurl_host.php';
require __DIR__ . '/http_driver.php';
define('CASHUPAY_IN_CRON', true);
$dataDir = fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/auth.php';
require_once dirname(__DIR__, 2) . '/app/includes/invoice.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_withdraw.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_device.php';

Auth::setAdminPassword('admin-pw-1234');
Config::set('allow_private_endpoints', true);
Config::set('fee_tracking_start_at', time() + 86400 * 365);
Config::set('last_external_cron_at', time());

$stub = lib_mint_stub_start();
$lnurl = start_mock_lnurl_host();

make_store('s_pay', $stub['url']);
Database::update('stores', ['name' => 'Pay shop'], 'id = ?', ['s_pay']);
Invoice::bindStoreSeed('s_pay', $stub['url'], 'sat', Invoice::SEED_NEW);
Invoice::forgetWallets();
lib_stub_fund($stub, Invoice::getWalletForStore('s_pay'), 1024);
Rewards::setStoreSettings('s_pay', true, 5.0);
Rewards::setWithdrawSettings('s_pay', true, 100 * Rewards::MICRO, 0); // minimum 100 sats
make_store('s_other', $stub['url']);
Database::update('stores', ['name' => 'Other shop'], 'id = ?', ['s_other']);
Rewards::setStoreSettings('s_other', true, 5.0);
make_store('s_off', $stub['url']);
Database::update('stores', ['name' => 'Switch off'], 'id = ?', ['s_off']);
Rewards::setStoreSettings('s_off', true, 5.0);

$alice = Rewards::getOrCreateAccount('s_pay', 'Alice');
Rewards::credit($alice['id'], 'seed_alice', 300 * Rewards::MICRO, 'sat');
RewardsDevice::enroll($alice['id'], RewardsDevice::hashSecret(str_repeat('ab', 32)));
RewardsDevice::enroll($alice['id'], RewardsDevice::hashSecret(str_repeat('cd', 32)));
$carol = Rewards::getOrCreateAccount('s_off', 'Carol');
Rewards::credit($carol['id'], 'seed_carol', 300 * Rewards::MICRO, 'sat');
$dave = Rewards::getOrCreateAccount('s_other', 'Dave');
Rewards::credit($dave['id'], 'seed_dave', 50 * Rewards::MICRO, 'sat');
Auth::createUser('shopadmin', 'shopadminpw1', Auth::ROLE_STORE_ADMIN, ['s_other']);

// The stub answers the single melt quote of this test with q_admin (20 sats).
lib_mint_stub_script($stub, ['overrides' => ['POST /v1/melt/quote/bolt11' => ['status' => 200, 'body' => [
    'quote' => 'q_admin', 'amount' => 20, 'fee_reserve' => 2, 'unit' => 'sat', 'state' => 'UNPAID', 'expiry' => time() + 600,
]]], 'melt_fee' => 1], false);
lib_stub_melt_quote($stub, 'q_admin', 20, 2);

$srv = HttpDriver::start($dataDir, ['CASHU_LNURL_URL_TEMPLATE' => $lnurl['url_template']]);
function login(HttpDriver $srv, string $user, string $pw): string {
    $r = $srv->post('/admin.php', ['action' => 'login', 'username' => $user, 'password' => $pw]);
    assert_eq(200, $r['status'], "$user login: " . $r['body']);
    return json_decode($r['body'], true)['csrfToken'] ?? '';
}
function post_json(HttpDriver $srv, string $tok, array $post, int $expect): array {
    $r = $srv->post('/admin.php', $post, $tok !== '' ? ['X-CSRF-Token' => $tok] : []);
    assert_eq($expect, $r['status'], json_encode($post) . ' -> ' . $r['status'] . ' ' . substr($r['body'], 0, 300));
    return json_decode($r['body'], true) ?? [];
}
function get_json(HttpDriver $srv, string $path, int $expect = 200): array {
    $r = $srv->get($path);
    assert_eq($expect, $r['status'], "GET $path -> " . substr($r['body'], 0, 300));
    return json_decode($r['body'], true) ?? [];
}
function balance(string $id): int { return (int)Rewards::getAccountById($id)['balance_micro']; }

// ---------- 3a. no login ----------
$r = $srv->post('/admin.php', ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'alice@wallet.test', 'amount' => '20']);
assert_true(in_array($r['status'], [401, 302, 403], true), 'no login → refused: ' . $r['status']);
assert_eq(300 * Rewards::MICRO, balance($alice['id']), 'nothing moved');

$tok = login($srv, 'admin', 'admin-pw-1234');

// ---------- 1. rewards_accounts carries withdrawLive + devices ----------
$j = get_json($srv, '/admin.php?api=rewards_accounts&store_id=__all__');
$stores = [];
foreach ($j['stores'] as $s) { $stores[$s['id']] = $s; }
assert_eq([true, false, false], [$stores['s_pay']['withdrawLive'], $stores['s_other']['withdrawLive'], $stores['s_off']['withdrawLive']], 'withdrawLive per store');
$byName = [];
foreach ($j['accounts'] as $a) { $byName[$a['username']] = $a; }
assert_eq([2, 0, 0], [$byName['Alice']['devices'], $byName['Carol']['devices'], $byName['Dave']['devices']], 'device counts per account');

// ---------- 2. rewards_payout_offer ----------
$o = get_json($srv, '/admin.php?api=rewards_payout_offer&account_id=' . rawurlencode($alice['id']));
assert_eq(['Alice', 's_pay', 'Pay shop', true, true, 'sat', true, '300 sats', '300', '300 sats', '100 sats', 2],
    [$o['username'], $o['storeId'], $o['storeName'], $o['withdrawLive'], $o['available'], $o['currency'], $o['satCurrency'],
     $o['balanceDisplay'], $o['maxAmount'], $o['maxDisplay'], $o['minDisplay'], $o['devices']], 'offer for Alice: whole balance, minimum shown but not applied');
// Dave's 50 sats sit under no minimum problem either (store without withdrawals): offered figures but not live.
$o = get_json($srv, '/admin.php?api=rewards_payout_offer&account_id=' . rawurlencode($dave['id']));
assert_eq([false, '50 sats'], [$o['withdrawLive'], $o['balanceDisplay']], 'store without withdrawals: not live');
get_json($srv, '/admin.php?api=rewards_payout_offer&account_id=rwa_nope', 404);
get_json($srv, '/admin.php?api=rewards_payout_offer', 404);

// ---------- 3b. refusals ----------
post_json($srv, '', ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'alice@wallet.test', 'amount' => '20'], 403); // no CSRF
$j = post_json($srv, $tok, ['action' => 'rewards_payout', 'account_id' => 'rwa_nope', 'destination' => 'alice@wallet.test', 'amount' => '20'], 404);
assert_eq(RewardsWithdraw::ERR_ADMIN_NO_ACCOUNT, $j['error'], 'unknown account');
$j = post_json($srv, $tok, ['action' => 'rewards_payout', 'account_id' => $carol['id'], 'destination' => 'carol@wallet.test', 'amount' => '20'], 400);
assert_eq(RewardsWithdraw::ERR_ADMIN_OFF, $j['error'], 'customer withdrawals off → refused');
$j = post_json($srv, $tok, ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'nonsense', 'amount' => '20'], 400);
assert_eq(RewardsWithdraw::ERR_DESTINATION, $j['error'], 'bad destination');
$j = post_json($srv, $tok, ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'alice@wallet.test', 'amount' => '301'], 400);
assert_eq(RewardsWithdraw::ERR_ADMIN_OVER_BALANCE, $j['error'], 'above the balance');
$j = post_json($srv, $tok, ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'alice@wallet.test', 'amount' => ''], 400);
assert_eq(RewardsWithdraw::ERR_AMOUNT, $j['error'], 'blank amount');
assert_eq([300 * Rewards::MICRO, 300 * Rewards::MICRO], [balance($alice['id']), balance($carol['id'])], 'refusals move nothing');
assert_eq(0, count(lib_mint_stub_requests_for($stub, 'POST /v1/melt/quote/bolt11')), 'mint never asked');
assert_eq(0, mock_lnurl_calls($lnurl['dir']), 'wallet never asked');
assert_eq([], Database::fetchAll("SELECT * FROM rewards_withdrawals"), 'no withdrawal rows');

// ---------- 4. below the minimum, paid ----------
$logBefore = (int)Database::fetchOne("SELECT COUNT(*) AS c FROM admin_event_log WHERE category = 'rewards'")['c'];
$j = post_json($srv, $tok, ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'alice@wallet.test', 'amount' => '20'], 200);
assert_eq(['success' => true, 'paid' => ['display' => '20 sats', 'sats' => 20, 'destinationType' => 'lnaddress', 'destination' => 'alice@wallet.test'], 'balanceDisplay' => '280 sats'],
    $j, 'paid answer');
assert_eq(280 * Rewards::MICRO, balance($alice['id']), 'debited 20 sats');
$row = Database::fetchOne("SELECT * FROM rewards_withdrawals ORDER BY created_at DESC LIMIT 1");
assert_eq(['paid', 20, null, $alice['id'], 's_pay'], [$row['status'], (int)$row['amount_sats'], $row['invoice_id'], $row['account_id'], $row['store_id']], 'row: paid, no invoice');
assert_eq(1, count(lib_mint_stub_requests_for($stub, 'POST /v1/melt/bolt11')), 'one melt at the mint');
assert_eq(1, mock_lnurl_calls($lnurl['dir']), 'one LNURL callback');
assert_eq($logBefore + 1, (int)Database::fetchOne("SELECT COUNT(*) AS c FROM admin_event_log WHERE category = 'rewards'")['c'], 'one admin log line');
$log = Database::fetchOne("SELECT * FROM admin_event_log WHERE category = 'rewards' ORDER BY id DESC LIMIT 1");
assert_eq(['payout', 'Alice', 's_pay', null], [$log['context'], $log['label'], $log['store_id'], $log['invoice_id']], 'log facts');
assert_true(str_contains((string)$log['message'], 'by admin'), 'log names the operator: ' . $log['message']);
$j = get_json($srv, '/admin.php?api=rewards_accounts&store_id=s_pay');
assert_eq(['280 sats', '20'], [$j['accounts'][0]['balanceDisplay'], $j['accounts'][0]['withdrawn']], 'list reflects the payout');

// ---------- 3c. store admin scope ----------
$srv->newSession();
$tok2 = login($srv, 'shopadmin', 'shopadminpw1');
post_json($srv, $tok2, ['action' => 'rewards_payout', 'account_id' => $alice['id'], 'destination' => 'alice@wallet.test', 'amount' => '20'], 403);
get_json($srv, '/admin.php?api=rewards_payout_offer&account_id=' . rawurlencode($alice['id']), 403);
$o = get_json($srv, '/admin.php?api=rewards_payout_offer&account_id=' . rawurlencode($dave['id']));
assert_eq('Dave', $o['username'], 'store admin reads an account of a store they hold');
$j = post_json($srv, $tok2, ['action' => 'rewards_payout', 'account_id' => $dave['id'], 'destination' => 'dave@wallet.test', 'amount' => '20'], 400);
assert_eq(RewardsWithdraw::ERR_ADMIN_OFF, $j['error'], 'their store has customer withdrawals off');
assert_eq(280 * Rewards::MICRO, balance($alice['id']), 'Alice untouched by the store admin');

echo "test_admin_rewards_payout_api: ok\n";
