<?php

declare(strict_types=1);

namespace App\Infrastructure\Runtime;

use App\Application\Aforo;
use App\Application\Metrics;
use App\Application\SeedLoader;
use App\Infrastructure\Contract\ProblemCatalog;
use App\Infrastructure\Contract\SchemaValidator;
use App\Infrastructure\Ids\Uuid7Generator;
use App\Infrastructure\Persistence\AppState;
use App\Infrastructure\Persistence\SnapshotRepository;
use App\Infrastructure\Security\Argon2Hasher;
use App\Infrastructure\Security\Es256Issuer;
use App\Infrastructure\Security\HmacSigner;
use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\Time\AppClock;
use App\Infrastructure\Webhooks\GlobalUrlPolicy;
use App\Infrastructure\Webhooks\NullNotifier;
use Closure;
use RuntimeException;

/**
 * Builds one {@see Aforo} per unit of work from the stored {@see AppState} and saves it back
 * inside the same database lock (ADR 0006).
 */
final class AforoRuntime
{
    /** @var array<string, mixed>|null */
    private static ?array $openapi = null;

    /** @var array<string, mixed>|null */
    private static ?array $seed = null;

    private static ?ProblemCatalog $problems = null;

    private static ?SchemaValidator $validator = null;

    private readonly SnapshotRepository $repository;

    public function __construct(
        string $dbPath,
        public readonly bool $testMode,
        private readonly ?string $clockFixed,
        private readonly ?string $jwtKeyFile,
        private readonly ?string $webhookKey,
    ) {
        $this->repository = new SnapshotRepository($dbPath);
    }

    public static function fromConfig(): self
    {
        $testMode = (bool) config('aforo.test_mode');
        $text = static fn (string $key): ?string => is_string($value = config('aforo.'.$key)) && $value !== '' ? $value : null;

        return new self(
            (string) config('aforo.db_path'),
            $testMode,
            $testMode ? $text('clock_fixed') : null,
            $text('jwt_private_key_file'),
            $text('webhook_secret_key'),
        );
    }

    public static function contractPath(string $file): string
    {
        return dirname(__DIR__, 3).'/resources/contract/'.$file;
    }

    /** @return array<string, mixed> */
    public static function openapi(): array
    {
        return self::$openapi ??= self::readJson('openapi.json');
    }

    public static function problems(): ProblemCatalog
    {
        return self::$problems ??= ProblemCatalog::fromFile(self::contractPath('problems.json'));
    }

    /** Outside test mode the signing and sealing keys must come from the environment. */
    public function assertConfigured(): void
    {
        if (! $this->testMode && ($this->jwtKeyFile === null || $this->webhookKey === null)) {
            throw new RuntimeException('AFORO_JWT_PRIVATE_KEY_FILE and AFORO_WEBHOOK_SECRET_KEY are required outside test mode.');
        }
    }

    public function prepare(): void
    {
        $this->assertConfigured();
        $this->repository->prepare();
        $this->run(static fn (): null => null);
    }

    /**
     * Runs $work under the write lock. Anything it throws rolls the whole unit back.
     *
     * @template T
     *
     * @param  Closure(Aforo, AppState): T  $work
     * @return T
     */
    public function run(Closure $work): mixed
    {
        return $this->repository->transaction(function (?AppState $state) use ($work): array {
            $state ??= $this->initialState();
            [$aforo, $ids] = $this->build($state);
            $result = $work($aforo, $state);
            $state->store = $aforo->store;
            $state->metrics = $aforo->metrics;
            $state->idLast = $ids->last();
            if ($this->webhookKey !== null) {
                $state->boxKey = ''; // older snapshots stored the derived key
            }

            return [$state, $result];
        });
    }

    /** @return array{0: Aforo, 1: Uuid7Generator} */
    private function build(AppState $state): array
    {
        if ($this->jwtKeyFile !== null) {
            $pem = (string) file_get_contents($this->jwtKeyFile);
            if ($pem !== $state->jwtPem) {
                $state->jwtPem = $pem;
                $state->kid = Es256Issuer::kidOf($pem);
            }
        }
        $ids = new Uuid7Generator($state->idLast, static fn (): int => (int) floor(microtime(true) * 1000));
        $aforo = new Aforo(
            new AppClock($this->clockFixed),
            new Es256Issuer($state->jwtPem, $state->kid),
            new Argon2Hasher,
            new HmacSigner($state->hmacKey),
            SecretBox::fromRawKey($this->boxKey($state)),
            $ids,
            self::problems(),
            new NullNotifier,
            new GlobalUrlPolicy($this->testMode),
            self::seed(),
            $state->seedPasswordHash,
        );
        $aforo->store = $state->store;
        $aforo->metrics = $state->metrics;

        return [$aforo, $ids];
    }

    /**
     * The key that seals webhook secrets. With `AFORO_WEBHOOK_SECRET_KEY` set it is derived at
     * boot and never stored beside the sealed secrets; test mode keeps a random key in the state.
     */
    public function boxKey(AppState $state): string
    {
        return $this->webhookKey !== null ? hash('sha256', $this->webhookKey, true) : $state->boxKey;
    }

    private function initialState(): AppState
    {
        $pem = $this->jwtKeyFile !== null ? (string) file_get_contents($this->jwtKeyFile) : Es256Issuer::generatePem();
        $boxKey = $this->webhookKey !== null ? hash('sha256', $this->webhookKey, true) : random_bytes(32);
        $seed = self::seed();
        $defaults = is_array($seed['defaults'] ?? null) ? $seed['defaults'] : [];
        $hash = (new Argon2Hasher)->hash((string) ($defaults['password'] ?? ''));

        return new AppState(
            SeedLoader::load($seed, $hash, SecretBox::fromRawKey($boxKey)),
            new Metrics,
            $pem,
            Es256Issuer::kidOf($pem),
            random_bytes(32),
            $this->webhookKey !== null ? '' : $boxKey,
            $hash,
        );
    }

    /** @return array<string, mixed> */
    private static function seed(): array
    {
        return self::$seed ??= self::readJson('seed-v1.json');
    }

    public static function validator(): SchemaValidator
    {
        return self::$validator ??= new SchemaValidator(self::openapi());
    }

    /** @return array<string, mixed> */
    private static function readJson(string $file): array
    {
        $data = json_decode((string) file_get_contents(self::contractPath($file)), true);
        if (! is_array($data)) {
            throw new RuntimeException("resources/contract/{$file} is not valid JSON.");
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
