<?php

declare(strict_types=1);

namespace Astronode\ApiClient;

use Astronode\ApiClient\Generated\GeneratedClient;

/**
 * AstroNode API client.
 *
 * Two ways to call:
 *
 * 1. **Named methods** - one per API operation, grouped by area and generated
 *    from the OpenAPI spec: `$client->charts->birth([...])`,
 *    `$client->dasha->vimshottari([...])`, `$client->doshas->sadeSati([...])`,
 *    `$client->reports->get(['id' => ...])`. Each returns the unwrapped `data`;
 *    `$client->reports->pdf(['id' => ...])` returns the PDF bytes as a string.
 * 2. **Raw requests** - `$client->request('POST', '/v1/<any>', body: [...])`
 *    returns the full `request_id` / `data` / `interpretation` / `meta`
 *    envelope; `$client->data(...)` returns just `data`.
 *
 * Responses are decoded JSON as associative arrays.
 *
 * ```php
 * $client = new Client(apiKey: getenv('ASTRONODE_API_KEY'), baseUrl: 'https://api.astronode.dev');
 * $chart = $client->charts->birth([
 *     'date' => '1993-07-04', 'time' => '09:27:11',
 *     'lat' => 31.7473, 'lng' => 77.7754, 'tz_offset_minutes' => 330,
 * ]);
 * ```
 *
 * Per-call `$options` (named methods and raw requests): `query` (array),
 * `timeout` (seconds), `maxRetries`, `idempotencyKey` (sent as
 * `Idempotency-Key`), `headers` (array).
 */
final class Client extends GeneratedClient
{
    private Transport $transport;

    /**
     * @param string $apiKey your `aie_live_...` / `aie_test_...` key
     * @param string $baseUrl e.g. `https://api.astronode.dev`
     * @param float $timeout seconds per attempt (default 30)
     * @param int $maxRetries retries for 429/5xx/timeouts/network errors (default 2)
     * @param array<string,string> $headers extra headers on every request
     * @param (callable(int):void)|null $sleep milliseconds sleeper, for tests
     */
    public function __construct(
        string $apiKey,
        string $baseUrl,
        float $timeout = Transport::DEFAULT_TIMEOUT,
        int $maxRetries = Transport::DEFAULT_RETRIES,
        array $headers = [],
        ?callable $sleep = null,
    ) {
        $this->transport = new Transport($apiKey, $baseUrl, $timeout, $maxRetries, $headers, $sleep);
        $this->wireResources();
    }

    /**
     * Call any endpoint; returns the full success envelope.
     *
     * @param array<string,mixed>|null $pathParams values for `{name}` segments
     * @param array<string,mixed> $options query, timeout, maxRetries, idempotencyKey, headers
     * @return array<string,mixed>|null
     */
    public function request(string $method, string $path, mixed $body = null, ?array $pathParams = null, array $options = []): mixed
    {
        $query = $options['query'] ?? null;
        return $this->transport->send(strtoupper($method), self::fillPath($path, $pathParams), $query, $body, $options);
    }

    /**
     * Same as {@see request()} but returns just the unwrapped `data`.
     *
     * @param array<string,mixed>|null $pathParams
     * @param array<string,mixed> $options
     */
    public function data(string $method, string $path, mixed $body = null, ?array $pathParams = null, array $options = []): mixed
    {
        $env = $this->request($method, $path, $body, $pathParams, $options);
        // A few endpoints (GET /v1/health) answer without the envelope: their
        // whole body is the payload.
        return is_array($env) && array_key_exists('data', $env) ? $env['data'] : $env;
    }

    /**
     * Call an endpoint that returns a file (`GET /v1/reports/{id}/pdf`) and
     * return its raw bytes. Errors are thrown as
     * {@see Exception\ApiException}, like any other call.
     *
     * @param array<string,mixed>|null $pathParams
     * @param array<string,mixed> $options
     */
    public function bytes(string $method, string $path, mixed $body = null, ?array $pathParams = null, array $options = []): string
    {
        $query = $options['query'] ?? null;
        return $this->transport->sendBytes(strtoupper($method), self::fillPath($path, $pathParams), $query, $body, $options);
    }

    /** @param array<string,mixed>|null $params */
    public static function fillPath(string $path, ?array $params): string
    {
        if (!str_contains($path, '{')) {
            return $path;
        }
        return (string) preg_replace_callback('/\{([^}]+)\}/', static function (array $m) use ($path, $params): string {
            $key = $m[1];
            if ($params === null || !array_key_exists($key, $params)) {
                throw new \InvalidArgumentException(sprintf("astronode/api-client: missing path param '%s' for %s", $key, $path));
            }
            return rawurlencode((string) $params[$key]);
        }, $path);
    }
}
