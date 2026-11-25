<?php
declare(strict_types=1);

// A small, self-contained mock server that speaks a useful subset of WireMock's
// admin API (/__admin/mappings, /__admin/requests, /__admin/reset) and stub
// matching. It runs inside the same PHP app because the shared host cannot run
// the Java WireMock process (no Java, no long-running listeners).
//
// Storage is JSON files under mock/data, guarded by an exclusive lock. That keeps
// the mock stateless per request, needs no database, and survives restarts.
//
// MCP tools are exposed by wiremock-mcp.php, which calls the functions below
// directly; the mock endpoint mock/index.php serves the stubs and admin API.

const WM_VERSION = '1.1.0';
const WM_MAX_MAPPINGS = 200;
const WM_MAX_REQUESTS = 500;
const WM_MAX_BODY_BYTES = 262144;
const WM_MAX_DELAY_MS = 5000;
const WM_MAX_TOOL_TEXT = 9000;

function wm_config(array $cfg): array
{
    $mcp = is_array($cfg['mcp']['wiremock'] ?? null) ? $cfg['mcp']['wiremock'] : [];
    $own = is_array($cfg['wiremock'] ?? null) ? $cfg['wiremock'] : [];
    $remoteHeaders = [];
    if (is_array($own['remote_headers'] ?? null)) {
        foreach ($own['remote_headers'] as $name => $value) {
            $remoteHeaders[(string)$name] = (string)$value;
        }
    }
    return [
        // One secret protects both the MCP endpoint and the admin API.
        'token' => trim((string)($mcp['token'] ?? $own['token'] ?? '')),
        // Optional public base URL override; otherwise derived from the request.
        'base_url' => trim((string)($own['base_url'] ?? '')),
        // When set, the MCP tools manage a real Java WireMock server over HTTP
        // instead of the JSON store in mock/data.
        'remote_url' => rtrim(trim((string)($own['remote_url'] ?? $mcp['remote_url'] ?? '')), '/'),
        'remote_token' => trim((string)($own['remote_token'] ?? $mcp['remote_token'] ?? '')),
        'remote_headers' => $remoteHeaders,
    ];
}

function wm_data_dir(): string
{
    return __DIR__ . '/mock/data';
}

function wm_ensure_data_dir(): string
{
    $dir = wm_data_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create the mock data directory.');
    }
    return $dir;
}

// Opens the shared lock file. The caller must unlock and close it in finally.
function wm_lock()
{
    $dir = wm_ensure_data_dir();
    $handle = @fopen($dir . '/store.lock', 'c+');
    if ($handle === false) {
        throw new RuntimeException('Cannot open the mock store lock.');
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new RuntimeException('Cannot lock the mock store.');
    }
    return $handle;
}

