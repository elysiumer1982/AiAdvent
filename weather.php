<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mcp.php';

// Hourly weather sampling for one place. A job calls the configured weather MCP
// tool once per hour, stores every attempt in MySQL, and completes itself when
// its end time is reached. The graph is rendered as SVG from those stored rows.
const WEATHER_INTERVAL_MINUTES = 60;
const WEATHER_RETRY_MINUTES = 5;
const WEATHER_LOCK_NAME = 'ai_weather_sampler';
const WEATHER_MAX_RESULT_CHARS = 250000;
const WEATHER_MAX_DURATION_HOURS = 168;

function weather_config(array $cfg): array
{
    $raw = is_array($cfg['weather'] ?? null) ? $cfg['weather'] : [];
    $location = trim((string)($raw['location'] ?? 'Margao'));
    $units = strtolower(trim((string)($raw['units'] ?? 'metric')));
    $timezone = trim((string)($raw['timezone'] ?? 'Asia/Kolkata'));
    return [
        'token' => trim((string)($raw['sampler_token'] ?? '')),
        'location' => $location !== '' ? $location : 'Margao',
        'units' => $units === 'imperial' ? 'imperial' : 'metric',
        'duration_hours' => max(1, min(WEATHER_MAX_DURATION_HOURS, (int)($raw['duration_hours'] ?? 48))),
        'timezone' => $timezone !== '' ? $timezone : 'Asia/Kolkata',
        'graph_url' => trim((string)($raw['graph_url'] ?? '')),
        'opportunistic' => !isset($raw['opportunistic']) || (bool)$raw['opportunistic'],
    ];
}

