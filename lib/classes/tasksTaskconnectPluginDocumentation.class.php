<?php

class tasksTaskconnectPluginDocumentation
{
    public static function openApi(): string
    {
        return json_encode(self::specification(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function openApiYaml(): string
    {
        return self::yaml(self::specification());
    }

    private static function specification(): stdClass
    {
        $spec = json_decode(self::read('openapi.json'), false, 512, JSON_THROW_ON_ERROR);
        $spec->servers[0]->url = tasksTaskconnectPluginApi::endpoint();
        return $spec;
    }

    private static function yaml(array|stdClass $value, string $indent = ''): string
    {
        $yaml = '';
        foreach ($value as $key => $item) {
            $prefix = '-';
            if ($value instanceof stdClass) {
                $key = (string) $key;
                $prefix = (preg_match('~^[a-zA-Z/][a-zA-Z0-9_./-]*$~D', $key)
                    && !preg_match('~^(true|false|null|yes|no|on|off|y|n)$~iD', $key)
                    ? $key : self::yamlScalar($key)) . ':';
            }
            $yaml .= $indent . $prefix;
            if ((is_array($item) && $item !== []) || ($item instanceof stdClass && (array) $item !== [])) {
                $yaml .= "\n" . self::yaml($item, $indent . '  ');
            } else {
                $yaml .= ' ' . self::yamlScalar($item) . "\n";
            }
        }
        return $yaml;
    }

    private static function yamlScalar(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function swagger(bool $embed = false): string
    {
        $html = self::read('swagger.html');
        if ($embed) {
            $spec = str_replace(['<', '>'], ['\\u003c', '\\u003e'], self::openApi());
            $html = str_replace('/* taskconnect-spec */ null', $spec, $html);
        }
        return $html;
    }

    private static function read(string $file): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        if ($content === false) {
            throw new waException('TaskConnect documentation is unavailable.');
        }
        return $content;
    }
}
