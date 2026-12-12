<?php

declare(strict_types=1);

const INLINE_IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

function route_api(string $method, string $route): void
{
    $key = $method . ' ' . $route;

    match ($key) {
        'POST register' => api_register(),
        'POST login' => api_login(),
        'POST logout' => api_logout(),
        'GET sync' => api_sync(),
        'GET history' => api_history(),
        'GET search' => api_search(),
        'GET starred' => api_starred(),
        'POST messages' => api_send(),
        'POST typing' => api_typing(),
        'POST chats' => api_chat_prefs(),
        'POST groups' => api_group_create(),
        'POST profile' => api_profile(),
        'POST pin' => api_set_pin(),
        'POST avatar' => api_avatar_upload(),
        'POST attachments' => api_upload(),
        'GET qr' => api_qr(),
        default => null,
    };

    if (preg_match('#^messages/(\d+)(?:/(react|star|forward))?$#', $route, $m)) {
        $id = (int) $m[1];
        match ($method . ' ' . ($m[2] ?? '')) {
            'PATCH ' => api_edit($id),
            'DELETE ' => api_delete($id),
            'POST react' => api_react($id),
            'POST star' => api_star($id),
            'POST forward' => api_forward($id),
            default => null,
        };
    }
    if (preg_match('#^groups/(\d+)$#', $route, $m) && $method === 'PATCH') {
        api_group_update((int) $m[1]);
    }
    if (preg_match('#^attachments/(\d+)$#', $route, $m) && $method === 'GET') {
        api_download((int) $m[1]);
    }
    if (preg_match('#^avatar/(\d+)$#', $route, $m) && $method === 'GET') {
        api_avatar((int) $m[1]);
    }
}

/* ---------- akun ---------- */

function clean_name(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', $name) ?? '';
    if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
        fail('Nama harus 2 sampai 40 karakter.');
    }
    return $name;
}

function check_pin_format(string $pin): void
{
    if (!preg_match('/^\d{4,8}$/', $pin)) {
        fail('PIN harus 4 sampai 8 angka.');
    }
}

function name_taken(string $name, int $exceptId = 0): bool
{
    return (bool) q('SELECT 1 FROM users WHERE username = ? AND id <> ?', [$name, $exceptId])->fetch();
}

function api_register(): never
{
    $body = read_json_body();
    $name = clean_name(str_in($body, 'username'));
    $pin = str_in($body, 'pin');
    check_pin_format($pin);
    if (name_taken($name)) {
        fail('Nama itu sudah dipakai. Tambahkan nama belakang atau divisi.', 409);
    }
    $division = mb_substr(str_in($body, 'division'), 0, 40) ?: null;
    q(
        'INSERT INTO users (username, division, pin_hash, last_seen, created_at) VALUES (?, ?, ?, NOW(), NOW())',
        [$name, $division, password_hash($pin, PASSWORD_DEFAULT)]
    );
    $id = (int) db()->lastInsertId();
    // Riwayat ruang umum sebelum daftar tidak dihitung sebagai belum dibaca.
    q(
        "INSERT INTO chat_state (user_id, chat_key, delivered_id, read_id)
         SELECT ?, 'all', COALESCE(MAX(id), 0), COALESCE(MAX(id), 0) FROM messages WHERE chat_key = 'all'",
        [$id]
    );
    start_session_for($id);
    json_response(['ok' => true], 201);
}

function api_login(): never
{
    $body = read_json_body();
    $name = str_in($body, 'username');
    $pin = str_in($body, 'pin');

    $rows = q(
        'SELECT id, pin_hash, failed_logins, locked_until > NOW() AS locked
         FROM users WHERE username = ? AND pin_hash IS NOT NULL',
        [$name]
    )->fetchAll();

    foreach ($rows as $u) {
        if ($u['locked']) {
            fail('Terlalu banyak percobaan. Coba lagi 1 menit lagi.', 429);
        }
        if (password_verify($pin, $u['pin_hash'])) {
            q('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?', [$u['id']]);
            start_session_for((int) $u['id']);
            json_response(['ok' => true]);
        }
    }
    foreach ($rows as $u) {
        $fails = (int) $u['failed_logins'] + 1;
        q(
            'UPDATE users SET failed_logins = ?, locked_until = IF(? >= 5, NOW() + INTERVAL 1 MINUTE, NULL) WHERE id = ?',
            [$fails % 5, $fails, $u['id']]
        );
    }
    fail('Nama atau PIN salah.', 401);
}

