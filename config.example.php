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
    // Accounts created on first login. Passwords are hashed before they are stored.
    'users' => [
        'user1' => 'CHANGE_ME_1',
        'user2' => 'CHANGE_ME_2',
    ],
];
