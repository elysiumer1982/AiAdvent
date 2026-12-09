<?php
declare(strict_types=1);

// Minimal Model Context Protocol (MCP) client for remote Streamable HTTP servers.
// One session per configured server is opened at the start of a chat turn, its tools
// are listed and called, and the session is deleted when the turn ends. Nothing is
// kept between requests: sockets are not reused and every session is closed.

const MCP_PROTOCOL_VERSION = '2025-06-18';
const MCP_CONNECT_TIMEOUT = 8;
// A full-file count over a multi-GB log can exceed the old 20 s budget.
const MCP_REQUEST_TIMEOUT = 60;
// Local servers may need to start Node and open a large directory first.
const MCP_STDIO_START_TIMEOUT = 120;
// Cap a single stdio response. The 128M PHP memory limit cannot hold a whole
// multi-megabyte file plus its JSON encoding; the model should use head/tail.
const MCP_STDIO_MAX_RESPONSE = 8388608;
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
// A server with a 'command' array is local and speaks JSON-RPC over stdin/stdout;
// a server with an http(s) 'url' is remote and uses Streamable HTTP.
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
        $command = [];
        if (is_array($conf['command'] ?? null)) {
            foreach ($conf['command'] as $arg) {
                $arg = (string)$arg;
                if ($arg !== '') {
                    $command[] = $arg;
                }
            }
        }
        $transport = $command !== [] ? 'stdio' : 'http';
        $url = trim((string)($conf['url'] ?? ''));
        if ($transport === 'http' && ($url === '' || !preg_match('~^https?://~i', $url))) {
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
            'transport' => $transport,
            'url' => $url,
            'command' => $command,
            'cwd' => trim((string)($conf['cwd'] ?? '')),
            'env' => is_array($conf['env'] ?? null) ? $conf['env'] : [],
            'token' => trim((string)($conf['token'] ?? '')),
            'headers' => is_array($conf['headers'] ?? null) ? $conf['headers'] : [],
            'allow_tools' => $allow,
            'timeout' => (int)($conf['timeout'] ?? 0),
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

// Starts a local (stdio) MCP server. The command is an argv array, so no shell
// quoting is involved; PHP passes it straight to the OS process API.
//
// Windows anonymous pipes are always blocking and stream_set_blocking() fails
// on them, so stdout/stderr are redirected to temp files and polled instead.
function mcp_stdio_start(array &$session): void
{
    $runDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai-agent-mcp';
    if (!is_dir($runDir)) {
        @mkdir($runDir, 0775, true);
    }
    $base = $runDir . DIRECTORY_SEPARATOR
        . preg_replace('~[^a-z0-9_-]+~i', '_', (string)$session['name'])
        . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $outFile = $base . '.out';
    $errFile = $base . '.err';
    @file_put_contents($outFile, '');
    @file_put_contents($errFile, '');

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'a'],
        2 => ['file', $errFile, 'a'],
    ];
    $env = null;
    if (!empty($session['env'])) {
        $baseEnv = getenv();
        $env = is_array($baseEnv) ? array_merge($baseEnv, $session['env']) : $session['env'];
    }
    $cwd = (string)($session['cwd'] ?? '');
    $proc = @proc_open(
        $session['command'],
        $descriptors,
        $pipes,
        $cwd !== '' ? $cwd : null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($outFile);
        @unlink($errFile);
        throw new RuntimeException('Cannot start local MCP server "' . $session['name'] . '".');
    }
    $session['proc'] = $proc;
    $session['pipes'] = $pipes;
    $session['outfile'] = $outFile;
    $session['errfile'] = $errFile;
    $session['outpos'] = 0;
    $session['errpos'] = 0;
    $session['rxbuf'] = '';
    $session['stderr'] = '';
}

function mcp_stdio_stderr(array $session): string
{
    $tail = trim((string)($session['stderr'] ?? ''));
    if ($tail === '') {
        return '';
    }
    return 'stderr: ' . mcp_raw_cut($tail, 600);
}

// Appends bytes the child wrote since the last call to $buffer.
function mcp_stdio_drain(string $file, int &$pos, string &$buffer): void
{
    clearstatcache(true, $file);
    $size = @filesize($file);
    if ($size === false || $size <= $pos) {
        return;
    }
    $fh = @fopen($file, 'rb');
    if ($fh === false) {
        return;
    }
    @fseek($fh, $pos);
    $chunk = @stream_get_contents($fh);
    @fclose($fh);
    if (is_string($chunk) && $chunk !== '') {
        $pos += strlen($chunk);
        $buffer .= $chunk;
    }
}

