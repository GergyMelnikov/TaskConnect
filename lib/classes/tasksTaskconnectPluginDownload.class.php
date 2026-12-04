<?php

class tasksTaskconnectPluginDownload
{
    public static function send(array $ids, array $selection, string $filename): void
    {
        if (!class_exists('ZipArchive')) {
            throw new waException('Для выгрузки администратору сервера нужно включить расширение PHP zip.');
        }

        @set_time_limit(0);
        $path = tempnam(sys_get_temp_dir(), 'tasks-taskconnect-');
        if ($path === false) {
            throw new waException('Не удалось создать временный файл для выгрузки.');
        }
        register_shutdown_function(static function () use ($path) {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        try {
            (new tasksTaskconnectPluginArchive())->write($path, $ids, $selection);
            wa()->getResponse()->addHeader('Cache-Control', 'private, no-store');
            waFiles::readFile($path, $filename, false);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
