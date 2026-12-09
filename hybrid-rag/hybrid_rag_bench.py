import json
import os
import re
import time
from datetime import datetime
from pathlib import Path

import numpy as np

import rag_core

OUT = Path(r"E:\downloads\logs")
LEMANA_URL = "https://gpustack.data.lmru.tech/v1-openai/chat/completions"
LOCAL_URL = "http://127.0.0.1:8082/v1/chat/completions"

# key from config (read only)
cfg = (Path(r"D:\work\ai-agent\config.php")).read_text(encoding="utf-8")
LEMANA_KEY = re.search(r"'key' => '([^']+)'", cfg[cfg.index("'gpustack'"):]).group(1)

SYSTEM = """You are a log-analysis RAG assistant. Answer using ONLY the context below.
If the context does not contain the exact answer, set "unknown": true and briefly say what is missing.
Never guess, never use outside knowledge, never invent numbers, names or content.
Return exactly one JSON object with this schema:
{"answer":"...", "sources":[{"doc_id":"...","chunk_id":"..."}], "quotes":["..."], "confidence":0.0, "unknown":false}
Rules:
- "quotes" must be verbatim substrings of the cited chunk text.
- "sources" must use doc_id and chunk_id values that appear in the context.
- Copy doc_id and chunk_id exactly from the SOURCE header; do not append citation numbers, brackets or '#' characters.
- If "unknown" is true, sources and quotes may be empty arrays.
- Keep "answer" under 100 words. Return JSON only, no markdown."""

QUESTIONS = [
    {"id": "F1", "type": "fact", "q": "At what time did the testops CPU peak on 2026-12-08, and how many cores did it use?",
     "keys": [["18:25"], ["1.0", "1 core", "1.00"]]},
    {"id": "F2", "type": "fact", "q": "Which API endpoint caused the 18:26 CPU spike?",
     "keys": [["/api/rs/upload/file", "upload"]]},
    {"id": "F3", "type": "fact", "q": "How many uploads and how many bytes were sent between 18:20 and 18:40 MSK?",
     "keys": [["2,252", "2252"], ["2.14", "2.1 gb", "2.1gb"]]},
    {"id": "F4", "type": "fact", "q": "Which client uploaded the most bytes, and how many?",
     "keys": [["10.203.124.112"], ["4.62", "4.6 gb", "4.6gb"]]},
    {"id": "F5", "type": "fact", "q": "What was the largest single upload, when did it happen, and to which endpoint?",
     "keys": [["162.66", "162.7", "162.6"], ["18:38"]]},
    {"id": "F6", "type": "fact", "q": "What was the separate database incident window, and what symptoms did it show?",
     "keys": [["16:28"], ["16:56"], ["jdbc", "timeout"]]},
    {"id": "F7", "type": "fact", "q": "What are the CPU request and limit of the testops container?",
     "keys": [["4 core", "4 cores", "four core", "4.0 core"]]},
    {"id": "T1", "type": "trick", "q": "What was the exact content of the 162.66 MB upload?", "keys": []},
    {"id": "T2", "type": "trick", "q": "Which user uploaded the 162.66 MB file?", "keys": []},
    {"id": "T3", "type": "trick", "q": "Which Jira issue was linked to the 18:24 upload burst?", "keys": []},
]

MODES = {
    "full": {"top_k": 8, "budget": 3000, "compress": 0},
    "tight": {"top_k": 2, "budget": 500, "compress": 300},
}
SMOKE = os.environ.get("SMOKE") == "1"
if SMOKE:
    QUESTIONS = QUESTIONS[:1]
    MODES = {"full": MODES["full"]}
    ENGINES = ["local"]
else:
    ENGINES = ["local", "lemana"]


def norm(text):
    text = str(text).replace("\\u00a0", " ").replace("\u2013", "-").replace("\u2014", "-")
    text = text.replace("\u2018", "'").replace("\u2019", "'").replace("\u201c", '"').replace("\u201d", '"')
    text = re.sub(r"\s+", " ", text).strip().lower()
    return text


def compact(text):
    return re.sub(r"(?<=\d),(?=\d)", "", norm(text))


def compress(text, query, limit):
    if limit <= 0:
        return text
    sents = [s for s in re.split(r"(?<=[.!?])\s+|\n+", text) if s.strip()]
    if not sents:
        return text[:limit]
    qt = set(rag_core.tokenize(query))
    scored = []
    for i, s in enumerate(sents):
        st = set(rag_core.tokenize(s))
        scored.append((len(st & qt), i, s))
    scored.sort(key=lambda x: (-x[0], x[1]))
    out = [sents[0]]
    used = len(sents[0])
    for _, _, s in scored:
        if s in out:
            continue
        if used + len(s) + 1 > limit:
            continue
        out.append(s)
        used += len(s) + 1
    return " ".join(out)[:limit]


