<?php

class tasksTaskconnectPluginMutations
{
    public function execute(string $action, array $params, array $restrictions, ?int &$taskId)
    {
        $input = new tasksTaskconnectPluginInput($params);
        if ($action === 'tasks.create' || $action === 'comments.create') {
            return tasksTaskconnectPluginAttachments::withPending(
                $input,
                function (?string $filesHash) use ($action, $input, $restrictions, &$taskId) {
                    return $this->save($action, $input, $restrictions, $taskId, $filesHash);
                }
            );
        }
        return $this->save($action, $input, $restrictions, $taskId, null);
    }

    private function save(string $action, tasksTaskconnectPluginInput $input, array $restrictions, ?int &$taskId, ?string $filesHash)
    {
        try {
            if ($action === 'tasks.create') {
                return $this->create($input, $restrictions, $taskId, $filesHash);
            }

            $comment = null;
            if ($action === 'comments.update') {
                $comment = (new tasksTaskLogModel())->getComment($input->id('id'));
                if (!$comment) {
                    throw new waException('Comment not found.', 404);
                }
            }

            $taskId = $comment ? (int) $comment['task_id'] : $input->id('task_id');
            $task = (new tasksTaskModel())->getById($taskId);
            $rights = new tasksRights();
            if (!$task || !tasksTaskconnectPluginTokens::allows($task, $restrictions) || !$rights->canViewTask($task)) {
                throw new waException('Task not found or unavailable.', 404);
            }

            if ($comment) {
                if ((int) $comment['contact_id'] !== wa()->getUser()->getId()) {
                    throw new waException('You can edit only your own comments.', 403);
                }
                if ($comment['is_empty']) {
                    throw new waException('This empty comment cannot be edited.', 409);
                }
                $log = (new tasksApiCommentUpdateHandler())->update(new tasksApiCommentUpdateRequest(
                    (int) $comment['id'],
                    $input->requiredText('text', 200000),
                    null
                ));
            } elseif ($action === 'comments.create') {
                $log = (new tasksApiCommentAddHandler())->add(new tasksApiCommentAddRequest(
                    $taskId,
                    $input->requiredText('text', 200000),
                    $filesHash
                ));
            } else {
                $log = $this->forward($input, $task, $rights, $restrictions);
            }
            if (!$log) {
                throw new waException('Comment not found.', 404);
            }
            return tasksApiLogDtoFactory::createFromArrayWithAttachmentsFetch($log);
        } catch (tasksResourceNotFoundException $e) {
            throw new waException($e->getMessage(), 404, $e);
        } catch (tasksAccessException $e) {
            throw new waException('Access denied.', 403, $e);
        } catch (tasksValidateException | tasksValidationException $e) {
            throw new waException($e->getMessage(), 400, $e);
        }
    }

    private function create(tasksTaskconnectPluginInput $input, array $restrictions, ?int &$taskId, ?string $filesHash): array
    {
        $projectId = $input->id('project_id');
        $milestoneId = $input->integer('milestone_id');
        $assigneeId = $input->integer('assigned_contact_id');
        $name = $input->requiredText('name', 992);
        if (mb_strlen($name) > 248) {
            throw new waException('Task name must be at most 248 characters.', 400);
        }
        if (!tasksTaskconnectPluginTokens::allows([
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
            'assigned_contact_id' => $assigneeId,
        ], $restrictions)) {
            throw new waException('Task is outside this token scope.', 403);
        }

        $user = wa()->getUser();
        $project = (new tasksProjectModel())->getById($projectId);
        if (!$project || !tsks()->getRightResolver()->contactCanAccessToProject($user, $projectId)) {
            throw new waException('Project not found or unavailable.', 404);
        }
        if (!empty($project['archive_datetime'])) {
            throw new waException('Project is archived.', 409);
        }
        if ($milestoneId && !isset((new tasksMilestoneProjectsModel())->getMilestonesByProjectId($projectId)[$milestoneId])) {
            throw new waException('Active milestone not found in this project.', 400);
        }
        if ($assigneeId) {
            $this->checkAssignee($assigneeId, $projectId);
        }

        $statusId = $input->integer('status_id', tasksStatusModel::STATUS_OPEN_ID, 0);
        if (!isset(tasksHelper::getStatuses($projectId)[$statusId])) {
            throw new waException('Status not found in this project.', 400);
        }
        $date = $input->string('due_date', '', 10);
        $due = $date === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($date !== '' && (!$due || $due->format('Y-m-d') !== $date)) {
            throw new waException('Expected due_date in YYYY-MM-DD format.', 400);
        }

        // The web model inserts a new row and retries a conflicting project number.
        $row = (new tasksTaskModel())->add([
            'name' => $name,
            'create_contact_id' => $user->getId(),
            'text' => $input->string('text', '', 200000),
            'assigned_contact_id' => $assigneeId,
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
            'priority' => $input->integer('priority', 0, -128, 127),
            'status_id' => $statusId,
            'due_date' => $due ? $due->format('Y-m-d') : null,
            'uuid' => tasksUuid4::generate(),
        ]);
        if (!$row) {
            throw new waException('Task could not be created.', 500);
        }

        $taskId = (int) $row['id'];
        if ($filesHash !== null) {
            (new tasksAttachmentModel())->addAttachmentsByHash($taskId, null, $filesHash);
        }
        $task = tsks()->getEntityFactory(tasksTask2::class)->createNewWithData($row);
        (new tasksTagSaveHandler())->handle($task);
        (new tasksRelationsSaveHandler())->handle($task);
        (new tasksLogItemHandler())->log($task, null, tasksTaskLogModel::ACTION_TYPE_ADD);
        (new tasksWaLogManager())->lodAdd($task);
        (new tasksEventTriggerHandler())->triggerAdd($task);
        if ($assigneeId) {
            (new tasksNotificationsSender($task->toArray(), ['new', 'mention']))->send();
        }

        return ['id' => $taskId, 'number' => $projectId . '.' . $row['number']];
    }

    private function forward(tasksTaskconnectPluginInput $input, array $task, tasksRights $rights, array $restrictions): array
    {
        $userId = wa()->getUser()->getId();
        if ((int) $task['assigned_contact_id'] !== $userId && !$rights->canEditTask($task)) {
            throw new waException('You cannot reassign this task.', 403);
        }
        $assigneeId = $input->id('assigned_contact_id');
        $updated = array_replace($task, ['assigned_contact_id' => $assigneeId]);
        if (!tasksTaskconnectPluginTokens::allows($updated, $restrictions)) {
            throw new waException('Assignee is outside this token scope.', 403);
        }
        $this->checkAssignee($assigneeId, (int) $task['project_id']);

        return (new tasksApiTasksActionHandler())->action(new tasksApiTasksActionRequest(
            (int) $task['id'],
            tasksTaskLogModel::ACTION_TYPE_FORWARD,
            $input->string('text', '', 200000),
            null,
            $assigneeId,
            null
        ));
    }

    private function checkAssignee(int $id, int $projectId): void
    {
        $row = (new waContactModel())->getById($id);
        $contact = new waContact($id);
        if (!$row || $row['is_user'] <= 0 || !$contact->getRights('tasks', 'backend')
            || !tsks()->getRightResolver()->contactCanAccessToProject($contact, $projectId)) {
            throw new waException('Assignee has no access to this project.', 400);
        }
    }
}
