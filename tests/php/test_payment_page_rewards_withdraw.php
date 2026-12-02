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
 *   - Device binding (RewardsDevice): a browser without the device cookie
 *     sees `deviceBlocked` (balance withheld, the ERR_DEVICE line in the
 *     page) and its withdraw POST is refused with ERR_DEVICE; the claim
 *     sets the cookie (HttpOnly, SameSite=Lax, 400 days) and enrolls the
 *     browser, after which the poll offers the withdrawal; a second browser
 *     stays blocked; an apply stamps the invoice and the applying browser is
 *     enrolled once the invoice is paid; two browsers can both be enrolled.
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
settled('inv_claim2', 's_w', null);
settled('inv_off', 's_off', null);
// Alice's phone (RewardsDevice): the driver's first cookie jar carries it.
$aliceSecret = str_repeat('ab', 32);
RewardsDevice::enroll($alice['id'], RewardsDevice::hashSecret($aliceSecret));
// The stub answers the (single) melt quote request of this test with q_http.
lib_mint_stub_script($stub, ['overrides' => ['POST /v1/melt/quote/bolt11' => ['status' => 200, 'body' => [
    'quote' => 'q_http', 'amount' => 100, 'fee_reserve' => 3, 'unit' => 'sat', 'state' => 'UNPAID', 'expiry' => time() + 600,
]]], 'melt_fee' => 1], false);
lib_stub_melt_quote($stub, 'q_http', 100, 3);

$srv = HttpDriver::start($dataDir, [
    'CASHUPAY_PAYMENT_POST_RATE_LIMIT' => '60',
    'CASHU_LNURL_URL_TEMPLATE' => $lnurl['url_template'],
]);
/** Put a device cookie into the driver's current jar (Netscape format). */
function set_device_cookie(HttpDriver $srv, string $secret): void {
    $jar = (new ReflectionProperty($srv, 'cookieJar'))->getValue($srv);
    $host = parse_url((new ReflectionProperty($srv, 'base'))->getValue($srv), PHP_URL_HOST);
    file_put_contents($jar, "# Netscape HTTP Cookie File\n{$host}\tFALSE\t/\tFALSE\t" . (time() + 86400) . "\t" . RewardsDevice::COOKIE . "\t{$secret}\n", FILE_APPEND);
}
/** The device secret the driver's current jar holds, if any. */
function jar_device_secret(HttpDriver $srv): ?string {
    $jar = (new ReflectionProperty($srv, 'cookieJar'))->getValue($srv);
    if (!is_file($jar)) return null;
    foreach (file($jar, FILE_IGNORE_NEW_LINES) as $line) {
        $parts = explode("\t", (string)preg_replace('/^#HttpOnly_/', '', $line));
        if (count($parts) >= 7 && $parts[5] === RewardsDevice::COOKIE) return $parts[6];
    }
    return null;
}
$blockedShape = ['available' => false, 'deviceBlocked' => true, 'username' => 'Alice', 'currency' => 'sat', 'satCurrency' => true,
    'balanceDisplay' => '0 sats', 'maxAmount' => '0', 'maxDisplay' => '0 sats', 'minDisplay' => '20 sats'];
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
    return ['status' => $r['status'], 'headers' => $r['headers'], 'json' => json_decode($r['body'], true) ?? [], 'body' => $r['body']];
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

// ---------- render: a browser without the device cookie ----------
$html = page('inv_acct');
assert_eq(true, has_hidden($html, 'rewards-withdraw'), 'withdraw block rendered hidden (JS reveals it from the state)');
assert_true(str_contains($html, 'id="rewards-withdraw-btn">Withdraw my rewards</button>'), 'button markup');
assert_true(str_contains($html, 'id="rewards-withdraw-destination" name="destination"'), 'destination input');
assert_true(str_contains($html, 'id="rewards-withdraw-amount" name="amount"'), 'amount input');
assert_true(str_contains($html, 'id="rewards-withdraw-device-note">' . htmlspecialchars(RewardsWithdraw::ERR_DEVICE) . '.</p>'), 'the device line is in the page');
assert_true(str_contains($html, '"withdraw":' . json_encode($blockedShape)), 'bootstrap state: device blocked, balance withheld');
assert_false(str_contains($html, '300 sats'), 'the balance is nowhere in the page for a blocked device');
$html = page('inv_off');
assert_false(str_contains($html, 'id="rewards-withdraw"'), 'withdrawals off: no block');
assert_true(str_contains($html, '"withdraw":null'), 'withdrawals off: null in the state');