function weather_init(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS weather_jobs ('
        . 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
        . 'location VARCHAR(120) NOT NULL,'
        . 'units VARCHAR(16) NOT NULL DEFAULT \'metric\','
        . 'status VARCHAR(16) NOT NULL DEFAULT \'active\','
        . 'interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,'
        . 'duration_hours SMALLINT UNSIGNED NOT NULL DEFAULT 48,'
        . 'started_at DATETIME NOT NULL,'
        . 'ends_at DATETIME NOT NULL,'
        . 'next_run_at DATETIME NOT NULL,'
        . 'last_run_at DATETIME NULL,'
        . 'last_error VARCHAR(500) NULL,'
        . 'samples INT UNSIGNED NOT NULL DEFAULT 0,'
        . 'created_at INT UNSIGNED NOT NULL,'
        . 'updated_at INT UNSIGNED NOT NULL,'
        . 'KEY weather_jobs_status (status, next_run_at),'
        . 'KEY weather_jobs_location (location, status)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS weather_samples ('
        . 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
        . 'job_id INT UNSIGNED NOT NULL,'
        . 'sample_hour DATETIME NOT NULL,'
        . 'sampled_at DATETIME NOT NULL,'
        . 'ok TINYINT(1) NOT NULL DEFAULT 0,'
        . 'location VARCHAR(120) NOT NULL,'
        . 'temperature DECIMAL(6,2) NULL,'
        . 'humidity DECIMAL(6,2) NULL,'
        . 'description VARCHAR(190) NULL,'
        . 'sky VARCHAR(190) NULL,'
        . 'source VARCHAR(120) NULL,'
        . 'timezone VARCHAR(64) NULL,'
        . 'place VARCHAR(190) NULL,'
        . 'units VARCHAR(16) NULL,'
        . 'observed_time VARCHAR(40) NULL,'
        . 'summary TEXT NULL,'
        . 'raw MEDIUMTEXT NULL,'
        . 'error VARCHAR(500) NULL,'
        . 'created_at INT UNSIGNED NOT NULL,'
        . 'KEY weather_samples_job (job_id, sample_hour, id),'
        . 'KEY weather_samples_success (job_id, ok, sampled_at),'
        . 'CONSTRAINT weather_samples_job_fk FOREIGN KEY (job_id) REFERENCES weather_jobs(id) ON DELETE CASCADE'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function weather_utc_now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function weather_timezone(string $name): DateTimeZone
{
    try {
        return new DateTimeZone($name);
    } catch (Throwable $e) {
        return new DateTimeZone('UTC');
    }
}

function weather_utc_hour(?string $utc = null): string
{
    $ts = $utc === null ? time() : (int)strtotime($utc . ' UTC');
    return gmdate('Y-m-d H:00:00', $ts);
}

function weather_job_row(PDO $pdo, int $jobId): ?array
{
    if ($jobId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM weather_jobs WHERE id = ? LIMIT 1');
    $stmt->execute([$jobId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function weather_active_job(PDO $pdo, ?string $location = null): ?array
{
    if ($location !== null && $location !== '') {
        $stmt = $pdo->prepare("SELECT * FROM weather_jobs WHERE status = 'active' AND location = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$location]);
    } else {
        $stmt = $pdo->query("SELECT * FROM weather_jobs WHERE status = 'active' ORDER BY id DESC LIMIT 1");
    }
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function weather_latest_job(PDO $pdo): ?array
{
    $stmt = $pdo->query("SELECT * FROM weather_jobs ORDER BY (status = 'active') DESC, id DESC LIMIT 1");
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function weather_start_job(PDO $pdo, array $cfg, array $options = []): array
{
    $conf = weather_config($cfg);
    $location = trim((string)($options['location'] ?? $conf['location']));
    if ($location === '') {
        $location = $conf['location'];
    }
    $units = strtolower(trim((string)($options['units'] ?? $conf['units'])));
    if ($units !== 'imperial') {
        $units = 'metric';
    }
    $duration = isset($options['duration_hours'])
        ? (int)$options['duration_hours']
        : $conf['duration_hours'];
    $duration = max(1, min(WEATHER_MAX_DURATION_HOURS, $duration));

    $existing = weather_active_job($pdo, $location);
    if ($existing !== null) {
        return [
            'ok' => true,
            'existing' => true,
            'job' => weather_public_job($existing, $conf),
            'graph_url' => weather_graph_url($cfg, (int)$existing['id']),
            'message' => 'A sampling job for this place is already active.',
        ];
    }

    $now = weather_utc_now();
    $ends = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + $duration * 3600);
    $stmt = $pdo->prepare(
        'INSERT INTO weather_jobs (location, units, status, interval_minutes, duration_hours, started_at, ends_at, next_run_at, created_at, updated_at)'
        . ' VALUES (?, ?, \'active\', ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $location,
        $units,
        WEATHER_INTERVAL_MINUTES,
        $duration,
        $now,
        $ends,
        $now,
        time(),
        time(),
    ]);
    $jobId = (int)$pdo->lastInsertId();
    $job = weather_job_row($pdo, $jobId);
    return [
        'ok' => true,
        'existing' => false,
        'job' => $job !== null ? weather_public_job($job, $conf) : null,
        'graph_url' => $job !== null ? weather_graph_url($cfg, $jobId) : null,
        'message' => 'Sampling job started; the first sample runs on the next sampler run.',
    ];
}

function weather_stop_job(PDO $pdo, ?int $jobId = null): array
{
    if ($jobId !== null && $jobId > 0) {
        $stmt = $pdo->prepare("UPDATE weather_jobs SET status = 'stopped', updated_at = ? WHERE id = ? AND status = 'active'");
        $stmt->execute([time(), $jobId]);
        return [
            'ok' => true,
            'stopped' => $stmt->rowCount(),
            'job_id' => $jobId,
        ];
    }
    $stmt = $pdo->prepare("UPDATE weather_jobs SET status = 'stopped', updated_at = ? WHERE status = 'active'");
    $stmt->execute([time()]);
    return [
        'ok' => true,
        'stopped' => $stmt->rowCount(),
    ];
}

function weather_public_job(array $job, array $conf): array
{
    $tz = weather_timezone($conf['timezone']);
    $local = static function (?string $utc) use ($tz): ?string {
        if ($utc === null || $utc === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
                ->setTimezone($tz)
                ->format('Y-m-d H:i:s T');
        } catch (Throwable $e) {
            return $utc;
        }
    };
    $units = (string)($job['units'] ?? 'metric');
    return [
        'id' => (int)$job['id'],
        'location' => (string)$job['location'],
        'units' => $units,
        'temperature_unit' => $units === 'imperial' ? '°F' : '°C',
        'status' => (string)$job['status'],
        'interval_minutes' => (int)$job['interval_minutes'],
        'duration_hours' => (int)$job['duration_hours'],
        'started_at' => (string)$job['started_at'],
        'ends_at' => (string)$job['ends_at'],
        'next_run_at' => (string)$job['next_run_at'],
        'last_run_at' => $job['last_run_at'] !== null ? (string)$job['last_run_at'] : null,
        'last_error' => $job['last_error'] !== null ? (string)$job['last_error'] : null,
        'samples' => (int)$job['samples'],
        'started_at_local' => $local((string)$job['started_at']),
        'ends_at_local' => $local((string)$job['ends_at']),
        'next_run_at_local' => $local((string)$job['next_run_at']),
        'last_run_at_local' => $local($job['last_run_at'] !== null ? (string)$job['last_run_at'] : null),
        'timezone' => $conf['timezone'],
    ];
}

function weather_job_summary(PDO $pdo, array $job): array
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS attempts,'
        . ' COALESCE(SUM(ok = 1), 0) AS successes,'
        . ' COALESCE(SUM(ok = 0), 0) AS failures,'
        . ' COUNT(DISTINCT CASE WHEN ok = 1 THEN sample_hour END) AS hours,'
        . ' MIN(CASE WHEN ok = 1 THEN temperature END) AS min_temp,'
        . ' MAX(CASE WHEN ok = 1 THEN temperature END) AS max_temp,'
        . ' AVG(CASE WHEN ok = 1 THEN temperature END) AS avg_temp,'
        . ' AVG(CASE WHEN ok = 1 THEN humidity END) AS avg_humidity,'
        . ' MIN(CASE WHEN ok = 1 THEN sampled_at END) AS first_at,'
        . ' MAX(CASE WHEN ok = 1 THEN sampled_at END) AS last_at'
        . ' FROM weather_samples WHERE job_id = ?'
    );
    $stmt->execute([(int)$job['id']]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        $row = [];
    }

    $latestStmt = $pdo->prepare('SELECT * FROM weather_samples WHERE job_id = ? AND ok = 1 ORDER BY id DESC LIMIT 1');
    $latestStmt->execute([(int)$job['id']]);
    $latest = $latestStmt->fetch();
    $latest = is_array($latest) ? $latest : null;

    $units = (string)($job['units'] ?? 'metric');
    return [
        'attempts' => (int)($row['attempts'] ?? 0),
        'successes' => (int)($row['successes'] ?? 0),
        'failures' => (int)($row['failures'] ?? 0),
        'hours' => (int)($row['hours'] ?? 0),
        'min' => $row['min_temp'] !== null ? (float)$row['min_temp'] : null,
        'max' => $row['max_temp'] !== null ? (float)$row['max_temp'] : null,
        'avg' => $row['avg_temp'] !== null ? round((float)$row['avg_temp'], 1) : null,
        'humidity_avg' => $row['avg_humidity'] !== null ? round((float)$row['avg_humidity']) : null,
        'first_at' => $row['first_at'] !== null ? (string)$row['first_at'] : null,
        'last_at' => $row['last_at'] !== null ? (string)$row['last_at'] : null,
        'latest' => $latest !== null ? [
            'sampled_at' => (string)$latest['sampled_at'],
            'temperature' => $latest['temperature'] !== null ? (float)$latest['temperature'] : null,
            'humidity' => $latest['humidity'] !== null ? (float)$latest['humidity'] : null,
            'description' => $latest['description'] !== null ? (string)$latest['description'] : null,
            'place' => $latest['place'] !== null ? (string)$latest['place'] : null,
        ] : null,
        'temperature_unit' => $units === 'imperial' ? '°F' : '°C',
    ];
}

function weather_status(PDO $pdo, array $cfg, ?int $jobId = null): array
{
    $conf = weather_config($cfg);
    $job = $jobId !== null && $jobId > 0 ? weather_job_row($pdo, $jobId) : weather_latest_job($pdo);
    if ($job === null) {
        return [
            'ok' => true,
            'job' => null,
            'summary' => null,
            'config' => [
                'location' => $conf['location'],
                'duration_hours' => $conf['duration_hours'],
                'timezone' => $conf['timezone'],
                'opportunistic' => $conf['opportunistic'],
            ],
            'message' => 'No sampling job has been started yet.',
        ];
    }
    return [
        'ok' => true,
        'job' => weather_public_job($job, $conf),
        'summary' => weather_job_summary($pdo, $job),
        'graph_url' => weather_graph_url($cfg, (int)$job['id']),
        'config' => [
            'location' => $conf['location'],
            'duration_hours' => $conf['duration_hours'],
            'timezone' => $conf['timezone'],
            'opportunistic' => $conf['opportunistic'],
        ],
    ];
}

// Deletes a stopped or completed job and its samples (foreign key cascade).
// Active jobs must be stopped first so the live sampler cannot be removed by
// a mistyped request.
function weather_delete_job(PDO $pdo, int $jobId): array
{
    if ($jobId <= 0) {
        return ['ok' => false, 'error' => 'job_id is required.'];
    }
    $job = weather_job_row($pdo, $jobId);
    if ($job === null) {
        return ['ok' => false, 'error' => 'Sampling job not found.'];
    }
    if ((string)$job['status'] === 'active') {
        return ['ok' => false, 'error' => 'Stop the job before deleting it.'];
    }
    $stmt = $pdo->prepare('DELETE FROM weather_jobs WHERE id = ?');
    $stmt->execute([$jobId]);
    return ['ok' => true, 'deleted' => $stmt->rowCount(), 'job_id' => $jobId];
}

function weather_lock(PDO $pdo): bool
{
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([WEATHER_LOCK_NAME]);
    return (int)$stmt->fetchColumn() === 1;
}

function weather_unlock(PDO $pdo): void
{
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $stmt->execute([WEATHER_LOCK_NAME]);
}

// Records a connection/configuration failure without inventing a sample row.
function weather_mark_failure(PDO $pdo, array $jobs, string $error, bool $force): void
{
    $now = weather_utc_now();
    $next = $force ? null : gmdate('Y-m-d H:i:s', time() + WEATHER_RETRY_MINUTES * 60);
    $stmt = $pdo->prepare(
        'UPDATE weather_jobs SET last_error = ?, updated_at = ?'
        . ($next !== null ? ', next_run_at = ?' : '')
        . ' WHERE id = ?'
    );
    $error = substr($error, 0, 500);
    foreach ($jobs as $job) {
        $params = [$error, time()];
        if ($next !== null) {
            $params[] = $next;
        }
        $params[] = (int)$job['id'];
        $stmt->execute($params);
    }
}

function weather_parse_tool_result(array $result, array $job): array
{
    $empty = [
        'ok' => false,
        'temperature' => null,
        'humidity' => null,
        'description' => null,
        'sky' => null,
        'source' => null,
        'timezone' => null,
        'place' => null,
        'units' => null,
        'observed_time' => null,
        'summary' => null,
        'raw' => null,
        'error' => 'Unknown weather error.',
    ];
    if (isset($result['error'])) {
        $empty['error'] = (string)$result['error'];
        return $empty;
    }

    $text = (string)($result['text'] ?? $result['content'] ?? '');
    $empty['raw'] = $text;
    $data = json_decode($text, true);
    if (!is_array($data)) {
        $empty['error'] = 'The weather tool did not return valid JSON.';
        return $empty;
    }
    $current = $data['data']['current'] ?? null;
    if (!is_array($current)) {
        $empty['error'] = 'The weather tool returned no current conditions.';
        return $empty;
    }

    $details = is_array($data['details'] ?? null) ? $data['details'] : [];
    $place = is_array($details['place'] ?? null) ? $details['place'] : [];
    $units = is_array($details['units'] ?? null) ? $details['units'] : [];

    $temperature = isset($current['temperature']) && is_numeric($current['temperature'])
        ? (float)$current['temperature']
        : null;
    $humidity = isset($current['humidity']) && is_numeric($current['humidity'])
        ? (float)$current['humidity']
        : null;
    $description = trim((string)($current['description'] ?? $current['sky'] ?? ''));
    $sky = trim((string)($current['sky'] ?? ''));
    $source = trim((string)($current['source'] ?? ''));
    $kind = trim((string)($current['kind'] ?? ''));
    if ($kind !== '') {
        $source = $source !== '' ? $source . ' (' . $kind . ')' : $kind;
    }
    $summary = trim((string)($data['data']['summary'] ?? $data['answer'] ?? ''));
    $timezone = trim((string)($place['timezone'] ?? ''));
    $placeName = trim((string)($place['name'] ?? ''));
    $unit = trim((string)($units['temperature'] ?? ''));
    if ($unit === '') {
        $unit = ((string)($job['units'] ?? 'metric')) === 'imperial' ? '°F' : '°C';
    }

    return [
        'ok' => $temperature !== null,
        'temperature' => $temperature,
        'humidity' => $humidity,
        'description' => $description !== '' ? $description : null,
        'sky' => $sky !== '' ? $sky : null,
        'source' => $source !== '' ? $source : null,
        'timezone' => $timezone !== '' ? $timezone : null,
        'place' => $placeName !== '' ? $placeName : null,
        'units' => $unit,
        'observed_time' => trim((string)($current['time'] ?? '')) ?: null,
        'summary' => $summary !== '' ? $summary : null,
        'raw' => $text,
        'error' => $temperature !== null ? null : 'The weather tool returned no temperature.',
    ];
}

function weather_sample_job(PDO $pdo, array &$session, array $cfg, array $job, bool $force): array
{
    $now = weather_utc_now();
    $slot = weather_utc_hour($now);
    $started = microtime(true);

    $result = [];
    try {
        $result = mcp_call_tool($session, 'get_weather', [
            'location' => (string)$job['location'],
            'units' => (string)$job['units'],
        ], WEATHER_MAX_RESULT_CHARS);
    } catch (Throwable $e) {
        $result = ['error' => 'Weather MCP call failed: ' . $e->getMessage()];
    }

    $parsed = weather_parse_tool_result($result, $job);
    $ok = (bool)$parsed['ok'];
    $error = $ok ? null : (string)$parsed['error'];

    $stmt = $pdo->prepare(
        'INSERT INTO weather_samples (job_id, sample_hour, sampled_at, ok, location, temperature, humidity, description, sky, source, timezone, place, units, observed_time, summary, raw, error, created_at)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        (int)$job['id'],
        $slot,
        $now,
        $ok ? 1 : 0,
        (string)$job['location'],
        $parsed['temperature'],
        $parsed['humidity'],
        $parsed['description'],
        $parsed['sky'],
        $parsed['source'],
        $parsed['timezone'],
        $parsed['place'],
        $parsed['units'],
        $parsed['observed_time'],
        $parsed['summary'],
        $parsed['raw'],
        $error,
        time(),
    ]);

    $next = $ok
        ? gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + WEATHER_INTERVAL_MINUTES * 60)
        : gmdate('Y-m-d H:i:s', time() + WEATHER_RETRY_MINUTES * 60);

    if ($force && !$ok) {
        // A manual sample must not move the hourly schedule; only record the error.
        $stmt = $pdo->prepare('UPDATE weather_jobs SET last_error = ?, last_run_at = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([substr((string)$error, 0, 500), $now, time(), (int)$job['id']]);
    } else {
        $stmt = $pdo->prepare(
            'UPDATE weather_jobs SET last_run_at = ?, next_run_at = ?, last_error = ?, samples = samples + ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([$now, $next, $error, $ok ? 1 : 0, time(), (int)$job['id']]);
    }

    // Stop automatically when the next run would fall past the job's end time.
    $endsStmt = $pdo->prepare('SELECT ends_at FROM weather_jobs WHERE id = ?');
    $endsStmt->execute([(int)$job['id']]);
    $endsAt = (string)$endsStmt->fetchColumn();
    if ($endsAt !== '' && $endsAt <= $next) {
        $stmt = $pdo->prepare("UPDATE weather_jobs SET status = 'completed', updated_at = ? WHERE id = ? AND status = 'active'");
        $stmt->execute([time(), (int)$job['id']]);
    }

    return [
        'ok' => $ok,
        'job_id' => (int)$job['id'],
        'sample_hour' => $slot,
        'sampled_at' => $now,
        'temperature' => $parsed['temperature'],
        'humidity' => $parsed['humidity'],
        'description' => $parsed['description'],
        'error' => $error,
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
    ];
}

// Runs due jobs (or one forced sample). A MySQL advisory lock prevents two web
// requests from sampling the same hour at the same time.
function weather_run_due(PDO $pdo, array $cfg, array $options = []): array
{
    $force = !empty($options['force']);
    $jobId = isset($options['job_id']) ? (int)$options['job_id'] : 0;
    $now = weather_utc_now();

    if (!weather_lock($pdo)) {
        return [
            'ok' => true,
            'busy' => true,
            'due' => 0,
            'results' => [],
            'message' => 'Another sampler run is already in progress.',
        ];
    }

    try {
        $stmt = $pdo->prepare("UPDATE weather_jobs SET status = 'completed', updated_at = ? WHERE status = 'active' AND ends_at <= ?");
        $stmt->execute([time(), $now]);

        if ($jobId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM weather_jobs WHERE id = ? LIMIT 1');
            $stmt->execute([$jobId]);
            $jobs = $stmt->fetchAll();
            $jobs = array_values(array_filter($jobs, static function (array $job) use ($force, $now): bool {
                if ((string)$job['status'] !== 'active') {
                    return false;
                }
                return $force || (string)$job['next_run_at'] <= $now;
            }));
        } elseif ($force) {
            $stmt = $pdo->query("SELECT * FROM weather_jobs WHERE status = 'active' ORDER BY id DESC LIMIT 1");
            $jobs = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                "SELECT * FROM weather_jobs WHERE status = 'active' AND next_run_at <= ? AND ends_at > ? ORDER BY id ASC"
            );
            $stmt->execute([$now, $now]);
            $jobs = $stmt->fetchAll();
        }

        if ($jobs === []) {
            return [
                'ok' => true,
                'busy' => false,
                'due' => 0,
                'results' => [],
                'message' => $force ? 'No active sampling job to sample.' : 'No sampling job is due.',
            ];
        }

        $servers = mcp_config($cfg);
        if (!isset($servers['weather'])) {
            $error = 'The weather MCP server is not enabled in config.php.';
            weather_mark_failure($pdo, $jobs, $error, $force);
            return ['ok' => false, 'busy' => false, 'due' => count($jobs), 'results' => [], 'error' => $error];
        }

        try {
            $session = mcp_open_session($servers['weather']);
        } catch (Throwable $e) {
            $error = 'Weather MCP connection failed: ' . $e->getMessage();
            weather_mark_failure($pdo, $jobs, $error, $force);
            return ['ok' => false, 'busy' => false, 'due' => count($jobs), 'results' => [], 'error' => $error];
        }

        $results = [];
        try {
            foreach ($jobs as $job) {
                $results[] = weather_sample_job($pdo, $session, $cfg, $job, $force);
            }
        } finally {
            mcp_close_session($session);
        }

        return [
            'ok' => true,
            'busy' => false,
            'due' => count($jobs),
            'results' => $results,
        ];
    } finally {
        weather_unlock($pdo);
    }
}

function weather_samples(PDO $pdo, int $jobId, ?int $hours = null): array
{
    $sql = 'SELECT * FROM weather_samples WHERE job_id = ? AND ok = 1';
    $params = [$jobId];
    if ($hours !== null && $hours > 0) {
        $sql .= ' AND sampled_at >= ?';
        $params[] = gmdate('Y-m-d H:i:s', time() - $hours * 3600);
    }
    $sql .= ' ORDER BY sample_hour ASC, id ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // One point per scheduled hour: keep the latest successful attempt.
    $byHour = [];
    foreach ($rows as $row) {
        $byHour[(string)$row['sample_hour']] = $row;
    }
    ksort($byHour);

    $out = [];
    foreach ($byHour as $row) {
        $out[] = [
            'id' => (int)$row['id'],
            'sample_hour' => (string)$row['sample_hour'],
            'sampled_at' => (string)$row['sampled_at'],
            'temperature' => $row['temperature'] !== null ? (float)$row['temperature'] : null,
            'humidity' => $row['humidity'] !== null ? (float)$row['humidity'] : null,
            'description' => $row['description'],
            'sky' => $row['sky'],
            'units' => $row['units'],
            'source' => $row['source'],
            'place' => $row['place'],
            'timezone' => $row['timezone'],
            'observed_time' => $row['observed_time'],
        ];
    }
    return $out;
}

function weather_summary(array $samples, array $job, array $cfg): array
{
    $conf = weather_config($cfg);
    $temps = [];
    $humidity = [];
    foreach ($samples as $sample) {
        if ($sample['temperature'] !== null) {
            $temps[] = (float)$sample['temperature'];
        }
        if ($sample['humidity'] !== null) {
            $humidity[] = (float)$sample['humidity'];
        }
    }
    $latest = $samples === [] ? null : $samples[count($samples) - 1];
    $units = (string)($job['units'] ?? $conf['units']);
    return [
        'count' => count($samples),
        'temperature_unit' => $units === 'imperial' ? '°F' : '°C',
        'min' => $temps !== [] ? min($temps) : null,
        'max' => $temps !== [] ? max($temps) : null,
        'avg' => $temps !== [] ? round(array_sum($temps) / count($temps), 1) : null,
        'latest' => $latest['temperature'] ?? null,
        'latest_at' => $latest['sampled_at'] ?? null,
        'latest_description' => $latest['description'] ?? null,
        'humidity_avg' => $humidity !== [] ? round(array_sum($humidity) / count($humidity)) : null,
        'first_at' => $samples[0]['sampled_at'] ?? null,
        'last_at' => $latest['sampled_at'] ?? null,
        'timezone' => $conf['timezone'],
    ];
}

function weather_graph_token(array $cfg, int $jobId): string
{
    $conf = weather_config($cfg);
    $secret = $conf['token'] !== '' ? $conf['token'] : hash('sha256', (string)($cfg['key'] ?? 'weather-sampler'));
    return substr(hash_hmac('sha256', 'weather-job:' . $jobId, $secret), 0, 40);
}

function weather_graph_url(array $cfg, int $jobId): string
{
    $conf = weather_config($cfg);
    $base = $conf['graph_url'];
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443' ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if ($dir === '.' || $dir === '/') {
            $dir = '';
        }
        $base = $host !== ''
            ? $scheme . '://' . $host . $dir . '/weather-graph.php'
            : 'weather-graph.php';
    }
    $sep = str_contains($base, '?') ? '&' : '?';
    return $base . $sep . 'job=' . $jobId . '&token=' . rawurlencode(weather_graph_token($cfg, $jobId));
}

function weather_svg_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function weather_num(?float $value, int $decimals = 1): string
{
    if ($value === null) {
        return '—';
    }
    $decimals = max(0, $decimals);
    $text = number_format($value, $decimals, '.', '');
    if ($decimals > 0) {
        $text = rtrim(rtrim($text, '0'), '.');
    }
    return $text === '' || $text === '-' ? '0' : $text;
}

function weather_render_svg(array $job, array $samples, array $cfg): string
{
    $conf = weather_config($cfg);
    $width = 1000;
    $height = 430;
    $left = 64;
    $right = 64;
    $top = 74;
    $bottom = 58;
    $plotW = $width - $left - $right;
    $plotH = $height - $top - $bottom;

    $bg = '#0d1017';
    $grid = '#2a3140';
    $text = '#c8cfdb';
    $muted = '#8b95a7';
    $tempColor = '#f5c96b';
    $humColor = '#6cc7ff';
    $font = "ui-monospace, SFMono-Regular, Menlo, Consolas, 'Liberation Mono', monospace";
    $tzName = $conf['timezone'];
    $location = (string)($job['location'] ?? $conf['location']);
    $unit = ((string)($job['units'] ?? $conf['units']) === 'imperial') ? '°F' : '°C';

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . weather_svg_escape($location . ' temperature graph') . '">';
    $svg .= '<title>' . weather_svg_escape($location . ' hourly temperature') . '</title>';
    $svg .= '<rect width="100%" height="100%" fill="' . $bg . '"/>';
    $svg .= '<text x="' . $left . '" y="30" fill="' . $text . '" font-size="20" font-weight="600" font-family="' . $font . '">' . weather_svg_escape($location . ' hourly temperature') . '</text>';

    $points = [];
    $humidityPoints = [];
    foreach ($samples as $sample) {
        $ts = strtotime((string)$sample['sampled_at'] . ' UTC');
        if ($ts === false) {
            continue;
        }
        if ($sample['temperature'] !== null) {
            $points[] = ['ts' => $ts, 'value' => (float)$sample['temperature'], 'sample' => $sample];
        }
        if ($sample['humidity'] !== null) {
            $humidityPoints[] = ['ts' => $ts, 'value' => (float)$sample['humidity'], 'sample' => $sample];
        }
    }

    if ($points === []) {
        $svg .= '<text x="' . ($width / 2) . '" y="' . ($height / 2 - 8) . '" text-anchor="middle" fill="' . $muted . '" font-size="18" font-family="' . $font . '">No samples yet.</text>';
        $svg .= '<text x="' . ($width / 2) . '" y="' . ($height / 2 + 20) . '" text-anchor="middle" fill="' . $muted . '" font-size="13" font-family="' . $font . '">The sampler stores one point per hour; the first point appears on its next run.</text>';
        $svg .= '</svg>';
        return $svg;
    }

    $minTs = min(array_column($points, 'ts'));
    $maxTs = max(array_column($points, 'ts'));
    if ($maxTs <= $minTs) {
        $minTs -= 1800;
        $maxTs += 1800;
    }
    $span = max(1, $maxTs - $minTs);

    $temps = array_column($points, 'value');
    $tempMin = min($temps);
    $tempMax = max($temps);
    $rawRange = max(1.0, $tempMax - $tempMin);
    $step = 1;
    if ($rawRange > 8) {
        $step = 2;
    }
    if ($rawRange > 16) {
        $step = 5;
    }
    if ($rawRange > 40) {
        $step = 10;
    }
    $axisMin = floor(($tempMin - max(0.5, $rawRange * 0.12)) / $step) * $step;
    $axisMax = ceil(($tempMax + max(0.5, $rawRange * 0.12)) / $step) * $step;
    if ($axisMax - $axisMin < $step) {
        $axisMax = $axisMin + $step;
    }

    $xOf = static function (int $ts) use ($left, $plotW, $minTs, $span): float {
        return $left + (($ts - $minTs) / $span) * $plotW;
    };
    $yTemp = static function (float $value) use ($top, $plotH, $axisMin, $axisMax): float {
        return $top + (($axisMax - $value) / max(0.001, $axisMax - $axisMin)) * $plotH;
    };
    $yHum = static function (float $value) use ($top, $plotH): float {
        return $top + ((100 - $value) / 100) * $plotH;
    };

    // Horizontal temperature grid and left axis labels.
    for ($value = $axisMin; $value <= $axisMax + 0.001; $value += $step) {
        $y = $yTemp((float)$value);
        $svg .= '<line x1="' . $left . '" y1="' . sprintf('%.1f', $y) . '" x2="' . ($left + $plotW) . '" y2="' . sprintf('%.1f', $y) . '" stroke="' . $grid . '" stroke-width="1"/>';
        $svg .= '<text x="' . ($left - 10) . '" y="' . sprintf('%.1f', $y + 4) . '" text-anchor="end" fill="' . $muted . '" font-size="12" font-family="' . $font . '">' . weather_num((float)$value, 0) . '°</text>';
    }
    $svg .= '<text x="' . $left . '" y="' . ($top - 12) . '" fill="' . $tempColor . '" font-size="12" font-family="' . $font . '">' . weather_svg_escape($unit) . '</text>';

    // Vertical time grid and labels in the job's timezone.
    $tz = weather_timezone($tzName);
    $tickCount = 6;
    for ($i = 0; $i <= $tickCount; $i++) {
        $ts = (int)round($minTs + ($span * $i / $tickCount));
        $x = $xOf($ts);
        $svg .= '<line x1="' . sprintf('%.1f', $x) . '" y1="' . $top . '" x2="' . sprintf('%.1f', $x) . '" y2="' . ($top + $plotH) . '" stroke="' . $grid . '" stroke-width="1" stroke-dasharray="2 5"/>';
        $local = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
        $label = $local->format('H:i');
        if ($label === '00:00') {
            $label = $local->format('d M');
        }
        $svg .= '<text x="' . sprintf('%.1f', $x) . '" y="' . ($top + $plotH + 22) . '" text-anchor="middle" fill="' . $muted . '" font-size="12" font-family="' . $font . '">' . weather_svg_escape($label) . '</text>';
    }

    // Humidity axis on the right.
    if ($humidityPoints !== []) {
        foreach ([0, 25, 50, 75, 100] as $value) {
            $y = $yHum((float)$value);
            $svg .= '<text x="' . ($left + $plotW + 10) . '" y="' . sprintf('%.1f', $y + 4) . '" fill="' . $humColor . '" font-size="11" font-family="' . $font . '">' . $value . '%</text>';
        }
        $svg .= '<text x="' . ($width - $right + 30) . '" y="' . ($top - 12) . '" text-anchor="middle" fill="' . $humColor . '" font-size="12" font-family="' . $font . '">humidity</text>';
    }

    // Split the line at gaps larger than 1.5 hours so missing samples are visible.
    $segments = [];
    $current = [];
    $prevTs = null;
    foreach ($points as $point) {
        if ($prevTs !== null && $point['ts'] - $prevTs > 5400) {
            if ($current !== []) {
                $segments[] = $current;
            }
            $current = [];
        }
        $current[] = $point;
        $prevTs = $point['ts'];
    }
    if ($current !== []) {
        $segments[] = $current;
    }

    $baseY = $top + $plotH;
    foreach ($segments as $segment) {
        if (count($segment) > 1) {
            $area = 'M' . sprintf('%.1f %.1f', $xOf($segment[0]['ts']), $baseY);
            foreach ($segment as $point) {
                $area .= ' L' . sprintf('%.1f %.1f', $xOf($point['ts']), $yTemp($point['value']));
            }
            $area .= ' L' . sprintf('%.1f %.1f', $xOf($segment[count($segment) - 1]['ts']), $baseY) . ' Z';
            $svg .= '<path d="' . $area . '" fill="' . $tempColor . '" opacity="0.08"/>';
        }
        $path = '';
        foreach ($segment as $index => $point) {
            $path .= ($index === 0 ? 'M' : 'L') . sprintf('%.1f %.1f', $xOf($point['ts']), $yTemp($point['value']));
        }
        $svg .= '<path d="' . $path . '" fill="none" stroke="' . $tempColor . '" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>';
    }

    // Humidity line.
    if ($humidityPoints !== []) {
        $hPath = '';
        $prevTs = null;
        foreach ($humidityPoints as $index => $point) {
            if ($prevTs !== null && $point['ts'] - $prevTs > 5400) {
                $hPath .= ' M';
            } elseif ($index > 0) {
                $hPath .= ' L';
            } else {
                $hPath .= 'M';
            }
            $hPath .= sprintf('%.1f %.1f', $xOf($point['ts']), $yHum($point['value']));
            $prevTs = $point['ts'];
        }
        $svg .= '<path d="' . $hPath . '" fill="none" stroke="' . $humColor . '" stroke-width="1.5" stroke-dasharray="5 4" opacity="0.7"/>';
    }

    // Temperature points with tooltips.
    foreach ($points as $point) {
        $sample = $point['sample'];
        $local = (new DateTimeImmutable('@' . $point['ts']))->setTimezone($tz);
        $tip = $local->format('d M H:i') . ' · ' . weather_num($point['value']) . $unit;
        if ($sample['humidity'] !== null) {
            $tip .= ' · ' . weather_num((float)$sample['humidity'], 0) . '% RH';
        }
        if (is_string($sample['description']) && $sample['description'] !== '') {
            $tip .= ' · ' . $sample['description'];
        }
        $svg .= '<circle cx="' . sprintf('%.1f', $xOf($point['ts'])) . '" cy="' . sprintf('%.1f', $yTemp($point['value'])) . '" r="2.6" fill="' . $tempColor . '"><title>' . weather_svg_escape($tip) . '</title></circle>';
    }

    // Highlight the latest reading.
    $last = $points[count($points) - 1];
    $lastX = $xOf($last['ts']);
    $lastY = $yTemp($last['value']);
    $svg .= '<circle cx="' . sprintf('%.1f', $lastX) . '" cy="' . sprintf('%.1f', $lastY) . '" r="5.5" fill="none" stroke="' . $tempColor . '" stroke-width="2"/>';
    $labelX = min($left + $plotW - 4, max($left + 4, $lastX));
    $labelY = max($top + 12, $lastY - 12);
    $svg .= '<text x="' . sprintf('%.1f', $labelX) . '" y="' . sprintf('%.1f', $labelY) . '" text-anchor="end" fill="' . $tempColor . '" font-size="13" font-weight="600" font-family="' . $font . '">' . weather_svg_escape(weather_num($last['value']) . $unit) . '</text>';

    // Header summary and subtitle.
    $summary = weather_summary($samples, $job, $cfg);
    $firstLocal = (new DateTimeImmutable('@' . $minTs))->setTimezone($tz);
    $lastLocal = (new DateTimeImmutable('@' . $maxTs))->setTimezone($tz);
    $subtitle = $firstLocal->format('d M H:i') . ' → ' . $lastLocal->format('d M H:i') . ' (' . $tzName . ')';
    $svg .= '<text x="' . $left . '" y="50" fill="' . $muted . '" font-size="12" font-family="' . $font . '">' . weather_svg_escape($subtitle) . '</text>';

    $summaryLines = [];
    if ($summary['latest'] !== null) {
        $summaryLines[] = 'Latest ' . weather_num((float)$summary['latest']) . $summary['temperature_unit'];
    }
    if ($summary['min'] !== null && $summary['max'] !== null) {
        $summaryLines[] = 'Min ' . weather_num((float)$summary['min']) . ' · Max ' . weather_num((float)$summary['max']) . ' ' . $summary['temperature_unit'];
    }
    $summaryLines[] = count($samples) . ' sample' . (count($samples) === 1 ? '' : 's') . ($summary['humidity_avg'] !== null ? ' · ' . $summary['humidity_avg'] . '% RH' : '');
    foreach ($summaryLines as $index => $line) {
        $svg .= '<text x="' . ($width - $right) . '" y="' . (24 + $index * 17) . '" text-anchor="end" fill="' . $text . '" font-size="12" font-family="' . $font . '">' . weather_svg_escape($line) . '</text>';
    }

    // Legend.
    $legendY = $height - 20;
    $svg .= '<line x1="' . $left . '" y1="' . $legendY . '" x2="' . ($left + 26) . '" y2="' . $legendY . '" stroke="' . $tempColor . '" stroke-width="2.5"/>';
    $svg .= '<text x="' . ($left + 32) . '" y="' . ($legendY + 4) . '" fill="' . $muted . '" font-size="11" font-family="' . $font . '">temperature</text>';
    if ($humidityPoints !== []) {
        $svg .= '<line x1="' . ($left + 120) . '" y1="' . $legendY . '" x2="' . ($left + 146) . '" y2="' . $legendY . '" stroke="' . $humColor . '" stroke-width="1.5" stroke-dasharray="5 4"/>';
        $svg .= '<text x="' . ($left + 152) . '" y="' . ($legendY + 4) . '" fill="' . $muted . '" font-size="11" font-family="' . $font . '">humidity</text>';
    }
    $svg .= '<text x="' . ($width - $right) . '" y="' . ($legendY + 4) . '" text-anchor="end" fill="' . $muted . '" font-size="11" font-family="' . $font . '">Source: weather MCP · stored in MySQL · times in ' . weather_svg_escape($tzName) . '</text>';

    return $svg . '</svg>';
}

// Local tool: build a graph URL from the stored samples.
function weather_tool_make_graph(array $args, array $context): array
{
    $cfg = is_array($context['cfg'] ?? null) ? $context['cfg'] : [];
    $pdo = $context['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        return ['error' => 'The database is unavailable, so the weather graph cannot be built.'];
    }
    weather_init($pdo);

    $jobId = isset($args['job_id']) && is_numeric($args['job_id']) ? (int)$args['job_id'] : 0;
    $job = $jobId > 0 ? weather_job_row($pdo, $jobId) : weather_latest_job($pdo);
    if ($job === null) {
        return ['error' => 'No weather sampling job exists yet. Start one with the weather-sampler endpoint first.'];
    }

    $hours = isset($args['hours']) && is_numeric($args['hours']) ? (int)$args['hours'] : 48;
    $hours = max(1, min(WEATHER_MAX_DURATION_HOURS, $hours));
    $samples = weather_samples($pdo, (int)$job['id'], $hours);
    $summary = weather_summary($samples, $job, $cfg);
    $url = weather_graph_url($cfg, (int)$job['id']);

    $message = 'Weather graph ready for ' . (string)$job['location'] . ' ('
        . $summary['count'] . ' sample' . ($summary['count'] === 1 ? '' : 's') . ').';
    if ($summary['latest'] !== null) {
        $message .= ' Latest ' . weather_num((float)$summary['latest']) . $summary['temperature_unit'];
    }

    return [
        'job_id' => (int)$job['id'],
        'location' => (string)$job['location'],
        'status' => (string)$job['status'],
        'hours' => $hours,
        'samples' => $summary['count'],
        'temperature' => [
            'unit' => $summary['temperature_unit'],
            'latest' => $summary['latest'],
            'min' => $summary['min'],
            'max' => $summary['max'],
            'avg' => $summary['avg'],
        ],
        'humidity_avg' => $summary['humidity_avg'],
        'first_at' => $summary['first_at'],
        'last_at' => $summary['last_at'],
        'timezone' => $summary['timezone'],
        'image_url' => $url,
        'graph_url' => $url,
        'message' => $message,
    ];
}

// Local tool: report the sampler state without changing anything.
function weather_tool_status(array $args, array $context): array
{
    $cfg = is_array($context['cfg'] ?? null) ? $context['cfg'] : [];
    $pdo = $context['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        return ['error' => 'The database is unavailable, so the sampler status cannot be read.'];
    }
    weather_init($pdo);
    $jobId = isset($args['job_id']) && is_numeric($args['job_id']) ? (int)$args['job_id'] : null;
    return weather_status($pdo, $cfg, $jobId);
}
