<?php

require_once dirname(__DIR__, 4) . '/wa-config/SystemConfig.class.php';

waSystem::getInstance(null, new SystemConfig('api'));
waSystem::getInstance('webasyst', null, true);
$app = waSystem::getInstance('tasks', null, true);

$app->getResponse()->addHeader('Cache-Control', 'private, no-store');

try {
    if (empty($app->getConfig()->getPlugins()['taskconnect'])) {
        throw new waException('TaskConnect is disabled.', 404);
    }
    $app->getPlugin('taskconnect');
    (new tasksTaskconnectPluginApi())->execute();
} catch (Throwable $e) {
    $status = (int) $e->getCode();
    if (!$e instanceof waException || !in_array($status, [400, 401, 403, 404, 405, 409, 416, 429], true)) {
        waLog::log($e->getMessage(), 'tasks/taskconnect-api.log');
        $status = 500;
    }
    $app->getResponse()->setStatus($status)
        ->addHeader('Content-Type', 'application/json; charset=utf-8')
        ->sendHeaders();
    echo json_encode(['error' => $status === 500 ? 'TaskConnect request failed.' : $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
}
