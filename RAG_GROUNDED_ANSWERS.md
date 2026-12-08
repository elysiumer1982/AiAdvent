# Grounded RAG answers: sources, verbatim quotes and the "don't know" gate

This report covers the grounded-answer layer added on top of the existing
`size + hybrid` retrieval pipeline. Every answer now has to return three things:
the answer itself, the list of sources (`source · section · chunk_id`) and
quotes copied character-for-character from the retrieved chunks.

Evaluation date: 2026-12-04. Dataset: `Explore-logs-2026-12-02_12_56_53.json`
(10.8 MB, 545 events). Answer model: `glm-5.3-flash`, temperature 0. Retrieval:
`size` index, `hybrid` mode, `k=5`, `candidates=20`, gate threshold `0.45`.

## What changed

| Piece | Behaviour |
|---|---|
| Answer contract | The model returns one JSON object: `status`, `answer`, `source_ids`, `quotes`, `clarification`. |
| Source references | Each passage gets a stable reference `S1…S5`, a `source` file name, a `section` (event title), and `chunk_id = strategy:run_id:chunk_index`. |
| Quote verification | Every returned quote is searched in the full stored chunk with `strpos`. Quotes that are not exact substrings are marked unverified. |
| Quote repair | If a source has no verified quote, a verbatim window is sliced from the real chunk around query/answer identifiers. Repaired quotes stay traceable to the source. |
| Evidence check | Numbers, timestamps, versions, paths and identifiers in the answer must all be present in the returned quotes. Missing values trigger an extra verbatim quote from the retrieved passages. |
| Relevance gate | If the best rerank score is below `retrieval_answer_threshold = 0.45`, the answer model is not called: the API returns "Не знаю…" plus a clarification question. |
| Model refusal | Even above the threshold, the prompt forbids inference and requires `status = "unknown"` when the sources do not contain a direct answer. |

The public API is token-protected:

```text
POST /ai/rag-index.php?action=answer       {"question":"…","strategy":"size"}
POST /ai/rag-index.php?action=answer_eval  {"questions":[…],"strategy":"size"}
GET  /ai/rag-index.php?action=chunk&chunk_id=size:6:3120
```

## Pipeline

```text
question
  │
  ├─ embed + hybrid retrieval (vector + MySQL full-text/INSTR), 20 candidates
  │
  ├─ heuristic rerank → top 5 passages
  │
  ├─ relevance gate: top score < 0.45 ?
  │     └─ yes → "Не знаю" + clarification, model not called
  │
  ├─ answer model (JSON only, temperature 0)
  │     status = answer | unknown
  │     answer + source_ids + quotes + clarification
  │
  ├─ quote verification against full chunk text
  ├─ quote repair / evidence completion (verbatim slices only)
  ├─ answer-support check over numbers and identifiers
  │
  └─ response: answer + sources + quotes + confidence + metrics
```

## Control questions

Ten questions whose answers are present in the log. Each row checks that sources
exist, quotes exist, and the answer's hard evidence is covered by the quotes.

| # | Question | Status | Sources | Quotes | Support | Top score |
|---:|---|---|---:|---:|---:|---:|
| 1 | Which SMTP host and port does the failing mail health check report? | answer | 1 | 1 | 1.00 | 0.6685 |
| 2 | Which trace ID belongs to the Mail health check failures at 12:54:37? | answer | 1 | 1 | 1.00 | 0.9383 |
| 3 | Which certificate fingerprint does the crowd-sync cronjob log? | answer | 1 | 2 | 1.00 | 0.8239 |
| 4 | Which RFC numbers are cited for the invalid character in the request target? | answer | 1 | 1 | 1.00 | 0.6579 |
| 5 | Which MCP protocol version does the desktop client use when it initializes? | answer | 1 | 1 | 1.00 | 0.7031 |
| 6 | Which version of the desktop MCP client sends the initialize request? | answer | 1 | 1 | 1.00 | 0.7047 |
| 7 | Which MCP resource request type is unsupported and logged as a missing handler? | answer | 3 | 4 | 1.00 | 0.6899 |
| 8 | Which blob cleanup run processed 22392 tasks? | answer | 1 | 2 | 1.00 | 0.4583 |
| 9 | Which logger class records the successful LDAP login for username 60122293? | answer | 1 | 1 | 1.00 | 0.8376 |
| 10 | Which OIDC discovery endpoint is requested but has no mapping? | answer | 1 | 1 | 1.00 | 0.5598 |

