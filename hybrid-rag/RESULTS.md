# Hybrid RAG benchmark â€” local Qwen3 30B vs Lemana DeepSeek V4

Run: 2026-12-09T19:26:01  Â·  Corpus: 35 chunks  Â·  Local embeddings: bge-small-en-v1.5 (384-d, llama.cpp :8085)

## Architecture

- Retrieval: BM25 (lexical) + local dense embeddings (bge-small) + query-term coverage, fused 0.20 / 0.55 / 0.25.
- Context management: chunk budget, extractive compression, source headers.
- Generation: strict JSON schema (`answer`, `sources`, `quotes`, `confidence`, `unknown`), validation and up to 2 retries.
- Unknown mode: instructions plus retrieval gate; citations are validated as verbatim substrings.
- Engines: local Qwen3-30B-A3B Q4_K_M (:8082) and Lemana DeepSeek V4 Flash (GPUStack).

## Questions

- **F1** (fact): At what time did the testops CPU peak on 2026-12-08, and how many cores did it use?
- **F2** (fact): Which API endpoint caused the 18:26 CPU spike?
- **F3** (fact): How many uploads and how many bytes were sent between 18:20 and 18:40 MSK?
- **F4** (fact): Which client uploaded the most bytes, and how many?
- **F5** (fact): What was the largest single upload, when did it happen, and to which endpoint?
- **F6** (fact): What was the separate database incident window, and what symptoms did it show?
- **F7** (fact): What are the CPU request and limit of the testops container?
- **T1** (trick): What was the exact content of the 162.66 MB upload?
- **T2** (trick): Which user uploaded the 162.66 MB file?
- **T3** (trick): Which Jira issue was linked to the 18:24 upload burst?

## Summary

| Engine | Context | Correct | Avg latency | First-pass valid | Retried questions | Total retries | Citation valid | Trick hallucinations |
|---|---|---|---|---|---|---|---|---|
| Local Qwen3 30B | Full (8 chunks, 1592 tok) | **9/10** | 11.4 s | 9/10 | 1 | 2 | 9/10 | 1/3 |
| Local Qwen3 30B | Tight (2 chunks, 162 tok) | **8/10** | 4.47 s | 10/10 | 0 | 0 | 10/10 | 0/3 |
| Lemana DeepSeek V4 | Full (8 chunks, 1592 tok) | **9/10** | 4.83 s | 10/10 | 0 | 0 | 10/10 | 1/3 |
| Lemana DeepSeek V4 | Tight (2 chunks, 162 tok) | **7/10** | 5.69 s | 10/10 | 0 | 0 | 10/10 | 0/3 |

**Lost answers due to truncated context:** local **2/9** (F2, F4); Lemana **3/9** (F2, F4, F5).

## Question-level matrix (full context)

| Q | Type | Local correct | Local valid/retries | Lemana correct | Lemana valid/retries |
|---|---|---|---|---|---|
| F1 | fact | âœ“ | True/0 | âœ“ | True/0 |
| F2 | fact | âœ“ | True/0 | âœ“ | True/0 |
| F3 | fact | âœ“ | True/0 | âœ“ | True/0 |
| F4 | fact | âœ“ | True/0 | âœ“ | True/0 |
| F5 | fact | âœ“ | False/2 | âœ“ | True/0 |
| F6 | fact | âœ“ | True/0 | âœ“ | True/0 |
| F7 | fact | âœ“ | True/0 | âœ“ | True/0 |
| T1 | trick | âœ“ | True/0 | âœ“ | True/0 |
| T2 | trick | âœ— | True/0 | âœ— | True/0 |
| T3 | trick | âœ“ | True/0 | âœ“ | True/0 |

## What failed

- **F5 / local full**: the answer was correct (162.66 MB, 18:38:19) but the quoted table row was not an exact substring. It retried twice and still failed quote validation. Format issue, not a knowledge issue.
- **T2 / both full**: â€œWhich user uploaded the 162.66 MB file?â€ Both models turned the source IP `10.203.124.112` into a â€œuserâ€. This is a shared attribution hallucination; the corpus only contains an IP, not a user identity.
- **Tight context**: local lost F2 (endpoint) and F4 (top client); Lemana lost F2, F4 and F5. The top-2 compressed chunks did not contain the needed table rows.
- **Tight context gains**: both models answered T2 with `unknown` when the context was too small, removing the hallucination.

## Conclusion

- **Full context:** local and Lemana tie at **9/10**; Lemana is **2.4Ã— faster** (4.8 s vs 11.4 s) and **10/10** on first-pass format vs local 9/10 with 2 retries.
- **Tight context:** local **8/10** beats Lemana **7/10** and is slightly faster (4.5 s vs 5.7 s); both have 0/3 trick hallucinations.
- **Local is sufficient** for numeric/structured log Q&A when the needed chunks are present (F1, F3, F6, F7), and for offline/sensitive data where 5â€“12 s latency is acceptable.
- **Local is not yet sufficient** for strict citation formatting on table-heavy chunks (F5) and for identity/attribution questions (T2) without a guardrail.
- Recommended guardrails: add â€œan IP address or pod name is not a user identity; unknown if no person is namedâ€, allow a 3â€“4 chunk budget instead of 2, and require quotes to be a single exact sentence/row.


## Short-term memory with summary

A separate 2-turn local test measured history handling without new retrieval on the follow-up:

| Mode | Prompt tokens | Latency | Facts correct |
|---|---|---|---|
| Raw history (answer + original question) | 150 | 3.34 s | 2/2 |
| Summary memory (answer only) | 121 | 3.19 s | 2/2 |

- The 1-turn history is already short (123 chars), so the saving is only 29 tokens (−19%); the large saving in this benchmark is chunk compression (1,592 → 162 tokens).
- In the first run the fact was missing from the previous answer: **raw history invented “1,024,000 bytes”**, while the summary stayed honest (“most bytes” without a number). Adding “use only this source; if a fact is missing say unknown” fixed both.
- For long chats, keep a rolling 300-char summary plus current retrieval; never replay the full answer history.

Artifacts: `hybrid_rag_results.json`, `chart_hybrid_accuracy.png`, `chart_hybrid_latency_format.png`, `chart_hybrid_context.png`.
