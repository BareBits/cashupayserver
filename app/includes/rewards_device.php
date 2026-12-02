<?php
/**
 * Cash back rewards — the payer's DEVICE binding for withdrawals.
 *
 * Withdrawing a rewards balance to the payer's own wallet is only offered on
 * a device that has paid an invoice under that rewards username before
 * (operator decision, 2026-12-02). The device is a long-lived first-party
 * cookie holding a random secret; the server keeps only sha256(secret) and
 * records which rewards accounts each device has paid under:
 *
 *   - CLAIM: the paid screen's "claim" of an earn ties the username to the
 *     invoice that this device just saw paid → the device is enrolled for the
 *     account at once (the invoice is Settled by definition).
 *   - APPLY: applying a balance while the invoice is still open stamps the
 *     invoice with the device (invoices.rewards_device_hash). Once that
 *     invoice is PAID and the same device looks at it (poll / withdraw), the
 *     device is enrolled for the account. An apply that is undone clears the
 *     stamp; an invoice that expires unpaid never enrolls anything.
 *   - An account may have any number of enrolled devices (a phone and a
 *     laptop, say); each one earns its place the same way.
 *
 * The withdrawal gate (RewardsWithdraw::availability / request) asks
 * authorise(): the current device must be enrolled for the invoice's account,
 * or be the device stamped on that (now paid) invoice. Anything else — a
 * shared payment link opened elsewhere, a cleared browser, a new phone — sees
 * no Withdraw button and a line pointing at the store, whose operator can pay
 * the balance out from the admin panel (RewardsWithdraw::adminPayout).
 *
 * This is NOT a password. Anyone who knows a username can still apply its
 * balance at the store, and anyone who pays a small invoice and claims its
 * earn to a guessed username enrolls their own device for that account. The
 * operator chose the literal rule knowingly; see docs/rewards.md.
 *
 * Cookie: `cashupay_rewards_device`, 64 hex chars, HttpOnly, SameSite=Lax,
 * Secure on HTTPS, path /, 400 days (the longest browsers keep a cookie),
 * refreshed on every rewards action that presents it.
 */

require_once __DIR__ . '/database.php';

class RewardsDevice {
    public const COOKIE = 'cashupay_rewards_device';
    /** 400 days: the cap browsers apply to a cookie's lifetime. */
    public const LIFETIME_SEC = 400 * 86400;

    /** The secret this request carries (set by ensureCookie()), if any. */
    private static ?string $issuedSecret = null;

    // ---------------- The cookie ----------------

    /** sha256 of a well-formed secret; null for anything else. */
    public static function hashSecret(?string $secret): ?string {
        if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/', $secret)) {
            return null;
        }
        return hash('sha256', $secret);
    }

    /**
     * The hash of the device presenting this request, or null when it has no
     * (well-formed) device cookie. Never issues a cookie.
     */
    public static function currentHash(): ?string {
        $secret = self::$issuedSecret ?? ($_COOKIE[self::COOKIE] ?? null);
        return self::hashSecret(is_string($secret) ? $secret : null);
    }

    /**
     * The device hash for this request, issuing a fresh secret cookie when
     * the browser has none (or a malformed one) and refreshing the expiry of
     * a valid one. Call before any output on a rewards action (apply / claim).
     * Returns null only when headers are already out and no cookie came in.
     */
    public static function ensureCookie(): ?string {
        $existing = $_COOKIE[self::COOKIE] ?? null;
        $hash = self::hashSecret(is_string($existing) ? $existing : null);
        if ($hash !== null) {
            self::sendCookie((string)$existing);
            return $hash;
        }
        if (headers_sent()) {
            return null;
        }
        $secret = bin2hex(random_bytes(32));
        self::$issuedSecret = $secret;
        self::sendCookie($secret);
        return self::hashSecret($secret);
    }

    private static function sendCookie(string $secret): void {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, $secret, [
            'expires'  => time() + self::LIFETIME_SEC,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Same request-scheme detection as Auth::initSession. */
    public static function isHttps(): bool {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) == 443)
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null) === 'https');
    }

    // ---------------- Enrollment ----------------

    /** Record that $hash has paid under $accountId (idempotent). */
    public static function enroll(string $accountId, ?string $hash): bool {
        if ($hash === null || $accountId === '') {
            return false;
        }
        $now = time();
        $n = Database::update('rewards_account_devices', ['last_used_at' => $now],
            'account_id = ? AND device_hash = ?', [$accountId, $hash]);
        if ($n > 0) {
            return true;
        }
        try {
            Database::insert('rewards_account_devices', [
                'id' => Database::generateId('rwd'),
                'account_id' => $accountId,
                'device_hash' => $hash,
                'created_at' => $now,
                'last_used_at' => $now,
            ]);
        } catch (Throwable $e) {
            // Lost a race to the same (account, device) pair: already enrolled.
            return self::isEnrolled($accountId, $hash);
        }
        return true;
    }

    public static function isEnrolled(string $accountId, ?string $hash): bool {
        if ($hash === null || $accountId === '') {
            return false;
        }
        return Database::fetchOne(
            "SELECT 1 AS x FROM rewards_account_devices WHERE account_id = ? AND device_hash = ?",
            [$accountId, $hash]
        ) !== null;
    }

    /** How many devices have paid under this account (admin display). */
    public static function countForAccount(string $accountId): int {
        $r = Database::fetchOne("SELECT COUNT(*) AS c FROM rewards_account_devices WHERE account_id = ?", [$accountId]);
        return (int)($r['c'] ?? 0);
    }

    /** Device counts for a list of accounts: account id → count. */
    public static function countsForAccounts(array $accountIds): array {
        $ids = array_values(array_unique(array_filter(array_map('strval', $accountIds), fn($s) => $s !== '')));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Database::fetchAll(
                "SELECT account_id, COUNT(*) AS c FROM rewards_account_devices WHERE account_id IN ({$marks}) GROUP BY account_id",
                $chunk
            ) as $row) {
                $out[(string)$row['account_id']] = (int)$row['c'];
            }
        }
        return $out;
    }

    // ---------------- Invoice stamp (apply) ----------------

    /** Remember which device applied rewards to this (open) invoice. */
    public static function stampInvoice(string $invoiceId, ?string $hash): void {
        if ($hash === null) {
            return;
        }
        Database::update('invoices', ['rewards_device_hash' => $hash],
            'id = ? AND rewards_account_id IS NOT NULL', [$invoiceId]);
    }

    /**
     * The withdrawal gate. True when the device presenting $hash may withdraw
     * the balance of the account tied to $invoice: it is enrolled for that
     * account, or it is the device that applied rewards to this invoice and
     * the invoice has since been paid (which enrolls it now).
     */
    public static function authorise(array $invoice, ?string $hash): bool {
        $accountId = (string)($invoice['rewards_account_id'] ?? '');
        if ($hash === null || $accountId === '') {
            return false;
        }
        if (self::isEnrolled($accountId, $hash)) {
            return true;
        }
        $stamp = (string)($invoice['rewards_device_hash'] ?? '');
        if ($stamp !== '' && hash_equals($stamp, $hash) && ($invoice['status'] ?? '') === 'Settled') {
            return self::enroll($accountId, $hash);
        }
        return false;
    }
}
