<?php

declare(strict_types=1);

namespace App\Infrastructure\Contract;

use App\Application\Errors\FieldError;
use App\Application\Ports\Validator;
use App\Domain\Time;
use stdClass;

/**
 * Validates decoded request bodies against `#/components/schemas/<Name>` of the bundled
 * OpenAPI 3.1 document. It implements the JSON Schema 2020-12 subset the contract uses and
 * maps each failing keyword to a message key, like the oracle (spec §3.6).
 *
 * Bodies are decoded with objects as `stdClass`, so `{}` and `[]` stay distinct.
 */
final class SchemaValidator implements Validator
{
    private const KEYWORD_TO_MESSAGE = [
        'required' => 'required',
        'additionalProperties' => 'unknown',
        'type' => 'type',
        'format' => 'format',
        'minimum' => 'range',
        'maximum' => 'range',
        'minLength' => 'length',
        'maxLength' => 'length',
        'minItems' => 'length',
        'maxItems' => 'length',
        'minProperties' => 'empty',
        'pattern' => 'pattern',
        'enum' => 'enum',
        'const' => 'enum',
        'uniqueItems' => 'unique',
    ];

    private const EMAIL = '/^[^@\s]+@[^@\s]+\.[^@\s]+$/';

    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    /** @var array<string, mixed> */
    private array $schemas;

    /**
     * @param  array<string, mixed>  $openapi  the OpenAPI document decoded as arrays
     */
    public function __construct(array $openapi)
    {
        /** @var array<string, mixed> $components */
        $components = $openapi['components'] ?? [];
        /** @var array<string, mixed> $schemas */
        $schemas = $components['schemas'] ?? [];
        $this->schemas = $schemas;
    }

    public static function isUuid(string $value): bool
    {
        return preg_match(self::UUID, $value) === 1;
    }