function wm_unlock($handle): void
{
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function wm_load_store(string $file, array $default): array
{
    $path = wm_data_dir() . '/' . $file;
    if (!is_file($path)) {
        return $default;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $default;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

function wm_save_store(string $file, array $data): void
{
    $dir = wm_ensure_data_dir();
    $path = $dir . '/' . $file;
    $tmp = $path . '.tmp';
    $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Cannot encode the mock store.');
    }
    if (@file_put_contents($tmp, $encoded) === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot write the mock store.');
    }
}

function wm_mappings_default(): array
{
    return ['next_seq' => 1, 'items' => []];
}

function wm_requests_default(): array
{
    return ['items' => []];
}

function wm_uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function wm_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function wm_text_cut(string $value, int $limit): string
{
    if ($limit <= 0 || wm_text_length($value) <= $limit) {
        return $value;
    }
    return function_exists('mb_substr')
        ? mb_substr($value, 0, $limit, 'UTF-8')
        : substr($value, 0, $limit);
}

function wm_json($value): string
{
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($encoded) ? $encoded : 'null';
}

function wm_regex(string $pattern): ?string
{
    $escaped = str_replace('~', '\\~', $pattern);
    $regex = '~' . $escaped . '~u';
    return @preg_match($regex, '') === false ? null : $regex;
}

// Turns a WireMock matcher object (or a plain scalar) into a checked matcher.
function wm_normalize_matcher($spec, string $where): array
{
    if (is_string($spec) || is_int($spec) || is_float($spec) || is_bool($spec)) {
        return ['equalTo' => (string)$spec];
    }
    if (!is_array($spec)) {
        throw new InvalidArgumentException($where . ' must be a string or a matcher object.');
    }
    $allowed = ['equalTo', 'contains', 'matches', 'absent'];
    $matcher = [];
    foreach ($spec as $key => $value) {
        if (!in_array($key, $allowed, true)) {
            throw new InvalidArgumentException($where . ' has an unsupported matcher "' . $key
                . '". Use equalTo, contains, matches, or absent.');
        }
        if ($key === 'absent') {
            $matcher['absent'] = (bool)$value;
            continue;
        }
        $matcher[$key] = (string)$value;
    }
    if ($matcher === []) {
        throw new InvalidArgumentException($where . ' needs at least one matcher.');
    }
    if (isset($matcher['matches']) && wm_regex($matcher['matches']) === null) {
        throw new InvalidArgumentException($where . ' has an invalid regular expression.');
    }
    return $matcher;
}

function wm_matcher_matches(array $matcher, ?string $actual): bool
{
    if (!empty($matcher['absent'])) {
        return $actual === null || $actual === '';
    }
    if ($actual === null) {
        return false;
    }
    if (array_key_exists('equalTo', $matcher)) {
        return $actual === (string)$matcher['equalTo'];
    }
    if (array_key_exists('contains', $matcher)) {
        return str_contains($actual, (string)$matcher['contains']);
    }
    if (array_key_exists('matches', $matcher)) {
        $regex = wm_regex((string)$matcher['matches']);
        return $regex !== null && @preg_match($regex, $actual) === 1;
    }
    return true;
}

// Validates and normalizes one WireMock mapping. Throws on bad input.
function wm_normalize_mapping($raw, ?string $id = null): array
{
    if (!is_array($raw)) {
        throw new InvalidArgumentException('A mapping must be a JSON object.');
    }
    $request = $raw['request'] ?? null;
    if (!is_array($request)) {
        throw new InvalidArgumentException('A mapping needs a "request" object.');
    }
    $normalizedRequest = [];

    $method = trim((string)($request['method'] ?? ''));
    if ($method !== '') {
        $method = strtoupper($method);
        if (!preg_match('~^[A-Z]{3,10}$~', $method)) {
            throw new InvalidArgumentException('request.method must be an HTTP method or ANY.');
        }
        $normalizedRequest['method'] = $method;
    }

    $pathMatchers = 0;
    foreach (['url', 'urlPath', 'urlPattern', 'urlPathPattern'] as $key) {
        if (!array_key_exists($key, $request)) {
            continue;
        }
        $value = (string)$request[$key];
        if ($value === '') {
            throw new InvalidArgumentException('request.' . $key . ' cannot be empty.');
        }
        if (str_ends_with($key, 'Pattern') && wm_regex($value) === null) {
            throw new InvalidArgumentException('request.' . $key . ' is not a valid regular expression.');
        }
        $normalizedRequest[$key] = $value;
        $pathMatchers++;
    }
    if ($pathMatchers === 0) {
        throw new InvalidArgumentException('A mapping needs url, urlPath, urlPattern, or urlPathPattern. '
            . 'A catch-all stub is not allowed here.');
    }

    foreach (['queryParameters', 'headers'] as $key) {
        if (!array_key_exists($key, $request)) {
            continue;
        }
        if (!is_array($request[$key])) {
            throw new InvalidArgumentException('request.' . $key . ' must be an object.');
        }
        $map = [];
        foreach ($request[$key] as $name => $spec) {
            $map[(string)$name] = wm_normalize_matcher($spec, 'request.' . $key . '.' . $name);
        }
        $normalizedRequest[$key] = $map;
    }

    if (array_key_exists('bodyPatterns', $request)) {
        if (!is_array($request['bodyPatterns'])) {
            throw new InvalidArgumentException('request.bodyPatterns must be an array.');
        }
        $patterns = [];
        foreach ($request['bodyPatterns'] as $index => $spec) {
            $patterns[] = wm_normalize_matcher($spec, 'request.bodyPatterns[' . $index . ']');
        }
        $normalizedRequest['bodyPatterns'] = $patterns;
    }

    $response = $raw['response'] ?? [];
    if (!is_array($response)) {
        throw new InvalidArgumentException('A mapping "response" must be an object.');
    }
    $normalizedResponse = [];
    $status = (int)($response['status'] ?? 200);
    if ($status < 100 || $status > 599) {
        throw new InvalidArgumentException('response.status must be between 100 and 599.');
    }
    $normalizedResponse['status'] = $status;

    if (array_key_exists('headers', $response)) {
        if (!is_array($response['headers'])) {
            throw new InvalidArgumentException('response.headers must be an object.');
        }
        $headers = [];
        foreach ($response['headers'] as $name => $value) {
            $headers[(string)$name] = (string)$value;
        }
        $normalizedResponse['headers'] = $headers;
    }

    if (array_key_exists('base64Body', $response)) {
        $decoded = base64_decode((string)$response['base64Body'], true);
        if ($decoded === false) {
            throw new InvalidArgumentException('response.base64Body is not valid base64.');
        }
        $normalizedResponse['base64Body'] = (string)$response['base64Body'];
    } elseif (array_key_exists('jsonBody', $response)) {
        $normalizedResponse['jsonBody'] = $response['jsonBody'];
    } elseif (array_key_exists('body', $response)) {
        $normalizedResponse['body'] = wm_text_cut((string)$response['body'], WM_MAX_BODY_BYTES);
    }

    $delay = (int)($response['fixedDelayMilliseconds'] ?? 0);
    if ($delay < 0) {
        throw new InvalidArgumentException('response.fixedDelayMilliseconds cannot be negative.');
    }
    if ($delay > 0) {
        $normalizedResponse['fixedDelayMilliseconds'] = min($delay, WM_MAX_DELAY_MS);
    }

    $mappingId = $id !== null && $id !== '' ? $id : (string)($raw['id'] ?? '');
    if (!preg_match('~^[A-Za-z0-9_-]{1,64}$~', $mappingId)) {
        $mappingId = wm_uuid();
    }

    $mapping = [
        'id' => $mappingId,
        'request' => $normalizedRequest,
        'response' => $normalizedResponse,
    ];
    $name = trim((string)($raw['name'] ?? ''));
    if ($name !== '') {
        $mapping['name'] = wm_text_cut($name, 200);
    }
    $priority = (int)($raw['priority'] ?? 5);
    $mapping['priority'] = max(1, min(1000, $priority));
    if (isset($raw['metadata']) && is_array($raw['metadata'])) {
        $mapping['metadata'] = $raw['metadata'];
    }
    return $mapping;
}

// Builds a mapping from the flat arguments used by the MCP tools.
function wm_mapping_from_args(array $args, ?string $id = null): array
{
    $request = [];
    $method = trim((string)($args['method'] ?? ''));
    if ($method !== '' && strtoupper($method) !== 'ANY') {
        $request['method'] = $method;
    }
    if (isset($args['url']) && trim((string)$args['url']) !== '') {
        $request['url'] = (string)$args['url'];
    }
    if (isset($args['url_path']) && trim((string)$args['url_path']) !== '') {
        $request['urlPath'] = (string)$args['url_path'];
    }
    if (isset($args['url_pattern']) && trim((string)$args['url_pattern']) !== '') {
        $request['urlPattern'] = (string)$args['url_pattern'];
    }
    if (isset($args['url_path_pattern']) && trim((string)$args['url_path_pattern']) !== '') {
        $request['urlPathPattern'] = (string)$args['url_path_pattern'];
    }
    if (isset($args['query']) && is_array($args['query']) && $args['query'] !== []) {
        $request['queryParameters'] = [];
        foreach ($args['query'] as $name => $value) {
            $request['queryParameters'][(string)$name] = ['equalTo' => (string)$value];
        }
    }
    if (isset($args['request_headers']) && is_array($args['request_headers']) && $args['request_headers'] !== []) {
        $request['headers'] = [];
        foreach ($args['request_headers'] as $name => $value) {
            $request['headers'][(string)$name] = ['equalTo' => (string)$value];
        }
    }
    if (isset($args['body_contains']) && trim((string)$args['body_contains']) !== '') {
        $request['bodyPatterns'] = [['contains' => (string)$args['body_contains']]];
    }

    $response = [];
    if (isset($args['status']) && $args['status'] !== '') {
        $response['status'] = (int)$args['status'];
    }
    if (isset($args['response_headers']) && is_array($args['response_headers']) && $args['response_headers'] !== []) {
        $response['headers'] = [];
        foreach ($args['response_headers'] as $name => $value) {
            $response['headers'][(string)$name] = (string)$value;
        }
    }
    if (array_key_exists('json', $args) && $args['json'] !== null) {
        $response['jsonBody'] = $args['json'];
    } elseif (array_key_exists('body', $args) && $args['body'] !== null) {
        $response['body'] = (string)$args['body'];
    }
    if (isset($args['delay_ms']) && (int)$args['delay_ms'] > 0) {
        $response['fixedDelayMilliseconds'] = (int)$args['delay_ms'];
    }

    $raw = [
        'id' => $id ?? (string)($args['id'] ?? ''),
        'request' => $request,
        'response' => $response,
        'priority' => $args['priority'] ?? 5,
    ];
    if (isset($args['name']) && trim((string)$args['name']) !== '') {
        $raw['name'] = (string)$args['name'];
    }
    return wm_normalize_mapping($raw, $id);
}

function wm_mapping_label(array $mapping): string
{
    $request = is_array($mapping['request'] ?? null) ? $mapping['request'] : [];
    $method = (string)($request['method'] ?? 'ANY');
    foreach (['url', 'urlPath', 'urlPattern', 'urlPathPattern'] as $key) {
        if (isset($request[$key])) {
            $suffix = str_ends_with($key, 'Pattern') ? ' (regex)' : '';
            return $method . ' ' . (string)$request[$key] . $suffix;
        }
    }
    return $method . ' *';
}

function wm_mapping_summary(array $mapping): array
{
    $response = is_array($mapping['response'] ?? null) ? $mapping['response'] : [];
    return [
        'id' => (string)($mapping['id'] ?? ''),
        'name' => (string)($mapping['name'] ?? ''),
        'priority' => (int)($mapping['priority'] ?? 5),
        'match' => wm_mapping_label($mapping),
        'status' => (int)($response['status'] ?? 200),
        'delay_ms' => (int)($response['fixedDelayMilliseconds'] ?? 0),
    ];
}

function wm_read_mappings(): array
{
    $store = wm_load_store('mappings.json', wm_mappings_default());
    $items = is_array($store['items'] ?? null) ? $store['items'] : [];
    $clean = [];
    foreach ($items as $item) {
        if (!is_array($item) || !is_array($item['mapping'] ?? null)) {
            continue;
        }
        $clean[] = [
            'seq' => (int)($item['seq'] ?? 0),
            'mapping' => $item['mapping'],
        ];
    }
    return ['next_seq' => (int)($store['next_seq'] ?? 1), 'items' => $clean];
}

function wm_sorted_mappings(array $items): array
{
    usort($items, static function (array $a, array $b): int {
        $pa = (int)($a['mapping']['priority'] ?? 5);
        $pb = (int)($b['mapping']['priority'] ?? 5);
        if ($pa !== $pb) {
            return $pa <=> $pb;
        }
        return ((int)$a['seq']) <=> ((int)$b['seq']);
    });
    return $items;
}

function wm_create_mapping(array $mapping): array
{
    $lock = wm_lock();
    try {
        $store = wm_read_mappings();
        if (count($store['items']) >= WM_MAX_MAPPINGS) {
            throw new RuntimeException('The mock server already holds ' . WM_MAX_MAPPINGS
                . ' mappings; delete some first.');
        }
        foreach ($store['items'] as $item) {
            if (($item['mapping']['id'] ?? '') === $mapping['id']) {
                throw new InvalidArgumentException('A mapping with id ' . $mapping['id'] . ' already exists.');
            }
        }
        $store['items'][] = ['seq' => $store['next_seq'], 'mapping' => $mapping];
        $store['next_seq'] = $store['next_seq'] + 1;
        wm_save_store('mappings.json', $store);
        return $mapping;
    } finally {
        wm_unlock($lock);
    }
}

function wm_update_mapping(string $id, array $mapping): array
{
    $lock = wm_lock();
    try {
        $store = wm_read_mappings();
        $found = false;
        foreach ($store['items'] as $index => $item) {
            if (($item['mapping']['id'] ?? '') !== $id) {
                continue;
            }
            $mapping['id'] = $id;
            $store['items'][$index]['mapping'] = $mapping;
            $found = true;
            break;
        }
        if (!$found) {
            throw new InvalidArgumentException('No mapping with id ' . $id . '.');
        }
        wm_save_store('mappings.json', $store);
        return $mapping;
    } finally {
        wm_unlock($lock);
    }
}

function wm_delete_mapping(string $id): bool
{
    $lock = wm_lock();
    try {
        $store = wm_read_mappings();
        $kept = [];
        $deleted = false;
        foreach ($store['items'] as $item) {
            if (($item['mapping']['id'] ?? '') === $id) {
                $deleted = true;
                continue;
            }
            $kept[] = $item;
        }
        if ($deleted) {
            $store['items'] = $kept;
            wm_save_store('mappings.json', $store);
        }
        return $deleted;
    } finally {
        wm_unlock($lock);
    }
}

function wm_get_mapping(string $id): ?array
{
    foreach (wm_read_mappings()['items'] as $item) {
        if (($item['mapping']['id'] ?? '') === $id) {
            return $item['mapping'];
        }
    }
    return null;
}

function wm_reset_mappings(): void
{
    $lock = wm_lock();
    try {
        wm_save_store('mappings.json', wm_mappings_default());
    } finally {
        wm_unlock($lock);
    }
}

function wm_request_from_server(): array
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = rawurldecode((string)(parse_url($uri, PHP_URL_PATH) ?: '/'));
    $query = (string)(parse_url($uri, PHP_URL_QUERY) ?? '');
    $queryParams = [];
    if ($query !== '') {
        parse_str($query, $parsed);
        foreach ($parsed as $name => $value) {
            $queryParams[(string)$name] = is_array($value)
                ? array_values(array_map('strval', $value))
                : [(string)$value];
        }
    }
    $headers = [];
    if (function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $name => $value) {
            $headers[strtolower((string)$name)] = (string)$value;
        }
    } else {
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string)$key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string)$key, 5)))] = (string)$value;
            }
        }
    }
    $body = (string)file_get_contents('php://input');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443' ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return [
        'method' => strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
        'path' => $path,
        'query' => $query,
        'url' => $query === '' ? $path : $path . '?' . $query,
        'absolute_url' => $scheme . '://' . $host . $uri,
        'query_params' => $queryParams,
        'headers' => $headers,
        'body' => wm_text_cut($body, WM_MAX_BODY_BYTES),
    ];
}

