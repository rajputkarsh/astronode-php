<?php

declare(strict_types=1);

namespace Astronode\ApiClient;

/**
 * Base class of the generated resource groups (`$client->charts`, ...).
 *
 * @internal
 */
abstract class Resource
{
    public function __construct(protected Client $client)
    {
    }
}
