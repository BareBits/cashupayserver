"""Admin UI: rewards withdrawals + mint reserve in the Store settings →
Rewards card (includes/rewards_withdraw.php).

* The withdrawal switch reveals the minimum / reserve fields (hidden while
  off); the minimum's currency label follows the rewards currency; the
  reserve line reports the mint balance and the shortfall.
* A valid save persists switch + minimum + reserve through
  action=save_rewards_settings and survives a reload.
* Withdrawals cannot be ticked on without rewards (inline error, nothing
  saved).
* A store WITHOUT a Cashu mint: ticking the switch shows the mint prompt, the
  save is refused client-side with the same inline error, and "Set up a Cashu
  mint" opens the Lightning payments card at its Cashu section and the
  enable-mint modal. The server refuses too (needsMint) when the request is
  made directly.
* The Rewards view table gains a Withdrawn column.
* The operator's Withdraw dialog warns (and does not block) when the amount
  would dip into the reserve.

Run with: pytest tests/ui/test_admin_rewards_withdraw_ui.py -v
"""
from __future__ import annotations

import sqlite3
import time
import uuid

import pytest
import requests

from conftest import ConfiguredPayserver
from fixtures.browser import (
    dashboard_seq,
    expand_settings_cards,
    wait_for_dashboard_settled,
    wait_for_store_settings_loaded,
)

pytestmark = pytest.mark.ui

MICRO = 1_000_000


def _login(page, configured: ConfiguredPayserver) -> None:
    page.add_init_script(f"localStorage.setItem('selectedStoreId', {configured.store_id!r})")
    page.set_default_timeout(15000)
    page.goto(f"{configured.handle.url}/admin")
    page.fill("#password-input", configured.admin_password)
    page.click("#password-submit")
    page.wait_for_selector("#app", state="visible")
    page.wait_for_selector("#nav-rewards:not(.hidden)")


def _reveal_store_cards(page, configured: ConfiguredPayserver, selector: str) -> None:
    page.locator('.nav-item[data-view="stores"]').click()
    for attempt in range(3):
        expand_settings_cards(page)
        wait_for_store_settings_loaded(page, configured.store_id)
        wait_for_dashboard_settled(page)
        page.evaluate(
            "() => document.querySelectorAll('.view.active .card.collapsible')"
            ".forEach(c => c.classList.remove('collapsed'))"
        )
        try:
            page.wait_for_selector(selector, state="visible", timeout=5000)
            return
        except Exception:
            if attempt == 2:
                raise


def _set_toggle(page, el_id: str, checked: bool) -> None:
    # The toggle's <input> is CSS-hidden: set it and fire change like a click would.
    page.evaluate(
        "([id, c]) => { const el = document.getElementById(id); el.checked = c;"
        " el.dispatchEvent(new Event('change', { bubbles: true })); }",
        [el_id, checked],
    )


def _store_row(configured: ConfiguredPayserver) -> tuple:
    with sqlite3.connect(configured.handle.db_path) as db:
        return db.execute(
            "SELECT rewards_enabled, rewards_withdraw_enabled, rewards_withdraw_min_micro, rewards_reserve_sats"
            " FROM stores WHERE id = ?",
            (configured.store_id,),
        ).fetchone()


def _wait_store_row(configured: ConfiguredPayserver, predicate, timeout: float = 15.0) -> tuple:
    deadline = time.monotonic() + timeout
    row = _store_row(configured)
    while not predicate(row) and time.monotonic() < deadline:
        time.sleep(0.2)
        row = _store_row(configured)
    assert predicate(row), f"stores row {row!r} did not reach the expected state"
    return row


def _seed_account(configured: ConfiguredPayserver, username: str, balance_sats: int, withdrawn_sats: int) -> None:
    now = int(time.time())
    with configured.handle.db() as db:
        db.execute(
            "INSERT INTO rewards_accounts (id, store_id, username, username_key, balance_micro, reserved_micro,"
            " earned_micro, spent_micro, withdrawn_micro, created_at, updated_at, last_activity_at)"
            " VALUES (?, ?, ?, ?, ?, 0, ?, 0, ?, ?, ?, ?)",
            ("rwa_" + uuid.uuid4().hex[:12], configured.store_id, username, username.lower(),
             balance_sats * MICRO, (balance_sats + withdrawn_sats) * MICRO, withdrawn_sats * MICRO, now, now, now),
        )