function wm_mapping_matches(array $mapping, array $request): bool
{
    $spec = is_array($mapping['request'] ?? null) ? $mapping['request'] : [];

    $method = strtoupper((string)($spec['method'] ?? ''));
    if ($method !== '' && $method !== 'ANY' && $method !== $request['method']) {
        return false;
    }
    if (isset($spec['url']) && $spec['url'] !== $request['url']) {
        return false;
    }
    if (isset($spec['urlPath']) && $spec['urlPath'] !== $request['path']) {
        return false;
    }
    if (isset($spec['urlPattern'])) {
        $regex = wm_regex((string)$spec['urlPattern']);
        if ($regex === null || @preg_match($regex, $request['url']) !== 1) {
            return false;
        }
    }
    if (isset($spec['urlPathPattern'])) {
        $regex = wm_regex((string)$spec['urlPathPattern']);
        if ($regex === null || @preg_match($regex, $request['path']) !== 1) {
            return false;
        }
    }
    foreach ((array)($spec['queryParameters'] ?? []) as $name => $matcher) {
        $values = $request['query_params'][(string)$name] ?? [];
        if (!wm_matcher_matches((array)$matcher, $values === [] ? null : implode(',', $values))) {
            return false;
        }
    }
    foreach ((array)($spec['headers'] ?? []) as $name => $matcher) {
        $key = strtolower((string)$name);
        if (!wm_matcher_matches((array)$matcher, $request['headers'][$key] ?? null)) {
            return false;
        }
    }
    foreach ((array)($spec['bodyPatterns'] ?? []) as $matcher) {
        if (!wm_matcher_matches((array)$matcher, $request['body'])) {
            return false;
        }
    }
    return true;
}

function wm_find_mapping(array $items, array $request): ?array
{
    foreach (wm_sorted_mappings($items) as $item) {
        if (wm_mapping_matches($item['mapping'], $request)) {
            return $item['mapping'];
        }
    }
    return null;
}

function wm_response_for(array $mapping, string $mappingId): array
{
    $spec = is_array($mapping['response'] ?? null) ? $mapping['response'] : [];
    $status = (int)($spec['status'] ?? 200);
    $headers = [];
    foreach ((array)($spec['headers'] ?? []) as $name => $value) {
        $headers[(string)$name] = (string)$value;
    }

    $body = '';
    if (array_key_exists('base64Body', $spec)) {
        $decoded = base64_decode((string)$spec['base64Body'], true);
        $body = $decoded === false ? '' : $decoded;
    } elseif (array_key_exists('jsonBody', $spec)) {
        $body = wm_json($spec['jsonBody']);
        $hasType = false;
        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string)$name, 'Content-Type') === 0) {
                $hasType = true;
                break;
            }
        }
        if (!$hasType) {
            $headers['Content-Type'] = 'application/json';
        }
    } elseif (array_key_exists('body', $spec)) {
        $body = (string)$spec['body'];
    }

    $hasType = false;
    foreach (array_keys($headers) as $name) {
        if (strcasecmp((string)$name, 'Content-Type') === 0) {
            $hasType = true;
            break;
        }
    }
    if ($body !== '' && !$hasType) {
        $headers['Content-Type'] = 'text/plain; charset=utf-8';
    }
    $headers['X-Mock-Mapping-Id'] = $mappingId;
    $headers['X-Robots-Tag'] = 'noindex';
    $headers['Cache-Control'] = 'no-store';

    $delay = (int)($spec['fixedDelayMilliseconds'] ?? 0);
    return [
        'status' => $status,
        'headers' => $headers,
        'body' => wm_text_cut($body, WM_MAX_BODY_BYTES * 2),
        'delay_ms' => max(0, min($delay, WM_MAX_DELAY_MS)),
    ];
}

