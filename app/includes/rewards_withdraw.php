<?php
/**
 * Cash back rewards — withdrawals to the payer's own Lightning wallet, and
 * the mint reserve that funds them.
 *
 * A store with rewards on may additionally let payers take their balance OUT
 * instead of spending it at the store: on the paid screen (where the rewards
 * account is known — rewards were applied to the invoice or the earn was
 * just claimed), "Withdraw my rewards" accepts a Lightning address, a raw
 * LNURL-pay string, a CLINK noffer or a BOLT11 invoice, and the store's
 * Cashu mint pays it. Operator decisions (2026-12-01):
 *
 *   - No PIN or password: the username stays the only key (usability over
 *     security, like the rest of rewards). Withdrawing is additionally tied
 *     to the DEVICE (2026-12-02, includes/rewards_device.php): the paid
 *     screen only offers it on a device that has paid an invoice under that
 *     rewards username before (claimed its earn there, or applied the
 *     balance and then paid); any number of devices per account. A device
 *     that does not qualify sees a line pointing at the store, and the
 *     operator pays the balance out from the admin panel (adminPayout —
 *     ignores the minimum, needs the customer-withdrawals switch on). This
 *     still lets anyone who pays a small invoice and claims its earn to a
 *     guessed username enroll their own device — documented in
 *     docs/rewards.md, by the operator's decision.
 *   - The payer chooses any amount up to their balance (whole sats on a sat
 *     store, two decimals on a fiat one); a pasted BOLT11 must carry an
 *     amount (that amount is taken) at or below the balance.
 *   - The store absorbs the Lightning fee: the payer receives exactly the
 *     requested amount; the mint's fee reserve comes out of the store's
 *     mint balance on top.
 *   - Minimum withdrawal is entered in the REWARDS currency (= the store's
 *     default currency unless the operator chose "keep" on a currency switch).
 *   - The button only shows when the mint can actually pay: the offered
 *     maximum is min(balance, mint balance − fee buffer) and must reach the
 *     minimum.
 *
 * The RESERVE (sats; converted for fiat mints) is the amount the store keeps
 * in its mint for payouts. It is tied to the withdrawal switch (inert while
 * withdrawals are off) and has three effects:
 *   - the auto-cashout sweep (LightningAddress::checkAutoMelt) leaves it in
 *     the mint;
 *   - while the mint balance is short of it, invoices whose Lightning rail
 *     would otherwise go to a direct-receive destination are routed to the
 *     mint FIRST — same gate as the fee redirect: only when the shortfall is
 *     at least the invoice amount, so the reserve is never overshot by more
 *     than one invoice (Invoice::create / refreshLightning); the Cashu
 *     maximum payment size still applies; a failed mint quote falls through
 *     to the normal walk;
 *   - cron fee settlement IGNORES it (fees are paid out of reserve funds if
 *     that is all there is) and the operator's manual withdraw only WARNS.
 *
 * Money safety. A withdrawal debits the account FIRST (Rewards::
 * debitWithdrawal, balance-guarded, keyed on the withdrawal id) and only then
 * melts, under the store's funds lock like every other payout. A definitive
 * payout failure refunds at once; an ambiguous one (the mint may still be
 * paying) leaves the rewards_withdrawals row 'pending' with the melt-quote
 * id, and reconcilePending() (cron) settles it against the mint's quote
 * state: PAID keeps the debit, UNPAID refunds. The proofs themselves are
 * handled by the library's own melt journal (recoverPendingMelts).
 *
 * On-chain withdrawals are deliberately NOT offered: Cashu melt methods are
 * bolt11 (and bolt12) only, the wallet library speaks the bolt11 endpoints
 * only, and the server holds watch-only xpubs. See docs/rewards.md.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/rates.php';
require_once __DIR__ . '/rewards.php';
require_once __DIR__ . '/rewards_device.php';
require_once __DIR__ . '/locks.php';
require_once __DIR__ . '/admin_log.php';
require_once __DIR__ . '/safe_http.php';

/** Enabling withdrawals on a store without a Cashu mint. */
class RewardsWithdrawNeedsMint extends InvalidArgumentException {}

class RewardsWithdraw {
    public const DEST_BOLT11 = 'bolt11';
    public const DEST_LNADDRESS = 'lnaddress';
    public const DEST_LNURL = 'lnurl';
    public const DEST_NOFFER = 'noffer';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';

    /** melts.note for a rewards payout (stats / fee base accounting). */
    public const MELT_NOTE = 'rewards_withdrawal';
    /** LUD-12 comment / noffer description on the payout invoice request. */
    public const MEMO = 'BareBits rewards withdrawal';

