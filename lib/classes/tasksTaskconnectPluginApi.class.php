<?php

class tasksTaskconnectPluginApi
{
    private const METHODS = [
        'methods' => [null, ['get']],
        'export' => ['export', ['get', 'post']],
        'me' => [null, ['get']],
        'catalog' => [null, ['get']],
        'tasks.mine' => ['read', ['get']],
        'tasks.list' => ['read', ['get']],
        'tasks.get' => ['read', ['get']],
        'attachments.upload' => ['upload', ['post']],
        'attachments.download' => ['read', ['get']],
        'tasks.create' => ['create', ['post']],
        'tasks.update' => [['edit_task', 'edit_other_task'], ['post']],
        'comments.create' => ['comment', ['post']],
        'comments.update' => ['edit_comment', ['post']],
        'comments.delete' => ['delete_comment', ['post']],
        'tasks.assign' => ['forward', ['post']],
        'tasks.forward' => ['forward', ['post']],
    ];

    private $contactId;
    private $taskId;
    private $metadata;

    public static function endpoint(): string
    {
        return wa()->getRootUrl(true, true) . tasksTaskconnectPluginRouting::PATH;
    }

    public function execute(string $operation = ''): void
    {
        $action = $operation !== '' ? $operation : waRequest::get('action', 'methods');
        if (!is_string($action) || !isset(self::METHODS[$action])) {
            throw new waException('Unknown TaskConnect action.', 404);
        }
        [$permission, $verbs] = self::METHODS[$action];
        $method = waRequest::method();
        if (!in_array($method, $verbs, true)) {
            wa()->getResponse()->addHeader('Allow', strtoupper(implode(', ', $verbs)));
            throw new waException('Method not allowed for this action.', 405);
        }
        if ($action === 'methods') {
            $methods = [];
            foreach (self::METHODS as $name => [$requiredPermission, $verbs]) {
                $methods[] = [
                    'action' => $name,
                    'methods' => array_map('strtoupper', $verbs),
                    'authorization_required' => $name !== 'methods',
                    'permission' => is_array($requiredPermission) ? null : $requiredPermission,
                ] + (is_array($requiredPermission) ? ['permissions_any' => $requiredPermission] : []);
            }
            $this->sendJson(['methods' => $methods], 200);
            return;
        }
        $status = 200;
        try {
            [$restrictions, $permissions] = $this->authenticate($permission);
            $this->metadata = new tasksTaskconnectPluginMetadata($restrictions);
            if ($action === 'export') {
                $this->export($method, $restrictions);
                $status = wa()->getResponse()->getStatus();
                return;
            }
            if ($action === 'attachments.download') {
                $this->downloadAttachment($restrictions);
                $status = wa()->getResponse()->getStatus();
                return;
            }

            if ($action === 'attachments.upload') {
                $data = tasksTaskconnectPluginAttachments::upload();
                $status = 201;
            } elseif ($method === 'get') {
                $data = match ($action) {
                    'me' => $this->getTokenProfile($permissions, $restrictions),
                    'catalog' => $this->getCatalog($restrictions),
                    'tasks.get' => $this->getTask($restrictions),
                    default => $this->getTasks($action, waRequest::get(), $restrictions),
                };
            } else {
                $data = (new tasksTaskconnectPluginMutations())->execute(
                    $action,
                    $this->getPostData(),
                    $restrictions,
                    $this->taskId,
                    $permissions
                );
                $status = in_array($action, ['tasks.create', 'comments.create'], true) ? 201 : 200;
            }
            $this->sendJson($data, $status);
        } catch (Throwable $e) {
            $status = $e instanceof waException && $e->getCode() >= 400 && $e->getCode() < 500
                ? (int) $e->getCode() : 500;
            throw $e;
        } finally {
            if ($this->contactId !== null) {
                $this->audit($action, $status);
            }
        }
    }