// ---------- poll without / with the device ----------
assert_eq($blockedShape, poll('inv_acct')['rewards']['withdraw'], 'poll without the device: blocked');
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '100']);
assert_eq([400, RewardsWithdraw::ERR_DEVICE], [$r['status'], $r['json']['error']], 'withdraw without the device: refused with the device phrase');
assert_eq($blockedShape, $r['json']['withdraw'], 'refusal carries the blocked block');
assert_null(jar_device_secret($srv), 'a refused withdraw does not hand out a device cookie');
// GET / poll never issue the cookie either.
assert_null(jar_device_secret($srv), 'no cookie from render or poll');
set_device_cookie($srv, $aliceSecret);
$html = page('inv_acct');
assert_true(str_contains($html, '"withdraw":{"available":true,"deviceBlocked":false,"username":"Alice","currency":"sat","satCurrency":true,"balanceDisplay":"300 sats","maxAmount":"300","maxDisplay":"300 sats","minDisplay":"20 sats"}'),
    'bootstrap state carries the offer for the enrolled device');
$p = poll('inv_acct');
assert_eq(['available' => true, 'deviceBlocked' => false, 'username' => 'Alice', 'currency' => 'sat', 'satCurrency' => true, 'balanceDisplay' => '300 sats',
    'maxAmount' => '300', 'maxDisplay' => '300 sats', 'minDisplay' => '20 sats'], $p['rewards']['withdraw'], 'poll: available');
assert_null(poll('inv_noacct')['rewards']['withdraw'], 'no account tied: null');
assert_null(poll('inv_off')['rewards']['withdraw'], 'withdrawals off: null');

// ---------- claim sets the cookie, enrolls the browser, carries the block ----------
$aliceJar = $srv->newSession();
assert_null(jar_device_secret($srv), 'fresh browser: no device cookie');
$r = post('inv_claim', 'rewards_claim', ['username' => 'Bob']);
assert_eq(200, $r['status'], 'claim: ' . $r['body']);
assert_eq(['available' => true, 'deviceBlocked' => false, 'username' => 'Bob', 'balanceDisplay' => '100 sats', 'maxAmount' => '100'],
    array_intersect_key($r['json']['withdraw'], array_flip(['available', 'deviceBlocked', 'username', 'balanceDisplay', 'maxAmount'])), 'claim answer offers the withdrawal');
$setCookie = $r['headers']['set-cookie'] ?? '';
assert_true(str_starts_with($setCookie, RewardsDevice::COOKIE . '='), 'claim answers with the device cookie: ' . $setCookie);
assert_true(stripos($setCookie, 'HttpOnly') !== false && stripos($setCookie, 'SameSite=Lax') !== false && stripos($setCookie, 'path=/') !== false, 'cookie attributes: ' . $setCookie);
assert_true(preg_match('/Max-Age=(\d+)/i', $setCookie, $m) === 1 && (int)$m[1] >= 399 * 86400, '400-day lifetime: ' . $setCookie);
assert_false(stripos($setCookie, 'Secure') !== false, 'plain-HTTP test server: no Secure flag');
$bobSecret = jar_device_secret($srv);
assert_true(is_string($bobSecret) && preg_match('/^[a-f0-9]{64}$/', $bobSecret) === 1, 'jar holds a 64-hex device secret');
$bob = Rewards::getAccount('s_w', 'Bob');
assert_true(RewardsDevice::isEnrolled($bob['id'], RewardsDevice::hashSecret($bobSecret)), 'the claiming browser is enrolled for Bob');
assert_eq(['available' => true, 'deviceBlocked' => false], array_intersect_key(poll('inv_claim')['rewards']['withdraw'], array_flip(['available', 'deviceBlocked'])), 'poll from the enrolled browser: available');
// The same cookie is refreshed (not replaced) by the next rewards action.
$r = post('inv_claim', 'rewards_claim', ['username' => 'Bob']);
assert_eq(200, $r['status'], 'idempotent re-claim');
assert_eq($bobSecret, jar_device_secret($srv), 're-claim keeps the same device secret');
assert_true(str_starts_with($r['headers']['set-cookie'] ?? '', RewardsDevice::COOKIE . '=' . $bobSecret), 'cookie expiry refreshed with the same secret');
// Another browser on Bob's paid invoice: blocked, no balance shown, refused.
$bob1Jar = $srv->newSession(); // newSession() hands back the jar it leaves: Bob's first device
$pb = poll('inv_claim')['rewards']['withdraw'];
assert_eq([false, true, 'Bob', '0 sats'], [$pb['available'], $pb['deviceBlocked'], $pb['username'], $pb['balanceDisplay']], 'another browser: blocked');
$r = post('inv_claim', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '50']);
assert_eq([400, RewardsWithdraw::ERR_DEVICE], [$r['status'], $r['json']['error']], 'another browser cannot withdraw Bob\'s balance');
// That browser pays its own invoice and claims to Bob too: a second device.
$r = post('inv_claim2', 'rewards_claim', ['username' => 'bob']);
assert_eq(200, $r['status'], 'second browser claims another invoice to Bob: ' . $r['body']);
$secondSecret = jar_device_secret($srv);
assert_true(is_string($secondSecret) && $secondSecret !== $bobSecret, 'a different device secret');
assert_eq(2, RewardsDevice::countForAccount($bob['id']), 'Bob has two devices now');
assert_eq(['available' => true, 'deviceBlocked' => false, 'balanceDisplay' => '200 sats'], array_intersect_key(poll('inv_claim')['rewards']['withdraw'], array_flip(['available', 'deviceBlocked', 'balanceDisplay'])),
    'the second device may withdraw on Bob\'s FIRST invoice too');
