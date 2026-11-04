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

function ask_ai(array $messages, array $cfg, array $opts = []): string
{
    if (empty($cfg['url']) || empty($cfg['key']) || empty($cfg['model'])) {
        throw new RuntimeException('Server is not configured: url, key and model must be set in config.php.');
    }

    $request = [
        'model' => $cfg['model'],
        'messages' => array_values($messages),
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

    $payload = json_encode($request, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        throw new RuntimeException('Input is not valid UTF-8.');
    }

    $ch = curl_init($cfg['url']);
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
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('AI API request failed.');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('AI API returned HTTP ' . $status . '.');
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
    return $content;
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

// Keep history only for the GET that follows a submitted message; drop it on any other load,
// which is what makes the chat reset when the page is reloaded.
if (!$isPost) {
    if (!empty($_SESSION['prg'])) {
        unset($_SESSION['prg']);
    } else {
        $history = [];
        $_SESSION['messages'] = [];
    }
}

$prompt = '';
$stopRaw = '';
$maxTokensRaw = '';
$reasoningRaw = '';
$error = null;

if ($isPost && $loggedIn && isset($_POST['text'])) {
    $prompt = trim((string)$_POST['text']);
    $stopRaw = trim((string)($_POST['stop'] ?? ''));
    $maxTokensRaw = trim((string)($_POST['max_tokens'] ?? ''));
    $reasoningRaw = trim((string)($_POST['reasoning'] ?? ''));

    if ($prompt === '') {
        $error = 'Please enter some text.';
    } elseif (text_length($prompt) > MAX_INPUT_CHARS) {
        $error = 'Input must be at most ' . MAX_INPUT_CHARS . ' characters.';
    } else {
        try {
            $stop = parse_stop($stopRaw);
            $maxTokens = parse_max_tokens($maxTokensRaw);
            $reasoning = parse_reasoning($reasoningRaw);

            $conversation = $history;
            $conversation[] = ['role' => 'user', 'content' => $prompt];
            if (count($conversation) > MAX_HISTORY_MESSAGES) {
                $conversation = array_slice($conversation, -MAX_HISTORY_MESSAGES);
            }

            $answer = ask_ai($conversation, $cfg, [
                'stop' => $stop,
                'max_tokens' => $maxTokens,
                'reasoning' => $reasoning,
            ]);

            $conversation[] = ['role' => 'assistant', 'content' => $answer];
            if (count($conversation) > MAX_HISTORY_MESSAGES) {
                $conversation = array_slice($conversation, -MAX_HISTORY_MESSAGES);
            }
            $_SESSION['messages'] = $conversation;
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
<head><meta charset="utf-8"><title>Ask AI</title></head>
<body>
<?php if (!$loggedIn): ?>
<h1>Login</h1>
<form method="post" action="">
<input type="hidden" name="login" value="1">
<label>Login <input name="user" required autocomplete="username"></label><br>
<label>Password <input type="password" name="pass" required autocomplete="current-password"></label><br>
<button type="submit">Log in</button>
</form>
<?php if ($loginError !== null): ?>
<p style="color:#b00"><?= h($loginError) ?></p>
<?php endif; ?>
<?php else: ?>
<p><a href="?logout=1">Log out</a></p>
<h1>Chat</h1>
<div id="chat">
<?php if ($history === []): ?>
<p><em>No messages yet. Chat history is kept until you reload the page.</em></p>
<?php else: ?>
<?php foreach ($history as $message): ?>
<?php if (!is_array($message)) { continue; } ?>
<div class="msg" style="border-top:1px solid #ddd;padding:8px 0">
<strong><?= ($message['role'] ?? '') === 'user' ? 'You' : 'AI' ?>:</strong>
<div style="white-space:pre-wrap"><?= h((string)($message['content'] ?? '')) ?></div>
<?php if (($message['role'] ?? '') === 'assistant' && ($message['content'] ?? '') === ''): ?>
<p><em>The model returned an empty answer (a stop sequence or the max tokens limit ended it early).</em></p>
<?php endif; ?>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>
<h2>Ask</h2>
<form method="post" action="">
<textarea name="text" rows="8" cols="80" maxlength="<?= MAX_INPUT_CHARS ?>" required style="box-sizing:border-box;width:1214px;height:382px"><?= h($prompt) ?></textarea><br>
<label>Max tokens <input type="number" name="max_tokens" min="1" max="<?= MAX_TOKENS_LIMIT ?>" placeholder="default" value="<?= h($maxTokensRaw) ?>"></label><br>
<label>Stop sequences (comma-separated, max <?= MAX_STOP_SEQUENCES ?>) <input name="stop" maxlength="300" value="<?= h($stopRaw) ?>"></label><br>
<label>Reasoning effort
<select name="reasoning">
<?php foreach (['' => 'Default', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High'] as $value => $label): ?>
<option value="<?= h($value) ?>"<?= strtolower($reasoningRaw) === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select>
</label><br>
<button type="submit">Send</button>
</form>
<?php if ($error !== null): ?>
<p style="color:#b00"><?= h($error) ?></p>
<?php endif; ?>
<?php endif; ?>
</body>
</html>
