# Cash back rewards

BareBits ships an optional, per-store **cash back rewards** program: a
percentage of every payment is credited to a rewards account the payer
names, and that balance can be spent on the payer's next invoice at the
same store — up to covering it entirely. It is a loyalty mechanism, not a
wallet: balances are bookkeeping on your own server, nothing is custodied
and nothing leaves the server.

The pitch to merchants is simple. Card processors charge several percent;
BareBits charges 1%. Give a slice of the difference back as rewards and
your customers have a reason to come back and pay with Bitcoin again — and
you are *still* ahead.

## Enabling it

Rewards are off by default and switched on per store.

- **Setup wizard** — the "(Optional) Enable Rewards" screen (shown for
  every install type and when adding a store) takes the checkbox and the
  percentage; "Skip for now" leaves rewards off.
- **Store settings → Rewards card** — the same two controls afterwards,
  plus the currency the balances are kept in, the withdrawal switch with
  its minimum and mint reserve (see below) and a link to the Rewards
  view.
- **Admin → Rewards view** — an admin-only list of every rewards account
  (search by username; balance with its fiat/sats equivalent, lifetime
  earned, spent and withdrawn, how many devices can self-withdraw, last
  activity) with a CSV export and, on stores with customer withdrawals on, a
  **Pay out** button per account (see below). It can show one store or all
  stores. A store with rewards off can be switched on from here
  (percentage + "Enable rewards"); changes afterwards go through the Store
  settings card. A balance line "+ X held for an open invoice" is money the
  customer applied to an invoice that is not paid yet: it becomes spent when
  that invoice is paid and returns to the balance if it expires or the
  customer removes it.

The percentage must be between **0.0001% and 50%**, with up to four
decimal places.

## The money model

**Earn basis is net.** The percentage applies to what the payer actually
paid — the invoice amount minus any rewards they applied to it. Rewards
never earn rewards, so an invoice covered entirely by rewards earns
nothing.

**Balances live in the store's rewards currency.** When rewards are first
enabled for a store, the store's default currency at that moment becomes
its *rewards currency* (`sat`, or a fiat code such as `USD`) and balances
are kept in it from then on. Internally every balance is an integer number
of **micro-units** (one millionth of a sat or of a cent-bearing fiat unit),
so the fraction of a cent or of a sat a small invoice earns carries over
exactly to the next one; only display rounds (two decimals for fiat, whole
sats for sat) and only spending rounds (whole units of the invoice's
currency, floored).

**Accounts are per store.** The same username at two stores is two
unrelated accounts; nothing is shared between stores.

**Changing the store's default currency** while accounts hold balances
prompts the admin for a decision: **convert** every balance (and every open
reservation) to the new currency at today's rate, or **keep** them in the
old rewards currency. With "keep", balances continue to be displayed with
their converted value but are never moved.

**Lifecycle of a spend.** Applying rewards *reserves* the amount on the
account; settlement *commits* it (lifetime spent); an invoice that expires
or is marked invalid before it is paid *releases* it back to the balance. A
zero-conf on-chain payment that is later reversed (the invoice goes from
Settled to Invalid) *reverses* the earn, floored at zero. Each of those
steps is a `rewards_ledger` row keyed on (invoice, kind), so no race
between pollers can ever apply one twice.

## The payer's side

On a **pending** invoice of a store with rewards enabled, the payment page
offers **Apply rewards** next to the "Pay with … wallet" button of every
payment method; clicking it opens a username form below the QR code. The
payer types their username; their whole balance is applied, capped at the
invoice amount:

- **Partial coverage** — the amount owed drops (the original amount is
  shown struck through), every QR code and payment option is re-issued for
  the new amount, and a "Rewards applied: −X (username) · Remove" line
  appears. **Remove** undoes it before paying: the reservation is released
  and the invoice is re-issued at the full amount.
- **Full coverage** — when the balance covers the invoice, it settles on
  the spot (status `Settled`, payment rail `rewards`, zero sats received)
  and the payer lands on the paid screen.

On the **paid** screen:

- If rewards were applied, the account is known, so the earn is credited
  to it automatically — the page says "X in rewards credited to
  *username*".
- Otherwise the page says what the payer is due and asks for a username to
  claim it. Pick a hard-to-guess one — there is no password, and many
  people use their phone number. An account is created on first claim. The
  claim stays available on that paid page for **24 hours** after
  settlement; after that the unclaimed earn simply disappears. **Skip**
  dismisses the prompt (and follows the shop's redirect URL when the
  invoice has one).

Usernames are **3 to 64 letters and digits**, matched case-insensitively
(`Alice` and `alice` are the same account). There is no password: a
username is a usability feature, not a security boundary — anyone who
knows it can spend that balance on an invoice at that store. The
payment-page actions are rate limited per client like every other
payment-page request, which blunts guessing but does not make a short
username safe. Say so to your customers, and keep balances modest.

### What is excluded

