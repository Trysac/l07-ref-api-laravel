<?php

declare(strict_types=1);

use App\Domain\Csv;

it('neutralises cells that a spreadsheet would run as formulas', function (string $cell, string $escaped) {
    expect(Csv::escapeCell($cell))->toBe($escaped);
})->with([
    ['=SUM(A1)', "'=SUM(A1)"],
    ['+1', "'+1"],
    ['-1', "'-1"],
    ['@cmd', "'@cmd"],
    ["\tx", "'\tx"],
    ["\rx", "'\rx"],
    ['Ana', 'Ana'],
    ['', ''],
]);

it('quotes cells with separators, quotes or line breaks (RFC 4180)', function () {
    expect(Csv::quoteCell('plain'))->toBe('plain')
        ->and(Csv::quoteCell('a,b'))->toBe('"a,b"')
        ->and(Csv::quoteCell('say "hi"'))->toBe('"say ""hi"""')
        ->and(Csv::quoteCell("a\nb"))->toBe("\"a\nb\"");
});

it('renders the header and rows with CRLF endings', function () {
    $csv = Csv::render([['id-1', '=Eve, Jr', 'eve@x.example', '2', 'confirmed', '2027-03-01T12:00:00Z', '']]);
    expect($csv)->toBe(
        "bookingId,displayName,email,seats,status,createdAt,checkedInAt\r\n"
        ."id-1,\"'=Eve, Jr\",eve@x.example,2,confirmed,2027-03-01T12:00:00Z,\r\n",
    )->and(Csv::render([]))->toBe("bookingId,displayName,email,seats,status,createdAt,checkedInAt\r\n");
});
