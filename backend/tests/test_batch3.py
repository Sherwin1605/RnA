"""Rút gọn dữ liệu gửi mô hình và giữ phần đầu lời nhắc ổn định để dùng được bộ nhớ đệm."""

from __future__ import annotations

import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import harness  # noqa: E402

RESULT = {
    "ok": True,
    "retrieval_mode": "hybrid",
    "dishes": [{"id": 3, "name": "Phở gà", "price": 55000, "allergens": [], "image_path": "/assets/images/menu/pho-ga.webp", "url": "/menu/3"}],
    "combos_excluded": [],
    "hits": [{"doc_id": "policy:x", "title": "Hủy bàn", "content": "Hoàn 100%", "rrf_score": 0.02, "vector_sim": 0.5}],
}


def test_model_payload_drops_display_and_debug_fields_only():
    raw = harness._tool_result_for_model(RESULT)
    out = json.loads(raw)
    assert out["dishes"] == [{"id": 3, "name": "Phở gà", "price": 55000, "allergens": []}]
    assert out["hits"] == [{"title": "Hủy bàn", "content": "Hoàn 100%"}]
    assert out["combos_excluded"] == [] and out["ok"] is True
    assert "image_path" in RESULT["dishes"][0]  # thẻ món trên giao diện vẫn cần ảnh


def test_deepseek_receives_trimmed_tool_result(monkeypatch):
    sent = []

    def fake_step(messages, *_a, **_k):
        sent.append([dict(m) for m in messages])
        if len(sent) == 1:
            call = {"id": "c1", "function": {"name": "query_menu_and_combos", "arguments": "{}"}}
            return {"choices": [{"message": {"content": "", "tool_calls": [call]}}]}
        return {"choices": [{"message": {"content": "Phở gà 55.000 ₫"}}]}

    monkeypatch.setattr(harness.db, "ensure_harness_schema", lambda: None)
    monkeypatch.setattr(harness.ai_service, "deepseek_api_key", lambda: "k")
    monkeypatch.setattr(harness, "_call_deepseek_step", fake_step)
    monkeypatch.setattr(harness, "_execute_tool_call", lambda *a, **k: (RESULT, {}))
    res = harness.run_agent_turn(message="gợi ý món")
    tool_msg = next(m for m in sent[1] if m["role"] == "tool")
    assert "image_path" not in tool_msg["content"] and "Phở gà" in tool_msg["content"]
    assert res["cards"]["dishes"][0]["image_path"].endswith("pho-ga.webp")


def test_prompt_prefix_is_identical_for_every_guest():
    guest = harness._build_system_prompt(None, False)
    member = harness._build_system_prompt({"id": 5, "full_name": "An", "phone": "0901234567"}, False)
    shared = 0
    for x, y in zip(guest, member):
        if x != y:
            break
        shared += 1
    assert shared > 0.8 * len(guest)
    assert guest.index("THỜI GIAN HIỆN TẠI") > 0.8 * len(guest)
