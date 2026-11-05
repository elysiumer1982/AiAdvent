<?php
declare(strict_types=1);

// Chat with an AI (OpenCode Go, OpenAI-compatible chat completions).
// The conversation is kept in the PHP session and sent to the API with every message.
// It survives the redirect after a message but is cleared on a normal page reload.
// Settings and login credentials come from config.php (not in git; see config.example.php).

const MAX_INPUT_CHARS = 65536;
const MAX_STOP_SEQUENCES = 4;
const MAX_STOP_CHARS = 64;
const MAX_TOKENS_LIMIT = 32768;
const REASONING_EFFORTS = ['low', 'medium', 'high'];
const MAX_HISTORY_MESSAGES = 20;

// Selectable engines. All three are included in the OpenCode Go subscription.
// (Zen free models are only usable inside the OpenCode app, not from other clients.)
const ENGINES = [
    'glm-5.3-flash' => [
        'label' => 'GLM-5.3-Flash',
        'url' => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
        'model' => 'glm-5.3-flash',
        // UI allows 0-2 by request; note Z.AI documents 0.0-1.0 and high values degrade output.
        'temperature_max' => 2.0,
    ],
    'deepseek-v4.1-flash' => [
        'label' => 'DeepSeek V4.1 Flash',
        'url' => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
        'model' => 'deepseek-v4.1-flash',
        'temperature_max' => 2.0,
    ],
    'mimo-v2.6-flash' => [
        'label' => 'MiMo V2.6 Flash',
        'url' => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
        'model' => 'mimo-v2.6-flash',
    ],
];

function ask_ai(array $messages, array $cfg, array $engine, array $opts = []): array
{
    if (empty($cfg['key']) || empty($engine['url']) || empty($engine['model'])) {
        throw new RuntimeException('Server is not configured: the key must be set in config.php.');
    }

    $request = [
        'model' => $engine['model'],
        'messages' => array_map(
            static fn(array $m): array => [
                'role' => (string)($m['role'] ?? 'user'),
                // Never send stored reasoning back: it is display-only and not part of the conversation.
                'content' => (string)($m['content'] ?? ''),
            ],
            array_values(array_filter($messages, 'is_array'))
        ),
    ];
    if (!empty($opts['stop'])) {
        $request['stop'] = array_values($opts['stop']);
    }
    if (isset($opts['max_tokens'])) {
        $request['max_tokens'] = (int)$opts['max_tokens'];
    }
    if (!empty($opts['reasoning'])) {
        $request['reasoning'] = ['effort' => $opts['reasoning']];
    }
    if (isset($opts['temperature'])) {
        $request['temperature'] = (float)$opts['temperature'];
    }

    $payload = json_encode($request, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        throw new RuntimeException('Input is not valid UTF-8.');
    }

    $startedAt = microtime(true);
    $ch = curl_init($engine['url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => (int)($cfg['timeout'] ?? 60),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $cfg['key'],
            'User-Agent: ai-text-webapp/1.0',
            // Required by OpenCode Go; one id per request (no conversation state).
            'x-opencode-session: ' . bin2hex(random_bytes(16)),
        ],
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    $curlError = curl_error($ch);
    curl_close($ch);
    $duration = microtime(true) - $startedAt;

    if ($body === false) {
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new RuntimeException(
                'AI API request timed out after ' . (int)($cfg['timeout'] ?? 60)
                . ' seconds. The model was still generating: raise "timeout" in config.php or lower Max tokens.'
            );
        }
        throw new RuntimeException('AI API request failed (' . $errno . '): ' . $curlError);
    }
    if ($status < 200 || $status >= 300) {
        $detail = '';
        $err = json_decode((string)$body, true);
        $msg = is_array($err) ? ($err['error']['message'] ?? $err['message'] ?? '') : '';
        if (is_string($msg) && $msg !== '') {
            $detail = ' ' . substr($msg, 0, 300);
        }
        throw new RuntimeException('AI API returned HTTP ' . $status . '.' . $detail);
    }

    $data = json_decode((string)$body, true);
    if (!is_array($data) || !isset($data['choices'][0])) {
        throw new RuntimeException('Unexpected response from AI API.');
    }
    $content = $data['choices'][0]['message']['content'] ?? '';
    // Content is null when a stop sequence removed the whole answer or max tokens cut it off.
    if ($content === null) {
        $content = '';
    }
    if (!is_string($content)) {
        throw new RuntimeException('Unexpected response from AI API.');
    }

    // Token counts come from the OpenAI-compatible `usage` object; keep it for the stats panel.
    $usage = $data['usage'] ?? null;
    // Models expose their reasoning separately; it is display-only and never resent.
    $reasoning = $data['choices'][0]['message']['reasoning_content']
        ?? $data['choices'][0]['message']['reasoning']
        ?? '';
    if (!is_string($reasoning)) {
        $reasoning = '';
    }

    return [
        'content' => $content,
        'reasoning' => $reasoning,
        'usage' => is_array($usage) ? $usage : [],
        'duration' => $duration,
    ];
}

