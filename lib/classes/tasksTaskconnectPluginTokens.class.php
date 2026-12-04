<?php

class tasksTaskconnectPluginTokens extends waModel
{
    protected $table = 'tasks_taskconnect_token';
    protected $id = 'token_hash';

    public const PREFIX = 'watc_';
    public const LEGACY_PREFIX = 'wafe_';
    public const MAX_MINUTES = 525600;
    public const MAX_REQUESTS = 1000000;
    public const FILTERS = [
        'project_id' => 'Проекты',
        'milestone_id' => 'Скоупы',
        'assigned_contact_id' => 'Ответственные',
    ];

    public function issue(int $contactId, ?int $minutes, ?int $requestLimit, array $restrictions): array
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
            'restrictions' => json_encode($restrictions, JSON_THROW_ON_ERROR),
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
        return $this->select('token_hash, created_at, expires_at, remaining_requests')
            ->where('contact_id = i:id AND (expires_at IS NULL OR expires_at > s:now)', [
                'id' => $contactId,
                'now' => gmdate('Y-m-d H:i:s'),
            ])->order('created_at DESC')->fetchAll();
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
