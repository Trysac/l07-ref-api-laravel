<?php

declare(strict_types=1);

use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');
pest()->extend(TestCase::class)->group('requires-docker')->in('Docker');

/** A UTC instant from an RFC 3339 string, for readable domain tests. */
function at(string $value): DateTimeImmutable
{
    return new DateTimeImmutable($value, new DateTimeZone('UTC'));
}