function wm_log_request(array $request, ?array $mapping): void
{
    $lock = wm_lock();
    try {
        $store = wm_load_store('requests.json', wm_requests_default());
        $items = is_array($store['items'] ?? null) ? $store['items'] : [];
        $items[] = [
            'id' => wm_uuid(),
            'at' => date('c'),
            'method' => $request['method'],
            'url' => $request['url'],
            'absolute_url' => $request['absolute_url'],
            'headers' => $request['headers'],
            'body' => wm_text_cut((string)$request['body'], 4000),
            'matched' => $mapping !== null,
            'mapping_id' => $mapping !== null ? (string)($mapping['id'] ?? '') : '',
            'mapping_name' => $mapping !== null ? (string)($mapping['name'] ?? '') : '',
        ];
        if (count($items) > WM_MAX_REQUESTS) {
            $items = array_slice($items, -WM_MAX_REQUESTS);
        }
        wm_save_store('requests.json', ['items' => $items]);
    } finally {
        wm_unlock($lock);
    }
}

function wm_read_requests(): array
{
    $store = wm_load_store('requests.json', wm_requests_default());
    $items = is_array($store['items'] ?? null) ? $store['items'] : [];
    return array_values(array_filter($items, 'is_array'));
}

function wm_reset_requests(): void
{
    $lock = wm_lock();
    try {
        wm_save_store('requests.json', wm_requests_default());
    } finally {
        wm_unlock($lock);
    }
}

// Absolute URL of this MCP endpoint, derived from the live request so the
// Server Card is correct on localhost and on the deployed host.
function wm_mcp_public_url(array $cfg): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443' ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($host !== '' && $script !== '' && $script !== '/') {
        return $scheme . '://' . $host . $script;
    }
    $configured = trim((string)($cfg['mcp']['wiremock']['url'] ?? ''));
    if ($configured !== '') {
        return $configured;
    }
    return 'http://localhost/wiremock-mcp.php';
}

// MCP Server Card (SEP-2127) for pre-connection discovery. Public metadata only.
function wm_server_card(array $cfg): array
{
    $url = wm_mcp_public_url($cfg);
    $website = rtrim((string)preg_replace('~/[^/]+$~', '', $url), '/');
    return [
        '$schema' => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
        'name' => 'ru.tw1.co542363/wiremock',
        'title' => 'WireMock Mock Server',
        'description' => 'WireMock-compatible mock server with tools to create, update, and inspect HTTP stubs.',
        'version' => WM_VERSION,
        'websiteUrl' => $website === '' ? $url : $website . '/',
        'remotes' => [
            [
                'type' => 'streamable-http',
                'url' => $url,
                'supportedProtocolVersions' => ['2025-06-18'],
                'headers' => [
                    [
                        'name' => 'Authorization',
                        'description' => 'Bearer token for the WireMock MCP endpoint.',
                        'isRequired' => true,
                        'isSecret' => true,
                    ],
                ],
            ],
        ],
    ];
}

function wm_public_base(array $cfg): string
{
    $configured = wm_config($cfg)['base_url'];
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443' ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    // mock/index.php already lives at the mock base; the MCP endpoint sits one
    // level above it and must append /mock.
    $isMockIndex = basename($script) === 'index.php' && basename($dir) === 'mock';
    $basePath = $isMockIndex ? $dir : $dir . '/mock';
    if ($basePath === '') {
        $basePath = '/mock';
    }
    return $scheme . '://' . $host . $basePath;
}

// Serves one mock or admin request. Returns [status, headers, body].
function wm_serve(array $cfg): array
{
    $request = wm_request_from_server();
    $basePath = rtrim((string)(parse_url(wm_public_base($cfg), PHP_URL_PATH) ?? ''), '/');

    // With mod_rewrite the mock path is part of REQUEST_URI. Without it the
    // front controller is called as mock/index.php/<path>, so PATH_INFO wins.
    $path = $request['path'];
    $pathInfo = (string)($_SERVER['PATH_INFO'] ?? '');
    if ($pathInfo !== '') {
        $path = rawurldecode($pathInfo);
    }
    if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
        $path = substr($path, strlen($basePath));
    }
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . ltrim($path, '/');
    }
    $request['path'] = $path;
    $request['url'] = $request['query'] === '' ? $path : $path . '?' . $request['query'];
    $request['absolute_url'] = wm_public_base($cfg) . $request['url'];

    if ($path === '/__admin' || str_starts_with($path, '/__admin/')) {
        return wm_admin_request($cfg, $request['method'], $path, $request);
    }

    $items = wm_read_mappings()['items'];
    $mapping = wm_find_mapping($items, $request);
    wm_log_request($request, $mapping);
    if ($mapping === null) {
        return [
            'status' => 404,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Robots-Tag' => 'noindex',
                'Cache-Control' => 'no-store',
            ],
            'body' => wm_json([
                'error' => 'No matching stub mapping.',
                'method' => $request['method'],
                'url' => $request['url'],
                'hint' => 'Create a mapping with the wiremock MCP tools or POST /__admin/mappings.',
            ]),
            'delay_ms' => 0,
        ];
    }

    return wm_response_for($mapping, (string)$mapping['id']);
}

function wm_admin_error(int $status, string $message): array
{
    return [
        'status' => $status,
        'headers' => ['Content-Type' => 'application/json', 'X-Robots-Tag' => 'noindex', 'Cache-Control' => 'no-store'],
        'body' => wm_json(['error' => $message]),
        'delay_ms' => 0,
    ];
}

function wm_admin_json(int $status, $payload): array
{
    return [
        'status' => $status,
        'headers' => ['Content-Type' => 'application/json', 'X-Robots-Tag' => 'noindex', 'Cache-Control' => 'no-store'],
        'body' => $status === 204 ? '' : wm_json($payload),
        'delay_ms' => 0,
    ];
}

function wm_admin_authorized(array $cfg, array $request): bool
{
    $token = wm_config($cfg)['token'];
    if ($token === '') {
        return false;
    }
    $auth = (string)($request['headers']['authorization'] ?? '');
    if (preg_match('~^Bearer\s+(.+)$~i', trim($auth), $m)) {
        return hash_equals($token, trim($m[1]));
    }
    $direct = (string)($request['headers']['x-admin-token'] ?? '');
    return $direct !== '' && hash_equals($token, $direct);
}

