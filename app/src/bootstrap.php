<?php

declare(strict_types=1);

/*
 * Loads the application. Used by htdocs/index.php and the CLI scripts in app/bin/.
 * There are no runtime dependencies, so a tiny autoloader is enough.
 */

const PHPAD_APP_DIR = __DIR__ . '/..';

// the classes may be preloaded already (opcache.preload in the Docker image)
if (!class_exists('Nchan', false)) {
    require __DIR__ . '/Nchan.php';
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Phpad\\')) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 6)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
