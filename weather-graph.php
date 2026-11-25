<?php
declare(strict_types=1);

require_once __DIR__ . '/weather.php';

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'');

$cfgFile = __DIR__ . '/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
if (!is_array($cfg)) {
    $cfg = [];
}

$fail = static function (int $status, string $message): void {
    http_response_code($status);
    $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="200" viewBox="0 0 1000 200">'
        . '<rect width="100%" height="100%" fill="#0d1017"/>'
        . '<text x="500" y="100" text-anchor="middle" fill="#8b95a7" font-size="16" '
        . 'font-family="ui-monospace, SFMono-Regular, Menlo, Consolas, monospace">' . $safe . '</text>'
        . '</svg>';
    exit;
};

$jobId = isset($_GET['job']) && is_numeric($_GET['job']) ? (int)$_GET['job'] : 0;
$token = trim((string)($_GET['token'] ?? ''));
if ($jobId <= 0) {
    $fail(400, 'Missing or invalid job id.');
}
if ($token === '' || !hash_equals(weather_graph_token($cfg, $jobId), $token)) {
    $fail(403, 'Invalid graph token.');
}

try {
    $pdo = db_connect($cfg);
    weather_init($pdo);
    $job = weather_job_row($pdo, $jobId);
    if ($job === null) {
        $fail(404, 'Sampling job not found.');
    }
    $hours = isset($_GET['hours']) && is_numeric($_GET['hours']) ? (int)$_GET['hours'] : null;
    if ($hours !== null) {
        $hours = max(1, min(WEATHER_MAX_DURATION_HOURS, $hours));
    }
    $samples = weather_samples($pdo, $jobId, $hours);
    echo weather_render_svg($job, $samples, $cfg);
} catch (Throwable $e) {
    $fail(500, 'The weather graph could not be built.');
}
