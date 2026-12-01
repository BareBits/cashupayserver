"""Customer payment page: "Withdraw my rewards" (RewardsWithdraw), in a real
browser against the regtest stack (nutshell mint + LND payer + the LNURL-pay
mock that hands out LND invoices).

The store runs 5 % rewards in sats with withdrawals on. One payer:

  1. Pays a 20,000-sat invoice (the mint now holds the funds), the success
     screen offers the claim; before the claim there is no withdraw button.
  2. Claims 1,000 sats: the Withdraw button appears at once (the claim answer
     carries the offer). Opening the form pre-fills the maximum (1,000),
     the payer lowers it to 400 and pastes the LNURL-mock Lightning address:
     the page reports the payout, the receiving LND node holds +400 sats,
     the account is debited to 600 and the button stays (600 ≥ minimum).
  3. A pasted BOLT11 locks the amount field.
  4. A store minimum above the balance hides the button (second payer).
"""
from __future__ import annotations

import time

import pytest

from conftest import ConfiguredPayserver
from fixtures.lnd import LndHandle
from fixtures.lnurlp_server import LnurlpServer

pytestmark = pytest.mark.ui

USERNAME = "withdrawer1"
MICRO = 1_000_000


def _configure_store(cfg: ConfiguredPayserver, *, min_sats: int = 0) -> None:
    with cfg.handle.db() as db:
        db.execute(
            "UPDATE stores SET rewards_enabled = 1, rewards_percent = 5, rewards_currency = 'sat',"
            " rewards_withdraw_enabled = 1, rewards_withdraw_min_micro = ?, rewards_reserve_sats = 0 WHERE id = ?",
            (min_sats * MICRO, cfg.store_id),
        )


def _balance_sats(cfg: ConfiguredPayserver, username: str) -> int:
    with cfg.handle.db() as db:
        r = db.execute(
            "SELECT balance_micro FROM rewards_accounts WHERE store_id = ? AND username_key = ?",
            (cfg.store_id, username.lower()),
        ).fetchone()
    return int(r["balance_micro"]) // MICRO if r else 0


def _withdrawal_rows(cfg: ConfiguredPayserver) -> list[dict]:
    with cfg.handle.db() as db:
        return [dict(r) for r in db.execute(
            "SELECT * FROM rewards_withdrawals WHERE store_id = ? ORDER BY created_at", (cfg.store_id,)
        ).fetchall()]


def _bolt11(invoice: dict) -> str:
    return invoice["checkout"]["paymentMethods"]["BTC-LightningNetwork"]["destination"]


def _open(page, cfg: ConfiguredPayserver, invoice_id: str) -> None:
    page.goto(f"{cfg.handle.url}/payment?id={invoice_id}")
    page.wait_for_function(
        "() => { const el = document.getElementById('qr-lightning'); return el && el.childElementCount > 0; }"
    )


def _wait_success(page) -> None:
    page.wait_for_function(
        "() => { const el = document.getElementById('payment-success'); return el && el.classList.contains('show'); }",
        timeout=30000,
    )


def _pay_and_claim(page, cfg: ConfiguredPayserver, lnd_payer: LndHandle, username: str, amount_sat: int = 20000) -> dict:
    inv = cfg.greenfield.create_invoice(cfg.store_id, amount=str(amount_sat), currency="sat")
    _open(page, cfg, inv["id"])
    page.wait_for_selector("#payment-pending", state="visible")
    assert page.locator("#rewards-withdraw").is_hidden(), "no withdraw offer while unpaid"
    lnd_payer.pay_invoice_sync(_bolt11(inv), timeout=30)
    _wait_success(page)
    page.wait_for_selector("#rewards-claim", state="visible")
    assert page.locator("#rewards-withdraw").is_hidden(), "no withdraw offer before the account is known"
    page.fill("#rewards-claim-username", username)
    page.click("#rewards-claim-submit")
    page.wait_for_selector("#rewards-credited", state="visible")
    return inv