- **Tip jar invoices** neither earn nor spend rewards.
- Invoices that are not `New` cannot have rewards applied; rewards cannot
  be applied twice to one invoice; and an invoice whose currency cannot be
  priced at the moment (no exchange rate) refuses the apply.

### Edge cases the implementation handles

- **Static shared on-chain / eCash address.** Stores that receive at a
  single fixed address tell invoices apart by their exact amount. When
  rewards change the amount, the *previous* total stays attributable to the
  invoice (`onchain_amount_alternates` / `ecx_amount_alternates`): the
  tweak picker treats it as used and the poller accepts either amount, so
  a payer who already sent the old amount still settles the invoice.
- **Fee-redirected invoices.** An invoice whose Lightning payment was
  redirected to a fee destination re-fetches a bolt11 from the same payee
  at the reduced amount; the redirect gate still holds because the owed
  fee covered the original, larger amount. A fee on-chain address is
  unique per invoice, so it is simply re-amounted.
- **Zero-conf reversal.** A Settled invoice later marked Invalid reverses
  its earn (never below zero) and leaves the committed spend as it is.
- **Expiry.** An invoice that expires with rewards applied releases the
  reservation back to the account.

## Withdrawing rewards to the payer's own wallet

Optionally, a store can let payers take their balance **out** instead of
spending it at the store. Switch it on in **Store settings → Rewards card →
"Let customers withdraw rewards to their own Lightning wallet"**. It
requires a Cashu mint on the store, because the payout is a Lightning
payment made by the store's mint wallet: a store without one is shown a
prompt that opens the mint set-up instead of saving.

**On the paid screen**, once the rewards account is known — rewards were
applied to the invoice, or the payer has just claimed the earn — and the
browser is one that has paid under that username before (see *Which
devices can withdraw*), a **Withdraw my rewards** button appears. It opens
a small form:

- **Destination** — a Lightning address (`name@wallet.com`), a raw
  LNURL-pay string (`lnurl1…`), a CLINK noffer (`noffer1…`) or a BOLT11
  Lightning invoice (a `lightning:` prefix is tolerated).
- **Amount** — in the rewards currency (whole sats on a sat store, up to
  two decimals on a fiat one), pre-filled with the most the payer can take
  right now. A pasted BOLT11 brings its own amount and the field locks; an
  amountless invoice is refused.

The payer receives exactly the requested amount. **The store pays the
Lightning fee**: the mint's fee reserve comes out of the store's mint
balance on top of the payout.

The button only shows when the payout can actually happen: the offered
maximum is the smaller of the payer's balance and what the mint holds
(minus a small fee buffer), and it must reach the store's **minimum
withdrawal**. The minimum is set in the Rewards card, in the currency the
balances are kept in (blank = none). If the mint is short, the button is
simply absent — the payer keeps the balance and can spend it at the store
as before.

Bookkeeping: the amount is taken off the account first (ledger kind
`withdraw`, keyed on the withdrawal, so several withdrawals can follow one
paid invoice), then paid. A payout that definitively fails is refunded on
the spot (`withdraw_refund`). A payout whose outcome is uncertain — the
mint accepted the melt but the response was lost — stays `pending` in
`rewards_withdrawals` and the cron settles it against the mint's melt
quote: paid stays paid, unpaid is refunded. Lifetime withdrawn totals show
in the Rewards view and its CSV.

### Which devices can withdraw

Self-service withdrawal is tied to the **device**. When a payer claims an
earn, or applies a balance to an invoice that then gets paid, the browser
they did it in receives a long-lived first-party cookie
(`cashupay_rewards_device`, 400 days, HttpOnly, refreshed on use) and is
recorded as a device that has paid under that username. The server keeps
only a hash of the cookie's secret. From then on that browser sees the
Withdraw button on any paid invoice tied to the account; an account can
have any number of such devices (a phone and a laptop, say), each earning
its place the same way.

A browser that has not paid under the username — a payment link opened on
another device, a new phone, a browser whose cookies were cleared, a
customer who typed their username on the merchant's own checkout screen —
sees no button. Instead the paid screen says: *"Withdrawals are only
available on a device that has paid with this rewards username before. The
store can pay out your rewards on request."* The balance is not shown to
such a browser. There is no reset or re-enrollment step: the customer's
next paid invoice on the new device (claim or apply) enrolls it, or you pay
them out yourself.

### Paying a customer out from the admin panel

In **Admin → Rewards view**, every account on a store whose customer
withdrawals are on has a **Pay out** button. It opens a dialog showing the
balance, how many devices can self-withdraw, and the most the mint can pay
right now; you paste the destination the customer gives you (Lightning
address, LNURL, noffer or BOLT11) and an amount, pre-filled with that
maximum. It uses the same payout engine and bookkeeping as the customer's
own withdrawal — debit first, pay, refund on a definite failure, cron
reconciliation for an ambiguous one — and the store pays the Lightning fee.
Two differences: it **ignores the store's minimum withdrawal**, and it is
refused while customer withdrawals are switched off for the store. Store
admins can pay out accounts of the stores they hold. The admin event log
records the payout with the operator's username; the `rewards_withdrawals`
row has no invoice.

