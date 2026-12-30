<?php
declare(strict_types=1);

function finish(int $status): never {
    http_response_code($status);
    exit;
}

function post(string $url, string $body, array $headers): array {
    $request = curl_init($url);
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
    ]);
    $response = curl_exec($request);
    $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    return [$status, is_string($response) ? json_decode($response, true) : null];
}

function limitRequests(string $file, string $address): void {
    $handle = fopen($file, 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) {
        finish(503);
    }
    $window = intdiv(time(), 60);
    $state = json_decode(stream_get_contents($handle), true);
    if (($state['window'] ?? null) !== $window) {
        $state = ['window' => $window, 'total' => 0, 'ips' => []];
    }
    $key = hash('sha256', $address);
    $count = $state['ips'][$key] ?? 0;
    if ($count >= 10 || $state['total'] >= 120) {
        header('Retry-After: ' . (60 - time() % 60));
        finish(429);
    }
    $state['ips'][$key] = $count + 1;
    $state['total']++;
    rewind($handle);
    $encoded = json_encode($state, JSON_THROW_ON_ERROR);
    if (!ftruncate($handle, 0) || fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
        finish(503);
    }
    fclose($handle);
}

header('Cache-Control: no-store');
header('Vary: Origin');
$configPath = dirname(__DIR__, 2) . '/lead-config.php';
if (!is_readable($configPath)) {
    finish(503);
}
$config = require $configPath;

function queue(string $directory): PDO {
    umask(0077);
    $database = new PDO('sqlite:' . $directory . '/lead-queue.sqlite');
    $database->exec('PRAGMA busy_timeout = 5000; PRAGMA secure_delete = ON');
    $database->exec('CREATE TABLE IF NOT EXISTS leads (
        id INTEGER PRIMARY KEY AUTOINCREMENT, payload TEXT NOT NULL,
        created INTEGER NOT NULL, lease TEXT, lease_until INTEGER NOT NULL DEFAULT 0
    )');
    $database->exec("DELETE FROM leads WHERE created < unixepoch() - 604800");
    return $database;
}

if (isset($_GET['queue'])) {
    $secret = $config['queue_secret'] ?? '';
    if (strlen($secret) < 32 || !hash_equals('Bearer ' . $secret, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        finish(401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        finish(405);
    }
    try {
        $database = queue(dirname($configPath));
        if ($_GET['queue'] === 'claim') {
            $lease = bin2hex(random_bytes(32));
            $statement = $database->prepare("UPDATE leads SET lease = ?, lease_until = unixepoch() + 240
                WHERE id IN (SELECT id FROM leads WHERE lease_until <= unixepoch() ORDER BY id LIMIT 10)
                RETURNING id, payload");
            $statement->execute([$lease]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            header('Content-Type: application/json');
            echo json_encode(['lease' => $lease, 'rows' => $rows], JSON_THROW_ON_ERROR);
            exit;
        }
        if ($_GET['queue'] === 'ack') {
            $body = json_decode(file_get_contents('php://input', false, null, 0, 1024), true);
            if (!is_int($body['id'] ?? null) || !is_string($body['lease'] ?? null) ||
                !preg_match('/^[a-f0-9]{64}$/D', $body['lease'])) {
                finish(400);
            }
            $statement = $database->prepare('DELETE FROM leads WHERE id = ? AND lease = ?');
            $statement->execute([$body['id'], $body['lease']]);
            finish($statement->rowCount() === 1 ? 204 : 409);
        }
        finish(404);
    } catch (Throwable) {
        error_log('Lead queue operation failed');
        finish(503);
    }
}

$origin = $config['site_origin'];
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
    finish(403);
}
header('Access-Control-Allow-Origin: ' . $origin);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type');
    finish(204);
}
if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');
    finish(405);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    finish(415);
}

try {
    umask(0077);
    limitRequests(dirname($configPath) . '/lead-rate.json', $_SERVER['REMOTE_ADDR'] ?? '');
    $stream = fopen('php://input', 'rb');
    $body = stream_get_contents($stream, 8193);
    if (strlen($body) > 8192) {
        finish(413);
    }
    $input = json_decode($body, true);
    if (!is_array($input) || ($input['consent'] ?? null) !== true ||
        !is_bool($input['agreement_to_marketing_checkbox'] ?? null)) {
        finish(400);
    }

    $payload = [];
    foreach (['first_name', 'last_name', 'middle_name', 'email', 'phone'] as $field) {
        if (!is_string($input[$field] ?? null)) {
            finish(400);
        }
        $payload[$field] = trim($input[$field]);
    }
    foreach (['first_name', 'last_name', 'middle_name'] as $field) {
        if (preg_match('/^.{0,100}$/usD', $payload[$field]) !== 1 ||
            ($field !== 'middle_name' && $payload[$field] === '')) {
            finish(400);
        }
    }
    if (strlen($payload['email']) > 254 || !filter_var($payload['email'], FILTER_VALIDATE_EMAIL) ||
        strlen($payload['phone']) > 30) {
        finish(400);
    }
    $payload['phone'] = preg_replace('/[\s()-]/u', '', $payload['phone']);
    if (preg_match('/^\+?\d{9,15}$/D', $payload['phone']) !== 1) {
        finish(400);
    }

    $token = $input['cf-turnstile-response'] ?? '';
    if (!is_string($token) || $token === '' || strlen($token) > 2048) {
        finish(400);
    }
    if (trim($config['turnstile_secret']) === '') {
        finish(503);
    }
    [$status, $challenge] = post('https://challenges.cloudflare.com/turnstile/v0/siteverify',
        http_build_query(['secret' => $config['turnstile_secret'], 'response' => $token]),
        ['Content-Type: application/x-www-form-urlencoded']);
    if ($status !== 200) {
        finish(503);
    }
    if (($challenge['success'] ?? false) !== true ||
        ($challenge['hostname'] ?? '') !== parse_url($origin, PHP_URL_HOST) ||
        ($challenge['action'] ?? '') !== 'lead_submit') {
        finish(403);
    }

    $payload['agreement_to_marketing_checkbox'] = $input['agreement_to_marketing_checkbox'];
    $payload['type'] = 'UZ';
    $payload['utm_source'] = 'website';
    $database = queue(dirname($configPath));
    $statement = $database->prepare("INSERT INTO leads (payload, created)
        SELECT ?, unixepoch() WHERE (SELECT count(*) FROM leads) < 10000");
    $statement->execute([json_encode($payload, JSON_THROW_ON_ERROR)]);
    finish($statement->rowCount() === 1 ? 204 : 503);
} catch (Throwable) {
    error_log('Lead handler failed');
    finish(503);
}
