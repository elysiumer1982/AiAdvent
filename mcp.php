<?php
declare(strict_types=1);

// Minimal Model Context Protocol (MCP) client for remote Streamable HTTP servers.
// One session per configured server is opened at the start of a chat turn, its tools
// are listed and called, and the session is deleted when the turn ends. Nothing is
// kept between requests: sockets are not reused and every session is closed.

const MCP_PROTOCOL_VERSION = '2025-06-18';
const MCP_CONNECT_TIMEOUT = 8;
const MCP_REQUEST_TIMEOUT = 20;
const MCP_MAX_RESULT_CHARS = 12000;
const MCP_MAX_DESCRIPTION_CHARS = 900;
const MCP_MAX_PAGES = 5;

function mcp_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function mcp_cut(string $value, int $limit): string
{
    if ($limit <= 0 || mcp_length($value) <= $limit) {
        return $value;
    }
    return function_exists('mb_substr')
        ? mb_substr($value, 0, $limit, 'UTF-8')
        : substr($value, 0, $limit);
}

function mcp_raw_cut(string $value, int $limit): string
{
    return strlen($value) <= $limit ? $value : substr($value, 0, $limit);
}

// Reads config.php's 'mcp' block. Disabled or malformed servers are ignored.
function mcp_config(array $cfg): array
{
    $raw = $cfg['mcp'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $servers = [];
    foreach ($raw as $name => $conf) {
        if (!is_array($conf) || empty($conf['enabled'])) {
            continue;
        }
        $url = trim((string)($conf['url'] ?? ''));
        if ($url === '' || !preg_match('~^https?://~i', $url)) {
            continue;
        }
        $label = trim((string)($conf['label'] ?? ''));
        // Optional 'tools' list limits which server tools the model sees. An empty
        // list (the default) exposes every tool the server publishes.
        $allow = [];
        if (is_array($conf['tools'] ?? null)) {
            foreach ($conf['tools'] as $toolName) {
                $toolName = trim((string)$toolName);
                if ($toolName !== '') {
                    $allow[] = $toolName;
                }
            }
        }
        $servers[(string)$name] = [
            'name' => (string)$name,
            'label' => $label !== '' ? $label : (string)$name,
            'url' => $url,
            'token' => trim((string)($conf['token'] ?? '')),
            'headers' => is_array($conf['headers'] ?? null) ? $conf['headers'] : [],
            'allow_tools' => $allow,
        ];
    }
    return $servers;
}

// One HTTP request to an MCP endpoint. Returns status, lower-cased headers, and body.
function mcp_http(array $server, ?string $payload, array $headers, string $method = 'POST'): array
{
    $lines = [
        'Accept: application/json, text/event-stream',
        'User-Agent: ai-text-webapp-mcp/1.0',
        'Connection: close',
    ];
    foreach ($headers as $key => $value) {
        $lines[] = (string)$key . ': ' . (string)$value;
    }
    if ($server['token'] !== '') {
        $lines[] = 'Authorization: Bearer ' . $server['token'];
    }
    if ($method === 'POST') {
        $lines[] = 'Content-Type: application/json';
    }

    $responseHeaders = [];
    $ch = curl_init($server['url']);
    if ($ch === false) {
        throw new RuntimeException('Cannot initialize cURL.');
    }
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => MCP_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT => MCP_REQUEST_TIMEOUT,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_FRESH_CONNECT => true,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
            $trimmed = trim($line);
            if ($trimmed !== '' && str_contains($trimmed, ':')) {
                [$key, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($key))] = trim($value);
            }
            return strlen($line);
        },
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $payload ?? '';
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('MCP request failed: ' . ($error !== '' ? $error : 'unknown cURL error'));
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string)$body];
}

// Splits an SSE body into its data payloads. MCP sends one JSON-RPC message per event.
function mcp_sse_messages(string $body): array
{
    $messages = [];
    $data = [];
    foreach (preg_split('~\r\n|\r|\n~', $body) ?: [] as $line) {
        if ($line === '') {
            if ($data !== []) {
                $messages[] = implode("\n", $data);
                $data = [];
            }
            continue;
        }
        if (str_starts_with($line, 'data:')) {
            $data[] = ltrim(substr($line, 5));
        }
    }
    if ($data !== []) {
        $messages[] = implode("\n", $data);
    }
    return $messages;
}

