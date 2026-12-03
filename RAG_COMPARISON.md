# RAG comparison: vector, rerank, hybrid and query rewrite

This report covers the improved retrieval pipeline over the exported Explore log
(`Explore-logs-2026-12-02 12_56_53.json`) and the 10-question benchmark used to
compare the `structure` and `size` indexes.

## Dataset and indexes

The source file is 10.8 MB: 1,001 raw records (533 structured JSON lines and 468
plain stack-trace lines) grouped into 545 events.

| Index | Chunks | Vectors | Embedding tokens | Avg chars | Word cuts | No context | Any event cut |
|---|---:|---:|---:|---:|---:|---:|---:|
| `structure` | 1,969 | 47 | 17,150 | 5,121 | 0.0% | 0.0% | 90.4% |
| `size` | 10,737 | 10,737 | 2,309,627 | 1,024 | 96.3% | 100% | 100% |

Both indexes were built from the same JSON file. `structure` stores one chunk per
event and repeats the metadata header when a long event is split. `size` uses
fixed 1,024-character windows with 128 characters of overlap, so most windows
start or end inside an event and 96.3% cut a word.

Embeddings are `gemini-embedding-2` at 1,536 dimensions. Lexical retrieval uses
the MySQL full-text index `rag_chunks_content_ft` (`MATCH ... AGAINST`) plus
`INSTR` for exact identifiers.

## Pipeline

1. **Candidate retrieval.** Cosine similarity returns the top 20 vector
   candidates. In `hybrid` and `rewrite` modes, MySQL full-text and exact
   substring search return up to 20 lexical candidates.
2. **Second-stage reranker.** Candidates are merged and scored with
   `0.55 * vector + 0.25 * query coverage + 0.10 * lexical + 0.10 * exact`.
   Each exact identifier hit adds up to 0.15. Weak rows are dropped using
   `min_score = 0.45`, `min_vector_score = 0.35` and `strong_score = 0.62`.
3. **Identifier filter.** When the query contains a strong exact term (a count,
   trace ID, fingerprint, timestamp or version string), non-vector modes keep
   only chunks that actually contain that term. This stops semantically similar
   but wrong events from filling the context.
4. **Query rewrite.** `glm-5.3-flash` at temperature 0 rewrites the question into
   a compact search query while preserving identifiers. The prompt also forbids
   merging separate words (`trace ID`, not `traceId`).

Modes compared:

| Mode | What it does |
|---|---|
| `vector` | Cosine candidates only; no filter or rerank. |
| `filter` | Cosine candidates, then the heuristic reranker/filter. |
| `hybrid` | Vector + lexical candidates, then reranker/filter. |
| `rewrite` | Query rewrite, then the same vector + lexical + reranker path. |

## Control questions

The questions target exact values where embeddings are weak: random trace IDs,
a certificate fingerprint, RFC numbers, protocol/client versions, a request
type, a class name, a count, a username and an endpoint path.

| # | Question | Marker |
|---:|---|---|
| 1 | Which SMTP host and port does the failing mail health check report? | `massmail.lmru.tech, port: 25` |
| 2 | Which trace ID belongs to the Mail health check failures at 12:54:37? | `c6d8a7ffa306c8445fa401e4f7a32372` |
| 3 | Which certificate fingerprint does the crowd-sync cronjob log? | `sha256/n6Jm1cgQyXb5icDNhzcDvaFVH+UWFnW+P4BNP4zCt0Q=` |
| 4 | Which RFC numbers are cited for the invalid character in the request target? | `RFC 7230 and RFC 3986` |
| 5 | Which MCP protocol version does the desktop client use when it initializes? | `Protocol: 2025-11-25` |
| 6 | Which version of the desktop MCP client sends the initialize request? | `version=2.0.22` |
| 7 | Which MCP resource request type is unsupported and logged as a missing handler? | `resources/templates/list` |
| 8 | Which blob cleanup run processed 22392 tasks? | `22392 blob remove tasks processed` |
| 9 | Which logger class records the successful LDAP login for username 60122293? | `io.qameta.allure.uaa.authentication.ldap.LdapAuthenticationApiHandler` |
| 10 | Which OIDC discovery endpoint is requested but has no mapping? | `/api/mcp/.well-known/openid-configuration` |

## Results

All runs used `k=5` and `candidates=20`. A **marker hit** means at least one
retrieved chunk contains the exact marker. **Junk** counts retrieved chunks that
do not contain the marker. **Chars** is the total content length placed in the
context.