function token_count($value): ?int
{
    return is_numeric($value) ? (int)$value : null;
}

function text_length(string $s): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($s, 'UTF-8')
        : (int)preg_match_all('/./us', $s);
}

function parse_stop(string $raw): array
{
    $parts = array_values(array_filter(
        array_map('trim', explode(',', $raw)),
        static fn(string $s): bool => $s !== ''
    ));
    if (count($parts) > MAX_STOP_SEQUENCES) {
        throw new RuntimeException('At most ' . MAX_STOP_SEQUENCES . ' stop sequences (comma-separated).');
    }
    foreach ($parts as $part) {
        if (text_length($part) > MAX_STOP_CHARS) {
            throw new RuntimeException('Each stop sequence must be at most ' . MAX_STOP_CHARS . ' characters.');
        }
    }
    return $parts;
}

function parse_max_tokens(string $raw): ?int
{
    if ($raw === '') {
        return null;
    }
    if (!preg_match('/^\d+$/', $raw) || (int)$raw < 1 || (int)$raw > MAX_TOKENS_LIMIT) {
        throw new RuntimeException('Max tokens must be a whole number between 1 and ' . MAX_TOKENS_LIMIT . '.');
    }
    return (int)$raw;
}

function parse_reasoning(string $raw): ?string
{
    if ($raw === '') {
        return null;
    }
    $value = strtolower($raw);
    if (!in_array($value, REASONING_EFFORTS, true)) {
        throw new RuntimeException('Reasoning effort must be Low, Medium or High.');
    }
    return $value;
}

function parse_temperature(string $raw, float $max): ?float
{
    // Accept both decimal separators (e.g. "0.7" and "0,7").
    $raw = str_replace(',', '.', trim($raw));
    if ($raw === '') {
        return null;
    }
    if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > $max) {
        throw new RuntimeException(
            'Temperature must be a number between 0 and ' . temperature_limit_label($max) . '.'
        );
    }
    return (float)$raw;
}

function supports_temperature(string $engineId): bool
{
    return isset(ENGINES[$engineId]['temperature_max']);
}

function temperature_max(string $engineId): float
{
    return (float)(ENGINES[$engineId]['temperature_max'] ?? 2.0);
}

function temperature_limit_label(float $max): string
{
    return rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.');
}

function resolve_engine_id(string $id, array $cfg): string
{
    if (isset(ENGINES[$id])) {
        return $id;
    }
    $default = (string)($cfg['default_engine'] ?? '');
    return isset(ENGINES[$default]) ? $default : 'glm-5.3-flash';
}