function api_logout(): never
{
    $hash = current_token_hash();
    if ($hash !== null) {
        $user = current_user();
        q('DELETE FROM sessions WHERE token_hash = ?', [$hash]);
        if ($user) {
            q('UPDATE users SET last_seen = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$user['id']]);
            q('UPDATE chat_state SET typing_at = NULL WHERE user_id = ?', [$user['id']]);
        }
    }
    set_device_cookie('', time() - 3600);
    json_response(['ok' => true]);
}

function api_set_pin(): never
{
    $me = require_user();
    $body = read_json_body();
    $pin = str_in($body, 'pin');
    check_pin_format($pin);
    if ($me['pin_hash'] !== null && !password_verify(str_in($body, 'old_pin'), $me['pin_hash'])) {
        fail('PIN lama salah.');
    }
    // Akun lama bisa bernama sama; nama harus unik supaya login tidak tertukar.
    if (name_taken($me['username'], $me['id'])) {
        fail('Nama kamu sama dengan akun lain. Ubah dulu di Profil.', 409);
    }
    q('UPDATE users SET pin_hash = ? WHERE id = ?', [password_hash($pin, PASSWORD_DEFAULT), $me['id']]);
    q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$me['id'], current_token_hash()]);
    json_response(['ok' => true]);
}

function api_profile(): never
{
    $me = require_user();
    $body = read_json_body();
    $name = clean_name(str_in($body, 'username'));
    if (name_taken($name, $me['id'])) {
        fail('Nama itu sudah dipakai.', 409);
    }
    q('UPDATE users SET username = ?, division = ?, about = ? WHERE id = ?', [
        $name,
        mb_substr(str_in($body, 'division'), 0, 40) ?: null,
        mb_substr(str_in($body, 'about'), 0, 140) ?: null,
        $me['id'],
    ]);
    json_response(['ok' => true]);
}

/* ---------- sinkronisasi ---------- */

function api_sync(): never
{
    $user = require_user();
    $me = $user['id'];
    $chat = (string) ($_GET['chat'] ?? '');
    $after = max(0, (int) ($_GET['after'] ?? 0));
    $since = max(0, (int) ($_GET['since'] ?? 0));
    $thread = null;

    if ($chat !== '') {
        authorize_chat($chat, $me);
        $rev = (int) q('SELECT v FROM seq WHERE id = 1')->fetchColumn();
        if ($after === 0) {
            $messages = array_reverse(select_messages('m.chat_key = ?', [$chat], $me, 'm.id DESC', 51));
            $hasMore = count($messages) > 50;
            if ($hasMore) {
                array_shift($messages);
            }
            $changed = [];
        } else {
            $messages = select_messages('m.chat_key = ? AND m.id > ?', [$chat, $after], $me);
            $hasMore = null;
            // Ambil ulang sedikit ke belakang untuk menutup update yang hampir bersamaan.
            $changed = select_messages('m.chat_key = ? AND m.id <= ? AND m.rev > ?', [$chat, $after, max(0, $since - 5)], $me, 'm.rev ASC', 200);
        }

        if (($_GET['visible'] ?? '') === '1') {
            $top = (int) q('SELECT COALESCE(MAX(id), 0) FROM messages WHERE chat_key = ?', [$chat])->fetchColumn();
            $seen = $messages ? min($top, (int) end($messages)['id']) : min($top, $after);
            q(
                'INSERT INTO chat_state (user_id, chat_key, delivered_id, read_id) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE read_id = GREATEST(read_id, VALUES(read_id)),
                                         delivered_id = GREATEST(delivered_id, VALUES(delivered_id))',
                [$me, $chat, $seen, $seen]
            );
        }

        $others = other_members($chat, $me);
        $delivered = 0;
        $read = 0;
        if ($others) {
            $row = q(
                'SELECT COUNT(*) AS n, MIN(delivered_id) AS d, MIN(read_id) AS r FROM chat_state
                 WHERE chat_key = ? AND user_id IN (' . placeholders($others) . ')',
                [$chat, ...$others]
            )->fetch();
            if ((int) $row['n'] === count($others)) {
                $delivered = (int) $row['d'];
                $read = (int) $row['r'];
            }
        }

        $thread = [
            'chat' => $chat,
            'messages' => $messages,
            'changed' => $changed,
            'has_more' => $hasMore,
            'delivered' => $delivered,
            'read' => $read,
            'rev' => $rev,
        ];
    }

    json_response([
        'me' => ['id' => $me, 'has_pin' => $user['pin_hash'] !== null],
        'thread' => $thread,
        ...overview($me),
    ]);
}