**Security.** Withdrawals do not add a password: the username remains the
only key, as everywhere else in rewards. Someone who guessed a username can
spend that balance *at your store*. The device rule above means the paid
screen will not offer a withdrawal to a device that merely knows the name
(a shared payment link, for example), and it never shows the balance to
such a device. It does **not** stop a determined attacker: paying any small
invoice and claiming its earn to the guessed username enrolls *their*
device for that account, after which they can cash the balance out. This
was a deliberate choice of usability over security. Tell your customers to
pick hard-to-guess usernames, keep the percentage and balances modest, and
consider a minimum withdrawal. The payment-page rate limit blunts guessing
but does not remove this risk.

### The mint reserve

Withdrawals need funds in the mint, but a store that cashes out to a
Lightning wallet sweeps its mint empty on every cron tick. The **Mint
reserve (sats)** field in the Rewards card (shown while withdrawals are
on; the reserve is tied to that switch) is the amount the store keeps in
the mint for payouts:

- **Automatic cashout leaves it in the mint.** The sweep only drains what
  sits above the reserve. On a fiat mint the reserve is converted at the
  current rate; when no rate is available the store is skipped for that
  tick rather than swept.
- **It fills itself from incoming payments.** While the mint holds less
  than the reserve, an invoice whose amount fits the shortfall has its
  Lightning rail routed to the **mint first** — the same no-overpay gate as
  the fee redirect, so the reserve is never overshot by more than one
  invoice. A larger invoice keeps the normal order. The store's Cashu
  maximum payment size still applies, a fee-redirected invoice is left
  alone, and if the mint cannot quote, the configured Lightning paths are
  tried as usual. The invoice's attempt log says when the mint was tried
  first for the reserve.
- **Fees due are still paid out of it.** The cron fee settlement ignores
  the reserve.
- **Your own withdrawals may dip into it.** The Withdraw dialog warns when
  an amount would leave the mint below the reserve, and lets you proceed.

### Why not on-chain?

Cashu mints only pay out over Lightning: the protocol's melt methods are
BOLT11 (and, on some mints, BOLT12), and the bundled wallet library speaks
the BOLT11 endpoints. The server itself holds only watch-only xpubs for
its on-chain rail, so it cannot sign an on-chain spend, and no
Lightning-to-on-chain swap provider is currently available. An on-chain
withdrawal would need a mint implementing an on-chain melt method (plus
library support) or a live swap provider.

## WooCommerce

The WordPress plugin never changes an order total — the gateway invoiced
the full amount and the server settled it. Instead, when a BareBits-paid
order completes, the plugin fetches the invoice once over the Greenfield
API and adds an **order note** describing what happened, for example:

- *Customer applied 1.20 USD of BareBits rewards (account alice); the
  remaining 8.80 USD was paid in Bitcoin. Customer earned 0.09 USD in
  BareBits rewards (claimed by alice).*
- *Paid entirely with BareBits rewards (account alice).*
- *Customer earned 0.09 USD in BareBits rewards (unclaimed).*

The note is written once per order (meta `barebits_rewards_note_added`);
an unreachable server is ignored silently — the order is already paid.

## API

`GET /api/v1/stores/{storeId}/invoices/{invoiceId}` carries a `rewards`
object when anything rewards-related happened on the invoice, and omits
the key otherwise. The same object rides the `InvoiceSettled` webhook as
`invoice.rewards`.

```json
"rewards": {
  "appliedAmount": "1.20",
  "appliedCurrency": "USD",
  "appliedUsername": "alice",
  "fullCoverage": false,
  "earnedAmount": "0.09",
  "earnedCurrency": "USD",
  "earnedClaimed": true,
  "earnedUsername": "alice"
}
```

| Field | Meaning |
|---|---|
| `appliedAmount`, `appliedCurrency` | Rewards spent on this invoice (null when none). |
| `appliedUsername` | The account they came from. |
| `fullCoverage` | `true` when rewards covered the whole invoice (`paymentRail` is then `rewards`). |
| `earnedAmount`, `earnedCurrency` | Cash back earned by paying this invoice, in the store's rewards currency (null when none). |
| `earnedClaimed` | Whether the earn has been credited to an account. |
| `earnedUsername` | The account it was credited to (null while unclaimed). |

`paymentRail` on a fully covered invoice is `rewards`; an invoice list or
CSV export shows the same value.

## Data

Everything is local to your installation's SQLite database:
`rewards_accounts` (one row per store + username, with balance, reserved,
lifetime earned, spent and withdrawn), `rewards_ledger` (every movement),
`rewards_withdrawals` (every payout to a payer's own wallet, with its
destination type and outcome; operator payouts carry no invoice),
`rewards_account_devices` (which devices may self-withdraw from which
account — a hash of each device cookie, never the cookie itself), and the
`rewards_*` columns on `invoices`. Usernames are often phone numbers —
treat the Rewards view and its CSV export as customer data. See
[PRIVACY.md](../PRIVACY.md) §7.
