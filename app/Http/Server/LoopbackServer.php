<?php

declare(strict_types=1);

namespace App\Http\Server;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A one-worker HTTP/1.1 server for local-lite (ADR 0007). It replaces `php -S`, which answers
 * methods it does not know (such as `QUERY`) with its own 501 page before PHP runs, so the API
 * could not return the contract's 405. Every request goes through the Laravel HTTP kernel, one
 * connection at a time, and each response closes its connection.
 */
final class LoopbackServer
{
    private const MAX_HEAD = 65_536;

    /** Bodies above this are refused here; the API's own limit (64 KiB) is lower. */
    private const MAX_BODY = 1_048_576;

    private const IO_TIMEOUT = 10;

    public function __construct(private readonly Kernel $kernel, private readonly string $scriptFilename) {}

    public function serve(string $host, int $port): never
    {
        $context = stream_context_create(['socket' => ['backlog' => 511]]);
        $server = @stream_socket_server("tcp://{$host}:{$port}", $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($server === false) {
            throw new RuntimeException("Cannot listen on {$host}:{$port}: {$message}");
        }
        while (true) {
            $connection = @stream_socket_accept($server, 3600, $peer);
            if ($connection === false) {
                continue;
            }
            try {
                $this->handle($connection, (string) $peer, $host, $port);
            } catch (Throwable $error) {
                report($error);
            } finally {
                fclose($connection);
            }
        }
    }

    /** @param  resource  $connection */
    private function handle($connection, string $peer, string $host, int $port): void
    {
        stream_set_timeout($connection, self::IO_TIMEOUT);
        $head = $this->readHead($connection);
        if ($head === null) {
            return;
        }
        [$method, $target, $protocol, $headers] = $head;
        if (str_contains(strtolower($headers['expect'] ?? ''), '100-continue')) {
            self::write($connection, "HTTP/1.1 100 Continue\r\n\r\n");
        }
        $body = $this->readBody($connection, $headers);
        if ($body === null) {
            self::write($connection, "HTTP/1.1 413 Content Too Large\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

            return;
        }

        try {
            $request = $this->request($method, $target, $protocol, $headers, $body, $peer, $host, $port);
            $response = $this->kernel->handle($request);
            ob_start();
            $response->sendContent();
            $content = (string) ob_get_clean();
        } catch (Throwable $error) {
            report($error);
            self::write($connection, "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

            return;
        }
        self::write($connection, self::serialize($response, $content, $method === 'HEAD'));
        $this->kernel->terminate($request, $response);
    }

    /**
     * @param  resource  $connection
     * @return null|array{0: string, 1: string, 2: string, 3: array<array-key, string>}
     */
    private function readHead($connection): ?array
    {
        $line = fgets($connection, self::MAX_HEAD);
        if ($line === false || preg_match('#^([!-~]+) (\S+) (HTTP/1\.[01])\r?\n$#', $line, $m) !== 1) {
            return null;
        }
        $headers = [];
        $size = strlen($line);
        while (($line = fgets($connection, self::MAX_HEAD)) !== false) {
            $size += strlen($line);
            if ($size > self::MAX_HEAD) {
                return null;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                return [$m[1], $m[2], $m[3], $headers];
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                return null;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            $headers[$name] = isset($headers[$name]) ? $headers[$name].', '.$value : $value;
        }

        return null;
    }

    /**
     * @param  resource  $connection
     * @param  array<array-key, string>  $headers
     */
    private function readBody($connection, array $headers): ?string
    {
        if (str_contains(strtolower($headers['transfer-encoding'] ?? ''), 'chunked')) {
            $body = '';
            while (($line = fgets($connection, 1024)) !== false) {
                $size = hexdec(trim(explode(';', $line)[0]));
                if (! is_int($size) || strlen($body) + $size > self::MAX_BODY) {
                    return null;
                }
                if ($size === 0) {
                    while (($trailer = fgets($connection, self::MAX_HEAD)) !== false && rtrim($trailer, "\r\n") !== '') {
                        // trailers are ignored
                    }

                    return $body;
                }
                $body .= self::readExactly($connection, $size);
                fgets($connection, 3);
            }

            return $body;
        }
        $length = (int) ($headers['content-length'] ?? 0);
        if ($length > self::MAX_BODY) {
            return null;
        }

        return $length > 0 ? self::readExactly($connection, $length) : '';
    }

    /** @param  resource  $connection */
    private static function readExactly($connection, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && ! feof($connection)) {
            $chunk = fread($connection, max(1, min(65_536, $length - strlen($data))));
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($connection)['timed_out'])) {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    /** @param  array<array-key, string>  $headers */
    private function request(string $method, string $target, string $protocol, array $headers, string $body, string $peer, string $host, int $port): Request
    {
        $colon = strrpos($peer, ':');
        $queryString = (string) (parse_url('http://x'.$target, PHP_URL_QUERY) ?? '');
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $target,
            'QUERY_STRING' => $queryString,
            'SERVER_PROTOCOL' => $protocol,
            'SERVER_NAME' => $host,
            'SERVER_ADDR' => $host,
            'SERVER_PORT' => (string) $port,
            'REMOTE_ADDR' => trim($colon === false ? $peer : substr($peer, 0, $colon), '[]'),
            'REMOTE_PORT' => $colon === false ? '' : substr($peer, $colon + 1),
            'SCRIPT_NAME' => '/index.php',
            'PHP_SELF' => '/index.php',
            'SCRIPT_FILENAME' => $this->scriptFilename,
            'REQUEST_TIME' => time(),
            'REQUEST_TIME_FLOAT' => microtime(true),
        ];
        foreach ($headers as $name => $value) {
            // A numeric header name (`0:`) becomes an int array key.
            $key = strtoupper(str_replace('-', '_', (string) $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
        }
        parse_str($queryString, $query);

        return new Request($query, [], [], [], [], $server, $body);
    }

    private static function serialize(Response $response, string $content, bool $head): string
    {
        $status = $response->getStatusCode();
        $text = Response::$statusTexts[$status] ?? '';
        $out = "HTTP/1.1 {$status} {$text}\r\n";
        $response->headers->remove('Connection');
        $response->headers->remove('Transfer-Encoding');
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (strcasecmp($name, 'Content-Length') === 0) {
                continue;
            }
            foreach ($values as $value) {
                $out .= $name.': '.$value."\r\n";
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $out .= 'Set-Cookie: '.$cookie."\r\n";
        }
        $noBody = $status < 200 || $status === 204 || $status === 304;
        if (! $noBody) {
            $out .= 'Content-Length: '.strlen($content)."\r\n";
        }

        return $out."Connection: close\r\n\r\n".($head || $noBody ? '' : $content);
    }

    /** @param  resource  $connection */
    private static function write($connection, string $data): void
    {
        while ($data !== '') {
            $written = @fwrite($connection, $data);
            if ($written === false || $written === 0) {
                return;
            }
            $data = substr($data, $written);
        }
    }
}
