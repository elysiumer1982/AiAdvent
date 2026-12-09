# Hybrid RAG benchmark (local first)

Standalone hybrid-RAG module used to benchmark the local Qwen3 30B against
Lemana DeepSeek V4 on the Allure incident corpus.

## Architecture

```
corpus (35 chunks)
  -> hybrid retrieval: BM25 (0.20) + local BGE-small dense (0.55) + term coverage (0.25)
  -> context manager: top-8 / top-2, extractive compression, token budget
  -> strict JSON schema + source/quote validation, up to 2 retries
  -> engine: local Qwen3-30B-A3B (:8082) or Lemana DeepSeek V4 (GPUStack)
```

- Embeddings are **local**: `bge-small-en-v1.5-q8_0.gguf` on
  `llama-server --embedding --pooling cls --port 8085` (384 dimensions).
- No cloud embedding or reranking call is made for the local path.
- The unknown mode is enforced by instructions plus a retrieval gate; a factual
  answer needs at least one valid source and a verbatim quote.

## Prerequisites

| Piece | Command / path |
|---|---|
| Embedding server | `E:\llama.cpp\llama-server.exe -m E:\models\bge-small-en-v1.5\bge-small-en-v1.5-q8_0.gguf --embedding --pooling cls -c 512 -b 512 --port 8085` |
| Local LLM | `local-llm.ps1 -Action start -Port 8082 ...` (Qwen3-30B-A3B Q4_K_M) |
| Lemana key | `config.php` → `gpustack.key` (read by the benchmark) |

## Run

```powershell
cd D:\work\ai-agent\hybrid-rag
py hybrid_rag_bench.py          # 10 questions x 2 engines x 2 context modes
py memory_test.py               # short-term memory: raw history vs summary
```

Results are written to `E:\downloads\logs\`:

- `hybrid_rag_results.json` — every answer, validation result, retry count, latency
- `hybrid_rag_memory.json` — memory test
- `HYBRID_RAG_BENCHMARK.md` — comparison report
- `HYBRID_RAG_BENCHMARK.mp4` — 66 s results video
- `chart_hybrid_*.png` — accuracy, context, latency/format charts

## Result (2026-12-08 corpus)

| Engine | Context | Correct | Latency | 1st-pass | Retries | Citations | Trick halluc. |
|---|---|---|---|---|---|---|---|
| Local Qwen3 30B | full (8 chunks) | 9/10 | 11.4 s | 9/10 | 2 | 9/10 | 1/3 |
| Local Qwen3 30B | tight (2 chunks) | 8/10 | 4.47 s | 10/10 | 0 | 10/10 | 0/3 |
| Lemana DeepSeek V4 | full | 9/10 | 4.83 s | 10/10 | 0 | 10/10 | 1/3 |
| Lemana DeepSeek V4 | tight | 7/10 | 5.69 s | 10/10 | 0 | 10/10 | 0/3 |

Lost answers full→tight: local 2 (F2, F4), Lemana 3 (F2, F4, F5).

## Known limitations

- The corpus is the incident report plus log distractors, not the raw 800 MB of
  logs; the benchmark measures the RAG/LLM layer, not ingestion throughput.
- The `T2` trick question (“which user uploaded the 162.66 MB file?”) is a shared
  failure: both models turn the source IP into a user. Add the guardrail “an IP
  or pod is not a user identity” before using this for attribution.
- `F5` local full: correct answer, but the table-row quote was not an exact
  substring; two retries, citation still invalid.
- This module is standalone; the chat page still uses the app's existing RAG
  path. Wiring it into `index.php` is a separate change.