function api_history(): never
{
    $me = require_user()['id'];
    $chat = (string) ($_GET['chat'] ?? '');
    authorize_chat($chat, $me);
    $before = max(0, (int) ($_GET['before'] ?? 0));
    $messages = array_reverse(select_messages('m.chat_key = ? AND m.id < ?', [$chat, $before], $me, 'm.id DESC', 51));
    $hasMore = count($messages) > 50;
    if ($hasMore) {
        array_shift($messages);
    }
    json_response(['messages' => $messages, 'has_more' => $hasMore]);
}

function api_search(): never
{
    $me = require_user()['id'];
    $chat = (string) ($_GET['chat'] ?? '');
    authorize_chat($chat, $me);
    $term = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($term) < 2) {
        json_response(['messages' => []]);
    }
    $like = '%' . addcslashes($term, '%_\\') . '%';
    json_response(['messages' => select_messages(
        'm.chat_key = ? AND m.deleted_at IS NULL AND (m.body LIKE ? OR a.original_name LIKE ?)',
        [$chat, $like, $like],
        $me,
        'm.id DESC',
        50
    )]);
}

function api_starred(): never
{
    $me = require_user()['id'];
    $messages = select_messages(
        "m.deleted_at IS NULL
         AND m.id IN (SELECT message_id FROM stars WHERE user_id = ?)
         AND (m.chat_key = 'all' OR m.chat_key LIKE ? OR m.chat_key LIKE ?
              OR m.chat_key IN (SELECT CONCAT('g', group_id) FROM group_members WHERE user_id = ?))",
        [$me, "d$me-%", "d%-$me", $me],
        $me,
        'm.id DESC'
    );
    json_response(['messages' => $messages]);
}

/* ---------- pesan ---------- */

function load_message(int $id, int $me): array
{
    $m = q('SELECT * FROM messages WHERE id = ?', [$id])->fetch();
    if (!$m) {
        fail('Pesan tidak ditemukan.', 404);
    }
    authorize_chat($m['chat_key'], $me);
    return $m;
}

function insert_message(int $me, string $chat, ?string $text, ?int $attachmentId, ?int $replyTo, bool $forwarded = false): int
{
    $receiver = authorize_chat($chat, $me);
    q(
        'INSERT INTO messages (sender_id, receiver_id, chat_key, reply_to_id, body, attachment_id, forwarded, rev, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
        [$me, $receiver, $chat, $replyTo, $text, $attachmentId, (int) $forwarded, next_rev()]
    );
    $id = (int) db()->lastInsertId();
    q(
        'INSERT INTO chat_state (user_id, chat_key, delivered_id, read_id) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE read_id = VALUES(read_id), delivered_id = VALUES(delivered_id), typing_at = NULL',
        [$me, $chat, $id, $id]
    );
    return $id;
}

