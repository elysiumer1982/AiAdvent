import argparse
import json
import re
import threading
import time
from pathlib import Path

import psutil
import requests
import subprocess

import rag_core

OUT = Path(r"E:\downloads\logs")
SYSTEM = """You are a log-analysis RAG assistant. Answer using ONLY the context below.
If the context does not contain the exact answer, set "unknown": true and briefly say what is missing.
Never guess, never use outside knowledge, never invent numbers, names or content.
Return exactly one JSON object with this schema:
{"answer":"...", "sources":[{"doc_id":"...","chunk_id":"..."}], "quotes":["..."], "confidence":0.0, "unknown":false}
Rules:
- "quotes" must be verbatim substrings of the cited chunk text.
- "sources" must use doc_id and chunk_id values from the SOURCE headers.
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

CHUNKS, VECTORS = rag_core.load_index()


def norm(text):
    text = str(text).replace("\u00a0", " ").replace("\u2013", "-").replace("\u2014", "-")
    text = text.replace("\u2018", "'").replace("\u2019", "'").replace("\u201c", '"').replace("\u201d", '"')
    return re.sub(r"\s+", " ", text).strip().lower()


def compact(text):
    return re.sub(r"(?<=\d),(?=\d)", "", norm(text))


def context_for(question):
    hits = rag_core.retrieve(question, CHUNKS, VECTORS, 8)
    ctx = "\n\n".join(
        f'[SOURCE doc_id="{h["doc_id"]}" chunk_id="{h["chunk_id"]}" title="{h["title"]}"]\n{h["text"]}'
        for h in hits
    )
    return hits, ctx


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
            errors.append("invalid JSON: " + str(e)[:100])
    else:
        errors.append("no JSON object")
    if parsed is None:
        return None, errors, False
    if not isinstance(parsed, dict):
        return None, ["reply is not a JSON object"], False
    for key, typ in (("answer", str), ("sources", list), ("quotes", list), ("unknown", bool)):
        if key not in parsed or not isinstance(parsed[key], typ):
            errors.append(f"missing/wrong: {key}")
    if errors:
        return parsed, errors, False
    if not parsed["answer"].strip():
        errors.append("answer is empty")
    if not parsed["unknown"]:
        if not parsed["sources"]:
            errors.append("sources is empty")
        if not parsed["quotes"]:
            errors.append("quotes is empty")
        valid = {(h["doc_id"], h["chunk_id"]) for h, _ in included}
        cited = []
        for src in parsed["sources"]:
            if isinstance(src, str):
                parts = src.replace("[", "").replace("]", "").split("#")
                src = {"doc_id": parts[0], "chunk_id": parts[1] if len(parts) > 1 else ""}
            if not isinstance(src, dict) or "doc_id" not in src or "chunk_id" not in src:
                errors.append("bad source entry")
                continue
            key = (str(src["doc_id"]).strip().strip('[]"'),
                   str(src["chunk_id"]).strip().strip('[]"').split("#")[0])
            if key not in valid:
                errors.append(f"source not in context: {key[0]}#{key[1]}")
            else:
                for h, t in included:
                    if (h["doc_id"], h["chunk_id"]) == key:
                        cited.append(norm(t))
        if parsed["quotes"]:
            pool = " ".join(cited) if cited else " ".join(norm(t) for _, t in included)
            for q in parsed["quotes"]:
                if not isinstance(q, str) or norm(q) not in pool:
                    errors.append("quote not a verbatim substring")
                    break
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


class Sampler(threading.Thread):
    def __init__(self, pid):
        super().__init__(daemon=True)
        self.pid = pid
        self.stop = threading.Event()
        self.ram = []
        self.gpu = []

    def run(self):
        proc = psutil.Process(self.pid)
        while not self.stop.is_set():
            try:
                mi = proc.memory_info()
                self.ram.append((time.time(), mi.rss, getattr(mi, "private", 0)))
            except Exception:
                pass
            try:
                out = subprocess.check_output(
                    ["nvidia-smi", "--query-gpu=memory.used", "--format=csv,noheader,nounits"],
                    text=True, timeout=5,
                )
                self.gpu.append((time.time(), int(out.strip().splitlines()[0])))
            except Exception:
                pass
            time.sleep(0.25)


def stream_call(port, messages, engine, max_tokens=450):
    payload = {
        "model": "local", "messages": messages, "max_tokens": max_tokens,
        "temperature": 0, "stream": True, "stream_options": {"include_usage": True},
    }
    if engine == "qwen":
        payload["chat_template_kwargs"] = {"enable_thinking": False}
    t0 = time.time()
    first = None
    last = None
    content = ""
    deltas = 0
    usage = None
    timings = None
    with requests.post(f"http://127.0.0.1:{port}/v1/chat/completions",
                       json=payload, stream=True, timeout=300) as r:
        r.raise_for_status()
        for raw_line in r.iter_lines(decode_unicode=False):
            if not raw_line:
                continue
            line = raw_line.decode("utf-8", errors="replace")
            if not line.startswith("data: "):
                continue
            data = line[6:].strip()
            if data == "[DONE]":
                break
            try:
                obj = json.loads(data)
            except Exception:
                continue
            if obj.get("usage"):
                usage = obj["usage"]
            if obj.get("timings"):
                timings = obj["timings"]
            choices = obj.get("choices") or []
            if choices:
                delta = choices[0].get("delta") or {}
                piece = delta.get("content") or ""
                if piece:
                    now = time.time()
                    if first is None:
                        first = now
                    last = now
                    content += piece
                    deltas += 1
    total = time.time() - t0
    ttft = (first - t0) if first else None
    gen = (last - first) if first and last else None
    tok_s = (deltas - 1) / gen if gen and gen > 0 and deltas > 1 else None
    if timings and timings.get("predicted_per_second"):
        tok_s = float(timings["predicted_per_second"])
    return {
        "content": content, "ttft": ttft, "tok_s": tok_s, "total": total,
        "deltas": deltas, "usage": usage or {}, "timings": timings or {},
    }


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, required=True)
    ap.add_argument("--pid", type=int, required=True)
    ap.add_argument("--label", required=True)
    ap.add_argument("--engine", choices=["qwen", "dolphin"], required=True)
    ap.add_argument("--out", required=True)
    args = ap.parse_args()

    sampler = Sampler(args.pid)
    sampler.start()
    time.sleep(3.0)
    idle_ram = sorted(x[1] for x in sampler.ram[-6:])[-1] if sampler.ram else 0
    idle_priv = sorted(x[2] for x in sampler.ram[-6:])[-1] if sampler.ram else 0
    idle_gpu = sorted(x[1] for x in sampler.gpu[-4:])[-1] if sampler.gpu else 0

    rows = []
    for q in QUESTIONS:
        hits, ctx = context_for(q["q"])
        messages = [
            {"role": "system", "content": SYSTEM},
            {"role": "user", "content": "CONTEXT:\n" + ctx + "\n\nQUESTION: " + q["q"]},
        ]
        retries = 0
        parsed, errors, valid = None, [], False
        content = ""
        meta = {}
        for attempt in range(3):
            try:
                res = stream_call(args.port, messages, args.engine)
            except Exception as e:
                errors = ["request failed: " + str(e)[:150]]
                break
            content = res["content"]
            meta = res
            parsed, errors, valid = validate(content, [(h, h["text"]) for h in hits])
            if valid:
                break
            if attempt < 2:
                retries += 1
                messages = messages + [
                    {"role": "assistant", "content": content[:3000]},
                    {"role": "user", "content": "Your previous reply was invalid: " + "; ".join(errors[:5])
                     + ". Return only corrected JSON. Quotes must be exact substrings of the cited chunks."},
                ]
        ok, halluc = score(q, parsed)
        row = {
            "id": q["id"], "type": q["type"], "question": q["q"],
            "answer": (parsed or {}).get("answer", ""), "unknown": (parsed or {}).get("unknown"),
            "valid": valid, "errors": errors[:5], "retries": retries,
            "correct": ok, "hallucination": halluc,
            "ttft": meta.get("ttft"), "tok_s": meta.get("tok_s"), "total": meta.get("total"),
            "prompt_tokens": meta.get("usage", {}).get("prompt_tokens"),
            "completion_tokens": meta.get("usage", {}).get("completion_tokens"),
            "context_tokens_est": len(ctx) // 4,
        }
        rows.append(row)
        print(f"{args.label} {q['id']} correct={ok} valid={valid} retries={retries} "
              f"ttft={row['ttft'] and round(row['ttft'],2)} tok/s={row['tok_s'] and round(row['tok_s'],1)} "
              f"total={row['total'] and round(row['total'],1)} | {row['answer'][:80]!r}", flush=True)

    sampler.stop.set()
    sampler.join(timeout=2)
    peak_ram = max((x[1] for x in sampler.ram), default=0)
    peak_priv = max((x[2] for x in sampler.ram), default=0)
    peak_gpu = max((x[1] for x in sampler.gpu), default=0)
    ttf = [r["ttft"] for r in rows if r["ttft"]]
    tps = [r["tok_s"] for r in rows if r["tok_s"]]
    summary = {
        "label": args.label, "engine": args.engine, "port": args.port, "pid": args.pid,
        "correct": sum(1 for r in rows if r["correct"]),
        "first_pass_valid": sum(1 for r in rows if r["valid"] and r["retries"] == 0),
        "retries_total": sum(r["retries"] for r in rows),
        "trick_hallucinations": sum(1 for r in rows if r["hallucination"]),
        "trick_total": sum(1 for r in rows if r["type"] == "trick"),
        "avg_ttft": round(sum(ttf) / len(ttf), 3) if ttf else None,
        "avg_tok_s": round(sum(tps) / len(tps), 2) if tps else None,
        "avg_total": round(sum(r["total"] for r in rows) / len(rows), 2),
        "idle_ram_gb": round(idle_ram / 1e9, 2),
        "idle_private_gb": round(idle_priv / 1e9, 2),
        "peak_ram_gb": round(peak_ram / 1e9, 2),
        "peak_private_gb": round(peak_priv / 1e9, 2),
        "idle_gpu_mib": idle_gpu,
        "peak_gpu_mib": peak_gpu,
    }
    payload = {"summary": summary, "rows": rows}
    Path(args.out).write_text(json.dumps(payload, indent=2, ensure_ascii=False), encoding="utf-8")
    print(json.dumps(summary, indent=2))


if __name__ == "__main__":
    main()
