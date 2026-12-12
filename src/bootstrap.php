<?php

declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');

const DEVICE_COOKIE_NAME = 'lan_chat_device';
const ONLINE_WINDOW_SECONDS = 12;
const UPLOAD_DIR = __DIR__ . '/../storage/uploads';
const MAX_FILE_BYTES = 20 * 1024 * 1024;

require_once __DIR__ . '/migrate.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = require __DIR__ . '/../config/database.php';
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $base = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']);

    try {
        $conn = new PDO($base . ';dbname=' . $cfg['name'], $cfg['user'], $cfg['pass'], $options);
    } catch (PDOException $e) {
        if (!str_contains($e->getMessage(), '1049')) {
            throw $e;
        }
        $conn = new PDO($base, $cfg['user'], $cfg['pass'], $options);
        $name = str_replace('`', '', $cfg['name']);
        $conn->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $conn->exec("USE `$name`");
    }

    // Waktu MySQL disamakan dengan PHP supaya jam pesan dan status online cocok.
    $conn->exec("SET time_zone = '+07:00'");
    migrate($conn);

    return $pdo = $conn;
}

/** Jalankan query dengan parameter posisi. */
function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $status = 422): never
{
    json_response(['error' => $message], $status);
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        fail('Format JSON tidak valid.', 400);
    }
    return $decoded;
}

/** Ambil input teks; nilai selain string/angka dianggap kosong. */
function str_in(array $body, string $key): string
{
    $v = $body[$key] ?? '';
    return is_scalar($v) ? trim((string) $v) : '';
}

function current_token_hash(): ?string
{
    $cookie = $_COOKIE[DEVICE_COOKIE_NAME] ?? '';
    if (is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1) {
        return hash('sha256', $cookie);
    }
    return null;
}

function set_device_cookie(string $value, int $expires): void
{
    setcookie(DEVICE_COOKIE_NAME, $value, [
        'expires' => $expires,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => false,
    ]);
}

function start_session_for(int $userId): void
{
    $old = current_token_hash();
    if ($old !== null) {
        q('DELETE FROM sessions WHERE token_hash = ?', [$old]);
    }
    $raw = bin2hex(random_bytes(32));
    q('INSERT INTO sessions (token_hash, user_id, created_at) VALUES (?, ?, NOW())', [hash('sha256', $raw), $userId]);
    q('UPDATE users SET last_seen = NOW() WHERE id = ?', [$userId]);
    set_device_cookie($raw, time() + 86400 * 180);
}

function current_user(): ?array
{
    $hash = current_token_hash();
    if ($hash === null) {
        return null;
    }
    $user = q(
        'SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ?',
        [$hash]
    )->fetch();
    if (!$user) {
        return null;
    }
    $user['id'] = (int) $user['id'];
    return $user;
}

function require_user(): array
{
    $user = current_user();
    if ($user === null) {
        fail('Sesi sudah berakhir. Silakan masuk lagi.', 401);
    }
    q('UPDATE users SET last_seen = NOW() WHERE id = ?', [$user['id']]);
    return $user;
}
