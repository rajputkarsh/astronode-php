<?php

declare(strict_types=1);

namespace Astronode\ApiClient;

use Astronode\ApiClient\Exception\ApiException;
use Astronode\ApiClient\Exception\ConnectionException;
use Astronode\ApiClient\Exception\TimeoutException;

/**
 * Shared HTTP transport (curl): bearer auth, timeouts, bounded retries with
 * server-directed backoff, and error-envelope mapping. The same contract as
 * the TypeScript and Python clients:
 *
 * - retries 429, 500, 502, 503 and 504, plus timeouts and network errors,
 *   at most `maxRetries` times (default 2);
 * - waits `Retry-After` (seconds or an HTTP date), else `x-ratelimit-reset`
 *   (epoch seconds, or seconds from now), else exponential backoff
 *   (250 ms, 500 ms, ... + up to 30% jitter, capped at 10 s);
 * - maps every other non-2xx to {@see ApiException}.
 *
 * @internal Use {@see Client}.
 */
final class Transport
{
    public const RETRYABLE = [429, 500, 502, 503, 504];
    public const DEFAULT_TIMEOUT = 30.0;
    public const DEFAULT_RETRIES = 2;

    private string $baseUrl;
    /** @var callable(int):void */
    private $sleep;

    /**
     * @param array<string,string> $headers extra headers on every request
     * @param (callable(int):void)|null $sleep milliseconds sleeper (tests inject one)
     */
    public function __construct(
        private string $apiKey,
        string $baseUrl,
        private float $timeout = self::DEFAULT_TIMEOUT,
        private int $maxRetries = self::DEFAULT_RETRIES,
        private array $headers = [],
        ?callable $sleep = null,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('astronode/api-client: `apiKey` is required');
        }
        if ($baseUrl === '') {
            throw new \InvalidArgumentException('astronode/api-client: `baseUrl` is required');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->sleep = $sleep ?? static function (int $ms): void {
            if ($ms > 0) {
                usleep($ms * 1000);
            }
        };
    }

