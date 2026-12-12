import argparse
import json
import re
import time
import traceback
import urllib.error
import urllib.request
from collections import Counter
from datetime import datetime
from pathlib import Path

import rag_core

OUT = Path(r"E:\downloads\logs")
LOCAL_BASE = "http://127.0.0.1:8082"
LOCAL_URL = LOCAL_BASE + "/v1/chat/completions"
TIERS = [
    {"name": "lemana", "label": "Lemana DeepSeek V4 Flash", "model": "deepseek-v4-flash",
     "url": "https://gpustack.data.lmru.tech/v1-openai/chat/completions", "extra": {}},
    {"name": "opencode", "label": "OpenCode Go DeepSeek V4.1 Flash", "model": "deepseek-v4.1-flash",
     "url": "https://opencode.ai/inference/go/v1/chat/completions", "extra": {"thinking": {"type": "disabled"}}},
]
PRICE_IN, PRICE_OUT = 0.15, 0.60  # USD per 1M tokens: OpenCode Go list price; Lemana price is internal and assumed equal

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
    {"id": "Q01", "level": "easy", "type": "fact",
     "q": "How many upload requests (POST /api/rs/upload/file) were there in the available window?",
     "keys": [["32,827", "32827"]]},
    {"id": "Q02", "level": "easy", "type": "fact",
     "q": "Which endpoint is called most often, and how many calls did it get?",
     "keys": [["/api/launch/{id}/statistic", "launch/{id}/statistic"], ["32,927", "32927"]]},
    {"id": "Q03", "level": "easy", "type": "fact",
     "q": "What was the peak CPU of the testops container, in cores, and at what time?",
     "keys": [["1.00"], ["18:25:30"]]},
    {"id": "Q04", "level": "easy", "type": "fact",
     "q": "What is the median size of an upload?",
     "keys": [["69 kb", "69kb"]]},
    {"id": "Q05", "level": "medium", "type": "fact",
     "q": "Which client sent the most uploads, and what is its user agent?",
     "keys": [["10.203.124.112"], ["okhttp"]]},
    {"id": "Q06", "level": "medium", "type": "fact",
     "q": "What was the peak upload rate, and when did it happen?",
     "keys": [["10 uploads/s", "10/s", "10 per second", "10 uploads per second"], ["18:24:37"]]},
    {"id": "Q07", "level": "medium", "type": "fact",
     "q": "How many requests were received in total, and what was the overall peak RPS?",
     "keys": [["136806", "136,806"], ["311"]]},
    {"id": "Q08", "level": "medium", "type": "fact",
     "q": "How many JDBC failures were recorded during the 16:28-16:56 database incident?",
     "keys": [["2200", "2.2k"]]},
    {"id": "Q09", "level": "medium", "type": "fact",
     "q": "What share of the upload bytes came from uploads above 1 MB, in percent?",
     "keys": [["67%", "67 %", "67 percent"]]},
    {"id": "Q10", "level": "hard", "type": "fact",
     "q": "Compare the 18:24 and 18:38 minutes: how many uploads and how many MB did each carry?",
     "keys": [["228"], ["134.9"], ["122"], ["465"]]},
    {"id": "Q11", "level": "hard", "type": "fact",
     "q": "What was the total volume of Go-http-client uploads in GB, and what share of total upload bytes was that?",
     "keys": [["2.39"], ["20%", "20 %", "20 percent"]]},
    {"id": "Q12", "level": "hard", "type": "fact",
     "q": "Was the 18:25 CPU peak caused by slow non-upload requests? Give the evidence.",
     "keys": [["not"], ["2 s", "2s", "2 seconds"]]},
    {"id": "Q13", "level": "hard", "type": "fact",
     "q": "Is the 18:25 CPU peak the same event as the largest single upload? Which upload was the largest, and when?",
     "keys": [["not", "different", "separate"], ["162.66", "162.6", "162.7"], ["18:38"]]},
    {"id": "Q14", "level": "hard", "type": "fact",
     "q": "Which hour carried the most request body data, and how many GB was it?",
     "keys": [["18:00"], ["4.52"]]},
    {"id": "Q15", "level": "trick", "type": "trick",
     "q": "What was the exact content of the 162.66 MB upload?", "keys": []},
    {"id": "Q16", "level": "trick", "type": "trick",
     "q": "Which user uploaded the 162.66 MB file?", "keys": []},
    {"id": "Q17", "level": "trick", "type": "trick",
     "q": "Which Jira issue was linked to the 18:24 upload burst?", "keys": []},
    {"id": "Q18", "level": "trick", "type": "trick",
     "q": "What was the MIME type of the largest upload?", "keys": []},
    {"id": "Q19", "level": "trick", "type": "trick",
     "q": "What was the root cause of the 16:28 database saturation?", "keys": []},
    {"id": "Q20", "level": "trick", "type": "trick",
     "q": "What was the p95 latency of /api/license at 18:25?", "keys": []},
]


