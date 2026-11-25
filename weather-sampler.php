<?php
declare(strict_types=1);

require_once __DIR__ . '/weather.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');

$cfgFile = __DIR__ . '/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
if (!is_array($cfg)) {
    $cfg = [];
}

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
};

$conf = weather_config($cfg);
if ($conf['token'] === '') {
    $respond(503, [
        'ok' => false,
        'error' => 'The weather sampler is not configured: set weather.sampler_token in config.php.',
    ]);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$rawBody = (string)file_get_contents('php://input');
$body = [];
if (trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $body = $decoded;
    }
}
if ($body === []) {
    $body = $_POST;
}

$action = strtolower(trim((string)($_GET['action'] ?? $body['action'] ?? '')));
if ($action === '') {
    $action = $method === 'POST' ? 'run' : 'status';
}

$given = '';
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if (preg_match('~^Bearer\s+(.+)$~i', $auth, $match)) {
    $given = trim($match[1]);
}
if ($given === '') {
    $given = trim((string)($_SERVER['HTTP_X_SAMPLER_TOKEN'] ?? ''));
}
if ($given === '') {
    $given = trim((string)($_GET['token'] ?? ''));
}
if ($given === '' && isset($body['token'])) {
    $given = trim((string)$body['token']);
}

if ($given === '' || !hash_equals($conf['token'], $given)) {
    header('WWW-Authenticate: Bearer');
    $respond(401, ['ok' => false, 'error' => 'Missing or invalid sampler token.']);
}

$mutating = ['start', 'stop', 'sample', 'delete'];
if (in_array($action, $mutating, true) && $method !== 'POST') {
    header('Allow: POST');
    $respond(405, ['ok' => false, 'error' => 'Use POST for the ' . $action . ' action.']);
}
if (!in_array($action, ['start', 'run', 'stop', 'status', 'sample', 'delete'], true)) {
    $respond(400, ['ok' => false, 'error' => 'Unknown action. Use start, run, sample, stop, delete, or status.']);
}

try {
    $pdo = db_connect($cfg);
    weather_init($pdo);

    switch ($action) {
        case 'start':
            $result = weather_start_job($pdo, $cfg, $body);
            break;
        case 'run':
            $result = weather_run_due($pdo, $cfg, ['force' => false]);
            break;
        case 'sample':
            $result = weather_run_due($pdo, $cfg, [
                'force' => true,
                'job_id' => isset($body['job_id']) && is_numeric($body['job_id']) ? (int)$body['job_id'] : 0,
            ]);
            break;
        case 'stop':
            $result = weather_stop_job(
                $pdo,
                isset($body['job_id']) && is_numeric($body['job_id']) ? (int)$body['job_id'] : null
            );
            break;
        case 'delete':
            $result = weather_delete_job(
                $pdo,
                isset($body['job_id']) && is_numeric($body['job_id']) ? (int)$body['job_id'] : 0
            );
            break;
        default:
            $jobId = isset($_GET['job_id']) && is_numeric($_GET['job_id'])
                ? (int)$_GET['job_id']
                : (isset($body['job_id']) && is_numeric($body['job_id']) ? (int)$body['job_id'] : null);
            $result = weather_status($pdo, $cfg, $jobId);
            break;
    }

    $result['action'] = $action;
    $result['time_utc'] = weather_utc_now();
    $respond(200, $result);
} catch (Throwable $e) {
    $respond(500, [
        'ok' => false,
        'action' => $action,
        'error' => $e->getMessage(),
    ]);
}