// WireMock-compatible admin API subset.
function wm_admin_request(array $cfg, string $method, string $path, array $request): array
{
    if (wm_config($cfg)['token'] === '') {
        return wm_admin_error(503, 'The mock admin token is not configured.');
    }
    if (!wm_admin_authorized($cfg, $request)) {
        return [
            'status' => 401,
            'headers' => [
                'Content-Type' => 'application/json',
                'WWW-Authenticate' => 'Bearer',
                'X-Robots-Tag' => 'noindex',
            ],
            'body' => wm_json(['error' => 'Unauthorized. Send Authorization: Bearer <token>.']),
            'delay_ms' => 0,
        ];
    }

    $method = strtoupper($method);
    $path = rtrim($path, '/');
    if ($path === '') {
        $path = '/';
    }

    if ($path === '/__admin' && $method === 'GET') {
        return wm_admin_json(200, [
            'status' => 'healthy',
            'version' => 'wiremock-php/' . WM_VERSION,
            'mappings' => count(wm_read_mappings()['items']),
            'requests' => count(wm_read_requests()),
            'base_url' => wm_public_base($cfg),
        ]);
    }
    if ($path === '/__admin/health' && $method === 'GET') {
        return wm_admin_json(200, ['status' => 'healthy', 'version' => 'wiremock-php/' . WM_VERSION]);
    }
    if ($path === '/__admin/reset' && $method === 'POST') {
        wm_reset_mappings();
        wm_reset_requests();
        return wm_admin_json(200, ['reset' => true]);
    }
    if ($path === '/__admin/mappings/reset' && $method === 'POST') {
        wm_reset_mappings();
        return wm_admin_json(200, ['reset' => true]);
    }
    if ($path === '/__admin/requests/reset' && $method === 'POST') {
        wm_reset_requests();
        return wm_admin_json(200, ['reset' => true]);
    }
    if ($path === '/__admin/mappings' && $method === 'GET') {
        $mappings = array_map(static fn(array $item): array => $item['mapping'], wm_sorted_mappings(wm_read_mappings()['items']));
        return wm_admin_json(200, ['mappings' => $mappings, 'meta' => ['total' => count($mappings)]]);
    }
    if ($path === '/__admin/mappings' && $method === 'POST') {
        $body = json_decode((string)$request['body'], true);
        if (!is_array($body)) {
            return wm_admin_error(400, 'The request body must be a JSON mapping.');
        }
        try {
            if (isset($body['mappings']) && is_array($body['mappings'])) {
                $created = [];
                foreach ($body['mappings'] as $raw) {
                    $created[] = wm_create_mapping(wm_normalize_mapping($raw));
                }
                return wm_admin_json(201, ['mappings' => $created, 'meta' => ['total' => count($created)]]);
            }
            $mapping = wm_normalize_mapping($body);
            return wm_admin_json(201, wm_create_mapping($mapping));
        } catch (Throwable $e) {
            return wm_admin_error(422, $e->getMessage());
        }
    }
    if (preg_match('~^/__admin/mappings/([A-Za-z0-9_-]{1,64})$~', $path, $m)) {
        $id = $m[1];
        if ($method === 'GET') {
            $mapping = wm_get_mapping($id);
            return $mapping === null ? wm_admin_error(404, 'No mapping with id ' . $id . '.') : wm_admin_json(200, $mapping);
        }
        if ($method === 'DELETE') {
            return wm_delete_mapping($id) ? wm_admin_json(204, null) : wm_admin_error(404, 'No mapping with id ' . $id . '.');
        }
        if ($method === 'PUT') {
            $body = json_decode((string)$request['body'], true);
            if (!is_array($body)) {
                return wm_admin_error(400, 'The request body must be a JSON mapping.');
            }
            try {
                return wm_admin_json(200, wm_update_mapping($id, wm_normalize_mapping($body, $id)));
            } catch (Throwable $e) {
                return wm_admin_error(422, $e->getMessage());
            }
        }
    }
    if ($path === '/__admin/requests' && $method === 'GET') {
        $requests = array_map(static function (array $entry): array {
            return [
                'id' => $entry['id'],
                'request' => [
                    'url' => $entry['url'],
                    'absoluteUrl' => $entry['absolute_url'],
                    'method' => $entry['method'],
                    'headers' => $entry['headers'],
                    'body' => $entry['body'],
                    'loggedDateString' => $entry['at'],
                ],
                'wasMatched' => (bool)$entry['matched'],
                'stubMapping' => $entry['matched']
                    ? ['id' => $entry['mapping_id'], 'name' => $entry['mapping_name']]
                    : null,
            ];
        }, wm_read_requests());
        return wm_admin_json(200, ['requests' => $requests, 'meta' => ['total' => count($requests)]]);
    }
    if ($path === '/__admin/requests/find' && $method === 'POST') {
        $criteria = json_decode((string)$request['body'], true);
        $criteria = is_array($criteria) ? $criteria : [];
        $matches = array_values(array_filter(wm_read_requests(), static function (array $entry) use ($criteria): bool {
            if (isset($criteria['method']) && strtoupper((string)$criteria['method']) !== $entry['method']) {
                return false;
            }
            if (isset($criteria['url']) && (string)$criteria['url'] !== $entry['url']) {
                return false;
            }
            if (isset($criteria['urlPath']) && (string)$criteria['urlPath'] !== (string)(parse_url($entry['url'], PHP_URL_PATH) ?: '')) {
                return false;
            }
            return true;
        }));
        return wm_admin_json(200, ['requests' => $matches, 'meta' => ['total' => count($matches)]]);
    }

    return wm_admin_error(404, 'Unknown admin endpoint ' . $method . ' ' . $path . '.');
}

// ---------------------------------------------------------------------------
// Remote backend: when wiremock.remote_url is set, the MCP tools manage a real
// Java WireMock server over its /__admin HTTP API instead of the JSON store in
// mock/data. The host cannot run Java, so this mode is opt-in.

function wm_remote_enabled(array $cfg): bool
{
    return wm_config($cfg)['remote_url'] !== '';
}

// Sends one HTTP request and decodes a JSON response. Throws on transport errors.
function wm_http_json(string $method, string $url, array $headers = [], $body = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for the remote WireMock backend.');
    }
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Cannot initialize cURL for the remote WireMock request.');
    }
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ': ' . $value;
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_FRESH_CONNECT => true,
        CURLOPT_HTTPHEADER => $headerLines,
        CURLOPT_USERAGENT => 'ai-text-webapp-wiremock/' . WM_VERSION,
    ];
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = is_string($body) ? $body : wm_json($body);
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('Remote WireMock request failed: '
            . ($error !== '' ? $error : 'unknown cURL error'));
    }
    $decoded = $raw === '' ? null : json_decode((string)$raw, true);
    return ['status' => $status, 'body' => (string)$raw, 'json' => $decoded];
}

// Calls the remote admin API. With $allow404, a missing resource is returned
// instead of thrown so delete can report a clean "not found".
function wm_remote_request(array $cfg, string $method, string $path, $body = null, bool $allow404 = false): array
{
    $conf = wm_config($cfg);
    if ($conf['remote_url'] === '') {
        throw new RuntimeException('The remote WireMock URL is not configured.');
    }
    $headers = ['Accept' => 'application/json'];
    if ($body !== null) {
        $headers['Content-Type'] = 'application/json';
    }
    if ($conf['remote_token'] !== '') {
        $headers['Authorization'] = 'Bearer ' . $conf['remote_token'];
    }
    foreach ($conf['remote_headers'] as $name => $value) {
        $headers[$name] = $value;
    }

    $result = wm_http_json($method, $conf['remote_url'] . $path, $headers, $body);
    if ($allow404 && $result['status'] === 404) {
        return $result;
    }
    if ($result['status'] < 200 || $result['status'] >= 300) {
        $detail = '';
        if (is_array($result['json'])) {
            $detail = (string)($result['json']['message'] ?? $result['json']['error'] ?? '');
        }
        if ($detail === '') {
            $detail = wm_text_cut(trim($result['body']), 300);
        }
        throw new RuntimeException('Remote WireMock returned HTTP ' . $result['status']
            . ($detail !== '' ? ': ' . $detail : '.'));
    }
    return $result;
}

