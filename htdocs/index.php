<?php

declare(strict_types=1);

use Phpad\App;

// The application lives outside the webroot. PHPAD_APP_DIR points to it; the default matches the repo layout.
require (getenv('PHPAD_APP_DIR') ?: __DIR__ . '/../app') . '/src/bootstrap.php';

App::run(__DIR__);
