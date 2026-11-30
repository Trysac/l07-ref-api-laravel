<?php

declare(strict_types=1);

use App\Domain\Etag;
use App\Domain\I18n;

it('derives a strong ETag from the id and version only', function () {
    $expected = '"'.substr(hash('sha256', 'abc:3'), 0, 16).'"';
    expect(Etag::of('abc', 3))->toBe($expected)
        ->and(Etag::of('abc', 4))->not->toBe($expected);
});

it('negotiates es or en from Accept-Language by q-value, defaulting to en (RN-14)', function (?string $header, string $lang) {
    expect(I18n::negotiate($header))->toBe($lang);
})->with([
    [null, 'en'],
    ['', 'en'],
    ['es', 'es'],
    ['es-PE,en;q=0.5', 'es'],
    ['fr, es;q=0.8, en;q=0.9', 'en'],
    ['fr', 'en'],
    ['es;q=0, en', 'en'],
    ['es;q=abc, en;q=0.1', 'en'],
    ['EN-us;q=0.4, ES;q=0.4', 'en'],
    ['de;q=1, es;q=0.4, en;q=0.4', 'es'],
]);

it('localises field messages and falls back to invalid', function () {
    expect(I18n::fieldMessage('required', 'en'))->toBe('This field is required')
        ->and(I18n::fieldMessage('required', 'es'))->toBe('Este campo es obligatorio')
        ->and(I18n::fieldMessage('url_private', 'es'))->toBe('La URL apunta a una dirección privada o local')
        ->and(I18n::fieldMessage('nope', 'en'))->toBe('Invalid value')
        ->and(I18n::fieldMessage('nope', 'es'))->toBe('Valor no válido');
});