# --------------------------------------------------------------------------- card


def test_rewards_card_withdrawal_controls_save_and_reload(shared_configured: ConfiguredPayserver, page) -> None:
    cfg = shared_configured
    _login(page, cfg)
    _reveal_store_cards(page, cfg, "#btn-save-rewards")

    # Fresh store: switch off, fields hidden, no prompt (the store has a mint).
    assert not page.is_checked("#rewards-withdraw-enabled")
    assert page.locator("#rewards-withdraw-fields").is_hidden()
    assert page.locator("#rewards-mint-prompt").is_hidden()

    # Ticking the switch reveals the fields; the minimum is in the rewards
    # currency (sats here) and the reserve line reports the mint balance.
    _set_toggle(page, "rewards-withdraw-enabled", True)
    page.wait_for_selector("#rewards-withdraw-fields:not(.hidden)")
    assert page.locator("#rewards-mint-prompt").is_hidden()
    assert page.text_content("#rewards-withdraw-min-cur").strip() == "sats"
    assert "The mint currently holds" in page.text_content("#rewards-reserve-line")

    # Withdrawals without rewards: refused inline, nothing saved.
    _set_toggle(page, "rewards-enabled", False)
    page.fill("#rewards-percent", "2")
    page.click("#btn-save-rewards")
    page.wait_for_selector("#rewards-error:not(.hidden)")
    assert "Enable rewards before enabling withdrawals" in page.text_content("#rewards-error")
    assert _store_row(cfg) == (0, 0, 0, 0), _store_row(cfg)

    # Valid save: rewards on, withdrawals on, minimum 250 sats, reserve 5000.
    _set_toggle(page, "rewards-enabled", True)
    page.fill("#rewards-percent", "2")
    page.fill("#rewards-withdraw-min", "250")
    page.fill("#rewards-reserve-sats", "5000")
    seq = dashboard_seq(page)
    page.click("#btn-save-rewards")
    _wait_store_row(cfg, lambda r: r == (1, 1, 250 * MICRO, 5000))
    wait_for_dashboard_settled(page, after_seq=seq)
    assert page.locator("#rewards-error").is_hidden()
    page.wait_for_function("() => document.getElementById('rewards-reserve-sats').value === '5000'")
    line = page.text_content("#rewards-reserve-line")
    assert "short of the reserve" in line, line

    # Server-side validation lands inline (fractional sats minimum).
    page.fill("#rewards-withdraw-min", "12.5")
    page.click("#btn-save-rewards")
    page.wait_for_function(
        "() => document.getElementById('rewards-error').textContent.includes('whole number')"
    )
    assert _store_row(cfg)[2] == 250 * MICRO, "refusal saved nothing"

    # Reload: the payload repopulates the card.
    page.reload()
    page.wait_for_selector("#app", state="visible")
    _reveal_store_cards(page, cfg, "#btn-save-rewards")
    page.wait_for_function("() => document.getElementById('rewards-withdraw-min').value === '250'")
    assert page.is_checked("#rewards-withdraw-enabled")
    assert page.input_value("#rewards-reserve-sats") == "5000"
    assert page.locator("#rewards-withdraw-fields").is_visible()

    # Switch off: the fields hide; the figures stay stored.
    _set_toggle(page, "rewards-withdraw-enabled", False)
    page.wait_for_function("() => document.getElementById('rewards-withdraw-fields').classList.contains('hidden')")
    seq = dashboard_seq(page)
    page.click("#btn-save-rewards")
    _wait_store_row(cfg, lambda r: r == (1, 0, 250 * MICRO, 5000))
    wait_for_dashboard_settled(page, after_seq=seq)


