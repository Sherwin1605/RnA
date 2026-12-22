"""Đợt 4: các lỗi bộ câu hỏi đánh giá AI tìm ra trên bản chạy thật."""

from __future__ import annotations

import db
import harness_tools
import kb_catalog


def _cheapest_and_dearest() -> tuple[str, str]:
    with db.get_conn(autocommit=True) as conn:
        rows = conn.execute("SELECT code FROM combos WHERE is_active = 1 ORDER BY price, id").fetchall()
    return str(rows[0]["code"]), str(rows[-1]["code"])


def test_combos_can_be_sorted_by_price():
    cheapest, dearest = _cheapest_and_dearest()
    asc = harness_tools.tool_query_menu_and_combos({"query": "combo tiệc hải sản cao cấp", "sort_by": "price_asc"})
    desc = harness_tools.tool_query_menu_and_combos({"query": "combo cơm gia đình", "sort_by": "price_desc"})
    assert asc["combos"][0]["code"] == cheapest
    assert desc["combos"][0]["code"] == dearest


def test_cheapest_question_sorts_even_when_model_forgets():
    cheapest, _ = _cheapest_and_dearest()
    res = harness_tools.tool_query_menu_and_combos({"query": "combo tiệc hải sản"}, user_message="Combo rẻ nhất là combo nào?")
    assert res["combos"][0]["code"] == cheapest


def test_sorted_dishes_still_match_keyword():
    res = harness_tools.tool_query_menu_and_combos({"keyword": "lẩu", "sort_by": "price_asc"})
    assert res["dishes"] and all("lẩu" in d["name"].lower() for d in res["dishes"])
    prices = [d["price"] for d in res["dishes"]]
    assert prices == sorted(prices)


def test_dashi_and_fermented_fish_count_as_seafood():
    for ingredient in ("Nước dùng dashi", "Mắm nêm"):
        assert kb_catalog.analyze_dietary_profile("Món thử", "", "Lẩu", [ingredient])["has_seafood"], ingredient


def test_fish_dish_is_labelled_seafood_for_the_model():
    profile = kb_catalog.analyze_dietary_profile("Canh chua cá", "", "Món chính", ["Cá basa phi lê"])
    assert any("hải sản" in a for a in profile["allergens"])
