<?php

class tasksTaskconnectPluginSettingsRevokeEmployeeController extends waJsonController
{
    public function execute()
    {
        tasksTaskconnectPlugin::requireSettingsPost();

        $contactId = (new tasksTaskconnectPluginInput(waRequest::post()))->id('contact_id');
        $hash = waRequest::post('token_hash');
        if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
            throw new waException('Некорректный идентификатор токена.', 400);
        }

        $tokens = new tasksTaskconnectPluginTokens();
        $tokens->revoke($contactId, $hash);
        $viewerId = wa()->getUser()->getId();
        $this->response = [
            'tokens' => $tokens->getActiveForContact($viewerId),
            'employees' => $tokens->getEmployeeTokens($viewerId),
        ];
    }
}