// Fetches remote mappings in the same item shape the local store uses, so the
// existing summaries, sorting, and matcher can be reused.
function wm_remote_mapping_items(array $cfg): array
{
    $result = wm_remote_request($cfg, 'GET', '/__admin/mappings?limit=1000');
    $mappings = is_array($result['json']['mappings'] ?? null) ? $result['json']['mappings'] : [];
    $items = [];
    $seq = 0;
    foreach ($mappings as $mapping) {
        if (!is_array($mapping)) {
            continue;
        }
        $items[] = ['seq' => $seq++, 'mapping' => $mapping];
    }
    return $items;
}

function wm_remote_requests(array $cfg): array
{
    $result = wm_remote_request($cfg, 'GET', '/__admin/requests?limit=1000');
    $requests = is_array($result['json']['requests'] ?? null) ? $result['json']['requests'] : [];
    return array_values(array_filter($requests, 'is_array'));
}

function wm_mcp_call_tool_remote(array $cfg, string $name, array $args): array
{
    $conf = wm_config($cfg);
    // Public base used in call_url/absolute_url; admin calls always use remote_url.
    $publicBase = $conf['base_url'] !== '' ? $conf['base_url'] : $conf['remote_url'];

    switch ($name) {
        case 'get_mock_info':
            $health = [];
            try {
                $health = wm_remote_request($cfg, 'GET', '/__admin/health')['json'];
            } catch (Throwable $e) {
                $health = ['status' => 'unreachable', 'message' => $e->getMessage()];
            }
            $requestCount = 0;
            try {
                $probe = wm_remote_request($cfg, 'GET', '/__admin/requests?limit=1');
                $requestCount = (int)($probe['json']['meta']['total'] ?? 0);
            } catch (Throwable $e) {
                $requestCount = 0;
            }
            return [
                'backend' => 'remote-java-wiremock',
                'base_url' => $publicBase,
                'admin_url' => $conf['remote_url'] . '/__admin',
                'health' => is_array($health) ? (string)($health['status'] ?? '') : '',
                'version' => is_array($health) ? (string)($health['version'] ?? '') : '',
                'mappings' => count(wm_remote_mapping_items($cfg)),
                'requests' => $requestCount,
                'note' => 'Tools proxy to the remote Java WireMock server. Stubs are served under base_url; '
                    . 'the local PHP mock store is not used while wiremock.remote_url is set.',
            ];

        case 'list_mappings':
            $limit = max(1, min(WM_MAX_MAPPINGS, (int)($args['limit'] ?? 50)));
            $items = wm_sorted_mappings(wm_remote_mapping_items($cfg));
            $summaries = [];
            foreach (array_slice($items, 0, $limit) as $item) {
                $summaries[] = wm_mapping_summary($item['mapping']);
            }
            return [
                'backend' => 'remote-java-wiremock',
                'mappings' => $summaries,
                'total' => count($items),
                'returned' => count($summaries),
            ];

        case 'get_mapping':
            $id = trim((string)($args['id'] ?? ''));
            if ($id === '') {
                throw new InvalidArgumentException('id is required.');
            }
            $result = wm_remote_request($cfg, 'GET', '/__admin/mappings/' . rawurlencode($id), null, true);
            if ($result['status'] === 404 || !is_array($result['json'])) {
                throw new InvalidArgumentException('No mapping with id ' . $id . '.');
            }
            return ['backend' => 'remote-java-wiremock', 'mapping' => $result['json']];

        case 'create_mapping':
            $mapping = wm_mapping_from_args($args);
            $created = wm_remote_request($cfg, 'POST', '/__admin/mappings', $mapping);
            $stored = is_array($created['json']) ? $created['json'] : $mapping;
            $id = (string)($stored['id'] ?? $mapping['id']);
            $result = [
                'backend' => 'remote-java-wiremock',
                'id' => $id,
                'mapping' => $stored,
            ];
            $request = is_array($stored['request'] ?? null) ? $stored['request'] : $mapping['request'];
            if (isset($request['urlPath'])) {
                $result['call_url'] = $publicBase . $request['urlPath'];
            } elseif (isset($request['url'])) {
                $result['call_url'] = $publicBase . $request['url'];
            }
            return $result;

        case 'update_mapping':
            $id = trim((string)($args['id'] ?? ''));
            if ($id === '') {
                throw new InvalidArgumentException('id is required.');
            }
            $mapping = wm_mapping_from_args($args, $id);
            $updated = wm_remote_request($cfg, 'PUT', '/__admin/mappings/' . rawurlencode($id), $mapping);
            return [
                'backend' => 'remote-java-wiremock',
                'id' => $id,
                'mapping' => is_array($updated['json']) ? $updated['json'] : $mapping,
            ];

        case 'delete_mapping':
            $id = trim((string)($args['id'] ?? ''));
            if ($id === '') {
                throw new InvalidArgumentException('id is required.');
            }
            $deleted = wm_remote_request($cfg, 'DELETE', '/__admin/mappings/' . rawurlencode($id), null, true);
            if ($deleted['status'] === 404) {
                throw new InvalidArgumentException('No mapping with id ' . $id . '.');
            }
            return ['backend' => 'remote-java-wiremock', 'deleted' => true, 'id' => $id];

        case 'reset_mappings':
            wm_remote_request($cfg, 'POST', '/__admin/mappings/reset');
            return ['backend' => 'remote-java-wiremock', 'reset' => true];

        case 'list_requests':
            $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
            $methodFilter = strtoupper(trim((string)($args['method'] ?? '')));
            $urlFilter = trim((string)($args['url_contains'] ?? ''));
            $matchedFilter = array_key_exists('matched', $args) ? (bool)$args['matched'] : null;
            $items = array_reverse(wm_remote_requests($cfg));
            $selected = [];
            foreach ($items as $entry) {
                $req = is_array($entry['request'] ?? null) ? $entry['request'] : [];
                $entryMethod = strtoupper((string)($req['method'] ?? ''));
                $entryUrl = (string)($req['url'] ?? '');
                $entryMatched = (bool)($entry['wasMatched'] ?? false);
                if ($methodFilter !== '' && $entryMethod !== $methodFilter) {
                    continue;
                }
                if ($urlFilter !== '' && !str_contains($entryUrl, $urlFilter)) {
                    continue;
                }
                if ($matchedFilter !== null && $entryMatched !== $matchedFilter) {
                    continue;
                }
                $stub = is_array($entry['stubMapping'] ?? null) ? $entry['stubMapping'] : [];
                $selected[] = [
                    'id' => (string)($entry['id'] ?? ''),
                    'at' => (string)($req['loggedDateString'] ?? ''),
                    'method' => $entryMethod,
                    'url' => $entryUrl,
                    'matched' => $entryMatched,
                    'mapping_id' => (string)($stub['id'] ?? ''),
                    'mapping_name' => (string)($stub['name'] ?? ''),
                    'body' => wm_text_cut((string)($req['body'] ?? ''), 500),
                ];
                if (count($selected) >= $limit) {
                    break;
                }
            }
            return [
                'backend' => 'remote-java-wiremock',
                'requests' => $selected,
                'total' => count($items),
                'returned' => count($selected),
            ];

        case 'reset_requests':
            wm_remote_request($cfg, 'DELETE', '/__admin/requests');
            return ['backend' => 'remote-java-wiremock', 'reset' => true];

        case 'match_request':
            $path = trim((string)($args['url_path'] ?? ''));
            if ($path === '') {
                throw new InvalidArgumentException('url_path is required.');
            }
            if (!str_starts_with($path, '/')) {
                $path = '/' . $path;
            }
            $queryParams = [];
            $query = '';
            if (isset($args['query']) && is_array($args['query'])) {
                $pairs = [];
                foreach ($args['query'] as $key => $value) {
                    $queryParams[(string)$key] = [(string)$value];
                    $pairs[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
                }
                $query = implode('&', $pairs);
            }
            $headers = [];
            if (isset($args['headers']) && is_array($args['headers'])) {
                foreach ($args['headers'] as $key => $value) {
                    $headers[strtolower((string)$key)] = (string)$value;
                }
            }
            $request = [
                'method' => strtoupper(trim((string)($args['method'] ?? 'GET'))),
                'path' => $path,
                'query' => $query,
                'url' => $query === '' ? $path : $path . '?' . $query,
                'absolute_url' => $publicBase . $path . ($query === '' ? '' : '?' . $query),
                'query_params' => $queryParams,
                'headers' => $headers,
                'body' => (string)($args['body'] ?? ''),
            ];
            // WireMock has no exact hypothetical-match endpoint, so this uses the
            // local subset matcher over the remote mappings.
            $mapping = wm_find_mapping(wm_remote_mapping_items($cfg), $request);
            return [
                'backend' => 'remote-java-wiremock',
                'matched' => $mapping !== null,
                'mapping' => $mapping === null ? null : wm_mapping_summary($mapping),
                'matcher' => 'local-subset',
            ];

        default:
            throw new InvalidArgumentException('Unknown tool: ' . $name . '.');
    }
}

// ---------------------------------------------------------------------------
// MCP endpoint (JSON-RPC 2.0 over Streamable HTTP, POST only, no sessions).

function wm_mcp_tool_definitions(): array
{
    $location = [
        'type' => 'object',
        'properties' => [
            'method' => ['type' => 'string', 'description' => 'HTTP method to match, for example GET or POST. Omit to match any method.'],
            'url_path' => ['type' => 'string', 'description' => 'Exact request path to match, for example /api/users/1.'],
            'url' => ['type' => 'string', 'description' => 'Exact path plus query to match, for example /api/users?page=2.'],
            'url_path_pattern' => ['type' => 'string', 'description' => 'Regular expression for the request path, for example /api/users/[0-9]+.'],
            'url_pattern' => ['type' => 'string', 'description' => 'Regular expression for the path plus query.'],
            'query' => ['type' => 'object', 'description' => 'Query parameters that must match exactly, for example {"page":"2"}.'],
            'request_headers' => ['type' => 'object', 'description' => 'Request headers that must match exactly, for example {"X-Api-Key":"secret"}.'],
            'body_contains' => ['type' => 'string', 'description' => 'Require the request body to contain this text.'],
        ],
    ];

    $response = [
        'type' => 'object',
        'properties' => [
            'status' => ['type' => 'integer', 'description' => 'Response status, default 200.'],
            'response_headers' => ['type' => 'object', 'description' => 'Response headers, for example {"Content-Type":"application/json"}.'],
            'body' => ['type' => 'string', 'description' => 'Response body as plain text. For JSON, use the json field instead.'],
            'json' => ['description' => 'Response body as JSON; encoded and sent with Content-Type application/json. Prefer this over body for JSON.'],
            'delay_ms' => ['type' => 'integer', 'description' => 'Fixed response delay in milliseconds, 0 to 5000.'],
        ],
    ];

    $mappingProps = $location['properties'] + $response['properties'] + [
        'name' => ['type' => 'string', 'description' => 'Optional human-readable name.'],
        'priority' => ['type' => 'integer', 'description' => 'Lower numbers win; default 5.'],
    ];

    return [
        [
            'name' => 'get_mock_info',
            'description' => 'Show the mock server base URL, admin URL, mapping and request counts, and limits. Call this first to learn where stubs are served.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'list_mappings',
            'description' => 'List stub mappings on the mock server, highest priority first, with a short summary of each.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Maximum mappings to return, default 50, max 200.'],
                ],
            ],
        ],
        [
            'name' => 'get_mapping',
            'description' => 'Get one stub mapping by id, including its full request matchers and response.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'string', 'description' => 'Mapping id.']],
                'required' => ['id'],
            ],
        ],
        [
            'name' => 'create_mapping',
            'description' => 'Create a stub: when a request matches the given method, path, query, headers, or body, the mock returns the given status, headers, and body. Pass json for a JSON response. Requires one of url_path, url, url_path_pattern, or url_pattern.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => $mappingProps,
                'required' => [],
            ],
        ],
        [
            'name' => 'update_mapping',
            'description' => 'Replace an existing stub mapping. Give its id and the same fields as create_mapping.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'string', 'description' => 'Mapping id to replace.']] + $mappingProps,
                'required' => ['id'],
            ],
        ],
        [
            'name' => 'delete_mapping',
            'description' => 'Delete one stub mapping by id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'string', 'description' => 'Mapping id.']],
                'required' => ['id'],
            ],
        ],
        [
            'name' => 'reset_mappings',
            'description' => 'Delete every stub mapping on the mock server.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'list_requests',
            'description' => 'List recently received mock requests, newest first, including whether a stub matched. Use this to debug what the client actually sent.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Maximum requests to return, default 20, max 100.'],
                    'method' => ['type' => 'string', 'description' => 'Only requests with this HTTP method.'],
                    'url_contains' => ['type' => 'string', 'description' => 'Only requests whose URL contains this text.'],
                    'matched' => ['type' => 'boolean', 'description' => 'true for matched requests, false for unmatched ones.'],
                ],
            ],
        ],
        [
            'name' => 'reset_requests',
            'description' => 'Clear the mock request journal.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'match_request',
            'description' => 'Ask which stub would serve a hypothetical request without sending it. Useful before creating or fixing a stub.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'method' => ['type' => 'string', 'description' => 'HTTP method, default GET.'],
                    'url_path' => ['type' => 'string', 'description' => 'Request path, for example /api/users/1.'],
                    'query' => ['type' => 'object', 'description' => 'Query parameters as name to value.'],
                    'headers' => ['type' => 'object', 'description' => 'Request headers as name to value.'],
                    'body' => ['type' => 'string', 'description' => 'Request body.'],
                ],
                'required' => ['url_path'],
            ],
        ],
    ];
}

