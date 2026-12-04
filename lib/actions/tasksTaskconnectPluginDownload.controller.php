<?php

class tasksTaskconnectPluginDownloadController extends waController
{
    public function execute()
    {
        if (waRequest::method() !== 'post') {
            throw new waException('Для выгрузки используйте кнопку «Скачать ZIP».', 405);
        }
        tasksTaskconnectPlugin::requireAdminForm(
            'Выгрузка доступна администраторам приложения «Задачи».',
            'Обновите список задач и повторите выгрузку.'
        );
        $selection = [
            'hash' => waRequest::post('hash', '', waRequest::TYPE_STRING),
            'filters' => waRequest::post('filters', '', waRequest::TYPE_STRING),
            'order' => waRequest::post('order', '', waRequest::TYPE_STRING),
        ];

        wa()->getStorage()->close();
        $selectedIds = waRequest::post('selected_ids', '');
        if (!is_string($selectedIds) || ($selectedIds !== '' && !preg_match('/\A[1-9][0-9]*(?:,[1-9][0-9]*)*\z/', $selectedIds))) {
            throw new waException('Некорректный список выбранных задач.', 400);
        }

        $selector = new tasksTaskconnectPluginSelection();
        if ($selectedIds !== '') {
            $selection['selected_ids'] = array_values(array_unique(array_map('intval', explode(',', $selectedIds))));
            $ids = $selector->getExportTaskIds('id/' . implode(',', $selection['selected_ids']), '', '');
        } else {
            $ids = $selector->getExportTaskIds($selection['hash'], $selection['filters'], $selection['order']);
        }
        tasksTaskconnectPluginDownload::send($ids, $selection, 'tasks-' . gmdate('Ymd-His') . '.zip');
    }
}
