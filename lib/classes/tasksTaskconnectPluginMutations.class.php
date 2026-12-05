<?php

class tasksTaskconnectPluginMutations
{
    public function execute(string $action, array $params, array $restrictions, ?int &$taskId, array $permissions)
    {
        $input = new tasksTaskconnectPluginInput($params);
        if (in_array($action, ['tasks.create', 'tasks.update', 'comments.create', 'comments.update'], true)) {
            return tasksTaskconnectPluginAttachments::withPending(
                $input,
                function (?string $filesHash) use ($action, $input, $restrictions, &$taskId, $permissions) {
                    return $this->save($action, $input, $restrictions, $taskId, $permissions, $filesHash);
                }
            );
        }
        return $this->save($action, $input, $restrictions, $taskId, $permissions, null);
    }

    private function save(string $action, tasksTaskconnectPluginInput $input, array $restrictions, ?int &$taskId, array $permissions, ?string $filesHash)
    {
        try {
            if ($action === 'tasks.create') {
                return $this->create($input, $restrictions, $taskId, $filesHash);
            }

            $comment = null;
            if ($action === 'comments.update' || $action === 'comments.delete') {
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

            if ($action === 'tasks.update') {
                $permission = (int) $task['assigned_contact_id'] === (int) wa()->getUser()->getId()
                    ? 'edit_task' : 'edit_other_task';
                if (!in_array($permission, $permissions, true) || !$rights->canEditTask($task)) {
                    throw new waException('You cannot edit this task.', 403);
                }
                return $this->update($input, $task, $restrictions, $filesHash);
            }

            if ($comment) {
                if ((int) $comment['contact_id'] !== (int) wa()->getUser()->getId()) {
                    throw new waException('You can modify only your own comments.', 403);
                }
                if ($action === 'comments.delete') {
                    if (!$rights->canDeleteLogItem($comment)) {
                        throw new waException('You cannot delete this comment.', 403);
                    }
                    return $this->deleteComment($taskId, (int) $comment['id']);
                }
                if (!$rights->canEditLogItem($comment)) {
                    throw new waException('You cannot edit this comment.', 403);
                }
                if ($comment['is_empty']) {
                    throw new waException('This empty comment cannot be edited.', 409);
                }
                $commentId = (int) $comment['id'];
                $files = tasksTaskconnectPluginAttachments::forRemoval($input, $taskId, $commentId);
                $text = $input->string('text', (string) $comment['text'], 200000);
                if (trim($text) === '' && count($files) >= $comment['attachments_count']) {
                    if ($filesHash === null) {
                        throw new waException('A comment needs text or an attachment.', 400);
                    }
                    $attachments = new tasksAttachmentModel();
                    $attachments->addAttachmentsByHash($taskId, $commentId, $filesHash);
                    if ($attachments->countByLogId($commentId) <= count($files)) {
                        throw new waException('Could not attach a file to the comment.', 500);
                    }
                    $filesHash = null;
                }
                $log = (new tasksApiCommentUpdateHandler())->update(new tasksApiCommentUpdateRequest(
                    $commentId,
                    $text,
                    $filesHash
                ));
                if ($log) {
                    tasksTaskconnectPluginAttachments::remove($files);
                }
            } elseif ($action === 'comments.create') {
                $log = (new tasksApiCommentAddHandler())->add(new tasksApiCommentAddRequest(
                    $taskId,
                    $filesHash === null ? $input->requiredText('text', 200000) : $input->string('text', '', 200000),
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
        } catch (tasksAccessException | waRightsException $e) {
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
        $name = $this->name($input);
        if (!tasksTaskconnectPluginTokens::allows([
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
            'assigned_contact_id' => $assigneeId,
        ], $restrictions)) {
            throw new waException('Task is outside this token scope.', 403);
        }

        $this->checkProject($projectId);
        $this->checkMilestone($milestoneId, $projectId);
        if ($assigneeId) {
            $this->checkAssignee($assigneeId, $projectId);
        }

        $statusId = $input->integer('status_id', tasksStatusModel::STATUS_OPEN_ID, tasksStatusModel::STATUS_CLOSED_ID);
        $this->checkStatus($statusId, $projectId);
        $due = $this->dueDate($input);
        $fields = tasksTaskconnectPluginFields::prepare($input);
        $row = (new tasksTaskModel())->add([
            'name' => $name,
            'create_contact_id' => wa()->getUser()->getId(),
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
        tasksTaskconnectPluginFields::save($taskId, $fields);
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

    private function update(tasksTaskconnectPluginInput $input, array $task, array $restrictions, ?string $filesHash): array
    {
        if ($input->has('assigned_contact_id')) {
            throw new waException('Use tasks.assign to change the assignee.', 400);
        }
        $id = (int) $task['id'];
        $oldProjectId = (int) $task['project_id'];
        $projectId = $input->integer('project_id', $oldProjectId);
        $projectChanged = $projectId !== $oldProjectId;
        $milestoneId = $input->has('milestone_id') ? $input->integer('milestone_id') : ($task['milestone_id'] ?: null);
        $assigneeId = $task['assigned_contact_id'] ?: null;
        $statusId = $input->integer('status_id', (int) $task['status_id'], tasksStatusModel::STATUS_CLOSED_ID);
        if (!tasksTaskconnectPluginTokens::allows(array_replace($task, [
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
        ]), $restrictions)) {
            throw new waException('Updated task is outside this token scope.', 403);
        }
        $this->checkProject($projectId);
        if ($projectChanged || $input->has('milestone_id')) {
            $this->checkMilestone($milestoneId, $projectId);
        }
        if ($projectChanged || $input->has('status_id')) {
            $this->checkStatus($statusId, $projectId);
        }
        if ($projectChanged && $assigneeId) {
            $this->checkAssignee($assigneeId, $projectId);
        }
        $fields = tasksTaskconnectPluginFields::prepare($input, $id);
        $files = tasksTaskconnectPluginAttachments::forRemoval($input, $id, null);
        $updated = (new tasksApiTasksUpdateHandler())->update(new tasksApiTasksUpdateRequest(
            $id,
            $input->has('name') ? $this->name($input) : $task['name'],
            $input->string('text', (string) $task['text'], 200000),
            $assigneeId,
            $projectId,
            $milestoneId,
            $input->integer('priority', (int) $task['priority'], -128, 127),
            $statusId,
            (int) $task['hidden_timestamp'],
            $this->dueDate($input, $task['due_date']),
            $filesHash,
            array_keys($files)
        ));
        tasksTaskconnectPluginFields::save($id, $fields);
        return ['id' => $id, 'number' => $updated->getProjectId() . '.' . $updated->getNumber()];
    }

    private function deleteComment(int $taskId, int $commentId): array
    {
        $logs = new tasksTaskLogModel();
        $files = (new tasksAttachmentModel())->getByLogId($commentId);
        $logs->deleteByField([
            'id' => $commentId,
            'task_id' => $taskId,
            'contact_id' => wa()->getUser()->getId(),
            'action' => tasksTaskLogModel::ACTION_TYPE_COMMENT,
        ]);
        (new tasksTaskLogParamsModel())->deleteByField(['task_id' => $taskId, 'log_id' => $commentId]);
        $latest = $logs->select('id')->where('task_id = i:task AND action = s:action', [
            'task' => $taskId,
            'action' => tasksTaskLogModel::ACTION_TYPE_COMMENT,
        ])->order('id DESC')->limit(1)->fetchField();
        (new tasksTaskModel())->updateByField(['id' => $taskId, 'comment_log_id' => $commentId], [
            'comment_log_id' => $latest ?: null,
        ]);
        tasksTaskconnectPluginAttachments::remove($files ?? []);
        return ['id' => $commentId, 'deleted' => true];
    }

    private function name(tasksTaskconnectPluginInput $input): string
    {
        $name = $input->requiredText('name', 992);
        if (mb_strlen($name) > 248) {
            throw new waException('Task name must be at most 248 characters.', 400);
        }
        return $name;
    }

    private function dueDate(tasksTaskconnectPluginInput $input, ?string $current = null): ?DateTimeImmutable
    {
        $date = $input->string('due_date', $input->has('due_date') ? '' : ($current ?? ''), 10);
        if ($date === '') {
            return null;
        }
        $due = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if (!$due || $due->format('Y-m-d') !== $date) {
            throw new waException('Expected due_date in YYYY-MM-DD format.', 400);
        }
        return $due;
    }

    private function checkProject(int $projectId): void
    {
        $project = (new tasksProjectModel())->getById($projectId);
        if (!$project || !tsks()->getRightResolver()->contactCanAccessToProject(wa()->getUser(), $projectId)) {
            throw new waException('Project not found or unavailable.', 404);
        }
        if (!empty($project['archive_datetime'])) {
            throw new waException('Project is archived.', 409);
        }
    }

    private function checkMilestone(?int $milestoneId, int $projectId): void
    {
        if ($milestoneId && !isset((new tasksMilestoneProjectsModel())->getMilestonesByProjectId($projectId)[$milestoneId])) {
            throw new waException('Active milestone not found in this project.', 400);
        }
    }

    private function checkStatus(int $statusId, int $projectId): void
    {
        if (!isset(tasksHelper::getStatuses($projectId)[$statusId])) {
            throw new waException('Status not found in this project.', 400);
        }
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
