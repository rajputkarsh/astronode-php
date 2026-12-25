# astronode/api-client

Official PHP client for the [AstroNode](https://www.astronode.dev) astrology API: Vedic charts,
dasha, doshas, KP, Western, numerology, panchang, compatibility, chart images and more.

- PHP 8.1+, **no dependencies** beyond `ext-curl` and `ext-json`.
- One named method per API operation (127), generated from the OpenAPI spec.
- Bearer auth, timeouts, bounded retries that honour `Retry-After`, and typed exceptions -
  the same behaviour as the TypeScript and Python clients.

Source: **https://github.com/rajputkarsh/astronode-php** (a mirror of `sdks/php` in the
AstroNode monorepo). Docs: https://www.astronode.dev/docs

## Install

```bash
composer require astronode/api-client
```

## Quickstart

```php
<?php
require 'vendor/autoload.php';

use Astronode\ApiClient\Client;

$astronode = new Client(
    apiKey: getenv('ASTRONODE_API_KEY'),
    baseUrl: 'https://api.astronode.dev',
);

$birth = [
    'date' => '1993-07-04', 'time' => '09:27:11',
    'lat' => 31.7473, 'lng' => 77.7754, 'tz_offset_minutes' => 330,
];

$chart  = $astronode->charts->birth($birth);                 // returns `data`
$dasha  = $astronode->dasha->vimshottari($birth + ['levels' => 2]);
$sati   = $astronode->doshas->sadeSati($birth);
$kundli = $astronode->charts->kundli($birth);                // the whole kundli, one call
$image  = $astronode->charts->image($birth + ['style' => 'south', 'division' => 9]);
file_put_contents('navamsa.svg', $image['svg']);

// Path parameters go in the first array, query parameters in $options['query'].
$today  = $astronode->horoscope->daily(['sign' => 'Aries'], ['query' => ['date' => '2026-12-17']]);
$report = $astronode->reports->get(['id' => 'rep_...']);
```

### Download a report PDF

`reports->pdf()` returns the PDF as a string of bytes. Until the report is ready it throws an
`ApiException` with `errorCode` `REPORT_NOT_READY` (HTTP 409).

```php
$job = $astronode->reports->kundli($birth);                  // ['id' => 'rep_...', ...]
// poll $astronode->reports->get(['id' => $job['id']]) until its status is 'ready', then:
$pdf = $astronode->reports->pdf(['id' => $job['id']]);
file_put_contents('kundli.pdf', $pdf);
```

Methods are grouped like the API reference: `$astronode->charts`, `->dasha`, `->doshas`,
`->engine`, `->kp`, `->western`, `->numerology`, `->panchang`, `->compatibility`, `->reports`,
`->meta` and more. Names follow the path: `POST /v1/dosha/sade-sati` is `doshas->sadeSati()`,
exactly as `doshas.sade_sati()` in Python and `doshas.sadeSati()` in TypeScript.

Every sidereal endpoint takes the optional `ayanamsa` field (`'raman'`, `'krishnamurti'`,
`'tropical'`, `['custom_j2000' => 23.85]`, ...); Lahiri is the default.

Request bodies are PHP arrays; an empty array is sent as `{}`. Responses are decoded into
associative arrays.

### Per-call options

Every method takes an `$options` array as its last argument:

| Option | Meaning |
| --- | --- |
| `query` | Query parameters, e.g. `['date' => '2026-12-17']`. `null` values are dropped, booleans sent as `true`/`false`. |
| `timeout` | Seconds for this call (default: the client's, 30). |
| `maxRetries` | Retries for this call (default: the client's, 2). |
| `idempotencyKey` | Sent as `Idempotency-Key`: a retry with the same key and body replays the first response instead of computing (and counting) it again. |
| `headers` | Extra headers for this call. |

## Errors

```php
use Astronode\ApiClient\Exception\ApiException;
use Astronode\ApiClient\Exception\AstroException;
use Astronode\ApiClient\Exception\ConnectionException;
use Astronode\ApiClient\Exception\TimeoutException;

try {
    $astronode->charts->birth(['date' => 'not a date']);
} catch (ApiException $e) {
    $e->status;       // 400
    $e->errorCode;    // 'VALIDATION_ERROR' - switch on this, never on the message
    $e->requestId;    // quote it to support
    $e->details;      // the validation issues
    $e->retryAfterMs; // set on 429s
    $e->isValidationError(); $e->isAuthError(); $e->isRateLimited();
} catch (TimeoutException | ConnectionException $e) {
    // the network failed after the retries
}
```

Every exception extends `AstroException`. `ApiException::getCode()` is the HTTP status.

## Retries

Each request is retried up to `maxRetries` times (default 2) on `429`, `500`, `502`, `503`,
`504`, timeouts and network errors. It waits for `Retry-After` (seconds or a date), else
`x-ratelimit-reset`, else an exponential backoff (250 ms, 500 ms, ... plus up to 30% jitter,
capped at 10 s). Other errors are thrown at once. Use `maxRetries: 0` to handle 429s yourself.

## Raw requests

For an endpoint added after this release, or to read the whole envelope:

```php
$envelope = $astronode->request('POST', '/v1/charts/birth', $birth);
// ['request_id' => ..., 'data' => ..., 'interpretation' => ..., 'meta' => ...]

$data = $astronode->data('GET', '/v1/reports/{id}', null, ['id' => 'rep_...']);
```

## Development

The library has no build step. Tests run with plain PHP (no Composer or PHPUnit needed):

```bash
php tests/run.php                      # unit tests, against a stub server on 127.0.0.1:4033
ASTRONODE_BASE_URL=https://api.astronode.dev ASTRONODE_API_KEY_FILE=~/.astronode-key \
  php tests/run.php integration        # calls the real API (~30 requests of quota)
php bin/generate.php --check           # src/Generated matches openapi.json
```

`src/Generated/` is generated from `openapi.json` by `bin/generate.php` - never edit it by
hand. In the monorepo, `php bin/generate.php --sync` copies `specs/api.openapi.json` first.

## Releasing (maintainers)

Publishing is manual. From the monorepo, with the version bumped in `src/Version.php` and
`CHANGELOG.md`:

1. `php bin/generate.php --check && php tests/run.php`
2. Push `sdks/php` to the mirror's `main` - the mirror's root is this directory:
   `git subtree split --prefix sdks/php -b php-sdk-release` then
   `git push git@github.com:rajputkarsh/astronode-php.git php-sdk-release:main`.
3. Tag the mirror: `git tag vX.Y.Z <the pushed commit> && git push <mirror> vX.Y.Z`.
4. Packagist: submit `https://github.com/rajputkarsh/astronode-php` once at
   https://packagist.org/packages/submit, then enable the GitHub hook (Packagist settings,
   "GitHub Hook Sync") so each new tag publishes a version automatically.

## License

MIT - see [LICENSE](LICENSE).
