<?php

declare(strict_types=1);

// opcache.preload (docker/opcache.ini): loads all of phPad's classes when PHP-FPM starts, so requests
// find them without autoloading. A new image means a new PHP-FPM, so the code can never be stale.

require '/srv/phpad/app/src/bootstrap.php';

foreach (glob('/srv/phpad/app/src/*.php') ?: [] as $file) {
    $name = basename($file, '.php');
    if ($name !== 'bootstrap' && $name !== 'Nchan') {
        class_exists('Phpad\\' . $name);  // autoloads it, and what it extends or implements
    }
}