    // Payer-facing refusals (fixed phrases; shown verbatim by payment.php).
    public const ERR_UNAVAILABLE = 'Withdrawals are not available on this invoice';
    public const ERR_DESTINATION = 'Enter a Lightning address, LNURL, CLINK noffer or Lightning invoice';
    public const ERR_AMOUNT = 'Enter a valid amount';
    public const ERR_AMOUNTLESS = 'That Lightning invoice has no amount; ask your wallet for one with the amount filled in';
    public const ERR_BELOW_MIN = 'The minimum withdrawal is %s';
    public const ERR_OVER_BALANCE = 'That is more than your rewards balance';
    public const ERR_LIQUIDITY = 'The store cannot pay out that much right now; try a smaller amount';
    public const ERR_NO_RATE = 'The exchange rate is unavailable right now, please try again later';
    public const ERR_BUSY = 'Another withdrawal is in progress, please try again in a moment';
    public const ERR_WALLET = 'Your wallet did not provide an invoice for that amount; check the destination and try again';
    public const ERR_PAYOUT_FAILED = 'The payment could not be sent; your rewards balance is unchanged';
    public const ERR_PENDING = 'The payment is taking longer than usual. If it does not go through, your rewards balance is restored automatically';
    /** The device has not paid under this username (RewardsDevice); also the paid-screen line. */
    public const ERR_DEVICE = 'Withdrawals are only available on a device that has paid with this rewards username before. The store can pay out your rewards on request';

    // Operator-facing refusals of the admin payout (adminPayout).
    public const ERR_ADMIN_NO_ACCOUNT = 'Rewards account not found';
    public const ERR_ADMIN_OFF = 'Customer withdrawals are switched off for this store';
    public const ERR_ADMIN_OVER_BALANCE = 'That is more than the account\'s balance';

    // ---------------- Settings / reserve ----------------

    /** Withdrawals live for this store: rewards on, switch on, mint configured. */
    public static function isEnabled(?array $store): bool {
        if (!$store || !Rewards::isEnabled($store)) {
            return false;
        }
        $w = Rewards::withdrawSettingsFromRow($store);
        return $w['enabled'] && !empty($store['mint_url']) && !empty($store['seed_phrase']);
    }

    public static function isEnabledForStore(string $storeId): bool {
        return self::isEnabled(Config::getStore($storeId));
    }

    /**
     * The reserve in sats that applies right now: the stored figure while
     * withdrawals are live, 0 otherwise (the reserve is tied to the switch).
     */
    public static function reserveSats(?array $store): int {
        if (!self::isEnabled($store)) {
            return 0;
        }
        return Rewards::withdrawSettingsFromRow($store)['reserveSats'];
    }

    /**
     * The applicable reserve in the store's mint unit (sats on a sat mint,
     * cents on a fiat one). Throws when a fiat mint's rate is unavailable —
     * the sweep caller skips the store for this tick rather than guess.
     */
    public static function reserveMintUnits(array $store): int {
        $sats = self::reserveSats($store);
        if ($sats <= 0) {
            return 0;
        }
        $unit = strtolower((string)($store['mint_unit'] ?? 'sat'));
        if (in_array($unit, ['sat', 'sats'], true)) {
            return $sats;
        }
        return ExchangeRates::convertSatsToMintUnit(
            $sats, $unit, $store['price_provider_primary'] ?? null, $store['price_provider_secondary'] ?? null
        );
    }

    /**
     * Refuse to switch withdrawals on for a store without a Cashu mint. The
     * exception type lets the admin UI route the operator to the mint set-up.
     */
    public static function assertStoreCanEnable(array $store): void {
        if (empty($store['mint_url']) || empty($store['seed_phrase'])) {
            throw new RewardsWithdrawNeedsMint(
                'Withdrawals are paid from the store\'s Cashu mint. Set up a mint for this store first.'
            );
        }
    }

    // ---------------- Liquidity ----------------