function api_send(): never
{
    $me = require_user()['id'];
    $body = read_json_body();
    $chat = str_in($body, 'chat');
    authorize_chat($chat, $me);
    $text = str_in($body, 'body');
    $attachmentId = (int) str_in($body, 'attachment_id') ?: null;
    $replyTo = (int) str_in($body, 'reply_to_id') ?: null;

    if ($text === '' && $attachmentId === null) {
        fail('Pesan masih kosong.');
    }
    if (mb_strlen($text) > 4000) {
        fail('Pesan maksimal 4000 karakter.');
    }
    // Hanya lampiran yang diunggah sendiri dan belum terpakai.
    if ($attachmentId !== null && !q(
        'SELECT 1 FROM attachments a WHERE a.id = ? AND a.uploader_id = ?
         AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.attachment_id = a.id)',
        [$attachmentId, $me]
    )->fetch()) {
        fail('Lampiran tidak ditemukan.', 404);
    }
    if ($replyTo !== null && !q(
        'SELECT 1 FROM messages WHERE id = ? AND chat_key = ? AND deleted_at IS NULL',
        [$replyTo, $chat]
    )->fetch()) {
        fail('Pesan yang dibalas sudah tidak ada.', 404);
    }

    $id = insert_message($me, $chat, $text !== '' ? $text : null, $attachmentId, $replyTo);
    json_response(['message' => select_messages('m.id = ?', [$id], $me)[0]], 201);
}

function api_edit(int $id): never
{
    $me = require_user()['id'];
    $m = load_message($id, $me);
    $text = str_in(read_json_body(), 'body');

    if ((int) $m['sender_id'] !== $me || $m['deleted_at'] !== null) {
        fail('Pesan ini tidak bisa diedit.', 403);
    }
    if (!q('SELECT 1 FROM messages WHERE id = ? AND created_at > NOW() - INTERVAL 15 MINUTE', [$id])->fetch()) {
        fail('Batas edit 15 menit sudah lewat.', 403);
    }
    if (($text === '' && $m['attachment_id'] === null) || mb_strlen($text) > 4000) {
        fail('Isi pesan 1 sampai 4000 karakter.');
    }
    q('UPDATE messages SET body = ?, edited_at = NOW(), rev = ? WHERE id = ?', [$text !== '' ? $text : null, next_rev(), $id]);
    json_response(['message' => select_messages('m.id = ?', [$id], $me)[0]]);
}

function delete_attachment_if_unused(int $attachmentId): void
{
    if (q('SELECT 1 FROM messages WHERE attachment_id = ?', [$attachmentId])->fetch()) {
        return;
    }
    $name = q('SELECT stored_name FROM attachments WHERE id = ?', [$attachmentId])->fetchColumn();
    q('DELETE FROM attachments WHERE id = ?', [$attachmentId]);
    if ($name && is_file(UPLOAD_DIR . '/' . $name)) {
        @unlink(UPLOAD_DIR . '/' . $name);
    }
}

function api_delete(int $id): never
{
    $me = require_user()['id'];
    $m = load_message($id, $me);

    if (($_GET['scope'] ?? 'me') !== 'all') {
        q('INSERT IGNORE INTO hidden_messages (user_id, message_id) VALUES (?, ?)', [$me, $id]);
        json_response(['ok' => true]);
    }
    if ((int) $m['sender_id'] !== $me) {
        fail('Kamu hanya bisa menghapus pesanmu sendiri untuk semua orang.', 403);
    }
    q('UPDATE messages SET body = NULL, attachment_id = NULL, deleted_at = NOW(), rev = ? WHERE id = ?', [next_rev(), $id]);
    q('DELETE FROM reactions WHERE message_id = ?', [$id]);
    if ($m['attachment_id'] !== null) {
        delete_attachment_if_unused((int) $m['attachment_id']);
    }
    json_response(['ok' => true]);
}

