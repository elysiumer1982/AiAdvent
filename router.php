<?php
declare(strict_types=1);

// Router for PHP's built-in development server. It keeps the runtime directory
// and dotfiles out of the HTTP surface while letting the normal app files load.
$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

if ($path === '/.local' || str_starts_with($path, '/.local/') || str_starts_with($path, '/.')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden\n";
    return true;
}

return false;