function check_login(string $user, string $pass, array $cfg): bool
{
    $auth = $cfg['auth'] ?? null;
    if (!is_array($auth) || empty($auth['user']) || empty($auth['pass'])) {
        return false;
    }
    return hash_equals((string)$auth['user'], $user) && hash_equals((string)$auth['pass'], $pass);
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$cfgFile = __DIR__ . '/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
if (!is_array($cfg)) {
    $cfg = [];
}

session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$loggedIn = !empty($_SESSION['auth']);
$loginError = null;

if ($isPost && !$loggedIn && isset($_POST['login'])) {
    if (check_login((string)($_POST['user'] ?? ''), (string)($_POST['pass'] ?? ''), $cfg)) {
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        header('Location: ./');
        exit;
    }
    $loginError = 'Invalid login or password.';
}

$history = (isset($_SESSION['messages']) && is_array($_SESSION['messages'])) ? $_SESSION['messages'] : [];
$engineId = resolve_engine_id((string)($_SESSION['engine'] ?? ''), $cfg);
$stats = (isset($_SESSION['stats']) && is_array($_SESSION['stats'])) ? $_SESSION['stats'] : null;

// Keep history only for the GET that follows a submitted message; drop it on any other load,
// which is what makes the chat reset when the page is reloaded.
if (!$isPost) {
    if (!empty($_SESSION['prg'])) {
        unset($_SESSION['prg']);
    } else {
        $history = [];
        $_SESSION['messages'] = [];
        $stats = null;
        unset($_SESSION['stats']);
    }
}

$prompt = '';
$stopRaw = '';
$maxTokensRaw = '';
$reasoningRaw = '';
$temperatureRaw = (string)($_SESSION['temperature'] ?? '');
$error = null;

if ($isPost && $loggedIn && isset($_POST['text'])) {
    $prompt = trim((string)$_POST['text']);
    $stopRaw = trim((string)($_POST['stop'] ?? ''));
    $maxTokensRaw = trim((string)($_POST['max_tokens'] ?? ''));
    $reasoningRaw = trim((string)($_POST['reasoning'] ?? ''));
    $temperatureRaw = trim((string)($_POST['temperature'] ?? ''));
    $engineRaw = trim((string)($_POST['engine'] ?? ''));

    if ($engineRaw !== '' && !isset(ENGINES[$engineRaw])) {
        $error = 'Unknown AI engine.';
    } elseif ($engineRaw !== '') {
        $engineId = $engineRaw;
        $_SESSION['engine'] = $engineId;
    }

    // Temperature applies to GLM and DeepSeek; remember the value across the redirect.
    if (supports_temperature($engineId)) {
        $_SESSION['temperature'] = $temperatureRaw;
    }

    if ($error === null && $prompt === '') {
        $error = 'Please enter some text.';
    } elseif ($error === null && text_length($prompt) > MAX_INPUT_CHARS) {
        $error = 'Input must be at most ' . MAX_INPUT_CHARS . ' characters.';
    } elseif ($error === null) {
        try {
            $stop = parse_stop($stopRaw);
            $maxTokens = parse_max_tokens($maxTokensRaw);
            $reasoning = parse_reasoning($reasoningRaw);
            $temperature = supports_temperature($engineId)
                ? parse_temperature($temperatureRaw, temperature_max($engineId))
                : null;

            $conversation = $history;
            $conversation[] = ['role' => 'user', 'content' => $prompt];
            if (count($conversation) > MAX_HISTORY_MESSAGES) {
                $conversation = array_slice($conversation, -MAX_HISTORY_MESSAGES);
            }

            // Long answers can take minutes to generate (MiMo is ~30 tokens/s), so do not let
            // PHP's default execution limit kill the request before cURL's own timeout.
            @set_time_limit((int)($cfg['timeout'] ?? 60) + 30);

            $result = ask_ai($conversation, $cfg, ENGINES[$engineId], [
                'stop' => $stop,
                'max_tokens' => $maxTokens,
                'reasoning' => $reasoning,
                'temperature' => $temperature,
            ]);
            $answer = $result['content'];
            $usage = $result['usage'];
            $reasoning = $result['reasoning'];

            $conversation[] = [
                'role' => 'assistant',
                'content' => $answer,
                'reasoning' => $reasoning,
                'reasoning_tokens' => token_count($usage['completion_tokens_details']['reasoning_tokens'] ?? null),
            ];
            if (count($conversation) > MAX_HISTORY_MESSAGES) {
                $conversation = array_slice($conversation, -MAX_HISTORY_MESSAGES);
            }
            $_SESSION['messages'] = $conversation;
            $_SESSION['stats'] = [
                'engine' => ENGINES[$engineId]['label'],
                'prompt_tokens' => token_count($usage['prompt_tokens'] ?? null),
                'completion_tokens' => token_count($usage['completion_tokens'] ?? null),
                'total_tokens' => token_count($usage['total_tokens'] ?? null),
                'seconds' => $result['duration'],
            ];
            $_SESSION['prg'] = true;

            // Redirect so a reload does not resubmit the message (and does clear the chat).
            header('Location: ./', true, 303);
            exit;
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
}

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><title>Chat</title>
<style>
:root{
  --bg:hsl(0,9%,7%);
  --bg-weak:hsl(0,6%,10%);
  --bg-hover:hsl(0,6%,15%);
  --text:hsl(0,4%,71%);
  --text-weak:hsl(0,2%,49%);
  --text-strong:hsl(0,15%,94%);
  --border:hsl(0,3%,28%);
  --border-weak:hsl(0,4%,23%);
  --accent:hsl(62,100%,90%);
  --accent-text:hsl(0,9%,7%);
  --danger:#ff453a;
}
*{box-sizing:border-box}
body{margin:0;padding:16px;background:var(--bg);color:var(--text);
  font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace;font-size:14px;line-height:1.5}
h1{font-size:20px;color:var(--text-strong);margin:0 0 12px}
h2{font-size:16px;color:var(--text-strong);margin:16px 0 8px}
a{color:var(--accent);text-decoration:none}
a:hover{text-decoration:underline}
.chat-row{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start;max-width:1480px}
#chat{flex:1 1 700px;min-width:0;width:1214px;max-width:1214px;height:382px;overflow-y:auto;background:var(--bg-weak);
  border:1px solid var(--border);border-radius:6px;padding:8px 12px}
#stats{flex:0 0 250px;width:250px;max-width:100%;background:var(--bg-weak);
  border:1px solid var(--border);border-radius:6px;padding:8px 12px;font-size:13px}
#stats h2{margin:0 0 8px;font-size:14px}
#stats dl{display:grid;grid-template-columns:1fr auto;gap:6px 10px;margin:0}
#stats dt{color:var(--text-weak)}
#stats dd{margin:0;color:var(--text-strong);text-align:right;font-variant-numeric:tabular-nums}
.msg{padding:8px 0;border-top:1px solid var(--border-weak)}
.msg:first-child{border-top:0}
.msg strong{color:var(--text-strong)}
.msg.user strong{color:var(--accent)}
.msg .text{white-space:pre-wrap;color:var(--text)}
.empty{color:var(--text-weak);margin:0}
details.think{margin:6px 0}
details.think summary{cursor:pointer;color:var(--text-weak)}
details.think .text{border-left:2px solid var(--border);padding-left:8px;margin-top:4px;color:var(--text-weak)}
form{margin-top:8px}
label{display:block;margin:8px 0;color:var(--text-weak)}
[hidden]{display:none !important}
textarea,input,select{background:var(--bg-weak);color:var(--text-strong);
  border:1px solid var(--border);border-radius:5px;padding:6px 8px;font:inherit}
textarea{width:1214px;height:382px;max-width:100%;resize:vertical}
textarea:focus,input:focus,select:focus{outline:none;border-color:var(--accent)}
input[type=number]{width:120px}
input[name=stop]{width:420px;max-width:100%}
button{background:var(--accent);color:var(--accent-text);border:0;border-radius:5px;
  padding:8px 18px;font:inherit;font-weight:600;cursor:pointer}
button:hover{background:hsl(62,100%,82%)}
button:disabled,button:disabled:hover{opacity:.55;cursor:not-allowed;background:var(--accent)}
.error{color:var(--danger);margin:8px 0 0}
.status{color:var(--text-weak);margin-left:8px}
</style>
</head>
<body>
<?php if (!$loggedIn): ?>
<h1>Login</h1>
<form method="post" action="">
<input type="hidden" name="login" value="1">
<label>Login <input name="user" required autocomplete="username"></label>
<label>Password <input type="password" name="pass" required autocomplete="current-password"></label>
<button type="submit">Log in</button>
</form>
<?php if ($loginError !== null): ?>
<p class="error"><?= h($loginError) ?></p>
<?php endif; ?>
<?php else: ?>
<p><a href="?logout=1">Log out</a></p>
<h1>Chat</h1>
<div class="chat-row">
<div id="chat">
<?php if ($history === []): ?>
<p class="empty"><em>No messages yet. Chat history is kept until you reload the page.</em></p>
<?php else: ?>
<?php foreach ($history as $message): ?>
<?php if (!is_array($message)) { continue; } ?>
<div class="msg <?= ($message['role'] ?? '') === 'user' ? 'user' : 'ai' ?>">
<strong><?= ($message['role'] ?? '') === 'user' ? 'You' : 'AI' ?>:</strong>
<?php $thinking = ($message['role'] ?? '') === 'assistant' ? (string)($message['reasoning'] ?? '') : ''; ?>
<?php if ($thinking !== ''): ?>
<?php $thinkingTokens = $message['reasoning_tokens'] ?? null; ?>
<details class="think" open>
<summary>Thinking<?= $thinkingTokens === null ? '' : ' (' . (int)$thinkingTokens . ' tokens)' ?></summary>
<div class="text"><?= h($thinking) ?></div>
</details>
<?php endif; ?>
<div class="text"><?= h((string)($message['content'] ?? '')) ?></div>
<?php if (($message['role'] ?? '') === 'assistant' && ($message['content'] ?? '') === ''): ?>
<p class="empty"><em>The model returned an empty answer (a stop sequence or the max tokens limit ended it early).</em></p>
<?php endif; ?>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>
<aside id="stats">
<h2>Request stats</h2>
<?php if ($stats === null): ?>
<p class="empty"><em>Send a message to see token usage and response time.</em></p>
<?php else: ?>
<dl>
<dt>Engine</dt><dd><?= h((string)($stats['engine'] ?? '')) ?></dd>
<dt>Request tokens</dt><dd><?= ($stats['prompt_tokens'] ?? null) === null ? 'n/a' : (int)$stats['prompt_tokens'] ?></dd>
<dt>Answer tokens</dt><dd><?= ($stats['completion_tokens'] ?? null) === null ? 'n/a' : (int)$stats['completion_tokens'] ?></dd>
<dt>Total tokens</dt><dd><?= ($stats['total_tokens'] ?? null) === null ? 'n/a' : (int)$stats['total_tokens'] ?></dd>
<dt>Response time</dt><dd><?= number_format((float)($stats['seconds'] ?? 0), 2) ?> s</dd>
</dl>
<?php endif; ?>
</aside>
</div>
<h2>Ask</h2>
<form method="post" action="">
<textarea name="text" rows="8" cols="80" maxlength="<?= MAX_INPUT_CHARS ?>" required><?= h($prompt) ?></textarea>
<label>AI engine
<select name="engine">
<?php foreach (ENGINES as $id => $engine): ?>
<option value="<?= h($id) ?>" data-temperature="<?= supports_temperature($id) ? '1' : '0' ?>" data-temperature-max="<?= supports_temperature($id) ? h(temperature_limit_label(temperature_max($id))) : '' ?>"<?= $engineId === $id ? ' selected' : '' ?>><?= h($engine['label']) ?></option>
<?php endforeach; ?>
</select>
</label>
<label id="temperature-label"<?= supports_temperature($engineId) ? '' : ' hidden' ?>>Temperature
<input type="text" name="temperature" inputmode="decimal" autocomplete="off" placeholder="default (0-<?= h(temperature_limit_label(temperature_max($engineId))) ?>)" value="<?= h($temperatureRaw) ?>">
</label>
<label>Max tokens <input type="number" name="max_tokens" min="1" max="<?= MAX_TOKENS_LIMIT ?>" placeholder="default" value="<?= h($maxTokensRaw) ?>"></label>
<label>Stop sequences (comma-separated, max <?= MAX_STOP_SEQUENCES ?>) <input name="stop" maxlength="300" value="<?= h($stopRaw) ?>"></label>
<label>Reasoning effort
<select name="reasoning">
<?php foreach (['' => 'Default', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High'] as $value => $label): ?>
<option value="<?= h($value) ?>"<?= strtolower($reasoningRaw) === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select>
</label>
<button type="submit">Send</button>
<span id="send-status" class="status" role="status"></span>
</form>
<?php if ($error !== null): ?>
<p class="error"><?= h($error) ?></p>
<?php endif; ?>
<script>
var c = document.getElementById('chat');
if (c) { c.scrollTop = c.scrollHeight; }
var eng = document.querySelector('select[name=engine]');
var temp = document.getElementById('temperature-label');
if (eng && temp) {
  var syncTemperature = function () {
    var opt = eng.options[eng.selectedIndex];
    temp.hidden = !opt || opt.getAttribute('data-temperature') !== '1';
    var tempInput = temp.querySelector('input');
    var max = opt ? opt.getAttribute('data-temperature-max') : '';
    if (tempInput && max) {
      tempInput.setAttribute('data-max', max);
      var value = Number(String(tempInput.value).replace(',', '.'));
      if (tempInput.value !== '' && !isNaN(value) && value > Number(max)) {
        tempInput.value = max;
      }
    }
  };
  eng.addEventListener('change', syncTemperature);
  syncTemperature();
}
var askTextarea = document.querySelector('textarea[name=text]');
var askForm = askTextarea ? askTextarea.form : null;
var sendButton = askForm ? askForm.querySelector('button[type=submit]') : null;
if (askForm && sendButton) {
  var sendStatus = document.getElementById('send-status');
  var timer = null;
  askForm.addEventListener('submit', function () {
    sendButton.disabled = true;
    sendButton.textContent = 'Waiting…';
    if (sendStatus) {
      var model = eng && eng.options[eng.selectedIndex] ? eng.options[eng.selectedIndex].textContent : 'the model';
      var started = Date.now();
      sendStatus.textContent = 'Waiting for ' + model + '…';
      timer = setInterval(function () {
        sendStatus.textContent = 'Waiting for ' + model + '… ' + Math.floor((Date.now() - started) / 1000) + 's';
      }, 1000);
    }
  });
  // Reset when the next page is shown (including back/forward restores).
  window.addEventListener('pageshow', function () {
    sendButton.disabled = false;
    sendButton.textContent = 'Send';
    if (timer) { clearInterval(timer); timer = null; }
    if (sendStatus) { sendStatus.textContent = ''; }
  });
}
</script>
<?php endif; ?>
</body>
</html>