function api_react(int $id): never
{
    $me = require_user()['id'];
    $m = load_message($id, $me);
    $emoji = str_in(read_json_body(), 'emoji');
    if ($m['deleted_at'] !== null) {
        fail('Pesan sudah dihapus.', 404);
    }
    if ($emoji === '') {
        q('DELETE FROM reactions WHERE message_id = ? AND user_id = ?', [$id, $me]);
    } else {
        if (mb_strlen($emoji) > 8 || preg_match('/[\x00-\x7F]/', $emoji)) {
            fail('Reaksi tidak valid.');
        }
        q('REPLACE INTO reactions (message_id, user_id, emoji) VALUES (?, ?, ?)', [$id, $me, $emoji]);
    }
    touch_message($id);
    json_response(['message' => select_messages('m.id = ?', [$id], $me)[0]]);
}

function api_star(int $id): never
{
    $me = require_user()['id'];
    load_message($id, $me);
    if (!empty(read_json_body()['on'])) {
        q('INSERT IGNORE INTO stars (user_id, message_id) VALUES (?, ?)', [$me, $id]);
    } else {
        q('DELETE FROM stars WHERE user_id = ? AND message_id = ?', [$me, $id]);
    }
    json_response(['ok' => true]);
}

function api_forward(int $id): never
{
    $me = require_user()['id'];
    $m = load_message($id, $me);
    if ($m['deleted_at'] !== null) {
        fail('Pesan sudah dihapus.', 404);
    }
    $chats = read_json_body()['chats'] ?? [];
    if (!is_array($chats) || !$chats || count($chats) > 10) {
        fail('Pilih 1 sampai 10 tujuan.');
    }
    $chats = array_values(array_unique(array_filter($chats, 'is_string')));
    foreach ($chats as $chat) {
        authorize_chat($chat, $me);
    }
    foreach ($chats as $chat) {
        $attachmentId = null;
        if ($m['attachment_id'] !== null) {
            $a = q('SELECT * FROM attachments WHERE id = ?', [$m['attachment_id']])->fetch();
            $copy = bin2hex(random_bytes(16)) . '.' . pathinfo($a['stored_name'], PATHINFO_EXTENSION);
            if (!copy(UPLOAD_DIR . '/' . $a['stored_name'], UPLOAD_DIR . '/' . $copy)) {
                fail('File asli tidak bisa disalin.', 500);
            }
            q(
                'INSERT INTO attachments (stored_name, mime_type, size_bytes, uploader_id, original_name, created_at)
                 VALUES (?, ?, ?, ?, ?, NOW())',
                [$copy, $a['mime_type'], $a['size_bytes'], $me, $a['original_name']]
            );
            $attachmentId = (int) db()->lastInsertId();
        }
        insert_message($me, $chat, $m['body'], $attachmentId, null, true);
    }
    json_response(['ok' => true]);
}

/* ---------- chat dan grup ---------- */

function api_typing(): never
{
    $me = require_user()['id'];
    $chat = str_in(read_json_body(), 'chat');
    authorize_chat($chat, $me);
    q(
        'INSERT INTO chat_state (user_id, chat_key, typing_at) VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE typing_at = NOW()',
        [$me, $chat]
    );
    json_response(['ok' => true]);
}

function api_chat_prefs(): never
{
    $me = require_user()['id'];
    $body = read_json_body();
    $chat = str_in($body, 'chat');
    authorize_chat($chat, $me);
    foreach (['pinned', 'muted'] as $field) {
        if (array_key_exists($field, $body)) {
            q(
                "INSERT INTO chat_state (user_id, chat_key, $field) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE $field = VALUES($field)",
                [$me, $chat, (int) (bool) $body[$field]]
            );
        }
    }
    json_response(['ok' => true]);
}

function valid_members(array $body): array
{
    $ids = array_values(array_unique(array_map('intval', is_array($body['members'] ?? null) ? $body['members'] : [])));
    if (!$ids) {
        return [];
    }
    return array_map('intval', q('SELECT id FROM users WHERE id IN (' . placeholders($ids) . ')', $ids)->fetchAll(PDO::FETCH_COLUMN));
}

function add_member(int $groupId, int $userId): void
{
    q('INSERT IGNORE INTO group_members (group_id, user_id) VALUES (?, ?)', [$groupId, $userId]);
    q(
        'INSERT IGNORE INTO chat_state (user_id, chat_key, delivered_id, read_id)
         SELECT ?, ?, COALESCE(MAX(id), 0), COALESCE(MAX(id), 0) FROM messages WHERE chat_key = ?',
        [$userId, "g$groupId", "g$groupId"]
    );
}

