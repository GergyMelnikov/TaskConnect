<?php

class tasksTaskconnectPluginMetadata
{
    private $restrictions;
    private $projects;
    private $scopes = [];
    private $people = [];

    public function __construct(array $restrictions)
    {
        $this->restrictions = $restrictions;
    }

    public function project(array $project): array
    {
        $project = tasksHelper::extendIcon($project);
        $url = $project['icon_url'] ?: null;
        if ($url !== null && str_starts_with($url, '//')) {
            $url = (waRequest::isHttps() ? 'https:' : 'http:') . $url;
        } elseif ($url !== null && !preg_match('~^https?://~i', $url)) {
            $url = $url[0] === '/' ? wa()->getConfig()->getHostUrl() . $url : wa()->getRootUrl(true) . $url;
        }
        return ['icon' => $project['icon'], 'icon_url' => $url, 'color' => $project['color'] ?? null];
    }

    public function scope(array $scope): array
    {
        $id = (int) $scope['id'];
        if (array_key_exists('start_date', $scope)) {
            $record = $scope;
        } else {
            $record = $this->scopes[$id] ??= (new tasksMilestoneModel())->getById($id) ?: [];
        }
        $projectId = (int) $scope['project_id'];
        $this->projects ??= tasksHelper::getProjects(tasksProjectRepository::GET_PROJECT_AVAILABLE);
        $project = $this->projects[$projectId] ?? null;
        $allowedProjects = $this->restrictions['project_id'] ?? null;
        $icon = $project && ($allowedProjects === null || in_array($projectId, $allowedProjects, true))
            ? $this->project($project)
            : ['icon' => null, 'icon_url' => null, 'color' => null];
        return [
            'project_id' => $projectId,
            'start_date' => $record['start_date'] ?? null,
            'end_date' => $record['end_date'] ?? null,
            'due_date' => $scope['due_date'] ?? null,
        ] + $icon;
    }

    public function person(array $person, ?array $contact = null): array
    {
        $id = (int) $person['id'];
        if (!isset($this->people[$id])) {
            $contact ??= (new waContactModel())->getById($id) ?: [];
            $parts = array_filter([$contact['lastname'] ?? '', $contact['firstname'] ?? '', $contact['middlename'] ?? '']);
            $this->people[$id] = [
                'full_name' => $parts ? implode(' ', $parts) : $person['name'],
                'photo_url' => wa()->getConfig()->getHostUrl() . waContact::getPhotoUrl(
                    $id,
                    $contact['photo'] ?? null,
                    32,
                    32,
                    !empty($contact['is_company']) ? 'company' : 'person',
                    false
                ),
            ];
        }
        return $this->people[$id] + $person;
    }
}
