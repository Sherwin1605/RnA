"""Kiểm thử an toàn: combo thiếu thành phần, giữ bàn khi chờ cọc, tiền về nhưng không còn bàn."""

from __future__ import annotations

import datetime as dt
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import db  # noqa: E402
import harness_tools  # noqa: E402
import kb_catalog  # noqa: E402


def _db_ready() -> bool:
    try:
        with db.get_conn(autocommit=True) as conn:
            conn.execute("SELECT 1").fetchone()
        return True
    except Exception:
        return False


pytestmark = pytest.mark.skipif(not _db_ready(), reason="PostgreSQL not reachable")


def _day(days: int) -> str:
    return (harness_tools._today_vn() + dt.timedelta(days=days)).isoformat()


def _user_id(email: str) -> int:
    with db.get_conn(autocommit=True) as conn:
        return int(conn.execute("SELECT id FROM users WHERE email = %s", (email,)).fetchone()["id"])


@pytest.fixture
def customer() -> int:
    db.ensure_harness_schema()
    return _user_id("customer@demo.local")


@pytest.fixture
def other_user() -> int:
    return _user_id("admin@demo.local")


@pytest.fixture
def actions():
    """Thu gom yêu cầu AI đã tạo rồi xoá cùng đơn sinh ra."""
    ids: list[int] = []
    yield ids
    with db.transaction() as conn:
        for aid in ids:
            row = conn.execute("SELECT resulting_reservation_id AS rid FROM ai_action_requests WHERE id = %s", (aid,)).fetchone()
            if row and row["rid"]:
                conn.execute("DELETE FROM reservations WHERE id = %s", (row["rid"],))
            conn.execute("DELETE FROM ai_action_requests WHERE id = %s", (aid,))


@pytest.fixture
def bare_combo():
    """Combo đang bán nhưng chưa nhập món nào (giống dữ liệu trên bản chạy thật)."""
    with db.transaction() as conn:
        cid = int(
            conn.execute(
                "INSERT INTO combos (code, name, segment, price, min_people, max_people, description, is_active, sort_order) "
                "VALUES ('SAFE99', 'Combo chưa nhập món', 'medium', 300000, 3, 4, 'Bữa cơm Việt.', 1, 999) RETURNING id"
            ).fetchone()["id"]
        )
    yield cid
    with db.transaction() as conn:
        conn.execute("DELETE FROM combos WHERE id = %s", (cid,))


def _combo_codes(dietary: list[str]) -> tuple[set[str], dict]:
    res = harness_tools.tool_query_menu_and_combos({"party_size": 4, "dietary": dietary, "include_combos": True})
    return {c["code"] for c in res["combos"]}, res


# --- Combo và dị ứng -------------------------------------------------------

def test_combo_without_dishes_is_not_offered_to_allergic_guest(bare_combo):
    codes, res = _combo_codes(["no_seafood"])
    assert "SAFE99" not in codes
    assert "SAFE99" in res["combos_unverified"]


def test_combo_without_dishes_is_still_listed_without_dietary_limits(bare_combo):
    codes, res = _combo_codes([])
    assert "SAFE99" in codes
    combo = next(c for c in res["combos"] if c["code"] == "SAFE99")
    assert combo["contents_known"] is False


def test_combo_filter_reads_recipes_of_its_dishes(bare_combo):
    """Tên món không lộ hải sản nhưng công thức có tôm thì combo vẫn bị loại."""
    with db.transaction() as conn:
        dish = conn.execute(
            "INSERT INTO menu_items (category_id, name, description, price, is_active) "
            "VALUES ((SELECT MIN(id) FROM menu_categories), 'Món thử công thức', 'Món thử.', 1000, 1) RETURNING id"
        ).fetchone()["id"]
        ing = conn.execute(
            "SELECT id FROM ingredients WHERE name ILIKE 'Tôm%%' ORDER BY id LIMIT 1"
        ).fetchone()["id"]
        conn.execute("INSERT INTO menu_item_ingredients (menu_item_id, ingredient_id, quantity) VALUES (%s, %s, 0.1)", (dish, ing))
        conn.execute("INSERT INTO combo_items (combo_id, menu_item_id, item_name) VALUES (%s, %s, 'Món thử công thức')", (bare_combo, dish))
    try:
        codes, _ = _combo_codes(["no_seafood"])
        assert "SAFE99" not in codes
    finally:
        with db.transaction() as conn:
            conn.execute("DELETE FROM combo_items WHERE combo_id = %s", (bare_combo,))
            conn.execute("DELETE FROM menu_item_ingredients WHERE menu_item_id = %s", (dish,))
            conn.execute("DELETE FROM menu_items WHERE id = %s", (dish,))


