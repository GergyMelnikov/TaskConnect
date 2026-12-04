<?php

class tasksTaskconnectPluginArchive
{
    /** The caller supplies task IDs selected under the current user's access rights. */
    public function write(string $path, array $ids, array $selection = []): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new waException('Не удалось создать ZIP-архив.');
        }

        $manifest = [
            'schema_version' => 1,
            'exported_at' => gmdate(DATE_ATOM),
            'selection' => $selection,
            'task_count' => 0,
            'tasks' => [],
            'unavailable_task_ids' => [],
        ];
        $index = ["# Экспорт задач\n"];
        $taskModel = new tasksTaskModel();
        $logModel = new tasksTaskLogModel();
        $attachmentModel = new tasksAttachmentModel();

        try {
            foreach (array_chunk($ids, 100) as $batch) {
                $tasks = $taskModel->getById($batch);
                $logs = $this->groupByTask($logModel->getByField('task_id', $batch, true));
                $attachments = $this->groupByTask($attachmentModel->getByField('task_id', $batch, true));

                foreach ($batch as $id) {
                    if (!isset($tasks[$id])) {
                        $manifest['unavailable_task_ids'][] = (int) $id;
                        continue;
                    }

                    $task = $tasks[$id];
                    $taskNumber = $task['project_id'] . '.' . $task['number'];
                    $directory = 'tasks/' . $taskNumber . '/';
                    $entry = [
                        'id' => (int) $id,
                        'project_id' => (int) $task['project_id'],
                        'number' => (int) $task['number'],
                        'task_number' => $taskNumber,
                        'title' => $task['name'],
                        'markdown' => $directory . 'task.md',
                        'json' => $directory . 'task.json',
                    ];
                    $this->writeTask($zip, $directory, $task, $logs[$id] ?? [], $attachments[$id] ?? []);
                    $manifest['tasks'][] = $entry;
                    $index[] = sprintf('- [#%s · %s](%s)', $entry['task_number'], $this->label($entry['title']), $entry['markdown']);
                }
            }

            $manifest['task_count'] = count($manifest['tasks']);
            array_splice($index, 1, 0, 'Задач в архиве: ' . $manifest['task_count'] . "\n");
            if ($manifest['unavailable_task_ids']) {
                $index[] = "\nНедоступные задачи: " . implode(', ', $manifest['unavailable_task_ids']);
            }
            $this->addText($zip, 'index.md', implode("\n", $index) . "\n");
            $this->addText($zip, 'manifest.json', $this->json($manifest));
        } finally {
            $closed = $zip->close();
        }

        if (!$closed) {
            throw new waException('Не удалось завершить запись ZIP-архива.');
        }
    }

    private function writeTask(ZipArchive $zip, string $directory, array $task, array $logs, array $attachments): void
    {
        $filesByLog = [];
        foreach ($attachments as $attachment) {
            $originalName = (string) $attachment['name'];
            $path = 'attachments/' . (int) $attachment['id'] . '/' . $this->safeFilename($originalName);
            $file = $this->addFile($zip, $directory, $path, tasksHelper::getAttachPath($attachment));
            $filesByLog[(int) $attachment['log_id']][] = $file + [
                'id' => (int) $attachment['id'],
                'original_name' => $originalName,
                'size' => (int) $attachment['size'],
            ];
        }

        $description = $this->message($zip, $directory, $task['text'], 0, $filesByLog[0] ?? []);
        unset($filesByLog[0]);

        usort($logs, static function ($a, $b) {
            return [$a['create_datetime'], (int) $a['id']] <=> [$b['create_datetime'], (int) $b['id']];
        });
        $history = [];
        foreach ($logs as $log) {
            $logId = (int) $log['id'];
            $history[] = [
                'id' => $logId,
                'action' => $log['action'],
                'author_id' => (int) $log['contact_id'],
                'created_at' => $log['create_datetime'],
                'before_status_id' => $log['before_status_id'],
                'after_status_id' => $log['after_status_id'],
                'assigned_contact_id' => $log['assigned_contact_id'],
            ] + $this->message($zip, $directory, $log['text'], $logId, $filesByLog[$logId] ?? []);
            unset($filesByLog[$logId]);
        }

        $data = array_intersect_key($task, array_flip([
            'id', 'project_id', 'number', 'name', 'status_id', 'priority', 'parent_id',
            'milestone_id', 'create_contact_id', 'assigned_contact_id', 'create_datetime', 'update_datetime', 'due_date',
        ]));
        $data['task_number'] = $task['project_id'] . '.' . $task['number'];
        $data['description'] = $description;
        $data['history'] = $history;
        $data['unlinked_attachments'] = (object) $filesByLog;
        $this->addText($zip, $directory . 'task.json', $this->json($data));

        $md = [
            sprintf('# #%s · %s', $data['task_number'], $this->label($task['name'])),
            '',
            sprintf('ID задачи: %d · Проект: %d · Статус: %d', $task['id'], $task['project_id'], $task['status_id']),
            sprintf('Создана: %s · Обновлена: %s', $task['create_datetime'], $task['update_datetime']),
            sprintf('Автор: %d · Исполнитель: %s · Дедлайн: %s', $task['create_contact_id'], $task['assigned_contact_id'] ?: '—', $task['due_date'] ?: '—'),
            '',
            '## Описание',
            '',
            $this->messageMarkdown($description),
        ];
        if ($history) {
            $md[] = '## Обсуждение и история';
            foreach ($history as $log) {
                $md[] = sprintf("\n### %s · %s · автор %d · запись %d\n",
                    $log['created_at'], $this->label($log['action'] ?: 'Запись'), $log['author_id'], $log['id']
                );
                $md[] = $this->messageMarkdown($log);
            }
        }
        foreach ($filesByLog as $logId => $files) {
            $md[] = "## Вложения к недоступной записи $logId\n";
            $md[] = $this->messageMarkdown(['text' => '', 'attachments' => $files]);
        }
        $this->addText($zip, $directory . 'task.md', implode("\n", $md) . "\n");
    }

    private function message(ZipArchive $zip, string $directory, string $source, int $logId, array $files): array
    {
        $text = $source;
        $html = strpos($source, '![') !== false ? (new tasksParsedown())->text($source) : $source;
        if (preg_match('~<(?:img|p|div|br|a|blockquote|ul|ol|li|span|b|strong|pre|em|table|h[1-6])\b~i', $html)) {
            $doc = new DOMDocument();
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $imageRoot = parse_url(wa()->getDataUrl('img/', true, 'tasks'), PHP_URL_PATH);
            foreach ($doc->getElementsByTagName('img') as $image) {
                $src = $image->getAttribute('src');
                $alt = trim($image->getAttribute('alt') ?: $image->getAttribute('title'));
                if ($src === '') {
                    continue;
                }

                $imagePath = parse_url($src, PHP_URL_PATH);
                $name = '';
                $local = $imageRoot && is_string($imagePath) && strpos($imagePath, $imageRoot) === 0;
                $relative = $local ? substr($imagePath, strlen($imageRoot)) : '';
                if (preg_match('~^([a-z0-9]{2})/([a-f0-9-]{36})/([^/]+)$~iD', $relative, $parts)
                    && $parts[1] === substr($parts[2], 0, 2)) {
                    $name = rawurldecode($parts[3]);
                }
                if ($name !== '' && $name[0] !== '.' && $name === $this->safeFilename($name)) {
                    $uuid = $parts[2];
                    $path = 'inline/' . $logId . '/' . $uuid . '/' . $name;
                    $local = tasksHelper::getRedactorImagesDataPath($uuid) . $name;
                    $file = $this->addFile($zip, $directory, $path, $local);
                } else {
                    $file = ['path' => null, 'status' => 'external_or_unrecognized'];
                }
                $files[] = $file + [
                    'original_name' => $name ?: 'Встроенное изображение',
                    'source_url' => $src,
                    'caption' => $alt !== '' ? $alt : null,
                ];
            }
            $text = preg_replace('~<\s*(?:br\b[^>]*|/\s*(?:p|div|li|tr|blockquote|pre|h[1-6])\s*)>~i', "\n", $html);
            $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return ['text' => $text, 'source' => $source, 'attachments' => $files];
    }

    private function messageMarkdown(array $message): string
    {
        $lines = [];
        if ($message['text'] !== '') {
            foreach (preg_split('/\R/u', $message['text']) as $line) {
                $lines[] = '> ' . strtr($line, ['<' => '&lt;', '>' => '&gt;']);
            }
        }
        if ($message['attachments']) {
            $lines[] = '';
            $lines[] = '**Вложения к этому сообщению**';
            $lines[] = '';
        }
        foreach ($message['attachments'] as $file) {
            $label = $this->label($file['original_name']);
            if ($file['path'] !== null) {
                $url = implode('/', array_map('rawurlencode', explode('/', $file['path'])));
                $label = "[$label]($url)";
            } elseif ($file['status'] === 'missing') {
                $label .= ' (файл отсутствует на сервере)';
            } else {
                $label .= ' (исходный адрес изображения указан в JSON)';
            }
            if (!empty($file['caption'])) {
                $label .= ' — ' . $this->label($file['caption']);
            }
            $lines[] = '- ' . $label;
        }

        return implode("\n", $lines) . "\n";
    }

    private function groupByTask(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['task_id']][] = $row;
        }

        return $grouped;
    }

    private function safeFilename(string $name): string
    {
        $name = preg_replace('~[\x00-\x1f<>:"/\\\\|?*]~u', '_', $name);
        $name = rtrim($name, ". ");
        if ($name === '' || preg_match('~^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)~i', $name)) {
            $name = '_' . $name;
        }

        return $name;
    }

    private function label(string $text): string
    {
        return strtr(str_replace(["\r", "\n"], ' ', $text), [
            '\\' => '\\\\', '[' => '\\[', ']' => '\\]', '<' => '&lt;', '>' => '&gt;',
        ]);
    }

    private function addFile(ZipArchive $zip, string $directory, string $path, string $local): array
    {
        if (!is_file($local) || !is_readable($local)) {
            return ['path' => null, 'status' => 'missing'];
        }
        if ($zip->locateName($directory . $path) === false && !$zip->addFile($local, $directory . $path)) {
            throw new waException('Не удалось добавить вложение в ZIP.');
        }

        return ['path' => $path, 'status' => 'included'];
    }

    private function addText(ZipArchive $zip, string $path, string $text): void
    {
        if (!$zip->addFromString($path, $text)) {
            throw new waException('Не удалось добавить текст в ZIP.');
        }
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) . "\n";
    }
}
