<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Api\ApiKernel;
use App\Infrastructure\Runtime\AforoRuntime;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Every path goes through the contract-driven {@see ApiKernel}. */
final class FrontController
{
    public function __invoke(Request $request): Response
    {
        return (new ApiKernel(AforoRuntime::fromConfig()))->handle($request);
    }
}
