<?php

declare(strict_types=1);

// PSR-4 autoloader for running the tests without Composer.
spl_autoload_register(static function (string $class): void {
    $map = [
        'Astronode\\ApiClient\\Tests\\' => __DIR__ . '/',
        'Astronode\\ApiClient\\' => dirname(__DIR__) . '/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