    /**
     * @return list<FieldError>
     */
    public function errors(string $schema, mixed $instance): array
    {
        $raw = [];
        $this->check(['$ref' => '#/components/schemas/'.$schema], $instance, [], $raw);
        // Stable sort by the instance path, as the oracle does.
        usort($raw, static fn (array $a, array $b): int => strcmp($a['sort'], $b['sort']));

        $unique = [];
        foreach ($raw as $error) {
            foreach ($error['fields'] as $field) {
                $unique[$field->field."\0".$field->key] ??= $field;
            }
        }

        return array_values($unique);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string|int>  $path
     * @param  list<array{sort: string, fields: list<FieldError>}>  $out
     */
    private function check(array $schema, mixed $instance, array $path, array &$out): void
    {
        foreach ($schema as $keyword => $value) {
            foreach ($this->keyword((string) $keyword, $value, $schema, $instance, $path, $out) as $fields) {
                $out[] = ['sort' => implode('/', array_map('strval', $path)), 'fields' => $fields];
            }
        }
    }

    /**
     * Errors of one keyword; each entry is the field list of one oracle error.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string|int>  $path
     * @param  list<array{sort: string, fields: list<FieldError>}>  $out
     * @return list<list<FieldError>>
     */
    private function keyword(string $keyword, mixed $value, array $schema, mixed $instance, array $path, array &$out): array
    {
        $here = fn (): array => [[new FieldError(self::pointer($path), self::KEYWORD_TO_MESSAGE[$keyword] ?? 'invalid')]];

        switch ($keyword) {
            case '$ref':
                $this->check($this->resolve((string) $value), $instance, $path, $out);

                return [];
            case 'type':
                $types = is_array($value) ? $value : [$value];
                foreach ($types as $type) {
                    if (self::isType($instance, (string) $type)) {
                        return [];
                    }
                }

                return $here();
            case 'properties':
                if ($instance instanceof stdClass && is_array($value)) {
                    foreach ($value as $name => $sub) {
                        if (property_exists($instance, (string) $name) && is_array($sub)) {
                            $this->check($sub, $instance->{$name}, [...$path, (string) $name], $out);
                        }
                    }
                }

                return [];
            case 'required':
                if (! $instance instanceof stdClass || ! is_array($value)) {
                    return [];
                }
                $missing = array_values(array_filter($value, static fn (mixed $n): bool => ! property_exists($instance, (string) $n)));

                return $missing === [] ? [] : [array_map(
                    static fn (mixed $n): FieldError => new FieldError(self::pointer([...$path, (string) $n]), 'required'),
                    $missing,
                )];
            case 'additionalProperties':
                if (! $instance instanceof stdClass) {
                    return [];
                }
                /** @var array<string, mixed> $known */
                $known = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
                $extra = array_values(array_filter(
                    array_map('strval', array_keys(get_object_vars($instance))),
                    static fn (string $k): bool => ! array_key_exists($k, $known),
                ));
                if ($value === false) {
                    return $extra === [] ? [] : [array_map(
                        static fn (string $k): FieldError => new FieldError(self::pointer([...$path, $k]), 'unknown'),
                        $extra,
                    )];
                }
                if (is_array($value)) {
                    foreach ($extra as $k) {
                        $this->check($value, $instance->{$k}, [...$path, $k], $out);
                    }
                }

                return [];
            case 'items':
                if (is_array($instance) && is_array($value)) {
                    foreach ($instance as $index => $item) {
                        $this->check($value, $item, [...$path, $index], $out);
                    }
                }

                return [];
            case 'enum':
                if (is_array($value)) {
                    foreach ($value as $allowed) {
                        if (self::equal($instance, $allowed)) {
                            return [];
                        }
                    }
                }

                return $here();
            case 'const':
                return self::equal($instance, $value) ? [] : $here();
            case 'minimum':
                return self::isNumber($instance) && $instance < $value ? $here() : [];
            case 'maximum':
                return self::isNumber($instance) && $instance > $value ? $here() : [];
            case 'minLength':
                return is_string($instance) && mb_strlen($instance, 'UTF-8') < $value ? $here() : [];
            case 'maxLength':
                return is_string($instance) && mb_strlen($instance, 'UTF-8') > $value ? $here() : [];
            case 'minItems':
                return is_array($instance) && count($instance) < $value ? $here() : [];
            case 'maxItems':
                return is_array($instance) && count($instance) > $value ? $here() : [];
            case 'minProperties':
                return $instance instanceof stdClass && count(get_object_vars($instance)) < $value ? $here() : [];
            case 'uniqueItems':
                return $value === true && is_array($instance) && ! self::unique($instance) ? $here() : [];
            case 'pattern':
                return is_string($instance) && preg_match('~'.str_replace('~', '\~', (string) $value).'~u', $instance) !== 1 ? $here() : [];
            case 'format':
                return is_string($instance) && ! self::format((string) $value, $instance) ? $here() : [];
            case 'allOf':
                if (is_array($value)) {
                    foreach ($value as $sub) {
                        if (is_array($sub)) {
                            $this->check($sub, $instance, $path, $out);
                        }
                    }
                }

                return [];
            case 'anyOf':
            case 'oneOf':
                return $this->alternatives($keyword, is_array($value) ? $value : [], $instance, $path);
            default:
                return [];
        }
    }

    /**
     * @param  array<mixed>  $options
     * @param  list<string|int>  $path
     * @return list<list<FieldError>>
     */
    private function alternatives(string $keyword, array $options, mixed $instance, array $path): array
    {
        $nested = [];
        $matches = 0;
        foreach ($options as $sub) {
            $errors = [];
            if (is_array($sub)) {
                $this->check($sub, $instance, $path, $errors);
            }
            if ($errors === []) {
                $matches++;
            }
            foreach ($errors as $error) {
                array_push($nested, ...$error['fields']);
            }
        }
        if ($keyword === 'anyOf' ? $matches >= 1 : $matches === 1) {
            return [];
        }
        if ($matches > 1 || $nested === []) {
            return [[new FieldError(self::pointer($path), 'invalid')]];
        }

        return [$nested];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolve(string $ref): array
    {
        $prefix = '#/components/schemas/';
        $name = str_starts_with($ref, $prefix) ? substr($ref, strlen($prefix)) : $ref;
        $schema = $this->schemas[$name] ?? [];

        /** @var array<string, mixed> */
        return is_array($schema) ? $schema : [];
    }

    private static function isType(mixed $instance, string $type): bool
    {
        return match ($type) {
            'object' => $instance instanceof stdClass,
            'array' => is_array($instance),
            'string' => is_string($instance),
            'boolean' => is_bool($instance),
            'null' => $instance === null,
            'number' => self::isNumber($instance),
            'integer' => is_int($instance) || (is_float($instance) && is_finite($instance) && floor($instance) === $instance),
            default => false,
        };
    }

    private static function isNumber(mixed $instance): bool
    {
        return is_int($instance) || is_float($instance);
    }

    private static function format(string $format, string $value): bool
    {
        return match ($format) {
            'date-time' => Time::isRfc3339($value),
            'email' => preg_match(self::EMAIL, $value) === 1,
            'uuid' => self::isUuid($value),
            'uri' => self::isUri($value),
            default => true,
        };
    }

    private static function isUri(string $value): bool
    {
        // RFC 3986: ASCII with no spaces or controls, with a scheme and an authority.
        if (preg_match('/^[\x21-\x7e]+$/', $value) !== 1) {
            return false;
        }

        return preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://[^/?#]+~', $value) === 1;
    }

    /**
     * @param  array<mixed>  $items
     */
    private static function unique(array $items): bool
    {
        $count = count($items);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (self::equal($items[$i], $items[$j])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * JSON equality: 1 equals 1.0, booleans never equal numbers, object key order is ignored.
     */
    private static function equal(mixed $a, mixed $b): bool
    {
        if ($a instanceof stdClass) {
            $a = get_object_vars($a);
            if (! is_array($b) && ! $b instanceof stdClass) {
                return false;
            }
        }
        if ($b instanceof stdClass) {
            $b = get_object_vars($b);
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a == $b;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $key => $value) {
                if (! array_key_exists($key, $b) || ! self::equal($value, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /**
     * @param  list<string|int>  $parts
     */
    private static function pointer(array $parts): string
    {
        if ($parts === []) {
            return '';
        }

        return '/'.implode('/', array_map(
            static fn (string|int $p): string => str_replace(['~', '/'], ['~0', '~1'], (string) $p),
            $parts,
        ));
    }
}