// Writes one newline-delimited JSON-RPC message and reads until its response
// arrives. The MCP stdio transport uses one JSON object per line.
function mcp_stdio_exchange(array &$session, string $encoded, bool $notification, $id, float $timeout): array
{
    if (empty($session['proc']) || !is_resource($session['proc'])) {
        mcp_stdio_start($session);
    }
    $pipes = $session['pipes'];
    if (@fwrite($pipes[0], $encoded . "\n") === false) {
        throw new RuntimeException('Local MCP server closed its input. ' . mcp_stdio_stderr($session));
    }
    @fflush($pipes[0]);
    if ($notification) {
        return [];
    }

    $deadline = microtime(true) + $timeout;
    $discarding = false;
    while (true) {
        mcp_stdio_drain((string)$session['outfile'], $session['outpos'], $session['rxbuf']);
        mcp_stdio_drain((string)$session['errfile'], $session['errpos'], $session['stderr']);
        $session['stderr'] = mcp_raw_cut((string)$session['stderr'], 4000);

        // A whole multi-megabyte file cannot be decoded inside a 128M memory
        // limit. Drop the oversized message instead of failing the session, so
        // the model can retry with head/tail on the same connection.
        if (!$discarding && strlen((string)$session['rxbuf']) > MCP_STDIO_MAX_RESPONSE) {
            $discarding = true;
        }
        if ($discarding) {
            $newline = strpos((string)$session['rxbuf'], "\n");
            if ($newline !== false) {
                $session['rxbuf'] = substr((string)$session['rxbuf'], $newline + 1);
                return [
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'error' => [
                        'code' => -32603,
                        'message' => 'MCP response is larger than 8 MiB. '
                            . 'Use head/tail or a narrower query.',
                    ],
                ];
            }
            $session['rxbuf'] = '';
        }

        $pos = strpos((string)$session['rxbuf'], "\n");
        while ($pos !== false) {
            $line = trim(substr($session['rxbuf'], 0, $pos));
            $session['rxbuf'] = substr($session['rxbuf'], $pos + 1);
            if ($line !== '') {
                $message = json_decode($line, true);
                if (is_array($message)
                    && array_key_exists('id', $message)
                    && (string)$message['id'] === (string)$id) {
                    return $message;
                }
                // Notifications, stale ids and plain log lines are skipped.
            }
            $pos = strpos((string)$session['rxbuf'], "\n");
        }

        if (microtime(true) >= $deadline) {
            break;
        }
        $status = proc_get_status($session['proc']);
        if (empty($status['running'])) {
            // Drain once more: the response may have been written before exit.
            mcp_stdio_drain((string)$session['outfile'], $session['outpos'], $session['rxbuf']);
            if (str_contains((string)$session['rxbuf'], "\n")) {
                continue;
            }
            mcp_stdio_close($session);
            $session['initialized'] = false;
            throw new RuntimeException('Local MCP server exited. ' . mcp_stdio_stderr($session));
        }
        usleep(15000);
    }
    // A stuck or very large response leaves the protocol stream unusable; drop
    // the process and let the next call start and initialize a fresh one.
    mcp_stdio_close($session);
    $session['initialized'] = false;
    throw new RuntimeException('Local MCP server timed out. ' . mcp_stdio_stderr($session));
}