def test_rewards_card_prompts_for_a_mint(shared_configured: ConfiguredPayserver, page) -> None:
    cfg = shared_configured
    # Take the mint away from this test's store: the card must route the
    # operator to the mint set-up instead of saving.
    with cfg.handle.db() as db:
        db.execute("UPDATE stores SET mint_url = NULL, seed_phrase = NULL, rewards_enabled = 1, rewards_percent = 1,"
                   " rewards_currency = 'sat' WHERE id = ?", (cfg.store_id,))
    _login(page, cfg)
    _reveal_store_cards(page, cfg, "#btn-save-rewards")

    assert page.locator("#rewards-mint-prompt").is_hidden(), "prompt only once the switch is ticked"
    _set_toggle(page, "rewards-withdraw-enabled", True)
    page.wait_for_selector("#rewards-mint-prompt:not(.hidden)")
    assert "has none yet" in page.text_content("#rewards-mint-prompt")

    # Saving is refused client-side with the same message; nothing saved.
    page.click("#btn-save-rewards")
    page.wait_for_selector("#rewards-error:not(.hidden)")
    assert "Set up a mint" in page.text_content("#rewards-error")
    assert _store_row(cfg)[1] == 0

    # The server refuses too, with the needsMint flag.
    s = requests.Session()
    r = s.post(f"{cfg.handle.url}/admin", data={"action": "login", "username": "admin", "password": cfg.admin_password}, timeout=15)
    r.raise_for_status()
    r = s.post(
        f"{cfg.handle.url}/admin",
        data={"action": "save_rewards_settings", "store_id": cfg.store_id, "enabled": "1", "percent": "1",
              "withdraw_enabled": "1", "withdraw_min": "", "reserve_sats": ""},
        headers={"X-CSRF-Token": r.json()["csrfToken"]},
        timeout=15,
    )
    assert r.status_code == 400, r.text
    assert r.json().get("needsMint") is True, r.text
    assert _store_row(cfg)[1] == 0

    # "Set up a Cashu mint": the Lightning payments card opens at its Cashu
    # section and the enable-mint modal is up.
    page.evaluate("() => { document.getElementById('card-lightning-payments').classList.add('collapsed');"
                  " document.getElementById('ln-section-cashu').classList.add('collapsed'); }")
    page.click("#btn-rewards-setup-mint")
    page.wait_for_selector("#modal-enable-mint.visible", state="visible")
    assert not page.evaluate("() => document.getElementById('card-lightning-payments').classList.contains('collapsed')")
    assert not page.evaluate("() => document.getElementById('ln-section-cashu').classList.contains('collapsed')")
    assert page.locator("#enable-mint-url").is_visible()


# --------------------------------------------------------------------------- view + withdraw dialog


def test_rewards_view_shows_withdrawn_and_withdraw_dialog_warns_about_reserve(shared_configured: ConfiguredPayserver, page) -> None:
    cfg = shared_configured
    with cfg.handle.db() as db:
        db.execute("UPDATE stores SET rewards_enabled = 1, rewards_percent = 1.5, rewards_currency = 'sat',"
                   " rewards_withdraw_enabled = 1, rewards_reserve_sats = 100000 WHERE id = ?", (cfg.store_id,))
    _seed_account(cfg, "Alice", balance_sats=1500, withdrawn_sats=700)

    _login(page, cfg)
    page.click('.nav-item[data-view="rewards"]')
    page.wait_for_selector("#view-rewards.active")
    page.wait_for_selector("#rewards-table")
    headers = page.evaluate("() => [...document.querySelectorAll('#rewards-table thead th')].map(th => th.textContent.trim())")
    assert "Withdrawn" in headers, headers
    cells = page.locator("#all-rewards tr.rewards-row[data-username='Alice'] td").all_inner_texts()
    assert any("700 sats" in c for c in cells), cells

    # Withdraw dialog: an amount that dips into the reserve warns, the button
    # stays enabled (operator decision: warn, allow). The store's mint holds
    # nothing in this test, so any amount dips.
    page.click('.nav-item[data-view="dashboard"]')
    wait_for_dashboard_settled(page)
    page.click("#btn-withdraw")
    page.wait_for_selector("#modal-withdraw.visible", state="visible")
    assert page.locator("#withdraw-reserve-warning").is_hidden()
    page.fill("#withdraw-address", "ops@example.test")
    page.fill("#withdraw-amount", "10")
    page.dispatch_event("#withdraw-amount", "input")
    page.evaluate("() => updateWithdrawInfo()")
    page.wait_for_selector("#withdraw-reserve-warning:not(.hidden)")
    warn = page.text_content("#withdraw-reserve-warning")
    assert "100,000 sats reserve" in warn.replace(" ", ",").replace("\xa0", ","), warn
    assert "customer rewards withdrawals" in warn