| Index | Mode | Marker hits | Top-1 hit | Junk chunks | Context chars |
|---|---|---:|---:|---:|---:|
| **size** | **hybrid** | **10/10** | 8/10 | **15** | **44,032** |
| size | rewrite | 10/10 | 8/10 | 15 | 44,032 |
| size | vector | 9/10 | 5/10 | 24 | 49,652 |
| size | filter | 9/10 | 7/10 | 21 | 48,128 |
| structure | vector | 10/10 | 8/10 | 32 | 98,001 |
| structure | filter | 10/10 | 8/10 | 22 | 88,697 |
| structure | hybrid | 10/10 | 8/10 | 22 | 84,310 |
| structure | rewrite | 10/10 | 9/10 | 20 | 77,417 |

### What the numbers show

- **The `size` index wins.** With hybrid search it retrieves the needed chunk on
  all 10 questions, leaves only 15 junk chunks and needs 44k context characters.
  The `structure` hybrid run also reaches 10/10, but needs 84k characters and
  leaves 22 junk chunks.
- **Large structure chunks hide vector misses.** Structure vector-only also
  scores 10/10 because a 5k-character chunk often contains several unrelated
  facts. That is not precision: it leaves 32 junk chunks and 98k characters.
  The 1k `size` windows expose the real embedding miss on the exact count
  `22392` (9/10).
- **Lexical search recovers the exact-number miss.** On `size`, vector-only and
  vector+filter both miss question 8: the chunk containing
  `22392 blob remove tasks processed` never enters the top-20 vector candidate
  set, so reranking cannot recover it. Hybrid search adds it through the exact
  `INSTR` path and the identifier filter keeps it, reaching 10/10.
- **Reranking helps even without lexical search.** On `size`, `filter` improves
  top-1 from 5/10 to 7/10 and reduces junk from 24 to 21. It cannot fix recall
  because it only reorders the vector candidate set.
- **Query rewriting is a tie on the winning index.** On `size`, `rewrite` and
  `hybrid` both score 10/10 with 15 junk and 44k chars. Rewriting costs an extra
  model call and adds latency, so it is not enabled by default. It does improve
  structure top-1 from 8/10 to 9/10 and cuts structure context from 84k to 77k
  characters.

## Per-question result (hybrid)

| # | `size` hybrid | `structure` hybrid |
|---:|---|---|
| 1 | hit · 0 junk · 5,120 chars | hit · 4 junk · 27,975 chars |
| 2 | hit · 4 junk · 5,120 chars | hit · 0 junk · 27,975 chars |
| 3 | hit · 0 junk · 5,120 chars | hit · 3 junk · 4,650 chars |
| 4 | hit · 4 junk · 5,120 chars | hit · 3 junk · 2,766 chars |
| 5 | hit · 0 junk · 5,120 chars | hit · 0 junk · 4,576 chars |
| 6 | hit · 2 junk · 5,120 chars | hit · 4 junk · 4,576 chars |
| 7 | hit · 4 junk · 5,120 chars | hit · 4 junk · 3,522 chars |
| 8 | hit · 0 junk · 1,024 chars | hit · 0 junk · 368 chars |
| 9 | hit · 1 junk · 2,048 chars | hit · 0 junk · 403 chars |
| 10 | hit · 0 junk · 5,120 chars | hit · 4 junk · 7,499 chars |

`size` is more consistent: it returns compact windows and often exactly one
chunk for identifier questions. `structure` can be extremely compact when the
matching event is small (questions 8 and 9), but its long events dominate the
context for questions such as 1 and 2.

## Reproduction

The batch endpoint is `POST /ai/rag-index.php?action=eval` with the
`X-Rag-Token` header and a JSON body:

```json
{
  "questions": [
    {"id": 1, "question": "Which SMTP host and port does the failing mail health check report?", "marker": "massmail.lmru.tech, port: 25"}
  ],
  "strategies": ["structure", "size"],
  "modes": ["vector", "filter", "hybrid", "rewrite"],
  "k": 5,
  "candidates": 20
}
```

The response contains `eval.results` with `marker_hit`, `junk`, `chars`,
`search_query`, `vector_candidates`, `lexical_candidates` and per-result
`score`, `vector_score`, `lexical_score`, `coverage`, `exact_hits` and
`sources`. Query embeddings and rewrites are cached within the request.

The same table and a live search form are rendered by
`rag-report.php?token=...`; the form now exposes the four modes and the
candidate count.

## Recommended configuration

```php
'retrieval_strategy' => 'size',
'retrieval_mode' => 'hybrid',
'retrieval_k' => 5,
'retrieval_candidates' => 20,
'retrieval_min_score' => 0.45,
'retrieval_min_vector_score' => 0.35,
'retrieval_strong_score' => 0.62,
'retrieval_vector_weight' => 0.55,
'retrieval_coverage_weight' => 0.25,
'retrieval_lexical_weight' => 0.10,
'retrieval_exact_weight' => 0.10,
'retrieval_rewrite' => false,
```

`rewrite` remains available as an explicit mode. Enable it by setting
`retrieval_mode => 'rewrite'` or passing `mode=rewrite` to the search API.