    private function sendJson($data, int $status): void
    {
        $json = json_encode($this->serialize($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        wa()->getResponse()->setStatus($status)
            ->addHeader('Content-Type', 'application/json; charset=utf-8')->sendHeaders();
        echo $json;
    }

    private function serialize($value)
    {
        if ($value instanceof tasksApiAttachmentDto) {
            $data = $value->jsonSerialize();
            $url = self::endpoint() . '?action=attachments.download&id=' . $data['id'];
            $data['download_url'] = $url;
            $data['preview_url'] = $data['is_image'] ? $url : null;
            $value = $data;
        } elseif ($value instanceof tasksApiProjectDto) {
            $data = $value->jsonSerialize();
            $value = $this->metadata->project($data) + $data;
        } elseif ($value instanceof tasksApiMilestoneDto) {
            $data = $value->jsonSerialize();
            $value = $this->metadata->scope($data) + $data;
        } elseif ($value instanceof tasksApiContactDto) {
            $value = $this->metadata->person($value->jsonSerialize());
        } elseif ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        return is_array($value) ? array_map([$this, 'serialize'], $value) : $value;
    }

    private function getTokenProfile(array $permissions, array $restrictions): array
    {
        $user = wa()->getUser();
        $id = (int) $user->getId();
        $profile = $this->metadata->person(['id' => $id, 'name' => $user->getName()]);

        return [
            'contact_id' => $id,
            'full_name' => $profile['full_name'],
            'photo_url' => $profile['photo_url'],
            'permissions' => array_values(array_intersect($permissions, array_keys(tasksTaskconnectPluginTokens::PERMISSIONS))),
            'restrictions' => (object) $restrictions,
        ];
    }

    private function getCatalog(array $restrictions): array
    {
        $catalog = ['projects' => [], 'scopes' => [], 'users' => [], 'statuses' => []];
        $scopes = [];
        $users = [];
        $statuses = [];
        $milestoneModel = new tasksMilestoneProjectsModel();
        $team = new tasksTeamGetter();
        foreach (tasksHelper::getProjects() as $id => $project) {
            $id = (int) $id;
            if (isset($restrictions['project_id']) && !in_array($id, $restrictions['project_id'], true)) {
                continue;
            }
            $catalog['projects'][] = [
                'id' => $id,
                'name' => $project['name'],
            ] + $this->metadata->project($project);
            $scopes += $milestoneModel->getMilestonesByProjectId($id);
            $users += $team->getTeam(new taskTeamGetterParamsDto($id, false));
            foreach (tasksHelper::getStatuses($id) as $statusId => $status) {
                $statuses[$statusId] ??= ['id' => (int) $statusId, 'name' => $status['name'], 'project_ids' => []];
                $statuses[$statusId]['project_ids'][] = $id;
            }
        }

        foreach ($scopes as $id => $scope) {
            if (!isset($restrictions['milestone_id']) || in_array((int) $id, $restrictions['milestone_id'], true)) {
                $catalog['scopes'][] = ['id' => (int) $id, 'name' => $scope['name']] + $this->metadata->scope($scope);
            }
        }
        foreach ($users as $id => $user) {
            if ($user['is_user'] > 0 && (!isset($restrictions['assigned_contact_id'])
                || in_array((int) $id, $restrictions['assigned_contact_id'], true))
            ) {
                $catalog['users'][] = $this->metadata->person(['id' => (int) $id, 'name' => $user['name']], $user);
            }
        }
        $catalog['statuses'] = array_values($statuses);
        $catalog['task_types'] = $catalog['projects'] ? array_values(tasksTaskconnectPluginFields::types()) : [];
        return $catalog;
    }

    private function getTask(array $restrictions): array
    {
        $this->taskId = (new tasksTaskconnectPluginInput(waRequest::get()))->id('task_id');
        $collection = new tasksCollection([$this->taskId], ['check_rights' => true]);
        $tasks = $collection->getTasks(tasksCollection::FIELDS_TO_GET, 0, 1);
        $task = reset($tasks);
        if (!$task || !tasksTaskconnectPluginTokens::allows($task, $restrictions)) {
            throw new waException('Task not found or unavailable.', 404);
        }
        tasksHelper::workupTasksForView($tasks);
        return tasksApiTaskDtoFactory::create(new tasksTask(reset($tasks)))->jsonSerialize()
            + tasksTaskconnectPluginFields::read($this->taskId);
    }

    private function downloadAttachment(array $restrictions): void
    {
        $id = (new tasksTaskconnectPluginInput(waRequest::get()))->id('id');
        $attachment = (new tasksAttachmentModel())->getById($id);
        $task = $attachment ? (new tasksTaskModel())->getById($attachment['task_id']) : null;
        if (!$task || !tasksTaskconnectPluginTokens::allows($task, $restrictions) || !(new tasksRights())->canViewTask($task)) {
            throw new waException('Attachment not found or unavailable.', 404);
        }
        $this->taskId = (int) $task['id'];
        $path = tasksHelper::getAttachPath($attachment);
        if (!is_file($path) || !is_readable($path)) {
            throw new waException('Attachment file not found.', 404);
        }
        wa()->getResponse()->addHeader('X-Content-Type-Options', 'nosniff');
        waFiles::readFile($path, $attachment['name'], false);
    }

    private function getTasks(string $action, array $params, array $restrictions): array
    {
        $input = new tasksTaskconnectPluginInput($params);
        $hash = $input->string('hash', $action === 'tasks.mine' ? 'inbox' : 'all', 4000);
        $hash = trim(ltrim($hash, '#'), '/');
        [$type, $value] = explode('/', $hash, 2) + [1 => ''];
        $allowed = $action === 'tasks.mine'
            ? ['inbox', 'outbox', 'favorites', 'hidden']
            : ['all', 'inbox', 'outbox', 'favorites', 'hidden', 'urgent', 'unassigned', 'assigned',
                'creator', 'contact', 'project', 'scope', 'number', 'status', 'tag', 'id', 'uuid', 'search'];
        if (!in_array($type, $allowed, true)) {
            throw new waException('Unknown task list hash.', 400);
        }
        $patterns = [
            'assigned' => '[1-9][0-9]{0,9}',
            'creator' => '[1-9][0-9]{0,9}',
            'contact' => '[1-9][0-9]{0,9}',
            'project' => '[1-9][0-9]{0,9}',
            'scope' => '[0-9]{1,10}|null',
            'number' => '[1-9][0-9]{0,9}\.[1-9][0-9]{0,9}',
            'status' => '-?[0-9]{1,10}|done|inprogress',
            'tag' => '[^/]+(?:/(?:any|all))?',
            'id' => '[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*',
            'uuid' => '[0-9a-fA-F-]{36}(?:,[0-9a-fA-F-]{36})*',
            'search' => '.+',
            'favorites' => 'unread|',
        ];
        if (!preg_match('~\A(?:' . ($patterns[$type] ?? '') . ')\z~s', $value)) {
            throw new waException('Invalid task list hash value.', 400);
        }
        $filters = $input->string('filters', '', 4000);
        $query = trim($input->string('q', '', 500));
        $defaultOrder = 'priority';
        if ($type === 'outbox') {
            $defaultOrder = 'oldest';
        } elseif ($type === 'status' && in_array($value, ['-1', 'done'], true)) {
            $defaultOrder = 'newest';
        }
        $order = $input->string('order', $defaultOrder, 16);
        if (!in_array($order, tasksCollection::ORDER_LIST, true)) {
            throw new waException('Unknown order.', 400);
        }

        return (new tasksTaskconnectPluginSelection())->getApiTasks(
            $hash,
            $filters,
            $query,
            $order,
            $input->integer('offset', 0, 0, 2147483647),
            $input->integer('limit', 50, 1, 200),
            $input->integer('since', 0, 0, 253402300799),
            $restrictions
        );
    }

    private function getPostData(): array
    {
        $type = strtolower(trim(explode(';', waRequest::server('CONTENT_TYPE', '', 'string'), 2)[0]));
        if ($type === 'application/json') {
            try {
                $data = json_decode(file_get_contents('php://input'), false, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new waException('Invalid JSON body.', 400);
            }
            if (!$data instanceof stdClass) {
                throw new waException('Expected a JSON object.', 400);
            }
            return (array) $data;
        }
        return waRequest::post();
    }

    private function export(string $method, array $restrictions): void
    {
        $params = $method === 'post' ? $this->getPostData() : waRequest::get();
        $number = $params['number'] ?? null;
        $batch = $method === 'post' ? ($params['numbers'] ?? null) : null;
        if ($batch !== null && ($number !== null || !is_string($batch) || strlen($batch) > 5000)) {
            throw new waException('Pass either number or a comma-separated numbers field.', 400);
        }
        $numbers = is_string($batch) ? array_values(array_unique(array_map('trim', explode(',', $batch)))) : [$number];
        if (count($numbers) > 200) {
            throw new waException('Request at most 200 task numbers at a time.', 400);
        }

        $byProject = [];
        foreach ($numbers as $number) {
            if (!is_string($number) || !preg_match('/\A([1-9][0-9]{0,9})\.([1-9][0-9]{0,9})\z/', $number, $parts)) {
                throw new waException('Pass task numbers in project.task format, for example 58.123.', 400);
            }
            $byProject[$parts[1]][] = $parts[2];
        }

        $model = new tasksTaskModel();
        $rights = new tasksRights();
        $taskIds = [];
        foreach ($byProject as $projectId => $projectNumbers) {
            $tasks = $model->getByField(['project_id' => $projectId, 'number' => $projectNumbers], true);
            $rights->extendTasksByRightsInfo($tasks, wa()->getUser()->getId());
            foreach ($tasks as $task) {
                if ($task['rights_info']['can_view'] && tasksTaskconnectPluginTokens::allows($task, $restrictions)) {
                    $taskIds[$projectId . '.' . $task['number']] = (int) $task['id'];
                }
            }
        }

        $ids = [];
        foreach ($numbers as $number) {
            if (!isset($taskIds[$number])) {
                throw new waException('At least one requested task was not found or is unavailable.', 404);
            }
            $ids[] = $taskIds[$number];
        }

        $single = count($ids) === 1;
        $this->taskId = $single ? $ids[0] : null;
        tasksTaskconnectPluginDownload::send(
            $ids,
            $single ? ['task_number' => $numbers[0]] : ['task_numbers' => $numbers],
            $single ? 'task-' . $numbers[0] . '.zip' : 'tasks-export.zip'
        );
    }

    private function authenticate(string|array|null $permission): array
    {
        $header = waRequest::server('HTTP_AUTHORIZATION', '', 'string');
        if (!$header && function_exists('getallheaders')) {
            $headers = array_change_key_case(getallheaders() ?: [], CASE_LOWER);
            $header = $headers['authorization'] ?? '';
        }

        $response = wa()->getResponse();
        if (!preg_match('/\ABearer[ \t]+([^\s,]{1,255})\z/i', trim($header), $parts)) {
            $response->addHeader('WWW-Authenticate', 'Bearer');
            throw new waException('Authorization: Bearer token is required.', 401);
        }

        $tokens = new tasksTaskconnectPluginTokens();
        $row = $tokens->findActive($parts[1]);
        if (!$row) {
            $response->addHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
            throw new waException('Invalid or expired access token.', 401);
        }

        $this->contactId = (int) $row['contact_id'];
        $user = new tasksTaskconnectPluginAuthUser($this->contactId);
        if ($user->get('is_user') <= 0 || !$user->getRights('tasks', 'backend')) {
            throw new waException('This token has no access to the Tasks app.', 403);
        }
        if ($permission !== null && !array_intersect((array) $permission, $row['permissions'])) {
            throw new waException('This operation is not allowed by the token.', 403);
        }
        if (!$tokens->consume($row)) {
            throw new waException('The token request limit has been reached.', 429);
        }

        wa()->setUser($user);
        wa()->setLocale($user->getLocale());
        return [$row['restrictions'], $row['permissions']];
    }

    private function audit(string $action, int $status): void
    {
        $event = [
            'contact_id' => $this->contactId,
            'action' => $action,
            'status' => $status,
            'task_id' => $this->taskId,
        ];
        waLog::log(json_encode($event), 'tasks/taskconnect-audit.log');
    }
}
