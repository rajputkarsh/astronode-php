<?php

declare(strict_types=1);

namespace Astronode\ApiClient\Tests;

use Astronode\ApiClient\Client;
use Astronode\ApiClient\Exception\ApiException;
use Astronode\ApiClient\Exception\AstroException;
use Astronode\ApiClient\Exception\ConnectionException;
use Astronode\ApiClient\Exception\TimeoutException;
use Astronode\ApiClient\Transport;
use Astronode\ApiClient\Version;

/** Unit tests against a local stub server (tests/stub/router.php). */
final class UnitTest
{
    private const PORT = 4033;
    private const CLOSED_PORT = 4039;

    public static function run(Harness $h): bool
    {
        $state = sys_get_temp_dir() . '/astronode-php-stub-' . getmypid();
        @mkdir($state);
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, __DIR__ . '/stub/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['STUB_STATE_DIR' => $state],
        );
        if (!is_resource($proc)) {
            echo "could not start the stub server\n";
            return false;
        }
        try {
            $up = false;
            for ($i = 0; $i < 50 && !$up; $i++) {
                usleep(100_000);
                $up = @fsockopen('127.0.0.1', self::PORT) !== false;
            }
            if (!$up) {
                echo "stub server did not come up on " . self::PORT . "\n";
                return false;
            }
            self::tests($h, 'http://127.0.0.1:' . self::PORT);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            array_map('unlink', glob($state . '/*') ?: []);
            @rmdir($state);
        }
        return $h->summary();
    }

    /** @param list<int> $sleeps */
    private static function client(string $base, array &$sleeps, array $opts = []): Client
    {
        return new Client(
            apiKey: $opts['apiKey'] ?? 'aie_test_stub',
            baseUrl: $base,
            timeout: $opts['timeout'] ?? 5.0,
            maxRetries: $opts['maxRetries'] ?? 2,
            headers: $opts['headers'] ?? [],
            sleep: static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        );
    }

    private static function tests(Harness $h, string $base): void
    {
        $sleeps = [];

        $h->test('constructor requires apiKey and baseUrl', static function () use ($base): void {
            Harness::throws(\InvalidArgumentException::class, static fn () => new Client('', $base));
            Harness::throws(\InvalidArgumentException::class, static fn () => new Client('k', ''));
        });

        $h->test('sends bearer auth, accept, x-sdk; no Expect header', static function () use ($base, &$sleeps): void {
            $d = self::client($base . '/', $sleeps)->data('GET', '/v1/echo');
            Harness::eq('Bearer aie_test_stub', $d['headers']['authorization'] ?? null, 'authorization');
            Harness::eq('application/json', $d['headers']['accept'] ?? null, 'accept');
            Harness::eq('astronode-api-client-php/' . Version::VERSION, $d['headers']['x-sdk'] ?? null, 'x-sdk');
            Harness::true(!isset($d['headers']['expect']), 'no Expect header');
            Harness::true(!isset($d['headers']['content-type']), 'GET has no content-type');
            Harness::eq('', $d['body'], 'GET has no body');
            Harness::eq('/v1/echo', $d['path'], 'trailing slash on baseUrl is trimmed');
        });

        $h->test('client and per-call headers, idempotency key', static function () use ($base, &$sleeps): void {
            $c = self::client($base, $sleeps, ['headers' => ['X-Team' => 'astro']]);
            $d = $c->data('POST', '/v1/echo', ['a' => 1], null, ['headers' => ['X-Call' => 'one'], 'idempotencyKey' => 'order-42']);
            Harness::eq('astro', $d['headers']['x-team'] ?? null, 'client header');
            Harness::eq('one', $d['headers']['x-call'] ?? null, 'per-call header');
            Harness::eq('order-42', $d['headers']['idempotency-key'] ?? null, 'idempotency key');
            Harness::eq('application/json', $d['headers']['content-type'] ?? null, 'content-type on a body');
        });

        $h->test('JSON bodies: {} for [], floats, unicode, nested objects', static function () use ($base, &$sleeps): void {
            $c = self::client($base, $sleeps);
            Harness::eq('{}', $c->data('POST', '/v1/echo', [])['body'], 'empty array -> {}');
            $body = $c->data('POST', '/v1/echo', ['lat' => 31.0, 'name' => 'मुंबई/x', 'interpretation' => new \stdClass()])['body'];
            Harness::eq('{"lat":31.0,"name":"मुंबई/x","interpretation":{}}', $body, 'encoded body');
        });

        $h->test('full envelope from request(), data from data()', static function () use ($base, &$sleeps): void {
            $c = self::client($base, $sleeps);
            $env = $c->request('get', '/v1/echo');
            Harness::eq(['request_id', 'data', 'interpretation', 'meta'], array_keys($env), 'envelope keys');
            Harness::eq('GET', $env['data']['method'], 'method upper-cased');
            Harness::eq($env['data'], $c->data('GET', '/v1/echo'), 'data() unwraps');
        });

        $h->test('path params are encoded; a missing one throws', static function () use ($base, &$sleeps): void {
            $c = self::client($base, $sleeps);
            Harness::eq('/v1/echo/a%20b%2Fc%3F', $c->data('GET', '/v1/echo/{id}', null, ['id' => 'a b/c?'])['path'], 'encoded segment');
            Harness::eq('/v1/x/Aries/2026', Client::fillPath('/v1/x/{sign}/{year}', ['sign' => 'Aries', 'year' => 2026]));
            Harness::throws(\InvalidArgumentException::class, static fn () => $c->data('GET', '/v1/echo/{id}'));
        });

        $h->test('query params: encoded, booleans as true/false, nulls dropped', static function () use ($base, &$sleeps): void {
            $d = self::client($base, $sleeps)->data('GET', '/v1/echo', null, null, ['query' => ['at' => '2026-12-17T06:00:00+05:30', 'all' => true, 'raw' => false, 'skip' => null, 'q' => 'a&b']]);
            Harness::eq('at=2026-12-17T06%3A00%3A00%2B05%3A30&all=true&raw=false&q=a%26b', $d['raw_query'], 'query string');
            Harness::eq('2026-12-17T06:00:00+05:30', $d['query']['at'], 'round-trips');
        });

        $h->test('health has no envelope: the whole body is the payload', static function () use ($base, &$sleeps): void {
            $c = self::client($base, $sleeps);
            $body = ['status' => 'ok', 'checks' => ['db' => 'ok', 'engine' => 'ok'], 'uptime_seconds' => 42];
            Harness::eq($body, $c->meta->health(), 'meta->health()');
            Harness::eq($body, $c->data('GET', '/v1/health'), 'data()');
        });

        $h->test('reports->pdf returns the exact bytes', static function () use ($base, &$sleeps): void {
            $pdf = self::client($base, $sleeps)->reports->pdf(['id' => 'rep 1/x']);
            Harness::eq(
                bin2hex("%PDF-1.7\n\x00\xff\napplication/pdf, application/json\n/v1/reports/rep%201%2Fx/pdf"),
                bin2hex($pdf),
                'bytes, Accept header and escaped path',
            );
        });

        $h->test('reports->pdf throws the JSON error of a non-2xx', static function () use ($base, &$sleeps): void {
            $sleeps = [];
            $e = Harness::throws(ApiException::class, static fn () => self::client($base, $sleeps)->reports->pdf(['id' => 'rep_pending']));
            Harness::eq(409, $e->status, 'status');
            Harness::eq('REPORT_NOT_READY', $e->errorCode, 'code');
            Harness::eq('req_pdf', $e->requestId, 'request id');
            Harness::eq([], $sleeps, 'a 409 is not retried');
        });

        $h->test('204 returns null', static function () use ($base, &$sleeps): void {
            Harness::eq(null, self::client($base, $sleeps)->request('GET', '/v1/empty'));
        });

        $h->test('retries a 503 with exponential backoff, then succeeds', static function () use ($base): void {
            $sleeps = [];
            $d = self::client($base, $sleeps)->data('GET', '/v1/flaky/b503', null, null, ['query' => ['fails' => 1, 'status' => 503]]);
            Harness::eq(2, $d['attempts'], 'attempts');
            Harness::eq(1, count($sleeps), 'one wait');
            Harness::true($sleeps[0] >= 250 && $sleeps[0] <= 325, "first backoff 250-325 ms, got {$sleeps[0]}");
        });

        $h->test('honours Retry-After seconds on a 429', static function () use ($base): void {
            $sleeps = [];
            $d = self::client($base, $sleeps)->data('GET', '/v1/flaky/ra429', null, null, ['query' => ['fails' => 1, 'status' => 429, 'ra' => '2']]);
            Harness::eq(2, $d['attempts'], 'attempts');
            Harness::eq([2000], $sleeps, 'waited Retry-After');
        });

        $h->test('honours Retry-After as an HTTP date', static function () use ($base): void {
            $sleeps = [];
            $date = gmdate('D, d M Y H:i:s \G\M\T', time() + 4);
            self::client($base, $sleeps)->data('GET', '/v1/flaky/radate', null, null, ['query' => ['fails' => 1, 'status' => 429, 'ra' => $date]]);
            Harness::true(count($sleeps) === 1 && $sleeps[0] > 2000 && $sleeps[0] <= 4000, 'waited until the date: ' . json_encode($sleeps));
        });

        $h->test('falls back to x-ratelimit-reset (seconds and epoch)', static function () use ($base): void {
            $sleeps = [];
            self::client($base, $sleeps)->data('GET', '/v1/flaky/reset-rel', null, null, ['query' => ['fails' => 1, 'status' => 429, 'reset' => '3']]);
            Harness::eq([3000], $sleeps, 'relative seconds');
            $sleeps2 = [];
            self::client($base, $sleeps2)->data('GET', '/v1/flaky/reset-abs', null, null, ['query' => ['fails' => 1, 'status' => 429, 'reset' => (string) (time() + 5)]]);
            Harness::true(count($sleeps2) === 1 && $sleeps2[0] > 3000 && $sleeps2[0] <= 5000, 'epoch: ' . json_encode($sleeps2));
        });

        $h->test('gives up after maxRetries and throws the last error', static function () use ($base): void {
            $sleeps = [];
            $e = Harness::throws(ApiException::class, static function () use ($base, &$sleeps) { return self::client($base, $sleeps)->data('GET', '/v1/flaky/exhaust', null, null, ['query' => ['fails' => 9, 'status' => 502]]); });
            Harness::eq(502, $e->status, 'status');
            Harness::eq(2, count($sleeps), 'two retries (three attempts)');
            $sleeps = [];
            Harness::throws(ApiException::class, static function () use ($base, &$sleeps) { return self::client($base, $sleeps)->data('GET', '/v1/flaky/exhaust', null, null, ['query' => ['fails' => 99, 'status' => 502], 'maxRetries' => 0]); });
            Harness::eq([], $sleeps, 'per-call maxRetries 0');
        });

        $h->test('does not retry 400/401/403/404/409/422', static function () use ($base): void {
            foreach ([400, 401, 403, 404, 409, 422] as $status) {
                $sleeps = [];
                $e = Harness::throws(ApiException::class, static function () use ($base, &$sleeps, $status) { return self::client($base, $sleeps)->data('GET', '/v1/flaky/nr' . $status, null, null, ['query' => ['fails' => 1, 'status' => $status]]); });
                Harness::eq($status, $e->status, 'status');
                Harness::eq([], $sleeps, "no retry for {$status}");
            }
        });

        $h->test('maps the error envelope onto ApiException', static function () use ($base, &$sleeps): void {
            $e = Harness::throws(ApiException::class, static fn () => self::client($base, $sleeps)->data('POST', '/v1/error/400', ['x' => 1]));
            Harness::true($e instanceof AstroException, 'extends AstroException');
            Harness::eq(400, $e->status, 'status');
            Harness::eq(400, $e->getCode(), 'getCode() is the status');
            Harness::eq('VALIDATION_ERROR', $e->errorCode, 'code');
            Harness::eq('bad thing', $e->errorMessage, 'message');
            Harness::eq('req_err_400', $e->requestId, 'request id');
            Harness::eq([['path' => 'date', 'message' => 'Required']], $e->details, 'details');
            Harness::eq('[400 VALIDATION_ERROR] bad thing', $e->getMessage(), 'message format');
            Harness::true($e->isValidationError() && !$e->isAuthError() && !$e->isRateLimited(), 'predicates');
        });

        $h->test('rate-limit and auth predicates, retryAfterMs', static function () use ($base, &$sleeps): void {
            $c = self::client($base, $sleeps, ['maxRetries' => 0]);
            $e = Harness::throws(ApiException::class, static fn () => $c->data('GET', '/v1/error/429', null, null, ['query' => ['code' => 'RATE_LIMITED', 'ra' => '5']]));
            Harness::true($e->isRateLimited(), 'isRateLimited');
            Harness::eq(5000, $e->retryAfterMs, 'retryAfterMs');
            Harness::eq('RATE_LIMITED', $e->errorCode, 'code');
            foreach ([401, 403] as $s) {
                $e = Harness::throws(ApiException::class, static fn () => $c->data('GET', '/v1/error/' . $s, null, null, ['query' => ['code' => 'UNAUTHORIZED']]));
                Harness::true($e->isAuthError(), "isAuthError {$s}");
            }
        });

        $h->test('a non-JSON error becomes HTTP_<status>', static function () use ($base, &$sleeps): void {
            $e = Harness::throws(ApiException::class, static fn () => self::client($base, $sleeps, ['maxRetries' => 0])->data('GET', '/v1/error/500', null, null, ['query' => ['plain' => '1']]));
            Harness::eq('HTTP_500', $e->errorCode, 'code');
            Harness::eq('upstream exploded', $e->errorMessage, 'message');
            Harness::eq(null, $e->requestId, 'no request id');
        });

        $h->test('timeouts throw TimeoutException after retries', static function () use ($base): void {
            $sleeps = [];
            $c = self::client($base, $sleeps, ['timeout' => 0.3, 'maxRetries' => 1]);
            $e = Harness::throws(TimeoutException::class, static fn () => $c->data('GET', '/v1/slow', null, null, ['query' => ['ms' => 900]]));
            Harness::eq(0.3, $e->timeoutSeconds, 'timeout');
            Harness::eq(1, count($sleeps), 'retried once');
            $ok = $c->data('GET', '/v1/slow', null, null, ['query' => ['ms' => 50], 'timeout' => 5]);
            Harness::eq(['slow' => true], $ok, 'per-call timeout');
        });

        $h->test('connection failures throw ConnectionException after retries', static function (): void {
            $sleeps = [];
            $c = self::client('http://127.0.0.1:' . self::CLOSED_PORT, $sleeps);
            Harness::throws(ConnectionException::class, static fn () => $c->data('GET', '/v1/health'));
            Harness::eq(2, count($sleeps), 'two retries');
        });

        $h->test('retryAfterMs and backoffMs parsing', static function (): void {
            $now = 1_800_000_000_000.0;
            Harness::eq(1500, Transport::retryAfterMs(['retry-after' => '1.5'], $now));
            Harness::eq(0, Transport::retryAfterMs(['retry-after' => '-3'], $now));
            Harness::eq(10_000, Transport::retryAfterMs(['retry-after' => gmdate('D, d M Y H:i:s \G\M\T', 1_800_000_010)], $now));
            Harness::eq(7000, Transport::retryAfterMs(['x-ratelimit-reset' => '1800000007'], $now));
            Harness::eq(null, Transport::retryAfterMs(['x-ratelimit-reset' => '1799999990'], $now), 'reset in the past');
            Harness::eq(null, Transport::retryAfterMs([], $now));
            Harness::eq(2000, Transport::retryAfterMs(['retry-after' => '2', 'x-ratelimit-reset' => '9'], $now), 'Retry-After wins');
            for ($i = 0; $i < 200; $i++) {
                $b1 = Transport::backoffMs(1);
                $b3 = Transport::backoffMs(3);
                Harness::true($b1 >= 250 && $b1 <= 325 && $b3 >= 1000 && $b3 <= 1300, 'backoff bounds');
            }
            Harness::eq(10_000, Transport::backoffMs(10), 'capped at 10 s');
        });

        $h->test('every generated method calls its own operation', static function () use ($base, &$sleeps): void {
            $spec = json_decode((string) file_get_contents(dirname(__DIR__) . '/openapi.json'), true);
            $expected = [];
            foreach ($spec['paths'] as $path => $item) {
                // Skipped by the generator: the spec itself.
                if ($path === '/v1/openapi.json') {
                    continue;
                }
                foreach (['get', 'post', 'put', 'patch', 'delete'] as $verb) {
                    if (isset($item[$verb])) {
                        $expected[] = strtoupper($verb) . ' ' . $path;
                    }
                }
            }
            $c = self::client($base, $sleeps);
            $seen = [];
            $groups = 0;
            foreach ((new \ReflectionClass(Client::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
                $resource = $prop->getValue($c);
                $groups++;
                foreach ((new \ReflectionClass($resource))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                    if ($m->getDeclaringClass()->getName() !== get_class($resource)) {
                        continue;
                    }
                    $args = [];
                    $template = null;
                    foreach ($m->getParameters() as $p) {
                        if ($p->getName() === 'params') {
                            $args[] = ['id' => 'id-1', 'sign' => 'Aries', 'year' => 2026, 'slug' => 'slug-1', 'key' => 'k', 'name' => 'n', 'system' => 's', 'type' => 't', 'date' => '2026-01-01', 'number' => 7, 'card' => 'c', 'kind' => 'k', 'planet' => 'p', 'city' => 'c', 'spread' => 's', 'period' => 'p', 'lang' => 'en', 'tradition' => 't', 'animal' => 'a', 'body' => 'b'];
                        } elseif ($p->getName() === 'body') {
                            $args[] = ['probe' => true];
                        }
                    }
                    $d = $m->invokeArgs($resource, $args);
                    if (is_string($d)) {
                        // A file download: the stub ends the bytes with the path it saw.
                        $d = ['method' => 'GET', 'path' => substr($d, (int) strrpos($d, "\n") + 1)];
                    }
                    if (isset($d['uptime_seconds'])) {
                        // The stub's health body has no envelope, so it cannot echo the request.
                        $d = ['method' => 'GET', 'path' => '/v1/health'];
                    }
                    $hasBody = in_array('body', array_map(static fn ($p) => $p->getName(), $m->getParameters()), true);
                    if ($hasBody) {
                        Harness::eq('{"probe":true}', $d['body'], $m->getName() . ' body');
                    }
                    // Map the concrete path back to its template.
                    foreach ($expected as $e) {
                        [$verb, $tpl] = explode(' ', $e, 2);
                        $re = '#^' . preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($tpl, '#')) . '$#';
                        if ($verb === $d['method'] && preg_match($re, $d['path'])) {
                            $template = $e;
                            if (!str_contains($tpl, '{')) {
                                break;
                            }
                        }
                    }
                    Harness::true($template !== null, "{$prop->getName()}->{$m->getName()} reached a spec operation ({$d['method']} {$d['path']})");
                    $seen[] = $template;
                }
            }
            sort($expected);
            sort($seen);
            Harness::eq(23, $groups, 'groups');
            Harness::eq(count($expected), count($seen), 'method count');
            Harness::eq($expected, array_values(array_unique($seen)), 'each operation exactly once');
        });

        $h->test('generated code is current (bin/generate.php --check)', static function (): void {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/generate.php') . ' --check 2>&1', $out, $code);
            Harness::eq(0, $code, implode("\n", $out));
        });
    }
}
