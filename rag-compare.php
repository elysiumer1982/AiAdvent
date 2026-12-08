<?php
declare(strict_types=1);

// Before/after comparison page for the follow-up reconstruction experiment.
// It reads the JSON produced by rag-index.php?action=reconstruct_eval and
// renders the exact target-chunk hit counts for the raw phrase and for the
// reconstructed standalone question.

$cfgFile = __DIR__ . '/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
if (!is_array($cfg)) {
    $cfg = [];
}

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$token = (string)($cfg['rag']['token'] ?? '');
$given = (string)($_GET['token'] ?? '');
$loggedIn = !empty($_SESSION['uid']);
$tokenOk = $token !== '' && hash_equals($token, $given);
if (!$loggedIn && !$tokenOk) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden. Sign in to the chat or pass the RAG token.\n";
    exit;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$file = __DIR__ . '/data/reconstruction_eval.json';
$data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
$eval = is_array($data) && is_array($data['reconstruct_eval'] ?? null)
    ? $data['reconstruct_eval']
    : (is_array($data) ? $data : null);
$cases = is_array($eval['cases'] ?? null) ? $eval['cases'] : [];
$summary = is_array($eval['summary'] ?? null) ? $eval['summary'] : [];
$generated = (string)($eval['generated_at'] ?? '');
$strategy = (string)($eval['strategy'] ?? 'size');
$k = (int)($eval['k'] ?? 5);
$threshold = (float)($eval['threshold'] ?? 0.45);

$scenarios = [];
foreach ($cases as $case) {
    $name = (string)($case['scenario'] ?? 'Scenario');
    if (!isset($scenarios[$name])) {
        $scenarios[$name] = [];
    }
    $scenarios[$name][] = $case;
}

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>RAG follow-up reconstruction — before/after</title>
<style>
:root{
  --bg:hsl(0,9%,7%);--bg-weak:hsl(0,6%,10%);--text:hsl(0,4%,74%);--text-weak:hsl(0,2%,52%);
  --text-strong:hsl(0,15%,95%);--border:hsl(0,3%,28%);--accent:hsl(62,100%,84%);
  --ai:hsl(145,45%,62%);--danger:#ff6b61;--user:hsl(205,75%,68%);
}
*{box-sizing:border-box}
body{margin:0;padding:24px;background:var(--bg);color:var(--text);
  font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace;font-size:14px;line-height:1.5}
h1{font-size:22px;color:var(--text-strong);margin:0 0 4px}
h2{font-size:16px;color:var(--text-strong);margin:26px 0 10px}
h3{font-size:14px;color:var(--text-strong);margin:18px 0 8px}
p{margin:0 0 10px}
a{color:var(--accent);text-decoration:none}
a:hover{text-decoration:underline}
.sub{color:var(--text-weak);font-size:12.5px}
.wrap{max-width:1500px;margin:0 auto}
.cards{display:flex;flex-wrap:wrap;gap:12px;margin:18px 0}
.card{flex:1 1 190px;background:var(--bg-weak);border:1px solid var(--border);border-radius:8px;padding:12px 14px}
.card .label{color:var(--text-weak);font-size:11px;letter-spacing:.06em;text-transform:uppercase}
.card .value{font-size:26px;color:var(--text-strong);font-weight:700;line-height:1.2}
.card.good .value{color:var(--ai)}
.card.bad .value{color:var(--danger)}
.card.accent .value{color:var(--accent)}
.banner{padding:10px 14px;border:1px solid hsl(62,45%,32%);background:hsl(62,30%,9%);
  border-radius:8px;margin:14px 0;color:var(--text)}
