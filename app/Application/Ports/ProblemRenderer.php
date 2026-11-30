<?php

declare(strict_types=1);

namespace App\Application\Ports;

use App\Application\Errors\ProblemError;
use App\Application\Request\Context;

interface ProblemRenderer
{
    /** @return array<string, mixed> the problem+json body */
    public function render(ProblemError $error, Context $ctx): array;

    /** The negotiated language of the problem body. */
    public function language(Context $ctx): string;
}