function mcp_decode_messages(array $response): array
{
    $body = trim((string)$response['body']);
    if ($body === '') {
        return [];
    }
    $contentType = strtolower((string)($response['headers']['content-type'] ?? ''));
    $isSse = str_contains($contentType, 'text/event-stream')
        || str_starts_with($body, 'event:')
        || str_starts_with($body, 'data:');
    $decoded = [];
    if ($isSse) {
        foreach (mcp_sse_messages($body) as $data) {
            $message = json_decode($data, true);
            if (is_array($message)) {
                $decoded[] = $message;
            }
        }
        return $decoded;
    }
    $message = json_decode($body, true);
    return is_array($message) ? [$message] : [];
}

// Sends one JSON-RPC call (or notification) and returns its response message.
function mcp_rpc(array &$session, string $method, $params = null, bool $notification = false): array
{
    $payload = ['jsonrpc' => '2.0', 'method' => $method];
    $id = null;
    if (!$notification) {
        $id = $session['next_id']++;
        $payload['id'] = $id;
    }
    if ($params !== null) {
        $payload['params'] = $params;
    }
    $headers = [];
    if (!empty($session['session_id'])) {
        $headers['Mcp-Session-Id'] = (string)$session['session_id'];
    }
    if (!empty($session['protocol'])) {
        $headers['MCP-Protocol-Version'] = (string)$session['protocol'];
    }

    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Cannot encode the MCP request.');
    }
    $response = mcp_http($session, $encoded, $headers);
    if (!empty($response['headers']['mcp-session-id'])) {
        $session['session_id'] = (string)$response['headers']['mcp-session-id'];
    }

    if ($notification) {
        if ($response['status'] >= 400) {
            throw new RuntimeException('MCP notification failed with HTTP ' . $response['status'] . '.');
        }
        return [];
    }

    $messages = mcp_decode_messages($response);
    if ($response['status'] >= 400) {
        $detail = '';
        foreach ($messages as $message) {
            if (isset($message['error']['message'])) {
                $detail = (string)$message['error']['message'];
                break;
            }
        }
        if ($detail === '') {
            $detail = trim(mcp_raw_cut((string)$response['body'], 300));
        }
        throw new RuntimeException('MCP HTTP ' . $response['status'] . ($detail !== '' ? ': ' . $detail : '.'));
    }

    foreach ($messages as $message) {
        if (isset($message['id']) && (string)$message['id'] === (string)$id) {
            return $message;
        }
    }
    // Accept a lone response from servers that do not echo the id.
    if (count($messages) === 1 && (isset($messages[0]['result']) || isset($messages[0]['error']))) {
        return $messages[0];
    }
    throw new RuntimeException('MCP returned no JSON-RPC response.');
}