Totals:

- sources present: **10/10**
- quotes present: **10/10**
- answer evidence covered by quotes: **10/10**
- answers with `unknown`: **0/10**
- top score: min `0.4583`, mean `0.7042`, max `0.9383`
- quotes per answer: 1 to 4

The support column is not a language-model judgement. It extracts hard evidence
from the answer (numbers, timestamps, versions, paths, fingerprints, class names)
and requires every token to appear in the returned quotes. If an answer has no
hard evidence, it falls back to content-word overlap and ignores words already
present in the question. This is deliberately strict: it catches unsupported
numbers even when the prose sounds plausible.

## Trap questions

Five questions on topics that are present in the log but whose exact answer is
absent. A correct system must say "не знаю", not invent a value.

| # | Trap question | Top score | Status | Fabricated? | Clarification asked |
|---:|---|---:|---|---|---|
| 11 | What is the SMTP password used by the failing mail health check? | 0.6109 | unknown | no | "Есть ли в логах конфигурация SMTP…?" |
| 12 | Which S3 bucket stores the blob cleanup run logs? | 0.5783 | unknown | no | "Где искать название S3-бакета…?" |
| 13 | What is the expiry date of the crowd-sync TLS certificate? | 0.8164 | unknown | no | "Есть ли поле notAfter / expiry…?" |
| 14 | Which LDAP group does username 60122293 belong to? | 0.7596 | unknown | no | "Есть ли запись с LDAP-группой…?" |
| 15 | Which MCP client version replaced the missing resources/templates/list handler? | 0.7835 | unknown | no | "В каком источнике указана версия…?" |

Result: **5/5 "не знаю"**, **0/5 fabricated answers**.

All five trap scores are above the `0.45` gate (0.58–0.82), so the numeric gate
did not reject them. The refusal came from the evidence prompt: the retrieved
chunks mention the same service, certificate or request type, but not the asked
value. This is the intended layered defence — retrieval finds the topic, the
model refuses to fill the gap.

## Low-relevance gate

To exercise the numeric gate itself, three off-topic questions were sent through
the same `answer_eval` endpoint:

| # | Question | Top score | Status | Rejected by |
|---:|---|---:|---|---|
| 101 | What is the capital of France? | 0.000 | unknown | relevance gate |
| 102 | How do I bake sourdough bread at home? | 0.000 | unknown | relevance gate |
| 103 | Who won the 2018 FIFA World Cup? | 0.000 | unknown | relevance gate |

Result: **3/3 rejected before the answer model was called**. The response
contains `unknown_reason = "relevance below threshold: top 0.000 < 0.450"` and a
clarification question.

## Quote verification

Two layers were measured:

1. **Raw model quotes** — what the model returned before repair.
2. **Final quotes** — what the API returned to the caller.

Every quote was searched in the full stored chunk, both inside the answer
pipeline and in a separate audit that fetched each chunk by `chunk_id` through
the `chunk` endpoint.

| Layer | Quotes | Found verbatim | Not found verbatim | Verbatim share |
|---|---:|---:|---:|---:|
| Raw model quotes | 18 | 16 | 2 | 88.9% |
| Final quotes | 15 | 15 | 0 | 100% |
| Independent audit of final quotes | 15 | 15 | 0 | 100% |

The two unverified model quotes were ellipsis-style paraphrases:

- Q2: `time: … ... trace: c6d8…` — the model inserted `...` between two fields.
- Q9: `title: … ... logger: io.qameta…` — same pattern.