// Performs the MCP initialize handshake on a stdio process. Called at session
// open and again whenever a stuck or crashed process had to be replaced.
function mcp_stdio_initialize(array &$session, float $timeout): void
{
    $id = $session['next_id']++;
    $encoded = json_encode([
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => MCP_PROTOCOL_VERSION,
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'ai-text-webapp', 'version' => '1.0'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Cannot encode the MCP initialize request.');
    }
    $init = mcp_stdio_exchange($session, $encoded, false, $id, $timeout);
    if (isset($init['error'])) {
        throw new RuntimeException('MCP initialize failed: '
            . (string)($init['error']['message'] ?? 'unknown error'));
    }
    $session['protocol'] = (string)($init['result']['protocolVersion'] ?? MCP_PROTOCOL_VERSION);
    $notify = json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    if (is_string($notify)) {
        mcp_stdio_exchange($session, $notify, true, null, 10.0);
    }
    $session['initialized'] = true;
}

function mcp_stdio_close(array &$session): void
{
    if (!empty($session['pipes'][0]) && is_resource($session['pipes'][0])) {
        @fclose($session['pipes'][0]);
    }
    if (!empty($session['proc']) && is_resource($session['proc'])) {
        @proc_terminate($session['proc']);
        @proc_close($session['proc']);
    }
    foreach (['outfile', 'errfile'] as $key) {
        if (!empty($session[$key]) && is_file((string)$session[$key])) {
            @unlink((string)$session[$key]);
        }
    }
    $session['proc'] = null;
    $session['pipes'] = [];
    $session['initialized'] = false;
}

// Sends one JSON-RPC call (or notification) and returns its response message.
function mcp_rpc(array &$session, string $method, $params = null, bool $notification = false, ?float $timeout = null): array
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
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Cannot encode the MCP request.');
    }
    if (($session['transport'] ?? 'http') === 'stdio') {
        // Restart and re-handshake if the process died or a timed-out call
        // dropped it; the tool list from the original session stays valid.
        if (empty($session['initialized'])
            || empty($session['proc'])
            || !is_resource($session['proc'])) {
            mcp_stdio_close($session);
            mcp_stdio_start($session);
            mcp_stdio_initialize($session, $timeout ?? (float)MCP_STDIO_START_TIMEOUT);
        }
        return mcp_stdio_exchange(
            $session,
            $encoded,
            $notification,
            $id,
            $timeout ?? (float)MCP_REQUEST_TIMEOUT
        );
    }

    $headers = [];
    if (!empty($session['session_id'])) {
        $headers['Mcp-Session-Id'] = (string)$session['session_id'];
    }
    if (!empty($session['protocol'])) {
        $headers['MCP-Protocol-Version'] = (string)$session['protocol'];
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
        'transport' => $server['transport'] ?? 'http',
        'url' => $server['url'],
        'command' => $server['command'] ?? [],
        'cwd' => $server['cwd'] ?? '',
        'env' => $server['env'] ?? [],
        'token' => $server['token'],
        'headers' => $server['headers'],
        'allow_tools' => $server['allow_tools'] ?? [],
        'timeout' => (int)($server['timeout'] ?? 0),
        'session_id' => null,
        'protocol' => MCP_PROTOCOL_VERSION,
        'next_id' => 1,
        'tools' => [],
        'proc' => null,
        'pipes' => [],
        'rxbuf' => '',
        'stderr' => '',
        'initialized' => false,
    ];

    try {
        if ($session['transport'] === 'stdio') {
            mcp_stdio_start($session);
            mcp_stdio_initialize($session, (float)MCP_STDIO_START_TIMEOUT);
        } else {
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
        }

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
    if (($session['transport'] ?? 'http') === 'stdio') {
        mcp_stdio_close($session);
        return;
    }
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

// Removes JSON-Schema metadata keys that strict OpenAI-compatible gateways
// reject when a tool schema comes from an MCP server, and restores empty
// "properties" objects: PHP decodes {} as [] and llama.cpp rejects that with
// "properties must be an object".
function mcp_normalize_schema($value, ?string $parentKey = null)
{
    if (!is_array($value)) {
        return $value;
    }
    if ($parentKey === 'properties' && $value === []) {
        return new stdClass();
    }
    $clean = [];
    foreach ($value as $key => $item) {
        if (is_string($key) && in_array($key, ['$schema', '$id', '$anchor', '$comment'], true)) {
            continue;
        }
        $clean[$key] = mcp_normalize_schema($item, is_string($key) ? $key : null);
    }
    return $clean;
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
            } else {
                $schema = mcp_normalize_schema($schema);
                if (!isset($schema['properties'])) {
                    $schema['properties'] = new stdClass();
                }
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
        . 'MCP servers are connected for this request only and are closed when the request ends. '
        . 'Use their tools when the task needs them and prefer them over guessing. '
        . 'Some servers expose a read-only local filesystem; for large files use head/tail '
        . 'windows, byte ranges, grep for snippets and count_matches for totals instead of '
        . 'whole-file reads. '
        . 'MCP tool names start with mcp_<server>_<tool>.' . "\n"
        . implode("\n", $lines);
}

// Calls one MCP tool and flattens its content blocks into model-friendly text.
function mcp_call_tool(array &$session, string $tool, array $args, int $maxChars = MCP_MAX_RESULT_CHARS): array
{
    $timeout = !empty($session['timeout']) ? (float)$session['timeout'] : null;
    $response = mcp_rpc($session, 'tools/call', [
        'name' => $tool,
        'arguments' => $args === [] ? new stdClass() : $args,
    ], false, $timeout);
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
        $structured = $result['structuredContent'];
        $encoded = json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Many servers mirror the text payload in structuredContent; appending it
        // would duplicate the same text and break strict JSON parsing. The
        // filesystem server uses a single {"content": "..."} mirror.
        $duplicate = is_string($encoded) && trim($encoded) === $textOnly;
        if (!$duplicate && is_array($structured) && count($structured) === 1
            && isset($structured['content']) && is_string($structured['content'])) {
            $duplicate = trim($structured['content']) === trim($textOnly);
        }
        if (!$duplicate && is_string($encoded) && trim($encoded) !== '') {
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
        'server' => (string)$session['name'],
        'tool' => $tool,
    ];
}
