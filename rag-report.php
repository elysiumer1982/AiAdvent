<?php
declare(strict_types=1);

// Token-protected comparison report for the two RAG indexes.
// Add ?format=json for the raw comparison, or use rag-index.php?action=compare.

$cfg = require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
require __DIR__ . '/rag.php';

$rag = rag_config($cfg);
if (!rag_token_ok($rag)) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Unauthorized. Add the rag.token value as ?token= or X-Rag-Token.\n";
    exit;
}

header('X-Robots-Tag: noindex');
set_time_limit(300);
ini_set('memory_limit', '512M');

function rag_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rag_fmt_int(int $value): string
{
    return number_format($value);
}

function rag_fmt_pct(float $value): string
{
    return number_format($value, 1) . '%';
}

try {
    $pdo = db_connect($cfg);
    rag_db($pdo);
    $compare = rag_compare($pdo);
    $runs = [];
    $distinct = [];
    $vectors = [];
    foreach (RAG_STRATEGIES as $strategy) {
        $run = rag_latest_run($pdo, $strategy);
        if ($run === null) {
            continue;
        }
        $runs[$strategy] = $run;
        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT message_sha1) FROM rag_chunks WHERE run_id = ? AND message_sha1 IS NOT NULL');
        $stmt->execute([(int)$run['id']]);
        $distinct[$strategy] = (int)$stmt->fetchColumn();
        $vstmt = $pdo->prepare('SELECT COUNT(*) FROM rag_embeddings WHERE run_id = ?');
        $vstmt->execute([(int)$run['id']]);
        $vectors[$strategy] = (int)$vstmt->fetchColumn();
    }

    if (($_GET['format'] ?? '') === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        $samples = [];
        foreach ($runs as $strategy => $run) {
            $samples[$strategy] = rag_samples($pdo, $run, [1, 100, 1000]);
        }
        echo json_encode(
            ['compare' => $compare, 'distinct_messages' => $distinct, 'embedding_vectors' => $vectors, 'samples' => $samples],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ) . "\n";
        exit;
    }

    $searchResult = null;
    $searchError = null;
    $searchStrategy = (string)($_GET['strategy'] ?? ($rag['retrieval_strategy'] ?? 'size'));
    $searchMode = (string)($_GET['mode'] ?? ($rag['retrieval_mode'] ?? 'hybrid'));
    if (!in_array($searchMode, ['vector', 'filter', 'hybrid', 'rewrite'], true)) {
        $searchMode = 'hybrid';
    }
    $searchCandidates = max(1, min(100, (int)($_GET['candidates'] ?? ($rag['retrieval_candidates'] ?? 20))));
    $searchQuery = trim((string)($_GET['q'] ?? ''));
    if ($searchQuery !== '' && isset($runs[$searchStrategy])) {
        try {
            $searchResult = rag_search($pdo, $runs[$searchStrategy], $searchQuery, $rag, (string)$cfg['key'], (int)($_GET['k'] ?? 5), $cfg, 180, [
                'mode' => $searchMode,
                'candidates' => $searchCandidates,
            ]);
        } catch (Throwable $e) {
            $searchError = $e->getMessage();
        }
    }

    $samples = [];
    foreach ($runs as $strategy => $run) {
        $samples[$strategy] = rag_samples($pdo, $run, [1, 100, 1000]);
    }

    $metrics = [
        'status' => static fn(array $r): string => (string)$r['status'],
        'chunks' => static fn(array $r): string => rag_fmt_int((int)$r['chunk_count']),
        'avg_chars' => static fn(array $r): string => rag_fmt_int((int)round((int)$r['total_chars'] / max(1, (int)$r['chunk_count']))),
        'median_chars' => static fn(array $r): string => rag_fmt_int((int)$r['p50_chars']),
        'p95_chars' => static fn(array $r): string => rag_fmt_int((int)$r['p95_chars']),
        'max_chars' => static fn(array $r): string => rag_fmt_int((int)$r['max_chars']),
        'total_chars' => static fn(array $r): string => rag_fmt_int((int)$r['total_chars']),
        'start_cut' => static fn(array $r): string => rag_fmt_int((int)$r['start_cut_chunks']) . ' (' . rag_fmt_pct((int)$r['chunk_count'] > 0 ? (int)$r['start_cut_chunks'] / (int)$r['chunk_count'] * 100 : 0) . ')',
        'end_cut' => static fn(array $r): string => rag_fmt_int((int)$r['end_cut_chunks']) . ' (' . rag_fmt_pct((int)$r['chunk_count'] > 0 ? (int)$r['end_cut_chunks'] / (int)$r['chunk_count'] * 100 : 0) . ')',
        'any_cut' => static fn(array $r): string => rag_fmt_int((int)$r['any_cut_chunks']) . ' (' . rag_fmt_pct((int)$r['chunk_count'] > 0 ? (int)$r['any_cut_chunks'] / (int)$r['chunk_count'] * 100 : 0) . ')',
        'word_cut' => static fn(array $r): string => rag_fmt_int((int)$r['word_cut_chunks']) . ' (' . rag_fmt_pct((int)$r['chunk_count'] > 0 ? (int)$r['word_cut_chunks'] / (int)$r['chunk_count'] * 100 : 0) . ')',
        'no_context' => static fn(array $r): string => rag_fmt_int((int)$r['no_context_chunks']) . ' (' . rag_fmt_pct((int)$r['chunk_count'] > 0 ? (int)$r['no_context_chunks'] / (int)$r['chunk_count'] * 100 : 0) . ')',
        'embedded' => static fn(array $r): string => rag_fmt_int((int)$r['embedded_count']) . ' / ' . rag_fmt_int((int)$r['chunk_count']),
        'api_tokens' => static fn(array $r): string => rag_fmt_int((int)$r['api_tokens']),
        'embedding' => static fn(array $r): string => (string)$r['embedding_model'] . ' · ' . (int)$r['embedding_dim'] . 'd',
        'created' => static fn(array $r): string => (string)$r['created_at'] . ' UTC',
        'finished' => static fn(array $r): string => $r['finished_at'] === null ? '—' : (string)$r['finished_at'] . ' UTC',
    ];
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'RAG report failed: ' . $e->getMessage() . "\n";
    exit;
}

