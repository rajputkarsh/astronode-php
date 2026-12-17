# Changelog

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
