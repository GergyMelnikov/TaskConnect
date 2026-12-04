<?php

class tasksTaskconnectPluginSettingsRevokeController extends waJsonController
{
    public function execute()
    {
        tasksTaskconnectPlugin::requireSettingsPost();
        $hash = waRequest::post('token_hash', '', waRequest::TYPE_STRING);
        if (!preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
            $this->errors[] = 'Некорректный идентификатор токена.';
            return;
        }

        $tokens = new tasksTaskconnectPluginTokens();
        $contactId = wa()->getUser()->getId();
        $tokens->revoke($contactId, $hash);
        $this->response = ['tokens' => $tokens->getActiveForContact($contactId)];
    }
}
