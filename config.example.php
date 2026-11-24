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
    'mcp' => [
        'weather' => [
            'label' => 'Weather (OpenWeather)',
            'url' => 'https://mcp.openweathermap.org/mcp',
            'enabled' => true,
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
    ],
    // Accounts created on first login. Passwords are hashed before they are stored.
    'users' => [
        'user1' => 'CHANGE_ME_1',
        'user2' => 'CHANGE_ME_2',
    ],
];