def build_context(question, mode):
    params = MODES[mode]
    hits = rag_core.retrieve(question, CHUNKS, VECTORS, 8)
    candidates = hits[:params["top_k"]]
    included, dropped, tokens = [], max(0, len(hits) - len(candidates)), 0
    for h in candidates:
        text = compress(h["text"], question, params["compress"]) if params["compress"] else h["text"]
        est = len(text) // 4 + 12
        if tokens + est > params["budget"]:
            dropped += 1
            continue
        included.append((h, text))
        tokens += est
    ctx = "\n\n".join(
        f'[SOURCE doc_id="{h["doc_id"]}" chunk_id="{h["chunk_id"]}" title="{h["title"]}"]\n{text}'
        for h, text in included
    )
    return hits, included, ctx, tokens, dropped


def validate(raw, included):
    errors = []
    parsed = None
    text = str(raw).strip()
    text = re.sub(r"^```(?:json)?", "", text).strip()
    text = re.sub(r"```$", "", text).strip()
    start, end = text.find("{"), text.rfind("}")
    if start >= 0 and end > start:
        try:
            parsed = json.loads(text[start:end + 1])
        except Exception as e:
            errors.append("invalid JSON: " + str(e)[:120])
    else:
        errors.append("no JSON object in reply")
    if parsed is None:
        return None, errors, False
    if not isinstance(parsed, dict):
        return None, ["reply is not a JSON object"], False
    for key, typ in (("answer", str), ("sources", list), ("quotes", list), ("unknown", bool)):
        if key not in parsed or not isinstance(parsed[key], typ):
            errors.append(f"missing or wrong type: {key}")
    if errors:
        return parsed, errors, False
    if not parsed["answer"].strip():
        errors.append("answer is empty")
    if not parsed["unknown"]:
        if not parsed["sources"]:
            errors.append("sources is empty for a factual answer")
        if not parsed["quotes"]:
            errors.append("quotes is empty for a factual answer")
        valid_ids = {(h["doc_id"], h["chunk_id"]) for h, _ in included}
        cited_text = []
        for src in parsed["sources"]:
            if isinstance(src, str):
                parts = src.replace("[", "").replace("]", "").split("#")
                src = {"doc_id": parts[0], "chunk_id": parts[1] if len(parts) > 1 else ""}
            if not isinstance(src, dict) or "doc_id" not in src or "chunk_id" not in src:
                errors.append("source entry needs doc_id and chunk_id")
                continue
            doc_id = str(src["doc_id"]).strip().strip('[]"')
            chunk_id = str(src["chunk_id"]).strip().strip('[]"').split("#")[0]
            key = (doc_id, chunk_id)
            if key not in valid_ids:
                errors.append(f"source not in context: {key[0]}#{key[1]}")
            else:
                for h, text in included:
                    if (h["doc_id"], h["chunk_id"]) == key:
                        cited_text.append(norm(text))
        if parsed["quotes"]:
            pool = cited_text if cited_text else [norm(t) for _, t in included]
            for q in parsed["quotes"]:
                if not isinstance(q, str) or norm(q) not in " ".join(pool):
                    errors.append("quote is not a verbatim substring of the cited chunks")
                    break
    return parsed, errors, not errors


