<?php

declare(strict_types=1);

namespace App\Application\Request;

use App\Application\Errors\ProblemError;
use App\Application\Ports\Validator;
use JsonException;

/**
 * Lazily parsed request body so precedence (400 before 428/412 before 422) is kept.
 */
final class Body
{
    private mixed $parsed = null;

    private bool $done = false;

    public function __construct(private readonly string $raw, private readonly Validator $validator) {}

    /** The parsed JSON (objects as stdClass), or `400 malformed-request`. */
    public function json(): mixed
    {
        if (! $this->done) {
            if (! mb_check_encoding($this->raw, 'UTF-8')) {
                throw new ProblemError('malformed-request', 'Body is not valid JSON');
            }
            try {
                $this->parsed = json_decode($this->raw, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new ProblemError('malformed-request', 'Body is not valid JSON');
            }
            $this->done = true;
        }

        return $this->parsed;
    }

    /**
     * The body validated against a component schema, or `422 validation-failed`.
     *
     * @return array<string, mixed>
     */
    public function validated(string $schema): array
    {
        $data = $this->json();
        $errors = $this->validator->errors($schema, $data);
        if ($errors !== []) {
            throw new ProblemError('validation-failed', errors: $errors);
        }

        return self::toArray($data);
    }

    /** @return array<string, mixed> */
    public static function toArray(mixed $data): array
    {
        $decoded = json_decode((string) json_encode($data, JSON_PRESERVE_ZERO_FRACTION), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Canonical JSON: sorted keys, compact, unescaped unicode. */
    public static function canonical(mixed $data): string
    {
        return (string) json_encode(self::sortKeys($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sortKeys(mixed $data): mixed
    {
        if (is_object($data)) {
            $data = get_object_vars($data);
            ksort($data, SORT_STRING);

            return (object) array_map(self::sortKeys(...), $data);
        }
        if (is_array($data)) {
            if (array_is_list($data)) {
                return array_map(self::sortKeys(...), $data);
            }
            ksort($data, SORT_STRING);

            return (object) array_map(self::sortKeys(...), $data);
        }

        return $data;
    }
}
