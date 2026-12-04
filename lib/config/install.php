<?php

$model = new waModel();

// Old credentials keep their expiry and read-only export behavior.
$legacy = $model->query(
    "SELECT 1 FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = 'tasks_fullexport_token'"
)->fetchField();
if ($legacy) {
    $model->exec(
        "INSERT IGNORE INTO tasks_taskconnect_token (token_hash, contact_id, created_at, expires_at, restrictions)
         SELECT token_hash, contact_id, UTC_TIMESTAMP(), expires_at, restrictions
         FROM tasks_fullexport_token WHERE expires_at > UTC_TIMESTAMP()"
    );
}
