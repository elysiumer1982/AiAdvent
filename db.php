<?php
declare(strict_types=1);

// Shared MySQL connection. index.php, weather.php and the sampler endpoints all
// use this one definition so they see the same settings and one PDO per request.
// Pass $fresh = true to replace a connection that a long-running request has
// outlived (the host closes idle connections, giving "MySQL server has gone away").
function db_connect(array $cfg, bool $fresh = false): PDO
{
    static $pdo = null;
    if (!$fresh && $pdo instanceof PDO) {
        return $pdo;
    }
    $db = is_array($cfg['db'] ?? null) ? $cfg['db'] : [];
    if (empty($db['name']) || empty($db['user'])) {
        throw new RuntimeException('MySQL is not configured: add the "db" section to config.php.');
    }
    $dsn = 'mysql:host=' . (string)($db['host'] ?? 'localhost')
        . ';port=' . (int)($db['port'] ?? 3306)
        . ';dbname=' . (string)$db['name']
        . ';charset=utf8mb4';
    $pdo = new PDO($dsn, (string)$db['user'], (string)($db['pass'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}
