<?php

class tasksTaskconnectPluginSettingsDocumentationController extends waController
{
    public function execute()
    {
        if (!wa()->getUser()->isAdmin('tasks')) {
            throw new waRightsException('Access denied.', 403);
        }
        if (waRequest::method() !== 'get') {
            $this->getResponse()->addHeader('Allow', 'GET');
            throw new waException('Method not allowed.', 405);
        }

        [$filename, $type, $content] = match (waRequest::get('format')) {
            'openapi' => ['taskconnect-openapi.json', 'application/json', tasksTaskconnectPluginDocumentation::openApi()],
            'yaml' => ['taskconnect-openapi.yaml', 'application/yaml', tasksTaskconnectPluginDocumentation::openApiYaml()],
            'swagger' => ['taskconnect-swagger.html', 'text/html', tasksTaskconnectPluginDocumentation::swagger(true)],
            default => throw new waException('Unknown documentation format.', 400),
        };
        $this->getResponse()->addHeader('Cache-Control', 'private, no-store')
            ->addHeader('Content-Type', $type . '; charset=utf-8')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->sendHeaders();
        echo $content;
    }
}