function wm_tool_text(array $payload): string
{
    $text = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($text)) {
        return '{"error":"Cannot encode the tool result."}';
    }
    if (strlen($text) > WM_MAX_TOOL_TEXT) {
        $text = substr($text, 0, WM_MAX_TOOL_TEXT) . "\n[truncated]";
    }
    return $text;
}

function wm_mcp_call_tool(array $cfg, string $name, array $args): array
{
    if (wm_remote_enabled($cfg)) {
        return wm_mcp_call_tool_remote($cfg, $name, $args);
    }

    switch ($name) {
        case 'get_mock_info':
            return [
                'base_url' => wm_public_base($cfg),
                'admin_url' => wm_public_base($cfg) . '/__admin',
                'mappings' => count(wm_read_mappings()['items']),
                'requests' => count(wm_read_requests()),
                'limits' => [
                    'mappings' => WM_MAX_MAPPINGS,
                    'requests' => WM_MAX_REQUESTS,
                    'delay_ms' => WM_MAX_DELAY_MS,
                ],
                'note' => 'Stubs are served under base_url; the admin API needs the same Bearer token as this MCP endpoint.',
            ];

        case 'list_mappings':
            $limit = max(1, min(WM_MAX_MAPPINGS, (int)($args['limit'] ?? 50)));
            $items = wm_sorted_mappings(wm_read_mappings()['items']);
            $summaries = [];
            foreach (array_slice($items, 0, $limit) as $item) {
                $summaries[] = wm_mapping_summary($item['mapping']);
            }
            return ['mappings' => $summaries, 'total' => count($items), 'returned' => count($summaries)];

        case 'get_mapping':
            $id = trim((string)($args['id'] ?? ''));
            $mapping = $id === '' ? null : wm_get_mapping($id);
            if ($mapping === null) {
                throw new InvalidArgumentException('No mapping with id ' . $id . '.');
            }
            return ['mapping' => $mapping];

        case 'create_mapping':
            $mapping = wm_mapping_from_args($args);
            wm_create_mapping($mapping);
            $result = ['id' => $mapping['id'], 'mapping' => $mapping];
            $request = $mapping['request'];
            $base = wm_public_base($cfg);
            if (isset($request['urlPath'])) {
                $result['call_url'] = $base . $request['urlPath'];
            } elseif (isset($request['url'])) {
                $result['call_url'] = $base . $request['url'];
            }
            return $result;

        case 'update_mapping':
            $id = trim((string)($args['id'] ?? ''));
            if ($id === '') {
                throw new InvalidArgumentException('id is required.');
            }
            $mapping = wm_mapping_from_args($args, $id);
            wm_update_mapping($id, $mapping);
            return ['id' => $id, 'mapping' => $mapping];

        case 'delete_mapping':
            $id = trim((string)($args['id'] ?? ''));
            if ($id === '') {
                throw new InvalidArgumentException('id is required.');
            }
            if (!wm_delete_mapping($id)) {
                throw new InvalidArgumentException('No mapping with id ' . $id . '.');
            }
            return ['deleted' => true, 'id' => $id];

        case 'reset_mappings':
            wm_reset_mappings();
            return ['reset' => true];

        case 'list_requests':
            $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
            $methodFilter = strtoupper(trim((string)($args['method'] ?? '')));
            $urlFilter = trim((string)($args['url_contains'] ?? ''));
            $matchedFilter = array_key_exists('matched', $args) ? (bool)$args['matched'] : null;
            $items = array_reverse(wm_read_requests());
            $selected = [];
            foreach ($items as $entry) {
                if ($methodFilter !== '' && $entry['method'] !== $methodFilter) {
                    continue;
                }
                if ($urlFilter !== '' && !str_contains((string)$entry['url'], $urlFilter)) {
                    continue;
                }
                if ($matchedFilter !== null && (bool)$entry['matched'] !== $matchedFilter) {
                    continue;
                }
                $selected[] = [
                    'id' => $entry['id'],
                    'at' => $entry['at'],
                    'method' => $entry['method'],
                    'url' => $entry['url'],
                    'matched' => (bool)$entry['matched'],
                    'mapping_id' => $entry['mapping_id'],
                    'mapping_name' => $entry['mapping_name'],
                    'body' => wm_text_cut((string)$entry['body'], 500),
                ];
                if (count($selected) >= $limit) {
                    break;
                }
            }
            return ['requests' => $selected, 'total' => count($items), 'returned' => count($selected)];

        case 'reset_requests':
            wm_reset_requests();
            return ['reset' => true];

        case 'match_request':
            $path = trim((string)($args['url_path'] ?? ''));
            if ($path === '') {
                throw new InvalidArgumentException('url_path is required.');
            }
            if (!str_starts_with($path, '/')) {
                $path = '/' . $path;
            }
            $queryParams = [];
            $query = '';
            if (isset($args['query']) && is_array($args['query'])) {
                $pairs = [];
                foreach ($args['query'] as $key => $value) {
                    $queryParams[(string)$key] = [(string)$value];
                    $pairs[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
                }
                $query = implode('&', $pairs);
            }
            $headers = [];
            if (isset($args['headers']) && is_array($args['headers'])) {
                foreach ($args['headers'] as $key => $value) {
                    $headers[strtolower((string)$key)] = (string)$value;
                }
            }
            $request = [
                'method' => strtoupper(trim((string)($args['method'] ?? 'GET'))),
                'path' => $path,
                'query' => $query,
                'url' => $query === '' ? $path : $path . '?' . $query,
                'absolute_url' => wm_public_base($cfg) . $path . ($query === '' ? '' : '?' . $query),
                'query_params' => $queryParams,
                'headers' => $headers,
                'body' => (string)($args['body'] ?? ''),
            ];
            $mapping = wm_find_mapping(wm_read_mappings()['items'], $request);
            return [
                'matched' => $mapping !== null,
                'mapping' => $mapping === null ? null : wm_mapping_summary($mapping),
            ];

        default:
            throw new InvalidArgumentException('Unknown tool: ' . $name . '.');
    }
}

function wm_mcp_handle(array $cfg, $payload): ?array
{
    if (!is_array($payload) || (string)($payload['jsonrpc'] ?? '') !== '2.0') {
        return [
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32600, 'message' => 'Invalid JSON-RPC request.'],
        ];
    }

    $id = $payload['id'] ?? null;
    $method = (string)($payload['method'] ?? '');
    $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

    if ($id === null) {
        // Notifications, including notifications/initialized, need no response.
        return null;
    }

    $error = static function (int $code, string $message) use ($id): array {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    };

    if ($method === 'initialize') {
        $remote = wm_remote_enabled($cfg);
        $instructions = $remote
            ? 'MCP bridge to a real Java WireMock server at ' . wm_config($cfg)['remote_url']
                . '. Create stubs with create_mapping, then call the returned call_url on that server. '
                . 'Inspect traffic with list_requests. match_request uses a local subset matcher over the remote mappings. '
                . 'All tools are read-write on that WireMock server only.'
            : 'Self-hosted WireMock-compatible mock server. Create stubs with create_mapping, then call '
                . 'the returned call_url. Inspect traffic with list_requests. All tools are read-write on this mock server only.';
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'wiremock-mcp', 'version' => WM_VERSION],
                'instructions' => $instructions,
            ],
        ];
    }
    if ($method === 'ping') {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()];
    }
    if ($method === 'tools/list') {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => wm_mcp_tool_definitions()]];
    }
    if ($method === 'tools/call') {
        $name = (string)($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        if ($name === '') {
            return $error(-32602, 'tools/call needs a tool name.');
        }
        try {
            $result = wm_mcp_call_tool($cfg, $name, $args);
            return [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'content' => [['type' => 'text', 'text' => wm_tool_text($result)]],
                    'isError' => false,
                ],
            ];
        } catch (Throwable $e) {
            return [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'content' => [['type' => 'text', 'text' => $e->getMessage()]],
                    'isError' => true,
                ],
            ];
        }
    }

    return $error(-32601, 'Method not found: ' . $method . '.');
}
