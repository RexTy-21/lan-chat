<?php

declare(strict_types=1);

function dm_key(int $a, int $b): string
{
    return 'd' . min($a, $b) . '-' . max($a, $b);
}

/** Pastikan user boleh mengakses chat ini. Mengembalikan receiver_id (hanya untuk chat pribadi). */
function authorize_chat(string $key, int $me): ?int
{
    if ($key === 'all') {
        return null;
    }
    if (preg_match('/^g(\d+)$/', $key, $m)) {
        if (q('SELECT 1 FROM group_members WHERE group_id = ? AND user_id = ?', [(int) $m[1], $me])->fetch()) {
            return null;
        }
        fail('Kamu bukan anggota grup ini.', 403);
    }
    if (preg_match('/^d(\d+)-(\d+)$/', $key, $m)) {
        $a = (int) $m[1];
        $b = (int) $m[2];
        $peer = $a === $me ? $b : ($b === $me ? $a : 0);
        if ($peer > 0 && $peer !== $me && $key === dm_key($me, $peer)
            && q('SELECT 1 FROM users WHERE id = ?', [$peer])->fetch()) {
            return $peer;
        }
    }
    fail('Chat tidak ditemukan.', 404);
}

/** ID anggota lain di sebuah chat (untuk status centang). */
function other_members(string $key, int $me): array
{
    if ($key === 'all') {
        $rows = q('SELECT id FROM users WHERE id <> ? AND last_seen > NOW() - INTERVAL 7 DAY', [$me]);
    } elseif ($key[0] === 'g') {
        $rows = q('SELECT user_id FROM group_members WHERE group_id = ? AND user_id <> ?', [(int) substr($key, 1), $me]);
    } else {
        [$a, $b] = array_map('intval', explode('-', substr($key, 1)));
        return [$a === $me ? $b : $a];
    }
    return array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN));
}

function next_rev(): int
{
    db()->exec('UPDATE seq SET v = LAST_INSERT_ID(v + 1) WHERE id = 1');
    return (int) db()->lastInsertId();
}

function touch_message(int $id): void
{
    q('UPDATE messages SET rev = ? WHERE id = ?', [next_rev(), $id]);
}

function placeholders(array $items): string
{
    return implode(',', array_fill(0, count($items), '?'));
}

