<?php

declare(strict_types=1);

namespace App\Infrastructure\Webhooks;

use App\Application\Ports\UrlPolicy;

/**
 * Webhook target rules (spec §3.6): outside test mode only `https` URLs whose every resolved
 * address is globally routable; test mode also accepts `http` and loopback or private hosts.
 */
final readonly class GlobalUrlPolicy implements UrlPolicy
{
    /** @param  null|\Closure(string): list<string>  $resolve  host => addresses (tests may inject) */
    public function __construct(private bool $testMode, private ?\Closure $resolve = null) {}

    public function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($this->testMode) {
            return in_array($scheme, ['http', 'https'], true);
        }
        if ($scheme !== 'https') {
            return false;
        }
        $addresses = $this->addresses(trim($parts['host'], '[]'));

        return $addresses !== [] && array_reduce($addresses, static fn (bool $ok, string $ip): bool => $ok && self::isGlobal($ip), true);
    }

    public static function isGlobal(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = (string) inet_pton($ip);
        if (strlen($packed) === 4) {
            $first = ord($packed[0]);
            $second = ord($packed[1]);

            return ! ($first === 0 || $first === 127 || $first >= 224
                || ($first === 100 && $second >= 64 && $second <= 127)
                || ($first === 169 && $second === 254)
                || ($first === 192 && $second === 0 && ord($packed[2]) === 0)
                || ($first === 198 && ($second === 18 || $second === 19)));
        }
        $first = ord($packed[0]);
        if ($first === 0xFF || ($first & 0xFE) === 0xFC || ($first === 0xFE && (ord($packed[1]) & 0xC0) === 0x80)) {
            return false;
        }
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::isGlobal((string) inet_ntop(substr($packed, 12)));
        }

        return ! str_starts_with(bin2hex($packed), '20010db8');
    }

    /** @return list<string> */
    private function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if ($this->resolve !== null) {
            return ($this->resolve)($host);
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $found = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $found[] = $ip;
            }
        }

        return $found;
    }
}
