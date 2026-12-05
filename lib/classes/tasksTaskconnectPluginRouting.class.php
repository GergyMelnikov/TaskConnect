<?php

class tasksTaskconnectPluginRouting
{
    public const PATH = 'taskconnect/api.php';

    public static function change(bool $install): void
    {
        $file = wa()->getConfig()->getPath('config') . '/routing.php';
        $routes = is_file($file) ? require $file : [];
        $rule = ['app' => 'tasks', 'plugin' => 'taskconnect', 'module' => 'taskconnectapi', 'action' => 'index'];
        $entries = array_map(static fn ($url) => ['url' => $url] + $rule, [self::PATH, self::PATH . '/<operation:[a-z.]+>']);

        if ($install) {
            $routing = new waRouting(wa(), $routes);
            if (waSystemConfig::systemOption('backend_url') === 'taskconnect') {
                throw new waException('The TaskConnect API path conflicts with the configured backend URL.');
            }
            $domain = $routing->getDomain(null, true) ?: array_key_first(array_filter($routes, 'is_array'));
            if (!$domain) {
                throw new waException('TaskConnect requires a Webasyst domain for its API route.');
            }
            $current = $routes[$domain] ?? [];
            $added = array_filter($entries, static fn ($entry) => !in_array($entry, $current));
            if (!$added) {
                return;
            }
            $existingRoutes = $routing->getRoutes($domain);
            foreach ($existingRoutes as $existing) {
                if (str_starts_with($existing['url'] ?? '', self::PATH . '/') && !in_array($existing, $entries)) {
                    throw new waException('The TaskConnect API route is already in use on this domain.');
                }
            }
            foreach ([self::PATH, self::PATH . '/methods'] as $probe) {
                $existing = $routing->getRuleForUrl($existingRoutes, $probe);
                if ($existing && $existing['url'] !== '*' && !in_array($existing, $entries)) {
                    throw new waException('The TaskConnect API route is already in use on this domain.');
                }
            }
            $newRoutes = [];
            foreach ($added as $entry) {
                $key = $entry['url'] === self::PATH ? 'taskconnect_api' : 'taskconnect_api_operation';
                if (array_key_exists($key, $current)) {
                    throw new waException('The TaskConnect routing key is already in use on this domain.');
                }
                $newRoutes[$key] = $entry;
            }
            $routes[$domain] = $newRoutes + $current;
        } else {
            $changed = false;
            foreach ($routes as &$current) {
                if (is_array($current)) {
                    foreach ($current as $key => $entry) {
                        if (in_array($entry, $entries)) {
                            unset($current[$key]);
                            $changed = true;
                        }
                    }
                }
            }
            unset($current);
            if (!$changed) {
                return;
            }
        }

        if (!waUtils::varExportToFile($routes, $file)) {
            throw new waException('Could not save the TaskConnect API route.');
        }
        wa()->getRouting()->setRoutes($routes);
    }
}