.banner strong{color:var(--accent)}
table{width:100%;border-collapse:collapse;background:var(--bg-weak);border:1px solid var(--border);border-radius:8px;overflow:hidden}
th,td{padding:9px 10px;border-bottom:1px solid var(--border);vertical-align:top;text-align:left}
th{color:var(--text-weak);font-size:11px;letter-spacing:.05em;text-transform:uppercase;background:hsl(0,6%,13%)}
tr:last-child td{border-bottom:0}
.q{color:var(--text-strong)}
.full{color:var(--ai)}
.num{font-variant-numeric:tabular-nums;white-space:nowrap}
.hit{color:var(--ai);font-weight:700}
.miss{color:var(--danger);font-weight:700}
.pill{display:inline-block;padding:1px 7px;border-radius:999px;font-size:11px;border:1px solid var(--border);color:var(--text-weak)}
.pill.llm{border-color:hsl(145,35%,35%);color:var(--ai)}
.pill.fallback{border-color:hsl(38,60%,35%);color:hsl(38,88%,66%)}
details{margin-top:8px}
summary{cursor:pointer;color:var(--accent);font-size:12px}
.chunks{margin:6px 0 0;padding:0;list-style:none;font-size:11.5px;color:var(--text-weak)}
.chunks li{margin:2px 0;padding:3px 6px;background:hsl(0,6%,13%);border-radius:4px}
.chunks .cid{color:var(--text-strong)}
.chunks .score{color:var(--text-weak)}
.chunks .hit{color:var(--ai)}
.chunks .miss{color:var(--text-weak)}
.empty{background:var(--bg-weak);border:1px dashed var(--border);border-radius:8px;padding:18px;color:var(--text-weak)}
.note{color:var(--text-weak);font-size:12px;margin-top:18px}
</style>
</head>
<body>
<div class="wrap">
<h1>RAG follow-up reconstruction — before / after</h1>
<p class="sub">Same index, same retrieval settings. For each elliptical follow-up, the raw phrase and the reconstructed standalone question are searched independently; the target chunk is identified by a verbatim marker.</p>

<?php if ($cases === []): ?>
<div class="empty">No evaluation file yet. Run the <code>reconstruct_eval</code> action and upload <code>data/reconstruction_eval.json</code>.</div>
<?php else: ?>
<div class="banner">
<strong>Result:</strong> the needed chunk was found in
<span class="hit"><?= (int)($summary['reconstructed_hits'] ?? 0) ?>/<?= (int)($summary['cases'] ?? 0) ?></span>
reconstructed retrievals versus
<span class="miss"><?= (int)($summary['raw_hits'] ?? 0) ?>/<?= (int)($summary['cases'] ?? 0) ?></span>
raw-phrase retrievals.
<?= (int)($summary['improved'] ?? 0) ?> improved, <?= (int)($summary['regressed'] ?? 0) ?> regressed,
<?= (int)($summary['unchanged_hit'] ?? 0) ?> unchanged hits, <?= (int)($summary['unchanged_miss'] ?? 0) ?> unchanged misses.
</div>

<div class="cards">
<div class="card"><div class="label">Follow-ups</div><div class="value"><?= (int)($summary['cases'] ?? 0) ?></div><div class="sub">target-chunk cases</div></div>
<div class="card bad"><div class="label">Raw phrase</div><div class="value"><?= (int)($summary['raw_hits'] ?? 0) ?>/<?= (int)($summary['cases'] ?? 0) ?></div><div class="sub"><?= number_format((float)($summary['raw_hit_pct'] ?? 0), 1) ?>% recall@<?= $k ?></div></div>
<div class="card good"><div class="label">Reconstructed</div><div class="value"><?= (int)($summary['reconstructed_hits'] ?? 0) ?>/<?= (int)($summary['cases'] ?? 0) ?></div><div class="sub"><?= number_format((float)($summary['reconstructed_hit_pct'] ?? 0), 1) ?>% recall@<?= $k ?></div></div>
<div class="card accent"><div class="label">Improved</div><div class="value"><?= (int)($summary['improved'] ?? 0) ?></div><div class="sub">raw miss → reconstructed hit</div></div>
<div class="card"><div class="label">Reconstructor</div><div class="value"><?= (int)($summary['llm'] ?? 0) ?></div><div class="sub">LLM rewrites · <?= (int)($summary['heuristic'] ?? 0) ?> fallback</div></div>
</div>

