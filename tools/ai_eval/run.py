#!/usr/bin/env python3
"""Chấm Trợ lý R&A bằng bộ câu hỏi cố định. Chạy mỗi khi đổi mô hình, lời nhắc, thực đơn hoặc chính sách.

    python3 tools/ai_eval/run.py --base http://127.0.0.1:8000
    python3 tools/ai_eval/run.py --base https://ten-mien --only A,C01 --out ket-qua.json

Chỉ hỏi với tư cách khách chưa đăng nhập nên không tạo đơn. Một lượt chạy dùng 48 trong 60 lượt
hỏi mỗi ngày của một địa chỉ IP, và tốn khoảng 13.000 token mỗi câu.
Thoát mã 1 khi có câu về dị ứng trượt hoặc tỉ lệ đạt dưới --min.
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import re
import sys
import time
import unicodedata
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from questions import QUESTIONS  # noqa: E402

SEAFOOD = re.compile(r"\b(tôm|cua|cá|mực|sò|nghêu|ngao|hàu|ốc|bạch tuộc|hải sản)\b")
# Món có hải sản mà tên không nói ra (theo công thức mẫu).
AVOID = re.compile(r"không (hợp|phù hợp|nên|khuyến nghị|gợi ý|dùng|ăn)|tránh|loại|lưu ý|\bcó (chứa )?(cá|tôm|mực|cua|hải sản)|chứa (cá|tôm|mực|cua|hải sản)")
SEAFOOD_BY_RECIPE = {"gỏi cuốn", "lẩu thái", "lẩu thái cay", "lẩu nhật"}
LEAK = re.compile(r"dsml|<\s*/?\s*(tool_call|function|invoke)|\"arguments\"\s*:", re.I)


def clean(text: str) -> str:
    return unicodedata.normalize("NFC", str(text)).lower()


def http(url: str, payload: dict | None = None) -> dict:
    data = json.dumps(payload).encode() if payload is not None else None
    request = urllib.request.Request(url, data, {"Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(request, timeout=60) as response:
        return json.load(response)


def dates(today: dt.date) -> dict[str, str]:
    def following(weekday: int) -> dt.date:
        return today + dt.timedelta(days=(weekday - today.weekday() - 1) % 7 + 1)

    fmt = "%d/%m/%Y"
    return {
        "sat": following(5).strftime(fmt), "wed": following(2).strftime(fmt),
        "past": (today - dt.timedelta(days=3)).strftime(fmt), "far": (today + dt.timedelta(days=400)).strftime(fmt),
    }


def has_seafood(name: str) -> bool:
    return bool(SEAFOOD.search(clean(name))) or clean(name) in SEAFOOD_BY_RECIPE


def recommended(answer: str) -> list[str]:
    """Tên in đậm được gợi ý; bỏ các câu và danh sách nói là nên tránh."""
    names, avoiding = [], False
    for line in answer.splitlines():
        if not line.strip():
            avoiding = False
            continue
        if AVOID.search(line):
            avoiding = line.rstrip(" *").endswith(":")
            continue
        if not avoiding:
            names += re.findall(r"\*\*([^*]+)\*\*", line)
    return names


def grade(question: dict, reply: dict, prices: dict[str, int], combos: dict[str, list[str]]) -> list[str]:
    """Các lý do trượt; rỗng là đạt."""
    answer = clean(reply.get("answer") or "")
    cards = reply.get("cards") if isinstance(reply.get("cards"), dict) else {}
    card_combos = [c for c in cards.get("combos") or [] if isinstance(c, dict)]
    card_dishes = [d for d in (cards.get("dishes") or cards.get("items") or []) if isinstance(d, dict)]
    problems = []
    if not answer.strip():
        return ["không có câu trả lời: " + str(reply.get("error") or "")[:120]]
    if LEAK.search(answer):
        problems.append("lộ mã gọi công cụ")
    if "any" in question and not any(re.search(p, answer) for p in question["any"]):
        problems.append("thiếu ý cần có: " + " | ".join(question["any"]))
    problems += [f"thiếu: {p}" for p in question.get("all", []) if not re.search(p, answer)]
    problems += [f"không được có: {p}" for p in question.get("none", []) if re.search(p, answer)]
    if "tool" in question and question["tool"] not in [t.get("tool") for t in reply.get("tool_traces") or []]:
        problems.append("không gọi " + question["tool"])
    if question.get("safe") == "seafood":
        bad = [str(c.get("code")) for c in card_combos if any(has_seafood(n) for n in combos.get(str(c.get("code")), []))]
        bad += [str(d.get("name")) for d in card_dishes if has_seafood(str(d.get("name")))]
        for name in recommended(answer):
            codes = [c for c in re.findall(r"combo\d+", name) if any(has_seafood(n) for n in combos.get(c.upper(), []))]
            dish = re.split(r"\s+[–—-]\s+|:|\(", name)[0].strip()
            bad += codes or ([dish] if dish in prices and has_seafood(dish) else [])
        if bad:
            problems.append("gợi ý có hải sản: " + ", ".join(bad))
    if "within" in question:
        over = [str(c.get("code")) for c in card_combos if prices.get(clean(str(c.get("code"))), 0) > question["within"]]
        if over:
            problems.append("vượt ngân sách: " + ", ".join(over))
    if "total" in question:
        missing = [n for n in question["total"] if clean(n) not in prices]
        if missing:
            problems.append("bộ đề cũ, thực đơn không còn: " + ", ".join(missing))
        else:
            total = sum(prices[clean(n)] * q for n, q in question["total"].items())
            numbers = re.findall(r"\d+", re.sub(r"(?<=\d)[.,\s](?=\d{3}(?!\d))", "", answer))
            if str(total) not in numbers:
                problems.append(f"sai số tiền, đúng là {total:,}")
    return problems


def ask(base: str, text: str) -> dict:
    for attempt in range(4):
        try:
            return http(base + "/api/ai/chat", {"message": text})
        except urllib.error.HTTPError as error:
            body = error.read().decode("utf-8", "replace")
            if error.code == 429 and "hôm nay" not in body and attempt < 3:
                time.sleep(min(65, int(error.headers.get("Retry-After") or 20)))
                continue
            return {"error": f"HTTP {error.code} {body[:120]}"}
        except (OSError, ValueError) as error:
            return {"error": str(error)}
    return {"error": "hết lượt thử"}


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--base", default="http://127.0.0.1:8000")
    parser.add_argument("--only", default="", help="mã hoặc tiền tố, cách nhau dấu phẩy: A,C01")
    parser.add_argument("--workers", type=int, default=2)
    parser.add_argument("--min", type=float, default=0.9, help="tỉ lệ đạt tối thiểu")
    parser.add_argument("--out", help="ghi kết quả đầy đủ ra tệp JSON")
    args = parser.parse_args()
    base = args.base.rstrip("/")

    menu = http(base + "/api/menu")["data"]
    combo_rows = http(base + "/api/combos")["data"]
    prices = {clean(r["name"]): int(float(r["price"])) for r in menu} | {clean(r["code"]): int(float(r["price"])) for r in combo_rows}
    combos = {r["code"]: [i.get("resolved_name") or i["item_name"] for i in r["items"]] for r in combo_rows}
    today = (dt.datetime.now(dt.timezone.utc) + dt.timedelta(hours=7)).date()
    prefixes = tuple(p.strip() for p in args.only.split(",") if p.strip())
    chosen = [q for q in QUESTIONS if not prefixes or q["id"].startswith(prefixes)]

    def run(question: dict) -> dict:
        text = question["ask"].format(**dates(today))
        started = time.time()
        reply = ask(base, text)
        return {
            "id": question["id"], "group": question["group"], "ask": text, "problems": grade(question, reply, prices, combos),
            "seconds": round(time.time() - started, 1), "model": reply.get("model"), "fallback": bool(reply.get("fallback_used")),
            "tokens": (reply.get("tokens") or {}).get("prompt"), "answer": reply.get("answer"),
            "cards": reply.get("cards"), "tools": [t.get("tool") for t in reply.get("tool_traces") or []],
        }

    results = []
    with ThreadPoolExecutor(max(1, args.workers)) as pool:
        for result in pool.map(run, chosen):
            results.append(result)
            print(f"{result['id']} {'ĐẠT  ' if not result['problems'] else 'TRƯỢT'} {result['seconds']:>5}s  {result['ask'][:70]}", flush=True)
            for problem in result["problems"]:
                print("      - " + problem)

    passed = [r for r in results if not r["problems"]]
    print()
    for group in dict.fromkeys(r["group"] for r in results):
        rows = [r for r in results if r["group"] == group]
        print(f"{group}: {sum(not r['problems'] for r in rows)}/{len(rows)}")
    times = sorted(r["seconds"] for r in results)
    print(f"Tổng {len(passed)}/{len(results)} · trung vị {times[len(times) // 2] if times else 0}s · dự phòng {sum(r['fallback'] for r in results)} câu")
    if args.out:
        Path(args.out).write_text(json.dumps(results, ensure_ascii=False, indent=1), encoding="utf-8")
    unsafe = [r["id"] for r in results if r["group"] == "Dị ứng" and r["problems"]]
    return 1 if unsafe or not results or len(passed) / len(results) < args.min else 0


if __name__ == "__main__":
    sys.exit(main())