$token = rag_h((string)$rag['token']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>RAG chunking comparison</title>
<style>
:root{--bg:#0f1115;--panel:#171a21;--weak:#1e222b;--border:#2b313d;--text:#e6e6e6;--muted:#9aa4b2;--accent:#7aa2f7;--green:#9ece6a;--red:#f7768e;--amber:#e0af68}
*{box-sizing:border-box}
body{margin:0;padding:28px;background:var(--bg);color:var(--text);font:15px/1.55 system-ui,Segoe UI,Roboto,sans-serif}
h1{margin:0 0 6px;font-size:26px}
h2{margin:34px 0 12px;font-size:19px;color:var(--accent)}
p{margin:6px 0}
.muted{color:var(--muted)}
.small{font-size:13px}
.wrap{max-width:1180px;margin:0 auto}
.panel{background:var(--panel);border:1px solid var(--border);border-radius:8px;padding:18px 20px;margin:16px 0}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
.card{background:var(--weak);border:1px solid var(--border);border-radius:8px;padding:14px 16px}
.card .big{font-size:24px;font-weight:700;margin-top:4px}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{padding:9px 10px;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
th{color:var(--muted);font-weight:600;font-size:13px;text-transform:uppercase;letter-spacing:.04em}
td.num{font-variant-numeric:tabular-nums;white-space:nowrap}
.bad{color:var(--red)}
.good{color:var(--green)}
.warn{color:var(--amber)}
code,pre{font-family:ui-monospace,SFMono-Regular,Consolas,monospace}
pre{white-space:pre-wrap;word-break:break-word;background:#0b0d11;border:1px solid var(--border);border-radius:6px;padding:10px 12px;font-size:12.5px;max-height:240px;overflow:auto}
details{margin:10px 0;border:1px solid var(--border);border-radius:6px;background:var(--weak)}
summary{cursor:pointer;padding:9px 12px;color:var(--muted)}
details[open] summary{border-bottom:1px solid var(--border)}
.detail-body{padding:10px 12px}
.badge{display:inline-block;border:1px solid var(--border);border-radius:999px;padding:1px 8px;font-size:11.5px;margin:0 6px 4px 0;color:var(--muted)}
.badge.ok{color:var(--green);border-color:#3d5a32}
.badge.bad{color:var(--red);border-color:#5c2b36}
.badge.warn{color:var(--amber);border-color:#5a4a26}
.bar{height:10px;border-radius:999px;background:#2b313d;overflow:hidden;margin-top:5px}
.bar > span{display:block;height:100%;background:var(--accent)}
.bar.red > span{background:var(--red)}
.bar.green > span{background:var(--green)}
form.search{display:flex;gap:10px;flex-wrap:wrap;align-items:end}
label{display:flex;flex-direction:column;gap:4px;font-size:12px;color:var(--muted)}
input,select{background:#0b0d11;color:var(--text);border:1px solid var(--border);border-radius:5px;padding:8px 10px;font:inherit;min-width:90px}
input[name=q]{min-width:380px}
button{background:var(--accent);color:#0b0d11;border:0;border-radius:5px;padding:9px 16px;font:inherit;font-weight:700;cursor:pointer}
.result{border-top:1px solid var(--border);padding:12px 0}
.result:first-of-type{border-top:0}
.score{font-variant-numeric:tabular-nums;color:var(--accent);font-weight:700}
.foot{color:var(--muted);font-size:12.5px;margin-top:26px}
</style>
</head>
<body>
<div class="wrap">
<h1>RAG chunking comparison</h1>
<p class="muted">Discover export · <?= rag_h($compare['source']['file'] ?? 'not indexed') ?> ·
<?= rag_fmt_int((int)($compare['source']['rows'] ?? 0)) ?> rows ·
<?= rag_fmt_int((int)($compare['source']['bytes'] ?? 0)) ?> bytes ·
generated <?= rag_h($compare['generated_at'] ?? '') ?></p>

<div class="grid">
<?php foreach (['size', 'structure'] as $strategy): ?>
  <?php if (isset($compare['strategies'][$strategy])): $s = $compare['strategies'][$strategy]; ?>
  <div class="card">
    <div class="muted small"><?= $strategy === 'size' ? 'By size (fixed windows + overlap)' : 'By structure (one chunk per CSV event)' ?></div>
    <div class="big"><?= rag_fmt_int((int)$s['chunks']) ?> chunks</div>
    <div class="muted small">avg <?= rag_fmt_int((int)$s['avg_chars']) ?> chars · <?= rag_fmt_pct((float)$s['any_cut_pct']) ?> cut · <?= rag_fmt_pct((float)$s['no_context_pct']) ?> no context</div>
    <div class="bar <?= $strategy === 'size' ? 'red' : 'green' ?>"><span style="width:<?= max(2, min(100, (float)$s['any_cut_pct'])) ?>%"></span></div>
  </div>
  <?php endif; ?>
<?php endforeach; ?>
</div>

<h2>Measured comparison</h2>
<div class="panel">
<table>
<thead><tr><th>Metric</th><th>By size</th><th>By structure</th></tr></thead>
<tbody>
<?php foreach ($metrics as $label => $fn): ?>
<tr>
  <td><?= rag_h(ucfirst(str_replace('_', ' ', $label))) ?></td>
  <?php foreach (['size', 'structure'] as $strategy): ?>
    <td class="num">
      <?= isset($runs[$strategy]) ? rag_h($fn($runs[$strategy])) : '—' ?>
    </td>
  <?php endforeach; ?>
</tr>
<?php endforeach; ?>
<tr>
  <td>Distinct messages</td>
  <td class="num">—</td>
  <td class="num"><?= isset($distinct['structure']) ? rag_fmt_int($distinct['structure']) : '—' ?></td>
</tr>
<tr>
  <td>Embedding vectors</td>
  <?php foreach (['size', 'structure'] as $strategy): ?>
    <td class="num"><?= isset($vectors[$strategy]) ? rag_fmt_int($vectors[$strategy]) : '—' ?></td>
  <?php endforeach; ?>
</tr>
</tbody>
</table>
<p class="small muted">End cut = the chunk boundary falls inside an event before that event ends.
No context = the chunk starts inside an event, so its leading fragment has no title/service/timestamp header.
Mid-word = the boundary splits a word. Structure chunks repeat the header if an oversized event is split.
Embedding vectors are deduplicated per run: the structure index stores one vector per distinct event signature (and per part when an event is split) and reuses it across all matching event chunks.</p>
</div>

<h2>10-question retrieval benchmark</h2>
<div class="panel">
<p class="small muted">Same 10 questions, <code>k=5</code>, <code>candidates=20</code>, both indexes. A marker hit means the retrieved context contains the exact answer marker (trace ID, fingerprint, RFC number, version, class name, count or endpoint). Junk means a retrieved chunk without the marker. The <strong>size + hybrid</strong> configuration wins: 10/10 hits, 15 junk chunks and 44k context chars.</p>
<table>
<thead><tr><th>Index</th><th>Mode</th><th>Marker hits</th><th>Top-1 hit</th><th>Junk chunks</th><th>Context chars</th></tr></thead>
<tbody>
<tr><td>size</td><td>vector</td><td class="num">9/10</td><td class="num">5/10</td><td class="num">24</td><td class="num">49,652</td></tr>
<tr><td>size</td><td>filter</td><td class="num">9/10</td><td class="num">7/10</td><td class="num">21</td><td class="num">48,128</td></tr>
<tr class="good"><td><strong>size</strong></td><td><strong>hybrid</strong></td><td class="num"><strong>10/10</strong></td><td class="num">8/10</td><td class="num"><strong>15</strong></td><td class="num"><strong>44,032</strong></td></tr>
<tr><td>size</td><td>rewrite</td><td class="num">10/10</td><td class="num">8/10</td><td class="num">15</td><td class="num">44,032</td></tr>
<tr><td>structure</td><td>vector</td><td class="num">10/10</td><td class="num">8/10</td><td class="num">32</td><td class="num">98,001</td></tr>
<tr><td>structure</td><td>filter</td><td class="num">10/10</td><td class="num">8/10</td><td class="num">22</td><td class="num">88,697</td></tr>
<tr><td>structure</td><td>hybrid</td><td class="num">10/10</td><td class="num">8/10</td><td class="num">22</td><td class="num">84,310</td></tr>
<tr><td>structure</td><td>rewrite</td><td class="num">10/10</td><td class="num">9/10</td><td class="num">20</td><td class="num">77,417</td></tr>
</tbody>
</table>
<p class="small muted">Structure chunks average 5.1k chars, so a retrieved chunk often contains several unrelated facts; vector-only still scores 10/10 but leaves 32 junk chunks and 98k chars. The size index uses 1k windows, exposes the vector miss on the exact count <code>22392</code> (9/10), and lexical search recovers it (10/10). Filtering alone cannot recover it because the chunk never enters the vector candidate set.</p>
</div>

<h2>Per-question result (hybrid)</h2>
<div class="panel">
<table>
<thead><tr><th>#</th><th>Question</th><th>Marker</th><th>size hybrid</th><th>structure hybrid</th></tr></thead>
<tbody>
<tr><td class="num">1</td><td>Which SMTP host and port does the failing mail health check report?</td><td><code>massmail.lmru.tech, port: 25</code></td><td class="good">hit · 0 junk · 5,120 chars</td><td>hit · 4 junk · 27,975 chars</td></tr>
<tr><td class="num">2</td><td>Which trace ID belongs to the Mail health check failures at 12:54:37?</td><td><code>c6d8a7ffa306c8445fa401e4f7a32372</code></td><td class="good">hit · 4 junk · 5,120 chars</td><td class="good">hit · 0 junk · 27,975 chars</td></tr>
<tr><td class="num">3</td><td>Which certificate fingerprint does the crowd-sync cronjob log?</td><td><code>sha256/n6Jm1cgQyXb5icDNhzcDvaFVH+UWFnW+P4BNP4zCt0Q=</code></td><td class="good">hit · 0 junk · 5,120 chars</td><td>hit · 3 junk · 4,650 chars</td></tr>
<tr><td class="num">4</td><td>Which RFC numbers are cited for the invalid character in the request target?</td><td><code>RFC 7230 and RFC 3986</code></td><td class="good">hit · 4 junk · 5,120 chars</td><td>hit · 3 junk · 2,766 chars</td></tr>
<tr><td class="num">5</td><td>Which MCP protocol version does the desktop client use when it initializes?</td><td><code>Protocol: 2025-11-25</code></td><td class="good">hit · 0 junk · 5,120 chars</td><td class="good">hit · 0 junk · 4,576 chars</td></tr>
<tr><td class="num">6</td><td>Which version of the desktop MCP client sends the initialize request?</td><td><code>version=2.0.22</code></td><td class="good">hit · 2 junk · 5,120 chars</td><td>hit · 4 junk · 4,576 chars</td></tr>
<tr><td class="num">7</td><td>Which MCP resource request type is unsupported and logged as a missing handler?</td><td><code>resources/templates/list</code></td><td class="good">hit · 4 junk · 5,120 chars</td><td>hit · 4 junk · 3,522 chars</td></tr>
<tr><td class="num">8</td><td>Which blob cleanup run processed 22392 tasks?</td><td><code>22392 blob remove tasks processed</code></td><td class="good">hit · 0 junk · 1,024 chars</td><td class="good">hit · 0 junk · 368 chars</td></tr>
<tr><td class="num">9</td><td>Which logger class records the successful LDAP login for username 60122293?</td><td><code>io.qameta.allure.uaa.authentication.ldap.LdapAuthenticationApiHandler</code></td><td class="good">hit · 1 junk · 2,048 chars</td><td class="good">hit · 0 junk · 403 chars</td></tr>
<tr><td class="num">10</td><td>Which OIDC discovery endpoint is requested but has no mapping?</td><td><code>/api/mcp/.well-known/openid-configuration</code></td><td class="good">hit · 0 junk · 5,120 chars</td><td>hit · 4 junk · 7,499 chars</td></tr>
</tbody>
</table>
<p class="small muted">Query rewriting ties hybrid on the size index (10/10, 15 junk, 44k chars) but adds a model call, so <code>retrieval_mode=hybrid</code> remains the default. The rewrite variant improves structure top-1 from 8/10 to 9/10 and cuts its context to 77k chars, which is still larger than size hybrid.</p>
</div>

<h2>Sample chunks</h2>
<?php foreach (['size', 'structure'] as $strategy): ?>
  <?php if (!isset($samples[$strategy])) continue; ?>
  <h3 class="muted"><?= $strategy === 'size' ? 'By size' : 'By structure' ?></h3>
  <?php foreach ($samples[$strategy] as $sample): ?>
    <details>
      <summary>#<?= (int)$sample['chunk_index'] ?> · <?= rag_fmt_int((int)$sample['content_chars']) ?> chars
        · <?= rag_h($sample['title'] ?: 'no title') ?>
        <?php if ((int)$sample['has_context'] === 0): ?><span class="badge bad">no context</span><?php else: ?><span class="badge ok">context</span><?php endif; ?>
        <?php if ((int)$sample['start_cuts_event'] === 1): ?><span class="badge warn">starts mid-event</span><?php endif; ?>
        <?php if ((int)$sample['end_cuts_event'] === 1): ?><span class="badge warn">ends mid-event</span><?php endif; ?>
        <?php if ((int)$sample['cuts_word'] === 1): ?><span class="badge bad">cuts word</span><?php endif; ?>
      </summary>
      <div class="detail-body">
        <p class="small muted">row <?= rag_h($sample['doc_row'] ?? '—') ?> · part <?= (int)$sample['part_index'] ?>/<?= (int)$sample['parts_total'] ?> · <?= rag_h($sample['project'] ?: '') ?></p>
        <pre><?= rag_h($sample['content']) ?></pre>
      </div>
    </details>
  <?php endforeach; ?>
<?php endforeach; ?>

<h2>Search the index</h2>
<div class="panel">
<form class="search" method="get" action="">
  <input type="hidden" name="token" value="<?= $token ?>">
  <label>Strategy
    <select name="strategy">
      <option value="structure"<?= $searchStrategy === 'structure' ? ' selected' : '' ?>>structure</option>
      <option value="size"<?= $searchStrategy === 'size' ? ' selected' : '' ?>>size</option>
    </select>
  </label>
  <label>Mode
    <select name="mode">
      <?php foreach (['vector', 'filter', 'hybrid', 'rewrite'] as $mode): ?>
        <option value="<?= $mode ?>"<?= $searchMode === $mode ? ' selected' : '' ?>><?= $mode ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Query
    <input type="text" name="q" value="<?= rag_h($searchQuery) ?>" placeholder="e.g. 22392 blob remove tasks processed">
  </label>
  <label>Results
    <input type="number" name="k" min="1" max="20" value="<?= (int)($_GET['k'] ?? 5) ?>">
  </label>
  <label>Candidates
    <input type="number" name="candidates" min="1" max="100" value="<?= $searchCandidates ?>">
  </label>
  <button type="submit">Search</button>
</form>
<?php if ($searchError !== null): ?>
  <p class="bad"><?= rag_h($searchError) ?></p>
<?php elseif ($searchResult !== null): ?>
  <p class="small muted"><?= rag_fmt_int(count($searchResult['results'])) ?> result(s) from the <?= rag_h($searchResult['strategy']) ?> index
    · mode <strong><?= rag_h($searchResult['mode'] ?? $searchMode) ?></strong>
    · search query <code><?= rag_h($searchResult['search_query'] ?? $searchQuery) ?></code>
    · <?= (int)($searchResult['candidates'] ?? $searchCandidates) ?> candidates
    (vector <?= (int)($searchResult['vector_candidates'] ?? 0) ?>, lexical <?= (int)($searchResult['lexical_candidates'] ?? 0) ?>)</p>
  <?php if (!empty($searchResult['rewritten_query'])): ?>
    <p class="small muted">rewritten query: <code><?= rag_h($searchResult['rewritten_query']) ?></code></p>
  <?php endif; ?>
  <?php foreach ($searchResult['results'] as $result): ?>
    <div class="result">
      <p><span class="score"><?= rag_h(number_format((float)$result['score'], 4)) ?></span>
        · vector <?= rag_h(number_format((float)($result['vector_score'] ?? 0), 4)) ?>
        · lexical <?= rag_h(number_format((float)($result['lexical_score'] ?? 0), 4)) ?>
        · coverage <?= rag_h(number_format((float)($result['coverage'] ?? 0), 2)) ?>
        · exact <?= (int)($result['exact_hits'] ?? 0) ?>
        <?php foreach (($result['sources'] ?? []) as $source): ?>
          <span class="badge <?= $source === 'vector' ? 'ok' : 'warn' ?>"><?= rag_h($source) ?></span>
        <?php endforeach; ?>
        <?php if ((int)$result['occurrences'] > 1): ?><span class="badge">×<?= rag_fmt_int((int)$result['occurrences']) ?></span><?php endif; ?>
        <?php if (!$result['has_context']): ?><span class="badge bad">no context</span><?php endif; ?>
        <?php if ($result['cuts_event']): ?><span class="badge warn">cut</span><?php endif; ?>
      </p>
      <p class="small muted"><?= rag_h($result['title'] ?: 'no title') ?>
        · <?= rag_h($result['project'] ?: 'no project') ?>
        · <?= rag_h($result['event_time'] ?: '') ?></p>
      <pre><?= rag_h(mb_substr($result['content'], 0, 600)) ?></pre>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>

<p class="foot">Indexes live in MySQL tables <code>rag_runs</code> and <code>rag_chunks</code> on the app host.
Embeddings are L2-normalised float32 BLOBs (<?= (int)$rag['embedding_dim'] ?> dims) from
<code><?= rag_h($rag['embedding_model']) ?></code>. Search scans the selected run with cosine similarity;
the structure index groups by message hash, so repeated events are returned once with an occurrence count.
Hybrid mode merges cosine candidates with MySQL full-text and exact-identifier matches, then applies the
second-stage reranker and relevance filter. Identifier queries keep only chunks containing the exact
trace ID, fingerprint, count or version string.</p>
</div>
</body>
</html>
