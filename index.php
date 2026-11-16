<?php
declare(strict_types=1);

// Chat with an AI (OpenCode Go, OpenAI-compatible chat completions).
// The full conversation is stored on disk and never truncated: outside the web root when
// possible (../ai-data/), otherwise in data/ behind a PHP stub. Each request sends the last
// N messages plus optional older-context handling chosen in the UI (rolling summary,
// sliding window, or sticky facts).
// Settings and login credentials come from config.php (not in git; see config.example.php).

const MAX_INPUT_CHARS = 65536;
const MAX_STOP_SEQUENCES = 4;
const MAX_STOP_CHARS = 64;
const MAX_TOKENS_LIMIT = 32768;
const REASONING_EFFORTS = ['low', 'medium', 'high'];
const DEFAULT_CONTEXT_MESSAGES = 100;
const MIN_CONTEXT_MESSAGES = 1;
const MAX_CONTEXT_MESSAGES = 200;
const MAX_CHECKPOINTS = 20;
const MAX_BRANCHES = 12;
const CONTEXT_STRATEGIES = [
    'summary' => 'Summary',
    'sliding' => 'Sliding window',
    'facts' => 'Sticky facts',
];
const SUMMARY_MAX_TOKENS = 1400;
const SUMMARY_TRANSCRIPT_MAX_CHARS = 60000;
const SUMMARY_MESSAGE_MAX_CHARS = 4000;
const FACTS_MAX_TOKENS = 1400;
const FACTS_MAX_KEYS = 60;
const FACTS_KEY_MAX_CHARS = 100;
const FACTS_VALUE_MAX_CHARS = 400;
const FACTS_CHUNK_CHARS = 30000;
const MAX_TOOL_ROUNDS = 4;
const TOOL_EXCERPT_CHARS = 600;

const TOOL_SYSTEM_PROMPT = <<<'TXT'
LOCAL TOOLS
You can call the following local tools, and you should prefer them over guessing when they are relevant:
- find_task_answer: search the ENTIRE stored conversation history (including messages older than the recent window and messages already folded into the summary or sticky facts) for the answer to an earlier task or question.
- get_current_time: get the current date and time in a specific IANA timezone (for example Europe/Moscow or America/New_York).
- random_int: generate a cryptographically secure random integer between min and max (inclusive).

Use a tool whenever the answer depends on the full history, the current date/time, or a random number. Call the tool instead of guessing; never invent a time, a random number, or a remembered fact that a tool can provide. Only call tools that the current request needs; do not repeat a tool call for an earlier request.
Never claim that you used a tool unless you actually called it in this turn. If you use a local tool, mention it briefly in your final answer.
TXT;

// The transcript file is a PHP stub so a direct request cannot dump JSON, even if the
// preferred location outside the document root is unavailable.
const STORAGE_GUARD = "<?php http_response_code(403); exit; ?>\n";

const SUMMARY_INSTRUCTION = <<<'TXT'
You maintain a running summary of a long chat about a web application.
You receive the current summary and the messages that just fell out of the recent window.
Merge them into one updated summary.

Focus on REQUIREMENTS: how the app should work - features, UI behaviour, defaults, limits,
data handling, deployment and security decisions, and open questions.
Keep concrete numbers, names and rules exactly. Keep other topics only when they change how the
app should work. Drop small talk and one-off questions.

Write concise bullet points, at most 350 words, in English. Output only the summary.
TXT;

const STICKY_FACTS_INSTRUCTION = <<<'TXT'
You maintain a compact key-value store of sticky facts from a long chat about a web application.
You receive the current facts as a JSON object and messages that just fell out of the recent window.
Return ONE updated JSON object that merges the new information into the current facts.

Rules:
- Keep facts that are still true; update changed values and drop contradicted or obsolete facts.
- Prefer stable, reusable facts: app requirements, features, UI behaviour, defaults, limits, data handling, deployment and security decisions, user preferences, names, numbers, and open questions.
- Use short descriptive keys (2 to 6 words). Values must be single concise strings, at most 300 characters.
- Do not include small talk, one-off questions, or transient details.
- Keep at most 60 facts.
- Return only the JSON object, without markdown fences or commentary.
TXT;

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
        'messages' => (static function (array $messages): array {
            $clean = [];
            foreach ($messages as $message) {
                if (!is_array($message)) {
                    continue;
                }
                $role = (string)($message['role'] ?? 'user');
                // Never send stored reasoning back: it is display-only and not part of the conversation.
                $entry = ['role' => $role, 'content' => (string)($message['content'] ?? '')];
                if ($role === 'assistant' && !empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                    $entry['tool_calls'] = $message['tool_calls'];
                }
                if ($role === 'tool') {
                    $entry['tool_call_id'] = (string)($message['tool_call_id'] ?? '');
                    if (!empty($message['name'])) {
                        $entry['name'] = (string)$message['name'];
                    }
                }
                $clean[] = $entry;
            }
            return $clean;
        })($messages),
    ];
    if (!empty($opts['tools']) && is_array($opts['tools'])) {
        $request['tools'] = array_values($opts['tools']);
        $request['tool_choice'] = $opts['tool_choice'] ?? 'auto';
    }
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

    $toolCalls = $data['choices'][0]['message']['tool_calls'] ?? [];
    if (!is_array($toolCalls)) {
        $toolCalls = [];
    }

    return [
        'content' => $content,
        'reasoning' => $reasoning,
        'usage' => is_array($usage) ? $usage : [],
        'duration' => $duration,
        'tool_calls' => array_values($toolCalls),
        'finish_reason' => $data['choices'][0]['finish_reason'] ?? null,
    ];
}

function tool_definitions(): array
{
    return [
        [
            'type' => 'function',
            'function' => [
                'name' => 'find_task_answer',
                'description' => 'Search the ENTIRE stored conversation history, including messages older than the recent window and messages already folded into the summary or sticky facts, for the answer to an earlier task or question. Returns the best matching messages with an excerpt.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'Keywords or a phrase describing the task, question, or answer to find.',
                        ],
                        'limit' => [
                            'type' => 'integer',
                            'description' => 'Maximum number of matches to return (1-10). Defaults to 5.',
                            'minimum' => 1,
                            'maximum' => 10,
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'get_current_time',
                'description' => 'Get the current date and time in a specific IANA timezone. Use whenever the answer depends on the current date or time.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'timezone' => [
                            'type' => 'string',
                            'description' => 'IANA timezone name, for example Europe/Moscow or America/New_York. Defaults to UTC.',
                        ],
                    ],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'random_int',
                'description' => 'Generate a cryptographically secure random integer between min and max (inclusive). Use when the user asks for a random number.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'min' => ['type' => 'integer', 'description' => 'Inclusive lower bound.'],
                        'max' => ['type' => 'integer', 'description' => 'Inclusive upper bound.'],
                    ],
                    'required' => ['min', 'max'],
                ],
            ],
        ],
    ];
}

function text_lower(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

function text_sub(string $s, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return $length === null
            ? mb_substr($s, $start, null, 'UTF-8')
            : mb_substr($s, $start, $length, 'UTF-8');
    }
    return $length === null ? substr($s, $start) : substr($s, $start, $length);
}

function text_pos(string $haystack, string $needle): int|false
{
    if ($needle === '') {
        return false;
    }
    return function_exists('mb_strpos')
        ? mb_strpos($haystack, $needle, 0, 'UTF-8')
        : strpos($haystack, $needle);
}

function tool_int_arg($value): ?int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_float($value) && floor($value) === $value
        && $value >= (float)PHP_INT_MIN && $value <= (float)PHP_INT_MAX) {
        return (int)$value;
    }
    if (is_string($value)) {
        $trimmed = trim($value);
        if (preg_match('/^-?\d+$/', $trimmed) && strlen(ltrim($trimmed, '-')) <= 18) {
            return (int)$trimmed;
        }
    }
    return null;
}

