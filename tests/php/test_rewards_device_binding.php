<?php
/**
 * Rewards withdrawal device binding (includes/rewards_device.php), the parts
 * that need no HTTP and no payout:
 *
 *   0. Schema: rewards_account_devices and invoices.rewards_device_hash exist
 *      on a fresh install; the pair index is unique; deleting an account
 *      cascades to its devices.
 *   1. Cookie secret → hash: 64 lower-case hex only; anything else (short,
 *      upper-case, empty, non-string) is "no device"; the hash is sha256.
 *      currentHash() reads the cookie; ensureCookie() mints a secret when
 *      the request has none and keeps a valid one.
 *   2. Enrollment: enroll is idempotent per (account, device); several
 *      devices per account; isEnrolled / countForAccount / countsForAccounts.
 *   3. authorise(): no device → no; enrolled device → yes; the device
 *      stamped on the invoice (apply) → yes once the invoice is Settled and
 *      that enrolls it, no while the invoice is New; another device → no;
 *      an invoice without an account → no. A stamp survives a settlement;
 *      removeFromInvoice clears it.
 *   4. stampInvoice refuses an invoice without an account and a null hash.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
fresh_db();
require_once dirname(__DIR__, 2) . '/app/includes/rewards_device.php';
require_once dirname(__DIR__, 2) . '/app/includes/rewards_flow.php';
require_once dirname(__DIR__, 2) . '/app/includes/invoice.php';

function has_col(string $table, string $col): bool {
    $r = Database::fetchOne("SELECT COUNT(*) AS n FROM pragma_table_info('{$table}') WHERE name = ?", [$col]);
    return (int)($r['n'] ?? 0) > 0;
}
function has_table(string $t): bool {
    return Database::fetchOne("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]) !== null;
}
function device_rows(string $accountId): array {
    return Database::fetchAll("SELECT * FROM rewards_account_devices WHERE account_id = ? ORDER BY created_at, rowid", [$accountId]);
}
function invoice_row(string $id, string $storeId, string $status, ?string $accountId, array $extra = []): array {
    $now = time();
    Database::insert('invoices', [
        'id' => $id, 'store_id' => $storeId, 'currency' => 'sat', 'amount' => '2000', 'amount_sats' => 2000,
        'payment_rail' => 'mint', 'settled_rail' => $status === 'Settled' ? 'mint' : null, 'status' => $status,
        'paid_at' => $status === 'Settled' ? $now - 30 : null,
        'created_at' => $now - 600, 'expiration_time' => $now + 3000,
        'rewards_account_id' => $accountId, 'rewards_claimed_at' => $status === 'Settled' && $accountId !== null ? $now - 30 : null,
    ] + $extra);
    return Database::fetchOne("SELECT * FROM invoices WHERE id = ?", [$id]);
}

make_store('s_dev', 'https://mint.invalid');
Rewards::setStoreSettings('s_dev', true, 5.0);
$alice = Rewards::getOrCreateAccount('s_dev', 'Alice');
$bob = Rewards::getOrCreateAccount('s_dev', 'Bob');

// ---------- 0. schema ----------
assert_true(has_table('rewards_account_devices'), 'rewards_account_devices exists');
foreach (['id', 'account_id', 'device_hash', 'created_at', 'last_used_at'] as $c) {
    assert_true(has_col('rewards_account_devices', $c), "rewards_account_devices.$c");
}
assert_true(has_col('invoices', 'rewards_device_hash'), 'invoices.rewards_device_hash exists');
assert_eq('TEXT', Database::fetchOne("SELECT type FROM pragma_table_info('invoices') WHERE name = 'rewards_device_hash'")['type'], 'plain TEXT marker column');
$idx = Database::fetchOne("SELECT sql FROM sqlite_master WHERE name = 'idx_rewards_account_devices_pair'");
assert_true($idx !== null && str_contains((string)$idx['sql'], 'UNIQUE'), 'unique (account, device) index');

// ---------- 1. cookie secret → hash ----------
$secret = str_repeat('ab', 32);
assert_eq(hash('sha256', $secret), RewardsDevice::hashSecret($secret), 'hash is sha256 of the secret');
assert_eq(64, strlen((string)RewardsDevice::hashSecret($secret)), 'hex hash');
foreach (['', 'abc', str_repeat('AB', 32), str_repeat('ab', 31), str_repeat('ab', 33), str_repeat('zz', 32), null] as $bad) {
    assert_null(RewardsDevice::hashSecret($bad), 'malformed secret is no device: ' . var_export($bad, true));
}
unset($_COOKIE[RewardsDevice::COOKIE]);
assert_null(RewardsDevice::currentHash(), 'no cookie → no device');
$_COOKIE[RewardsDevice::COOKIE] = 'not-a-secret';
assert_null(RewardsDevice::currentHash(), 'malformed cookie → no device');
$_COOKIE[RewardsDevice::COOKIE] = $secret;
assert_eq(hash('sha256', $secret), RewardsDevice::currentHash(), 'cookie → its hash');
// ensureCookie keeps a valid secret (CLI: no headers go out, the hash is
// still answered) and mints one for a request without.
assert_eq(hash('sha256', $secret), RewardsDevice::ensureCookie(), 'ensureCookie keeps the valid cookie');
$_COOKIE[RewardsDevice::COOKIE] = 'garbage';
$minted = RewardsDevice::ensureCookie();
assert_true(is_string($minted) && strlen($minted) === 64, 'ensureCookie mints a device for a malformed cookie');
assert_neq(hash('sha256', $secret), $minted, 'a new secret, not the old one');
assert_eq($minted, RewardsDevice::currentHash(), 'the minted secret is the request\'s device from now on');
unset($_COOKIE[RewardsDevice::COOKIE]);

// ---------- 2. enrollment ----------
$phone = RewardsDevice::hashSecret(str_repeat('11', 32));
$laptop = RewardsDevice::hashSecret(str_repeat('22', 32));
$stranger = RewardsDevice::hashSecret(str_repeat('33', 32));
assert_false(RewardsDevice::isEnrolled($alice['id'], $phone), 'nothing enrolled yet');
assert_false(RewardsDevice::enroll($alice['id'], null), 'no device → no enrollment');
assert_false(RewardsDevice::enroll('', $phone), 'no account → no enrollment');
assert_eq([], device_rows($alice['id']), 'still nothing');
assert_true(RewardsDevice::enroll($alice['id'], $phone), 'phone enrolled');
assert_true(RewardsDevice::enroll($alice['id'], $phone), 'enroll is idempotent');
assert_eq(1, count(device_rows($alice['id'])), 'one row for the pair');
$first = device_rows($alice['id'])[0];
Database::update('rewards_account_devices', ['last_used_at' => 1], 'id = ?', [$first['id']]);
RewardsDevice::enroll($alice['id'], $phone);
assert_true((int)device_rows($alice['id'])[0]['last_used_at'] > 1, 're-enroll refreshes last_used_at');
assert_true(RewardsDevice::enroll($alice['id'], $laptop), 'a second device for the same account');
assert_true(RewardsDevice::enroll($bob['id'], $laptop), 'the same device for another account');
assert_eq(2, RewardsDevice::countForAccount($alice['id']), 'Alice: two devices');
assert_eq(1, RewardsDevice::countForAccount($bob['id']), 'Bob: one');
assert_eq(0, RewardsDevice::countForAccount('rwa_nope'), 'unknown account: none');
$counts = RewardsDevice::countsForAccounts([$alice['id'], $bob['id'], 'rwa_nope', '']);
ksort($counts);
$expectedCounts = [$alice['id'] => 2, $bob['id'] => 1];
ksort($expectedCounts);
assert_eq($expectedCounts, $counts, 'bulk counts skip unknowns');
assert_eq([], RewardsDevice::countsForAccounts([]), 'bulk counts of nothing');
assert_true(RewardsDevice::isEnrolled($alice['id'], $laptop), 'laptop enrolled for Alice');
assert_false(RewardsDevice::isEnrolled($bob['id'], $phone), 'phone not enrolled for Bob');
assert_false(RewardsDevice::isEnrolled($alice['id'], null), 'null device never enrolled');

// ---------- 3. authorise ----------
$paid = invoice_row('inv_paid', 's_dev', 'Settled', $alice['id']);
assert_false(RewardsDevice::authorise($paid, null), 'no device → no');
assert_true(RewardsDevice::authorise($paid, $phone), 'enrolled phone → yes');
assert_true(RewardsDevice::authorise($paid, $laptop), 'enrolled laptop → yes (several devices)');
assert_false(RewardsDevice::authorise($paid, $stranger), 'stranger → no');
assert_false(RewardsDevice::authorise(invoice_row('inv_noacct', 's_dev', 'Settled', null), $phone), 'no account on the invoice → no');

// The device that applied rewards (stamp) qualifies once the invoice is paid.
$open = invoice_row('inv_open', 's_dev', 'New', $bob['id'], ['rewards_spend_state' => 'reserved', 'rewards_applied_micro' => 1, 'rewards_discount_amount' => '1']);
RewardsDevice::stampInvoice('inv_open', $stranger);
$open = Database::fetchOne("SELECT * FROM invoices WHERE id = 'inv_open'");
assert_eq($stranger, $open['rewards_device_hash'], 'stamped');
assert_false(RewardsDevice::authorise($open, $stranger), 'stamped but still New → no');
assert_false(RewardsDevice::isEnrolled($bob['id'], $stranger), 'not enrolled by the stamp alone');
Database::update('invoices', ['status' => 'Settled', 'paid_at' => time(), 'settled_rail' => 'mint'], 'id = ?', ['inv_open']);
$open = Database::fetchOne("SELECT * FROM invoices WHERE id = 'inv_open'");
assert_false(RewardsDevice::authorise($open, $phone), 'another device on the stamped invoice → no (phone is not Bob\'s)');
assert_true(RewardsDevice::authorise($open, $stranger), 'stamped device on the paid invoice → yes');
assert_true(RewardsDevice::isEnrolled($bob['id'], $stranger), '…and it is enrolled for the account now');
assert_eq(2, RewardsDevice::countForAccount($bob['id']), 'Bob: laptop + the stamped device');
// From now on the stamped device may withdraw on Bob's other paid invoices too.
$paidB = invoice_row('inv_paid_b', 's_dev', 'Settled', $bob['id']);
assert_true(RewardsDevice::authorise($paidB, $stranger), 'enrolled through the stamp → any of the account\'s paid invoices');

// removeFromInvoice (the payer's undo) clears the stamp.
Rewards::credit($alice['id'], 'seed_alice', 500 * Rewards::MICRO, 'sat');
$undo = invoice_row('inv_undo', 's_dev', 'New', null);
Rewards::reserve($alice['id'], 'inv_undo', 100 * Rewards::MICRO, 'sat');
Database::update('invoices', [
    'rewards_account_id' => $alice['id'], 'rewards_discount_amount' => '100', 'rewards_applied_micro' => 100 * Rewards::MICRO,
    'rewards_spend_state' => Rewards::SPEND_RESERVED, 'rewards_device_hash' => $phone,
], 'id = ?', ['inv_undo']);
$r = RewardsFlow::removeFromInvoice('inv_undo');
assert_true($r['ok'], 'remove: ' . json_encode($r));
assert_null(Database::fetchOne("SELECT rewards_device_hash FROM invoices WHERE id = 'inv_undo'")['rewards_device_hash'], 'undo clears the stamp');

// ---------- 4. stampInvoice guards ----------
invoice_row('inv_nostamp', 's_dev', 'New', null);
RewardsDevice::stampInvoice('inv_nostamp', $phone);
assert_null(Database::fetchOne("SELECT rewards_device_hash FROM invoices WHERE id = 'inv_nostamp'")['rewards_device_hash'], 'no account → no stamp');
RewardsDevice::stampInvoice('inv_paid', null);
assert_null(Database::fetchOne("SELECT rewards_device_hash FROM invoices WHERE id = 'inv_paid'")['rewards_device_hash'], 'null device → no stamp');

// ---------- 0b. cascade ----------
Database::query("DELETE FROM rewards_accounts WHERE id = ?", [$bob['id']]);
assert_eq(0, RewardsDevice::countForAccount($bob['id']), 'deleting the account removes its devices (FK cascade)');
assert_eq(2, RewardsDevice::countForAccount($alice['id']), 'other accounts untouched');

echo "test_rewards_device_binding: ok\n";
