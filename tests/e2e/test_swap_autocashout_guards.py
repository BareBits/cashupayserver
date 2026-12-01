"""End-to-end tests for the auto-cashout / submarine-swap guard-rails.

No swap provider is registered (Zeus and Boltz both suspended service in
August 2026 — see app/includes/swap/factory.php), so the rail can never work
and the guards are now mostly refusals. Covered behavior (all enforced
server-side in admin.php; swaps are store-only — the old site-wide switch and
its get/save_swap_settings actions are gone):
  - The dashboard payload reports swaps.providersAvailable === false and an
    empty knownProviders list.
  - Forcing submarine swaps on is refused by save_store_swaps whatever else
    the store has (checked before the on-chain requirement); turning them
    OFF, and saving the other card settings, still works.
  - Selecting on-chain auto-cashout (mode '1') is refused by save_auto_melt
    for the same reason, with or without an on-chain xpub/address; the
    Lightning mode saves and never touches the store swaps flag.
  - The legacy tri-state '-1' ("inherit") is rejected outright by both
    save_auto_melt and save_store_swaps — the mode must be '0' or '1'.
"""
from __future__ import annotations

import sqlite3

import requests

from conftest import ConfiguredPayserver


# Store flag values mirrored from SwapsConfig / SwapAutoMelt.
FORCE_ON = 1
FORCE_SWAP = 1


def _post(shared_configured: ConfiguredPayserver, action: str, **fields) -> requests.Response:
    return shared_configured.admin.s.post(
        f"{shared_configured.handle.url}/admin",
        data={"action": action, **fields},
        headers={"X-CSRF-Token": shared_configured.admin.csrf_token},
        timeout=15,
    )


def _set_static_onchain(db_path: str, store_id: str) -> None:
    """Give the store a (non-empty) static on-chain address directly in the DB.
    The guards only check that an xpub / static address is present, not its
    validity, so this is enough to flip storeHasOnchain() true without bitcoind."""
    conn = sqlite3.connect(db_path)
    try:
        conn.execute(
            "UPDATE stores SET onchain_address_mode = 'static', "
            "onchain_static_address = ?, onchain_xpub = NULL WHERE id = ?",
            ("bcrt1qexampleaddrxxxxxxxxxxxxxxxxxxxxxxxx0", store_id),
        )
        conn.commit()
    finally:
        conn.close()


def _store_swap_flag(db_path: str, store_id: str) -> int | None:
    conn = sqlite3.connect(db_path)
    try:
        conn.row_factory = sqlite3.Row
        row = conn.execute(
            "SELECT swaps_enabled FROM stores WHERE id = ?", (store_id,)
        ).fetchone()
        return None if row is None else row["swaps_enabled"]
    finally:
        conn.close()


# ---------- refusal guards (no on-chain configured) ----------


def test_dashboard_reports_no_swap_providers(shared_configured: ConfiguredPayserver) -> None:
    r = shared_configured.admin.s.get(
        f"{shared_configured.handle.url}/admin",
        params={"api": "dashboard", "store_id": shared_configured.store_id},
        timeout=15,
    )
    assert r.ok, r.text
    swaps = r.json()["swaps"]
    assert swaps["providersAvailable"] is False, swaps
    assert swaps["knownProviders"] == [], swaps
    assert swaps["providerOrder"] == [], "the built-in default order is empty too"


def test_force_store_swap_without_onchain_is_rejected(shared_configured: ConfiguredPayserver) -> None:
    # The no-provider refusal comes first: nothing the operator can do on
    # the Bitcoin tab would make the rail work.
    r = _post(
        shared_configured, "save_store_swaps",
        store_id=shared_configured.store_id,
        enabled="1",
        provider_order="zeus",
    )
    assert r.status_code == 400, r.text
    assert "no swap providers" in r.json()["error"].lower()


def test_onchain_automelt_without_onchain_is_rejected(shared_configured: ConfiguredPayserver) -> None:
    r = _post(
        shared_configured, "save_auto_melt",
        store_id=shared_configured.store_id,
        enabled="1",
        threshold="2000",
        mode_override=str(FORCE_SWAP),
    )
    assert r.status_code == 400, r.text
    assert "no submarine swap providers" in r.json()["error"].lower()


# ---------- legacy tri-state values are dead ----------


def test_automelt_rejects_legacy_inherit_mode(shared_configured: ConfiguredPayserver) -> None:
    # '-1' meant "inherit the site default"; the site default is gone, so the
    # value is now a 400 rather than being silently normalized on write.
    r = _post(
        shared_configured, "save_auto_melt",
        store_id=shared_configured.store_id,
        enabled="1",
        threshold="2000",
        mode_override="-1",
    )
    assert r.status_code == 400, r.text
    assert "mode" in r.json()["error"].lower()