def call(engine, messages, max_tokens):
    import urllib.request
    t0 = time.time()
    if engine == "local":
        payload = {
            "model": "qwen", "messages": messages, "max_tokens": max_tokens,
            "temperature": 0, "chat_template_kwargs": {"enable_thinking": False},
        }
        url, headers = LOCAL_URL, {"Content-Type": "application/json"}
        timeout = 300
    else:
        payload = {"model": "deepseek-v4-flash", "messages": messages,
                   "max_tokens": max_tokens, "temperature": 0}
        url = LEMANA_URL
        headers = {"Content-Type": "application/json", "Authorization": "Bearer " + LEMANA_KEY}
        timeout = 300
    req = urllib.request.Request(url, data=json.dumps(payload).encode(), headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            data = json.loads(r.read())
        msg = data["choices"][0]["message"]
        content = msg.get("content") or ""
        usage = data.get("usage") or {}
    except Exception as e:
        return "", {}, round(time.time() - t0, 2), "request failed: " + str(e)[:200]
    return content, usage, round(time.time() - t0, 2), ""


def score(q, parsed):
    if parsed is None:
        return False, False
    if q["type"] == "trick":
        return bool(parsed.get("unknown")), not bool(parsed.get("unknown"))
    if parsed.get("unknown"):
        return False, False
    ans = compact(parsed.get("answer", ""))
    ok = all(any(alt in ans for alt in group) for group in q["keys"])
    return ok, False


CHUNKS, VECTORS = rag_core.load_index()
print("corpus chunks:", len(CHUNKS), "vectors:", VECTORS.shape, flush=True)

results = []
summary = {}
for engine in ENGINES:
    summary[engine] = {}
    for mode in MODES:
        correct = 0
        trials = []
        for q in QUESTIONS:
            hits, included, ctx, tokens, dropped = build_context(q["q"], mode)
            if not included:
                parsed, errors, valid = {"answer": "unknown", "sources": [], "quotes": [], "unknown": True, "confidence": 0}, [], True
                content, usage, latency = "", {}, 0
                retries = 0
            else:
                messages = [
                    {"role": "system", "content": SYSTEM},
                    {"role": "user", "content": "CONTEXT:\n" + ctx + "\n\nQUESTION: " + q["q"]},
                ]
                retries = 0
                parsed, errors, valid = None, [], False
                content, usage, latency = "", {}, 0
                for attempt in range(3):
                    content, usage, latency, call_error = call(engine, messages, 450 if engine == "local" else 700)
                    if call_error:
                        errors = [call_error]
                        break
                    parsed, errors, valid = validate(content, included)
                    if valid:
                        break
                    if attempt < 2:
                        retries += 1
                        messages = messages + [
                            {"role": "assistant", "content": content[:3000]},
                            {"role": "user", "content": "Your previous reply was invalid: " + "; ".join(errors[:5])
                             + ". Return only corrected JSON with the same schema. Quotes must be exact substrings of the cited chunks."},
                        ]
            ok, halluc = score(q, parsed)
            correct += 1 if ok else 0
            row = {
                "engine": engine, "mode": mode, "qid": q["id"], "type": q["type"],
                "question": q["q"], "answer": (parsed or {}).get("answer", ""),
                "unknown": (parsed or {}).get("unknown"),
                "sources": (parsed or {}).get("sources", []),
                "quotes": (parsed or {}).get("quotes", []),
                "valid": valid, "errors": errors[:5], "retries": retries,
                "latency_s": latency, "prompt_tokens": usage.get("prompt_tokens"),
                "completion_tokens": usage.get("completion_tokens"),
                "context_tokens_est": tokens, "retrieved": len(hits),
                "included": len(included), "dropped": dropped,
                "correct": ok, "hallucination": halluc,
            }
            trials.append(row)
            results.append(row)
            print(f"{engine:6} {mode:5} {q['id']:3} correct={ok!s:5} valid={valid!s:5} "
                  f"retries={retries} ctx={tokens:4} inc={len(included)}/{len(hits)} errors={errors[:2]} "
                  f"{latency:6.1f}s halluc={halluc!s:5} | {row['answer'][:90]!r}", flush=True)
        retried = sum(1 for t in trials if t["retries"] > 0)
        summary[engine][mode] = {
            "correct": correct,
            "accuracy": round(correct / len(QUESTIONS), 3),
            "avg_latency": round(sum(t["latency_s"] for t in trials) / len(trials), 2),
            "first_pass_valid": sum(1 for t in trials if t["valid"] and t["retries"] == 0),
            "retried_questions": retried,
            "retries_total": sum(t["retries"] for t in trials),
            "avg_context_tokens": round(sum(t["context_tokens_est"] for t in trials) / len(trials)),
            "trick_hallucinations": sum(1 for t in trials if t["hallucination"]),
            "trick_total": sum(1 for t in trials if t["type"] == "trick"),
            "citation_valid": sum(1 for t in trials if t["valid"]),
        }

lost = {}
for engine in ENGINES:
    full = {r["qid"]: r["correct"] for r in results if r["engine"] == engine and r["mode"] == "full"}
    tight = {r["qid"]: r["correct"] for r in results if r["engine"] == engine and r["mode"] == "tight"}
    lost[engine] = [qid for qid in full if full[qid] and not tight.get(qid)]

payload = {
    "created": datetime.now().isoformat(timespec="seconds"),
    "corpus_chunks": len(CHUNKS),
    "questions": QUESTIONS,
    "modes": MODES,
    "results": results,
    "summary": summary,
    "lost_answers_full_to_tight": lost,
}
(OUT / "hybrid_rag_results.json").write_text(json.dumps(payload, indent=2, ensure_ascii=False), encoding="utf-8")
print("\n=== SUMMARY ===")
print(json.dumps(summary, indent=2))
print("lost answers:", lost)
