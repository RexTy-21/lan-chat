<?php

declare(strict_types=1);

const SCHEMA_VERSION = 2;

/**
 * Membuat atau memperbarui tabel secara otomatis. Aman untuk database lama:
 * hanya menambah tabel/kolom, tidak menghapus data.
 */
function migrate(PDO $db): void
{
    try {
        $v = (int) $db->query("SELECT v FROM meta WHERE k = 'schema'")->fetchColumn();
        if ($v >= SCHEMA_VERSION) {
            return;
        }
    } catch (PDOException) {
        // Tabel meta belum ada: lanjut migrasi.
    }

    // Kunci supaya dua request pertama tidak migrasi bersamaan.
    $db->query("SELECT GET_LOCK('lan_chat_migrate', 30)")->fetchColumn();

    $db->exec('CREATE TABLE IF NOT EXISTS meta (k VARCHAR(20) PRIMARY KEY, v VARCHAR(40) NOT NULL) ENGINE=InnoDB');
    if ((int) $db->query("SELECT v FROM meta WHERE k = 'schema'")->fetchColumn() >= SCHEMA_VERSION) {
        $db->query("SELECT RELEASE_LOCK('lan_chat_migrate')")->fetchColumn();
        return;
    }

    $sql = file_get_contents(__DIR__ . '/../database/schema.sql');
    foreach (explode(';', preg_replace('/^\s*--.*$/m', '', $sql)) as $statement) {
        $statement = trim($statement);
        if (str_starts_with($statement, 'CREATE TABLE')) {
            $db->exec($statement);
        }
    }

    $has = static function (string $table, string $column) use ($db): bool {
        $s = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $s->execute([$table, $column]);
        return (int) $s->fetchColumn() > 0;
    };
    $add = static function (string $table, string $column, string $definition) use ($db, $has): void {
        if (!$has($table, $column)) {
            $db->exec("ALTER TABLE $table ADD COLUMN $column $definition");
        }
    };

    $add('users', 'pin_hash', 'VARCHAR(255) NULL');
    $add('users', 'about', 'VARCHAR(140) NULL');
    $add('users', 'avatar', 'VARCHAR(80) NULL');
    $add('users', 'failed_logins', 'INT NOT NULL DEFAULT 0');
    $add('users', 'locked_until', 'DATETIME NULL');
    $add('attachments', 'uploader_id', 'INT NULL');
    $add('attachments', 'original_name', 'VARCHAR(160) NULL');
    $add('messages', 'reply_to_id', 'BIGINT NULL');
    $add('messages', 'deleted_at', 'DATETIME NULL');
    $add('messages', 'edited_at', 'DATETIME NULL');
    $add('messages', 'forwarded', 'TINYINT NOT NULL DEFAULT 0');
    $add('messages', 'chat_key', "VARCHAR(24) NOT NULL DEFAULT ''");
    $add('messages', 'rev', 'BIGINT NOT NULL DEFAULT 0');
    $db->exec('ALTER TABLE attachments MODIFY mime_type VARCHAR(100) NOT NULL');

    if ($has('users', 'device_token')) {
        $db->exec('ALTER TABLE users MODIFY device_token CHAR(64) NULL');
        $db->exec(
            'INSERT IGNORE INTO sessions (token_hash, user_id, created_at)
             SELECT device_token, id, created_at FROM users WHERE device_token IS NOT NULL'
        );
        $db->exec('UPDATE users SET device_token = NULL');
    }

    $db->exec(
        "UPDATE messages SET chat_key = IF(receiver_id IS NULL, 'all',
            CONCAT('d', LEAST(sender_id, receiver_id), '-', GREATEST(sender_id, receiver_id)))
         WHERE chat_key = ''"
    );

    $index = $db->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND INDEX_NAME = 'idx_messages_chat'"
    )->fetchColumn();
    if ((int) $index === 0) {
        $db->exec('ALTER TABLE messages ADD INDEX idx_messages_chat (chat_key, id), ADD INDEX idx_messages_rev (chat_key, rev)');
    }

    // Pesan lama dianggap sudah dibaca, supaya tidak muncul ratusan "belum dibaca".
    $db->exec(
        "INSERT IGNORE INTO chat_state (user_id, chat_key, delivered_id, read_id)
         SELECT u.id, m.chat_key, MAX(m.id), MAX(m.id)
         FROM users u
         JOIN messages m ON m.chat_key = 'all' OR m.sender_id = u.id OR m.receiver_id = u.id
         GROUP BY u.id, m.chat_key"
    );

    $db->exec('INSERT IGNORE INTO seq (id, v) VALUES (1, 0)');
    $db->exec("REPLACE INTO meta (k, v) VALUES ('schema', '" . SCHEMA_VERSION . "')");
    $db->query("SELECT RELEASE_LOCK('lan_chat_migrate')")->fetchColumn();
}