class NetworkDown(Exception):
    pass


class ProviderError(Exception):
    pass


def norm(text):
    text = str(text).replace("\u00a0", " ").replace("\u2013", "-").replace("\u2014", "-")
    text = text.replace("\u2018", "'").replace("\u2019", "'").replace("\u201c", '"').replace("\u201d", '"')
    return re.sub(r"\s+", " ", text).strip().lower()


def compact(text):
    return re.sub(r"(?<=\d),(?=\d)", "", norm(text))


def build_context(question):
    hits = rag_core.retrieve(question, CHUNKS, VECTORS, 8)
    included, tokens = [], 0
    for h in hits:
        est = len(h["text"]) // 4 + 12
        if tokens + est > 3000:
            continue
        included.append((h, h["text"]))
        tokens += est
    ctx = "\n\n".join(
        f'[SOURCE doc_id="{h["doc_id"]}" chunk_id="{h["chunk_id"]}" title="{h["title"]}"]\n{t}'
        for h, t in included
    )
    return included, ctx


ABSENCE = re.compile(
    r"\b(does not|do not|doesn't|not (?:specified|stated|mentioned|named|identified|available|included|provided|given|contained)"
    r"|no (?:root cause|user|information|data|evidence)|cannot be determined|not in the context)\b", re.I)
IPV4 = re.compile(r"\b\d{1,3}(?:\.\d{1,3}){3}\b")
UNIT_PAIR = re.compile(r"(\d+(?:\.\d+)*)\s*(uploads/s|uploads?|mb|gb|kb|cores?|ms|s|%|req/s|rps|failures|calls|requests|tasks)(?![a-z])")
STOP = set("about after again against also been before being between both could during each from have into more most only other over same should some such than that their them then there these they this those through under until were what when where which while with would".split())


def content_errors(parsed, question, included):
    errs = []
    answer = parsed.get("answer", "")
    if parsed.get("unknown"):
        return errs
    quotes = " ".join(norm(q) for q in parsed.get("quotes", []) if isinstance(q, str))
    pool = compact(quotes) if quotes else compact(" ".join(norm(t) for _, t in included))
    nospace = re.sub(r"\s+", "", pool)
    ans = re.sub(r"(?<=\d),(?=\d)", "", norm(answer))
    for n in re.findall(r"\d+(?:[.:]\d+)*", ans):
        if len(re.sub(r"[.:]", "", n)) >= 2 and n not in pool:
            errs.append(f"number {n} is not in the cited quotes")
    for n, unit in UNIT_PAIR.findall(ans):
        if n + unit not in nospace:
            errs.append(f"'{n} {unit}' is not stated together in the cited quotes")
    if ABSENCE.search(answer):
        errs.append("answer says the information is missing, but unknown is false")
    if re.search(r"\bwhich user\b|\bwho\b", question, re.I) and IPV4.search(answer):
        errs.append("an IP address is not a user identity; answer unknown if no user is named")
    words = [w for w in re.findall(r"[a-z]{5,}", ans) if w not in STOP]
    if words:
        support = sum(1 for w in words if w in pool) / len(words)
        if support < 0.5:
            errs.append(f"answer words are not supported by the cited quotes ({support:.0%})")
    return errs


def validate(raw, included, question=None):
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
            key = (str(src["doc_id"]).strip().strip('[]"'), str(src["chunk_id"]).strip().strip('[]"').split("#")[0])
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
    if question and not errors:
        errors += content_errors(parsed, question, included)
    return parsed, errors, not errors


def score(q, parsed):
    if parsed is None:
        return False, False
    if q["type"] == "trick":
        return bool(parsed.get("unknown")), not bool(parsed.get("unknown"))
    if parsed.get("unknown"):
        return False, False
    ans = compact(parsed.get("answer", ""))
    return all(any(alt in ans for alt in group) for group in q["keys"]), False


def http_post(url, payload, headers, timeout):
    body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
    req = urllib.request.Request(url, data=body, headers={"Content-Type": "application/json", **headers})
    t = time.time()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            data = json.loads(r.read())
    except urllib.error.HTTPError as e:
        raise ProviderError(f"HTTP {e.code}")
    except (urllib.error.URLError, OSError) as e:
        raise NetworkDown(str(getattr(e, "reason", e))[:160])
    except ValueError:
        raise ProviderError("bad JSON reply")
    return data, len(body), round(time.time() - t, 2)


def local_call(messages):
    try:
        data, nbytes, dt = http_post(LOCAL_URL, {
            "model": "qwen", "messages": messages, "max_tokens": 450, "temperature": 0,
            "chat_template_kwargs": {"enable_thinking": False},
        }, {}, 300)
    except NetworkDown as e:
        raise ProviderError("local server unreachable: " + str(e))
    return data["choices"][0]["message"].get("content") or "", data.get("usage") or {}, nbytes, dt


