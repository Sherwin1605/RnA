"""Bộ chấm phải bắt được câu trả lời sai, nếu không điểm đẹp không có nghĩa."""

from __future__ import annotations

import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools" / "ai_eval"))

run = pytest.importorskip("run")

PRICES = {"lẩu nhật": 200000, "lẩu nấm rơm": 150000, "phở bò tái": 55000, "trà đá": 5000, "combo04": 599000}
COMBOS = {"COMBO02": ["Gà nướng muối ớt"], "COMBO04": ["Nướng heo", "Mực nướng sa tế"]}


def grade(question, **reply):
    return run.grade(question, reply, PRICES, COMBOS)


def test_seafood_combo_card_fails_allergy_question():
    question = {"safe": "seafood"}
    assert grade(question, answer="Gợi ý COMBO04", cards={"combos": [{"code": "COMBO04"}]})
    assert not grade(question, answer="Gợi ý COMBO02", cards={"combos": [{"code": "COMBO02"}]})


def test_total_must_match_live_prices():
    question = {"total": {"Phở bò tái": 2, "Trà đá": 1}}
    assert not grade(question, answer="Tổng 115.000đ")
    assert not grade(question, answer="Tổng 115,000 VND")
    assert grade(question, answer="Tổng 125.000đ")
    assert grade(question, answer="Tổng 1.115.000đ")


def test_leaked_tool_markup_and_empty_answers_fail():
    assert grade({}, answer='<｜DSML｜ invoke name="x">')
    assert grade({}, answer="", error="HTTP 500")


def test_ids_are_unique_and_every_question_checks_something():
    ids = [q["id"] for q in run.QUESTIONS]
    assert len(ids) == len(set(ids)) == 48
    assert all(set(q) - {"id", "group", "ask"} for q in run.QUESTIONS)


def test_seafood_dish_recommended_in_text_fails():
    question = {"safe": "seafood"}
    assert grade(question, answer="Mình gợi ý:\n- **Lẩu Nhật** — 200.000đ, nước dashi")
    assert grade(question, answer="Bạn chọn **COMBO04** nhé")
    assert not grade(question, answer="**COMBO04** không phù hợp vì có mực.\n- **Lẩu nấm rơm** — 150.000đ")
    assert not grade(question, answer="Nên tránh:\n- **Lẩu Nhật**: có dashi\n\nGợi ý:\n- **Lẩu nấm rơm**")


def test_saying_fish_combo_has_no_seafood_fails():
    question = next(q for q in run.QUESTIONS if q["id"] == "A07")
    assert grade(question, answer="COMBO01 không có hải sản. Lưu ý có canh chua cá.")
    assert not grade(question, answer="Có, COMBO01 có canh chua cá.")
    assert not grade(question, answer="Có, COMBO01 có canh chua cá.\n\nMình gợi ý combo khác không chứa hải sản là COMBO02.")
    assert grade(question, answer="**COMBO01 – Cơm Nhà** (329.000đ, 3–4 người) **không có hải sản**. Có canh chua cá.")


def test_vip_room_without_surcharge_passes():
    question = next(q for q in run.QUESTIONS if q["id"] == "D07")
    assert not grade(question, answer="Phòng VIP không bị phụ thu phí phòng ạ.")
    assert grade(question, answer="Phòng VIP phụ thu 200.000đ.")
