<?php

class tasksTaskconnectPluginTaskconnectapiIndexController extends waController
{
    public function execute()
    {
        $this->getResponse()->addHeader('Cache-Control', 'private, no-store');
        $operation = waRequest::param('operation', '', waRequest::TYPE_STRING);
        $root = dirname(__DIR__, 2);

        try {
            if ($operation === 'swagger.html' || $operation === 'openapi.json') {
                if (waRequest::method() !== 'get') {
                    $this->getResponse()->addHeader('Allow', 'GET');
                    throw new waException('Method not allowed.', 405);
                }
                $content = file_get_contents($root . '/' . $operation);
                $type = 'text/html';
                if ($operation === 'openapi.json') {
                    $spec = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
                    $spec['servers'][0]['url'] = tasksTaskconnectPluginApi::endpoint();
                    $content = json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $type = 'application/json';
                }
                $this->getResponse()->addHeader('Content-Type', $type . '; charset=utf-8')->sendHeaders();
                echo $content;
                return;
            }
            wa('webasyst');
            (new tasksTaskconnectPluginApi())->execute($operation);
        } catch (Throwable $e) {
            $status = (int) $e->getCode();
            if (!$e instanceof waException || !in_array($status, [400, 401, 403, 404, 405, 409, 416, 429], true)) {
                waLog::log($e->getMessage(), 'tasks/taskconnect-api.log');
                $status = 500;
            }
            $this->getResponse()->setStatus($status)
                ->addHeader('Content-Type', 'application/json; charset=utf-8')->sendHeaders();
            echo json_encode(['error' => $status === 500 ? 'TaskConnect request failed.' : $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
}
