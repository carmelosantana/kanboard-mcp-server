<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use McpServerVendor\PHPAgents\Mcp\Server\SchemaValidator;
use stdClass;

/**
 * The JSON Schema subset a manifest may use for one argument. Only keywords that are enforced are accepted: the
 * bundled validator checks most of them, and violation() checks the rest.
 */
final class ArgumentSchema
{
    private const KEYWORDS = [
        'string' => ['enum', 'maxLength'],
        'integer' => ['enum', 'minimum', 'maximum'],
        'number' => ['enum', 'minimum', 'maximum'],
        'boolean' => ['enum'],
        'array' => ['items', 'minItems', 'maxItems'],
        'object' => ['properties', 'required', 'additionalProperties', 'propertyNames', 'maxProperties'],
    ];
    private const SCALARS = ['string', 'integer', 'number', 'boolean'];

    /**
     * The declared schema as the arrays the bundled validator reads.
     *
     * @param bool $nested inside an array or object, where only scalars are allowed
     */
    public static function parse(mixed $declared, bool $nested = false): array
    {
        $schema = $declared instanceof stdClass ? get_object_vars($declared) : [];
        $type = $schema['type'] ?? null;
        if (!is_string($type) || !isset(self::KEYWORDS[$type])) {
            throw new ManifestError('the schema needs a type: ' . implode(', ', array_keys(self::KEYWORDS)));
        }
        if ($nested && !in_array($type, self::SCALARS, true)) {
            throw new ManifestError("$type is not supported inside an array or object");
        }
        $unknown = array_diff(array_keys($schema), ['type', 'description', ...self::KEYWORDS[$type]]);
        if ($unknown !== []) {
            throw new ManifestError(implode(', ', $unknown) . " is not supported on $type");
        }

        $matches = static fn (mixed $value): bool => SchemaValidator::validate(['type' => $type], $value) === null;
        // A present null would switch the validator's isset() checks off, so it is refused like any wrong type.
        foreach ($schema as $keyword => $value) {
            $valid = match ($keyword) {
                'description' => is_string($value),
                'enum' => is_array($value) && $value !== [] && array_all($value, $matches),
                'minimum' => is_int($value) || ($type === 'number' && $matches($value)),
                'maximum' => $matches($value),
                'maxLength', 'minItems', 'maxItems', 'maxProperties' => is_int($value) && $value > 0,
                default => true,
            };
            if (!$valid) {
                throw new ManifestError("$keyword has an invalid value");
            }
        }
        foreach ([['minimum', 'maximum'], ['minItems', 'maxItems']] as [$low, $high]) {
            if (isset($schema[$low], $schema[$high]) && $schema[$low] > $schema[$high]) {
                throw new ManifestError("$low is above $high");
            }
        }

        if ($type === 'array') {
            $schema['items'] = self::parse($schema['items'] ?? null, nested: true);
        }

        return $type === 'object' ? self::parseObject($schema) : $schema;
    }

    /** An object either lists its `properties`, or gives one schema for the value of every name. */
    private static function parseObject(array $schema): array
    {
        if (array_key_exists('properties', $schema)) {
            $properties = $schema['properties'] instanceof stdClass ? get_object_vars($schema['properties']) : [];
            $required = $schema['required'] ?? [];
            if ($properties === []) {
                throw new ManifestError('properties must be an object that names at least one property');
            }
            if (array_diff_key($schema, array_flip(['type', 'description', 'properties', 'required', 'additionalProperties'])) !== []
                || ($schema['additionalProperties'] ?? false) !== false) {
                throw new ManifestError('an object that lists properties cannot allow others');
            }
            if (!is_array($required) || !array_all($required, static fn (mixed $name): bool => is_string($name) && isset($properties[$name]))) {
                throw new ManifestError('required must list names from properties');
            }
            $schema['properties'] = array_map(static fn (mixed $property): array => self::parse($property, nested: true), $properties);

            return ['additionalProperties' => false] + $schema;
        }

        if (!($schema['additionalProperties'] ?? null) instanceof stdClass || isset($schema['required'])) {
            throw new ManifestError('an object needs properties, or additionalProperties with the schema of its values');
        }
        $schema['additionalProperties'] = self::parse($schema['additionalProperties'], nested: true);
        if (array_key_exists('propertyNames', $schema)) {
            $names = $schema['propertyNames'] instanceof stdClass ? get_object_vars($schema['propertyNames']) : [];
            if (array_keys($names) !== ['enum'] || !is_array($names['enum']) || $names['enum'] === [] || !array_all($names['enum'], static fn (mixed $name): bool => is_string($name))) {
                throw new ManifestError('propertyNames needs an enum of names and nothing else');
            }
            $schema['propertyNames'] = $names;
        }

        return $schema;
    }

    /**
     * What a call breaks among the limits the bundled validator does not know, or null. Its type, enum, range,
     * length, `properties` and `required` checks have run by now.
     *
     * @param array<string, mixed> $schema
     */
    public static function violation(array $schema, mixed $value, string $argument): ?string
    {
        $value = (array) $value;
        foreach ([['minItems', 'at least', 1], ['maxItems', 'at most', -1]] as [$keyword, $words, $sign]) {
            $limit = $schema[$keyword] ?? null;
            if ($limit !== null && count($value) * $sign < $limit * $sign) {
                return "$argument takes $words $limit item" . ($limit === 1 ? '' : 's');
            }
        }
        if (($schema['type'] ?? null) !== 'object' || !isset($schema['additionalProperties'])) {
            return null;
        }

        // PHP turns a name such as "404" into an integer key.
        $allowed = isset($schema['properties']) ? array_map(strval(...), array_keys($schema['properties'])) : ($schema['propertyNames']['enum'] ?? null);
        foreach ($value as $name => $item) {
            $path = $argument . '.' . mb_strimwidth((string) $name, 0, 64, '…', 'UTF-8');
            if ($allowed !== null && !in_array((string) $name, $allowed, true)) {
                return "$path is not allowed. Use one of: " . implode(', ', $allowed);
            }
            $error = is_array($schema['additionalProperties']) ? SchemaValidator::validate($schema['additionalProperties'], $item, $path) : null;
            if ($error !== null) {
                return $error;
            }
        }
        $limit = $schema['maxProperties'] ?? null;
        if ($limit !== null && count($value) > $limit) {
            return "$argument takes at most $limit propert" . ($limit === 1 ? 'y' : 'ies');
        }

        return null;
    }
}
