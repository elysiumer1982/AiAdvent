<?php
declare(strict_types=1);

// Start/stop the local llama.cpp servers from the web UI. Protected by the
// normal chat session; model IDs, ports, paths and arguments come from
// config.php, so the browser cannot supply arbitrary commands.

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
if (function_exists('set_time_limit')) {
    @set_time_limit(300);
}

$local = is_array($cfg['local_llm'] ?? null) ? $cfg['local_llm'] : [];
$models = is_array($local['models'] ?? null) ? $local['models'] : [];
$server = (string)($local['server'] ?? 'E:\\llama.cpp\\llama-server.exe');

if (empty($_SESSION['uid'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden\n";
    exit;
}

function local_port_open(int $port): bool
{
    if ($port <= 0) {
        return false;
    }
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.4);
    if (is_resource($socket)) {
        fclose($socket);
        return true;
    }
    return false;
}

function local_ps_command(string $script, string $action, int $port, string $modelPath, string $argsBase64, string $server): string
{
    return 'powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script)
        . ' -Action ' . escapeshellarg($action)
        . ' -Port ' . $port
        . ' -ModelPath ' . escapeshellarg($modelPath)
        . ' -ArgsBase64 ' . escapeshellarg($argsBase64)
        . ' -Server ' . escapeshellarg($server);
}

if (isset($_GET['status'])) {
    header('Content-Type: application/json; charset=utf-8');
    $status = [];
    foreach ($models as $id => $model) {
        $port = (int)($model['port'] ?? 0);
        $status[(string)$id] = [
            'label' => (string)($model['label'] ?? $id),
            'port' => $port,
            'running' => local_port_open($port),
        ];
    }
    echo json_encode(['ok' => true, 'models' => $status], JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ./', true, 303);
    exit;
}

$action = (string)($_POST['action'] ?? '');
$modelId = (string)($_POST['model'] ?? '');
if (!in_array($action, ['start', 'stop'], true) || !isset($models[$modelId]) || !is_array($models[$modelId])) {
    $_SESSION['local_llm_notice'] = 'Unknown local model action.';
    header('Location: ./', true, 303);
    exit;
}

$model = $models[$modelId];
$port = (int)($model['port'] ?? 0);
$modelPath = (string)($model['model'] ?? '');
$args = is_array($model['args'] ?? null) ? $model['args'] : [];
$argsBase64 = base64_encode((string)json_encode(array_values($args), JSON_UNESCAPED_SLASHES));
$script = __DIR__ . '/local-llm.ps1';

if (!function_exists('shell_exec')) {
    $_SESSION['local_llm_notice'] = 'shell_exec is disabled; cannot control local LLMs.';
    header('Location: ./', true, 303);
    exit;
}

$notice = '';
if ($action === 'start') {
    // Keep only one local model resident: the 8 GB GPU cannot hold two.
    foreach ($models as $otherId => $other) {
        if ((string)$otherId === $modelId || !is_array($other)) {
            continue;
        }
        $otherPort = (int)($other['port'] ?? 0);
        if ($otherPort > 0 && local_port_open($otherPort)) {
            $cmd = local_ps_command($script, 'stop', $otherPort, '', '', $server);
            @shell_exec($cmd . ' 2>&1');
        }
    }
    // Launch detached: the Qwen model can take 30-60 s to load, and a
    // synchronous shell_exec would block PHP's single-threaded web server.
    // `start /B` is not enough: the child inherits PHP's socket handle, so the
    // web request stays open until llama-server exits. A one-shot VBScript that
    // calls WScript.Shell.Run(..., 0, False) exits at once and leaves the
    // PowerShell launcher running hidden.
    $psCmd = local_ps_command($script, 'start', $port, $modelPath, $argsBase64, $server);
    $launched = local_launch_detached($psCmd, $port);
    $notice = ($launched ? 'Starting ' : 'Start requested for ')
        . (string)($model['label'] ?? $modelId)
        . '. This can take 30-60 seconds; the status below updates automatically.';
} else {
    $cmd = local_ps_command($script, 'stop', $port, $modelPath, $argsBase64, $server);
    $output = @shell_exec($cmd . ' 2>&1');
    $notice = trim((string)$output);
    if ($notice === '') {
        $notice = 'Stop requested for ' . (string)($model['label'] ?? $modelId) . '.';
    }
}
$_SESSION['local_llm_notice'] = text_cut_safe($notice, 400);
header('Location: ./', true, 303);
exit;

function local_launch_detached(string $psCmd, int $port): bool
{
    // WScript.Shell.Run with bWaitOnReturn=False detaches cleanly; PHP's exec
    // returns as soon as wscript exits (a few hundred ms).
    $dir = __DIR__ . '/.local';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $vbs = $dir . '/launch-' . $port . '.vbs';
    $script = "Set sh = CreateObject(\"WScript.Shell\")\r\n"
        . 'sh.Run "' . str_replace('"', '""', $psCmd) . '", 0, False' . "\r\n";
    if (@file_put_contents($vbs, $script) === false) {
        return false;
    }
    $out = [];
    @exec('wscript //nologo ' . escapeshellarg($vbs) . ' 2>&1', $out, $code);
    return $code === 0;
}

function text_cut_safe(string $value, int $max): string
{
    $value = trim($value);
    if (function_exists('mb_substr')) {
        return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') . '…' : $value;
    }
    return strlen($value) > $max ? substr($value, 0, $max) . '…' : $value;
}
