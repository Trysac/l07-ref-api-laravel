<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * RFC 6902 patches between two JSON documents (webhook and audit diffs).
 *
 * Objects are PHP associative arrays; lists are atomic values.
 */
final class JsonPatch
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function creation(mixed $document): array
    {
        return [['op' => 'add', 'path' => '', 'value' => $document]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function removal(): array
    {
        return [['op' => 'remove', 'path' => '']];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function diff(mixed $old, mixed $new, string $path = ''): array
    {
        if (self::areObjects($old, $new)) {
            /** @var array<string, mixed> $old */
            /** @var array<string, mixed> $new */
            $ops = [];
            foreach ($old as $key => $_) {
                if (! array_key_exists($key, $new)) {
                    $ops[] = ['op' => 'remove', 'path' => $path.'/'.self::escape((string) $key)];
                }
            }
            foreach ($new as $key => $value) {
                $child = $path.'/'.self::escape((string) $key);
                if (! array_key_exists($key, $old)) {
                    $ops[] = ['op' => 'add', 'path' => $child, 'value' => $value];
                } else {
                    array_push($ops, ...self::diff($old[$key], $value, $child));
                }
            }

            return $ops;
        }
        if (self::same($old, $new)) {
            return [];
        }

        return [['op' => 'replace', 'path' => $path, 'value' => $new]];
    }

    public static function escape(string $token): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $token);
    }

    /**
     * Two maps to diff key by key. An empty array is taken as an empty object when the
     * other side is an object, because PHP cannot tell `{}` from `[]` after decoding.
     */
    private static function areObjects(mixed $old, mixed $new): bool
    {
        if (! is_array($old) || ! is_array($new)) {
            return false;
        }
        $oldMap = $old !== [] && ! array_is_list($old);
        $newMap = $new !== [] && ! array_is_list($new);

        return ($oldMap && ($newMap || $new === [])) || ($newMap && $old === []);
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return $a === $b;
    }
}
