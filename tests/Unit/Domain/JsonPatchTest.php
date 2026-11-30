<?php

declare(strict_types=1);

use App\Domain\JsonPatch;

it('describes a creation and a removal of the whole document', function () {
    expect(JsonPatch::creation(['a' => 1]))->toBe([['op' => 'add', 'path' => '', 'value' => ['a' => 1]]])
        ->and(JsonPatch::removal())->toBe([['op' => 'remove', 'path' => '']]);
});

it('diffs objects recursively: removes first, then adds and replaces in new key order', function () {
    $old = ['title' => 'A', 'gone' => 1, 'nested' => ['x' => 1, 'y' => 2], 'same' => true];
    $new = ['nested' => ['x' => 1, 'y' => 3], 'title' => 'B', 'same' => true, 'fresh' => null];
    expect(JsonPatch::diff($old, $new))->toBe([
        ['op' => 'remove', 'path' => '/gone'],
        ['op' => 'replace', 'path' => '/nested/y', 'value' => 3],
        ['op' => 'replace', 'path' => '/title', 'value' => 'B'],
        ['op' => 'add', 'path' => '/fresh', 'value' => null],
    ]);
});

it('treats different JSON types as a change and lists as atomic values', function () {
    expect(JsonPatch::diff(['v' => 1], ['v' => 1.0]))->toBe([['op' => 'replace', 'path' => '/v', 'value' => 1.0]])
        ->and(JsonPatch::diff(['v' => 1], ['v' => true]))->toBe([['op' => 'replace', 'path' => '/v', 'value' => true]])
        ->and(JsonPatch::diff(['l' => ['a']], ['l' => ['a', 'b']]))->toBe([['op' => 'replace', 'path' => '/l', 'value' => ['a', 'b']]])
        ->and(JsonPatch::diff(['l' => ['a']], ['l' => ['a']]))->toBe([]);
});

it('escapes ~ and / in pointer tokens', function () {
    expect(JsonPatch::diff(['k' => 0], ['k' => 0, 'a/b~c' => 1]))->toBe([['op' => 'add', 'path' => '/a~1b~0c', 'value' => 1]]);
});
