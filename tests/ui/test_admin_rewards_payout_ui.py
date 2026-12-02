"""Admin UI: the operator pays a customer's rewards out (Rewards view →
Pay out → RewardsWithdraw::adminPayout), in a real browser against the
regtest stack (nutshell mint + LND payer + the LNURL-pay mock that hands out
LND invoices).

  1. A customer pays a 20,000-sat invoice and claims 1,000 sats (the mint
     now holds the funds; one device enrolled).
  2. The Rewards view shows a Devices column (1) and a Pay out button on the
     account. The dialog reports the balance and the device count, pre-fills
     the maximum, and — with the store's minimum set ABOVE the balance — still
     pays 300 sats to the customer's Lightning address: toast, table refreshed
     to 700, rewards_withdrawals row without an invoice, admin log line naming
     the operator, the receiving node holds +300.
  3. Refusals show inline (bad destination, above the balance).
  4. With customer withdrawals switched off the button is gone.
"""
from __future__ import annotations

import time

import pytest

from conftest import ConfiguredPayserver
from fixtures.lnd import LndHandle
from fixtures.lnurlp_server import LnurlpServer

pytestmark = pytest.mark.ui

MICRO = 1_000_000
USERNAME = "payoutme7"


def _configure_store(cfg: ConfiguredPayserver, *, withdraw_enabled: int = 1, min_sats: int = 0) -> None:
    with cfg.handle.db() as db:
        db.execute(
            "UPDATE stores SET rewards_enabled = 1, rewards_percent = 5, rewards_currency = 'sat',"
            " rewards_withdraw_enabled = ?, rewards_withdraw_min_micro = ?, rewards_reserve_sats = 0 WHERE id = ?",
            (withdraw_enabled, min_sats * MICRO, cfg.store_id),
        )


def _balance_sats(cfg: ConfiguredPayserver, username: str) -> int:
    with cfg.handle.db() as db:
        r = db.execute(
            "SELECT balance_micro FROM rewards_accounts WHERE store_id = ? AND username_key = ?",
            (cfg.store_id, username.lower()),
        ).fetchone()
    return int(r["balance_micro"]) // MICRO if r else 0


def _bolt11(invoice: dict) -> str:
    return invoice["checkout"]["paymentMethods"]["BTC-LightningNetwork"]["destination"]


def _pay_and_claim(page, cfg: ConfiguredPayserver, lnd_payer: LndHandle, username: str) -> None:
    inv = cfg.greenfield.create_invoice(cfg.store_id, amount="20000", currency="sat")
    page.goto(f"{cfg.handle.url}/payment?id={inv['id']}")
    page.wait_for_function(
        "() => { const el = document.getElementById('qr-lightning'); return el && el.childElementCount > 0; }"
    )
    lnd_payer.pay_invoice_sync(_bolt11(inv), timeout=30)
    page.wait_for_function(
        "() => { const el = document.getElementById('payment-success'); return el && el.classList.contains('show'); }",
        timeout=30000,
    )
    page.wait_for_selector("#rewards-claim", state="visible")
    page.fill("#rewards-claim-username", username)
    page.click("#rewards-claim-submit")
    page.wait_for_selector("#rewards-credited", state="visible")


def _login_admin(page, cfg: ConfiguredPayserver) -> None:
    page.add_init_script(f"localStorage.setItem('selectedStoreId', {cfg.store_id!r})")
    page.goto(f"{cfg.handle.url}/admin")
    page.fill("#password-input", cfg.admin_password)
    page.click("#password-submit")
    page.wait_for_selector("#app", state="visible")
    page.wait_for_selector("#nav-rewards:not(.hidden)")


def _open_rewards_view(page, cfg: ConfiguredPayserver) -> None:
    page.click('.nav-item[data-view="rewards"]')
    page.wait_for_selector("#view-rewards.active")
    page.wait_for_selector("#rewards-table, #rewards-empty")
    if page.input_value("#rewards-store-filter") != cfg.store_id:
        page.select_option("#rewards-store-filter", cfg.store_id)
        page.wait_for_selector("#rewards-table, #rewards-empty")


def _row(page, username: str):
    return page.locator(f"#all-rewards tr.rewards-row[data-username='{username}']")


