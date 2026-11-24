<?php
declare(strict_types=1);

// MCP endpoint for the self-hosted mock server. It is stateless: every request
// carries one JSON-RPC message and gets one JSON response, and the app's MCP
// client closes its HTTP connections when the chat turn ends.

require_once __DIR__ . '/wiremock.php';

$cfgFile = __DIR__ . '/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
if (!is_array($cfg)) {
    $cfg = [];
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo wm_json($payload);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $respond(405, [
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32600, 'message' => 'Use POST for the MCP endpoint.'],
    ]);
}

$token = wm_config($cfg)['token'];
if ($token === '') {
    $respond(503, [
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32000, 'message' => 'The mock MCP token is not configured.'],
    ]);
}

$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if ($auth === '' && function_exists('getallheaders')) {
    foreach ((array)getallheaders() as $name => $value) {
        if (strcasecmp((string)$name, 'Authorization') === 0) {
            $auth = (string)$value;
            break;
        }
    }
}
if (!preg_match('~^Bearer\s+(.+)$~i', trim($auth), $match)
    || !hash_equals($token, trim($match[1]))) {
    header('WWW-Authenticate: Bearer');
    $respond(401, [
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32001, 'message' => 'Unauthorized.'],
    ]);
}

$raw = (string)file_get_contents('php://input');
if (trim($raw) === '') {
    $respond(400, [
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32700, 'message' => 'Empty request body.'],
    ]);
}
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    $respond(400, [
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32700, 'message' => 'Invalid JSON.'],
    ]);
}

$isBatch = array_is_list($payload);
$messages = $isBatch ? $payload : [$payload];
$responses = [];
foreach ($messages as $message) {
    $id = is_array($message) ? ($message['id'] ?? null) : null;
    try {
        $response = wm_mcp_handle($cfg, $message);
    } catch (Throwable $e) {
        $response = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32603, 'message' => 'Internal error: ' . $e->getMessage()],
        ];
    }
    if ($response !== null) {
        $responses[] = $response;
    }
}

if ($responses === []) {
    // Notifications (for example notifications/initialized) need no body.
    http_response_code(202);
    exit;
}

http_response_code(200);
echo wm_json($isBatch ? $responses : $responses[0]);
