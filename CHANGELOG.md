# Changelog

## 1.3.0 - unreleased

First release of the PHP client, on the same version line as the TypeScript and Python clients.

- One named method per API operation (127 operations in 22 groups), generated from the
  OpenAPI spec, with the same names as the other clients.
- Includes the 1.3.0 API surface: the `ayanamsa` option on sidereal endpoints, 16 Western
  house systems, `GET /v1/ayanamsa?at=`, `POST /v1/charts/image`, `POST /v1/charts/batch`
  and `POST /v1/kundli`.
- Bearer auth, timeouts, bounded retries honouring `Retry-After` / `x-ratelimit-reset`,
  `Idempotency-Key` support, and a typed exception hierarchy.
- No dependencies beyond `ext-curl` and `ext-json`; PHP 8.1+.
