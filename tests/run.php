<?php

declare(strict_types=1);

/**
 * Test runner - plain PHP, no PHPUnit.
 *
 *   php tests/run.php              unit tests (starts a stub server on 127.0.0.1:4033)
 *   php tests/run.php integration  calls a real API: needs ASTRONODE_BASE_URL and
 *                                  ASTRONODE_API_KEY_FILE (a file holding the key)
 */

require __DIR__ . '/bootstrap.php';

use Astronode\ApiClient\Tests\Harness;

$suite = $argv[1] ?? 'unit';
$h = new Harness();
if ($suite === 'integration') {
    require __DIR__ . '/IntegrationTest.php';
    $ok = \Astronode\ApiClient\Tests\IntegrationTest::run($h);
} else {
    require __DIR__ . '/UnitTest.php';
    $ok = \Astronode\ApiClient\Tests\UnitTest::run($h);
}
exit($ok ? 0 : 1);
