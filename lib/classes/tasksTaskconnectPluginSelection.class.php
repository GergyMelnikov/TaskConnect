<?php

require_once wa()->getAppPath('lib/actions/tasks/tasksTasks.action.php', 'tasks');

class tasksTaskconnectPluginSelection extends tasksTasksAction
{
    public function getExportTaskIds(string $hash, string $filters, string $order): array
    {
        $collection = new tasksCollection($hash, ['check_rights' => true]);
        $this->applyFilters($collection, $filters);
        $this->applyOrder($collection, $order);

        // Fix the list membership before reading descriptions and files in batches.
        return array_keys($collection->getTasks('id', 0, PHP_INT_MAX));
    }

    public function getApiTasks(string $hash, string $filters, string $query, string $order, int $offset, int $limit, int $since, array $restrictions): array
    {
        $collection = new tasksCollection($hash, ['check_rights' => true]);
        $this->applyApiFilters($collection, $filters, $query);
        $this->applySince($collection, $since);
        $this->applyOrder($collection, $order);
        foreach (array_intersect_key($restrictions, tasksTaskconnectPluginTokens::FILTERS) as $field => $ids) {
            $ids = array_map('intval', $ids);
            $collection->addWhere($ids ? 't.' . $field . ' IN (' . implode(',', $ids) . ')' : '0');
        }

        $total = 0;
        $tasks = $collection->getTasks(tasksCollection::FIELDS_TO_GET, $offset, $limit, $total);
        if (!$tasks && $offset > 0) {
            $total = $collection->count();
        }
        tasksHelper::workupTasksForView($tasks);
        return (new tasksApiTasksResponse($tasks, (int) $total))->getResponseBody();
    }

    private function applyApiFilters(tasksCollection $collection, string $filters, string $query): void
    {
        $conditions = [];
        $numberSearches = [];
        foreach (preg_split('~(?<!\\\\)&~', urldecode($filters)) as $condition) {
            if (preg_match('~\A(?:query(?:\$=|\^=|\*=|==|!=|>=|<=|=|>|<))?[0-9]+\.[0-9]+\z~', trim($condition))) {
                $numberSearches[] = $condition;
            } else {
                $conditions[] = $condition;
            }
        }

        // Tasks stops parsing a filter string once it resolves a task number.
        $this->applyFilters($collection, rawurlencode(implode('&', $conditions)));
        foreach ($numberSearches as $condition) {
            $collection->filter(rawurlencode($condition));
        }
        if ($query !== '') {
            $collection->filter('query=' . rawurlencode(str_replace('&', '\\&', $query)));
        }
    }
}
