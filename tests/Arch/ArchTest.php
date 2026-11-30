<?php

declare(strict_types=1);

arch('the domain is plain PHP without framework dependencies')
    ->expect('App\Domain')
    ->not->toUse(['Illuminate', 'Laravel', 'Firebase'])
    ->and('App\Domain')->toUseStrictTypes();

arch('the application layer does not depend on HTTP or infrastructure')
    ->expect('App\Application')
    ->not->toUse(['App\Http', 'App\Infrastructure', 'Illuminate\Http', 'Illuminate\Support\Facades']);

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'var_dump', 'ray', 'print_r'])
    ->not->toBeUsed();
