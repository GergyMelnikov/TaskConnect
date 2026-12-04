<?php

class tasksTaskconnectPlugin extends waPlugin
{
    public const CSRF_KEY = 'tasks.taskconnect.csrf';

    public function backendTasks($params)
    {
        if (!wa()->getUser()->isAdmin('tasks')) {
            return;
        }

        $view = wa()->getView();
        $view->assign('taskconnect_selection', [
            'token' => self::getFormToken(),
            'hash' => $params['hash'] ?? '',
            'filters' => $params['filters'] ?? '',
            'order' => $params['order'] ?? '',
        ]);

        return [
            'header' => [
                'toolbar' => $view->fetch(wa()->getAppPath('plugins/taskconnect/templates/Export.html', 'tasks')),
            ],
        ];
    }

    public static function getFormToken(): string
    {
        $storage = wa()->getStorage();
        $token = $storage->read(self::CSRF_KEY);
        if (!$token) {
            $token = bin2hex(random_bytes(32));
            $storage->write(self::CSRF_KEY, $token);
        }

        return $token;
    }

    public static function requireSettingsPost(): void
    {
        if (waRequest::method() !== 'post') {
            throw new waRightsException('Access denied.', 403);
        }
        self::requireAdminForm('Access denied.', 'Обновите страницу настроек и повторите запрос.');
    }

    public static function requireAdminForm(string $accessError, string $csrfError): void
    {
        if (!wa()->getUser()->isAdmin('tasks')) {
            throw new waRightsException($accessError, 403);
        }
        $expected = wa()->getStorage()->read(self::CSRF_KEY);
        $token = waRequest::post('taskconnect_token');
        if (!is_string($expected) || !is_string($token) || !hash_equals($expected, $token)) {
            throw new waRightsException($csrfError, 403);
        }
        wa()->getResponse()->addHeader('Cache-Control', 'private, no-store');
    }
}