    /**
     * Spendable mint balance of the store's primary wallet in sats (fiat
     * mints converted at the current rate). Offline read — no mint contact.
     * Null when a fiat mint's rate is unavailable.
     */
    public static function mintBalanceSats(array $store): ?int {
        if (empty($store['mint_url'])) {
            return 0;
        }
        require_once __DIR__ . '/invoice.php';
        try {
            $balance = Invoice::getBalance((string)$store['id']);
        } catch (Throwable $e) {
            error_log('[rewards-withdraw] balance read failed for ' . ($store['id'] ?? '?') . ': ' . $e->getMessage());
            return null;
        }
        $unit = strtolower((string)($store['mint_unit'] ?? 'sat'));
        if (in_array($unit, ['sat', 'sats'], true) || $balance <= 0) {
            return max(0, $balance);
        }
        try {
            return ExchangeRates::convertMintUnitToSats(
                $balance, $unit, $store['price_provider_primary'] ?? null, $store['price_provider_secondary'] ?? null
            );
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Sats kept back for the Lightning fee the mint will reserve on a payout
     * of $sats: 1 %, at least 2, at most 100 — the auto-cashout's buffer.
     */
    public static function feeBufferSats(int $sats): int {
        return max(2, min(100, (int)ceil(max(0, $sats) * 0.01)));
    }

    /** The largest payout $liquiditySats can carry with its fee buffer. */
    public static function maxPayoutSats(int $liquiditySats): int {
        if ($liquiditySats <= 0) {
            return 0;
        }
        return max(0, $liquiditySats - self::feeBufferSats($liquiditySats));
    }

    // ---------------- Paid-screen availability ----------------

    /**
     * What the paid screen may offer on this invoice, or null when there is
     * nothing to show (feature off, invoice not settled, no account tied to
     * it). `available` says whether the button shows: the offered maximum
     * (balance capped by what the mint can pay) reaches the minimum.
     *
     * $deviceHash is the payer's device (RewardsDevice::currentHash()). A
     * device that has not paid under this account (RewardsDevice::authorise)
     * gets `deviceBlocked` with every figure zeroed — the balance is not
     * shown to a device that may not take it — and the page shows the
     * ERR_DEVICE line instead of the button.
     *
     * @return ?array{available:bool, deviceBlocked:bool, username:string, currency:string, satCurrency:bool,
     *                balanceMicro:int, balanceDisplay:string, maxMicro:int, maxAmount:string,
     *                maxDisplay:string, maxSats:int, minMicro:int, minDisplay:?string, reason:?string}
     */
    public static function availability(array $invoice, ?array $store = null, ?string $deviceHash = null): ?array {
        $store = $store ?? Config::getStore((string)($invoice['store_id'] ?? '')) ?? [];
        if (!self::isEnabled($store) || ($invoice['status'] ?? '') !== 'Settled') {
            return null;
        }
        if (!empty($invoice['tip_jar_id']) || empty($invoice['rewards_account_id'])) {
            return null;
        }
        $acct = Rewards::getAccountById((string)$invoice['rewards_account_id']);
        if (!$acct || (string)$acct['store_id'] !== (string)$store['id']) {
            return null;
        }
        if (!RewardsDevice::authorise($invoice, $deviceHash)) {
            $cur = Rewards::normalizeCurrency((string)($store['rewards_currency'] ?? 'sat'));
            $w = Rewards::withdrawSettingsFromRow($store);
            return [
                'available' => false,
                'deviceBlocked' => true,
                'username' => (string)$acct['username'],
                'currency' => $cur,
                'satCurrency' => $cur === 'sat',
                'balanceMicro' => 0,
                'balanceDisplay' => Rewards::formatMicro(0, $cur),
                'maxMicro' => 0,
                'maxAmount' => Rewards::fromMicro(0, $cur),
                'maxDisplay' => Rewards::formatMicro(0, $cur),
                'maxSats' => 0,
                'minMicro' => $w['minMicro'],
                'minDisplay' => $w['minMicro'] > 0 ? Rewards::formatMicro($w['minMicro'], $cur) : null,
                'reason' => 'device not enrolled',
            ];
        }
        return self::accountOffer($acct, $store, true);
    }

    /**
     * The offer for an account regardless of invoice or device: balance, the
     * most the mint can pay out right now, and (when $applyMinimum) whether
     * that reaches the store's minimum. The admin payout uses it with the
     * minimum ignored.
     *
     * @return array{available:bool, deviceBlocked:bool, username:string, currency:string, satCurrency:bool,
     *               balanceMicro:int, balanceDisplay:string, maxMicro:int, maxAmount:string,
     *               maxDisplay:string, maxSats:int, minMicro:int, minDisplay:?string, reason:?string}
     */
    public static function accountOffer(array $acct, array $store, bool $applyMinimum = true): array {
        $cur = Rewards::normalizeCurrency((string)($store['rewards_currency'] ?? 'sat'));
        $w = Rewards::withdrawSettingsFromRow($store);
        $balanceMicro = max(0, (int)$acct['balance_micro']);
        $out = [
            'available' => false,
            'deviceBlocked' => false,
            'username' => (string)$acct['username'],
            'currency' => $cur,
            'satCurrency' => $cur === 'sat',
            'balanceMicro' => $balanceMicro,
            'balanceDisplay' => Rewards::formatMicro($balanceMicro, $cur),
            'maxMicro' => 0,
            'maxAmount' => Rewards::fromMicro(0, $cur),
            'maxDisplay' => Rewards::formatMicro(0, $cur),
            'maxSats' => 0,
            'minMicro' => $w['minMicro'],
            'minDisplay' => $w['minMicro'] > 0 ? Rewards::formatMicro($w['minMicro'], $cur) : null,
            'reason' => null,
        ];
        if ($balanceMicro <= 0) {
            $out['reason'] = 'no balance';
            return $out;
        }
        $balanceSats = Rewards::microToSats($balanceMicro, $cur, $store);
        $liquidity = self::mintBalanceSats($store);
        if ($balanceSats === null || $liquidity === null) {
            $out['reason'] = 'no rate';
            return $out;
        }
        $maxSats = min($balanceSats, self::maxPayoutSats($liquidity));
        if ($maxSats < 1) {
            $out['reason'] = $balanceSats < 1 ? 'balance below one sat' : 'mint cannot cover a payout';
            return $out;
        }
        // Whole balance when the mint can carry it (exact micro), otherwise
        // the mint-capped figure converted back (floor).
        $maxMicro = $maxSats === $balanceSats ? $balanceMicro : (Rewards::satsToMicro($maxSats, $cur, $store) ?? 0);
        $maxMicro = min($maxMicro, $balanceMicro);
        // A sat store withdraws whole sats: round the offer down to one.
        if ($cur === 'sat') {
            $maxMicro -= $maxMicro % Rewards::MICRO;
        }
        $out['maxMicro'] = $maxMicro;
        $out['maxSats'] = $maxSats;
        $out['maxAmount'] = Rewards::fromMicro($maxMicro, $cur);
        $out['maxDisplay'] = Rewards::formatMicro($maxMicro, $cur);
        if ($maxMicro <= 0) {
            $out['reason'] = 'mint cannot cover a payout';
            return $out;
        }
        if ($applyMinimum && $w['minMicro'] > 0 && $maxMicro < $w['minMicro']) {
            $out['reason'] = $balanceMicro < $w['minMicro'] ? 'balance below minimum' : 'mint cannot cover the minimum';
            return $out;
        }
        $out['available'] = true;
        return $out;
    }

    // ---------------- Destinations ----------------

    /**
     * Recognise what the payer pasted. Accepts an optional `lightning:`
     * scheme prefix. Returns null when it is none of the four shapes.
     *
     * @return ?array{type:string, value:string, display:string, amountSats:?int}
     *         amountSats is set for a BOLT11 (0 = amountless), null otherwise.
     */
    public static function classifyDestination(string $raw): ?array {
        $s = trim($raw);
        if (preg_match('/^lightning:/i', $s)) {
            $s = trim(substr($s, 10));
        }
        if ($s === '' || strlen($s) > 4096 || preg_match('/\s/', $s)) {
            return null;
        }
        $lower = strtolower($s);
        if (preg_match('/^ln(bc|tb|tbs|bcrt)[0-9]*[munp]?1[a-z0-9]+$/', $lower) && strlen($lower) > 20) {
            require_once __DIR__ . '/lightning_address.php';
            try {
                $amount = LightningAddress::parseBolt11Amount($lower);
            } catch (Throwable $e) {
                return null;
            }
            return [
                'type' => self::DEST_BOLT11,
                'value' => $lower,
                'display' => substr($lower, 0, 24) . '…' . substr($lower, -8),
                'amountSats' => $amount,
            ];
        }
        if (str_starts_with($lower, 'lnurl1')) {
            $url = self::decodeLnurl($lower);
            if ($url === null) {
                return null;
            }
            return ['type' => self::DEST_LNURL, 'value' => $url, 'display' => substr($lower, 0, 24) . '…', 'amountSats' => null];
        }
        if (str_starts_with($lower, 'noffer1')) {
            require_once __DIR__ . '/clink/noffer.php';
            if (!ClinkNoffer::isValid($lower)) {
                return null;
            }
            return ['type' => self::DEST_NOFFER, 'value' => $lower, 'display' => substr($lower, 0, 24) . '…', 'amountSats' => null];
        }
        require_once __DIR__ . '/lightning_address.php';
        if (strlen($s) <= 320 && LightningAddress::isValid($s)) {
            return ['type' => self::DEST_LNADDRESS, 'value' => $s, 'display' => $s, 'amountSats' => null];
        }
        return null;
    }

    /**
     * LUD-01: a bech32 `lnurl1…` string (no length cap) decodes to the
     * LNURL-pay endpoint URL. Only http(s) URLs come back; anything else
     * (bad checksum, other scheme) is null.
     */
    public static function decodeLnurl(string $lnurl): ?string {
        $s = strtolower(trim($lnurl));
        $pos = strrpos($s, '1');
        if (!str_starts_with($s, 'lnurl1') || $pos === false || $pos + 7 > strlen($s)) {
            return null;
        }
        $hrp = substr($s, 0, $pos);
        if ($hrp !== 'lnurl') {
            return null;
        }
        $charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
        $data = [];
        for ($i = $pos + 1, $m = strlen($s); $i < $m; $i++) {
            $d = strpos($charset, $s[$i]);
            if ($d === false) {
                return null;
            }
            $data[] = $d;
        }
        // hrp expand + data, checksum constant 1 (bech32, not bech32m).
        $values = [];
        foreach (str_split($hrp) as $c) {
            $values[] = ord($c) >> 5;
        }
        $values[] = 0;
        foreach (str_split($hrp) as $c) {
            $values[] = ord($c) & 31;
        }
        $values = array_merge($values, $data);
        $gen = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
        $chk = 1;
        foreach ($values as $v) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1FFFFFF) << 5) ^ $v;
            for ($i = 0; $i < 5; $i++) {
                if (($top >> $i) & 1) {
                    $chk ^= $gen[$i];
                }
            }
        }
        if ($chk !== 1) {
            return null;
        }
        // 5-bit groups -> bytes, no padding allowed beyond the last group.
        $acc = 0;
        $bits = 0;
        $bytes = '';
        foreach (array_slice($data, 0, -6) as $v) {
            $acc = (($acc << 5) | $v) & 0xFFF;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $bytes .= chr(($acc >> $bits) & 0xFF);
            }
        }
        if ($bits >= 5 || (($acc << (8 - $bits)) & 0xFF) !== 0) {
            return null;
        }
        if (!preg_match('#^https?://[^\s]+$#i', $bytes)) {
            return null;
        }
        return $bytes;
    }

    // ---------------- The withdrawal ----------------

    /**
     * Pay a withdrawal from the paid invoice $invoiceId's rewards account,
     * requested by the device $deviceHash (RewardsDevice::currentHash()).
     *
     * @param string $destinationRaw  what the payer pasted
     * @param string $amountRaw       amount in the rewards currency (ignored
     *                                for a BOLT11, whose own amount is taken)
     * @return array{ok:bool, error:?string, pending?:bool, withdrawal?:array}
     */
    public static function request(string $invoiceId, string $destinationRaw, string $amountRaw, ?string $deviceHash = null): array {
        require_once __DIR__ . '/invoice.php';
        $invoice = Invoice::getById($invoiceId);
        if (!$invoice) {
            return ['ok' => false, 'error' => self::ERR_UNAVAILABLE];
        }
        $store = Config::getStore((string)$invoice['store_id']) ?? [];
        $avail = self::availability($invoice, $store, $deviceHash);
        if ($avail === null) {
            return ['ok' => false, 'error' => self::ERR_UNAVAILABLE];
        }
        if (!empty($avail['deviceBlocked'])) {
            return ['ok' => false, 'error' => self::ERR_DEVICE];
        }
        if (!$avail['available']) {
            return ['ok' => false, 'error' => self::ERR_UNAVAILABLE];
        }
        $dest = self::classifyDestination($destinationRaw);
        if ($dest === null) {
            return ['ok' => false, 'error' => self::ERR_DESTINATION];
        }
        $amt = self::resolveAmount($dest, $amountRaw, $avail['currency'], $store);
        if (isset($amt['error'])) {
            return ['ok' => false, 'error' => $amt['error']];
        }
        if ($avail['minMicro'] > 0 && $amt['micro'] < $avail['minMicro']) {
            return ['ok' => false, 'error' => sprintf(self::ERR_BELOW_MIN, Rewards::formatMicro($avail['minMicro'], $avail['currency']))];
        }
        if ($amt['micro'] > $avail['balanceMicro']) {
            return ['ok' => false, 'error' => self::ERR_OVER_BALANCE];
        }
        return self::executePayout($store, (string)$invoice['rewards_account_id'], $invoiceId, $avail['username'],
            $dest, $amt['micro'], $amt['sats'], $avail['currency'], null);
    }

    /**
     * The operator pays an account's balance out on the customer's behalf
     * (admin panel, "Pay out"). Requires customer withdrawals to be switched
     * on for the store (and so a mint); IGNORES the store's minimum
     * withdrawal; everything else — destination shapes, balance, liquidity,
     * fee absorption, bookkeeping, reconciliation — is the payer path.
     *
     * @param string $actor  the operator's username, for the admin log
     * @return array{ok:bool, error:?string, pending?:bool, withdrawal?:array}
     */
    public static function adminPayout(string $accountId, string $destinationRaw, string $amountRaw, string $actor): array {
        $acct = Rewards::getAccountById($accountId);
        if (!$acct) {
            return ['ok' => false, 'error' => self::ERR_ADMIN_NO_ACCOUNT];
        }
        $store = Config::getStore((string)$acct['store_id']) ?? [];
        if (!self::isEnabled($store)) {
            return ['ok' => false, 'error' => self::ERR_ADMIN_OFF];
        }
        $offer = self::accountOffer($acct, $store, false);
        $dest = self::classifyDestination($destinationRaw);
        if ($dest === null) {
            return ['ok' => false, 'error' => self::ERR_DESTINATION];
        }
        $amt = self::resolveAmount($dest, $amountRaw, $offer['currency'], $store);
        if (isset($amt['error'])) {
            return ['ok' => false, 'error' => $amt['error']];
        }
        if ($amt['micro'] > $offer['balanceMicro']) {
            return ['ok' => false, 'error' => self::ERR_ADMIN_OVER_BALANCE];
        }
        return self::executePayout($store, (string)$acct['id'], null, (string)$acct['username'],
            $dest, $amt['micro'], $amt['sats'], $offer['currency'], $actor);
    }

    /**
     * The amount of a payout in rewards micro-units and sats: a BOLT11
     * dictates it, otherwise the typed figure (whole sats on a sat store,
     * two decimals on a fiat one).
     *
     * @return array{micro:int, sats:int}|array{error:string}
     */
    private static function resolveAmount(array $dest, string $amountRaw, string $cur, array $store): array {
        if ($dest['type'] === self::DEST_BOLT11) {
            $sats = (int)$dest['amountSats'];
            if ($sats <= 0) {
                return ['error' => self::ERR_AMOUNTLESS];
            }
            $micro = Rewards::satsToMicro($sats, $cur, $store);
            if ($micro === null) {
                return ['error' => self::ERR_NO_RATE];
            }
            // A whole-sat balance on a sat store is exact; on a fiat store
            // the floor leaves a fraction of a cent with the payer.
        } else {
            $txt = trim($amountRaw);
            if ($txt === '' || !preg_match($cur === 'sat' ? '/^\d+$/' : '/^\d+(\.\d{1,2})?$/', $txt)) {
                return ['error' => self::ERR_AMOUNT];
            }
            try {
                $micro = Rewards::toMicro($txt);
            } catch (InvalidArgumentException $e) {
                return ['error' => self::ERR_AMOUNT];
            }
            $sats = Rewards::microToSats($micro, $cur, $store);
            if ($sats === null) {
                return ['error' => self::ERR_NO_RATE];
            }
        }
        if ($micro <= 0 || $sats < 1) {
            return ['error' => self::ERR_AMOUNT];
        }
        return ['micro' => $micro, 'sats' => $sats];
    }

    /**
     * Debit, then pay — shared by the payer path and the operator's payout.
     * $invoiceId is the paid invoice a payer requested from (null for an
     * admin payout); $actor the operator (null for the payer).
     */
    private static function executePayout(
        array $store, string $accountId, ?string $invoiceId, string $username,
        array $dest, int $micro, int $sats, string $cur, ?string $actor
    ): array {
        require_once __DIR__ . '/invoice.php';
        require_once __DIR__ . '/lightning_address.php';
        $storeId = (string)$store['id'];
        $liquidity = self::mintBalanceSats($store);
        if ($liquidity === null) {
            return ['ok' => false, 'error' => self::ERR_NO_RATE];
        }
        if ($sats + self::feeBufferSats($sats) > $liquidity) {
            return ['ok' => false, 'error' => self::ERR_LIQUIDITY];
        }
        $who = $actor !== null ? ' by ' . $actor : '';

        // ---- serialise against every other payout from this store ----
        $fundsLock = cashupay_acquire_lock('funds_' . $storeId);
        if (!$fundsLock) {
            return ['ok' => false, 'error' => self::ERR_BUSY];
        }
        try {
            try {
                LightningAddress::assertNoPendingWithdrawal($storeId);
            } catch (Exception $e) {
                return ['ok' => false, 'error' => self::ERR_BUSY];
            }

            // ---- debit first, then pay ----
            $wid = Database::generateId('rww');
            $now = time();
            Database::insert('rewards_withdrawals', [
                'id' => $wid,
                'account_id' => $accountId,
                'store_id' => $storeId,
                'invoice_id' => $invoiceId,
                'amount_micro' => $micro,
                'currency' => $cur,
                'amount_sats' => $sats,
                'destination_type' => $dest['type'],
                'destination' => $dest['display'],
                'status' => self::STATUS_PENDING,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (!Rewards::debitWithdrawal($accountId, $wid, $micro, $cur)) {
                Database::delete('rewards_withdrawals', 'id = ?', [$wid]);
                return ['ok' => false, 'error' => $actor !== null ? self::ERR_ADMIN_OVER_BALANCE : self::ERR_OVER_BALANCE];
            }

            $quoteId = null;
            $stage = 'wallet';
            try {
                $bolt11 = self::fetchPayoutInvoice($dest, $sats);
                $stage = 'mint';
                // For a sat mint the melt quote must match what we asked the
                // wallet for; a fiat mint quotes in its own unit, so the
                // amount bound does not apply there (the LUD-06 / noffer /
                // bolt11 checks already pinned the sats).
                $satMint = in_array(strtolower((string)($store['mint_unit'] ?? 'sat')), ['sat', 'sats'], true);
                $result = LightningAddress::meltToBolt11(
                    $storeId, $bolt11, $satMint ? $sats : null,
                    function (string $q) use ($wid, &$quoteId): void {
                        $quoteId = $q;
                        Database::update('rewards_withdrawals', ['melt_quote_id' => $q, 'updated_at' => time()], 'id = ?', [$wid]);
                    }
                );
            } catch (Throwable $e) {
                return self::handlePayoutFailure($wid, $accountId, $micro, $cur, $stage, $quoteId, $e, $store, $invoiceId, $username, $who);
            }

            $feeSats = self::feeToSats((int)($result['fee'] ?? 0), $store);
            Database::update('rewards_withdrawals', [
                'status' => self::STATUS_PAID,
                'fee_sats' => $feeSats,
                'preimage' => $result['preimage'] ?? null,
                'error' => null,
                'updated_at' => time(),
            ], 'id = ?', [$wid]);
            require_once __DIR__ . '/dev_fee.php';
            try {
                MeltLog::record($storeId, $sats, $feeSats, $dest['display'], $result['preimage'] ?? null, self::MELT_NOTE);
            } catch (Throwable $e) {
                error_log('[rewards-withdraw] melt log failed for ' . $wid . ': ' . $e->getMessage());
            }
            AdminLog::log('rewards', $actor !== null ? 'payout' : 'withdraw', $storeId, $invoiceId, $username,
                'Rewards withdrawal of ' . Rewards::formatMicro($micro, $cur) . ' (' . $sats . ' sats, fee ' . $feeSats
                . ' sats) paid to ' . self::typeLabel($dest['type']) . $who);
            return [
                'ok' => true,
                'error' => null,
                'withdrawal' => [
                    'id' => $wid,
                    'display' => Rewards::formatMicro($micro, $cur),
                    'sats' => $sats,
                    'destinationType' => $dest['type'],
                    'destination' => $dest['display'],
                ],
            ];
        } finally {
            cashupay_release_lock($fundsLock);
        }
    }

    /** A BOLT11 for exactly $sats from the payer's destination (throws). */
    private static function fetchPayoutInvoice(array $dest, int $sats): string {
        switch ($dest['type']) {
            case self::DEST_BOLT11:
                return $dest['value'];
            case self::DEST_LNADDRESS:
                return LightningAddress::getInvoice($dest['value'], $sats, self::MEMO);
            case self::DEST_LNURL:
                require_once __DIR__ . '/dev_fee.php';
                $params = LnurlPay::resolve($dest['value']);
                if ($params === null) {
                    throw new Exception('LNURL endpoint did not answer');
                }
                $msat = $sats * 1000;
                if ($msat < (int)$params['minSendable'] || $msat > (int)$params['maxSendable']) {
                    throw new Exception('amount outside the LNURL endpoint\'s range');
                }
                return LnurlPay::fetchInvoice($params, $sats, self::MEMO);
            case self::DEST_NOFFER:
                require_once __DIR__ . '/clink/client.php';
                $resolved = ClinkClient::requestInvoice($dest['value'], $sats, self::MEMO);
                return (string)$resolved['bolt11'];
        }
        throw new Exception('unknown destination type');
    }

    /**
     * Settle the bookkeeping after a payout exception. Nothing was spent
     * when the failure came before the melt quote hook fired (wallet /
     * quote stage) or when the library says the mint definitively rejected
     * the melt: refund at once. Otherwise the mint may still be paying:
     * keep the row pending for reconcilePending().
     */
    private static function handlePayoutFailure(
        string $wid, string $accountId, int $micro, string $cur, string $stage, ?string $quoteId,
        Throwable $e, array $store, ?string $invoiceId, string $username, string $who = ''
    ): array {
        $msg = \SafeHttp::logExcerpt($e->getMessage(), 300);
        $definitive = $quoteId === null
            || ($e instanceof \Cashu\CashuProtocolException && $e->isDefinitive())
            || str_contains($e->getMessage(), 'Lightning payment failed');
        $storeId = (string)$store['id'];
        $action = $who !== '' ? 'payout' : 'withdraw';
        if ($definitive) {
            try {
                Rewards::refundWithdrawal($accountId, $wid, $micro, $cur);
            } catch (Throwable $re) {
                error_log('[rewards-withdraw] refund failed for ' . $wid . ': ' . $re->getMessage());
            }
            Database::update('rewards_withdrawals', [
                'status' => self::STATUS_FAILED, 'error' => $msg, 'updated_at' => time(),
            ], 'id = ?', [$wid]);
            AdminLog::log('rewards', $action, $storeId, $invoiceId, $username,
                'Rewards withdrawal of ' . Rewards::formatMicro($micro, $cur) . $who . ' failed (' . $stage . '): ' . $msg
                . ' — balance refunded');
            return ['ok' => false, 'error' => $stage === 'wallet' ? self::ERR_WALLET : self::ERR_PAYOUT_FAILED];
        }
        Database::update('rewards_withdrawals', ['error' => $msg, 'updated_at' => time()], 'id = ?', [$wid]);
        AdminLog::log('rewards', $action, $storeId, $invoiceId, $username,
            'Rewards withdrawal of ' . Rewards::formatMicro($micro, $cur) . $who . ' is pending at the mint (' . $msg
            . '); the cron settles it against melt quote ' . $quoteId);
        return ['ok' => false, 'pending' => true, 'error' => self::ERR_PENDING];
    }

    /** A melt result's fee (mint unit) in sats. */
    private static function feeToSats(int $fee, array $store): int {
        if ($fee <= 0) {
            return 0;
        }
        $unit = strtolower((string)($store['mint_unit'] ?? 'sat'));
        if (in_array($unit, ['sat', 'sats'], true)) {
            return $fee;
        }
        try {
            return ExchangeRates::convertMintUnitToSats(
                $fee, $unit, $store['price_provider_primary'] ?? null, $store['price_provider_secondary'] ?? null
            );
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function typeLabel(string $type): string {
        return match ($type) {
            self::DEST_BOLT11 => 'a Lightning invoice',
            self::DEST_LNURL => 'an LNURL',
            self::DEST_NOFFER => 'a CLINK noffer',
            default => 'a Lightning address',
        };
    }

    // ---------------- Reconciliation (cron) ----------------

    /**
     * Resolve withdrawals left 'pending': the melt quote decides. PAID keeps
     * the debit (and finalises the row), UNPAID / expired refunds, PENDING is
     * left for the next tick; an unreachable mint leaves the row alone. A row
     * that never reached the melt (no quote id) refunds once it is older
     * than $graceSeconds — nothing of the store's was spent.
     *
     * @return array{checked:int, paid:int, refunded:int, still_pending:int}
     */
    public static function reconcilePending(int $graceSeconds = 120): array {
        $out = ['checked' => 0, 'paid' => 0, 'refunded' => 0, 'still_pending' => 0];
        $cutoff = time() - max(0, $graceSeconds);
        $rows = Database::fetchAll(
            "SELECT * FROM rewards_withdrawals WHERE status = ? AND created_at <= ? ORDER BY created_at ASC LIMIT 50",
            [self::STATUS_PENDING, $cutoff]
        );
        if ($rows === []) {
            return $out;
        }
        require_once __DIR__ . '/invoice.php';
        foreach ($rows as $row) {
            $out['checked']++;
            $wid = (string)$row['id'];
            $micro = (int)$row['amount_micro'];
            $cur = (string)$row['currency'];
            $accountId = (string)$row['account_id'];
            $quoteId = $row['melt_quote_id'] ?? null;
            if ($quoteId === null || $quoteId === '') {
                self::finishRefund($row, 'no melt was started');
                $out['refunded']++;
                continue;
            }
            try {
                $wallet = Invoice::getWalletInstance((string)$row['store_id']);
                $q = $wallet->checkMeltQuote((string)$quoteId);
            } catch (Throwable $e) {
                error_log('[rewards-withdraw] reconcile could not read quote ' . $quoteId . ': ' . $e->getMessage());
                $out['still_pending']++;
                continue;
            }
            $state = strtoupper((string)$q->state);
            if ($state === 'PAID') {
                Database::update('rewards_withdrawals', [
                    'status' => self::STATUS_PAID,
                    'preimage' => $q->paymentPreimage,
                    'error' => null,
                    'updated_at' => time(),
                ], 'id = ? AND status = ?', [$wid, self::STATUS_PENDING]);
                require_once __DIR__ . '/dev_fee.php';
                try {
                    MeltLog::record((string)$row['store_id'], (int)$row['amount_sats'], 0, (string)$row['destination'],
                        $q->paymentPreimage, self::MELT_NOTE);
                } catch (Throwable $e) {
                    error_log('[rewards-withdraw] melt log failed for ' . $wid . ': ' . $e->getMessage());
                }
                AdminLog::log('rewards', 'withdraw', (string)$row['store_id'], $row['invoice_id'] ?? null, null,
                    'Pending rewards withdrawal ' . $wid . ' confirmed paid by the mint');
                $out['paid']++;
                continue;
            }
            if ($state === 'PENDING') {
                $out['still_pending']++;
                continue;
            }
            // UNPAID (or anything else, e.g. expired): the proofs were not
            // spent for this payout.
            self::finishRefund($row, 'melt quote ' . $state);
            $out['refunded']++;
        }
        return $out;
    }

    private static function finishRefund(array $row, string $why): void {
        $wid = (string)$row['id'];
        try {
            Rewards::refundWithdrawal((string)$row['account_id'], $wid, (int)$row['amount_micro'], (string)$row['currency']);
        } catch (Throwable $e) {
            error_log('[rewards-withdraw] refund failed for ' . $wid . ': ' . $e->getMessage());
            return;
        }
        Database::update('rewards_withdrawals', [
            'status' => self::STATUS_FAILED,
            'error' => trim((string)($row['error'] ?? '') . ' [' . $why . ']'),
            'updated_at' => time(),
        ], 'id = ? AND status = ?', [$wid, self::STATUS_PENDING]);
        AdminLog::log('rewards', 'withdraw', (string)$row['store_id'], $row['invoice_id'] ?? null, null,
            'Pending rewards withdrawal ' . $wid . ' did not go through (' . $why . '); balance refunded');
    }

    // ---------------- Reserve fill (invoice creation) ----------------

    /**
     * How far the mint is below the reserve, in sats (0 when at or above it,
     * when the reserve does not apply, or when the balance cannot be valued).
     */
    public static function shortfallSats(array $store): int {
        $reserve = self::reserveSats($store);
        if ($reserve <= 0) {
            return 0;
        }
        $balance = self::mintBalanceSats($store);
        if ($balance === null) {
            return 0;
        }
        return max(0, $reserve - $balance);
    }

    /**
     * Should this invoice's Lightning rail go to the mint first? Same gate as
     * the fee redirect: only when the shortfall is at least the invoice
     * amount, so one invoice never overshoots the reserve.
     */
    public static function shouldFill(array $store, int $invoiceSats): bool {
        if ($invoiceSats <= 0) {
            return false;
        }
        $shortfall = self::shortfallSats($store);
        return $shortfall > 0 && $shortfall >= $invoiceSats;
    }

    /** Move the (first) mint step of a Lightning walk to the front. */
    public static function frontMintStep(array $steps): array {
        $mint = null;
        $rest = [];
        foreach ($steps as $step) {
            if ($mint === null && ($step['kind'] ?? '') === 'mint') {
                $mint = $step;
                continue;
            }
            $rest[] = $step;
        }
        if ($mint === null) {
            return $steps;
        }
        return array_merge([$mint], $rest);
    }

    /** Admin-only attempt-log detail for a fill decision. */
    public static function fillDetail(array $store, int $invoiceSats): string {
        $reserve = self::reserveSats($store);
        $balance = self::mintBalanceSats($store) ?? 0;
        return 'Cashu mint tried first to fill the rewards reserve (mint balance ' . $balance . ' of ' . $reserve
            . ' sats reserve; invoice ' . $invoiceSats . ' sats); the configured Lightning paths follow if the mint cannot quote';
    }

    // ---------------- Admin helpers ----------------

    /** Recent withdrawals of one store (admin). */
    public static function listForStore(string $storeId, int $limit = 50): array {
        $limit = max(1, min(500, $limit));
        return Database::fetchAll(
            "SELECT w.*, a.username FROM rewards_withdrawals w JOIN rewards_accounts a ON a.id = w.account_id
              WHERE w.store_id = ? ORDER BY w.created_at DESC LIMIT {$limit}",
            [$storeId]
        );
    }
}
