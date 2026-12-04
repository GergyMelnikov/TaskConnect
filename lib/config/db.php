<?php

return [
    'tasks_taskconnect_token' => [
        'token_hash' => ['varchar', 64, 'null' => 0],
        'contact_id' => ['int', 11, 'null' => 0],
        'created_at' => ['datetime', 'null' => 0],
        'expires_at' => ['datetime'],
        'remaining_requests' => ['int', 11, 'unsigned' => 1],
        'restrictions' => ['text', 'null' => 0],
        ':keys' => ['PRIMARY' => 'token_hash', 'contact_id' => 'contact_id', 'expires_at' => 'expires_at'],
    ],
];
