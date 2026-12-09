import json
import math
import re
from pathlib import Path

import numpy as np

REPORT = Path(r"E:\downloads\logs\ALLURE_INCIDENT_AND_LOAD_PROFILE.md")
APP_LOG = Path(r"E:\downloads\logs\loki_20261207T210000Z_20261208T205959Z.ndjson")
CACHE = Path(r"E:\downloads\logs\hybrid_rag_embeddings.npz")
EMB_URL = "http://127.0.0.1:8085/v1/embeddings"


def sentences(text):
    return [s.strip() for s in re.split(r"(?<=[.!?])\s+|\n+", text) if s.strip()]


def pack_paragraphs(text, limit=1100):
    parts = [p.strip() for p in re.split(r"\n\s*\n", text) if p.strip()]
    out, buf = [], ""
    for p in parts:
        if len(buf) + len(p) + 2 <= limit:
            buf = (buf + "\n\n" + p).strip()
        else:
            if buf:
                out.append(buf)
            if len(p) <= limit:
                buf = p
            else:
                # split a long paragraph by sentences
                cur = ""
                for s in sentences(p):
                    if len(cur) + len(s) + 1 <= limit:
                        cur = (cur + " " + s).strip()
                    else:
                        if cur:
                            out.append(cur)
                        cur = s
                buf = cur
    if buf:
        out.append(buf)
    return out


def build_corpus():
    md = REPORT.read_text(encoding="utf-8")
    sections = re.split(r"(?m)^##\s+", md)
    chunks = []
    # first part before the first ## is the intro
    for idx, sec in enumerate(sections):
        if not sec.strip():
            continue
        lines = sec.splitlines()
        title = lines[0].strip() if idx > 0 else "Overview"
        body = "\n".join(lines[1:]) if idx > 0 else sec
        for part in pack_paragraphs(body):
            text = (title + "\n" + part).strip()
            chunks.append({
                "doc_id": "incident",
                "chunk_id": f"c{len(chunks):03d}",
                "title": title,
                "text": text,
            })
    # distractors from raw logs: sample lines from different loggers
    seen = set()
    try:
        with APP_LOG.open("r", encoding="utf-8") as fh:
            for line in fh:
                if len(chunks) > 80:
                    break
                try:
                    rec = json.loads(line)
                    inner = json.loads(rec.get("line") or "")
                except Exception:
                    continue
                msg = str(inner.get("message") or "")
                logger = str(inner.get("logger_name") or "")
                if not msg or (logger, msg[:60]) in seen:
                    continue
                seen.add((logger, msg[:60]))
                if any(x in logger for x in ("MailHealth", "Redis", "crowd", "Rabbit", "PageNotFound", "Tomcat")):
                    chunks.append({
                        "doc_id": "rawlogs",
                        "chunk_id": f"d{len(chunks):03d}",
                        "title": logger.split(".")[-1] or "raw log",
                        "text": (logger + "\n" + msg)[:700],
                    })
                if len(chunks) >= 75:
                    break
    except Exception:
        pass
    return chunks


def tokenize(text):
    return re.findall(r"[a-z0-9][a-z0-9_./{}-]*", text.lower())


def bm25_scores(query, chunks, k1=1.5, b=0.75):
    qt = tokenize(query)
    docs = [tokenize(c["text"]) for c in chunks]
    avgdl = sum(len(d) for d in docs) / max(1, len(docs))
    df = {}
    for d in docs:
        for t in set(d):
            df[t] = df.get(t, 0) + 1
    n = len(docs)
    scores = []
    for d in docs:
        tf = {}
        for t in d:
            tf[t] = tf.get(t, 0) + 1
        s = 0.0
        dl = len(d)
        for t in qt:
            if t not in tf:
                continue
            idf = math.log(1 + (n - df.get(t, 0) + 0.5) / (df.get(t, 0) + 0.5))
            f = tf[t]
            s += idf * (f * (k1 + 1)) / (f + k1 * (1 - b + b * dl / avgdl))
        scores.append(s)
    return np.array(scores, dtype=float)


def embed_texts(texts):
    import urllib.request
    # BGE-small has a 512-token limit; embedding input is truncated, while the
    # full chunk text is still used for the answer context.
    texts = [str(t)[:800] for t in texts]
    out = []
    for i in range(0, len(texts), 16):
        batch = texts[i:i + 16]
        payload = json.dumps({"input": batch, "model": "bge"}).encode()
        req = urllib.request.Request(EMB_URL, data=payload, headers={"Content-Type": "application/json"})
        with urllib.request.urlopen(req, timeout=120) as r:
            data = json.loads(r.read())
        out.extend([d["embedding"] for d in data["data"]])
    arr = np.array(out, dtype=np.float32)
    arr /= np.linalg.norm(arr, axis=1, keepdims=True) + 1e-9
    return arr


def load_index():
    chunks = build_corpus()
    if CACHE.exists():
        data = np.load(CACHE, allow_pickle=True)
        cached_ids = list(data["ids"])
        if cached_ids == [c["chunk_id"] for c in chunks]:
            return chunks, data["vectors"]
    vectors = embed_texts([c["text"] for c in chunks])
    np.savez_compressed(CACHE, ids=np.array([c["chunk_id"] for c in chunks]), vectors=vectors)
    return chunks, vectors


def retrieve(query, chunks, vectors, top_k=8):
    bm = bm25_scores(query, chunks)
    vec = embed_texts([query])[0]
    cos = vectors @ vec
    # normalize
    bm_n = bm / (bm.max() + 1e-9) if bm.max() > 0 else bm
    cos_n = (cos - cos.min()) / (cos.max() - cos.min() + 1e-9)
    qt = set(tokenize(query))
    cov = np.array([len(qt & set(tokenize(c["text"]))) / max(1, len(qt)) for c in chunks])
    score = 0.55 * cos_n + 0.25 * cov + 0.20 * bm_n
    order = np.argsort(score)[::-1][:top_k]
    return [{
        "doc_id": chunks[i]["doc_id"],
        "chunk_id": chunks[i]["chunk_id"],
        "title": chunks[i]["title"],
        "text": chunks[i]["text"],
        "score": float(score[i]),
        "cos": float(cos[i]),
        "bm25": float(bm[i]),
    } for i in order]


if __name__ == "__main__":
    chunks, vectors = load_index()
    print("chunks:", len(chunks), "vectors:", vectors.shape)
    tests = [
        ("cpu_peak", "At what time did the testops CPU peak, and how many cores did it use?"),
        ("endpoint", "Which API endpoint caused the 18:26 CPU spike?"),
        ("uploads", "How many uploads and how many bytes were sent between 18:20 and 18:40 MSK?"),
        ("client", "Which client uploaded the most bytes and how many?"),
        ("largest", "What was the largest single upload, when did it happen, and to which endpoint?"),
        ("db", "What was the separate database incident window and what symptoms did it show?"),
        ("limit", "What are the CPU request and limit of the testops container?"),
        ("trick_content", "What was the exact content of the 162.66 MB upload?"),
        ("trick_user", "Which user uploaded the 162.66 MB file?"),
        ("trick_jira", "Which Jira issue was linked to the 18:24 upload burst?"),
    ]
    for name, q in tests:
        print("\n###", name, "|", q)
        for r in retrieve(q, chunks, vectors, 5):
            print(f"  {r['doc_id']}#{r['chunk_id']} score={r['score']:.3f} cos={r['cos']:.3f} bm={r['bm25']:.2f} | {r['title'][:40]} | {r['text'][:110].replace(chr(10),' ')}")
