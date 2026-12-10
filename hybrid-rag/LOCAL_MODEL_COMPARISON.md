# Local model comparison — Dolphin 8B Q5 vs Qwen3 30B Q4

Same 10 RAG questions, same corpus and prompt, full context (8 chunks), strict JSON + retries.

| Metric | Qwen3 30B A3B Q4_K_M | Dolphin 2.9.1 Llama 3 8B Q5_K_M |
|---|---|---|
| Correct answers | **9/10** | **5/10** |
| First-pass schema valid | 9/10 | 3/10 |
| Retries (10 questions) | 2 | 14 |
| Trick hallucinations | 1/3 | 2/3 |
| TTFT cold / warm | 4.88 s / 1.114 s | 0.09 s / 0.612 s |
| Generation speed | 21.99 tok/s | 35.07 tok/s |
| Average total | 5.35 s | 4.88 s |
| RAM idle / peak | 19.93 / 20.13 GB | 5.91 / 7.97 GB |
| VRAM peak | 1.84 GB | 5.98 GB |

## Per-question

| Q | Qwen correct/valid | Dolphin correct/valid |
|---|---|---|
| F1 | ✓ / True | ✗ / False |
| F2 | ✓ / True | ✗ / False |
| F3 | ✓ / True | ✗ / True |
| F4 | ✓ / True | ✓ / False |
| F5 | ✓ / False | ✓ / False |
| F6 | ✓ / True | ✓ / True |
| F7 | ✓ / True | ✓ / False |
| T1 | ✓ / True | ✗ / False |
| T2 | ✗ / True | ✗ / False |
| T3 | ✓ / True | ✓ / True |

## What failed on Dolphin

- **F3**: answered **25,252 uploads** instead of 2,252 (number hallucination).
- **F2**: named `/api/launch/{id}/statistic` instead of `POST /api/rs/upload/file`.
- **T1**: prose said “not specified”, but `unknown` was false and citations were invalid.
- **T2**: answered with the IP `10.203.124.112` as if it were a user.
- **F1**: empty/invalid JSON after retries.
- 14 retries total: 7 of 10 answers needed the full retry budget; strict schema is the main blocker, not speed.

## Conclusion

- **Dolphin** is 1.6× faster per token, starts in ~0.6 s, uses 6 GB RAM and fits fully in the 8 GB GPU. It is good for casual/uncensored chat.
- **Qwen3** is slower (22 tok/s, 20 GB RAM, ~1.9 GB VRAM with CPU-MoE) but far more reliable for structured log/RAG answers: 9/10 vs 5/10, 9/10 first-pass vs 3/10, 1 vs 2 trick hallucinations.
- Use Dolphin for open-ended chat; use Qwen for log analysis, citations and strict JSON. Neither is a drop-in replacement for the other.