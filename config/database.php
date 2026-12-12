<?php

declare(strict_types=1);

return [
    'host' => getenv('LAN_CHAT_DB_HOST') ?: '127.0.0.1',
    'port' => getenv('LAN_CHAT_DB_PORT') ?: '3306',
    'name' => getenv('LAN_CHAT_DB_NAME') ?: 'lan_chat',
    'user' => getenv('LAN_CHAT_DB_USER') ?: 'root',
    'pass' => getenv('LAN_CHAT_DB_PASS') ?: '',
];