def test_store_swaps_rejects_legacy_inherit_value(shared_configured: ConfiguredPayserver) -> None:
    r = _post(
        shared_configured, "save_store_swaps",
        store_id=shared_configured.store_id,
        enabled="-1",
        provider_order="boltz",
    )
    assert r.status_code == 400, r.text
    assert "enabled" in r.json()["error"].lower()


# ---------- with on-chain configured: swap mode / swaps still refused ----------


def _automelt_mode(db_path: str, store_id: str) -> int:
    conn = sqlite3.connect(db_path)
    try:
        return conn.execute(
            "SELECT auto_melt_use_swap FROM stores WHERE id = ?", (store_id,)
        ).fetchone()[0]
    finally:
        conn.close()


def test_onchain_automelt_refused_even_with_onchain(shared_configured: ConfiguredPayserver) -> None:
    _set_static_onchain(shared_configured.handle.db_path, shared_configured.store_id)
    flag_before = _store_swap_flag(shared_configured.handle.db_path, shared_configured.store_id)

    # There is no site-wide switch any more: the old site-settings actions
    # fall through to the unknown-action handler.
    for dead_action in ("get_swap_settings", "save_swap_settings"):
        gone = _post(shared_configured, dead_action)
        assert gone.status_code == 400, (dead_action, gone.status_code, gone.text[:200])
        assert gone.json().get("error") == "Unknown action", (dead_action, gone.text[:200])

    r = _post(
        shared_configured, "save_auto_melt",
        store_id=shared_configured.store_id,
        enabled="1",
        threshold="2000",
        mode_override=str(FORCE_SWAP),
    )
    assert r.status_code == 400, (r.status_code, r.text)
    assert "no submarine swap providers" in r.json()["error"].lower()
    # A refused save touches nothing: mode stays Lightning, swaps flag as it was.
    assert _automelt_mode(shared_configured.handle.db_path, shared_configured.store_id) == 0
    assert _store_swap_flag(shared_configured.handle.db_path, shared_configured.store_id) == flag_before

    # The Lightning mode saves normally and does not force the swaps flag.
    r = _post(
        shared_configured, "save_auto_melt",
        store_id=shared_configured.store_id,
        enabled="1",
        threshold="2000",
        mode_override="0",
    )
    assert r.ok, (r.status_code, r.text)
    body = r.json()
    assert body["success"] is True, r.text
    # Destination lists moved to save_lightning_payments; save_auto_melt no
    # longer echoes an addresses array.
    assert "addresses" not in body, body
    assert _automelt_mode(shared_configured.handle.db_path, shared_configured.store_id) == 0
    assert _store_swap_flag(shared_configured.handle.db_path, shared_configured.store_id) == flag_before


def test_force_store_swap_with_onchain_is_refused(shared_configured: ConfiguredPayserver) -> None:
    _set_static_onchain(shared_configured.handle.db_path, shared_configured.store_id)
    r = _post(
        shared_configured, "save_store_swaps",
        store_id=shared_configured.store_id,
        enabled="1",
        provider_order="zeus,boltz",
    )
    assert r.status_code == 400, r.text
    assert "no swap providers" in r.json()["error"].lower()
    assert _store_swap_flag(shared_configured.handle.db_path, shared_configured.store_id) != FORCE_ON


def test_turning_store_swaps_off_still_saves(shared_configured: ConfiguredPayserver) -> None:
    """A store that had swaps on before the providers went away must be able
    to switch them off (and save the rest of the card) through the same
    action; only enabling is refused."""
    db = shared_configured.handle.db_path
    conn = sqlite3.connect(db)
    try:
        conn.execute("UPDATE stores SET swaps_enabled = 1 WHERE id = ?", (shared_configured.store_id,))
        conn.commit()
    finally:
        conn.close()
    assert _store_swap_flag(db, shared_configured.store_id) == FORCE_ON

    r = _post(
        shared_configured, "save_store_swaps",
        store_id=shared_configured.store_id,
        enabled="0",
        provider_order="",
        fee_fallback_max_pct="2.5",
        strict_no_mint_fallback="0",
    )
    assert r.ok, r.text
    assert r.json()["success"] is True
    assert _store_swap_flag(db, shared_configured.store_id) == 0
    conn = sqlite3.connect(db)
    try:
        pct = conn.execute(
            "SELECT swaps_fee_fallback_max_pct FROM stores WHERE id = ?", (shared_configured.store_id,)
        ).fetchone()[0]
    finally:
        conn.close()
    assert pct == 2.5, "the other card settings saved alongside the OFF"


def test_enabling_store_swaps_requires_a_provider(shared_configured: ConfiguredPayserver) -> None:
    # enabled=1 with an empty provider_order can never produce a working swap
    # rail, so the save is refused rather than persisting a dead setting.
    _set_static_onchain(shared_configured.handle.db_path, shared_configured.store_id)
    r = _post(
        shared_configured, "save_store_swaps",
        store_id=shared_configured.store_id,
        enabled="1",
        provider_order="",
    )
    assert r.status_code == 400, r.text
    assert "provider" in r.json()["error"].lower()