def test_operator_pays_out_a_customers_rewards(
    shared_configured_with_lnurlp: ConfiguredPayserver,
    lnurlp_server_shared: LnurlpServer,
    lnd_payer: LndHandle,
    page,
) -> None:
    cfg = shared_configured_with_lnurlp
    page.set_default_timeout(20000)
    _configure_store(cfg)

    # 1. A customer earns 1,000 sats on one device (funds the mint too).
    _pay_and_claim(page, cfg, lnd_payer, USERNAME)
    assert _balance_sats(cfg, USERNAME) == 1000

    # The store's minimum is now put ABOVE the balance: the customer could
    # not self-withdraw, the operator still can.
    _configure_store(cfg, min_sats=5000)

    # 2. Rewards view: Devices column + Pay out.
    _login_admin(page, cfg)
    _open_rewards_view(page, cfg)
    headers = page.evaluate("() => [...document.querySelectorAll('#rewards-table thead th')].map(th => th.textContent.trim())")
    assert "Devices" in headers, headers
    row = _row(page, USERNAME)
    row.wait_for(state="visible")
    assert row.locator("td.rw-devices").inner_text().strip() == "1"
    assert row.locator(".rewards-payout-btn").count() == 1
    row.locator(".rewards-payout-btn").click()
    page.wait_for_selector("#modal-rewards-payout.visible", state="visible")
    page.wait_for_function("() => !document.getElementById('btn-rewards-payout-confirm').disabled")
    summary = " ".join(page.text_content("#rewards-payout-summary").split())
    assert summary.startswith(f"{USERNAME} (") and "holds 1,000 sats in rewards." in summary, summary
    assert "1 device has paid under this username" in summary, summary
    assert page.input_value("#rewards-payout-amount") == "1000", "pre-filled with the maximum"
    hint = page.text_content("#rewards-payout-hint")
    assert "Up to 1,000 sats" in hint and "minimum withdrawal does not apply" in hint, hint

    # 3. Refusals stay in the dialog.
    page.fill("#rewards-payout-destination", "not a destination")
    page.click("#btn-rewards-payout-confirm")
    page.wait_for_selector("#rewards-payout-error:not(.hidden)")
    assert "Lightning address, LNURL, CLINK noffer or Lightning invoice" in page.text_content("#rewards-payout-error")
    page.fill("#rewards-payout-destination", "test@example.test")
    page.fill("#rewards-payout-amount", "1001")
    page.click("#btn-rewards-payout-confirm")
    page.wait_for_function(
        "() => { const e = document.getElementById('rewards-payout-error');"
        " return !e.classList.contains('hidden') && e.textContent.includes(\"account's balance\"); }"
    )
    assert _balance_sats(cfg, USERNAME) == 1000

    # 2b. The payout: 300 sats below the store's 5,000-sat minimum.
    receiver_before = lnd_payer.channel_balance_sat()
    page.fill("#rewards-payout-amount", "300")
    page.click("#btn-rewards-payout-confirm")
    # The dialog closes and the toast names the amount; the table reloads.
    page.wait_for_function(
        "() => document.getElementById('toast').textContent.includes('300 sats paid out')"
        " || !document.getElementById('modal-rewards-payout').classList.contains('visible')",
        timeout=60000,
    )
    page.wait_for_selector("#modal-rewards-payout.visible", state="hidden", timeout=15000)
    page.wait_for_function(
        f"() => {{ const r = document.querySelector(\"#all-rewards tr.rewards-row[data-username='{USERNAME}']\");"
        " return r && r.textContent.includes('700 sats'); }"
    )
    assert _balance_sats(cfg, USERNAME) == 700
    with cfg.handle.db() as db:
        rows = [dict(r) for r in db.execute(
            "SELECT * FROM rewards_withdrawals WHERE store_id = ? ORDER BY created_at", (cfg.store_id,)
        ).fetchall()]
        logs = [r["message"] for r in db.execute(
            "SELECT message FROM admin_event_log WHERE category = 'rewards' AND store_id = ? AND context = 'payout'", (cfg.store_id,)
        ).fetchall()]
    assert len(rows) == 1 and rows[0]["status"] == "paid" and rows[0]["amount_sats"] == 300, rows
    assert rows[0]["invoice_id"] is None and rows[0]["destination_type"] == "lnaddress", rows
    assert any("paid to a Lightning address by admin" in m for m in logs), logs
    deadline = time.monotonic() + 30
    while time.monotonic() < deadline and lnd_payer.channel_balance_sat() - receiver_before < 300:
        time.sleep(0.5)
    assert lnd_payer.channel_balance_sat() - receiver_before == 300
    assert any("/callback?" in r and "amount=300000" in r for r in lnurlp_server_shared.requests), lnurlp_server_shared.requests[-3:]

    # 4. Customer withdrawals off: no Pay out button, the dialog refuses.
    _configure_store(cfg, withdraw_enabled=0)
    page.click('.nav-item[data-view="dashboard"]')
    _open_rewards_view(page, cfg)
    # The table from before is still on screen while the reload is in
    # flight: wait for the re-render without the button.
    page.wait_for_function(
        f"() => {{ const r = document.querySelector(\"#all-rewards tr.rewards-row[data-username='{USERNAME}']\");"
        " return r && !r.querySelector('.rewards-payout-btn'); }"
    )
    row = _row(page, USERNAME)
    assert row.locator(".rewards-payout-btn").count() == 0, "switch off → no Pay out"
    assert row.locator("td.rw-devices").inner_text().strip() == "1"
