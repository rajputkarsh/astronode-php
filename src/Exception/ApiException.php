<?php

declare(strict_types=1);

namespace Astronode\ApiClient\Exception;

/**
 * The service returned a non-2xx response.
 *
 * Responses use the standard error envelope
 * `{"request_id": ..., "error": {"code", "message", "details?"}}`. Switch on
 * the stable {@see ApiException::$errorCode} (e.g. `VALIDATION_ERROR`,
 * `RATE_LIMITED`, `QUOTA_EXCEEDED`), never on the human message.
 * `getCode()` returns the HTTP status.
 */
class ApiException extends AstroException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $errorMessage,
        public readonly ?string $requestId = null,
        public readonly mixed $details = null,
        public readonly ?int $retryAfterMs = null,
    ) {
        parent::__construct(sprintf('[%d %s] %s', $status, $errorCode, $errorMessage), $status);
    }

    /** 429 - per-minute rate limit or monthly quota exhaustion. */
    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /** 401/403 - bad or missing API key, or the plan does not include the endpoint. */
    public function isAuthError(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    /** The request failed validation (`details` lists the issues). */
    public function isValidationError(): bool
    {
        return $this->status === 422 || $this->errorCode === 'VALIDATION_ERROR';
    }
}