def test_kb_does_not_claim_unknown_combo_is_seafood_free(bare_combo):
    docs = {d["id"]: d for d in kb_catalog.build_live_catalog()}
    text = docs[f"combo:{bare_combo}"]["content_markdown"]
    assert "không có hải sản" not in text
    assert "chưa có danh sách món" in text
    assert "không hải sản" not in docs[f"combo:{bare_combo}"]["metadata"]["dietary_tags"]


# --- Giữ bàn trong lúc chờ chuyển khoản ------------------------------------

VIP = {"start_time": "18:00", "party_size": 4, "reservation_type": "table", "table_no": "T03", "contact_name": "Khách Thử", "contact_phone": "0909123456"}


def test_table_awaiting_deposit_is_held_for_other_guests(customer, other_user, actions):
    args = {**VIP, "date": _day(80)}
    first = harness_tools.tool_propose_booking_and_payment(args, user_id=customer)
    actions.append(first["action_id"])
    assert first["status"] == "awaiting_payment"

    second = harness_tools.tool_propose_booking_and_payment(args, user_id=other_user)
    if second.get("action_id"):
        actions.append(second["action_id"])
    assert second["ok"] is False
    assert "T03" in second["error"]


def test_hold_is_released_after_expiry(customer, other_user, actions):
    args = {**VIP, "date": _day(81)}
    first = harness_tools.tool_propose_booking_and_payment(args, user_id=customer)
    actions.append(first["action_id"])
    with db.transaction() as conn:
        conn.execute("UPDATE ai_action_requests SET expires_at = NOW() - INTERVAL '1 minute' WHERE id = %s", (first["action_id"],))

    second = harness_tools.tool_propose_booking_and_payment(args, user_id=other_user)
    assert second["ok"] is True, second
    actions.append(second["action_id"])


def test_own_hold_does_not_block_the_same_guest(customer, actions):
    args = {**VIP, "date": _day(82)}
    for _ in range(2):
        res = harness_tools.tool_propose_booking_and_payment(args, user_id=customer)
        assert res["ok"] is True, res
        actions.append(res["action_id"])


# --- Tiền về nhưng không xếp được bàn --------------------------------------

@pytest.fixture
def fill_day(customer):
    """Đặt kín mọi bàn của một ngày."""
    created: list[int] = []

    def _fill(date: str) -> None:
        with db.transaction() as conn:
            cid = harness_tools._ensure_customer_id(conn, customer)
            rid = conn.execute(
                "INSERT INTO reservations (code, customer_id, reservation_type, title, party_size, reservation_date, start_time, end_time, status) "
                "VALUES (%s, %s, 'table', 'Kín bàn', 2, %s, '10:00', '22:00', 'confirmed') RETURNING id",
                (f"RBFULL{date[2:4]}{date[5:7]}{date[8:]}", cid, date),
            ).fetchone()["id"]
            conn.execute("INSERT INTO reservation_tables (reservation_id, table_id) SELECT %s, id FROM tables WHERE is_active = 1", (rid,))
            created.append(int(rid))

    yield _fill
    with db.transaction() as conn:
        for rid in created:
            conn.execute("DELETE FROM reservations WHERE id = %s", (rid,))


def _paid(prop: dict, suffix: str = "") -> dict:
    return harness_tools.handle_sepay_paid_event(
        payment_reference=prop["payment_reference"],
        event_id=f"TEST-SAFE-{prop['action_id']}{suffix}",
        amount=prop["deposit_amount"],
    )