    /**
     * Send one request (with retries) and return the decoded JSON body, or
     * null for an empty success.
     *
     * @param array<string,mixed>|null $query
     * @param array<string,mixed> $options timeout, maxRetries, idempotencyKey, headers
     */
    public function send(string $method, string $path, ?array $query = null, mixed $body = null, array $options = []): mixed
    {
        [$status, $text] = $this->exchange($method, $path, $query, $body, $options, 'application/json');
        if ($status === 204 || $text === '') {
            return null;
        }
        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ApiException($status, 'INVALID_JSON', 'The response was not valid JSON: ' . substr($text, 0, 300));
        }
    }

    /**
     * Send one request (with retries) and return the raw bytes of a file
     * response (a report PDF). Errors are still the API's JSON error body,
     * thrown as {@see ApiException} like any other call.
     *
     * @param array<string,mixed>|null $query
     * @param array<string,mixed> $options timeout, maxRetries, idempotencyKey, headers
     */
    public function sendBytes(string $method, string $path, ?array $query = null, mixed $body = null, array $options = []): string
    {
        return $this->exchange($method, $path, $query, $body, $options, 'application/pdf, application/json')[1];
    }

    /**
     * @param array<string,mixed>|null $query
     * @param array<string,mixed> $options
     * @return array{0:int,1:string} status and raw body of the 2xx response
     */
    private function exchange(string $method, string $path, ?array $query, mixed $body, array $options, string $accept): array
    {
        $timeout = (float) ($options['timeout'] ?? $this->timeout);
        $maxRetries = (int) ($options['maxRetries'] ?? $this->maxRetries);
        $url = $this->url($path, $query);
        $hasBody = $body !== null;
        $payload = $hasBody ? self::encode($body) : null;
        $headers = $this->headerLines($hasBody, $options, $accept);

        $attempt = 0;
        while (true) {
            [$status, $respHeaders, $text, $errno, $error] = $this->exec($method, $url, $headers, $payload, $timeout);

            if ($errno !== 0) {
                if ($attempt < $maxRetries) {
                    $attempt++;
                    ($this->sleep)(self::backoffMs($attempt));
                    continue;
                }
                if ($errno === CURLE_OPERATION_TIMEDOUT) {
                    throw new TimeoutException($timeout);
                }
                throw new ConnectionException(sprintf('network error calling %s %s: %s', $method, $path, $error));
            }

            if ($status >= 200 && $status < 300) {
                return [$status, $text];
            }

            if (in_array($status, self::RETRYABLE, true) && $attempt < $maxRetries) {
                $attempt++;
                $hinted = self::retryAfterMs($respHeaders);
                ($this->sleep)($hinted ?? self::backoffMs($attempt));
                continue;
            }

            throw self::toApiException($status, $respHeaders, $text);
        }
    }

    /** @param array<string,mixed>|null $query */
    private function url(string $path, ?array $query): string
    {
        $url = $this->baseUrl . $path;
        if ($query) {
            $pairs = [];
            foreach ($query as $k => $v) {
                if ($v === null) {
                    continue;
                }
                if (is_bool($v)) {
                    $v = $v ? 'true' : 'false';
                }
                $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
            if ($pairs) {
                $url .= (str_contains($url, '?') ? '&' : '?') . implode('&', $pairs);
            }
        }
        return $url;
    }

    /**
     * @param array<string,mixed> $options
     * @return list<string>
     */
    private function headerLines(bool $hasBody, array $options, string $accept): array
    {
        $h = [
            'authorization' => 'Bearer ' . $this->apiKey,
            'accept' => $accept,
            'x-sdk' => Version::SDK,
        ];
        foreach ($this->headers as $k => $v) {
            $h[strtolower((string) $k)] = (string) $v;
        }
        foreach (($options['headers'] ?? []) as $k => $v) {
            $h[strtolower((string) $k)] = (string) $v;
        }
        if (isset($options['idempotencyKey']) && $options['idempotencyKey'] !== '') {
            $h['idempotency-key'] = (string) $options['idempotencyKey'];
        }
        if ($hasBody) {
            $h['content-type'] = 'application/json';
        }
        // `Expect: 100-continue` adds a round trip to every POST; turn it off.
        $lines = ['Expect:'];
        foreach ($h as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        return $lines;
    }

    /**
     * @param list<string> $headers
     * @return array{0:int,1:array<string,string>,2:string,3:int,4:string}
     */
    private function exec(string $method, string $url, array $headers, ?string $payload, float $timeout): array
    {
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) round($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($timeout * 1000),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $text = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch); // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5
        return [$status, $respHeaders, is_string($text) ? $text : '', $errno, $error];
    }

    /**
     * JSON for a request body. An empty PHP array is sent as `{}` (every body
     * in this API is an object); nested empty objects need `new \stdClass()`.
     */
    public static function encode(mixed $body): string
    {
        if ($body === []) {
            return '{}';
        }
        return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Milliseconds the server asked us to wait, or null.
     *
     * @param array<string,string> $headers lower-cased names
     */
    public static function retryAfterMs(array $headers, ?float $nowMs = null): ?int
    {
        $nowMs ??= microtime(true) * 1000;
        $ra = $headers['retry-after'] ?? null;
        if ($ra !== null && $ra !== '') {
            if (is_numeric($ra)) {
                return max(0, (int) ((float) $ra * 1000));
            }
            $ts = strtotime($ra);
            if ($ts !== false) {
                return max(0, (int) ($ts * 1000 - $nowMs));
            }
        }
        $reset = $headers['x-ratelimit-reset'] ?? null;
        if ($reset !== null && is_numeric($reset)) {
            $epoch = (float) $reset;
            $ms = $epoch > 1e6 ? $epoch * 1000 - $nowMs : $epoch * 1000;
            if ($ms > 0) {
                return (int) $ms;
            }
        }
        return null;
    }

    /** Exponential backoff with jitter for retry `$attempt` (1-based). */
    public static function backoffMs(int $attempt): int
    {
        $base = 250 * (2 ** ($attempt - 1));
        return (int) min($base + (mt_rand() / mt_getrandmax()) * 0.3 * $base, 10_000);
    }

    /** @param array<string,string> $headers */
    public static function toApiException(int $status, array $headers, string $text): ApiException
    {
        $body = null;
        if ($text !== '') {
            try {
                $body = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $body = null;
            }
        }
        if (is_array($body) && is_array($body['error'] ?? null) && is_string($body['error']['code'] ?? null)) {
            $err = $body['error'];
            return new ApiException(
                $status,
                $err['code'],
                (string) ($err['message'] ?? ''),
                is_string($body['request_id'] ?? null) ? $body['request_id'] : null,
                $err['details'] ?? null,
                self::retryAfterMs($headers),
            );
        }
        return new ApiException(
            $status,
            'HTTP_' . $status,
            $text !== '' ? substr($text, 0, 300) : 'HTTP ' . $status,
            null,
            null,
            self::retryAfterMs($headers),
        );
    }
}
