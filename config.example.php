<?php
// Copy to config.php and fill in. config.php is git-ignored.
return [
    'key' => 'YOUR_OPENCODE_GO_API_KEY',
    'default_engine' => 'glm-5.3-flash',
    'timeout' => 300,
    // MySQL database on the same host as the app.
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'YOUR_DATABASE',
        'user' => 'YOUR_DATABASE_USER',
        'pass' => 'YOUR_DATABASE_PASSWORD',
    ],
    // Remote MCP servers (Streamable HTTP). Each chat turn opens a session, lists
    // tools, runs any tool calls, then deletes the session. Set 'enabled' to false
    // to skip a server. GitHub needs a token; empty means the server is skipped.
    // An optional 'tools' list limits which of the server's tools the model sees.
    'mcp' => [
        // Local MCP server: JSON-RPC over stdin/stdout, no URL. 'command' is an
        // argv array (no shell) and 'cwd' is the working directory. mcp-log-server.js
        // is a dependency-free, read-only streaming reader for large logs: byte
        // ranges, head/tail windows and bounded grep. Its last argument is the only
        // directory it may read, and it refuses whole reads over 1 MiB.
        // 'filesystem' => [
        //     'label' => 'Local logs (read-only)',
        //     'command' => [
        //         'C:\\Program Files\\nodejs\\node.exe',
        //         __DIR__ . '/mcp-log-server.js',
        //         'E:\\downloads\\logs',
        //     ],
        //     'cwd' => __DIR__,
        //     'enabled' => false,
        //     'tools' => [
        //         'list_directory',
        //         'get_file_info',
        //         'read_text_file',
        //         'read_range',
        //         'head_lines',
        //         'tail_lines',
        //         'grep',
        //         'count_matches',
        //         'list_allowed_directories',
        //     ],
        // ],
        // Grafana Loki downloader: when a Loki query hits the line limit, the
        // server splits the time range and queries both halves until every
        // chunk is below the limit, then writes NDJSON plus a manifest. Grafana
        // is behind Dex SSO; put a service-account token in .local/grafana-token
        // (GRAFANA_TOKEN_FILE) or a browser Cookie header in GRAFANA_COOKIE_FILE.
        // 'grafana' => [
        //     'label' => 'Grafana Loki logs',
        //     'command' => [
        //         'C:\\Program Files\\nodejs\\node.exe',
        //         __DIR__ . '/mcp-grafana-logs.js',
        //     ],
        //     'cwd' => __DIR__,
        //     'env' => [
        //         'GRAFANA_URL' => 'https://grafana-os1c-polaris-prod-01.apps.lmru.tech',
        //         'GRAFANA_DATASOURCE_UID' => 'chlog-loki',
        //         'GRAFANA_ORG_ID' => '1',
        //         'GRAFANA_LOG_ROOT' => 'E:\\downloads\\logs',
        //         'GRAFANA_TOKEN_FILE' => __DIR__ . '/.local/grafana-token',
        //         'GRAFANA_COOKIE_FILE' => __DIR__ . '/.local/grafana-cookie',
        //     ],
        //     'enabled' => false,
        //     'timeout' => 900,
        //     'tools' => ['download_logs', 'query_logs', 'check_access'],
        // ],
        // Free, no key, no account, read-only, global: NWS inside the US and
        // Open-Meteo elsewhere. Rate limited to 30 tool calls a minute.
        'weather' => [
            'label' => "Weather (Weather That Doesn't Suck)",
            'url' => 'https://weatherthatdoesntsuck.com/api/mcp',
            'enabled' => true,
            'tools' => [
                'get_weather',
                'get_forecast',
                'find_best_weather_window',
                'clothing_recommendation',
            ],
        ],
        // Optional paid OpenWeather bot-forum server, off by default. It sells
        // data per call: sign_up returns a data key, which belongs in 'token'.
        'openweather' => [
            'label' => 'Weather (OpenWeather)',
            'url' => 'https://mcp.openweathermap.org/mcp',
            'enabled' => false,
        ],
        'github' => [
            'label' => 'GitHub',
            'url' => 'https://api.githubcopilot.com/mcp/',
            'enabled' => true,
            'token' => '',
        ],
        'tldraw' => [
            'label' => 'tldraw',
            'url' => 'https://tldraw-mcp-app.tldraw.workers.dev/mcp',
            'enabled' => true,
        ],
        // Self-hosted mock server: a WireMock-compatible subset implemented in
        // PHP because this host cannot run the Java WireMock process. Stubs are
        // served from <app>/mock; the admin API and this MCP endpoint share the
        // token. Generate a long random value, for example with bin2hex(random_bytes(16)).
        'wiremock' => [
            'label' => 'WireMock (self-hosted mock)',
            'url' => 'https://YOUR_HOST/YOUR_APP/wiremock-mcp.php',
            'enabled' => false,
            'token' => 'CHANGE_ME_MOCK_TOKEN',
            'tools' => [
                'get_mock_info',
                'list_mappings',
                'get_mapping',
                'create_mapping',
                'update_mapping',
                'delete_mapping',
                'reset_mappings',
                'list_requests',
                'reset_requests',
                'match_request',
            ],
        ],
    ],
    // Optional: point the WireMock MCP tools at a real Java WireMock server
    // instead of the PHP mock store. The host cannot run Java, so leave this
    // block out there and use the local backend. When remote_url is set, every
    // tool proxies to that server's /__admin API and the PHP mock is bypassed.
    // 'wiremock' => [
    //     'remote_url' => 'http://127.0.0.1:8089',
    //     // Optional bearer token if the remote admin API is protected.
    //     'remote_token' => '',
    //     // Optional extra admin headers, for example a reverse-proxy auth header.
    //     'remote_headers' => ['X-Admin-Token' => 'CHANGE_ME'],
    //     // Optional public base for call_url when the server is reached by another
    //     // hostname (for example https://mock.example.com). Defaults to remote_url.
    //     'base_url' => '',
    // ],
    // Hourly weather sampling. The sampler calls the weather MCP tool above once
    // per hour, stores every attempt in MySQL, and stops itself when the job ends.
    // sampler_token protects weather-sampler.php; use a long random value.
    // graph_url is optional: leave it empty to derive the URL from the request.
    'weather' => [
        'sampler_token' => 'CHANGE_ME_WEATHER_SAMPLER_TOKEN',
        'location' => 'Margao',
        'units' => 'metric',
        'duration_hours' => 48,
        'timezone' => 'Asia/Kolkata',
        'graph_url' => '',
        // Run a due sample on normal page loads as a fallback when no host cron
        // is available. Set to false when an external scheduler calls the endpoint.
        'opportunistic' => true,
    ],
    // RAG indexing for a CSV export. The data file lives under the app's data/
    // folder, which has an .htaccess that denies direct HTTP access.
    // rag-index.php and rag-report.php require rag.token. The embedding endpoint
    // is OpenAI-compatible; text-embedding-3-small is 1536 dimensions.
    'rag' => [
        'token' => 'CHANGE_ME_RAG_TOKEN',
        'data_path' => __DIR__ . '/data/Explore-logs-2026-12-02_12_56_53.json',
        'embedding_url' => 'https://opencode.ai/inference/go/openai/v1/embeddings',
        // Must be a model the host's gateway can reach. text-embedding-3-small
        // works locally but can fail from some hosts with
        // "Upstream request failed: Endpoint is unavailable." gemini-embedding-2
        // and qwen3-embedding-8b both work and honour the dimensions option.
        'embedding_model' => 'gemini-embedding-2',
        // Dimensions returned by the model (Matryoshka truncation). 1536 keeps
        // the schema identical to OpenAI's small model while halving storage.
        'embedding_dim' => 1536,
        // Inputs per request. Gemini's embedding endpoint rejects more than 100.
        'batch_size' => 64,
        // Size strategy: fixed character windows with overlap.
        'size_chars' => 1024,
        'overlap_chars' => 128,
        // Structure strategy: one chunk per CSV event; split longer events at
        // whitespace and repeat the metadata header.
        'structure_max_chars' => 6000,
        // Chat retrieval: embed the question, retrieve a wider candidate set,
        // then run a second-stage heuristic reranker. mode=hybrid merges vector
        // and MySQL full-text candidates; mode=rewrite adds an LLM query rewrite.
        // The 10-question benchmark favored the size index with hybrid search:
        // 10/10 marker hits, 15 junk chunks and 44k context chars.
        'retrieval_enabled' => true,
        'retrieval_strategy' => 'size',
        'retrieval_k' => 5,
        'retrieval_candidates' => 20,
        'retrieval_mode' => 'hybrid',
        'retrieval_min_score' => 0.45,
        'retrieval_min_vector_score' => 0.35,
        'retrieval_strong_score' => 0.62,
        'retrieval_rrf_k' => 60,
        'retrieval_vector_weight' => 0.55,
        'retrieval_coverage_weight' => 0.25,
        'retrieval_lexical_weight' => 0.10,
        'retrieval_exact_weight' => 0.10,
        'retrieval_lexical_limit' => 20,
        'retrieval_rewrite' => false,
        'retrieval_rewrite_url' => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
        'retrieval_rewrite_model' => 'glm-5.3-flash',
        'retrieval_rewrite_timeout' => 30,
        'retrieval_chunk_chars' => 1200,
        'retrieval_max_chars' => 4500,
        'retrieval_timeout' => 45,
        // Grounded answers: the model must return answer + sources + verbatim
        // quotes. If the best retrieval score is below the threshold, the
        // assistant says "I don't know" and asks for a clarification instead of
        // calling the answer model.
        'retrieval_answer_url' => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
        'retrieval_answer_model' => 'glm-5.3-flash',
        'retrieval_answer_temperature' => 0.0,
        'retrieval_answer_max_tokens' => 1200,
        'retrieval_answer_timeout' => 120,
        'retrieval_answer_threshold' => 0.45,
        'retrieval_answer_min_support' => 0.55,
        'retrieval_answer_max_sources' => 4,
        'retrieval_answer_max_quotes' => 4,
        'retrieval_answer_repair_quotes' => true,
    ],
    // Optional local OpenAI-compatible server (llama.cpp, LM Studio, Ollama).
    // Models appear in the engine selector as local_<model>.
    'local_llm' => [
        'url' => 'http://127.0.0.1:8081/v1/chat/completions',
        'key' => 'local',
        'models' => [
            'dolphin-2.9.1-llama3-8b' => 'Dolphin 2.9.1 Llama 3 8B',
        ],
    ],
    // Optional OpenAI-compatible gateway. Models listed here appear in the
    // engine selector as Lemana_<model>. The gateway key is sent per engine.
    'gpustack' => [
        'url' => 'https://gpustack.example.com/v1-openai/chat/completions',
        'key' => 'CHANGE_ME_GPUSTACK_KEY',
        'models' => [
            'default-chat' => 'Default Chat',
            'deepseek-v4-flash' => 'DeepSeek V4 Flash',
        ],
    ],
    // Accounts created on first login. Passwords are hashed before they are stored.
    'users' => [
        'user1' => 'CHANGE_ME_1',
        'user2' => 'CHANGE_ME_2',
    ],
];
