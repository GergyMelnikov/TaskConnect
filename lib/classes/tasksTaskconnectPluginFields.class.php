<?php

class tasksTaskconnectPluginFields
{
    public static function types(): array
    {
        $types = [];
        foreach ((new tasksTaskTypesModel())->getTypes() as $row) {
            $types[$row['id']] = ['id' => (string) $row['id'], 'name' => $row['name'], 'color' => $row['color'], 'fields' => []];
        }
        $links = (new tasksTypeFieldModel())->get();
        foreach ((new tasksFieldModel())->getAll() as $row) {
            $control = $row['control'];
            $field = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'control' => $control,
                'value_type' => $control === 'checkbox' ? 'boolean' : 'string',
                'required' => !empty($row['data']['required']),
                'options' => in_array($control, ['radio', 'select'], true)
                    ? array_map('strval', array_values((array) ($row['data']['values'] ?? []))) : [],
            ];
            foreach ($links[$field['id']] ?? [] as $typeId) {
                if (isset($types[$typeId])) {
                    $types[$typeId]['fields'][] = $field;
                }
            }
        }
        return $types;
    }

    public static function read(int $taskId): array
    {
        $type = (new tasksTaskExtModel())->getById($taskId)['type'] ?? null;
        $values = (new tasksFieldDataModel())->getData($taskId);
        if ($values) {
            foreach (self::types()[$type]['fields'] ?? [] as $field) {
                if ($field['control'] === 'checkbox' && isset($values[$field['id']])) {
                    $values[$field['id']] = $values[$field['id']] !== '';
                }
            }
        }
        return ['type_id' => $type, 'fields' => (object) $values];
    }

    public static function prepare(tasksTaskconnectPluginInput $input, ?int $taskId = null): ?array
    {
        if (!$input->has('type_id') && !$input->has('fields')) {
            return null;
        }
        $ext = $taskId ? (new tasksTaskExtModel())->getById($taskId) : null;
        $previousType = $ext['type'] ?? null;
        $type = $input->has('type_id') ? $input->string('type_id', '', 32) : $previousType;
        $types = self::types();
        if ($type !== null && $type !== '' && !isset($types[$type])) {
            throw new waException('Task type not found.', 400);
        }
        $submitted = $input->value('fields');
        if ($submitted instanceof stdClass) {
            $submitted = (array) $submitted;
        } elseif ($submitted !== null && !is_array($submitted)) {
            throw new waException('Expected fields keyed by field ID.', 400);
        }
        $fields = array_column($types[$type]['fields'] ?? [], null, 'id');
        if (array_diff_key($submitted ?? [], $fields)) {
            throw new waException('Field does not belong to this task type.', 400);
        }
        $values = $taskId && $type === $previousType
            ? array_intersect_key((new tasksFieldDataModel())->getData($taskId), $fields) : [];
        foreach ($fields as $id => $field) {
            if (array_key_exists($id, $submitted ?? [])) {
                $value = self::normalize($field, $submitted[$id]);
                if ($value === '') {
                    unset($values[$id]);
                } else {
                    $values[$id] = $value;
                }
            }
            if ($field['required'] && (!isset($values[$id]) || trim($values[$id]) === '')) {
                throw new waException("Field $id is required.", 400);
            }
        }
        return [$type === '' ? null : $type, $values, $ext ?: []];
    }

    private static function normalize(array $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $valid = is_string($value) && strlen($value) <= 65535 && preg_match('//u', $value);
        if ($field['control'] === 'checkbox') {
            if (in_array($value, [true, 1, '1', 'true', $field['name']], true)) {
                return $field['name'];
            }
            if (in_array($value, [false, 0, '0', 'false'], true)) {
                return '';
            }
            $valid = false;
        } elseif ($valid) {
            $valid = match ($field['control']) {
                'radio', 'select' => in_array($value, $field['options'], true),
                'color' => preg_match('/\A#[0-9a-f]{6}\z/i', $value),
                'date' => (DateTimeImmutable::createFromFormat('!Y-m-d', str_replace("\0", '', $value)) ?: null)?->format('Y-m-d') === $value,
                'time' => preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $value),
                default => true,
            };
        }
        if (!$valid) {
            throw new waException("Invalid value for field {$field['id']}.", 400);
        }
        return $value;
    }

    public static function save(int $taskId, ?array $data): void
    {
        if ($data === null) {
            return;
        }
        [$type, $values, $ext] = $data;
        if ($type !== ($ext['type'] ?? null)) {
            (new tasksTaskExtModel())->save(['task_id' => $taskId, 'type' => $type] + $ext);
        }
        $model = new tasksFieldDataModel();
        if ($values) {
            $model->save($taskId, $values);
        } else {
            $model->deleteByField('task_id', $taskId);
        }
    }
}
