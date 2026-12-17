<?php

declare(strict_types=1);

namespace Astronode\ApiClient\Exception;

/** The request exceeded the configured timeout (after any retries). */
class TimeoutException extends AstroException
{
    public function __construct(public readonly float $timeoutSeconds, ?\Throwable $previous = null)
    {
        parent::__construct(sprintf('Request timed out after %ss', $timeoutSeconds), 0, $previous);
    }
}
