<?php
declare(strict_types=1);

// Front controller for the mock server. Every stub URL and the /__admin API are
// routed here by mock/.htaccess, or directly as mock/index.php/<path> when
// rewrites are unavailable.

require_once dirname(__DIR__) . '/wiremock.php';

$cfgFile = dirname(__DIR__) . '/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
if (!is_array($cfg)) {
    $cfg = [];
}

try {
    $response = wm_serve($cfg);
} catch (Throwable $e) {
    $response = [
        'status' => 500,
        'headers' => [
            'Content-Type' => 'application/json',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'no-store',
        ],
        'body' => wm_json(['error' => 'Mock server error: ' . $e->getMessage()]),
        'delay_ms' => 0,
    ];
}

http_response_code((int)$response['status']);
foreach ((array)($response['headers'] ?? []) as $name => $value) {
    header((string)$name . ': ' . (string)$value, true);
}
$delay = (int)($response['delay_ms'] ?? 0);
if ($delay > 0) {
    usleep($delay * 1000);
}
echo (string)($response['body'] ?? '');
