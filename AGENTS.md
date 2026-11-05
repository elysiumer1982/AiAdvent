# AGENTS.md

## Current state
- Git repository on `master`.
- No automated tests. Verify by uploading and requesting the page on the host (see Deployment).

## Project
- PHP chat app: login, then a chat transcript plus a text box (max 65536 characters, enforced server-side and by `maxlength`); each message is sent to an AI model over REST with the prior conversation, and the answer is appended.
- History: stored in `$_SESSION['messages']` (array of `{role, content}`) and sent as the `messages` array with each request. It survives the redirect after a message but is cleared on any other page load (reload), giving "history until page reload". Capped at `MAX_HISTORY_MESSAGES` = 20 messages.
- Success uses POST/redirect/GET: append messages, set `$_SESSION['prg']`, then `303` to `./`; the following GET keeps history and unsets the flag, any later GET clears it. Do not replace this with a direct POST render, or reload would resubmit and duplicate messages.
- Optional request fields, sent only when filled: **Max tokens** (integer 1-32768), **Stop sequences** (comma-separated; at most 4, each at most 64 chars), and **Reasoning effort** (dropdown: Default, Low, Medium, High).
- Temperature: shown for GLM and DeepSeek engines only (`ENGINES[...]['temperature_max']`; MiMo reports support too, but the UI intentionally excludes it). The input is `type="text" inputmode="decimal"` so any float works regardless of locale; `parse_temperature($raw, $max)` normalizes `,` to `.` and accepts an empty value (provider default) or a number 0-$max. Each `<option>` carries `data-temperature="1|0"` and `data-temperature-max`; the server sets `hidden` on `#temperature-label`, and JS syncs visibility, stores the max in `data-max`, and clamps an out-of-range value on dropdown change (CSS uses `[hidden]{display:none !important}`). The value is remembered in `$_SESSION['temperature']` across the PRG redirect and sent as `temperature` (float) only when set.
  - Both GLM and DeepSeek allow **0-2** (at the user's request, GLM included). Caveat: Z.AI documents GLM's range as 0.0-1.0; values ≥1.7 ramble to `finish_reason: length` and 1.9-2.0 often return empty content (all tokens in reasoning), so high GLM values are allowed but can produce poor output.
- Request stats: `ask_ai()` returns `{content, reasoning, usage, duration}`; `reasoning` is `message.reasoning_content` (falling back to `message.reasoning`) and `usage` is the API's OpenAI-compatible token object; `duration` is measured with `microtime(true)` around the cURL call. Each success stores `$_SESSION['stats']` (engine label, `prompt_tokens`, `completion_tokens`, `total_tokens`, seconds), shown in the `#stats` panel beside `#chat`. Stats survive the PRG redirect and are cleared with the history on reload. Tokens are `n/a` if the provider omits `usage`.
- Thinking: assistant messages also store `reasoning` and `reasoning_tokens` (`usage.completion_tokens_details.reasoning_tokens`). They render as an open `<details class="think">` labelled "Thinking (N tokens)" above the answer. Reasoning is display-only and must never be sent back: `ask_ai()` maps history to `{role, content}` only.
- AI engine selector: `ENGINES` in `index.php` maps three ids to `{label, url, model}`. Selection is stored in `$_SESSION['engine']` (survives the redirect), defaults to `config.php` → `default_engine`, and an unknown id is rejected with "Unknown AI engine." All engines get the same `messages` history.
  - `glm-5.3-flash` → GLM-5.3-Flash, OpenCode Go (`$60`/month included limit).
  - `deepseek-v4.1-flash` → DeepSeek V4.1 Flash, OpenCode Go (`$100`/month included limit).
  - `mimo-v2.6-flash` → MiMo V2.6 Flash, OpenCode Go (`$60`/month included limit).
  - All three use `https://opencode.ai/inference/go/openai/v1/chat/completions` (OpenAI-compatible) and are included in the Go subscription (verified answering from the host with history).
  - MiMo V2.6 Flash limits (from the Go models endpoint metadata): context 1,048,576 tokens, output 131,072 tokens. It is slow for long answers: a 6,000-token completion took ~218 s. The 300 s cURL timeout (plus `set_time_limit(timeout + 30)`) covers that; there is no ~90 s host cutoff (an earlier test that died at 93 s was client TLS flakiness, not the server). Pass `max_tokens` to cap generation time.
- Provider caveats verified from this host (Russia):
  - **Zen free models** (`flint-40b-free`, `glm-5.3-flash-free`, `nemotron-*`, etc.) are rejected for non-OpenCode clients with HTTP 429 `FreeUsageLimitError`. Docs: "Free-tier chat models require OpenCode; use paid models or Go from other clients." The bundled OpenCode CLI can use them, the web app cannot.
  - `jev-1.13-free` is **not a chat model**: it is a TypeSafe "System One" endpoint (`/inference/systemone/v1/systemone`) that takes `state` + typed `questions` and returns values/probabilities, not `choices[].message.content`. Do not add it to a chat UI.
  - Go `beam-free` returns HTTP 403 "This model is not available in your country" (Beam Free is region-limited); Go `iceman-contributor-free` and `muse-spark-*-contributor` are blocked until "allow paid endpoints that train on request data" is enabled in the OpenCode privacy settings.
  - The app surfaces the provider text in the error paragraph; these are provider/environment limits, not app bugs.
- Single file `index.php` (PHP 8.2, cURL, JSON, sessions). No framework, no Composer.
- UI: inline `<style>` in `index.php` uses OpenCode's dark palette (bg `hsl(0,9%,7%)`, text `hsl(0,4%,71%)`, accent `hsl(62,100%,90%)`) and a monospace font. The transcript `#chat` is the same 1214x382 box as the textarea, with `overflow-y:auto`; inline JS scrolls it to the bottom after load. `.chat-row` is a wrapping flex row (max 1480px): chat takes up to 1214px and the 250px `#stats` panel sits to its right when the window allows, otherwise it wraps below. The Send button is disabled and relabelled "Waiting…" on submit (prevents double-posting) and restored on `pageshow`; `#send-status` shows "Waiting for <engine>… Ns" with a live counter, then clears.
- Auth: session-based login form in `index.php`. Login/password are in `config.php` under `auth` (values not recorded here). Logout is `?logout=1`.
- Live at https://co542363.tw1.ru/ai/ (`public_html/ai/` on the host).
- AI providers: OpenCode Go (https://opencode.ai/docs/go) only; all engines are OpenAI-compatible chat completions.
  - Go URL: `https://opencode.ai/inference/go/openai/v1/chat/completions` (IDs at https://opencode.ai/inference/go/v1/models)
  - Zen URL (not used by the app; free models blocked for non-app clients): `https://opencode.ai/inference/openai/v1/chat/completions` (IDs at https://opencode.ai/zen/v1/models)
  - `ask_ai()` sends `Authorization: Bearer <key>`, a custom `User-Agent`, and `x-opencode-session` (required; without it Go returns HTTP 400 `MissingSessionID`).
  - Request body: `{model, messages}` where `messages` is the full session conversation, plus optional `stop` (array), `max_tokens` (int), `reasoning: {effort: "low"|"medium"|"high"}`, and `temperature` (float 0-2, DeepSeek only). Verified against Go (`reasoning_effort` also works, but the app uses the nested form).
  - The API can return `message.content: null` (stop sequence removed the whole answer, or the token limit was hit). The app treats that as an empty answer and shows a note; do not treat it as an API error.
- Settings: `config.php` returns `key`, `default_engine`, `timeout`, `auth` (no per-app `url`/`model`; those live in `ENGINES`). `timeout` is the cURL timeout in seconds (currently 300; long MiMo answers can take 3-4 minutes). The app calls `set_time_limit(timeout + 30)` before the request. If cURL fails, the error shows the cURL errno and message; a timeout gets a dedicated hint about raising `timeout` or lowering Max tokens. It is git-ignored and must be uploaded to the host separately. `config.example.php` is the committed template. The app shows "not configured" if AI values are missing; a login always fails if `auth` is missing.
- `config.php` has no output, so requesting it directly returns an empty page. Keep it free of closing `?>` and stray whitespace.

## Deployment (FTP)
- FTP user: `co542363_ely`. Credentials in `ftp.env` (git-ignored): `FTP_USER`, `FTP_PASSWORD`. Never print, copy into tracked files, or commit them.
- FTP host: `co542363.tw1.ru` (plain FTP, port 21; login verified).
- Remote layout: home = FTP root; `public_html/` is the web root (`index.htm` was deleted on request; `ai/` holds the app); `cgi-bin/` is empty.
- `public_html/index.php` (server-only, not in repo) is a one-line redirect to `/ai/`. Without it the site root returns 403 because directory listing is disabled.
- Host runtime: PHP 8.2.35 with cURL, OpenSSL, and JSON. Document root `/home/c/co542363/public_html`.
- `.py` files in the web root return 403. Do not deploy Python here.
- Deploy: upload `index.php` and `config.php` to `public_html/ai/` (overwrite). Do not upload `ftp.env`, `config.example.php`, or git files.
- Verify: `GET https://co542363.tw1.ru/ai/` shows the login form; after a POST `login`, a POST with `text` returns an `<h2>Answer</h2>` block. Test with a cookie session (`Invoke-WebRequest -SessionVariable`).
- Caveat (verified 2026-11): HTTPS from this machine intermittently resets at the TLS handshake for scripted clients (`curl`, Python/OpenSSL, PowerShell) while the in-app Chromium browser loads the same page fine (0.8-7s), HTTP works, and an external fetch (`r.jina.ai`) succeeds. Treat isolated `Recv failure: Connection was reset` / WinError 10054 as a host/network throttle, not an app outage; verify with the browser before rolling back code.