function tool_find_task_answer(array $args, array $context): array
{
    $query = trim((string)($args['query'] ?? ''));
    if ($query === '') {
        return ['error' => 'The "query" parameter is required.'];
    }

    $limit = tool_int_arg($args['limit'] ?? 5);
    if ($limit === null) {
        $limit = 5;
    }
    $limit = max(1, min(10, $limit));

    $messages = is_array($context['messages'] ?? null) ? $context['messages'] : [];
    $summary = (string)($context['summary'] ?? '');
    $upto = (int)($context['summarized_upto'] ?? 0);
    $facts = is_array($context['facts'] ?? null) ? $context['facts'] : [];
    $factsUpto = (int)($context['facts_upto'] ?? 0);
    $strategy = (string)($context['strategy'] ?? 'summary');

    $needle = text_lower($query);
    $stopwords = [
        'the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'with', 'about', 'from', 'by',
        'at', 'is', 'are', 'was', 'were', 'be', 'been', 'being', 'do', 'does', 'did', 'have', 'has',
        'had', 'what', 'which', 'who', 'when', 'where', 'why', 'how', 'this', 'that', 'these', 'those',
        'it', 'its', 'i', 'you', 'he', 'she', 'we', 'they', 'me', 'my', 'your', 'our', 'their',
        'please', 'tell', 'show', 'find', 'search', 'answer', 'task', 'question', 'history', 'context',
        'earlier', 'previous', 'again', 'can', 'could', 'would', 'should',
        'и', 'в', 'во', 'не', 'что', 'он', 'на', 'я', 'с', 'со', 'как', 'а', 'то', 'все', 'она',
        'так', 'его', 'но', 'да', 'ты', 'к', 'у', 'же', 'вы', 'за', 'бы', 'по', 'только', 'ее',
        'мне', 'было', 'вот', 'от', 'меня', 'еще', 'нет', 'о', 'из', 'ему', 'теперь', 'когда',
        'даже', 'ну', 'ли', 'если', 'уже', 'или', 'ни', 'быть', 'был', 'него', 'до', 'вас', 'вам',
        'там', 'потом', 'себя', 'ей', 'может', 'они', 'тут', 'где', 'есть', 'надо', 'ней', 'для',
        'мы', 'тебя', 'их', 'чем', 'была', 'сам', 'чтоб', 'без', 'чего', 'раз', 'тоже', 'себе',
        'под', 'будет', 'тогда', 'кто', 'этот', 'того', 'потому', 'этого', 'какой', 'какая',
        'какое', 'здесь', 'этом', 'один', 'почти', 'мой', 'тем', 'чтобы', 'нее', 'сейчас', 'были',
        'куда', 'зачем', 'всех', 'можно', 'при', 'после', 'над', 'больше', 'тот', 'через', 'эти',
        'нас', 'про', 'всего', 'них', 'много', 'эту', 'моя', 'перед', 'том', 'такой', 'им', 'более',
        'всегда', 'всю', 'между', 'скажи', 'ответ', 'задача', 'вопрос', 'найди', 'история', 'контекст',
        'раньше', 'это', 'как',
    ];

    $terms = [];
    foreach (preg_split('/[^\p{L}\p{N}]+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) as $term) {
        if (text_length($term) < 2 || in_array($term, $stopwords, true)) {
            continue;
        }
        $terms[$term] = true;
    }
    $terms = array_keys($terms);
    if ($terms === []) {
        $terms = [$needle];
    }

    $matches = [];
    foreach ($messages as $index => $message) {
        if (!is_array($message)) {
            continue;
        }
        $content = trim((string)($message['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $hay = text_lower($content);
        $score = 0;
        if (text_pos($hay, $needle) !== false) {
            $score += 100;
        }
        foreach ($terms as $term) {
            if (text_pos($hay, $term) !== false) {
                $score += 10;
            }
        }
        if ($score === 0) {
            continue;
        }

        $pos = text_pos($hay, $needle);
        if ($pos === false) {
            foreach ($terms as $term) {
                $found = text_pos($hay, $term);
                if ($found !== false) {
                    $pos = $found;
                    break;
                }
            }
        }
        if ($pos === false) {
            $pos = 0;
        }

        $start = max(0, $pos - 120);
        $excerpt = text_sub($content, $start, TOOL_EXCERPT_CHARS);
        if ($start > 0) {
            $excerpt = '...' . $excerpt;
        }
        if ($start + TOOL_EXCERPT_CHARS < text_length($content)) {
            $excerpt .= '...';
        }

        $matches[] = [
            'index' => $index,
            'role' => (string)($message['role'] ?? ''),
            'in_summary' => $index < $upto,
            'in_facts' => $index < $factsUpto,
            'score' => $score,
            'excerpt' => $excerpt,
        ];
    }

    usort($matches, static function (array $a, array $b): int {
        return ($b['score'] <=> $a['score']) ?: ($b['index'] <=> $a['index']);
    });
    $matches = array_slice($matches, 0, $limit);

    return [
        'query' => $query,
        'total_messages' => count($messages),
        'context_strategy' => $strategy,
        'summarized_upto' => $upto,
        'summary_available' => $summary !== '',
        'facts_upto' => $factsUpto,
        'facts_available' => $facts !== [],
        'matches' => $matches,
        'note' => $matches === []
            ? 'No stored message matched the query. The summary or sticky facts may still contain relevant context.'
            : 'Matches come from the full stored history; in_summary/in_facts mean the message is already folded into that older-context store.',
    ];
}

function tool_get_current_time(array $args): array
{
    $timezone = trim((string)($args['timezone'] ?? ''));
    if ($timezone === '') {
        $timezone = 'UTC';
    }

    try {
        $tz = new DateTimeZone($timezone);
    } catch (Exception $e) {
        return ['error' => 'Unknown timezone "' . $timezone . '". Use an IANA name such as Europe/Moscow.'];
    }

    $now = new DateTimeImmutable('now', $tz);
    return [
        'timezone' => $tz->getName(),
        'iso8601' => $now->format('Y-m-d\TH:i:sP'),
        'human' => $now->format('l, F j, Y H:i:s P'),
        'date' => $now->format('Y-m-d'),
        'time' => $now->format('H:i:s'),
        'weekday' => $now->format('l'),
        'utc_offset' => $now->format('P'),
        'unix' => $now->getTimestamp(),
    ];
}

function tool_random_int(array $args): array
{
    $min = tool_int_arg($args['min'] ?? null);
    $max = tool_int_arg($args['max'] ?? null);
    if ($min === null || $max === null) {
        return ['error' => 'Both "min" and "max" must be integers.'];
    }
    if ($min > $max) {
        return ['error' => '"min" must be less than or equal to "max".'];
    }

    return [
        'value' => random_int($min, $max),
        'min' => $min,
        'max' => $max,
        'inclusive' => true,
    ];
}

function execute_local_tool(string $name, array $args, array $context): array
{
    return match ($name) {
        'find_task_answer' => tool_find_task_answer($args, $context),
        'get_current_time' => tool_get_current_time($args),
        'random_int' => tool_random_int($args),
        default => ['error' => 'Unknown local tool: ' . $name],
    };
}

// Detects an affirmative "I used/called <tool>" claim, so a fabricated result can be
// replaced by a real call. Negative mentions ("I did not need the X tool") are ignored.
function answer_claims_tool(string $answer, string $tool): bool
{
    if ($answer === '' || $tool === '') {
        return false;
    }
    $lower = text_lower($answer);
    $name = preg_quote(text_lower($tool), '/');
    $pattern = '/\b(?:used|called|invoked|ran|using|calling)\b[^.\n]{0,40}\b' . $name . '\b/u';
    if (preg_match($pattern, $lower)) {
        return true;
    }
    return (bool)preg_match('/\b' . $name . '\b\s+(?:tool\s+)?(?:returned|gave|produced|said)\b/u', $lower);
}

// Runs the tool loop: each tool call is executed locally and its result is fed back
// to the model until it produces a final answer or MAX_TOOL_ROUNDS is reached.
function ask_with_tools(array $messages, array $cfg, array $engine, array $opts, array $context): array
{
    $toolOpts = $opts;
    $toolOpts['tools'] = tool_definitions();
    $toolNames = [];
    foreach ($toolOpts['tools'] as $definition) {
        $toolNames[] = (string)($definition['function']['name'] ?? '');
    }

    $conversation = $messages;
    $toolsUsed = [];
    $toolActivity = [];
    $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
    $reasoningTokens = 0;
    $reasoning = '';
    $answer = '';
    $started = microtime(true);
    // GLM sometimes writes "I used the random_int tool: 4" without calling it. When that
    // happens, force the claimed tool once so the answer carries a real result.
    $claimedRetry = false;
    $forcedTool = '';

    for ($round = 0; $round < MAX_TOOL_ROUNDS; $round++) {
        $roundOpts = $toolOpts;
        if ($forcedTool !== '') {
            $roundOpts['tool_choice'] = [
                'type' => 'function',
                'function' => ['name' => $forcedTool],
            ];
        }
        $result = ask_ai($conversation, $cfg, $engine, $roundOpts);
        foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $key) {
            $usage[$key] += (int)($result['usage'][$key] ?? 0);
        }
        $reasoningTokens += (int)($result['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0);
        if ($result['reasoning'] !== '') {
            $reasoning = $result['reasoning'];
        }

        $toolCalls = $result['tool_calls'];
        if ($toolCalls === []) {
            if (!$claimedRetry && $toolsUsed === []) {
                foreach ($toolNames as $name) {
                    if ($name !== '' && answer_claims_tool($result['content'], $name)) {
                        $claimedRetry = true;
                        $forcedTool = $name;
                        break;
                    }
                }
                if ($forcedTool !== '') {
                    // Do not replay the fabricated draft: it makes the model answer as if
                    // replying to a correction. The nudge is also what makes MiMo (which
                    // ignores tool_choice) actually call the tool.
                    $conversation[] = [
                        'role' => 'system',
                        'content' => 'A draft answer claimed to use the ' . $forcedTool
                            . ' tool without calling it. Ignore that draft. Call ' . $forcedTool
                            . ' with the requested parameters now and answer using the actual result.',
                    ];
                    continue;
                }
            }
            $answer = $result['content'];
            break;
        }

        $conversation[] = [
            'role' => 'assistant',
            'content' => $result['content'],
            'tool_calls' => $toolCalls,
        ];

        foreach ($toolCalls as $call) {
            if (!is_array($call)) {
                continue;
            }
            $name = (string)($call['function']['name'] ?? '');
            $arguments = $call['function']['arguments'] ?? '{}';
            $args = json_decode((string)$arguments, true);
            if (!is_array($args)) {
                $args = [];
            }

            try {
                $toolResult = execute_local_tool($name, $args, $context);
            } catch (Throwable $e) {
                $toolResult = ['error' => 'Tool failed: ' . $e->getMessage()];
            }
            if ($name !== '') {
                $toolsUsed[] = $name;
                $toolActivity[] = [
                    'name' => $name,
                    'arguments' => $args,
                    'ok' => !isset($toolResult['error']),
                ];
            }

            $encoded = json_encode($toolResult, JSON_UNESCAPED_UNICODE);
            if (!is_string($encoded)) {
                $encoded = '{"error":"Cannot encode the tool result."}';
            }

            $conversation[] = [
                'role' => 'tool',
                'tool_call_id' => (string)($call['id'] ?? ''),
                'name' => $name,
                'content' => $encoded,
            ];
        }
        $forcedTool = '';
    }

    if ($answer === '') {
        $answer = 'The model did not return a final answer after the local tool calls.';
    }

    $usage['completion_tokens_details'] = ['reasoning_tokens' => $reasoningTokens];

    return [
        'content' => $answer,
        'reasoning' => $reasoning,
        'usage' => $usage,
        'duration' => microtime(true) - $started,
        'tools_used' => array_values(array_unique($toolsUsed)),
        'tool_activity' => $toolActivity,
    ];
}

// Guarantees that a tool use is visible in the answer even if the model forgets to mention it.
function with_tool_note(string $answer, array $tools): string
{
    if ($tools === []) {
        return $answer;
    }

    $lower = text_lower($answer);
    $missing = [];
    foreach ($tools as $tool) {
        if (text_pos($lower, text_lower($tool)) === false) {
            $missing[] = $tool;
        }
    }
    if ($missing === []) {
        return $answer;
    }

    $label = count($missing) === 1 ? 'Local tool used' : 'Local tools used';
    return rtrim($answer) . "\n\n" . $label . ': ' . implode(', ', $missing) . '.';
}

function storage_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }

    // Preferred: one level above the document root, so the transcript cannot be downloaded.
    $outside = dirname(__DIR__, 2) . '/ai-data';
    if (@is_dir($outside) && @is_writable($outside)) {
        $dir = $outside;
        return $dir;
    }
    if (!@is_dir($outside) && @mkdir($outside, 0700, true) && @is_writable($outside)) {
        $dir = $outside;
        return $dir;
    }

    // Fallback: inside the app directory; the PHP stub guard blocks direct access.
    $dir = __DIR__ . '/data';
    return $dir;
}

function storage_path(): string
{
    return storage_dir() . '/chat.php';
}

function default_session_stats(): array
{
    return [
        'turns' => 0,
        'prompt_tokens' => 0,
        'completion_tokens' => 0,
        'total_tokens' => 0,
        'seconds' => 0.0,
        'summary_seconds' => 0.0,
        'tool_calls' => 0,
        'summary_updates' => 0,
        'since' => null,
        'updated_at' => null,
    ];
}

function normalize_session_stats($raw): array
{
    $stats = default_session_stats();
    if (!is_array($raw)) {
        return $stats;
    }
    foreach (['turns', 'prompt_tokens', 'completion_tokens', 'total_tokens', 'tool_calls', 'summary_updates'] as $key) {
        if (isset($raw[$key]) && is_numeric($raw[$key])) {
            $stats[$key] = max(0, (int)$raw[$key]);
        }
    }
    foreach (['seconds', 'summary_seconds'] as $key) {
        if (isset($raw[$key]) && is_numeric($raw[$key])) {
            $stats[$key] = max(0.0, (float)$raw[$key]);
        }
    }
    foreach (['since', 'updated_at'] as $key) {
        if (isset($raw[$key]) && is_numeric($raw[$key])) {
            $stats[$key] = max(0, (int)$raw[$key]);
        }
    }
    return $stats;
}

// Key-value facts are stored as a flat object: {short key: concise string value}.
function normalize_facts($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $facts = [];
    foreach ($raw as $key => $value) {
        if (!is_string($key) && !is_int($key)) {
            continue;
        }
        $key = trim((string)$key);
        if ($key === '' || !is_scalar($value)) {
            continue;
        }
        if (is_bool($value)) {
            $value = $value ? 'yes' : 'no';
        }
        $value = trim((string)$value);
        if ($value === '') {
            continue;
        }
        $facts[text_cut($key, FACTS_KEY_MAX_CHARS)] = text_cut($value, FACTS_VALUE_MAX_CHARS);
        if (count($facts) >= FACTS_MAX_KEYS) {
            break;
        }
    }
    return $facts;
}

function facts_block(array $facts): string
{
    $lines = [];
    foreach ($facts as $key => $value) {
        $lines[] = '- ' . single_line((string)$key) . ': ' . single_line((string)$value);
    }
    return implode("\n", $lines);
}

function single_line(string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
}

function normalize_messages($raw): array
{
    $messages = [];
    foreach ((array)$raw as $message) {
        if (!is_array($message)) {
            continue;
        }
        $role = $message['role'] ?? null;
        $content = $message['content'] ?? null;
        if (!is_string($role) || !is_string($content)) {
            continue;
        }
        $messages[] = $message;
    }
    return $messages;
}

// A branch is a complete conversation line: its own transcript, older-context stores,
// strategy, window, and stats. The store file keeps every branch until it is deleted.
function default_branch(string $name, string $strategy = 'summary', int $window = DEFAULT_CONTEXT_MESSAGES): array
{
    return [
        'name' => $name,
        'strategy' => $strategy,
        'window' => $window,
        'messages' => [],
        'summary' => '',
        'summarized_upto' => 0,
        'facts' => [],
        'facts_upto' => 0,
        'last_stats' => null,
        'session_stats' => default_session_stats(),
        'parent' => null,
        'checkpoint' => null,
        'created_at' => time(),
    ];
}

function normalize_branch($raw, string $id): array
{
    $raw = is_array($raw) ? $raw : [];
    $messages = normalize_messages($raw['messages'] ?? []);
    $name = is_string($raw['name'] ?? null) ? trim($raw['name']) : '';
    $branch = default_branch(
        $name !== '' ? $name : $id,
        resolve_context_strategy($raw['strategy'] ?? null),
        resolve_context_window($raw['window'] ?? null)
    );
    $upto = is_numeric($raw['summarized_upto'] ?? null) ? (int)$raw['summarized_upto'] : 0;
    $factsUpto = is_numeric($raw['facts_upto'] ?? null) ? (int)$raw['facts_upto'] : 0;
    $branch['messages'] = $messages;
    $branch['summary'] = is_string($raw['summary'] ?? null) ? $raw['summary'] : '';
    $branch['summarized_upto'] = max(0, min($upto, count($messages)));
    $branch['facts'] = normalize_facts($raw['facts'] ?? null);
    $branch['facts_upto'] = max(0, min($factsUpto, count($messages)));
    $branch['last_stats'] = is_array($raw['last_stats'] ?? null) ? $raw['last_stats'] : null;
    $branch['session_stats'] = normalize_session_stats($raw['session_stats'] ?? null);
    $branch['parent'] = is_string($raw['parent'] ?? null) ? $raw['parent'] : null;
    $branch['checkpoint'] = is_string($raw['checkpoint'] ?? null) ? $raw['checkpoint'] : null;
    $branch['created_at'] = is_numeric($raw['created_at'] ?? null) ? (int)$raw['created_at'] : time();
    return $branch;
}

function normalize_checkpoint_snapshot($raw): array
{
    $raw = is_array($raw) ? $raw : [];
    $messages = normalize_messages($raw['messages'] ?? []);
    $upto = is_numeric($raw['summarized_upto'] ?? null) ? (int)$raw['summarized_upto'] : 0;
    $factsUpto = is_numeric($raw['facts_upto'] ?? null) ? (int)$raw['facts_upto'] : 0;
    return [
        'messages' => $messages,
        'summary' => is_string($raw['summary'] ?? null) ? $raw['summary'] : '',
        'summarized_upto' => max(0, min($upto, count($messages))),
        'facts' => normalize_facts($raw['facts'] ?? null),
        'facts_upto' => max(0, min($factsUpto, count($messages))),
        'window' => resolve_context_window($raw['window'] ?? null),
        'strategy' => resolve_context_strategy($raw['strategy'] ?? null),
    ];
}

function normalize_checkpoint($raw): ?array
{
    if (!is_array($raw)) {
        return null;
    }
    $id = $raw['id'] ?? null;
    if (!is_string($id) || $id === '') {
        return null;
    }
    $snapshot = normalize_checkpoint_snapshot($raw['snapshot'] ?? []);
    $label = is_string($raw['label'] ?? null) && trim($raw['label']) !== ''
        ? trim($raw['label'])
        : 'Checkpoint';
    return [
        'id' => $id,
        'label' => $label,
        'branch' => is_string($raw['branch'] ?? null) ? $raw['branch'] : 'main',
        'at' => max(0, min(is_numeric($raw['at'] ?? null) ? (int)$raw['at'] : 0, count($snapshot['messages']))),
        'created_at' => is_numeric($raw['created_at'] ?? null) ? (int)$raw['created_at'] : time(),
        'snapshot' => $snapshot,
    ];
}

function branch_name_for(array $branches): string
{
    $letters = range('A', 'Z');
    $index = max(0, count($branches) - 1);
    $suffix = $letters[$index] ?? (string)($index + 1);
    return 'Branch ' . $suffix;
}

function new_checkpoint_id(): string
{
    return 'cp_' . bin2hex(random_bytes(4));
}

function new_branch_id(): string
{
    return 'br_' . bin2hex(random_bytes(4));
}

// Inline marker rendered at the checkpoint position. It is the control surface for
// rewinding a line and for forking a new branch with a chosen older-context strategy.
function checkpoint_html(array $cp, bool $actions): string
{
    $id = h((string)$cp['id']);
    $title = h((string)$cp['label']);
    $meta = (int)$cp['at'] . ' messages · ' . h(gmdate('H:i', (int)$cp['created_at'])) . ' UTC';
    $out = '<div class="checkpoint" id="' . $id . '">'
        . '<div class="cp-head"><span class="cp-title">◆ ' . $title . '</span>'
        . '<span class="cp-meta">' . $meta . ($actions ? '' : ' · branch point') . '</span></div>';
    if ($actions) {
        $out .= '<div class="cp-actions">'
            . '<form method="post" action="">'
            . '<input type="hidden" name="rewind_checkpoint" value="' . $id . '">'
            . '<button type="submit" class="cp-btn">Return here</button>'
            . '</form>'
            . '<form method="post" action="" class="cp-branch-form">'
            . '<input type="hidden" name="branch_checkpoint" value="' . $id . '">'
            . '<select name="branch_strategy" aria-label="Branch strategy">'
            . '<option value="summary">Summary</option>'
            . '<option value="facts">Sticky facts</option>'
            . '</select>'
            . '<button type="submit" class="cp-btn">Branch</button>'
            . '</form>'
            . '</div>';
    }
    return $out . '</div>';
}

// Returns every conversation line (branches), the active branch, and saved checkpoints.
function load_state(): array
{
    $defaults = [
        'branches' => ['main' => default_branch('Main')],
        'active_branch' => 'main',
        'checkpoints' => [],
    ];

    $path = storage_path();
    if (!@is_file($path)) {
        return $defaults;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw)) {
        return $defaults;
    }
    if (str_starts_with($raw, STORAGE_GUARD)) {
        $raw = substr($raw, strlen(STORAGE_GUARD));
    }
    if (trim($raw) === '') {
        return $defaults;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return $defaults;
    }

    $branches = [];
    if (isset($data['branches']) && is_array($data['branches']) && $data['branches'] !== []) {
        foreach ($data['branches'] as $id => $rawBranch) {
            if (!is_string($id) || $id === '') {
                continue;
            }
            $branches[$id] = normalize_branch($rawBranch, $id);
        }
    }

    // Migration: store files written before branching keep one line at the top level.
    if ($branches === []) {
        $branches['main'] = normalize_branch([
            'name' => 'Main',
            'messages' => $data['messages'] ?? [],
            'summary' => $data['summary'] ?? '',
            'summarized_upto' => $data['summarized_upto'] ?? 0,
            'facts' => $data['facts'] ?? [],
            'facts_upto' => $data['facts_upto'] ?? 0,
            'last_stats' => $data['last_stats'] ?? null,
            'session_stats' => $data['session_stats'] ?? null,
            'strategy' => $_SESSION['context_strategy'] ?? 'summary',
            'window' => $_SESSION['context_messages'] ?? DEFAULT_CONTEXT_MESSAGES,
        ], 'main');
    }

    $active = $data['active_branch'] ?? null;
    if (!is_string($active) || !isset($branches[$active])) {
        $active = (string)array_key_first($branches);
    }

    $checkpoints = [];
    foreach ((array)($data['checkpoints'] ?? []) as $rawCheckpoint) {
        $checkpoint = normalize_checkpoint($rawCheckpoint);
        if ($checkpoint !== null && isset($branches[$checkpoint['branch']])) {
            $checkpoints[] = $checkpoint;
        }
    }

    return [
        'branches' => $branches,
        'active_branch' => $active,
        'checkpoints' => $checkpoints,
    ];
}

function save_state(array $state): void
{
    $dir = storage_dir();
    if (!@is_dir($dir) && !@mkdir($dir, 0700, true) && !@is_dir($dir)) {
        throw new RuntimeException('Cannot create the context directory on the server.');
    }

    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Cannot encode the context file.');
    }
    $json = STORAGE_GUARD . $json;

    $path = storage_path();
    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Cannot open the context file for writing.');
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the context file.');
        }
        ftruncate($handle, 0);
        rewind($handle);
        if (fwrite($handle, $json) === false) {
            throw new RuntimeException('Cannot write the context file.');
        }
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }
    if (function_exists('chmod')) {
        @chmod($path, 0600);
    }
}