def test_withdraw_rewards_to_lightning_address(
    shared_configured_with_lnurlp: ConfiguredPayserver,
    lnurlp_server_shared: LnurlpServer,
    lnd_payer: LndHandle,
    page,
) -> None:
    cfg = shared_configured_with_lnurlp
    page.set_default_timeout(20000)
    _configure_store(cfg)

    _pay_and_claim(page, cfg, lnd_payer, USERNAME)
    assert _balance_sats(cfg, USERNAME) == 1000

    # The claim answer carried the offer: the button is there right away.
    page.wait_for_selector("#rewards-withdraw-btn", state="visible")
    assert page.locator("#rewards-withdraw-form").is_hidden()
    page.click("#rewards-withdraw-btn")
    page.wait_for_selector("#rewards-withdraw-form", state="visible")
    assert page.locator("#rewards-withdraw-btn").is_hidden()
    text = " ".join(page.text_content("#rewards-withdraw-text").split())
    assert text.startswith(f"Send up to 1,000 sats of your rewards ({USERNAME})"), text
    assert "The store pays the Lightning fee" in text
    assert page.input_value("#rewards-withdraw-amount") == "1000", "pre-filled with the maximum"
    assert "Paste a Lightning invoice" in page.text_content("#rewards-withdraw-hint")

    # Cancel puts the button back; reopening keeps the form state sane.
    page.click("#rewards-withdraw-cancel")
    page.wait_for_selector("#rewards-withdraw-btn", state="visible")
    page.click("#rewards-withdraw-btn")
    page.wait_for_selector("#rewards-withdraw-form", state="visible")

    # Refusal: nonsense destination → inline error, nothing moved.
    page.fill("#rewards-withdraw-destination", "not a destination")
    page.click("#rewards-withdraw-submit")
    page.wait_for_function(
        "() => { const s = document.getElementById('rewards-withdraw-status');"
        " return s && !s.classList.contains('hidden') && s.classList.contains('error'); }"
    )
    assert "Lightning address, LNURL, CLINK noffer or Lightning invoice" in page.text_content("#rewards-withdraw-status")
    assert _balance_sats(cfg, USERNAME) == 1000
    assert _withdrawal_rows(cfg) == []

    # Payout: 400 sats to the LNURL mock, which mints an invoice on lnd_payer.
    receiver_before = lnd_payer.channel_balance_sat()
    page.fill("#rewards-withdraw-destination", "test@example.test")
    page.fill("#rewards-withdraw-amount", "400")
    page.click("#rewards-withdraw-submit")
    page.wait_for_selector("#rewards-withdrawn", state="visible", timeout=60000)
    done = " ".join(page.text_content("#rewards-withdrawn").split())
    assert done == "400 sats in rewards sent to your Lightning wallet.", done
    assert page.locator("#rewards-withdraw-form").is_hidden()
    assert page.locator("#rewards-withdraw-status").is_hidden()

    rows = _withdrawal_rows(cfg)
    assert len(rows) == 1 and rows[0]["status"] == "paid" and rows[0]["amount_sats"] == 400, rows
    assert rows[0]["destination_type"] == "lnaddress" and rows[0]["preimage"], rows
    assert _balance_sats(cfg, USERNAME) == 600

    # The receiving node got exactly the requested amount (the store paid the fee).
    deadline = time.monotonic() + 30
    while time.monotonic() < deadline and lnd_payer.channel_balance_sat() - receiver_before < 400:
        time.sleep(0.5)
    assert lnd_payer.channel_balance_sat() - receiver_before == 400
    assert any("/callback?" in r and "amount=400000" in r for r in lnurlp_server_shared.requests), lnurlp_server_shared.requests[-3:]

    # 600 sats are left and above the (zero) minimum: the button is back with
    # the new maximum.
    page.wait_for_selector("#rewards-withdraw-btn", state="visible")
    page.click("#rewards-withdraw-btn")
    page.wait_for_selector("#rewards-withdraw-form", state="visible")
    assert "Send up to 600 sats" in " ".join(page.text_content("#rewards-withdraw-text").split())

    # A pasted BOLT11 locks the amount field (its own amount is used).
    page.fill("#rewards-withdraw-destination", "lnbcrt4000n1pretendq6lbh6a0xq9vtaa5sxqmnqgw8v0f5ahkx8jsfzxzerr8lgphvlzqyq")
    page.wait_for_function("() => document.getElementById('rewards-withdraw-amount').disabled === true")
    page.fill("#rewards-withdraw-destination", "test@example.test")
    page.wait_for_function("() => document.getElementById('rewards-withdraw-amount').disabled === false")

    # Melt log + admin log on the server.
    with cfg.handle.db() as db:
        melts = db.execute("SELECT amount_sats, note FROM melts WHERE store_id = ? AND note = 'rewards_withdrawal'", (cfg.store_id,)).fetchall()
        logs = db.execute("SELECT message FROM admin_event_log WHERE category = 'rewards' AND store_id = ?", (cfg.store_id,)).fetchall()
    assert [int(m["amount_sats"]) for m in melts] == [400], [dict(m) for m in melts]
    assert any("paid to a Lightning address" in l["message"] for l in logs), [dict(l) for l in logs]


def test_withdraw_button_hidden_below_the_minimum(
    shared_configured_with_lnurlp: ConfiguredPayserver,
    lnd_payer: LndHandle,
    page,
) -> None:
    cfg = shared_configured_with_lnurlp
    page.set_default_timeout(20000)
    _configure_store(cfg, min_sats=5000)  # 5 % of 20,000 = 1,000 < 5,000

    _pay_and_claim(page, cfg, lnd_payer, "smallfry2")
    assert _balance_sats(cfg, "smallfry2") == 1000
    # The offer block is rendered (withdrawals are on) but not available.
    page.wait_for_timeout(1500)
    assert page.locator("#rewards-withdraw").is_hidden(), "minimum above the balance hides the button"
    assert page.evaluate("() => rewardsState.withdraw && rewardsState.withdraw.available") is False
