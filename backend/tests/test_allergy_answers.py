"""Khách nói dị ứng thì dữ liệu đưa cho mô hình phải an toàn, và câu trả lời không lộ mã gọi công cụ."""

from __future__ import annotations

import json
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import ai_service  # noqa: E402
import db  # noqa: E402
import harness  # noqa: E402

DSML = (
    '<｜｜DSML｜｜ calls>\n<｜｜DSML｜｜ invoke name="search_knowledge_base">\n'
    '<｜｜DSML｜｜ parameter name="query" string="true">combo chay</｜｜DSML｜｜ parameter>\n'
    "</｜｜DSML｜｜ invoke>\n</｜｜DSML｜｜ calls>"
)


def _db_ready() -> bool:
    try:
        with db.get_conn(autocommit=True) as conn:
            conn.execute("SELECT 1").fetchone()
        return True
    except Exception:
        return False


needs_db = pytest.mark.skipif(not _db_ready(), reason="PostgreSQL not reachable")


@pytest.mark.parametrize(
    "text",
    [
        "dị ứng hải sản", "Bé nhà mình bị dị ứng với hải sản", "dị ứng tôm cua", "dị ứng các loại hải sản",
        "mình không ăn được hải sản", "nhóm không ăn hải sản",
    ],
)
def test_seafood_allergy_is_recognised(text):
    assert "no_seafood" in ai_service.parse_constraints(text)["dietary"]


@pytest.mark.parametrize("text", ["không dị ứng hải sản", "không bị dị ứng hải sản", "gợi ý món hải sản"])
def test_no_allergy_is_not_misread(text):
    assert "no_seafood" not in ai_service.parse_constraints(text)["dietary"]


def _query(args, turns):
    res, _ = harness._execute_tool_call(
        "query_menu_and_combos", args, user_id=None, user_context=None, conversation_id=None, user_turns=turns, assistant_turns=[]
    )
    return res


@needs_db
def test_allergy_filter_applies_even_when_model_forgets_it():
    res = _query({"query": "COMBO04 gồm những món gì", "keyword": "COMBO04"}, ["COMBO04 gồm gì? Người dị ứng hải sản ăn được không?"])
    assert {c["code"] for c in res["combos"]} <= {"COMBO02"}
    excluded = {c["code"]: c for c in res["combos_excluded"]}
    assert "Mực nướng sa tế" in excluded["COMBO04"]["dishes"]
    assert excluded["COMBO04"]["allergens"]


@needs_db
def test_allergy_from_an_earlier_turn_still_applies():
    res = _query({"query": "combo cho 4 người", "party_size": 4}, ["mình dị ứng hải sản", "gợi ý combo cho 4 người"])
    assert "COMBO04" not in {c["code"] for c in res["combos"]}


@needs_db
def test_no_matching_combo_is_said_plainly():
    res = _query({"query": "combo", "dietary": ["no_seafood", "not_spicy"]}, ["dị ứng hải sản, không ăn cay"])
    assert res["combos"] == []
    assert "Không có combo nào" in res["combos_note"]
    assert res["dishes"]


@needs_db
def test_without_allergy_nothing_is_excluded():
    res = _query({"query": "combo cho 4 người", "party_size": 4}, ["gợi ý combo cho 4 người"])
    assert res["combos_excluded"] == []


@needs_db
def test_offline_answer_skips_unsafe_hits(monkeypatch):
    monkeypatch.setattr(harness.ai_service, "deepseek_api_key", lambda: "")
    monkeypatch.setattr(harness.ai_service, "api_key", lambda: "")
    out = harness.run_agent_turn(message="Mình dị ứng hải sản, COMBO04 Tiệc Nướng Việt mực nướng")
    assert "COMBO04" not in out["answer"] and "Mực" not in out["answer"]


# --- Mã gọi công cụ lọt vào câu trả lời ------------------------------------

def _run(monkeypatch, replies):
    sent: list[list[dict]] = []

    def fake(messages, key, model, *, with_tools=True, timeout=25.0):
        sent.append(json.loads(json.dumps(messages)))
        return {"choices": [{"message": {"content": replies[min(len(sent), len(replies)) - 1]}}]}

    monkeypatch.setattr(harness, "_call_deepseek_step", fake)
    monkeypatch.setattr(harness.ai_service, "deepseek_api_key", lambda: "k")
    monkeypatch.setattr(harness.ai_service, "api_key", lambda: "")
    return harness.run_agent_turn(message="Gợi ý combo cho 4 người"), sent


@needs_db
def test_leaked_tool_markup_is_retried(monkeypatch):
    out, sent = _run(monkeypatch, [DSML, "Dạ, mời anh/chị chọn món lẻ."])
    assert out["answer"] == "Dạ, mời anh/chị chọn món lẻ."
    assert len(sent) == 2


@needs_db
def test_text_before_leaked_markup_is_kept(monkeypatch):
    out, _ = _run(monkeypatch, ["Chưa có combo phù hợp.\n\n" + DSML])
    assert out["answer"] == "Chưa có combo phù hợp."


@needs_db
def test_markup_never_reaches_guest_even_if_repeated(monkeypatch):
    out, sent = _run(monkeypatch, [DSML])
    assert "DSML" not in out["answer"] and out["answer"].strip()
    assert out["fallback"] is True
    assert len(sent) <= 3