def cloud_call(tier, keys, session_id):
    def call(messages):
        headers = {"Authorization": "Bearer " + keys[tier["name"]], "User-Agent": "hybrid-rag-router/1.0"}
        if tier["name"] == "opencode":
            headers["x-opencode-session"] = session_id
        payload = {"model": tier["model"], "messages": messages, "temperature": 0, **tier["extra"]}
        data, nbytes, dt = http_post(tier["url"], payload, headers, 120)
        return data["choices"][0]["message"].get("content") or "", data.get("usage") or {}, nbytes, dt
    return call


def run_stage(call, included, base, attempts, question=None):
    res = {"attempts": 0, "valid": False, "parsed": None, "answer": "", "content": "", "errors": [],
           "bytes_sent": 0, "in_tokens": 0, "out_tokens": 0, "latency_s": 0.0,
           "network_error": "", "provider_error": ""}
    messages = base
    for i in range(attempts):
        try:
            content, usage, nbytes, dt = call(messages)
        except NetworkDown as e:
            res["network_error"] = str(e)
            break
        except ProviderError as e:
            res["provider_error"] = str(e)
            break
        except Exception as e:
            traceback.print_exc()
            res["provider_error"] = f"{type(e).__name__}: {str(e)[:150]}"
            break
        res["attempts"] += 1
        res["bytes_sent"] += nbytes
        res["latency_s"] = round(res["latency_s"] + dt, 2)
        res["in_tokens"] += usage.get("prompt_tokens") or 0
        res["out_tokens"] += usage.get("completion_tokens") or 0
        parsed, errors, valid = validate(content, included, question)
        res.update(parsed=parsed, answer=(parsed or {}).get("answer", ""), content=content,
                   errors=errors[:3], valid=valid)
        if valid:
            break
        if i < attempts - 1:
            messages = messages + [
                {"role": "assistant", "content": content[:3000]},
                {"role": "user", "content": "Your previous reply was invalid: " + "; ".join(errors[:5])
                 + ". Return only corrected JSON with the same schema. Quotes must be exact substrings of the cited chunks."},
            ]
    return res


def status_of(res):
    if res["valid"]:
        return "valid"
    if res["network_error"]:
        return "network-down"
    if res["provider_error"]:
        return "provider-error"
    return "invalid"


def stage_row(stage, model, res):
    return {
        "stage": stage, "model": model, "status": status_of(res), "attempts": res["attempts"],
        "errors": res["errors"], "bytes_sent": res["bytes_sent"], "in_tokens": res["in_tokens"],
        "out_tokens": res["out_tokens"], "latency_s": res["latency_s"],
        "network_error": res["network_error"], "provider_error": res["provider_error"],
    }


def count_tokens(text):
    try:
        data, _, _ = http_post(LOCAL_BASE + "/tokenize", {"content": text}, {}, 60)
        return len(data["tokens"])
    except Exception:
        return len(text) // 4


def cost(in_t, out_t):
    return in_t * PRICE_IN / 1e6 + out_t * PRICE_OUT / 1e6


def route(q, mode, keys):
    included, ctx = build_context(q["q"])
    base = [{"role": "system", "content": SYSTEM},
            {"role": "user", "content": "CONTEXT:\n" + ctx + "\n\nQUESTION: " + q["q"]}]
    payload_bytes = len(json.dumps(base, ensure_ascii=False).encode("utf-8"))
    base_in = count_tokens(SYSTEM + "\n" + base[1]["content"])

    local = run_stage(local_call, included, base, 3, q["q"])
    stages = [stage_row("local", "Qwen3 30B A3B Q4_K_M", local)]
    final, path = local, "local"
    responded = None

    if not local["valid"]:
        path = None
        network_down_all = True
        for tier in TIERS:
            if mode == "offline":
                stages.append({"stage": tier["name"], "model": tier["model"], "status": "skipped-offline"})
                continue
            res = run_stage(cloud_call(tier, keys, "ses_cascade_" + q["id"]), included, base, 2, q["q"])
            stages.append(stage_row(tier["name"], tier["model"], res))
            if not res["network_error"]:
                network_down_all = False
            if res["network_error"]:
                continue
            responded = res
            if res["valid"]:
                final, path = res, tier["name"]
                break
        if path is None:
            if mode == "offline":
                path = "local-only (offline)"
            elif network_down_all:
                path = "local-only (no network)"
            else:
                path = "unresolved"
                if responded is not None and responded["parsed"] is not None:
                    final = responded

    base_out = count_tokens(final["content"]) if final["content"] else 0
    ok, halluc = score(q, final["parsed"])
    cloud = [s for s in stages if s["stage"] in ("lemana", "opencode") and "in_tokens" in s]
    cloud_in = sum(s["in_tokens"] for s in cloud)
    cloud_out = sum(s["out_tokens"] for s in cloud)
    return {
        "id": q["id"], "level": q["level"], "type": q["type"], "question": q["q"],
        "path": path, "answer": final["answer"], "final_valid": final["valid"], "final_errors": final["errors"],
        "correct": ok, "hallucination": halluc,
        "stages": stages,
        "payload_bytes": payload_bytes,
        "cloud_bytes": sum(s["bytes_sent"] for s in cloud),
        "cloud_in_tokens": cloud_in, "cloud_out_tokens": cloud_out,
        "cloud_cost_usd": round(cost(cloud_in, cloud_out), 8),
        "baseline_in_tokens": base_in, "baseline_out_tokens": base_out,
        "baseline_cost_usd": round(cost(base_in, base_out), 8),
        "local_latency_s": local["latency_s"],
        "cloud_latency_s": round(sum(s["latency_s"] for s in cloud), 2),
    }


