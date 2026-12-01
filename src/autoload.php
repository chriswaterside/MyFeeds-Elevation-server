<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 style autoloader for the Ra\Elevation namespace.
 *
 * Replaces the old classes/autoload.php, which used a path relative to the
 * current working directory and echoed an error into the response body.
 * This one is anchored to this file's directory and fails silently so that
 * PHP reports a normal "class not found" error instead.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Ra\\Elevation\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
