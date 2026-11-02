<?php
// Copy to config.php and fill in. config.php is git-ignored.
return [
    'url' => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
    'key' => 'YOUR_OPENCODE_GO_API_KEY',
    'model' => 'glm-5.3-flash',
    'timeout' => 60,
    // Login for the web page.
    'auth' => ['user' => 'admin', 'pass' => 'CHANGE_ME'],
];