$bob2Jar = $srv->switchSession($bob1Jar);
assert_eq('200 sats', poll('inv_claim2')['rewards']['withdraw']['balanceDisplay'], 'and the first device on the second invoice');

// ---------- apply stamps the invoice; the applying browser is enrolled once paid ----------
$srv->newSession(); // a fresh browser for the apply
$now = time();
Database::insert('invoices', [
    'id' => 'inv_apply', 'store_id' => 's_w', 'currency' => 'sat', 'amount' => '50', 'amount_sats' => 50,
    'payment_rail' => 'mint', 'status' => 'New', 'created_at' => $now, 'expiration_time' => $now + 3000, 'bolt11' => 'lnbcrt500n1stub',
]);
// Bob's 200 sats cover the 50-sat invoice in full: settled on the rewards rail
// in the same request, so the stamp is on a PAID invoice at once.
$r = post('inv_apply', 'rewards_apply', ['username' => 'Bob']);
assert_eq([200, 'Settled', true], [$r['status'], $r['json']['status'] ?? null, $r['json']['fullCoverage'] ?? null], 'apply with full coverage: ' . $r['body']);
$applySecret = jar_device_secret($srv);
assert_true(is_string($applySecret) && preg_match('/^[a-f0-9]{64}$/', $applySecret) === 1, 'apply hands out a device cookie');
$row = Database::fetchOne("SELECT * FROM invoices WHERE id = 'inv_apply'");
assert_eq(RewardsDevice::hashSecret($applySecret), $row['rewards_device_hash'], 'invoice stamped with the applying device');
assert_false(RewardsDevice::isEnrolled($bob['id'], RewardsDevice::hashSecret($applySecret)), 'not enrolled by the apply alone');
$pa = poll('inv_apply')['rewards']['withdraw'];
assert_eq([true, false, 'Bob', '150 sats'], [$pa['available'], $pa['deviceBlocked'], $pa['username'], $pa['balanceDisplay']], 'the applying browser sees the offer on the paid invoice');
assert_true(RewardsDevice::isEnrolled($bob['id'], RewardsDevice::hashSecret($applySecret)), '…and is enrolled by looking at it');
assert_eq(3, RewardsDevice::countForAccount($bob['id']), 'three devices');
$srv->newSession();
assert_eq(true, poll('inv_apply')['rewards']['withdraw']['deviceBlocked'], 'yet another browser on the applied invoice: blocked');
$srv->switchSession($aliceJar);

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
assert_eq(0, RewardsDevice::countForAccount($alice['id']) - 1, 'refusals enroll nothing (Alice still has her one device)');

// ---------- success ----------
$r = post('inv_acct', 'rewards_withdraw', ['destination' => 'alice@wallet.test', 'amount' => '100']);
assert_eq(200, $r['status'], 'paid: ' . $r['body']);
assert_eq(['ok' => true, 'paid' => ['display' => '100 sats', 'sats' => 100, 'destinationType' => 'lnaddress']],
    array_intersect_key($r['json'], array_flip(['ok', 'paid'])), 'success answer');
assert_eq(['available' => true, 'deviceBlocked' => false, 'balanceDisplay' => '200 sats', 'maxAmount' => '200'],
    array_intersect_key($r['json']['withdraw'], array_flip(['available', 'deviceBlocked', 'balanceDisplay', 'maxAmount'])), 'refreshed offer after the payout');
assert_eq(200 * Rewards::MICRO, (int)Rewards::getAccountById($alice['id'])['balance_micro'], 'debited');
$row = Database::fetchOne("SELECT * FROM rewards_withdrawals ORDER BY created_at DESC LIMIT 1");
assert_eq(['paid', 100, 'inv_acct'], [$row['status'], (int)$row['amount_sats'], $row['invoice_id']], 'withdrawal row');
assert_eq(1, mock_lnurl_calls($lnurl['dir']), 'one LNURL callback');
assert_eq(1, count(lib_mint_stub_requests_for($stub, 'POST /v1/melt/bolt11')), 'one melt at the mint');
$p = poll('inv_acct');
assert_eq('200 sats', $p['rewards']['withdraw']['balanceDisplay'], 'poll reflects the new balance');

echo "test_payment_page_rewards_withdraw: ok\n";
