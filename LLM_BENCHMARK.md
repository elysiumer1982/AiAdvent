# Local LLM benchmark: Dolphin vs Lemana vs OpenCode

Benchmark date: 2026-12-08. Host: ASUS TUF Gaming A16 FA608UHI,
NVIDIA RTX 5050 Laptop 8 GB, AMD Ryzen 7 260 (8C/16T), 64 GB DDR5-4800.

Video: `D:\work\AILearning\TestProject\26.mp4` (4:57, 1920×1080,
H.264/AAC, 8.67 MB).

## Models

| Label | Model | Runtime |
|---|---|---|
| Local | Dolphin 2.9.1 Llama 3 8B, Q5_K_M | llama.cpp CUDA 12.4, `127.0.0.1:8081` |
| Lemana | `deepseek-v4-flash` | GPUStack, `https://gpustack.data.lmru.tech/v1-openai` |
| OpenCode | `deepseek-v4.1-flash` | OpenCode Go gateway |

The local model is the closest available substitute for the requested
`dolphin-2.9.1-qwen2.5-7b`, which is not published on Hugging Face.

## Method

Five questions of increasing difficulty, one run each, temperature 0,
`max_tokens=700`, same system prompt:

> You are a helpful assistant. Answer accurately and concisely.

Questions:

1. **Easy:** What is 17 × 23? Answer with the number only.
2. **Explanation:** Explain in exactly three sentences why the sky is blue.
3. **Reasoning:** A bat and a ball cost $1.10; the bat costs $1.00 more. How much is the ball?
4. **Coding:** Write `longest_palindrome(s)` in Python with explanation and example.
5. **Synthesis:** Five bullets comparing RAG and fine-tuning on cost, freshness, latency, control, maintenance.

## Overall results

| Model | Total time | Output tokens | Avg e2e tok/s | Local generation tok/s |
|---|---:|---:|---:|---:|
| Local Dolphin | 24.4 s | 909 | 37.2 | **37.7** |
| Lemana DeepSeek V4 | **20.1 s** | 1,338 | **66.7** | server-side |
| OpenCode DeepSeek V4.1 | 23.6 s | **1,519** | 64.3 | server-side |

`e2e tok/s = completion tokens / wall time`. Local generation speed comes from
llama.cpp `timings.predicted_per_second`; remote numbers include network and
queueing.

## Per-question latency

| # | Local | Lemana | OpenCode |
|---|---:|---:|---:|
| Q1 easy | **0.17 s** | 1.14 s | 1.63 s |
| Q2 explanation | **2.74 s** | 3.89 s | 5.31 s |
| Q3 reasoning | 4.23 s | 3.37 s | **1.64 s** |
| Q4 coding | 12.44 s | **6.34 s** | 9.55 s |
| Q5 synthesis | **4.86 s** | 5.32 s | 5.50 s |

## Quality

| # | Local | Lemana | OpenCode |
|---|---|---|---|
| Q1 | 391 ✓ | 391 ✓ | 391 ✓ |
| Q2 | 4 sentences (asked for 3) | 3 sentences ✓ | 3 sentences ✓ |
| Q3 | $0.05 ✓ | $0.05 ✓ | $0.05 ✓ |
| Q4 | complete but verbose | complete, concise ✓ | **truncated at 700 tokens** |
| Q5 | **wrong:** called RAG “Rule-Assisted Guidance” | correct ✓ | correct ✓ |

The local model is usable for simple private tasks, but its world knowledge is
noticeably weaker. The remote models answered the RAG-vs-fine-tuning question
correctly; OpenCode needs a higher token budget for long coding answers.

## Local resource usage

| Resource | Value |
|---|---|
| llama-server working set | **5.69 GiB** |
| llama-server private memory | **6.51 GiB** |
| GPU VRAM | **5.76 GiB / 7.96 GiB** |
| Model on disk | **5.34 GiB** |
| llama.cpp runtime on disk | **1.35 GiB** |
| Total local disk | **6.69 GiB** |

Remote models use no laptop RAM, VRAM or model disk; only the HTTP client runs
locally.

## Agent integration

- Engine ID: `local_dolphin-2.9.1-llama3-8b`
- Label: `Local · Dolphin 2.9.1 Llama 3 8B (Q5_K_M)`
- App: `http://localhost/`
- llama.cpp: `127.0.0.1:8081`
- First agent turn measured: **30.96 s / 920 prompt tokens** because the agent
  adds a large system prompt. Direct API generation is 37.7 tok/s.

## Verdict

- **Local:** private, offline, uncensored, 37.7 tok/s generation, 24.4 s total,
  but weaker world knowledge.
- **Lemana:** fastest total time (20.1 s), best speed/quality balance.
- **OpenCode:** highest output volume (1,519 tokens), strong long-form answers,
  but watch the `max_tokens` cap.

Start/stop scripts for the local stack:

```powershell
powershell -ExecutionPolicy Bypass -File D:\work\ai-agent\start-local.ps1
powershell -ExecutionPolicy Bypass -File D:\work\ai-agent\stop-local.ps1
```
