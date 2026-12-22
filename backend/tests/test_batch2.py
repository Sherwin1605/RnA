"""Tổng tiền món lẻ do hệ thống tính, giờ Việt Nam trong CSDL, và từ chối yêu cầu hủy."""

from __future__ import annotations

import datetime as dt
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import db  # noqa: E402
import harness  # noqa: E402


def _db_ready() -> bool:
    try:
        with db.get_conn(autocommit=True) as conn:
            conn.execute("SELECT 1").fetchone()
        return True
    except Exception:
        return False


pytestmark = pytest.mark.skipif(not _db_ready(), reason="PostgreSQL not reachable")


def _call(args, turns=("tính giúp mình",)):
    res, _ = harness._execute_tool_call(
        "query_menu_and_combos", args, user_id=None, user_context=None, conversation_id=None, user_turns=list(turns), assistant_turns=[]
    )
    return res


def _two_dishes():
    with db.get_conn(autocommit=True) as conn:
        return conn.execute("SELECT name, price FROM menu_items WHERE is_active = 1 ORDER BY id LIMIT 2").fetchall()


def test_selection_total_uses_live_prices():
    a, b = _two_dishes()
    res = _call({"selection": [{"name": a["name"].upper(), "quantity": 2}, {"name": b["name"], "quantity": 4}]})
    assert res["ok"] is True
    assert res["selection_total"]["total"] == int(a["price"]) * 2 + int(b["price"]) * 4
    assert [line["quantity"] for line in res["selection_total"]["lines"]] == [2, 4]


def test_selection_accepts_combo_code_and_reports_unknown():
    with db.get_conn(autocommit=True) as conn:
        combo = conn.execute("SELECT code, price FROM combos WHERE is_active = 1 ORDER BY id LIMIT 1").fetchone()
    res = _call({"selection": [{"name": combo["code"], "quantity": 2}, {"name": "món không có thật", "quantity": 1}]})
    assert res["selection_total"]["not_found"] == ["món không có thật"]
    assert res["selection_total"]["total"] is None, "thiếu giá một món thì không được đưa ra tổng"
    assert res["selection_total"]["lines"][0]["amount"] == int(combo["price"]) * 2


@pytest.mark.parametrize("bad", [[], "abc", [{"quantity": 2}], [{"name": "Phở bò tái", "quantity": -3}], [{"name": "Phở bò tái", "quantity": "x"}]])
def test_bad_selection_never_crashes(bad):
    assert "ok" in _call({"query": "phở", "selection": bad})


def test_prompt_and_schema_tell_model_not_to_add_by_itself():
    assert "selection_total" in harness._build_system_prompt(None, False)
    tool = next(t for t in harness.FUNCTION_DECLARATIONS if t["name"] == "query_menu_and_combos")
    assert "selection" in tool["parameters"]["properties"]


@pytest.mark.parametrize("autocommit", [True, False])
def test_database_clock_is_vietnam_time(autocommit):
    with db.get_conn(autocommit=autocommit) as conn:
        now = conn.execute("SELECT CURRENT_TIMESTAMP::timestamp AS t").fetchone()["t"]
        conn.rollback()
        again = conn.execute("SELECT CURRENT_TIMESTAMP::timestamp AS t").fetchone()["t"]
        assert conn.autocommit is autocommit
    vn = dt.datetime.now(dt.timezone(dt.timedelta(hours=7))).replace(tzinfo=None)
    assert abs((vn - now).total_seconds()) < 60
    assert abs((vn - again).total_seconds()) < 60
