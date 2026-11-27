<?php

declare(strict_types=1);

// Applies the container's environment to /data/config.json at every start (the entrypoint creates it on the first):
//   PHPAD_ADMIN_PASSWORD, PHPAD_USER_PASSWORD  the password is made valid (a hash is added if none matches);
//                                              other passwords stay, so rotation still works
//   PHPAD_ACCESS                               public | public-read | private
//   PHPAD_UPLOADS                              off | on | expire
//   PHPAD_CODE_THEME                           dracula | github | one | solarized | nord | monokai | gruvbox
// Everything else is edited in config.json itself (./data next to docker-compose.yml).

$file = $argv[1];
$config = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);

foreach (['admin' => 'PHPAD_ADMIN_PASSWORD', 'user' => 'PHPAD_USER_PASSWORD'] as $role => $env) {
    $password = getenv($env);
    if ($password === false || $password === '') {
        continue;
    }
    $hashes = $config['passwords'][$role] ?? [];
    $known = array_filter($hashes, static fn(string $hash): bool => password_verify($password, $hash));
    if ($known === []) {
        $hashes[] = password_hash($password, PASSWORD_DEFAULT);
        $config['passwords'][$role] = $hashes;
        echo "phpad: added the $role password from $env\n";
    }
}

foreach (['PHPAD_ACCESS' => ['access'], 'PHPAD_UPLOADS' => ['uploads', 'mode'], 'PHPAD_CODE_THEME' => ['code_theme']] as $env => $path) {
    $value = getenv($env);
    if ($value === false || $value === '') {
        continue;
    }
    if (count($path) === 1) {
        $config[$path[0]] = $value;
    } else {
        $config[$path[0]][$path[1]] = $value;
    }
}

file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

if (($config['passwords']['admin'] ?? []) === [] && ($config['passwords']['user'] ?? []) === []) {
    fwrite(STDERR, "phpad: WARNING: no passwords configured; set PHPAD_ADMIN_PASSWORD, or nobody can log in\n");
}
