<?php
/**
 * Schema Guard — normalizes MCP tool inputSchema into a strict, consistent
 * JSON Schema shape and validates/coerces `tools/call` arguments against it
 * before the call reaches a handler.
 *
 * Goal: agents get one structured error listing everything wrong with a call
 * (unknown fields, missing required fields, wrong types, invalid enum
 * values) instead of guessing parameter shapes or looping on one error at a
 * time.
 */

declare (strict_types = 1);

/**
 * Thrown when `tools/call` arguments fail schema validation.
 * Not a protocol error — server.php's generic Throwable handler turns this
 * into a normal tool result with isError=true so the calling agent can read
 * the message and retry with corrected arguments.
 */
class ToolValidationException extends RuntimeException
{
}

class ToolSchemaNormalizer
{
    /**
     * Normalize an MCP inputSchema into a canonical shape:
     * - type is always 'object'
     * - properties is always present; kept as (object) [] when empty so it
     *   still encodes to JSON `{}` instead of `[]`
     * - bare properties (no 'type', no 'oneOf'/'anyOf') default to 'string'
     * - required is always a list of strings (defaults to [])
     * - additionalProperties defaults to false unless explicitly set
     *
     * @param array $schema
     * @return array
     */
    public static function normalize(array $schema): array
    {
        $properties = $schema['properties'] ?? [];
        $properties = (array) $properties;

        foreach ($properties as $name => $propSchema) {
            if (!is_array($propSchema)) {
                continue;
            }
            if (!isset($propSchema['type']) && !isset($propSchema['oneOf']) && !isset($propSchema['anyOf'])) {
                $propSchema['type'] = 'string';
            }
            $properties[$name] = $propSchema;
        }

        $required = $schema['required'] ?? [];
        $required = is_array($required) ? array_values(array_unique(array_map('strval', $required))) : [];

        return [
            'type' => 'object',
            'properties' => empty($properties) ? (object) [] : $properties,
            'required' => $required,
            'additionalProperties' => $schema['additionalProperties'] ?? false
        ] + $schema;
    }
}

class ToolArgsValidator
{
    /**
     * Validate + safely coerce $args against a normalized inputSchema.
     * Throws ToolValidationException with every problem found in one
     * message so an agent can fix all of them on the next call.
     *
     * @param string $toolName
     * @param array $schema normalized schema, see ToolSchemaNormalizer::normalize()
     * @param array $args
     * @return array coerced args
     */
    public static function validate(string $toolName, array $schema, array $args): array
    {
        $properties = (array) ($schema['properties'] ?? []);
        $required = $schema['required'] ?? [];
        $additionalAllowed = ($schema['additionalProperties'] ?? false) === true;
        $knownNames = array_keys($properties);

        $errors = [];

        // ── missing required fields ─────────────────────────────────
        foreach ($required as $name) {
            if (!array_key_exists($name, $args)) {
                $expected = self::describeExpectedType($properties[$name] ?? []);
                $errors[] = "Missing required field: '$name' (type: $expected)";
            }
        }

        // ── unknown fields ───────────────────────────────────────────
        if (!$additionalAllowed) {
            foreach (array_keys($args) as $name) {
                if (!array_key_exists($name, $properties)) {
                    $suggestion = self::closestMatch((string) $name, $knownNames);
                    $errors[] = "Unknown field: '$name'".
                        ($suggestion !== null ? " (did you mean '$suggestion'?)" : '');
                }
            }
        }

        // ── type check + safe coercion + enum check ──────────────────
        $coerced = $args;
        foreach ($properties as $name => $propSchema) {
            if (!array_key_exists($name, $args) || !is_array($propSchema)) {
                continue;
            }
            $value = $args[$name];
            [$ok, $newValue] = self::checkAndCoerce($value, $propSchema);
            if (!$ok) {
                $errors[] = "Invalid type for '$name': expected ".
                self::describeExpectedType($propSchema).', got '.self::describeValue($value);
                continue;
            }
            $coerced[$name] = $newValue;

            if (isset($propSchema['enum']) && is_array($propSchema['enum'])
                && !in_array($newValue, $propSchema['enum'], true)) {
                $errors[] = "Invalid value for '$name': expected one of [".
                implode(', ', $propSchema['enum'])."], got ".self::describeValue($newValue);
            }
        }

        if (!empty($errors)) {
            $message = "Invalid arguments for tool '$toolName':\n";
            foreach ($errors as $e) {
                $message .= "  - $e\n";
            }
            $message .= 'Fix the arguments and call the tool again.';
            throw new ToolValidationException($message);
        }

        return $coerced;
    }

    /**
     * @param mixed $value
     * @param array $propSchema
     * @return array{0: bool, 1: mixed}
     */
    private static function checkAndCoerce(mixed $value, array $propSchema): array
    {
        $variants = $propSchema['oneOf'] ?? $propSchema['anyOf'] ?? null;
        if (is_array($variants)) {
            foreach ($variants as $variant) {
                [$ok, $newValue] = self::checkAndCoerce($value, is_array($variant) ? $variant : []);
                if ($ok) {
                    return [true, $newValue];
                }
            }
            return [false, $value];
        }

        $type = $propSchema['type'] ?? null;
        if ($type === null) {
            return [true, $value];
        }

        return match ($type) {
            'string' => [is_string($value), $value],
            'integer' => match (true) {
                is_int($value) => [true, $value],
                is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1 => [true, (int) trim($value)],
                is_float($value) && floor($value) === $value => [true, (int) $value],
                default => [false, $value],
            },
            'number' => match (true) {
                is_int($value) || is_float($value) => [true, $value],
                is_string($value) && is_numeric(trim($value)) => [true, trim($value) + 0],
                default => [false, $value],
            },
            'boolean' => match (true) {
                is_bool($value) => [true, $value],
                is_int($value) && ($value === 0 || $value === 1) => [true, $value === 1],
                is_string($value) && in_array(strtolower(trim($value)), ['true', 'false'], true) =>
                [true, strtolower(trim($value)) === 'true'],
                default => [false, $value],
            },
            'array' => [is_array($value), $value],
            'object' => [is_array($value) || is_object($value), $value],
            default => [true, $value],
        };
    }

    /**
     * @param array $propSchema
     */
    private static function describeExpectedType(array $propSchema): string
    {
        $variants = $propSchema['oneOf'] ?? $propSchema['anyOf'] ?? null;
        if (is_array($variants)) {
            $types = array_map(
                static fn($v): string => is_array($v) ? ($v['type'] ?? 'any') : 'any',
                $variants
            );
            return implode(' or ', array_unique($types));
        }
        return (string) ($propSchema['type'] ?? 'any');
    }

    /**
     * @param mixed $value
     */
    private static function describeValue(mixed $value): string
    {
        if (is_string($value)) {
            $preview = mb_strlen($value) > 40 ? mb_substr($value, 0, 40).'…' : $value;
            return "\"$preview\" (string)";
        }
        if (is_bool($value)) {
            return ($value ? 'true' : 'false').' (boolean)';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value)) {
            return array_is_list($value) ? 'array' : 'object';
        }
        return $value.' ('.gettype($value).')';
    }

    /**
     * @param string $name
     * @param array $candidates
     */
    private static function closestMatch(string $name, array $candidates): ?string
    {
        $best = null;
        $bestDistance = null;
        foreach ($candidates as $candidate) {
            $distance = levenshtein($name, (string) $candidate);
            if ($distance > 4) {
                continue;
            }
            if ($bestDistance === null || $distance < $bestDistance) {
                $bestDistance = $distance;
                $best = (string) $candidate;
            }
        }
        return $best;
    }
}
