<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Enough of JSON Schema (2020-12) to check Trik's event contracts (packages/contracts/events) without a dependency:
 * type (one or a list), required, properties, const, enum, items, and the date-time format. Returns the errors.
 */
final class JsonSchemaLite
{
    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public static function errors(mixed $value, array $schema, string $path = '$'): array
    {
        $errors = [];

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$path}: must be ".json_encode($schema['const']);
        }
        if (isset($schema['enum']) && ! in_array($value, (array) $schema['enum'], true)) {
            $errors[] = "{$path}: must be one of ".json_encode($schema['enum']);
        }
        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            $ok = false;
            foreach ($types as $type) {
                $ok = $ok || match ($type) {
                    'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                    'array' => is_array($value) && array_is_list($value),
                    'string' => is_string($value),
                    'integer' => is_int($value),
                    'number' => is_int($value) || is_float($value),
                    'boolean' => is_bool($value),
                    'null' => $value === null,
                    default => false,
                };
            }
            if (! $ok) {
                return [...$errors, "{$path}: must be ".implode(' or ', $types)];
            }
        }
        if (($schema['format'] ?? null) === 'date-time' && is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            $errors[] = "{$path}: must be an RFC 3339 date-time";
        }
        if (is_array($value) && ! array_is_list($value)) {
            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    $errors[] = "{$path}.{$key}: is required";
                }
            }
            foreach ((array) ($schema['properties'] ?? []) as $key => $sub) {
                if (array_key_exists($key, $value)) {
                    array_push($errors, ...self::errors($value[$key], (array) $sub, "{$path}.{$key}"));
                }
            }
        }
        if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
            foreach ($value as $i => $item) {
                array_push($errors, ...self::errors($item, (array) $schema['items'], "{$path}[{$i}]"));
            }
        }

        return $errors;
    }
}
