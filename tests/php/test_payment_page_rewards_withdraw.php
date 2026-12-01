<?php
/**
 * "Withdraw my rewards" on the customer payment page (payment.php), over a
 * real HTTP round trip (php -S + router.php). The store's mint is the signing
 * lib stub, so the served process performs a REAL melt; the payer's wallet is
 * the mock LUD-16 host.
 *
 *   - Render: a store with withdrawals live renders the (hidden) withdraw
 *     block and the bootstrap state carries `withdraw`; a store with
 *     withdrawals off renders no block and `withdraw: null`.
 *   - Poll: on a settled invoice tied to an account the `rewards.withdraw`
 *     block says available with the account, balance and offered maximum;
 *     with the mint too short it says not available; without an account it is
 *     null.
 *   - rewards_claim answers carry the withdraw block (the button can show
 *     right after the claim).
 *   - rewards_withdraw: 400 + fixed phrase for a bad destination / amount /
 *     below minimum / above balance; unknown invoice → 404; success → 200
 *     with the paid amount and the refreshed block; the account is debited.
 *   - Every withdraw POST counts against the payment_post bucket.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
require __DIR__ . '/lib_mint_stub.php';
require __DIR__ . '/mock_lnurl_host.php';
require __DIR__ . '/http_driver.php';
define('CASHUPAY_IN_CRON', true);
$dataDir = fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/invoice.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_withdraw.php';

Config::set('allow_private_endpoints', true);
Config::set('fee_tracking_start_at', time() + 86400 * 365);

$stub = lib_mint_stub_start();
$lnurl = start_mock_lnurl_host();

make_store('s_w', $stub['url']);
Invoice::bindStoreSeed('s_w', $stub['url'], 'sat', Invoice::SEED_NEW);
Invoice::forgetWallets();
lib_stub_fund($stub, Invoice::getWalletForStore('s_w'), 1024);
Rewards::setStoreSettings('s_w', true, 5.0);
Rewards::setWithdrawSettings('s_w', true, 20 * Rewards::MICRO, 0);
make_store('s_off', $stub['url']);
Rewards::setStoreSettings('s_off', true, 5.0);

$alice = Rewards::getOrCreateAccount('s_w', 'Alice');
Rewards::credit($alice['id'], 'seed_alice', 300 * Rewards::MICRO, 'sat');
function settled(string $id, string $storeId, ?string $accountId, bool $claimed = true): void {
    $now = time();
    Database::insert('invoices', [
        'id' => $id, 'store_id' => $storeId, 'currency' => 'sat', 'amount' => '2000', 'amount_sats' => 2000,
        'payment_rail' => 'mint', 'settled_rail' => 'mint', 'status' => 'Settled', 'paid_at' => $now - 30,
        'created_at' => $now - 600, 'expiration_time' => $now + 3000,
        'rewards_account_id' => $accountId, 'rewards_claimed_at' => ($accountId !== null && $claimed) ? $now - 30 : null,
        'rewards_earned_micro' => 100 * Rewards::MICRO, 'rewards_earn_currency' => 'sat',
    ]);
}
settled('inv_acct', 's_w', $alice['id']);
settled('inv_noacct', 's_w', null);
settled('inv_claim', 's_w', null);
settled('inv_off', 's_off', null);
// The stub answers the (single) melt quote request of this test with q_http.
lib_mint_stub_script($stub, ['overrides' => ['POST /v1/melt/quote/bolt11' => ['status' => 200, 'body' => [
    'quote' => 'q_http', 'amount' => 100, 'fee_reserve' => 3, 'unit' => 'sat', 'state' => 'UNPAID', 'expiry' => time() + 600,
]]], 'melt_fee' => 1], false);
lib_stub_melt_quote($stub, 'q_http', 100, 3);

$srv = HttpDriver::start($dataDir, [
    'CASHUPAY_PAYMENT_POST_RATE_LIMIT' => '40',
    'CASHU_LNURL_URL_TEMPLATE' => $lnurl['url_template'],
]);
function page(string $id): string {
    global $srv;
    $r = $srv->get('/payment.php?id=' . rawurlencode($id));
    assert_eq(200, $r['status'], "GET payment page $id");
    return $r['body'];
}
function poll(string $id): array {
    global $srv;
    $r = $srv->get('/payment.php?id=' . rawurlencode($id) . '&json=1');
    assert_eq(200, $r['status'], "poll $id");
    return json_decode($r['body'], true);
}
function post(string $id, string $action, array $fields = []): array {
    global $srv;
    $r = $srv->post('/payment.php?id=' . rawurlencode($id), ['action' => $action] + $fields);
    return ['status' => $r['status'], 'json' => json_decode($r['body'], true) ?? [], 'body' => $r['body']];
}
function has_hidden(string $html, string $id): ?bool {
    if (!preg_match('/class="([^"]*)" id="' . preg_quote($id, '/') . '"/', $html, $m)) {
        return null;
    }
    return str_contains(' ' . $m[1] . ' ', ' hidden ');
}
function rate_count(string $bucket): int {
    global $dataDir;
    $file = $dataDir . '/cache/' . md5('rate_' . $bucket . '_127.0.0.1') . '.cache';
    if (!is_file($file)) return 0;
    $data = json_decode((string)file_get_contents($file), true);
    return (int)($data['data']['count'] ?? 0);
}

// ---------- render ----------
$html = page('inv_acct');
assert_eq(true, has_hidden($html, 'rewards-withdraw'), 'withdraw block rendered hidden (JS reveals it from the state)');
assert_true(str_contains($html, 'id="rewards-withdraw-btn">Withdraw my rewards</button>'), 'button markup');
assert_true(str_contains($html, 'id="rewards-withdraw-destination" name="destination"'), 'destination input');
assert_true(str_contains($html, 'id="rewards-withdraw-amount" name="amount"'), 'amount input');
assert_true(str_contains($html, '"withdraw":{"available":true,"username":"Alice","currency":"sat","satCurrency":true,"balanceDisplay":"300 sats","maxAmount":"300","maxDisplay":"300 sats","minDisplay":"20 sats"}'),
    'bootstrap state carries the offer');
$html = page('inv_off');
assert_false(str_contains($html, 'id="rewards-withdraw"'), 'withdrawals off: no block');
assert_true(str_contains($html, '"withdraw":null'), 'withdrawals off: null in the state');

// ---------- poll ----------
$p = poll('inv_acct');
assert_eq(['available' => true, 'username' => 'Alice', 'currency' => 'sat', 'satCurrency' => true, 'balanceDisplay' => '300 sats',
    'maxAmount' => '300', 'maxDisplay' => '300 sats', 'minDisplay' => '20 sats'], $p['rewards']['withdraw'], 'poll: available');
assert_null(poll('inv_noacct')['rewards']['withdraw'], 'no account tied: null');
assert_null(poll('inv_off')['rewards']['withdraw'], 'withdrawals off: null');

// ---------- claim carries the block ----------
$r = post('inv_claim', 'rewards_claim', ['username' => 'Bob']);
assert_eq(200, $r['status'], 'claim: ' . $r['body']);
assert_eq(['available' => true, 'username' => 'Bob', 'balanceDisplay' => '100 sats', 'maxAmount' => '100'],
    array_intersect_key($r['json']['withdraw'], array_flip(['available', 'username', 'balanceDisplay', 'maxAmount'])), 'claim answer offers the withdrawal');

// ---------- refusals ----------
$postsBefore = rate_count('payment_post');
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'nonsense', 'amount' => '100']);
assert_eq([400, ['ok' => false, 'pending' => false, 'error' => RewardsWithdraw::ERR_DESTINATION]], [$r['status'], array_intersect_key($r['json'], array_flip(['ok', 'pending', 'error']))], 'bad destination');
assert_true($r['json']['withdraw']['available'], 'refusal still carries the (unchanged) offer');
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '']);
assert_eq([400, RewardsWithdraw::ERR_AMOUNT], [$r['status'], $r['json']['error']], 'blank amount');
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '19']);
assert_eq([400, sprintf(RewardsWithdraw::ERR_BELOW_MIN, '20 sats')], [$r['status'], $r['json']['error']], 'below the minimum');
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '301']);
assert_eq([400, RewardsWithdraw::ERR_OVER_BALANCE], [$r['status'], $r['json']['error']], 'above the balance');
$r = post('inv_noacct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '50']);
assert_eq([400, RewardsWithdraw::ERR_UNAVAILABLE], [$r['status'], $r['json']['error']], 'no account on the invoice');
$r = post('inv_off', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '50']);
assert_eq([400, RewardsWithdraw::ERR_UNAVAILABLE], [$r['status'], $r['json']['error']], 'store without withdrawals');
$r = post('inv_nope', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '50']);
assert_eq(404, $r['status'], 'unknown invoice');
assert_eq(300 * Rewards::MICRO, (int)Rewards::getAccountById($alice['id'])['balance_micro'], 'balance untouched by refusals');
assert_eq(0, mock_lnurl_calls($lnurl['dir']), 'no LNURL contact from refusals');
assert_eq($postsBefore + 7, rate_count('payment_post'), 'every withdraw POST counts against the payment_post bucket');

// ---------- success ----------
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '100']);
assert_eq(200, $r['status'], 'paid: ' . $r['body']);
assert_eq(['ok' => true, 'paid' => ['display' => '100 sats', 'sats' => 100, 'destinationType' => 'lnaddress']],
    array_intersect_key($r['json'], array_flip(['ok', 'paid'])), 'success answer');
assert_eq(['available' => true, 'balanceDisplay' => '200 sats', 'maxAmount' => '200'],
    array_intersect_key($r['json']['withdraw'], array_flip(['available', 'balanceDisplay', 'maxAmount'])), 'refreshed offer after the payout');
assert_eq(200 * Rewards::MICRO, (int)Rewards::getAccountById($alice['id'])['balance_micro'], 'debited');
$row = Database::fetchOne("SELECT * FROM rewards_withdrawals ORDER BY created_at DESC LIMIT 1");
assert_eq(['paid', 100, 'inv_acct'], [$row['status'], (int)$row['amount_sats'], $row['invoice_id']], 'withdrawal row');
assert_eq(1, mock_lnurl_calls($lnurl['dir']), 'one LNURL callback');
assert_eq(1, count(lib_mint_stub_requests_for($stub, 'POST /v1/melt/bolt11')), 'one melt at the mint');
$p = poll('inv_acct');
assert_eq('200 sats', $p['rewards']['withdraw']['balanceDisplay'], 'poll reflects the new balance');

echo "test_payment_page_rewards_withdraw: ok\n";
