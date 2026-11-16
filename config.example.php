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
    // Accounts created on first login. Passwords are hashed before they are stored.
    'users' => [
        'user1' => 'CHANGE_ME_1',
        'user2' => 'CHANGE_ME_2',
    ],
];
