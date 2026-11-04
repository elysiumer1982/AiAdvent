# AGENTS.md

## Current state
- Git repository on `master`.
- No automated tests. Verify by uploading and requesting the page on the host (see Deployment).

## Project
- PHP web app: login, then a text box (max 65536 characters, enforced server-side and by `maxlength`); the text is sent to an AI model over REST and the answer is shown.
- Optional request fields, sent only when filled: **Max tokens** (integer 1-32768), **Stop sequences** (comma-separated; at most 4, each at most 64 chars), and **Reasoning effort** (dropdown: Default, Low, Medium, High).
- Single file `index.php` (PHP 8.2, cURL, JSON, sessions). No framework, no Composer.
- Auth: session-based login form in `index.php`. Login/password are in `config.php` under `auth` (values not recorded here). Logout is `?logout=1`.
- Live at https://co542363.tw1.ru/ai/ (`public_html/ai/` on the host).
- AI provider: OpenCode Go (https://opencode.ai/docs/go), OpenAI-compatible chat completions.
  - URL: `https://opencode.ai/inference/go/openai/v1/chat/completions`
  - Model: `glm-5.3-flash` (IDs at https://opencode.ai/inference/go/v1/models)
  - `ask_ai()` sends `Authorization: Bearer <key>`, a custom `User-Agent`, and `x-opencode-session` (required; without it Go returns HTTP 400 `MissingSessionID`).
  - Request body: `{model, messages}` plus optional `stop` (array), `max_tokens` (int), and `reasoning: {effort: "low"|"medium"|"high"}`. Verified against Go (`reasoning_effort` also works, but the app uses the nested form).
  - The API can return `message.content: null` (stop sequence removed the whole answer, or the token limit was hit). The app treats that as an empty answer and shows a note; do not treat it as an API error.
- Settings: `config.php` returns `url`, `key`, `model`, `timeout`, `auth`. It is git-ignored and must be uploaded to the host separately. `config.example.php` is the committed template. The app shows "not configured" if AI values are missing; a login always fails if `auth` is missing.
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