function text_cut(string $s, int $max): string
{
    if (text_length($s) <= $max) {
        return $s;
    }
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
}

function summary_transcript(array $messages): string
{
    $parts = [];
    $budget = SUMMARY_TRANSCRIPT_MAX_CHARS;
    foreach ($messages as $message) {
        $content = trim((string)($message['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $content = text_cut($content, SUMMARY_MESSAGE_MAX_CHARS);
        $role = ($message['role'] ?? '') === 'assistant' ? 'Assistant' : 'User';
        $chunk = $role . ': ' . $content . "\n\n";
        if (text_length($chunk) > $budget) {
            $parts[] = "[... older messages truncated ...]\n\n";
            break;
        }
        $parts[] = $chunk;
        $budget -= text_length($chunk);
    }
    return implode('', $parts);
}

// Merges messages that aged out of the window into the rolling summary.
// Returns the new summary, or null when the summarizer call failed.
function update_summary(string $summary, array $messages, array $cfg, array $engine): ?string
{
    $transcript = summary_transcript($messages);
    if ($transcript === '') {
        return $summary;
    }

    $prompt = "CURRENT SUMMARY:\n"
        . ($summary !== '' ? $summary : '(empty)')
        . "\n\nMESSAGES TO ADD:\n"
        . $transcript;

    try {
        $result = ask_ai([
            ['role' => 'system', 'content' => SUMMARY_INSTRUCTION],
            ['role' => 'user', 'content' => $prompt],
        ], $cfg, $engine, ['max_tokens' => SUMMARY_MAX_TOKENS]);
    } catch (RuntimeException $e) {
        error_log('Summary update failed: ' . $e->getMessage());
        return null;
    }

    $updated = trim($result['content']);
    return $updated === '' ? null : $updated;
}

// Splits older messages into bounded transcripts so a large backlog can be folded into facts
// in several calls without dropping the tail.
function facts_transcripts(array $messages): array
{
    $chunks = [];
    $parts = [];
    $length = 0;
    foreach ($messages as $message) {
        $content = trim((string)($message['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $content = text_cut($content, SUMMARY_MESSAGE_MAX_CHARS);
        $role = ($message['role'] ?? '') === 'assistant' ? 'Assistant' : 'User';
        $part = $role . ': ' . $content . "\n\n";
        $partLength = text_length($part);
        if ($parts !== [] && $length + $partLength > FACTS_CHUNK_CHARS) {
            $chunks[] = implode('', $parts);
            $parts = [];
            $length = 0;
        }
        $parts[] = $part;
        $length += $partLength;
    }
    if ($parts !== []) {
        $chunks[] = implode('', $parts);
    }
    return $chunks;
}

// Extracts the JSON object from a model answer (tolerates code fences and stray prose).
function parse_facts_response(string $content): ?array
{
    $text = trim($content);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $m)) {
        $text = trim($m[1]);
    }
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start === false || $end === false || $end < $start) {
        return null;
    }
    $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
    if (!is_array($decoded)) {
        return null;
    }
    if ($decoded !== [] && array_is_list($decoded)) {
        return null;
    }
    return normalize_facts($decoded);
}

// Merges messages that aged out of the sliding window into the sticky facts object.
// Returns the updated facts, or null when an extraction call failed (nothing is advanced).
function update_facts(array $facts, array $messages, array $cfg, array $engine): ?array
{
    $transcripts = facts_transcripts($messages);
    if ($transcripts === []) {
        return $facts;
    }

    $current = normalize_facts($facts);
    foreach ($transcripts as $transcript) {
        $prompt = "CURRENT FACTS (JSON):\n"
            . json_encode($current === [] ? new stdClass() : $current, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            . "\n\nMESSAGES TO ADD:\n"
            . $transcript;

        try {
            $result = ask_ai([
                ['role' => 'system', 'content' => STICKY_FACTS_INSTRUCTION],
                ['role' => 'user', 'content' => $prompt],
            ], $cfg, $engine, ['max_tokens' => FACTS_MAX_TOKENS]);
        } catch (RuntimeException $e) {
            error_log('Facts update failed: ' . $e->getMessage());
            return null;
        }

        $parsed = parse_facts_response((string)$result['content']);
        if ($parsed === null) {
            error_log('Facts update returned invalid JSON: ' . text_cut((string)$result['content'], 500));
            return null;
        }
        // An empty object is ignored so a formatting slip cannot wipe known facts.
        if ($parsed !== []) {
            $current = $parsed;
        }
    }
    return $current;
}

function human_bytes(float $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $unit = 0;
    while ($bytes >= 1024 && $unit < count($units) - 1) {
        $bytes /= 1024;
        $unit++;
    }
    return number_format($bytes, $unit === 0 ? 0 : 1, '.', ' ') . ' ' . $units[$unit];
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

function parse_context_strategy(string $raw): string
{
    $raw = trim($raw);
    if (!isset(CONTEXT_STRATEGIES[$raw])) {
        throw new RuntimeException('Unknown context strategy.');
    }
    return $raw;
}

function parse_context_messages(string $raw): int
{
    if (!preg_match('/^\d+$/', $raw)) {
        throw new RuntimeException(
            'Recent messages must be a whole number between ' . MIN_CONTEXT_MESSAGES
            . ' and ' . MAX_CONTEXT_MESSAGES . '.'
        );
    }
    $value = (int)$raw;
    if ($value < MIN_CONTEXT_MESSAGES || $value > MAX_CONTEXT_MESSAGES) {
        throw new RuntimeException(
            'Recent messages must be a whole number between ' . MIN_CONTEXT_MESSAGES
            . ' and ' . MAX_CONTEXT_MESSAGES . '.'
        );
    }
    return $value;
}

function resolve_context_strategy($value): string
{
    return is_string($value) && isset(CONTEXT_STRATEGIES[$value]) ? $value : 'summary';
}

function resolve_context_window($value): int
{
    if (!is_numeric($value)) {
        return DEFAULT_CONTEXT_MESSAGES;
    }
    return max(MIN_CONTEXT_MESSAGES, min(MAX_CONTEXT_MESSAGES, (int)$value));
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

$state = load_state();
$activeBranchId = (string)$state['active_branch'];
$activeBranch = $state['branches'][$activeBranchId];
$history = $activeBranch['messages'];
$stats = $activeBranch['last_stats'];
$sessionStats = $activeBranch['session_stats'];
$engineId = resolve_engine_id((string)($_SESSION['engine'] ?? ''), $cfg);
$strategy = resolve_context_strategy($activeBranch['strategy'] ?? null);
$windowSize = resolve_context_window($activeBranch['window'] ?? null);
// Keep the session in sync so a fresh store and the Context panel show the active line.
$_SESSION['context_strategy'] = $strategy;
$_SESSION['context_messages'] = $windowSize;

$prompt = '';
$stopRaw = '';
$maxTokensRaw = '';
$reasoningRaw = '';
$temperatureRaw = (string)($_SESSION['temperature'] ?? '');
$error = null;
$contextError = null;
$windowInput = (string)$windowSize;
$strategyInput = $strategy;

// One-shot confirmation shown after applying context settings (PRG).
$contextNotice = null;
if (!empty($_SESSION['context_notice'])) {
    $contextNotice = (string)$_SESSION['context_notice'];
    unset($_SESSION['context_notice']);
}
$branchNotice = null;
if (!empty($_SESSION['branch_notice'])) {
    $branchNotice = (string)$_SESSION['branch_notice'];
    unset($_SESSION['branch_notice']);
}

if ($isPost && $loggedIn && isset($_POST['reset_stats'])) {
    try {
        $state['branches'][$activeBranchId]['session_stats'] = default_session_stats();
        save_state($state);
        header('Location: ./', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

if ($isPost && $loggedIn && isset($_POST['save_context'])) {
    $strategyRaw = trim((string)($_POST['context_strategy'] ?? ''));
    $windowRaw = trim((string)($_POST['context_messages'] ?? ''));
    $windowInput = $windowRaw;
    $strategyInput = $strategyRaw;
    try {
        $newStrategy = parse_context_strategy($strategyRaw);
        $newWindow = parse_context_messages($windowRaw);
        $_SESSION['context_strategy'] = $newStrategy;
        $_SESSION['context_messages'] = $newWindow;
        // Context settings belong to the active branch, not to the whole store.
        $state['branches'][$activeBranchId]['strategy'] = $newStrategy;
        $state['branches'][$activeBranchId]['window'] = $newWindow;
        save_state($state);
        $_SESSION['context_notice'] = 'Applied: ' . CONTEXT_STRATEGIES[$newStrategy]
            . ' · last ' . $newWindow . ' messages · ' . (string)$state['branches'][$activeBranchId]['name'] . '.';
        header('Location: ./', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $contextError = $e->getMessage();
    }
}

// --------------------------------------------------------------------- checkpoints
if ($isPost && $loggedIn && isset($_POST['create_checkpoint'])) {
    try {
        $line = $state['branches'][$activeBranchId];
        if ($line['messages'] === []) {
            throw new RuntimeException('Ask at least one question before creating a checkpoint.');
        }
        if (count($state['checkpoints']) >= MAX_CHECKPOINTS) {
            throw new RuntimeException('At most ' . MAX_CHECKPOINTS . ' checkpoints are kept.');
        }
        $number = count($state['checkpoints']) + 1;
        $state['checkpoints'][] = [
            'id' => new_checkpoint_id(),
            'label' => 'Checkpoint ' . $number,
            'branch' => $activeBranchId,
            'at' => count($line['messages']),
            'created_at' => time(),
            'snapshot' => [
                'messages' => $line['messages'],
                'summary' => $line['summary'],
                'summarized_upto' => $line['summarized_upto'],
                'facts' => $line['facts'],
                'facts_upto' => $line['facts_upto'],
                'window' => $line['window'],
                'strategy' => $line['strategy'],
            ],
        ];
        save_state($state);
        $_SESSION['branch_notice'] = 'Checkpoint ' . $number . ' saved: ' . count($line['messages'])
            . ' messages on ' . (string)$line['name'] . '.';
        header('Location: ./', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

if ($isPost && $loggedIn && isset($_POST['rewind_checkpoint'])) {
    try {
        $wanted = (string)$_POST['rewind_checkpoint'];
        $checkpoint = null;
        foreach ($state['checkpoints'] as $candidate) {
            if ($candidate['id'] === $wanted) {
                $checkpoint = $candidate;
                break;
            }
        }
        if ($checkpoint === null) {
            throw new RuntimeException('That checkpoint no longer exists.');
        }
        $branchId = $checkpoint['branch'];
        $snapshot = $checkpoint['snapshot'];
        $line = $state['branches'][$branchId];
        $line['messages'] = $snapshot['messages'];
        $line['summary'] = $snapshot['summary'];
        $line['summarized_upto'] = $snapshot['summarized_upto'];
        $line['facts'] = $snapshot['facts'];
        $line['facts_upto'] = $snapshot['facts_upto'];
        $line['window'] = $snapshot['window'];
        $line['strategy'] = $snapshot['strategy'];
        $line['last_stats'] = null;
        $state['branches'][$branchId] = $line;
        $state['active_branch'] = $branchId;
        $_SESSION['context_strategy'] = $line['strategy'];
        $_SESSION['context_messages'] = $line['window'];
        save_state($state);
        $_SESSION['branch_notice'] = 'Returned to ' . (string)$checkpoint['label'] . ': '
            . count($snapshot['messages']) . ' messages restored on ' . (string)$line['name'] . '.';
        header('Location: ./', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

if ($isPost && $loggedIn && isset($_POST['branch_checkpoint'])) {
    try {
        $wanted = (string)$_POST['branch_checkpoint'];
        $checkpoint = null;
        foreach ($state['checkpoints'] as $candidate) {
            if ($candidate['id'] === $wanted) {
                $checkpoint = $candidate;
                break;
            }
        }
        if ($checkpoint === null) {
            throw new RuntimeException('That checkpoint no longer exists.');
        }
        if (count($state['branches']) >= MAX_BRANCHES) {
            throw new RuntimeException('At most ' . MAX_BRANCHES . ' branches are kept.');
        }
        $branchStrategy = parse_context_strategy(trim((string)($_POST['branch_strategy'] ?? '')));
        $snapshot = $checkpoint['snapshot'];
        $branchId = new_branch_id();
        $line = default_branch(branch_name_for($state['branches']), $branchStrategy, $snapshot['window']);
        $line['messages'] = $snapshot['messages'];
        $line['summary'] = $snapshot['summary'];
        $line['summarized_upto'] = $snapshot['summarized_upto'];
        $line['facts'] = $snapshot['facts'];
        $line['facts_upto'] = $snapshot['facts_upto'];
        $line['parent'] = $checkpoint['branch'];
        $line['checkpoint'] = $checkpoint['id'];
        $line['created_at'] = time();
        $state['branches'][$branchId] = $line;
        $state['active_branch'] = $branchId;
        $_SESSION['context_strategy'] = $line['strategy'];
        $_SESSION['context_messages'] = $line['window'];
        save_state($state);
        $_SESSION['branch_notice'] = 'Created ' . (string)$line['name'] . ' · '
            . CONTEXT_STRATEGIES[$line['strategy']] . ' from ' . (string)$checkpoint['label']
            . ' (' . count($snapshot['messages']) . ' messages).';
        header('Location: ./', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

if ($isPost && $loggedIn && isset($_POST['switch_branch'])) {
    try {
        $wanted = (string)$_POST['switch_branch'];
        if (!isset($state['branches'][$wanted])) {
            throw new RuntimeException('That branch no longer exists.');
        }
        $line = $state['branches'][$wanted];
        $state['active_branch'] = $wanted;
        $_SESSION['context_strategy'] = $line['strategy'];
        $_SESSION['context_messages'] = $line['window'];
        save_state($state);
        $_SESSION['branch_notice'] = 'Switched to ' . (string)$line['name'] . ' · '
            . CONTEXT_STRATEGIES[$line['strategy']] . ' · ' . count($line['messages']) . ' messages.';
        header('Location: ./', true, 303);
        exit;
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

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

            // Long answers can take minutes to generate (MiMo is ~30 tokens/s), and a summary
            // update may add a second API call. Do not let PHP's default limit kill the request
            // before cURL's own timeout.
            if (function_exists('set_time_limit')) {
                @set_time_limit(2 * (int)($cfg['timeout'] ?? 60) + 60);
            }

            // Build older context according to the selected strategy. The window itself is
            // always the newest $windowSize messages; this block only handles what is older.
            $total = count($conversation);
            $cutoff = max(0, $total - $windowSize);
            $summary = (string)$state['branches'][$activeBranchId]['summary'];
            $summarizedUpto = (int)$state['branches'][$activeBranchId]['summarized_upto'];
            $facts = normalize_facts($state['branches'][$activeBranchId]['facts'] ?? null);
            $factsUpto = (int)$state['branches'][$activeBranchId]['facts_upto'];
            $summarySeconds = 0.0;
            $summaryUpdated = false;

            if ($strategy === 'summary' && $cutoff > $summarizedUpto) {
                $older = array_slice($conversation, $summarizedUpto, $cutoff - $summarizedUpto);
                $summaryStarted = microtime(true);
                $updated = update_summary($summary, $older, $cfg, ENGINES[$engineId]);
                $summarySeconds = microtime(true) - $summaryStarted;
                if ($updated !== null) {
                    $summaryUpdated = true;
                    $summary = $updated;
                    $summarizedUpto = $cutoff;
                    $state['branches'][$activeBranchId]['summary'] = $summary;
                    $state['branches'][$activeBranchId]['summarized_upto'] = $summarizedUpto;
                    // Persist older context even if the main request fails later.
                    try {
                        save_state($state);
                    } catch (RuntimeException $e) {
                        error_log('Cannot save summary: ' . $e->getMessage());
                    }
                }
            } elseif ($strategy === 'facts' && $cutoff > $factsUpto) {
                $older = array_slice($conversation, $factsUpto, $cutoff - $factsUpto);
                $factsStarted = microtime(true);
                $updatedFacts = update_facts($facts, $older, $cfg, ENGINES[$engineId]);
                $summarySeconds = microtime(true) - $factsStarted;
                if ($updatedFacts !== null) {
                    $summaryUpdated = true;
                    $facts = $updatedFacts;
                    $factsUpto = $cutoff;
                    $state['branches'][$activeBranchId]['facts'] = $facts;
                    $state['branches'][$activeBranchId]['facts_upto'] = $factsUpto;
                    try {
                        save_state($state);
                    } catch (RuntimeException $e) {
                        error_log('Cannot save facts: ' . $e->getMessage());
                    }
                }
            }

            // Send the recent window plus whatever older context this strategy keeps. If an
            // update failed, start at its last stored position so no message is silently dropped.
            $system = TOOL_SYSTEM_PROMPT;
            if ($strategy === 'summary') {
                $windowStart = max(0, min($cutoff, $summarizedUpto));
                if ($summary !== '') {
                    $system .= "\n\nSUMMARY OF THE EARLIER CONVERSATION (before the last "
                        . $windowSize . " messages; use it as context, do not repeat it verbatim):\n"
                        . $summary;
                }
            } elseif ($strategy === 'facts') {
                $windowStart = max(0, min($cutoff, $factsUpto));
                if ($facts !== []) {
                    $system .= "\n\nSTICKY FACTS FROM THE EARLIER CONVERSATION (key-value reference from before the last "
                        . $windowSize . " messages; keep them consistent unless the current request changes them):\n"
                        . facts_block($facts);
                }
            } else {
                $windowStart = $cutoff;
            }
            $apiMessages = [['role' => 'system', 'content' => $system]];
            $apiMessages = array_merge($apiMessages, array_slice($conversation, $windowStart));
            $contextMessages = $total - $windowStart;

            $result = ask_with_tools($apiMessages, $cfg, ENGINES[$engineId], [
                'stop' => $stop,
                'max_tokens' => $maxTokens,
                'reasoning' => $reasoning,
                'temperature' => $temperature,
            ], [
                'messages' => $conversation,
                'summary' => $summary,
                'summarized_upto' => $summarizedUpto,
                'facts' => $facts,
                'facts_upto' => $factsUpto,
                'strategy' => $strategy,
            ]);
            $toolsUsed = $result['tools_used'];
            $answer = with_tool_note($result['content'], $toolsUsed);
            $usage = $result['usage'];
            $reasoning = $result['reasoning'];

            $conversation[] = [
                'role' => 'assistant',
                'content' => $answer,
                'reasoning' => $reasoning,
                'reasoning_tokens' => token_count($usage['completion_tokens_details']['reasoning_tokens'] ?? null),
                'tools_used' => $toolsUsed,
                'tool_activity' => $result['tool_activity'],
            ];
            $state['branches'][$activeBranchId]['messages'] = $conversation;
            $promptTokens = token_count($usage['prompt_tokens'] ?? null);
            $completionTokens = token_count($usage['completion_tokens'] ?? null);
            $totalTokens = token_count($usage['total_tokens'] ?? null);
            $state['branches'][$activeBranchId]['last_stats'] = [
                'engine' => ENGINES[$engineId]['label'],
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $totalTokens,
                'seconds' => $result['duration'],
                'context_messages' => $contextMessages,
                'strategy' => CONTEXT_STRATEGIES[$strategy],
                'window' => $windowSize,
                'summary_chars' => $summary !== '' ? text_length($summary) : 0,
                'facts_count' => count($facts),
                'summary_seconds' => $summarySeconds,
            ];

            $sessionStats = normalize_session_stats($state['branches'][$activeBranchId]['session_stats'] ?? null);
            $now = time();
            $sessionStats['turns']++;
            foreach (['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'total_tokens' => $totalTokens] as $key => $value) {
                if ($value !== null) {
                    $sessionStats[$key] += $value;
                }
            }
            $sessionStats['seconds'] += (float)$result['duration'];
            $sessionStats['summary_seconds'] += $summarySeconds;
            $sessionStats['tool_calls'] += count($result['tool_activity']);
            if ($summaryUpdated) {
                $sessionStats['summary_updates']++;
            }
            if ($sessionStats['since'] === null) {
                $sessionStats['since'] = $now;
            }
            $sessionStats['updated_at'] = $now;
            $state['branches'][$activeBranchId]['session_stats'] = $sessionStats;
            save_state($state);

            // Redirect so a reload does not resubmit the message; the chat itself persists.
            header('Location: ./', true, 303);
            exit;
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
}

$diskFree = function_exists('disk_free_space') ? @disk_free_space(__DIR__) : false;
$diskTotal = function_exists('disk_total_space') ? @disk_total_space(__DIR__) : false;
$diskText = 'Disk free: n/a';
$diskLow = false;
if ($diskFree !== false && $diskTotal !== false && $diskTotal > 0) {
    $diskLow = ($diskFree / $diskTotal) < 0.10;
    $diskText = 'Disk free: ' . human_bytes((float)$diskFree)
        . ' of ' . human_bytes((float)$diskTotal)
        . ' (' . number_format($diskFree / $diskTotal * 100, 0) . '%)';
}

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><link rel="icon" type="image/x-icon" href="favicon.ico?v=1"><title>Chat</title>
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
  --user:hsl(205,75%,68%);
  --user-bg:hsl(205,45%,12%);
  --ai:hsl(145,45%,62%);
  --ai-bg:hsl(145,30%,11%);
  --think:hsl(38,88%,66%);
  --think-bg:hsl(38,35%,11%);
  --tool:hsl(275,62%,74%);
  --tool-bg:hsl(275,28%,12%);
}
*{box-sizing:border-box}
body{margin:0;padding:16px;background:var(--bg);color:var(--text);
  font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace;font-size:14px;line-height:1.5}
h1{font-size:20px;color:var(--text-strong);margin:0 0 12px}
h2{font-size:16px;color:var(--text-strong);margin:16px 0 8px}
a{color:var(--accent);text-decoration:none}
a:hover{text-decoration:underline}
.chat-row{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start;max-width:1780px}
#chat{flex:1 1 700px;min-width:0;width:1214px;max-width:1214px;height:382px;overflow-y:auto;background:var(--bg-weak);
  border:1px solid var(--border);border-radius:6px;padding:8px 12px;display:flex;flex-direction:column;gap:8px}
.chat-col{flex:1 1 700px;min-width:0;width:1214px;max-width:1214px}
.chat-col #chat{flex:0 0 auto;width:100%;max-width:100%}
#branch-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:var(--bg-weak);
  border:1px solid var(--border);border-radius:6px;padding:6px 8px;margin:0 0 8px;font-size:13px}
#branch-bar .bb-label{color:var(--text-weak);letter-spacing:.04em;text-transform:uppercase;font-size:12px;margin-right:2px}
.bb-form{margin:0}
.bb-chip{display:inline-flex;align-items:baseline;gap:8px;background:transparent;color:var(--text);
  border:1px solid var(--border);border-radius:999px;padding:4px 12px;font-size:13px;font-weight:600;cursor:pointer}
.bb-chip:hover{background:var(--bg-hover);color:var(--text-strong)}
.bb-chip.active{border-color:var(--accent);color:var(--accent);background:hsl(62,60%,11%)}
.bb-chip .sub{font-weight:400;font-size:11.5px;color:var(--text-weak)}
.bb-chip.active .sub{color:hsl(62,45%,70%)}
.bb-new{margin:0 0 0 auto}
.bb-new button{background:transparent;color:var(--accent);border:1px dashed hsl(62,45%,45%);
  border-radius:999px;padding:4px 12px;font-size:12px;font-weight:600;cursor:pointer}
.bb-new button:hover{background:hsl(62,50%,12%)}
.branch-notice{color:var(--accent);margin:0 0 8px;font-size:12.5px}
.checkpoint{border:1px dashed hsl(62,45%,42%);background:hsl(62,30%,9%);border-radius:6px;
  padding:6px 10px;display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center;justify-content:space-between}
.checkpoint .cp-head{display:flex;flex-wrap:wrap;gap:6px 10px;align-items:baseline}
.checkpoint .cp-title{color:var(--accent);font-weight:600}
.checkpoint .cp-meta{color:var(--text-weak);font-size:12px}
.checkpoint .cp-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.checkpoint form{margin:0;display:flex;gap:6px;align-items:center}
.cp-btn{background:transparent;color:var(--accent);border:1px solid hsl(62,45%,40%);
  border-radius:5px;padding:3px 10px;font:inherit;font-size:12px;font-weight:600;cursor:pointer}
.cp-btn:hover{background:hsl(62,45%,14%)}
.checkpoint select{font-size:12px;padding:2px 6px}
#stats{background:var(--bg-weak);
  border:1px solid var(--border);border-radius:6px;padding:8px 12px;font-size:13px}
.right{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start}
.side{flex:0 0 250px;width:250px;max-width:100%;display:flex;flex-direction:column;gap:16px}
.side aside{background:var(--bg-weak);border:1px solid var(--border);border-radius:6px;padding:8px 12px;font-size:13px}
.side h2{margin:0 0 8px;font-size:14px}
.side dl{display:grid;grid-template-columns:1fr auto;gap:6px 10px;margin:0}
.side dt{color:var(--text-weak)}
.side dd{margin:0;color:var(--text-strong);text-align:right;font-variant-numeric:tabular-nums}
.side form{margin:10px 0 0}
.reset{width:100%;padding:5px 10px;font-size:12px;font-weight:400;background:transparent;
  color:var(--text-weak);border:1px solid var(--border)}
.reset:hover{background:transparent;color:var(--danger);border-color:var(--danger)}
#context-panel{flex:0 0 250px;width:250px;max-width:100%;background:var(--bg-weak);
  border:1px solid var(--border);border-radius:6px;padding:8px 12px;font-size:13px}
#context-panel h2{margin:0 0 8px;font-size:14px}
#context-panel label{margin:6px 0}
#context-panel select,#context-panel input{width:100%}
#context-panel .apply{width:100%;padding:6px 12px;font-size:13px;margin-top:6px}
.applied{color:var(--accent);margin:8px 0 0;font-size:12px}
.active-context{color:var(--text-weak);margin:8px 0 0;font-size:12px}
.active-context strong{color:var(--text-strong)}
#context-panel .hint{display:block;margin-top:6px;max-width:none}
.msg{padding:8px 10px;border:0;border-left:3px solid transparent;border-radius:6px}
.msg strong{color:var(--text-strong)}
.msg.user{background:var(--user-bg);border-left-color:var(--user)}
.msg.user strong{color:var(--user)}
.msg.ai{background:var(--ai-bg);border-left-color:var(--ai)}
.msg.ai strong{color:var(--ai)}
.msg .text{white-space:pre-wrap;color:var(--text)}
.empty{color:var(--text-weak);margin:0}
details.think{margin:6px 0;padding:6px 8px;background:var(--think-bg);
  border-left:3px solid var(--think);border-radius:6px}
details.think summary{cursor:pointer;color:var(--think);font-weight:600}
details.think .text{border:0;padding:0;margin-top:4px;color:hsl(38,22%,82%)}
.tool-use{margin:6px 0;padding:6px 8px;background:var(--tool-bg);
  border-left:3px solid var(--tool);border-radius:6px;font-size:13px;
  display:flex;flex-wrap:wrap;gap:4px 12px;align-items:baseline}
.tool-use strong{color:var(--tool)}
.tool-call{display:flex;flex-wrap:wrap;gap:4px 6px;align-items:baseline}
.tool-name{color:var(--tool);font-weight:600}
.tool-call.error .tool-name{color:var(--danger)}
.tool-args{color:hsl(275,20%,80%)}
form{margin-top:8px}
label{display:block;margin:8px 0;color:var(--text-weak)}
.hint{color:var(--text-weak);font-size:12px;align-self:center;max-width:640px}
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
.topbar{display:flex;justify-content:space-between;align-items:baseline;gap:16px;margin:0 0 10px;
  font-size:13px;color:var(--text-weak)}
.disk{font-variant-numeric:tabular-nums;text-align:right}
.disk.low{color:var(--danger)}
</style>
</head>
<body>
<div class="topbar">
<?php if ($loggedIn): ?><a href="?logout=1">Log out</a><?php else: ?><span></span><?php endif; ?>
<span class="disk<?= $diskLow ? ' low' : '' ?>"><?= h($diskText) ?></span>
</div>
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
<h1>Chat</h1>
<?php
$checkpointMarkers = [];
$forkCheckpointId = (string)($state['branches'][$activeBranchId]['checkpoint'] ?? '');
foreach ($state['checkpoints'] as $checkpoint) {
    $isHere = $checkpoint['branch'] === $activeBranchId;
    $isFork = $forkCheckpointId !== '' && $checkpoint['id'] === $forkCheckpointId;
    if ($isHere || $isFork) {
        $checkpointMarkers[(int)$checkpoint['at']][] = ['cp' => $checkpoint, 'actions' => $isHere];
    }
}
?>
<div class="chat-row">
<div class="chat-col">
<?php if ($branchNotice !== null): ?>
<p class="branch-notice" role="status"><?= h($branchNotice) ?></p>
<?php endif; ?>
<div id="branch-bar">
<span class="bb-label">Branches</span>
<?php foreach ($state['branches'] as $branchKey => $branchLine): ?>
<form method="post" action="" class="bb-form">
<input type="hidden" name="switch_branch" value="<?= h((string)$branchKey) ?>">
<button type="submit" class="bb-chip<?= $branchKey === $activeBranchId ? ' active' : '' ?>"<?= $branchKey === $activeBranchId ? ' aria-current="true"' : '' ?>><?= h((string)$branchLine['name']) ?><span class="sub">· <?= h(CONTEXT_STRATEGIES[$branchLine['strategy']]) ?> · <?= count($branchLine['messages']) ?> msgs</span></button>
</form>
<?php endforeach; ?>
<form method="post" action="" class="bb-new"><button type="submit" name="create_checkpoint" value="1">◆ New checkpoint</button></form>
</div>
<div id="chat">
<?php foreach ($checkpointMarkers[0] ?? [] as $marker): ?>
<?= checkpoint_html($marker['cp'], $marker['actions']) ?>
<?php endforeach; ?>
<?php if ($history === []): ?>
<p class="empty"><em>No messages yet. The conversation is stored on the server and kept across reloads.</em></p>
<?php else: ?>
<?php foreach ($history as $msgIndex => $message): ?>
<?php if (!is_array($message)) { continue; } ?>
<div class="msg <?= ($message['role'] ?? '') === 'user' ? 'user' : 'ai' ?>">
<strong><?= ($message['role'] ?? '') === 'user' ? 'You' : 'AI' ?>:</strong>
<?php $thinking = ($message['role'] ?? '') === 'assistant' ? (string)($message['reasoning'] ?? '') : ''; ?>
<?php
$toolActivity = [];
if (($message['role'] ?? '') !== 'user') {
    $storedActivity = $message['tool_activity'] ?? null;
    if (is_array($storedActivity)) {
        foreach ($storedActivity as $call) {
            if (is_array($call) && isset($call['name'])) {
                $toolActivity[] = $call;
            }
        }
    }
    if ($toolActivity === [] && is_array($message['tools_used'] ?? null)) {
        foreach ($message['tools_used'] as $usedName) {
            $toolActivity[] = ['name' => (string)$usedName];
        }
    }
}
?>
<?php if ($thinking !== ''): ?>
<?php $thinkingTokens = $message['reasoning_tokens'] ?? null; ?>
<details class="think" open>
<summary>Thinking<?= $thinkingTokens === null ? '' : ' (' . (int)$thinkingTokens . ' tokens)' ?></summary>
<div class="text"><?= h($thinking) ?></div>
</details>
<?php endif; ?>
<?php if ($toolActivity !== []): ?>
<div class="tool-use">
<strong>Tool<?= count($toolActivity) > 1 ? 's' : '' ?>:</strong>
<?php foreach ($toolActivity as $call): ?>
<?php $callName = (string)($call['name'] ?? ''); ?>
<?php $callArgs = is_array($call['arguments'] ?? null) ? $call['arguments'] : []; ?>
<div class="tool-call<?= (($call['ok'] ?? true) === false) ? ' error' : '' ?>"><span class="tool-name"><?= h($callName) ?></span><?php
$argsJson = $callArgs === [] ? '' : json_encode($callArgs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (is_string($argsJson) && $argsJson !== '' && $argsJson !== '{}') {
    echo '<span class="tool-args">' . h($argsJson) . '</span>';
}
?></div>
<?php endforeach; ?>
</div>
<?php endif; ?>
<div class="text"><?= h((string)($message['content'] ?? '')) ?></div>
<?php if (($message['role'] ?? '') === 'assistant' && ($message['content'] ?? '') === ''): ?>
<p class="empty"><em>The model returned an empty answer (a stop sequence or the max tokens limit ended it early).</em></p>
<?php endif; ?>
</div>
<?php foreach ($checkpointMarkers[$msgIndex + 1] ?? [] as $marker): ?>
<?= checkpoint_html($marker['cp'], $marker['actions']) ?>
<?php endforeach; ?>
<?php endforeach; ?>
<?php endif; ?>
</div>
</div>
<div class="right">
<div class="side">
<aside id="stats">
<h2>Request stats</h2>
<?php if ($stats === null): ?>
<p class="empty"><em>Send a message to see token usage and response time.</em></p>
<?php else: ?>
<dl>
<dt>Engine</dt><dd><?= h((string)($stats['engine'] ?? '')) ?></dd>
<dt>Branch</dt><dd><?= h((string)$activeBranch['name']) ?> · <?= h(CONTEXT_STRATEGIES[$strategy]) ?></dd>
<?php $statStrategy = (string)($stats['strategy'] ?? 'Summary'); ?>
<dt>Context</dt><dd><?= h($statStrategy) ?><?= isset($stats['window']) ? ' · ' . (int)$stats['window'] . ' msgs' : '' ?></dd>
<dt>Request tokens</dt><dd><?= ($stats['prompt_tokens'] ?? null) === null ? 'n/a' : (int)$stats['prompt_tokens'] ?></dd>
<dt>Answer tokens</dt><dd><?= ($stats['completion_tokens'] ?? null) === null ? 'n/a' : (int)$stats['completion_tokens'] ?></dd>
<dt>Total tokens</dt><dd><?= ($stats['total_tokens'] ?? null) === null ? 'n/a' : (int)$stats['total_tokens'] ?></dd>
<dt>Context messages</dt><dd><?= ($stats['context_messages'] ?? null) === null ? 'n/a' : (int)$stats['context_messages'] ?></dd>
<?php if ($statStrategy === 'Sticky facts'): ?>
<dt>Sticky facts</dt><dd><?= (int)($stats['facts_count'] ?? 0) ?> keys</dd>
<?php elseif ($statStrategy === 'Summary'): ?>
<dt>Summary</dt><dd><?= empty($stats['summary_chars']) ? 'none' : (int)$stats['summary_chars'] . ' chars' ?></dd>
<?php endif; ?>
<?php if (($stats['summary_seconds'] ?? 0) > 0): ?>
<dt>Context update</dt><dd><?= number_format((float)$stats['summary_seconds'], 2) ?> s</dd>
<?php endif; ?>
<dt>Response time</dt><dd><?= number_format((float)($stats['seconds'] ?? 0), 2) ?> s</dd>
</dl>
<?php endif; ?>
</aside>
<aside id="session-stats">
<h2>Session stats</h2>
<?php if (($sessionStats['turns'] ?? 0) === 0): ?>
<p class="empty"><em>No counted requests yet. Totals begin with your next request; Reset stats clears them.</em></p>
<?php else: ?>
<dl>
<dt>Turns</dt><dd><?= (int)$sessionStats['turns'] ?></dd>
<dt>Request tokens</dt><dd><?= (int)$sessionStats['prompt_tokens'] ?></dd>
<dt>Answer tokens</dt><dd><?= (int)$sessionStats['completion_tokens'] ?></dd>
<dt>Total tokens</dt><dd><?= (int)$sessionStats['total_tokens'] ?></dd>
<dt>Tool calls</dt><dd><?= (int)$sessionStats['tool_calls'] ?></dd>
<dt>Context updates</dt><dd><?= (int)$sessionStats['summary_updates'] ?></dd>
<dt>Answer time</dt><dd><?= number_format((float)$sessionStats['seconds'], 2) ?> s</dd>
<dt>Context time</dt><dd><?= number_format((float)$sessionStats['summary_seconds'], 2) ?> s</dd>
<dt>Total time</dt><dd><?= number_format((float)$sessionStats['seconds'] + (float)$sessionStats['summary_seconds'], 2) ?> s</dd>
<?php if (!empty($sessionStats['since'])): ?>
<dt>Since</dt><dd><?= h(gmdate('Y-m-d H:i', (int)$sessionStats['since'])) ?> UTC</dd>
<?php endif; ?>
<?php if (!empty($sessionStats['updated_at'])): ?>
<dt>Updated</dt><dd><?= h(gmdate('Y-m-d H:i', (int)$sessionStats['updated_at'])) ?> UTC</dd>
<?php endif; ?>
</dl>
<?php endif; ?>
<form method="post" action="">
<input type="hidden" name="reset_stats" value="1">
<button type="submit" class="reset">Reset stats</button>
</form>
</aside>
</div>
<aside id="context-panel">
<h2>Context</h2>
<form method="post" action="" class="context-form">
<input type="hidden" name="save_context" value="1">
<label>Strategy
<select name="context_strategy" id="context-strategy">
<?php foreach (CONTEXT_STRATEGIES as $id => $label): ?>
<option value="<?= h($id) ?>"<?= $strategyInput === $id ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select>
</label>
<label>Recent messages
<input type="number" name="context_messages" min="<?= MIN_CONTEXT_MESSAGES ?>" max="<?= MAX_CONTEXT_MESSAGES ?>" step="1" value="<?= h($windowInput) ?>" required>
</label>
<button type="submit" class="apply">Apply</button>
</form>
<?php if ($contextError !== null): ?>
<p class="error" role="alert"><?= h($contextError) ?></p>
<?php endif; ?>
<?php if ($contextNotice !== null): ?>
<p class="applied" role="status"><?= h($contextNotice) ?></p>
<?php endif; ?>
<p class="active-context">Active: <strong><?= h(CONTEXT_STRATEGIES[$strategy]) ?></strong> · last <?= (int)$windowSize ?> messages</p>
<p id="strategy-hint" class="hint"></p>
</aside>
</div>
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
var side = document.querySelector('.side');
var col = document.querySelector('.chat-col');
var branchBar = document.getElementById('branch-bar');
var syncChatHeight = function () {
  if (!c || !side || !col) { return; }
  // Match the chat to the combined height of both stats panels, but only while
  // the sidebar is beside the chat (on narrow screens it wraps below).
  var sideBySide = side.offsetTop === col.offsetTop;
  var extra = branchBar ? branchBar.offsetHeight + 8 : 0;
  c.style.height = sideBySide ? Math.max(240, side.offsetHeight - extra) + 'px' : '';
};
syncChatHeight();
if (c) { c.scrollTop = c.scrollHeight; }
window.addEventListener('resize', function () {
  syncChatHeight();
  if (c) { c.scrollTop = c.scrollHeight; }
});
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
var strategySelect = document.getElementById('context-strategy');
var strategyHint = document.getElementById('strategy-hint');
var strategyHints = {
  summary: 'Older messages are folded into a rolling summary; the last N messages are sent verbatim.',
  sliding: 'Only the last N messages are sent; older messages are ignored.',
  facts: 'Older messages are reduced to a key-value facts block; the last N messages are sent verbatim.'
};
var syncStrategyHint = function () {
  if (strategySelect && strategyHint) {
    strategyHint.textContent = strategyHints[strategySelect.value] || '';
  }
};
if (strategySelect) {
  strategySelect.addEventListener('change', syncStrategyHint);
  syncStrategyHint();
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

