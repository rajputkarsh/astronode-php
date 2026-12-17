<?php

declare(strict_types=1);

namespace Astronode\ApiClient\Exception;

/** A network-level failure: DNS, TLS, connection refused, socket reset. */
class ConnectionException extends AstroException
{
}