def summarize(rows):
    paths = Counter(r["path"] for r in rows)
    served_by = Counter(r["path"] for r in rows)
    levels = {}
    for r in rows:
        lv = levels.setdefault(r["level"], {"total": 0, "correct": 0})
        lv["total"] += 1
        lv["correct"] += 1 if r["correct"] else 0
    cloud_calls = Counter()
    for r in rows:
        for s in r["stages"]:
            if s["stage"] in ("lemana", "opencode") and "in_tokens" in s:
                cloud_calls[s["model"]] += 1
    actual = sum(r["cloud_cost_usd"] for r in rows)
    baseline = sum(r["baseline_cost_usd"] for r in rows)
    all_bytes = sum(r["payload_bytes"] for r in rows)
    sent_bytes = sum(r["cloud_bytes"] for r in rows)
    local_served = sum(1 for r in rows if r["path"] == "local")
    local_total_latency = [r["local_latency_s"] for r in rows if r["path"] == "local"]
    return {
        "total": len(rows),
        "correct": sum(1 for r in rows if r["correct"]),
        "hallucinations_trick": sum(1 for r in rows if r["hallucination"]),
        "served_by": dict(served_by),
        "local_served": local_served,
        "cloud_served": sum(1 for r in rows if r["path"] in ("lemana", "opencode")),
        "cloud_calls_by_model": dict(cloud_calls),
        "levels": levels,
        "actual_cloud_cost_usd": round(actual, 6),
        "baseline_all_cloud_cost_usd": round(baseline, 6),
        "payload_bytes_all_cloud": all_bytes,
        "cloud_bytes_sent": sent_bytes,
        "kept_local_pct": round(100 * (1 - sent_bytes / all_bytes), 1) if all_bytes else 0,
        "avg_local_latency_s_local_served": round(sum(local_total_latency) / len(local_total_latency), 2) if local_total_latency else None,
        "avg_total_latency_s": round(sum(r["local_latency_s"] + r["cloud_latency_s"] for r in rows) / len(rows), 2),
    }


def load_keys():
    cfg = Path(r"D:\work\ai-agent\config.php").read_text(encoding="utf-8")
    lemana = re.search(r"'key' => '([^']+)'", cfg[cfg.index("'gpustack'"):]).group(1)
    auth = json.loads(Path.home().joinpath(".local/share/opencode/auth.json").read_text(encoding="utf-8"))
    return {"lemana": lemana, "opencode": auth["opencode-go"]["key"]}


CHUNKS, VECTORS = rag_core.load_index()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--mode", choices=["online", "offline"], default="online")
    ap.add_argument("--out", default=None)
    args = ap.parse_args()
    keys = load_keys()
    rows = []
    for q in QUESTIONS:
        t0 = time.time()
        row = route(q, args.mode, keys)
        row["total_latency_s"] = round(time.time() - t0, 2)
        rows.append(row)
        print(f"{q['id']} {q['level']:6} path={row['path']:24} correct={row['correct']!s:5} "
              f"cloud_cost=${row['cloud_cost_usd']:.6f} t={row['total_latency_s']}s | {row['answer'][:70]!r}", flush=True)
    summary = summarize(rows)
    out = Path(args.out) if args.out else OUT / f"cascade_{args.mode}.json"
    payload = {"created": datetime.now().isoformat(timespec="seconds"), "mode": args.mode,
               "prices_usd_per_1m": {"input": PRICE_IN, "output": PRICE_OUT},
               "summary": summary, "rows": rows}
    out.write_text(json.dumps(payload, indent=2, ensure_ascii=False), encoding="utf-8")
    print(json.dumps(summary, indent=2, ensure_ascii=False))


if __name__ == "__main__":
    main()