def test_paid_but_full_goes_to_manager_with_money_recorded(customer, actions, fill_day):
    day = _day(83)
    prop = harness_tools.tool_propose_booking_and_payment(
        {"date": day, "start_time": "11:30", "party_size": 6, "reservation_type": "party"}, user_id=customer
    )
    actions.append(prop["action_id"])
    assert prop["requires_admin_approval"] is False
    fill_day(day)

    res = _paid(prop)
    assert res["ok"] is True
    state = harness_tools.get_action_status(prop["action_id"], customer)
    assert state["status"] == "awaiting_admin_approval"
    assert state["paid_amount"] == prop["deposit_amount"]
    assert "paid_no_table" in {r["code"] for r in state["guardrail_reasons"]}

    # Quản lý duyệt khi vẫn chưa có bàn: báo lỗi rõ ràng, không vỡ, yêu cầu vẫn chờ.
    dec = harness_tools.admin_decide_action(action_id=prop["action_id"], admin_user_id=_user_id("admin@demo.local"), decision="approve")
    assert dec["ok"] is False
    assert harness_tools.get_action_status(prop["action_id"], customer)["status"] == "awaiting_admin_approval"


def test_payment_after_rejection_is_not_booked_silently(customer, other_user, actions):
    prop = harness_tools.tool_propose_booking_and_payment(
        {"date": _day(84), "start_time": "11:30", "party_size": 6, "reservation_type": "party"}, user_id=customer
    )
    actions.append(prop["action_id"])
    harness_tools.admin_decide_action(action_id=prop["action_id"], admin_user_id=other_user, decision="reject", review_note="Bận")

    assert _paid(prop)["ok"] is True
    state = harness_tools.get_action_status(prop["action_id"], customer)
    assert state["status"] == "awaiting_admin_approval"
    assert state["resulting_reservation_id"] is None
    assert state["paid_amount"] == prop["deposit_amount"]


# --- Thời gian -------------------------------------------------------------

@pytest.mark.parametrize("days", [181, 3650])
def test_assistant_rejects_dates_too_far_ahead(days):
    res = harness_tools.tool_calculate_deposit_quote({"date": _day(days), "start_time": "12:00", "party_size": 2})
    assert res["ok"] is False


def test_assistant_rejects_time_already_past_today(monkeypatch):
    now = harness_tools._now_vn().replace(hour=15, minute=0)
    monkeypatch.setattr(harness_tools, "_now_vn", lambda: now)
    args = {"date": now.date().isoformat(), "party_size": 2}
    assert harness_tools.tool_calculate_deposit_quote({**args, "start_time": "14:00"})["ok"] is False
    assert harness_tools.tool_calculate_deposit_quote({**args, "start_time": "16:00"})["ok"] is True


# --- Chuyển thiếu tiền -----------------------------------------------------

def test_underpaid_transfer_returns_quickly_and_keeps_waiting(customer, actions):
    """Từng tự khoá chính mình: ghi nhật ký bằng kết nối thứ hai trong lúc đang giữ khoá dòng yêu cầu."""
    from concurrent.futures import ThreadPoolExecutor

    prop = harness_tools.tool_propose_booking_and_payment(
        {"date": _day(85), "start_time": "11:30", "party_size": 6, "reservation_type": "party"}, user_id=customer
    )
    actions.append(prop["action_id"])
    pool = ThreadPoolExecutor(1)
    job = pool.submit(
        harness_tools.handle_sepay_paid_event, payment_reference=prop["payment_reference"], event_id="TEST-UNDER", amount=1000
    )
    try:
        res = job.result(timeout=5)
    finally:
        # Gỡ khoá nếu còn treo để fixture dọn được dữ liệu.
        with db.get_conn(autocommit=True) as conn:
            conn.execute(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity "
                "WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock'"
            )
        pool.shutdown(wait=True)
    assert res["amount_ok"] is False
    assert harness_tools.get_action_status(prop["action_id"], customer)["status"] == "awaiting_payment"