function api_group_create(): never
{
    $me = require_user()['id'];
    $body = read_json_body();
    $name = str_in($body, 'name');
    $members = array_diff(valid_members($body), [$me]);
    if ($name === '' || mb_strlen($name) > 60) {
        fail('Nama grup wajib diisi (maksimal 60 karakter).');
    }
    if (!$members) {
        fail('Pilih minimal satu anggota.');
    }
    q('INSERT INTO chat_groups (name, created_by, created_at) VALUES (?, ?, NOW())', [$name, $me]);
    $id = (int) db()->lastInsertId();
    foreach ([$me, ...$members] as $uid) {
        add_member($id, $uid);
    }
    json_response(['chat' => "g$id"], 201);
}

/** Semua anggota boleh ganti nama dan menambah orang; hanya pembuat grup yang boleh mengeluarkan. */
function api_group_update(int $id): never
{
    $me = require_user()['id'];
    authorize_chat("g$id", $me);
    $body = read_json_body();

    if (!empty($body['leave'])) {
        q('DELETE FROM group_members WHERE group_id = ? AND user_id = ?', [$id, $me]);
        // Kepemilikan dipindah supaya grup tetap punya pengelola.
        q(
            'UPDATE chat_groups SET created_by = COALESCE((SELECT MIN(user_id) FROM group_members WHERE group_id = ?), created_by)
             WHERE id = ? AND created_by = ?',
            [$id, $id, $me]
        );
        json_response(['ok' => true]);
    }

    $name = str_in($body, 'name');
    if ($name === '' || mb_strlen($name) > 60) {
        fail('Nama grup wajib diisi (maksimal 60 karakter).');
    }
    $owner = (int) q('SELECT created_by FROM chat_groups WHERE id = ?', [$id])->fetchColumn();
    $wanted = array_unique([$me, ...valid_members($body)]);
    $current = array_map('intval', q('SELECT user_id FROM group_members WHERE group_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN));
    $removed = array_diff($current, $wanted);
    if ($removed && $owner !== $me) {
        fail('Hanya pembuat grup yang bisa mengeluarkan anggota.', 403);
    }
    q('UPDATE chat_groups SET name = ? WHERE id = ?', [$name, $id]);
    foreach ($removed as $uid) {
        q('DELETE FROM group_members WHERE group_id = ? AND user_id = ?', [$id, $uid]);
    }
    foreach (array_diff($wanted, $current) as $uid) {
        add_member($id, $uid);
    }
    json_response(['ok' => true]);
}

/* ---------- file ---------- */

function uploaded_file(string $field, int $maxBytes): array
{
    $f = $_FILES[$field] ?? null;
    $error = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        fail('File terlalu besar untuk server. Jalankan lewat start-chat.bat.');
    }
    if (!is_array($f) || $error !== UPLOAD_ERR_OK) {
        fail('Gagal mengunggah file.');
    }
    if ($f['size'] <= 0 || $f['size'] > $maxBytes) {
        fail('Ukuran file maksimal ' . intdiv($maxBytes, 1024 * 1024) . ' MB.');
    }
    $f['mime'] = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
    return $f;
}

function store_upload(array $f, string $extension): string
{
    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($f['tmp_name'], UPLOAD_DIR . '/' . $stored)) {
        fail('Tidak bisa menyimpan file di server.', 500);
    }
    return $stored;
}

function api_upload(): never
{
    $me = require_user()['id'];
    $f = uploaded_file('file', MAX_FILE_BYTES);
    $name = basename(str_replace('\\', '/', (string) $f['name']));
    $name = mb_substr(preg_replace('/[\x00-\x1F"<>:|?*]/u', '_', $name) ?? '', -160) ?: 'file';
    // File non-gambar disimpan sebagai .bin agar tidak pernah dieksekusi server.
    $stored = store_upload($f, INLINE_IMAGES[$f['mime']] ?? 'bin');
    q(
        'INSERT INTO attachments (stored_name, mime_type, size_bytes, uploader_id, original_name, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())',
        [$stored, mb_substr($f['mime'], 0, 100), (int) $f['size'], $me, $name]
    );
    json_response(['attachment_id' => (int) db()->lastInsertId()], 201);
}