<p class="sub">Index: <strong><?= h($strategy) ?></strong> · k=<?= $k ?> · gate threshold <?= number_format($threshold, 3) ?> · generated <?= h($generated) ?></p>

<?php foreach ($scenarios as $scenarioName => $scenarioCases): ?>
<h2><?= h($scenarioName) ?></h2>
<table>
<thead>
<tr>
<th style="width:34px">#</th>
<th style="width:70px">Turn</th>
<th>Raw message</th>
<th>Reconstructed standalone question</th>
<th style="width:78px">Raw top</th>
<th style="width:86px">Raw chunk</th>
<th style="width:78px">Rec. top</th>
<th style="width:92px">Rec. chunk</th>
</tr>
</thead>
<tbody>
<?php foreach ($scenarioCases as $case): ?>
<?php
$raw = is_array($case['raw'] ?? null) ? $case['raw'] : [];
$rec = is_array($case['reconstructed_retrieval'] ?? null) ? $case['reconstructed_retrieval'] : [];
$rawHit = !empty($raw['hit']);
$recHit = !empty($rec['hit']);
$method = (string)($case['method'] ?? '');
$methodClass = $method === 'llm' ? 'llm' : ($method === 'heuristic' ? 'fallback' : '');
?>
<tr>
<td class="num"><?= (int)($case['id'] ?? 0) ?></td>
<td class="num"><?= (int)($case['turn'] ?? 0) ?></td>
<td class="q">&ldquo;<?= h((string)($case['question'] ?? '')) ?>&rdquo;</td>
<td class="full">&ldquo;<?= h((string)($case['reconstructed'] ?? '')) ?>&rdquo;
<span class="pill <?= h($methodClass) ?>"><?= h($method) ?></span>
<?php if (!empty($case['subject'])): ?><div class="sub">subject: <?= h((string)$case['subject']) ?></div><?php endif; ?>
<details>
<summary>top <?= $k ?> chunks</summary>
<ul class="chunks">
<?php foreach ((array)($raw['passages'] ?? []) as $row): ?>
<li><span class="cid"><?= h((string)($row['chunk_id'] ?? '')) ?></span> · score <?= number_format((float)($row['score'] ?? 0), 3) ?> · <?= !empty($row['marker_hit']) ? '<span class="hit">target</span>' : '<span class="miss">not target</span>' ?></li>
<?php endforeach; ?>
</ul>
<div class="sub" style="margin-top:4px">raw retrieval</div>
<ul class="chunks">
<?php foreach ((array)($rec['passages'] ?? []) as $row): ?>
<li><span class="cid"><?= h((string)($row['chunk_id'] ?? '')) ?></span> · score <?= number_format((float)($row['score'] ?? 0), 3) ?> · <?= !empty($row['marker_hit']) ? '<span class="hit">target</span>' : '<span class="miss">not target</span>' ?></li>
<?php endforeach; ?>
</ul>
<div class="sub" style="margin-top:4px">reconstructed retrieval</div>
</details>
</td>
<td class="num"><?= number_format((float)($raw['top_score'] ?? 0), 3) ?></td>
<td class="<?= $rawHit ? 'hit' : 'miss' ?>"><?= $rawHit ? 'found' : 'miss' ?></td>
<td class="num"><?= number_format((float)($rec['top_score'] ?? 0), 3) ?></td>
<td class="<?= $recHit ? 'hit' : 'miss' ?>"><?= $recHit ? 'found' : 'miss' ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endforeach; ?>
<?php endif; ?>

<p class="note">The marker is a verbatim string from the target event (host/port, trace ID, fingerprint, count, client version or resource path). A case counts as a hit when any of the top-<?= $k ?> retrieved chunks contains that marker.</p>
<p class="note"><a href="./">← back to the chat</a></p>
</div>
</body>
</html>