/** Ubah baris pesan menjadi bentuk JSON, lengkap dengan balasan, reaksi, lampiran, dan bintang. */
function format_messages(array $rows, int $me): array
{
    if (!$rows) {
        return [];
    }
    $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
    $in = placeholders($ids);

    $reactions = [];
    foreach (q("SELECT r.message_id, r.user_id, r.emoji, u.username FROM reactions r JOIN users u ON u.id = r.user_id
                WHERE r.message_id IN ($in)", $ids) as $r) {
        $reactions[(int) $r['message_id']][] = ['user_id' => (int) $r['user_id'], 'name' => $r['username'], 'emoji' => $r['emoji']];
    }
    $stars = array_flip(array_map('intval', q(
        "SELECT message_id FROM stars WHERE user_id = ? AND message_id IN ($in)",
        [$me, ...$ids]
    )->fetchAll(PDO::FETCH_COLUMN)));

    return array_map(static function (array $row) use ($reactions, $stars): array {
        $id = (int) $row['id'];
        $deleted = $row['deleted_at'] !== null;
        $reply = null;
        if (!$deleted && $row['reply_to_id'] !== null) {
            $gone = $row['r_id'] === null || $row['r_deleted_at'] !== null;
            $preview = trim((string) ($row['r_body'] ?? ''));
            if ($preview === '') {
                $preview = (string) ($row['r_file_name'] ?? 'Lampiran');
            }
            $reply = [
                'id' => (int) $row['reply_to_id'],
                'sender_name' => $row['r_sender_name'] ?? 'Pesan',
                'preview' => $gone ? 'Pesan telah dihapus' : mb_substr($preview, 0, 120),
            ];
        }
        $file = null;
        if (!$deleted && $row['attachment_id'] !== null) {
            $file = [
                'id' => (int) $row['attachment_id'],
                'name' => $row['file_name'] ?: 'foto',
                'mime' => $row['mime_type'],
                'size' => (int) $row['size_bytes'],
            ];
        }
        return [
            'id' => $id,
            'chat' => $row['chat_key'],
            'sender_id' => (int) $row['sender_id'],
            'sender_name' => $row['sender_name'],
            'body' => $deleted ? null : $row['body'],
            'file' => $file,
            'reply_to' => $reply,
            'reactions' => $deleted ? [] : ($reactions[$id] ?? []),
            'starred' => !$deleted && isset($stars[$id]),
            'forwarded' => (bool) $row['forwarded'],
            'edited' => !$deleted && $row['edited_at'] !== null,
            'deleted' => $deleted,
            'created_at' => $row['created_at'],
        ];
    }, $rows);
}

function select_messages(string $where, array $params, int $me, string $order = 'm.id ASC', int $limit = 100): array
{
    $rows = q(
        "SELECT m.*, u.username AS sender_name,
                a.original_name AS file_name, a.mime_type, a.size_bytes,
                r.id AS r_id, r.body AS r_body, r.deleted_at AS r_deleted_at,
                ru.username AS r_sender_name, ra.original_name AS r_file_name
         FROM messages m
         JOIN users u ON u.id = m.sender_id
         LEFT JOIN attachments a ON a.id = m.attachment_id
         LEFT JOIN messages r ON r.id = m.reply_to_id
         LEFT JOIN users ru ON ru.id = r.sender_id
         LEFT JOIN attachments ra ON ra.id = r.attachment_id
         WHERE ($where)
           AND NOT EXISTS (SELECT 1 FROM hidden_messages h WHERE h.message_id = m.id AND h.user_id = ?)
         ORDER BY $order
         LIMIT $limit",
        [...$params, $me]
    )->fetchAll();

    return format_messages($rows, $me);
}

/** Daftar pengguna, grup, dan chat milik user, dengan pesan terakhir dan jumlah belum dibaca. */
function overview(int $me): array
{
    $users = [];
    foreach (q('SELECT id, username, division, about, avatar, last_seen,
                       TIMESTAMPDIFF(SECOND, last_seen, NOW()) <= ' . ONLINE_WINDOW_SECONDS . ' AS online
                FROM users ORDER BY username') as $u) {
        $users[(int) $u['id']] = [
            'id' => (int) $u['id'],
            'username' => $u['username'],
            'division' => $u['division'],
            'about' => $u['about'],
            'avatar' => $u['avatar'] ? substr($u['avatar'], 0, 8) : null,
            'online' => (bool) $u['online'],
            'last_seen' => $u['last_seen'],
        ];
    }

    $chats = ['all' => ['key' => 'all', 'type' => 'all', 'name' => 'Ruang Umum Kantor']];
    $groups = q(
        'SELECT g.id, g.name, g.created_by, gm2.user_id
         FROM group_members gm
         JOIN chat_groups g ON g.id = gm.group_id
         JOIN group_members gm2 ON gm2.group_id = g.id
         WHERE gm.user_id = ?',
        [$me]
    );
    foreach ($groups as $g) {
        $key = 'g' . $g['id'];
        $chats[$key] ??= ['key' => $key, 'type' => 'group', 'name' => $g['name'], 'owner' => (int) $g['created_by'], 'members' => []];
        $chats[$key]['members'][] = (int) $g['user_id'];
    }
    foreach ($users as $id => $u) {
        if ($id !== $me) {
            $key = dm_key($me, $id);
            $chats[$key] = ['key' => $key, 'type' => 'dm', 'name' => $u['username'], 'peer' => $id];
        }
    }

    $keys = array_keys($chats);
    $in = placeholders($keys);
    $stats = q(
        "SELECT m.chat_key, MAX(m.id) AS last_id,
                SUM(m.id > COALESCE(s.read_id, 0) AND m.sender_id <> ? AND m.deleted_at IS NULL) AS unread,
                MAX(COALESCE(s.delivered_id, 0)) AS delivered_id
         FROM messages m
         LEFT JOIN chat_state s ON s.chat_key = m.chat_key AND s.user_id = ?
         LEFT JOIN hidden_messages h ON h.message_id = m.id AND h.user_id = ?
         WHERE h.message_id IS NULL AND m.chat_key IN ($in)
         GROUP BY m.chat_key",
        [$me, $me, $me, ...$keys]
    )->fetchAll();

    $lastIds = [];
    foreach ($stats as $s) {
        $lastIds[] = (int) $s['last_id'];
        $chats[$s['chat_key']]['unread'] = (int) $s['unread'];
        if ((int) $s['last_id'] > (int) $s['delivered_id']) {
            q(
                'INSERT INTO chat_state (user_id, chat_key, delivered_id) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE delivered_id = GREATEST(delivered_id, VALUES(delivered_id))',
                [$me, $s['chat_key'], (int) $s['last_id']]
            );
        }
    }
    if ($lastIds) {
        $rows = q(
            'SELECT m.id, m.chat_key, m.sender_id, m.body, m.deleted_at, m.created_at, m.attachment_id,
                    u.username, a.original_name, a.mime_type
             FROM messages m
             JOIN users u ON u.id = m.sender_id
             LEFT JOIN attachments a ON a.id = m.attachment_id
             WHERE m.id IN (' . placeholders($lastIds) . ')',
            $lastIds
        );
        foreach ($rows as $m) {
            $text = trim((string) $m['body']);
            if ($m['deleted_at'] !== null) {
                $text = 'Pesan dihapus';
            } elseif ($text === '' && $m['attachment_id'] !== null) {
                $text = str_starts_with((string) $m['mime_type'], 'image/') ? 'Foto' : (string) $m['original_name'];
            }
            $chats[$m['chat_key']]['last'] = [
                'id' => (int) $m['id'],
                'sender_id' => (int) $m['sender_id'],
                'sender_name' => $m['username'],
                'text' => mb_substr($text, 0, 100),
                'at' => $m['created_at'],
            ];
        }
    }

    foreach (q('SELECT chat_key, pinned, muted FROM chat_state WHERE user_id = ?', [$me]) as $s) {
        if (isset($chats[$s['chat_key']])) {
            $chats[$s['chat_key']]['pinned'] = (bool) $s['pinned'];
            $chats[$s['chat_key']]['muted'] = (bool) $s['muted'];
        }
    }
    foreach (q(
        "SELECT chat_key, user_id FROM chat_state
         WHERE typing_at > NOW() - INTERVAL 5 SECOND AND user_id <> ? AND chat_key IN ($in)",
        [$me, ...$keys]
    ) as $t) {
        $chats[$t['chat_key']]['typing'][] = $users[(int) $t['user_id']]['username'] ?? '';
    }

    return ['users' => array_values($users), 'chats' => array_values($chats)];
}
