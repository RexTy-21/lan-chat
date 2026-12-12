<?php
// Jalankan di komputer server:  php reset-pin.php "Nama Pengguna" 1234
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/src/bootstrap.php';

[$name, $pin] = [$argv[1] ?? '', $argv[2] ?? ''];
if ($name === '' || !preg_match('/^\d{4,8}$/', $pin)) {
    exit("Pakai: php reset-pin.php \"Nama\" PIN_4_sampai_8_angka\n");
}
$ids = q('SELECT id FROM users WHERE username = ?', [$name])->fetchAll(PDO::FETCH_COLUMN);
if (count($ids) !== 1) {
    exit(count($ids) === 0 ? "Nama tidak ditemukan.\n" : "Ada " . count($ids) . " akun bernama sama. Ubah salah satu namanya dulu.\n");
}
q('UPDATE users SET pin_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = ?', [password_hash($pin, PASSWORD_DEFAULT), $ids[0]]);
q('DELETE FROM sessions WHERE user_id = ?', [$ids[0]]);
echo "PIN $name sudah diganti.\n";
