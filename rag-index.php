<?php
declare(strict_types=1);

// Token-protected RAG indexing endpoint.
//
// GET  ?action=status
// GET  ?action=compare
// GET  ?action=samples&strategy=size|structure&indexes=1,100,1000
// GET  ?action=search&strategy=...&q=...&k=5
// GET  ?action=chunk&chunk_id=size:6:123
// POST ?action=answer  {"question":"...","strategy":"size"}
// POST ?action=answer_eval {"questions":[...],"strategy":"size"}
// POST ?action=prepare&strategy=size|structure
// POST ?action=embed&strategy=...&limit=512
// POST ?action=finalize&strategy=...
// POST ?action=reset&strategy=... (omit strategy to delete both)
//
// The token goes in X-Rag-Token, ?token=, POST token, or a Bearer header.

$cfg = require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
require __DIR__ . '/rag.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$rag = rag_config($cfg);
if (!rag_token_ok($rag)) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized'], JSON_UNESCAPED_SLASHES);
    exit;
}

set_time_limit(800);
ini_set('memory_limit', '512M');

function rag_json(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit;
}

function rag_require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new RuntimeException('This action requires POST.');
    }
}

try {
    $pdo = db_connect($cfg);
    rag_db($pdo);

    $action = (string)($_GET['action'] ?? $_POST['action'] ?? 'status');
    $strategy = (string)($_GET['strategy'] ?? $_POST['strategy'] ?? '');

    switch ($action) {
        case 'status':
            $runs = $pdo->query('SELECT * FROM rag_runs ORDER BY id DESC LIMIT 20')->fetchAll();
            $source = rag_source_path($rag);
            $probe = @fopen($source, 'rb');
            $openError = $probe === false ? (error_get_last()['message'] ?? 'unknown') : null;
            if ($probe !== false) {
                fclose($probe);
            }
            $chunkTotal = (int)$pdo->query('SELECT COUNT(*) FROM rag_chunks')->fetchColumn();
            $embeddedTotal = (int)$pdo->query('SELECT COUNT(*) FROM rag_chunks WHERE embedded = 1')->fetchColumn();
            $vectorTotal = (int)$pdo->query('SELECT COUNT(*) FROM rag_embeddings')->fetchColumn();
            $vectorDone = (int)$pdo->query('SELECT COUNT(*) FROM rag_embeddings WHERE embedded = 1')->fetchColumn();
            $distinct = [];
            foreach ($runs as $runRow) {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(DISTINCT content_sha1) AS content, COUNT(DISTINCT message_sha1) AS messages'
                    . ' FROM rag_chunks WHERE run_id = ?'
                );
                $stmt->execute([(int)$runRow['id']]);
                $d = $stmt->fetch();
                $vec = $pdo->prepare(
                    'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN embedded = 1 THEN 1 ELSE 0 END),0) AS done'
                    . ' FROM rag_embeddings WHERE run_id = ?'
                );
                $vec->execute([(int)$runRow['id']]);
                $v = $vec->fetch();
                $distinct[(int)$runRow['id']] = [
                    'content' => (int)($d['content'] ?? 0),
                    'messages' => (int)($d['messages'] ?? 0),
                    'vectors' => (int)($v['total'] ?? 0),
                    'vectors_done' => (int)($v['done'] ?? 0),
                ];
            }
            rag_json([
                'ok' => true,
                'source' => [
                    'path' => $source,
                    'exists' => is_file($source),
                    'readable' => is_readable($source),
                    'bytes' => is_file($source) ? (int)filesize($source) : 0,
                    'rows' => null,
                    'open_ok' => $probe !== false,
                    'open_error' => $openError,
                    'perms' => is_file($source) ? substr(sprintf('%o', fileperms($source)), -4) : null,
                    'owner' => is_file($source) ? fileowner($source) : null,
                    'php_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
                    'open_basedir' => (string)ini_get('open_basedir'),
                ],
                'embedding' => [
                    'url' => (string)$rag['embedding_url'],
                    'model' => (string)$rag['embedding_model'],
                    'dim' => (int)$rag['embedding_dim'],
                    'batch_size' => (int)$rag['batch_size'],
                ],
                'params' => [
                    'size_chars' => (int)$rag['size_chars'],
                    'overlap_chars' => (int)$rag['overlap_chars'],
                    'structure_max_chars' => (int)$rag['structure_max_chars'],
                ],
                // True when lexical retrieval can use MySQL full-text instead of
                // the slower in-PHP term scan.
                'fulltext' => rag_has_fulltext($pdo),
                'totals' => [
                    'runs' => count($runs),
                    'chunks' => $chunkTotal,
                    'embedded' => $embeddedTotal,
                    'vectors' => $vectorTotal,
                    'vectors_done' => $vectorDone,
                ],
                'distinct' => $distinct,
                'runs' => array_map('rag_run_summary', $runs),
            ]);
            break;

        case 'probe':
            $url = (string)($_GET['url'] ?? $rag['embedding_url']);
            $model = (string)($_GET['model'] ?? $rag['embedding_model']);
            $text = (string)($_GET['text'] ?? 'hello world');
            $extra = [];
            $dim = (int)($_GET['dim'] ?? 0);
            if ($dim > 0) {
                $extra['dimensions'] = $dim;
            }
            $count = max(1, min(256, (int)($_GET['n'] ?? 1)));
            $texts = array_fill(0, $count, $text);
            rag_json(['ok' => true, 'probe' => rag_embed_probe($rag, (string)$cfg['key'], $model, $url, $texts, $extra)]);
            break;

        case 'context':
            // Exercise the exact block the chat prompt gets, without a model call.
            $q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
            if ($q === '') {
                throw new RuntimeException('q is required.');
            }
            $pdo = rag_ensure_db($pdo, $cfg);
            rag_json(['ok' => true, 'context' => rag_context_block($pdo, $cfg, $q)]);
            break;

        case 'chunk':
            // Fetch one chunk by its public id (strategy:run_id:chunk_index).
            // Used by the quote audit to re-check every citation against the
            // exact stored text, independently of the answer builder.
            $chunkId = trim((string)($_GET['chunk_id'] ?? $_POST['chunk_id'] ?? ''));
            if ($chunkId === '') {
                throw new RuntimeException('chunk_id is required.');
            }
            $parts = explode(':', $chunkId);
            if (count($parts) !== 3) {
                throw new RuntimeException('chunk_id must look like size:6:123.');
            }
            $stmt = $pdo->prepare(
                'SELECT run_id, strategy, chunk_index, doc_row, start_offset, end_offset,'
                . ' content, content_chars, content_sha1, title, project, event_time'
                . ' FROM rag_chunks WHERE run_id = ? AND chunk_index = ? LIMIT 1'
            );
            $stmt->execute([(int)$parts[1], (int)$parts[2]]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('chunk not found: ' . $chunkId);
            }
            rag_json(['ok' => true, 'chunk' => $row]);
            break;

        case 'bounds':
            if ($strategy === '') {
                throw new RuntimeException('strategy is required.');
            }
            $run = rag_latest_run($pdo, $strategy);
            if ($run === null) {
                throw new RuntimeException('Prepare the index before embedding it.');
            }
            $stmt = $pdo->prepare(
                'SELECT MIN(id) AS min_id, MAX(id) AS max_id, COUNT(*) AS total,'
                . ' COALESCE(SUM(CASE WHEN embedded = 0 THEN 1 ELSE 0 END),0) AS pending'
                . ' FROM rag_embeddings WHERE run_id = ?'
            );
            $stmt->execute([(int)$run['id']]);
            $b = $stmt->fetch();
            rag_json([
                'ok' => true,
                'run_id' => (int)$run['id'],
                'strategy' => $strategy,
                'min_id' => (int)($b['min_id'] ?? 0),
                'max_id' => (int)($b['max_id'] ?? 0),
                'vectors' => (int)($b['total'] ?? 0),
                'pending' => (int)($b['pending'] ?? 0),
            ]);
            break;

        case 'prepare':
            rag_require_post();
            if ($strategy === '') {
                throw new RuntimeException('strategy is required.');
            }
            rag_json(['ok' => true, 'run' => rag_prepare($pdo, $strategy, $rag)]);
            break;

        case 'embed':
            rag_require_post();
            if ($strategy === '') {
                throw new RuntimeException('strategy is required.');
            }
            $run = rag_latest_run($pdo, $strategy);
            if ($run === null) {
                throw new RuntimeException('Prepare the index before embedding it.');
            }
            $limit = (int)($_GET['limit'] ?? $_POST['limit'] ?? 512);
            $after = (int)($_GET['after'] ?? $_POST['after'] ?? 0);
            $until = (int)($_GET['until'] ?? $_POST['until'] ?? 0);
            $result = rag_embed_pending($pdo, $run, $rag, (string)$cfg['key'], $limit, $cfg, $after, $until);
            $fresh = rag_run_by_id($pdo, (int)$run['id']);
            $result['run'] = $fresh === null ? null : rag_run_summary($fresh);
            rag_json(['ok' => $result['errors'] === [], 'result' => $result]);
            break;

        case 'finalize':
            rag_require_post();
            if ($strategy === '') {
                throw new RuntimeException('strategy is required.');
            }
            $run = rag_latest_run($pdo, $strategy);
            if ($run === null) {
                throw new RuntimeException('No index to finalize.');
            }
            rag_json(['ok' => true, 'run' => rag_finalize($pdo, (int)$run['id'])]);
            break;

        case 'compare':
            rag_json(['ok' => true] + rag_compare($pdo));
            break;

        case 'samples':
            if ($strategy === '') {
                throw new RuntimeException('strategy is required.');
            }
            $run = rag_latest_run($pdo, $strategy);
            if ($run === null) {
                throw new RuntimeException('No index for that strategy.');
            }
            $indexes = (string)($_GET['indexes'] ?? '1,100,1000');
            $list = array_filter(array_map('intval', explode(',', $indexes)), static fn(int $n): bool => $n > 0);
            rag_json([
                'ok' => true,
                'strategy' => $strategy,
                'samples' => rag_samples($pdo, $run, $list === [] ? [1] : $list),
            ]);
            break;

        case 'search':
            if ($strategy === '') {
                throw new RuntimeException('strategy is required.');
            }
            $run = rag_latest_run($pdo, $strategy);
            if ($run === null) {
                throw new RuntimeException('No index for that strategy.');
            }
            $query = (string)($_GET['q'] ?? $_POST['q'] ?? '');
            $k = (int)($_GET['k'] ?? $_POST['k'] ?? 5);
            $mode = (string)($_GET['mode'] ?? $_POST['mode'] ?? '');
            $candidates = (int)($_GET['candidates'] ?? $_POST['candidates'] ?? 0);
            $result = rag_search($pdo, $run, $query, $rag, (string)$cfg['key'], $k, $cfg, 180, [
                'mode' => $mode !== '' ? $mode : (string)($rag['retrieval_mode'] ?? 'hybrid'),
                'candidates' => $candidates > 0 ? $candidates : (int)($rag['retrieval_candidates'] ?? 20),
            ]);
            if (empty($_GET['debug']) && empty($_POST['debug'])) {
                unset($result['query_vector']);
            }
            rag_json(['ok' => true] + $result);
            break;

        case 'rewrite':
            $query = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
            if ($query === '') {
                throw new RuntimeException('q is required.');
            }
            rag_json(['ok' => true, 'rewrite' => rag_rewrite_query(
                $query,
                $rag,
                (string)$cfg['key'],
                (int)($rag['retrieval_rewrite_timeout'] ?? 30)
            )]);
            break;

        case 'answer':
            // One grounded answer: answer + sources + verbatim quotes, or the
            // explicit "I don't know" gate when retrieval is too weak.
            set_time_limit(300);
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) {
                $body = [];
            }
            $question = trim((string)($body['question'] ?? $_GET['q'] ?? $_POST['q'] ?? ''));
            if ($question === '') {
                throw new RuntimeException('question is required.');
            }
            $answerCfg = $cfg;
            $answerCfg['rag'] = is_array($cfg['rag'] ?? null) ? $cfg['rag'] : [];
            $answerStrategy = (string)($body['strategy'] ?? $strategy ?? '');
            if ($answerStrategy === '') {
                $answerStrategy = (string)($rag['retrieval_strategy'] ?? 'size');
            }
            $answerCfg['rag']['retrieval_strategy'] = $answerStrategy;
            if (isset($body['mode']) && (string)$body['mode'] !== '') {
                $answerCfg['rag']['retrieval_mode'] = (string)$body['mode'];
            }
            if (isset($body['k'])) {
                $answerCfg['rag']['retrieval_k'] = max(1, min(20, (int)$body['k']));
            }
            if (isset($body['candidates'])) {
                $answerCfg['rag']['retrieval_candidates'] = max(1, min(100, (int)$body['candidates']));
            }
            $pdo = rag_ensure_db($pdo, $cfg);
            $answer = rag_answer($pdo, $answerCfg, $question);
            $answer['id'] = (int)($body['id'] ?? 0);
            $answer['trap'] = !empty($body['trap']);
            rag_json($answer);
            break;

        case 'answer_eval':
            // Batch evaluation for the 10 control questions plus 5 trap
            // questions. It returns the full answers, sources, quotes and the
            // aggregate source/quote/unknown metrics.
            set_time_limit(1800);
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) {
                throw new RuntimeException('JSON body is required.');
            }
            $questions = is_array($body['questions'] ?? null) ? $body['questions'] : [];
            if ($questions === []) {
                throw new RuntimeException('questions are required.');
            }
            $answerCfg = $cfg;
            $answerCfg['rag'] = is_array($cfg['rag'] ?? null) ? $cfg['rag'] : [];
            $answerStrategy = (string)($body['strategy'] ?? $strategy ?? '');
            if ($answerStrategy === '') {
                $answerStrategy = (string)($rag['retrieval_strategy'] ?? 'size');
            }
            $answerCfg['rag']['retrieval_strategy'] = $answerStrategy;
            if (isset($body['mode']) && (string)$body['mode'] !== '') {
                $answerCfg['rag']['retrieval_mode'] = (string)$body['mode'];
            }
            if (isset($body['k'])) {
                $answerCfg['rag']['retrieval_k'] = max(1, min(20, (int)$body['k']));
            }
            if (isset($body['candidates'])) {
                $answerCfg['rag']['retrieval_candidates'] = max(1, min(100, (int)$body['candidates']));
            }
            $pdo = rag_ensure_db($pdo, $cfg);
            $results = [];
            foreach ($questions as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $text = trim((string)($item['question'] ?? ''));
                if ($text === '') {
                    continue;
                }
                try {
                    $answer = rag_answer($pdo, $answerCfg, $text);
                } catch (Throwable $e) {
                    $answer = rag_unknown_answer($text, 'answer exception: ' . $e->getMessage());
                }
                $answer['id'] = (int)($item['id'] ?? 0);
                $answer['trap'] = !empty($item['trap']);
                $answer['marker'] = (string)($item['marker'] ?? '');
                $results[] = $answer;
            }
            rag_json(['ok' => true, 'eval' => [
                'strategy' => $answerStrategy,
                'mode' => (string)($answerCfg['rag']['retrieval_mode'] ?? ''),
                'threshold' => (float)($answerCfg['rag']['retrieval_answer_threshold'] ?? 0.45),
                'results' => $results,
                'summary' => rag_answer_summary($results),
            ]]);
            break;

        case 'reconstruct_eval':
            // Before/after evaluation for elliptical follow-ups. Each case carries
            // the dialogue history available at that turn, the raw message, and a
            // marker that identifies the target chunk. The same retrieval settings
            // are used for the raw phrase and for the reconstructed question.
            set_time_limit(1800);
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) {
                throw new RuntimeException('JSON body is required.');
            }
            $cases = is_array($body['cases'] ?? null) ? $body['cases'] : [];
            if ($cases === []) {
                throw new RuntimeException('cases are required.');
            }
            $evalStrategy = (string)($body['strategy'] ?? $strategy ?? '');
            if ($evalStrategy === '') {
                $evalStrategy = (string)($rag['retrieval_strategy'] ?? 'size');
            }
            $evalCfg = $cfg;
            $evalCfg['rag'] = is_array($cfg['rag'] ?? null) ? $cfg['rag'] : [];
            $evalCfg['rag']['retrieval_strategy'] = $evalStrategy;
            if (isset($body['mode']) && (string)$body['mode'] !== '') {
                $evalCfg['rag']['retrieval_mode'] = (string)$body['mode'];
            }
            $evalK = max(1, min(20, (int)($body['k'] ?? ($rag['retrieval_k'] ?? 5))));
            $evalCfg['rag']['retrieval_k'] = $evalK;
            if (isset($body['candidates'])) {
                $evalCfg['rag']['retrieval_candidates'] = max(1, min(100, (int)$body['candidates']));
            }
            $pdo = rag_ensure_db($pdo, $cfg);
            $evalCases = [];
            $summary = [
                'cases' => 0,
                'raw_hits' => 0,
                'reconstructed_hits' => 0,
                'improved' => 0,
                'regressed' => 0,
                'unchanged_hit' => 0,
                'unchanged_miss' => 0,
                'llm' => 0,
                'heuristic' => 0,
                'raw' => 0,
            ];
            foreach ($cases as $case) {
                if (!is_array($case)) {
                    continue;
                }
                $question = trim((string)($case['question'] ?? ''));
                if ($question === '') {
                    continue;
                }
                $history = is_array($case['history'] ?? null) ? $case['history'] : [];
                $marker = (string)($case['marker'] ?? '');
                try {
                    $reconstruction = rag_reconstruct_question($evalCfg, $question, $history, [
                        'goal' => (string)($case['goal'] ?? ''),
                        'task_summary' => (string)($case['task_summary'] ?? ''),
                        'long_term' => (string)($case['long_term'] ?? ''),
                        'history_limit' => (int)($case['history_limit'] ?? 10),
                    ]);
                } catch (Throwable $e) {
                    $reconstruction = [
                        'raw' => $question,
                        'reconstructed' => $question,
                        'changed' => false,
                        'method' => 'error',
                        'subject' => '',
                        'error' => $e->getMessage(),
                        'duration' => 0.0,
                    ];
                }
                $reconstructed = trim((string)($reconstruction['reconstructed'] ?? $question));
                if ($reconstructed === '') {
                    $reconstructed = $question;
                }
                $rawContext = rag_context_block($pdo, $evalCfg, $question);
                $recContext = rag_context_block($pdo, $evalCfg, $reconstructed);
                $rawDigest = rag_retrieval_digest($rawContext, $evalK, true);
                $recDigest = rag_retrieval_digest($recContext, $evalK, true);
                $rawHit = false;
                foreach ($rawDigest['passages'] as $row) {
                    if ($marker !== '' && str_contains((string)($row['content'] ?? ''), $marker)) {
                        $rawHit = true;
                        break;
                    }
                }
                $recHit = false;
                foreach ($recDigest['passages'] as $row) {
                    if ($marker !== '' && str_contains((string)($row['content'] ?? ''), $marker)) {
                        $recHit = true;
                        break;
                    }
                }
                $summary['cases']++;
                if ($rawHit) {
                    $summary['raw_hits']++;
                }
                if ($recHit) {
                    $summary['reconstructed_hits']++;
                }
                if (!$rawHit && $recHit) {
                    $summary['improved']++;
                } elseif ($rawHit && !$recHit) {
                    $summary['regressed']++;
                } elseif ($rawHit && $recHit) {
                    $summary['unchanged_hit']++;
                } else {
                    $summary['unchanged_miss']++;
                }
                $method = (string)($reconstruction['method'] ?? 'raw');
                if ($method === 'llm') {
                    $summary['llm']++;
                } elseif ($method === 'heuristic') {
                    $summary['heuristic']++;
                } else {
                    $summary['raw']++;
                }
                $evalCases[] = [
                    'id' => (int)($case['id'] ?? 0),
                    'scenario' => (string)($case['scenario'] ?? ''),
                    'turn' => (int)($case['turn'] ?? 0),
                    'question' => $question,
                    'reconstructed' => $reconstructed,
                    'changed' => (bool)($reconstruction['changed'] ?? false),
                    'method' => $method,
                    'subject' => (string)($reconstruction['subject'] ?? ''),
                    'error' => $reconstruction['error'] ?? null,
                    'duration' => (float)($reconstruction['duration'] ?? 0),
                    'marker' => $marker,
                    'raw' => [
                        'top_score' => (float)($rawDigest['top_score'] ?? 0),
                        'threshold' => (float)($rawDigest['threshold'] ?? 0),
                        'weak' => (bool)($rawDigest['weak'] ?? true),
                        'hit' => $rawHit,
                        'passages' => array_map(static function (array $row) use ($marker): array {
                            $row['marker_hit'] = $marker !== '' && str_contains((string)($row['content'] ?? ''), $marker);
                            unset($row['content']);
                            return $row;
                        }, $rawDigest['passages']),
                    ],
                    'reconstructed_retrieval' => [
                        'top_score' => (float)($recDigest['top_score'] ?? 0),
                        'threshold' => (float)($recDigest['threshold'] ?? 0),
                        'weak' => (bool)($recDigest['weak'] ?? true),
                        'hit' => $recHit,
                        'passages' => array_map(static function (array $row) use ($marker): array {
                            $row['marker_hit'] = $marker !== '' && str_contains((string)($row['content'] ?? ''), $marker);
                            unset($row['content']);
                            return $row;
                        }, $recDigest['passages']),
                    ],
                ];
            }
            $summary['raw_hit_pct'] = $summary['cases'] > 0
                ? round($summary['raw_hits'] / $summary['cases'] * 100, 1)
                : 0.0;
            $summary['reconstructed_hit_pct'] = $summary['cases'] > 0
                ? round($summary['reconstructed_hits'] / $summary['cases'] * 100, 1)
                : 0.0;
            rag_json(['ok' => true, 'reconstruct_eval' => [
                'generated_at' => gmdate('c'),
                'strategy' => $evalStrategy,
                'k' => $evalK,
                'threshold' => (float)($evalCfg['rag']['retrieval_answer_threshold'] ?? 0.45),
                'summary' => $summary,
                'cases' => $evalCases,
            ]]);
            break;

        case 'eval':
            // Batch benchmark: run every requested mode over the same questions
            // and both indexes, reusing query embeddings and rewrites.
            set_time_limit(1800);
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) {
                throw new RuntimeException('JSON body is required.');
            }
            $questions = is_array($body['questions'] ?? null) ? $body['questions'] : [];
            $strategies = is_array($body['strategies'] ?? null) ? $body['strategies'] : RAG_STRATEGIES;
            $modes = is_array($body['modes'] ?? null) ? $body['modes'] : ['vector', 'filter', 'hybrid', 'rewrite'];
            $k = max(1, min(20, (int)($body['k'] ?? 5)));
            $candidates = max($k, min(100, (int)($body['candidates'] ?? ($rag['retrieval_candidates'] ?? 20))));
            if ($questions === []) {
                throw new RuntimeException('questions are required.');
            }

            $vectors = [];
            $rewrites = [];
            $rewriteVectors = [];
            foreach ($questions as $q) {
                $text = trim((string)($q['question'] ?? ''));
                if ($text === '') {
                    continue;
                }
                try {
                    $vectors[$text] = rag_query_vector($text, $rag, (string)$cfg['key'], 180);
                } catch (Throwable $e) {
                    $vectors[$text] = null;
                }
            }
            if (in_array('rewrite', $modes, true)) {
                foreach ($questions as $q) {
                    $text = trim((string)($q['question'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $rw = rag_rewrite_query($text, $rag, (string)$cfg['key'], (int)($rag['retrieval_rewrite_timeout'] ?? 30));
                    $rewrites[$text] = $rw;
                    if (!empty($rw['ok']) && (string)($rw['query'] ?? '') !== '') {
                        try {
                            $rewriteVectors[$text] = rag_query_vector((string)$rw['query'], $rag, (string)$cfg['key'], 180);
                        } catch (Throwable $e) {
                            $rewriteVectors[$text] = null;
                        }
                    }
                }
            }

            $eval = [];
            foreach ($strategies as $strategyName) {
                $strategyName = (string)$strategyName;
                $run = rag_latest_run($pdo, $strategyName);
                if ($run === null || (string)$run['status'] !== 'ready') {
                    $eval[] = [
                        'strategy' => $strategyName,
                        'error' => $run === null ? 'no run' : 'status ' . (string)$run['status'],
                    ];
                    continue;
                }
                foreach ($questions as $q) {
                    $text = trim((string)($q['question'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $marker = (string)($q['marker'] ?? '');
                    foreach ($modes as $mode) {
                        $mode = (string)$mode;
                        try {
                            $opts = ['mode' => $mode, 'candidates' => $candidates];
                            if ($mode === 'rewrite') {
                                $opts['rewritten_query'] = $rewrites[$text]['query'] ?? null;
                                $opts['rewrite_vector'] = $rewriteVectors[$text] ?? null;
                            } else {
                                $opts['query_vector'] = $vectors[$text] ?? null;
                            }
                            $res = rag_search($pdo, $run, $text, $rag, (string)$cfg['key'], $k, $cfg, 180, $opts);
                            $rows = [];
                            $hit = false;
                            $junk = 0;
                            $chars = 0;
                            foreach ($res['results'] as $row) {
                                $content = (string)($row['content'] ?? '');
                                $rowHit = $marker !== '' && str_contains($content, $marker);
                                if ($rowHit) {
                                    $hit = true;
                                } else {
                                    $junk++;
                                }
                                $chars += function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
                                $rows[] = [
                                    'chunk_index' => (int)($row['chunk_index'] ?? 0),
                                    'score' => (float)($row['score'] ?? 0),
                                    'vector_score' => (float)($row['vector_score'] ?? 0),
                                    'lexical_score' => (float)($row['lexical_score'] ?? 0),
                                    'coverage' => (float)($row['coverage'] ?? 0),
                                    'exact_hits' => (int)($row['exact_hits'] ?? 0),
                                    'occurrences' => (int)($row['occurrences'] ?? 1),
                                    'title' => (string)($row['title'] ?? ''),
                                    'project' => (string)($row['project'] ?? ''),
                                    'event_time' => (string)($row['event_time'] ?? ''),
                                    'marker_hit' => $rowHit,
                                    'snippet' => function_exists('mb_substr')
                                        ? mb_substr($content, 0, 600, 'UTF-8')
                                        : substr($content, 0, 600),
                                ];
                            }
                            $eval[] = [
                                'strategy' => $strategyName,
                                'question_id' => (int)($q['id'] ?? 0),
                                'question' => $text,
                                'marker' => $marker,
                                'mode' => $mode,
                                'search_query' => (string)($res['search_query'] ?? $text),
                                'rewritten_query' => $res['rewritten_query'] ?? null,
                                'candidates' => (int)($res['candidates'] ?? $candidates),
                                'vector_candidates' => (int)($res['vector_candidates'] ?? 0),
                                'lexical_candidates' => (int)($res['lexical_candidates'] ?? 0),
                                'result_count' => count($rows),
                                'marker_hit' => $hit,
                                'junk' => $junk,
                                'chars' => $chars,
                                'results' => $rows,
                            ];
                        } catch (Throwable $e) {
                            $eval[] = [
                                'strategy' => $strategyName,
                                'question_id' => (int)($q['id'] ?? 0),
                                'question' => $text,
                                'marker' => $marker,
                                'mode' => $mode,
                                'error' => $e->getMessage(),
                            ];
                        }
                    }
                }
            }
            rag_json(['ok' => true, 'eval' => [
                'k' => $k,
                'candidates' => $candidates,
                'rewrites' => array_map(static fn(array $r): array => [
                    'ok' => (bool)($r['ok'] ?? false),
                    'query' => (string)($r['query'] ?? ''),
                    'error' => (string)($r['error'] ?? ''),
                ], $rewrites),
                'results' => $eval,
            ]]);
            break;

        case 'reset':
            rag_require_post();
            $deleted = rag_reset($pdo, $strategy);
            rag_json(['ok' => true, 'deleted_runs' => $deleted]);
            break;

        default:
            throw new RuntimeException('Unknown action: ' . $action);
    }
} catch (Throwable $e) {
    rag_json([
        'ok' => false,
        'error' => $e->getMessage(),
        'type' => get_class($e),
    ], 500);
}