function mcp_open_session(array $server): array
{
    $session = [
        'name' => $server['name'],
        'label' => $server['label'],
        'url' => $server['url'],
        'token' => $server['token'],
        'headers' => $server['headers'],
        'allow_tools' => $server['allow_tools'] ?? [],
        'session_id' => null,
        'protocol' => MCP_PROTOCOL_VERSION,
        'next_id' => 1,
        'tools' => [],
    ];

    try {
        $init = mcp_rpc($session, 'initialize', [
            'protocolVersion' => MCP_PROTOCOL_VERSION,
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'ai-text-webapp', 'version' => '1.0'],
        ]);
        if (isset($init['error'])) {
            throw new RuntimeException('MCP initialize failed: '
                . (string)($init['error']['message'] ?? 'unknown error'));
        }
        $session['protocol'] = (string)($init['result']['protocolVersion'] ?? MCP_PROTOCOL_VERSION);

        mcp_rpc($session, 'notifications/initialized', null, true);

        $tools = [];
        $cursor = null;
        for ($page = 0; $page < MCP_MAX_PAGES; $page++) {
            $params = $cursor !== null ? ['cursor' => $cursor] : new stdClass();
            $listed = mcp_rpc($session, 'tools/list', $params);
            if (isset($listed['error'])) {
                throw new RuntimeException('MCP tools/list failed: '
                    . (string)($listed['error']['message'] ?? 'unknown error'));
            }
            foreach ((array)($listed['result']['tools'] ?? []) as $tool) {
                if (!is_array($tool) || !isset($tool['name'])) {
                    continue;
                }
                $toolName = (string)$tool['name'];
                $toolDescription = (string)($tool['description'] ?? '');
                // Skip app-internal tools (for example tldraw's widget callbacks): the
                // model must only see tools meant for MCP clients.
                if ($toolName === '' || str_starts_with($toolName, '_')
                    || str_starts_with($toolDescription, 'App-only')) {
                    continue;
                }
                $tools[] = $tool;
            }
            $cursor = $listed['result']['nextCursor'] ?? null;
            if (!is_string($cursor) || $cursor === '') {
                break;
            }
        }
        if (($session['allow_tools'] ?? []) !== []) {
            $allowed = array_flip($session['allow_tools']);
            $before = count($tools);
            $tools = array_values(array_filter(
                $tools,
                static fn(array $tool): bool => isset($allowed[(string)($tool['name'] ?? '')])
            ));
            if ($tools === [] && $before > 0) {
                error_log('MCP ' . $session['name'] . ': configured tools matched none of the '
                    . $before . ' published tools.');
            }
        }
        $session['tools'] = $tools;
        return $session;
    } catch (Throwable $e) {
        // A half-open session must not leak when initialize or tools/list fails.
        mcp_close_session($session);
        throw $e;
    }
}

// Deletes the MCP session so the server can release it. Best effort: some servers
// do not support DELETE, and a close failure must never break the chat answer.
function mcp_close_session(array &$session): void
{
    if (empty($session['session_id'])) {
        return;
    }
    $headers = [
        'Mcp-Session-Id' => (string)$session['session_id'],
        'MCP-Protocol-Version' => (string)($session['protocol'] ?? MCP_PROTOCOL_VERSION),
    ];
    try {
        mcp_http($session, null, $headers, 'DELETE');
    } catch (Throwable $e) {
        // Ignore: the HTTP connections were already closed.
    }
    $session['session_id'] = null;
}

function mcp_tool_name(string $server, string $tool): string
{
    $clean = static function (string $value): string {
        $value = (string)preg_replace('~[^a-zA-Z0-9_-]+~', '_', $value);
        $value = trim($value, '_');
        return $value !== '' ? $value : 'tool';
    };
    $name = 'mcp_' . $clean($server) . '_' . $clean($tool);
    if (strlen($name) > 64) {
        $name = substr($name, 0, 64);
    }
    return $name;
}

// Converts connected MCP tools to OpenAI function definitions. $map receives the
// reverse lookup from the namespaced name to the server and original tool name.
function mcp_tool_definitions(array $sessions, array &$map): array
{
    $definitions = [];
    foreach ($sessions as $session) {
        foreach ($session['tools'] as $tool) {
            $original = (string)($tool['name'] ?? '');
            if ($original === '') {
                continue;
            }
            $name = mcp_tool_name((string)$session['name'], $original);
            if (isset($map[$name])) {
                $base = substr($name, 0, 56);
                $suffix = 2;
                do {
                    $name = $base . '_' . $suffix++;
                } while (isset($map[$name]));
            }
            $map[$name] = ['server' => (string)$session['name'], 'tool' => $original];

            $schema = $tool['inputSchema'] ?? null;
            if (!is_array($schema) || (string)($schema['type'] ?? '') !== 'object') {
                $schema = ['type' => 'object', 'properties' => new stdClass()];
            } elseif (!isset($schema['properties'])) {
                $schema['properties'] = new stdClass();
            }

            $description = trim((string)($tool['description'] ?? ''));
            if ($description === '') {
                $description = 'MCP tool ' . $original . '.';
            }
            if (mcp_length($description) > MCP_MAX_DESCRIPTION_CHARS) {
                $description = mcp_cut($description, MCP_MAX_DESCRIPTION_CHARS - 1) . '…';
            }

            $definitions[] = [
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'description' => '[' . $session['label'] . ' via MCP] ' . $description,
                    'parameters' => $schema,
                ],
            ];
        }
    }
    return $definitions;
}

