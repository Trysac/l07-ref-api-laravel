<?php

declare(strict_types=1);

namespace App\Infrastructure\Contract;

use App\Application\Errors\ProblemError;
use App\Application\Ports\ProblemRenderer;
use App\Application\Request\Context;
use App\Domain\I18n;
use RuntimeException;

/**
 * Renders problems from `resources/contract/problems.json` (RFC 9457, spec §3.4).
 */
final readonly class ProblemCatalog implements ProblemRenderer
{
    /** @var array<string, array{status: int, title: array<string, string>}> */
    private array $problems;

    /** @param  array{typeBase: string, problems: list<array{code: string, status: int, title: array<string, string>}>}  $catalog */
    public function __construct(private array $catalog)
    {
        $problems = [];
        foreach ($catalog['problems'] as $problem) {
            $problems[$problem['code']] = ['status' => $problem['status'], 'title' => $problem['title']];
        }
        $this->problems = $problems;
    }

    public static function fromFile(string $path): self
    {
        $catalog = json_decode((string) file_get_contents($path), true);
        if (! is_array($catalog)) {
            throw new RuntimeException('The problem catalog is not valid JSON.');
        }

        /** @var array{typeBase: string, problems: list<array{code: string, status: int, title: array<string, string>}>} $catalog */
        return new self($catalog);
    }

    public function status(string $code): int
    {
        return $this->problems[$code]['status'] ?? 500;
    }

    public function language(Context $ctx): string
    {
        return I18n::negotiate($ctx->header('accept-language'));
    }

    public function render(ProblemError $error, Context $ctx): array
    {
        $code = isset($this->problems[$error->problem]) ? $error->problem : 'internal-error';
        $lang = $this->language($ctx);
        $problem = $this->problems[$code];
        $body = [
            'type' => $this->catalog['typeBase'].$code,
            'title' => $problem['title'][$lang] ?? $problem['title']['en'],
            'status' => $problem['status'],
            'code' => $code,
        ];
        if ($error->detail !== null && $error->detail !== '') {
            $body['detail'] = $error->detail;
        }
        $body['instance'] = $ctx->path;
        if ($error->errors !== []) {
            $body['errors'] = array_map(
                static fn ($e): array => ['field' => $e->field, 'message' => I18n::fieldMessage($e->key, $lang)],
                $error->errors,
            );
        }
        $body['traceId'] = $ctx->traceId;

        return $body;
    }
}