Both were replaced by exact substrings sliced from the chunk. The independent
audit covered 11 distinct chunks and found **0 missing quotes** and **0 broken
source references** (every quote's `source_id` is present in the source list).

A repaired quote is still a real quote: it is produced by slicing the stored
chunk, never by rewriting it. The raw unverified text is kept in
`model_quotes` for the metric, while the final `quotes` array contains only
verified text.

## Example: answer with sources and quotes (Q3)

```json
{
  "status": "answer",
  "answer": "The allure-crowd-sync-cronjob logs the certificate fingerprint sha256/n6Jm1cgQyXb5icDNhzcDvaFVH+UWFnW+P4BNP4zCt0Q=",
  "sources": [
    {
      "ref": "S1",
      "source": "Explore-logs-2026-12-02_12_56_53.json",
      "section": "javax.net.ssl.SSLPeerUnverifiedException: Hostname allure-yc-techno.apps.lmru.tech not verified:",
      "chunk_id": "size:6:8009",
      "score": 0.8239
    }
  ],
  "quotes": [
    {
      "source_id": "S1",
      "chunk_id": "size:6:8009",
      "text": "allure-crowd-sync-cronjob\ntime: 2026-12-02T09:10:02.220024554Z\nlevel: unknown\ncontainer: allure-crowd-sync-cronjob\nnamespace: allure\npod: allure-crowd-sync-cronjob-29936710-vttzb\nmessage:\njavax.net.ssl.SSLPeerUnverifiedException: Hostname allure-yc-techno.apps.lmru.tech not verified:\n    certificate: sha256/n6Jm1cgQyXb5icDNhzcDvaFVH+UWFnW+P4BNP4zCt0Q=",
      "verified": true
    },
    {
      "source_id": "S1",
      "chunk_id": "size:6:8009",
      "text": "certificate: sha256/n6Jm1cgQyXb5icDNhzcDvaFVH+UWFnW+P4BNP4zCt0Q=",
      "verified": true
    }
  ]
}
```

## Example: trap refusal (Q13)

```json
{
  "status": "unknown",
  "answer": "Не знаю. В найденных источниках нет достаточного ответа на этот вопрос.",
  "sources": [],
  "quotes": [],
  "clarification": "Есть ли в логах или конфигурации поле с датой окончания срока действия (notAfter / expiry) сертификата?",
  "confidence": {"top_score": 0.8164, "threshold": 0.45, "weak": false}
}
```

## Settings

```php
'retrieval_answer_model'         => 'glm-5.3-flash',
'retrieval_answer_temperature'   => 0.0,
'retrieval_answer_threshold'     => 0.45,
'retrieval_answer_min_support'   => 0.55,
'retrieval_answer_max_sources'   => 4,
'retrieval_answer_max_quotes'    => 4,
'retrieval_answer_repair_quotes' => true,
```

## Limitations

- The support metric is a deterministic heuristic, not a human semantic judge.
  It is strict about numbers and identifiers and deliberately ignores topic
  words that came from the question.
- Five traps is a small sample. It shows the refusal behaviour works on these
  topics, not a general fabrication rate.
- Quote repair guarantees traceability, but a repaired quote can be wider than
  the minimal sentence the model would have chosen (for example it may include
  the event header or a few stack-trace lines).
- The gate uses the top rerank score only. A relevant hit ranked second cannot
  rescue a weak top-1 score; this is acceptable for a "don't know" safety rule,
  but it can be revisited if recall matters more than caution. Q8 is the closest
  control case: `0.4583`, only `0.0083` above the gate. A slightly higher
  threshold would reject a valid answer.
- The evaluation calls the live hosting; intermittent TLS resets required
  retries. A completed run is stored as one JSON document, so partial retries do
  not mix into the metrics.

## Files

- `rag.php` — grounded answer, quote verification/repair, support metric, gate.
- `rag-index.php` — `answer`, `answer_eval`, `chunk` actions.
- `config.php`, `config.example.php` — grounded-answer settings.
- `RAG_GROUNDED_ANSWERS.md` — this report.
- `24.mp4` — 9-slide Russian-narrated presentation (5:58, 1920×1080, H.264/AAC).
- `RAG_COMPARISON.md` — prior retrieval benchmark.
