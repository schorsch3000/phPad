<?php

declare(strict_types=1);

// The application lives outside the webroot. PHPAD_APP_DIR points to it; the default matches the repo layout.
require (getenv('PHPAD_APP_DIR') ?: __DIR__ . '/../app') . '/src/bootstrap.php';

Phpad\App::run(__DIR__);
