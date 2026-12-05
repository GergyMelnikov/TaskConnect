<?php

class tasksTaskconnectPluginSettingsIssueController extends waJsonController
{
    public function execute()
    {
        tasksTaskconnectPlugin::requireSettingsPost();

        $permanent = waRequest::post('permanent', '0', waRequest::TYPE_STRING) === '1';
        $minutes = waRequest::post('minutes', '', waRequest::TYPE_STRING);
        if (!$permanent && (!ctype_digit($minutes) || (int) $minutes < 1 || (int) $minutes > tasksTaskconnectPluginTokens::MAX_MINUTES)) {
            $this->errors[] = 'Укажите срок от 1 до 525 600 минут.';
            return;
        }
        $limit = waRequest::post('request_limit', '', waRequest::TYPE_STRING);
        if ($limit !== '' && (!ctype_digit($limit) || (int) $limit < 1 || (int) $limit > tasksTaskconnectPluginTokens::MAX_REQUESTS)) {
            $this->errors[] = 'Укажите лимит от 1 до 1 000 000 запросов или оставьте поле пустым.';
            return;
        }

        $restrictions = [];
        foreach (tasksTaskconnectPluginTokens::FILTERS as $field => $label) {
            $value = waRequest::post($field, '', waRequest::TYPE_STRING);
            if ($value !== '') {
                if (!preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $value)) {
                    $this->errors[] = 'Некорректное ограничение: ' . $label;
                    return;
                }
                $restrictions[$field] = array_values(array_unique(array_map('intval', explode(',', $value))));
            }
        }

        $permissions = waRequest::post('permissions', ['read']);
        if (!is_array($permissions) || !$permissions) {
            $this->errors[] = 'Выберите хотя бы одно разрешение.';
            return;
        }
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !isset(tasksTaskconnectPluginTokens::PERMISSIONS[$permission])) {
                $this->errors[] = 'Некорректное разрешение токена.';
                return;
            }
        }

        $tokens = new tasksTaskconnectPluginTokens();
        $contactId = wa()->getUser()->getId();
        $this->response = $tokens->issue(
            $contactId,
            $permanent ? null : (int) $minutes,
            $limit === '' ? null : (int) $limit,
            $restrictions,
            array_values(array_unique($permissions))
        );
        $this->response['tokens'] = $tokens->getActiveForContact($contactId);
    }
}
