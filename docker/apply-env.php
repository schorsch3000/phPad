<?php

declare(strict_types=1);

// Writes /data/overrides.json from the container's environment at every start. phPad reads it after
// config.php and lets it win, so config.php (with its comments) is never rewritten by a machine.
//   PHPAD_ADMIN_PASSWORD, PHPAD_USER_PASSWORD  valid in addition to the hashes in config.php
//   PHPAD_ACCESS                               public | public-read | private
//   PHPAD_UPLOADS                              off | on | expire
//   PHPAD_PAD_LIST                             admins | logged-in | everyone
//   PHPAD_PAD_SEARCH                           admins | logged-in | everyone
//   PHPAD_TAGS                                 off | admins | editors
//   PHPAD_CODE_THEME                           dracula | github | one | solarized | nord | monokai | gruvbox
//   PHPAD_SEND_DELAY_MS                        0 to 2000
//   PHPAD_DELETE_EMPTY_PADS_AFTER_DAYS         0 (off) or 7 and more
// Unset variables leave the setting to config.php.

$file = $argv[1];
$previous = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
$overrides = [];

foreach (['admin' => 'PHPAD_ADMIN_PASSWORD', 'user' => 'PHPAD_USER_PASSWORD'] as $role => $env) {
    $password = getenv($env);
    if ($password === false || $password === '') {
        continue;
    }
    // keep the existing hash if the password did not change: logins made with it stay valid
    $old = $previous['passwords'][$role][0] ?? null;
    $overrides['passwords'][$role] = [is_string($old) && password_verify($password, $old) ? $old : password_hash($password, PASSWORD_DEFAULT)];
}
foreach (['PHPAD_ACCESS' => ['access'], 'PHPAD_PAD_LIST' => ['pad_list'], 'PHPAD_PAD_SEARCH' => ['pad_search'], 'PHPAD_TAGS' => ['tags'], 'PHPAD_UPLOADS' => ['uploads', 'mode'], 'PHPAD_CODE_THEME' => ['code_theme']] as $env => $path) {
    $value = getenv($env);
    if ($value === false || $value === '') {
        continue;
    }
    if (count($path) === 1) {
        $overrides[$path[0]] = $value;
    } else {
        $overrides[$path[0]][$path[1]] = $value;
    }
}

// a number in config.php, so not a string here
$delay = getenv('PHPAD_SEND_DELAY_MS');
if ($delay !== false && $delay !== '') {
    $overrides['send_delay_ms'] = ctype_digit($delay) ? (int) $delay : $delay;  // anything else fails the config check
}

$days = getenv('PHPAD_DELETE_EMPTY_PADS_AFTER_DAYS');
if ($days !== false && $days !== '') {
    $overrides['delete_empty_pads_after_days'] = ctype_digit($days) ? (int) $days : $days;
}

file_put_contents($file, ($overrides === [] ? '{}' : json_encode($overrides, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n");
