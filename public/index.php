<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/chat.php';
require_once __DIR__ . '/../src/api.php';
require_once __DIR__ . '/../src/qr.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

header('X-Content-Type-Options: nosniff');

if ($method === 'GET' && in_array($path, ['/', '/index.php', '/app.html'], true) && !isset($_GET['check'])) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/app.html');
    exit;
}

try {
    if ($method === 'GET' && ($_GET['check'] ?? '') === 'health') {
        db();
        json_response([
            'ok' => true,
            'upload_dir_ready' => is_dir(UPLOAD_DIR) && is_writable(UPLOAD_DIR),
            'server_time' => date('Y-m-d H:i:s'),
        ]);
    }

    if (str_starts_with($path, '/api/')) {
        // Header khusus ini tidak bisa dikirim situs lain tanpa izin, jadi menahan CSRF.
        if ($method !== 'GET' && ($_SERVER['HTTP_X_LANCHAT'] ?? '') !== '1') {
            fail('Permintaan ditolak.', 403);
        }
        route_api($method, substr($path, 5));
        fail('Endpoint tidak ditemukan.', 404);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    fail('Database bermasalah. Pastikan MySQL sudah jalan.', 500);
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Halaman tidak ditemukan.\n";
