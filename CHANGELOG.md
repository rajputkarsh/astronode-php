# Changelog

## 1.5.0 - 2026-12-25
- `$client->reports->pdf(['id' => ...])` downloads a report PDF (`GET /v1/reports/{id}/pdf`) and
  returns its bytes as a string. `$client->bytes(...)` does the same for a raw request. Errors
  are still thrown as `ApiException`, for example 409 `REPORT_NOT_READY`.
- Six new methods, for the endpoints added on 25 Dec 2026: place search (`GET /v1/places/search`),
  time-zone lookup (`GET /v1/timezone`), Jaimini padas (`POST /v1/jaimini/padas`), the Varshphal
  year lord (`POST /v1/varshphal/year-lord`), third-level Chara dasha
  (`POST /v1/dasha/char/sub-periods`) and transit windows (`POST /v1/western/transit/windows`).

## 1.4.0 - 2026-12-17
The first published release of the PHP client, on the same version line as the TypeScript and Python clients.

- Covers the whole API as of this release: 134 named methods in 22 groups, including the
  per-request `ayanamsa` option, 16 Western house systems, `GET /v1/ayanamsa?at=`,
  `POST /v1/charts/image`, `POST /v1/charts/batch`, `POST /v1/kundli`, `POST /v1/reports/kundli`
  (PDF, white-label on Pro and above), `GET /v1/ascendant`, `GET /v1/tarot/cards`,
  `POST /v1/festivals` (with recurring tithi days), `POST /v1/muhurta/good-days` and
  `POST /v1/dosha/sade-sati/periods`.
- `GET /v1/reports/{id}/pdf` returns PDF bytes, not JSON, so it has no named method: download the
  PDF from the report's `pdf_url`.
- Bearer auth, timeouts, bounded retries honouring `Retry-After` / `x-ratelimit-reset`,
  `Idempotency-Key` support, and a typed exception hierarchy.
- No dependencies beyond `ext-curl` and `ext-json`; PHP 8.1+.
