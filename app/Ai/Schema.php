<?php

namespace App\Ai;

/**
 * Our own check of a model's answer (system plan 8.3: a provider's JSON mode
 * is used, never trusted). Covers the JSON Schema words the task schemas use:
 * type, properties, required, additionalProperties (false), items, enum,
 * minLength, maxLength, minItems, maxItems, minimum, maximum.
 */
final class Schema
{
    /** Words a provider's JSON mode may not accept; we check them ourselves. */
    private const OURS_ONLY = ['minLength', 'maxLength', 'minItems', 'maxItems', 'minimum', 'maximum', 'pattern', 'format'];

    /**
     * The model's text as a JSON object: fences and text around the object are
     * dropped. Null when there is no object to read.
     */
    public static function decode(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/si', $text, $m)) {
            $text = $m[1];
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $data = json_decode(substr($text, $start, $end - $start + 1), true, 64);

        return is_array($data) && ($data === [] || ! array_is_list($data)) ? $data : null;
    }

    /**
     * Everything in $value that breaks $schema, as short sentences with the
     * place of each problem. An empty list means valid.
     *
     * @return list<string>
     */
    public static function errors(mixed $value, array $schema, string $at = 'answer'): array
    {
        $errors = [];
        $types = (array) ($schema['type'] ?? []);
        if ($types && ! self::anyType($value, $types)) {
            return ["{$at} must be ".implode(' or ', $types).', not '.self::typeOf($value).'.'];
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "{$at} must be one of: ".implode(', ', array_map(fn ($v) => json_encode($v), $schema['enum'])).'.';
        }
        if (is_string($value)) {
            $length = mb_strlen($value);
            if (isset($schema['minLength']) && $length < $schema['minLength']) {
                $errors[] = "{$at} is shorter than {$schema['minLength']} characters.";
            }
            if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
                $errors[] = "{$at} is longer than {$schema['maxLength']} characters.";
            }
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = "{$at} is below {$schema['minimum']}.";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = "{$at} is above {$schema['maximum']}.";
            }
        }
        if (is_array($value) && array_is_list($value) && in_array('array', $types, true)) {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                $errors[] = "{$at} needs at least {$schema['minItems']} items.";
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = "{$at} has more than {$schema['maxItems']} items.";
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $i => $item) {
                    array_push($errors, ...self::errors($item, $schema['items'], "{$at}[{$i}]"));
                }
            }
        } elseif (is_array($value) && in_array('object', $types, true)) {
            foreach ($schema['required'] ?? [] as $name) {
                if (! array_key_exists($name, $value)) {
                    $errors[] = "{$at}.{$name} is missing.";
                }
            }
            $properties = $schema['properties'] ?? [];
            foreach ($value as $name => $item) {
                if (isset($properties[$name])) {
                    array_push($errors, ...self::errors($item, $properties[$name], "{$at}.{$name}"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "{$at}.{$name} is not expected.";
                }
            }
        }

        return array_slice($errors, 0, 20);
    }

    /** The schema as it is sent to a provider: the words some JSON modes refuse are left out. */
    public static function forProvider(array $schema): array
    {
        foreach (self::OURS_ONLY as $word) {
            unset($schema[$word]);
        }
        foreach (['properties'] as $map) {
            if (isset($schema[$map]) && is_array($schema[$map])) {
                $schema[$map] = array_map(fn ($s) => is_array($s) ? self::forProvider($s) : $s, $schema[$map]);
            }
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::forProvider($schema['items']);
        }

        return $schema;
    }

    private static function anyType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                'array' => is_array($value) && array_is_list($value),
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'a number',
            is_string($value) => 'text',
            is_array($value) && array_is_list($value) && $value !== [] => 'a list',
            is_array($value) => 'an object',
            default => gettype($value),
        };
    }
}
