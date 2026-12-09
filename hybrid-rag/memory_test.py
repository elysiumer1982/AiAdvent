import json
import re
import time
from pathlib import Path

import rag_core

OUT = Path(r"E:\downloads\logs")
LOCAL = "http://127.0.0.1:8082/v1/chat/completions"
CHUNKS, VECTORS = rag_core.load_index()


def call(messages, max_tokens=300):
    import urllib.request
    payload = {
        "model": "qwen", "messages": messages, "max_tokens": max_tokens,
        "temperature": 0, "chat_template_kwargs": {"enable_thinking": False},
    }
    t0 = time.time()
    req = urllib.request.Request(LOCAL, data=json.dumps(payload).encode(),
                                 headers={"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=300) as r:
        d = json.loads(r.read())
    return d["choices"][0]["message"].get("content") or "", d.get("usage") or {}, round(time.time() - t0, 2)


def context_for(q):
    hits = rag_core.retrieve(q, CHUNKS, VECTORS, 8)
    return "\n\n".join(
        f'[SOURCE doc_id="{h["doc_id"]}" chunk_id="{h["chunk_id"]}"]\n{h["text"]}' for h in hits
    )

q1 = "Which client uploaded the most bytes, exactly how many bytes/GB did it upload, and what was the CPU peak time and value?"
ctx = context_for(q1)
a1, u1, t1 = call([
    {"role": "system", "content": "Answer from the context in 80 words or fewer."},
    {"role": "user", "content": "CONTEXT:\n" + ctx + "\n\nQUESTION: " + q1},
])
print("T1:", a1)
print("T1 usage:", u1, "time:", t1)

follow = "Restate the client IP, its byte volume, and the CPU peak time and value from the previous turn."
checks = ["10.203.124.112", "4.62", "18:25:30"]
summary = a1.strip()[:400]

# raw history
raw_answer, raw_usage, raw_time = call([
    {"role": "system", "content": "Use only the previous answer. If a fact is missing, say unknown. Do not invent numbers."},
    {"role": "user", "content": q1},
    {"role": "assistant", "content": a1},
    {"role": "user", "content": follow},
], 160)

# summary memory
sum_answer, sum_usage, sum_time = call([
    {"role": "system", "content": "Use only the conversation summary. If a fact is missing, say unknown. Do not invent numbers."},
    {"role": "user", "content": "Conversation summary: " + summary},
    {"role": "user", "content": follow},
], 160)

def score(ans):
    a = ans.lower().replace(",", "")
    return all(c.lower().replace(",", "") in a for c in checks)

result = {
    "turn1": {"answer": a1, "usage": u1, "latency": t1},
    "raw": {"answer": raw_answer, "usage": raw_usage, "latency": raw_time,
            "correct": score(raw_answer), "history_chars": len(a1)},
    "summary": {"answer": sum_answer, "usage": sum_usage, "latency": sum_time,
                "correct": score(sum_answer), "summary_chars": len(summary)},
}
(OUT / "hybrid_rag_memory.json").write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")
print(json.dumps(result, indent=2, ensure_ascii=False))
