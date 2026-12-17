<?php

declare(strict_types=1);

namespace Astronode\ApiClient;

/** Package metadata in one place. */
final class Version
{
    /** Kept on the same version line as the TypeScript and Python clients. */
    public const VERSION = '1.4.0';

    /** Sent as the `x-sdk` header, like the other clients. */
    public const SDK = 'astronode-api-client-php/' . self::VERSION;

    /** The public mirror Packagist reads (this directory is its root). */
    public const REPOSITORY = 'https://github.com/rajputkarsh/astronode-php';
}
