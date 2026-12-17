<?php

declare(strict_types=1);

namespace Astronode\ApiClient\Tests;

use Astronode\ApiClient\Client;
use Astronode\ApiClient\Exception\ApiException;

/**
 * Calls a real AstroNode API. Needs:
 *   ASTRONODE_BASE_URL       e.g. https://api.astronode.dev or a local server
 *   ASTRONODE_API_KEY_FILE   path to a file holding the key (never printed)
 *
 * Calls every GET operation and a sample of POSTs, so it spends roughly 30
 * requests of quota.
 */
final class IntegrationTest
{
    private const BIRTH = ['date' => '1993-07-04', 'time' => '09:27:11', 'tz_offset_minutes' => 330, 'lat' => 31.7473, 'lng' => 77.7754];
    private const PARTNER = ['date' => '1994-11-22', 'time' => '18:45:00', 'tz_offset_minutes' => 330, 'lat' => 28.6139, 'lng' => 77.209];

    public static function run(Harness $h): bool
    {
        $base = getenv('ASTRONODE_BASE_URL') ?: '';
        $keyFile = getenv('ASTRONODE_API_KEY_FILE') ?: '';
        if ($base === '' || $keyFile === '' || !is_readable($keyFile)) {
            echo "integration: set ASTRONODE_BASE_URL and ASTRONODE_API_KEY_FILE - skipped\n";
            return true;
        }
        $key = trim((string) file_get_contents($keyFile));
        $c = new Client(apiKey: $key, baseUrl: $base);
        $b = self::BIRTH;

        // ---- every GET operation ----
        $h->test('GET /v1/health', static fn () => Harness::true(is_array($c->meta->health()), 'health'));
        $h->test('GET /v1/usage', static fn () => Harness::true(is_array($c->meta->usage()), 'usage'));
        $h->test('GET /v1/ayanamsa (+ ?at=)', static function () use ($c): void {
            Harness::true(is_array($c->meta->ayanamsa()), 'list');
            $d = $c->meta->ayanamsa(['query' => ['at' => '2026-12-17T06:00:00+05:30']]);
            Harness::true(isset($d['values']) && is_array($d['values']), 'values at a moment');
        });
        $h->test('GET /v1/horoscope/daily/{sign} + love', static function () use ($c): void {
            Harness::true(is_array($c->horoscope->daily(['sign' => 'Aries'], ['query' => ['date' => '2026-12-17']])), 'daily');
            Harness::true(is_array($c->horoscope->love(['sign' => 'Leo'])), 'love');
        });
        $h->test('GET /v1/western/sun-sign/{sign}/daily|weekly|monthly', static function () use ($c): void {
            foreach (['sunSignDaily', 'sunSignWeekly', 'sunSignMonthly'] as $m) {
                Harness::true(is_array($c->western->{$m}(['sign' => 'Aries'])), $m);
            }
        });
        $h->test('GET /v1/western/chinese/zodiac/{year} + forecast', static function () use ($c): void {
            Harness::true(is_array($c->western->chineseZodiac(['year' => 1990])), 'zodiac');
            Harness::true(is_array($c->western->chineseForecast(['sign' => 'Horse', 'year' => 2026])), 'forecast');
        });
        $h->test('GET /v1/openapi.json via a raw request', static function () use ($c): void {
            $spec = $c->request('GET', '/v1/openapi.json');
            Harness::true(isset($spec['paths']['/v1/charts/birth']), 'spec has /v1/charts/birth');
        });

        // ---- a sample of POSTs ----
        $h->test('POST /v1/charts/birth', static function () use ($c, $b): void {
            $d = $c->charts->birth($b);
            Harness::true(isset($d['planets']) && is_array($d['planets']), 'planets');
            $raman = $c->charts->birth($b + ['ayanamsa' => 'raman']);
            Harness::true(($raman['planets'] ?? null) !== $d['planets'], 'ayanamsa option changes the chart');
        });
        $h->test('POST /v1/kundli', static function () use ($c, $b): void {
            $d = $c->charts->kundli($b + ['as_of' => '2026-12-17T00:00:00Z', 'sections' => ['chart', 'dasha']]);
            Harness::eq(['chart', 'dasha'], $d['sections'] ?? null, 'sections');
            Harness::true(isset($d['chart'], $d['dasha']) && !isset($d['yogas']), 'only the asked sections');
        });
        $h->test('POST /v1/charts/image', static function () use ($c, $b): void {
            $d = $c->charts->image($b + ['style' => 'south', 'division' => 9]);
            Harness::true(str_starts_with((string) ($d['svg'] ?? ''), '<svg'), 'svg');
            Harness::eq(9, $d['division'] ?? null, 'division');
        });
        $h->test('POST /v1/charts/batch', static function () use ($c, $b): void {
            $d = $c->charts->batch(['births' => [['id' => 'me'] + $b, ['id' => 'partner'] + self::PARTNER]]);
            Harness::eq(2, $d['count'] ?? null, 'count');
            Harness::eq(['me', 'partner'], array_column($d['results'], 'id'), 'ids echoed in order');
        });
        $h->test('POST /v1/dasha/vimshottari, /v1/yogas, /v1/panchang, /v1/kp/chart', static function () use ($c, $b): void {
            Harness::true(is_array($c->dasha->vimshottari($b + ['levels' => 2])), 'dasha');
            Harness::true(is_array($c->engine->yogas($b)), 'yogas');
            Harness::true(is_array($c->panchang->compute(['date' => '2026-05-12', 'tz_offset_minutes' => 330, 'lat' => 31.7473, 'lng' => 77.7754])), 'panchang');
            Harness::true(is_array($c->kp->chart($b)), 'kp');
        });
        $h->test('POST /v1/compatibility', static function () use ($c, $b): void {
            Harness::true(is_array($c->compatibility->compute(['person_a' => $b, 'person_b' => self::PARTNER])), 'ashtakoot');
        });
        $h->test('POST /v1/reports/compatibility then GET /v1/reports/{id}', static function () use ($c, $b): void {
            $d = $c->reports->compatibility(['person_a' => $b, 'person_b' => self::PARTNER]);
            $id = $d['id'] ?? $d['report_id'] ?? null;
            Harness::true(is_string($id), 'report id');
            Harness::true(is_array($c->reports->get(['id' => $id])), 'report status');
        });

        // ---- behaviour against the real service ----
        $h->test('a bad body maps to VALIDATION_ERROR with a request id', static function () use ($c): void {
            $e = Harness::throws(ApiException::class, static fn () => $c->charts->birth(['date' => 'nope']));
            Harness::true($e->isValidationError(), 'validation');
            Harness::true(is_string($e->requestId) && $e->requestId !== '', 'request id');
            Harness::true($e->details !== null, 'details');
        });
        $h->test('a bad key maps to an auth error', static function () use ($base): void {
            $bad = new Client(apiKey: 'aie_test_not_a_real_key', baseUrl: $base, maxRetries: 0);
            $e = Harness::throws(ApiException::class, static fn () => $bad->charts->birth(self::BIRTH));
            Harness::true($e->isAuthError(), 'auth error, got ' . $e->status);
        });
        $h->test('an idempotency key replays the first response', static function () use ($c, $b): void {
            $k = 'php-sdk-it-' . bin2hex(random_bytes(6));
            $first = $c->request('POST', '/v1/charts/birth', $b, null, ['idempotencyKey' => $k]);
            $second = $c->request('POST', '/v1/charts/birth', $b, null, ['idempotencyKey' => $k]);
            Harness::eq($first['request_id'], $second['request_id'], 'same request id');
            $e = Harness::throws(ApiException::class, static fn () => $c->request('POST', '/v1/charts/birth', ['time' => '10:00:00'] + $b, null, ['idempotencyKey' => $k]));
            Harness::eq(409, $e->status, 'reusing the key with another body');
        });

        return $h->summary();
    }
}
