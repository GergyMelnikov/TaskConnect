<?php

class tasksTaskconnectPluginInput
{
    private $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function string(string $name, string $default, int $maxLength): string
    {
        $value = $this->data[$name] ?? $default;
        if (!is_string($value) || strlen($value) > $maxLength || !preg_match('//u', $value)) {
            throw new waException("Invalid field: $name.", 400);
        }
        return $value;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->data);
    }

    public function value(string $name): mixed
    {
        return $this->data[$name] ?? null;
    }

    public function requiredText(string $name, int $maxLength): string
    {
        $value = trim($this->string($name, '', $maxLength));
        if ($value === '') {
            throw new waException("Required field: $name.", 400);
        }
        return $value;
    }

    public function integer(string $name, ?int $default = null, int $min = 1, int $max = 2147483647): ?int
    {
        $value = $this->data[$name] ?? $default;
        if ($value === null && $default === null) {
            return null;
        }
        if ((!is_int($value) && (!is_string($value) || !preg_match('/\A-?[0-9]{1,10}\z/', $value)))
            || $value < $min || $value > $max) {
            throw new waException("Invalid field: $name.", 400);
        }
        return (int) $value;
    }

    public function id(string $name): int
    {
        $id = $this->integer($name);
        if ($id === null) {
            throw new waException("Required field: $name.", 400);
        }
        return $id;
    }
}
