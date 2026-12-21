<?php

declare(strict_types=1);

namespace App\Infrastructure\Webhooks;

use App\Application\Aforo;
use App\Application\Model\Delivery;
use App\Infrastructure\Persistence\AppState;
use App\Infrastructure\Runtime\AforoRuntime;
use App\Infrastructure\Security\SecretBox;
use DateInterval;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Throwable;

/**
 * Sends due webhook deliveries (spec §3.6). Picking and recording run under the snapshot
 * lock; the HTTP call runs outside it so the API keeps answering while a receiver is slow.
 */
final class OutboxWorker
{
    public const MAX_ATTEMPTS = 7;

    public const TIMEOUT = 10;

    private readonly ClientInterface $http;

    public function __construct(private readonly AforoRuntime $runtime, ?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => self::TIMEOUT, 'connect_timeout' => self::TIMEOUT, 'allow_redirects' => false, 'http_errors' => false]);
    }

    /**
     * Returns deliveries a crashed worker left in flight to the queue. Only the long-running
     * worker calls it at start: there is one such worker (ADR 0006), so none is really in flight.
     */
    public function recover(): int
    {
        return $this->runtime->run(static function (Aforo $aforo): int {
            $count = 0;
            foreach ($aforo->store->deliveries->where('status', 'pending') as $delivery) {
                if ($delivery->inFlight) {
                    $delivery->inFlight = false;
                    $count++;
                }
            }

            return $count;
        });
    }

    /** Runs one polling step and returns how many deliveries were attempted. */
    public function step(): int
    {
        /** @var list<array{id: string, url: string, secret: string, body: string, type: string}> $jobs */
        $jobs = $this->runtime->run(fn (Aforo $aforo, AppState $state): array => $this->pick($aforo, $state));
        foreach ($jobs as $job) {
            $status = $this->send($job);
            $this->runtime->run(fn (Aforo $aforo): null => $this->record($aforo, $job['id'], $status));
        }

        return count($jobs);
    }

    /** @return list<array{id: string, url: string, secret: string, body: string, type: string}> */
    private function pick(Aforo $aforo, AppState $state): array
    {
        $store = $aforo->store;
        $deliveries = $store->deliveries->where('status', 'pending'); // in flight ones are pending too
        usort($deliveries, static fn (Delivery $a, Delivery $b): int => $a->seq <=> $b->seq);
        $now = microtime(true);
        $seen = [];
        $jobs = [];
        $box = SecretBox::fromRawKey($this->runtime->boxKey($state));
        foreach ($deliveries as $delivery) {
            $pair = $delivery->webhookId.'|'.$delivery->resourceId;
            if (! $delivery->inFlight && $delivery->status !== 'pending') {
                continue;
            }
            if (isset($seen[$pair])) {
                continue;
            }
            $seen[$pair] = true;
            $webhook = $store->webhooks[$delivery->webhookId] ?? null;
            if ($delivery->inFlight || $delivery->dueMonotonic > $now || $webhook === null) {
                continue;
            }
            $delivery->inFlight = true;
            $delivery->attempts++;
            $jobs[] = [
                'id' => $delivery->id,
                'url' => $webhook->url,
                'secret' => $box->open($webhook->sealedSecret),
                'body' => $delivery->body,
                'type' => $delivery->eventType,
            ];
        }

        return $jobs;
    }

    /** @param  array{id: string, url: string, secret: string, body: string, type: string}  $job */
    private function send(array $job): ?int
    {
        $pin = (new GlobalUrlPolicy($this->runtime->testMode))->pin($job['url']);
        if ($pin === null) {
            return null;
        }
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$job['body'], $job['secret']);
        try {
            // `stream`: only the status is read, so a receiver cannot make the worker buffer its body.
            $response = $this->http->request('POST', $job['url'], [
                'stream' => true,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Aforo-Event-Type' => $job['type'],
                    'Aforo-Delivery-Id' => $job['id'],
                    'Aforo-Signature' => "t={$timestamp},v1={$signature}",
                ],
                'body' => $job['body'],
            ] + self::resolveOption($job['url'], $pin));
            $response->getBody()->close();

            return $response->getStatusCode();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Connects to the addresses the policy checked instead of resolving the host again.
     *
     * @param  list<string>  $pin
     * @return array<string, mixed>
     */
    private static function resolveOption(string $url, array $pin): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($pin === [] || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }
        $port = parse_url($url, PHP_URL_PORT) ?? 443;
        $ips = implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? '['.$ip.']' : $ip, $pin));

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ips}"]]];
    }

    private function record(Aforo $aforo, string $id, ?int $status): null
    {
        $delivery = $aforo->store->deliveries[$id] ?? null;
        if ($delivery === null) {
            return null;
        }
        $now = $aforo->now();
        $delivery->inFlight = false;
        $delivery->lastAttemptAt = $now;
        $delivery->responseStatus = $status;
        if ($status !== null && $status >= 200 && $status < 300) {
            $delivery->status = 'succeeded';
            $delivery->nextAttemptAt = null;
        } elseif ($delivery->redeliverRequested) {
            $delivery->status = 'pending';
            $delivery->nextAttemptAt = $now;
            $delivery->dueMonotonic = microtime(true);
        } elseif ($delivery->attempts >= self::MAX_ATTEMPTS) {
            $delivery->status = 'failed';
            $delivery->nextAttemptAt = null;
        } else {
            $wait = 60 * 2 ** ($delivery->attempts - 1);
            $delivery->status = 'pending';
            $delivery->nextAttemptAt = $now->add(new DateInterval('PT'.$wait.'S'));
            $delivery->dueMonotonic = microtime(true) + $wait;
        }
        $delivery->redeliverRequested = false;

        return null;
    }
}
