<?php

class tasksTaskconnectPluginSettingsAction extends waViewAction
{
    public function execute()
    {
        if (!wa()->getUser()->isAdmin('tasks')) {
            throw new waRightsException('Access denied.', 403);
        }

        $projects = (new tasksProjectModel())->select('id, name')->order('name')->fetchAll('id', true);
        $scopes = (new tasksMilestoneModel())->select('id, project_id, name')->order('name')->fetchAll();
        $scopeNames = [];
        foreach ($scopes as $scope) {
            $scopeNames[$scope['id']] = ($projects[$scope['project_id']] ?? $scope['project_id']) . ' / ' . $scope['name'];
        }

        $contactIds = (new tasksTaskModel())->select('DISTINCT assigned_contact_id')
            ->where('assigned_contact_id > 0')->fetchAll();
        $contacts = (new waContactModel())->getName(array_column($contactIds, 'assigned_contact_id'));
        asort($contacts);

        $tokens = new tasksTaskconnectPluginTokens();
        $contactId = wa()->getUser()->getId();
        wa()->getResponse()->addHeader('Cache-Control', 'private, no-store');
        $this->view->assign([
            'token_csrf' => tasksTaskconnectPlugin::getFormToken(),
            'tokens_json' => json_encode($tokens->getActiveForContact($contactId), JSON_INVALID_UTF8_SUBSTITUTE),
            'employee_tokens_json' => json_encode($tokens->getEmployeeTokens($contactId), JSON_INVALID_UTF8_SUBSTITUTE),
            'endpoint' => tasksTaskconnectPluginApi::endpoint(),
            'token_labels' => tasksTaskconnectPluginTokens::FILTERS,
            'permission_labels' => tasksTaskconnectPluginTokens::PERMISSIONS,
            'token_options' => [
                'project_id' => $projects,
                'milestone_id' => $scopeNames,
                'assigned_contact_id' => $contacts,
            ],
        ]);
        $this->setTemplate(wa()->getAppPath('plugins/taskconnect/templates/Settings.html', 'tasks'));
    }
}
