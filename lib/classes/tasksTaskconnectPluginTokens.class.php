<?php

class tasksTaskconnectPluginTokens extends waModel
{
    protected $table = 'tasks_taskconnect_token';
    protected $id = 'token_hash';

    public const PREFIX = 'watc_';
    public const MAX_MINUTES = 525600;
    public const MAX_REQUESTS = 1000000;
    public const FILTERS = [
        'project_id' => 'Проекты',
        'milestone_id' => 'Скоупы',
        'assigned_contact_id' => 'Ответственные',
    ];
    public const PERMISSIONS = [
        'read' => 'Чтение задач, комментариев и вложений',
        'create' => 'Создание задач',
        'edit_task' => 'Редактирование задач, назначенных на меня',
        'edit_other_task' => 'Редактирование задач, не назначенных на меня',
        'comment' => 'Добавление комментариев',
        'edit_comment' => 'Редактирование своих комментариев',
        'delete_comment' => 'Удаление своих комментариев',
        'upload' => 'Загрузка файлов',
        'forward' => 'Назначение и пересылка задач',
        'export' => 'Экспорт в ZIP',
    ];

    public function issue(int $contactId, ?int $minutes, ?int $requestLimit, array $restrictions, array $permissions = ['read']): array
    {
        $now = time();
        $expires = $minutes === null ? null : $now + 60 * $minutes;
        $token = self::PREFIX . bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $this->insert([
            'token_hash' => $hash,
            'contact_id' => $contactId,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => $expires === null ? null : gmdate('Y-m-d H:i:s', $expires),
            'remaining_requests' => $requestLimit,
            'restrictions' => json_encode($restrictions + ['permissions' => $permissions], JSON_THROW_ON_ERROR),
        ]);

        return [
            'token' => $token,
            'expires_at' => $expires === null ? null : gmdate(DATE_ATOM, $expires),
        ];
    }

    public function findActive(string $token): ?array
    {
        $row = $this->getById(hash('sha256', $token));
        if (!$row || ($row['expires_at'] !== null && $row['expires_at'] <= gmdate('Y-m-d H:i:s'))) {
            return null;
        }
        $row['restrictions'] = json_decode($row['restrictions'], true, 512, JSON_THROW_ON_ERROR);
        $row['permissions'] = $row['restrictions']['permissions'] ?? ['read'];
        unset($row['restrictions']['permissions']);
        return $row;
    }

    public function consume(array $row): bool
    {
        if ($row['remaining_requests'] === null) {
            return true;
        }

        return $this->query(
            "UPDATE {$this->table}
             SET remaining_requests = remaining_requests - 1
             WHERE token_hash = s:hash AND remaining_requests > 0
               AND (expires_at IS NULL OR expires_at > s:now)",
            ['hash' => $row['token_hash'], 'now' => gmdate('Y-m-d H:i:s')]
        )->affectedRows() === 1;
    }

    public function getActiveForContact(int $contactId): array
    {
        $rows = $this->select('token_hash, created_at, expires_at, remaining_requests, restrictions')
            ->where('contact_id = i:id AND (expires_at IS NULL OR expires_at > s:now)', [
                'id' => $contactId,
                'now' => gmdate('Y-m-d H:i:s'),
            ])->order('created_at DESC')->fetchAll();
        return $this->withPermissionLabels($rows);
    }

    public function getEmployeeTokens(int $viewerId): array
    {
        $rows = $this->select('contact_id, token_hash, created_at, expires_at, remaining_requests, restrictions')
            ->where('contact_id != i:id', ['id' => $viewerId])
            ->order('created_at DESC')->fetchAll();
        $byContact = [];
        foreach ($this->withPermissionLabels($rows) as $row) {
            $byContact[$row['contact_id']][] = $row;
        }

        $names = [];
        foreach ((new tasksRights())->getUsers('tasks') as $id => $contact) {
            if ($id != $viewerId && $contact['is_user'] > 0) {
                $names[$id] = waContactNameField::formatName($contact);
            }
        }
        $extraIds = array_diff(array_keys($byContact), array_keys($names));
        if ($extraIds) {
            $names += (new waContactModel())->getName($extraIds);
            foreach ($extraIds as $id) {
                $names[$id] = $names[$id] ?? 'Пользователь #' . $id;
            }
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        $employees = [];
        foreach ($names as $id => $name) {
            $employees[] = ['id' => $id, 'name' => $name, 'tokens' => $byContact[$id] ?? []];
        }
        return $employees;
    }

    private function withPermissionLabels(array $rows): array
    {
        foreach ($rows as &$row) {
            $settings = json_decode($row['restrictions'], true, 512, JSON_THROW_ON_ERROR);
            $row['permissions'] = $settings['permissions'] ?? ['read'];
            $row['permission_labels'] = array_values(array_intersect_key(self::PERMISSIONS, array_flip($row['permissions'])));
            unset($row['restrictions']);
        }
        unset($row);
        return $rows;
    }

    public function revoke(int $contactId, string $hash): void
    {
        $this->deleteByField(['token_hash' => $hash, 'contact_id' => $contactId]);
    }

    public static function allows(array $task, array $restrictions): bool
    {
        foreach ($restrictions as $field => $ids) {
            if (!in_array((int) $task[$field], $ids, true)) {
                return false;
            }
        }
        return true;
    }
}