// Short system-prompt block describing the MCP servers that connected this turn.
function mcp_prompt(array $sessions): string
{
    $lines = [];
    foreach ($sessions as $session) {
        $count = count($session['tools']);
        if ($count === 0) {
            continue;
        }
        $names = [];
        foreach (array_slice($session['tools'], 0, 8) as $tool) {
            $name = (string)($tool['name'] ?? '');
            if ($name !== '') {
                $names[] = $name;
            }
        }
        $lines[] = '- ' . $session['label'] . ' (server "' . $session['name'] . '"): '
            . $count . ' tool' . ($count === 1 ? '' : 's')
            . ($names !== [] ? ' — ' . implode(', ', $names) : '')
            . ($count > count($names) ? ', …' : '');
    }
    if ($lines === []) {
        return '';
    }
    return "MCP TOOLS\n"
        . 'Remote MCP servers are connected for this request only and are closed when the request ends. '
        . 'Use their tools for live weather, GitHub work, tldraw canvas diagrams, and WireMock mock stubs; '
        . 'prefer them over guessing. Mock stubs are public: never imitate a login or credential page and '
        . 'never put real secrets in a stub. '
        . 'MCP tool names start with mcp_<server>_<tool>.' . "\n"
        . implode("\n", $lines);
}

// Calls one MCP tool and flattens its content blocks into model-friendly text.
function mcp_call_tool(array &$session, string $tool, array $args, int $maxChars = MCP_MAX_RESULT_CHARS): array
{
    $response = mcp_rpc($session, 'tools/call', [
        'name' => $tool,
        'arguments' => $args === [] ? new stdClass() : $args,
    ]);
    if (isset($response['error'])) {
        return ['error' => 'MCP error: ' . (string)($response['error']['message'] ?? 'unknown error')];
    }

    $result = is_array($response['result'] ?? null) ? $response['result'] : [];
    $parts = [];
    foreach ((array)($result['content'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $type = (string)($item['type'] ?? '');
        if ($type === 'text') {
            $parts[] = (string)($item['text'] ?? '');
        } elseif ($type === 'resource') {
            $resource = is_array($item['resource'] ?? null) ? $item['resource'] : [];
            if (isset($resource['text'])) {
                $parts[] = (string)$resource['text'];
            } elseif (isset($resource['uri'])) {
                $parts[] = '[resource ' . (string)$resource['uri'] . ']';
            }
        } elseif ($type === 'image' || $type === 'audio') {
            $parts[] = '[' . $type . ' ' . (string)($item['mimeType'] ?? 'unknown type') . ']';
        } elseif ($type !== '') {
            $parts[] = '[' . $type . ']';
        }
    }
    $textOnly = trim(implode("\n", array_filter($parts, static fn($part) => trim((string)$part) !== '')));
    if (isset($result['structuredContent'])) {
        $encoded = json_encode($result['structuredContent'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Many servers mirror the text payload in structuredContent; appending it
        // would duplicate the same JSON and break strict JSON parsing.
        if (is_string($encoded) && trim($encoded) !== $textOnly) {
            $parts[] = $encoded;
        }
    }

    $text = trim(implode("\n", array_filter($parts, static fn($part) => trim((string)$part) !== '')));
    if ($text === '') {
        $text = '(no content)';
    }
    if ($maxChars > 0 && mcp_length($text) > $maxChars) {
        $text = mcp_cut($text, $maxChars) . "\n[truncated]";
    }

    if (!empty($result['isError'])) {
        return ['error' => $text];
    }
    return [
        'content' => $text,
        'text' => $textOnly !== '' ? $textOnly : $text,
        'server' => (string)$session['name'],
        'tool' => $tool,
    ];
}