function api_download(int $id): never
{
    $me = require_user()['id'];
    $a = q('SELECT * FROM attachments WHERE id = ?', [$id])->fetch();
    if (!$a) {
        fail('File tidak ditemukan.', 404);
    }
    $chat = q('SELECT chat_key FROM messages WHERE attachment_id = ?', [$id])->fetchColumn();
    if ($chat === false) {
        if ((int) $a['uploader_id'] !== $me) {
            fail('Tidak punya akses ke file ini.', 403);
        }
    } else {
        authorize_chat($chat, $me);
    }
    $path = UPLOAD_DIR . '/' . $a['stored_name'];
    if (!is_file($path)) {
        fail('File fisik tidak ditemukan.', 404);
    }
    $inline = isset(INLINE_IMAGES[$a['mime_type']]);
    $name = $a['original_name'] ?: $a['stored_name'];
    header('Content-Type: ' . ($inline ? $a['mime_type'] : 'application/octet-stream'));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name));
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

function api_avatar_upload(): never
{
    $me = require_user();
    $f = uploaded_file('file', 2 * 1024 * 1024);
    if (!isset(INLINE_IMAGES[$f['mime']])) {
        fail('Foto profil harus JPG, PNG, WebP, atau GIF.');
    }
    $stored = store_upload($f, INLINE_IMAGES[$f['mime']]);
    q('UPDATE users SET avatar = ? WHERE id = ?', [$stored, $me['id']]);
    if ($me['avatar'] && is_file(UPLOAD_DIR . '/' . $me['avatar'])) {
        @unlink(UPLOAD_DIR . '/' . $me['avatar']);
    }
    json_response(['ok' => true]);
}

function api_avatar(int $userId): never
{
    require_user();
    $name = q('SELECT avatar FROM users WHERE id = ?', [$userId])->fetchColumn();
    if (!$name || !is_file(UPLOAD_DIR . '/' . $name)) {
        fail('Tidak ada foto.', 404);
    }
    header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file(UPLOAD_DIR . '/' . $name));
    header('Cache-Control: private, max-age=86400');
    readfile(UPLOAD_DIR . '/' . $name);
    exit;
}

/** IP komputer server di jaringan lokal, atau null kalau tidak terdeteksi. */
function lan_ip(): ?string
{
    $candidates = [];
    // "Koneksi" UDP tidak mengirim data; hanya menanyakan adapter mana yang dipakai keluar.
    $socket = @stream_socket_client('udp://8.8.8.8:53', $errno, $error, 1);
    if ($socket) {
        $candidates[] = explode(':', (string) stream_socket_get_name($socket, false))[0];
        fclose($socket);
    }
    array_push($candidates, ...(gethostbynamel(gethostname() ?: '') ?: []));

    foreach ($candidates as $ip) {
        // Lewati localhost, alamat tanpa DHCP, dan adapter VirtualBox.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !preg_match('/^(0\.|127\.|169\.254\.|192\.168\.56\.)/', $ip)) {
            return $ip;
        }
    }
    return null;
}

function api_qr(): never
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    [$hostName, $port] = array_pad(explode(':', strtolower($host), 2), 2, '');

    if (in_array($hostName, ['', 'localhost', '127.0.0.1'], true)) {
        $hostName = lan_ip();
        if ($hostName === null) {
            fail('IP Wi-Fi komputer tidak terdeteksi. Pastikan Wi-Fi tersambung, atau jalankan ipconfig.', 503);
        }
    }

    $joinUrl = 'http://' . $hostName . ($port !== '' ? ':' . $port : '') . '/';
    json_response(['url' => $joinUrl, 'svg' => qr_svg($joinUrl)]);
}