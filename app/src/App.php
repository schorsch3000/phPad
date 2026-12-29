<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Front controller: every request that is not a static file ends up here (via try_files ... /index.php).
 */
final readonly class App
{
    private const int CONFIG_CACHE_SECONDS = 15;  // PHPAD_CONFIG_CACHE_SECONDS overrides; see configAndVersion()
    private const float WRITE_BUFFER_SECONDS = 2.0;  // PHPAD_WRITE_BUFFER_SECONDS overrides; see UpdateBuffer
    private const int MAX_UPDATE_BYTES = 1_400_000;  // JSON with base64 steps

    /**
     * Steps per POST; the browser merges larger bursts (or edits made while offline) into one.
     */
    private const int MAX_STEPS = 100;

    /**
     * A burst spans at most this many milliseconds.
     */
    private const int MAX_STEP_OFFSET = 5_000;

    private const int MAX_CHECKPOINT_BYTES = 20_000_000;
    private const int MAX_AWARENESS_BYTES = 4_000;

    /**
     * Larger updates are not sent through nchan; clients fetch them instead.
     */
    private const int MAX_INLINE_UPDATE_B64 = 60_000;

    private string $role;

    private function __construct(
        private Config $config,
        private Auth $auth,
        private PadStore $pads,
        private Presentations $presentations,
        private Uploads $uploads,
        private Styles $styles,
        private Tags $tags,
        private Publisher $publisher,
        private Counter $counter,
        private string $webRoot,
        private int $now,
        private string $tenant,
        private ?string $cookie,
    ) {
        $this->role = $auth->role($cookie, $now);
    }

    public static function run(string $webRoot): never
    {
        $dataDir = getenv('PHPAD_DATA_DIR') ?: $webRoot . '/../app_data';
        $ttl = getenv('PHPAD_CONFIG_CACHE_SECONDS');
        $ttl = $ttl === false || $ttl === '' ? self::CONFIG_CACHE_SECONDS : (int) $ttl;
        $tenant = '';
        try {
            $hosts = self::tenantHosts($dataDir, $ttl);
            if ($hosts !== null) {
                $host = Tenants::normalizeHost((string) ($_SERVER['HTTP_HOST'] ?? ''));
                if ($host === null || !in_array($host, $hosts, true)) {
                    http_response_code(404);
                    header('Content-Type: text/plain');
                    exit("Unknown host.\n");
                }
                $dataDir = Tenants::dataDir($dataDir, $host);
                $tenant = Tenants::tag($dataDir);
            }
            [$config, $version] = self::configAndVersion($dataDir, $webRoot, $ttl);
            $db = Db::open($dataDir . '/phpad.sqlite', PHPAD_APP_DIR . '/migrations');
        } catch (\Throwable $e) {
            error_log('phpad: ' . $e->getMessage());
            http_response_code(500);
            header('Content-Type: text/plain');
            exit("phPad is not configured correctly. See the server error log.\n");
        }

        $now = time();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            register_shutdown_function(Db::checkpointSometimes(...), $db);
        }
        $cache = PadStore::cacheFor($dataDir . '/phpad.sqlite');
        $pads = new PadStore($db, UpdateBuffer::forDatabase($dataDir . '/phpad.sqlite', self::writeBufferSeconds()), $cache);
        $styles = new Styles($db, $cache);
        // after every response: writes buffered updates soon, also those a writer's flush job left behind
        register_shutdown_function($pads->flushSoon(...));
        // before stopping PHP-FPM (the Docker entrypoint does this): write them now, before answering.
        // Harmless from anywhere: with nothing buffered it costs two APCu reads.
        if (isset($_SERVER['HTTP_X_PHPAD_FLUSH'])) {
            $pads->flushNow();
        }
        $uploads = new Uploads($db, $dataDir . '/uploads');
        $presentations = new Presentations($db);
        $counter = new Counter($db, $tenant === '' ? '' : "$tenant:");
        $app = new self(
            $config,
            new Auth($config, $tenant),
            $pads,
            $presentations,
            $uploads,
            $styles,
            new Tags($db),
            new NchanPublisher(),
            $counter,
            $webRoot,
            $now,
            $tenant,
            isset($_COOKIE[Auth::COOKIE]) && is_string($_COOKIE[Auth::COOKIE]) ? $_COOKIE[Auth::COOKIE] : null,
        );

        // occasional housekeeping, after the response has been sent
        if (random_int(1, 100) === 1) {
            register_shutdown_function(static function () use ($db, $config, $pads, $uploads, $presentations, $counter, $now): void {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                Housekeeping::run($db, $config, $pads, $uploads, $presentations, $counter, $now);
            });
        }

        header('X-Phpad-Version: ' . $version);
        // browsers switch to a newly published style when this changes, without reloading (see Styles)
        header('X-Phpad-Style: ' . ($styles->current()['hash'] ?? ''));

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        try {
            $app->dispatch($method, $path);
        } catch (HttpError $e) {
            Http::json(['error' => $e->getMessage()], $e->status);
        } catch (\PDOException $e) {
            // SQLITE_BUSY / SQLITE_LOCKED: another request held the write lock for longer than busy_timeout.
            // Not a bug, just load: the browser retries (it keeps unsent edits).
            if (in_array($e->errorInfo[1] ?? null, [5, 6], true)) {
                header('Retry-After: 1');
                Http::json(['error' => 'The server is busy, retrying'], 503);
            }
            throw $e;
        }
    }

    /**
     * How long updates may wait in APCu before they are written to SQLite (UpdateBuffer); 0 writes each at once.
     * PHPAD_WRITE_BUFFER_SECONDS overrides the default.
     */
    private static function writeBufferSeconds(): float
    {
        $env = getenv('PHPAD_WRITE_BUFFER_SECONDS');
        return $env === false || $env === '' ? self::WRITE_BUFFER_SECONDS : (float) $env;
    }

    /**
     * The tenants' host names (Tenants::hosts()), null for a single installation; cached in APCu like the config.
     *
     * @return list<string>|null
     */
    private static function tenantHosts(string $root, int $ttl): ?array
    {
        $cache = $ttl > 0 && function_exists('apcu_enabled') && apcu_enabled();
        $key = "phpad:tenants:$root";
        if ($cache) {
            $hit = apcu_fetch($key, $found);
            if ($found && is_array($hit) && array_key_exists('hosts', $hit)) {
                return $hit['hosts'];
            }
        }
        $hosts = Tenants::hosts($root);
        if ($cache) {
            apcu_store($key, ['hosts' => $hosts], $ttl);
        }
        return $hosts;
    }

    /**
     * The config and the version fingerprint, from APCu if loaded less than $ttl seconds ago. Reading
     * config.php means compiling it again (opcache_invalidate, so edits apply), and together with the
     * fingerprint that was about a fifth of a keystroke's CPU time on a Raspberry Pi. Edits to the
     * config or a deploy therefore take up to $ttl seconds to apply. Without APCu, or with $ttl 0, every
     * request reads the files.
     *
     * @return array{Config, string}
     */
    public static function configAndVersion(string $dataDir, string $webRoot, int $ttl): array
    {
        $cache = $ttl > 0 && function_exists('apcu_enabled') && apcu_enabled();
        $key = "phpad:config:$dataDir:$webRoot";
        if ($cache) {
            $hit = apcu_fetch($key, $found);
            if ($found && is_array($hit) && ($hit[0] ?? null) instanceof Config && is_string($hit[1] ?? null)) {
                return [$hit[0], $hit[1]];
            }
        }
        // Browsers compare the version with the one they loaded and reload when it changes:
        // every deploy builds a new manifest (with a fresh build id), and the config may have been edited.
        $result = [Config::fromDataDir($dataDir), self::version([$webRoot . '/assets/manifest.json', ...Config::files($dataDir)])];
        if ($cache) {
            apcu_store($key, $result, $ttl);
        }
        return $result;
    }

    /**
     * Short fingerprint of the frontend build and the config files; never reveals their content.
     *
     * @param list<string> $files
     */
    public static function version(array $files): string
    {
        return substr(hash('sha256', implode("\0", array_map(static fn(string $f): string => (string) @file_get_contents($f), $files))), 0, 16);
    }

    private function dispatch(string $method, string $path): never
    {
        $id = '([A-Za-z0-9_-]{22})';
        /** @var list<array{string, string, \Closure(list<string>): never}> $routes */
        $routes = [
            ['GET', '#^/$#', fn(array $m): never => $this->shell()],
            ['GET', '#^/help$#', fn(array $m): never => $this->shell()],
            ['GET', '#^/pads$#', fn(array $m): never => $this->shell()],
            ['GET', '#^/sites$#', fn(array $m): never => $this->shell()],
            // the style editor shows the site without its custom style, so a broken one cannot lock the admin out
            ['GET', '#^/admin/style$#', fn(array $m): never => $this->shell(customStyle: false)],
            ['GET', '#^/custom/([0-9a-f]{16})\.css$#', fn(array $m): never => $this->customCss($m[0])],
            ['GET', '#^/api/style$#', fn(array $m): never => $this->getStyle()],
            ['POST', '#^/api/style$#', fn(array $m): never => $this->publishStyle()],
            ['GET', '#^/api/style/versions$#', fn(array $m): never => $this->styleVersions()],
            ['GET', '#^/api/style/versions/(\d+)$#', fn(array $m): never => $this->styleVersion((int) $m[0])],
            // pad and presentation paths may end in the title (/p/<id>/Team-meeting), only for readable links
            ['GET', "#^/p/$id(?:/[^/]*)?\$#", fn(array $m): never => $this->shell()],
            ['GET', "#^/p/$id/present/$id(?:/[^/]*)?\$#", fn(array $m): never => $this->shell()],
            ['GET', '#^/api/me$#', fn(array $m): never => $this->me()],
            ['POST', '#^/api/login$#', fn(array $m): never => $this->login()],
            ['POST', '#^/api/logout$#', fn(array $m): never => $this->logout()],
            ['POST', '#^/api/pads$#', fn(array $m): never => $this->createPad()],
            ['GET', '#^/api/pads$#', fn(array $m): never => $this->existingPads()],
            ['GET', "#^/api/pads/$id\$#", fn(array $m): never => $this->loadPad($m[0])],
            ['DELETE', "#^/api/pads/$id\$#", fn(array $m): never => $this->deletePad($m[0])],
            ['POST', "#^/api/pads/$id/updates\$#", fn(array $m): never => $this->postUpdate($m[0])],
            ['POST', "#^/api/pads/$id/awareness\$#", fn(array $m): never => $this->postAwareness($m[0])],
            ['GET', "#^/api/pads/$id/checkpoints\$#", fn(array $m): never => $this->listCheckpoints($m[0])],
            ['POST', "#^/api/pads/$id/checkpoints\$#", fn(array $m): never => $this->postCheckpoint($m[0])],
            ['GET', "#^/api/pads/$id/checkpoints/(\d+)\$#", fn(array $m): never => $this->getCheckpoint($m[0], (int) $m[1])],
            ['POST', "#^/api/pads/$id/uploads\$#", fn(array $m): never => $this->postUpload($m[0])],
            ['GET', "#^/img/$id\$#", fn(array $m): never => $this->getImage($m[0])],
            ['POST', "#^/api/pads/$id/presentations\$#", fn(array $m): never => $this->startPresentation($m[0])],
            ['GET', "#^/api/presentations/$id\$#", fn(array $m): never => $this->getPresentation($m[0])],
            ['POST', "#^/api/presentations/$id/slide\$#", fn(array $m): never => $this->presentationSlide($m[0])],
            ['POST', "#^/api/presentations/$id/heartbeat\$#", fn(array $m): never => $this->presentationHeartbeat($m[0])],
            ['POST', "#^/api/presentations/$id/end\$#", fn(array $m): never => $this->presentationEnd($m[0])],
            ['GET', '#^/api/pads/all$#', fn(array $m): never => $this->allPads()],
            ['GET', "#^/api/pads/$id/tags\$#", fn(array $m): never => $this->padTags($m[0])],
            ['PUT', "#^/api/pads/$id/tags\$#", fn(array $m): never => $this->setPadTags($m[0])],
            ['GET', '#^/api/tags$#', fn(array $m): never => $this->tagCounts()],
            ['POST', '#^/api/tags/rename$#', fn(array $m): never => $this->renameTag()],
            ['GET', "#^/events/pad/$id\$#", fn(array $m): never => $this->subscribePad($m[0])],
            ['GET', "#^/events/presentation/$id\$#", fn(array $m): never => $this->subscribePresentation($m[0])],
        ];

        $pathMatched = false;
        foreach ($routes as [$routeMethod, $pattern, $handler]) {
            if (!preg_match($pattern, $path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($routeMethod !== $method) {
                continue;
            }
            // CSRF: logged-in requests that change something must carry the token. Exempt are login (no cookie yet)
            // and the presentation endpoints: sendBeacon cannot set headers, and their control token is the secret.
            if ($method !== 'GET' && $this->role !== Auth::ANON && $path !== '/api/login' && !str_starts_with($path, '/api/presentations/')) {
                $this->checkCsrf();
            }
            $handler(array_values(array_slice($m, 1)));
        }
        throw new HttpError($pathMatched ? 405 : 404, $pathMatched ? 'Method not allowed' : 'Not found');
    }

    // --- pages ----------------------------------------------------------------

    private function shell(bool $customStyle = true): never
    {
        // logged on page loads only (not on every API call), so a typo in the config gets noticed
        foreach ($this->config->warnings as $warning) {
            error_log('phpad: ' . $warning);
        }
        // file names carry a content hash (see frontend/build.mjs); the manifest names the current ones
        $manifest = json_decode((string) @file_get_contents($this->webRoot . '/assets/manifest.json'), true);
        if (!is_array($manifest) || !is_string($manifest['js'] ?? null) || !is_string($manifest['css'] ?? null)) {
            // the build output is not in git: a checkout needs `make build`, a server needs `make deploy`
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            exit("phPad's frontend is not built yet (htdocs/assets/manifest.json is missing).\nRun `make build`, or deploy with `make deploy`.\n");
        }
        $assets = ['js' => '/assets/' . $manifest['js'], 'css' => '/assets/' . $manifest['css']];
        $style = $this->styles->current();
        // ?nocustom: the way back when a custom style hides what is needed to fix it
        $customCss = $customStyle && $style !== null && !isset($_GET['nocustom']) ? "/custom/{$style['hash']}.css" : null;
        $siteTitle = $style === null || $style['title'] === '' ? 'phPad' : $style['title'];
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: https:; style-src 'self' 'unsafe-inline'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        require PHPAD_APP_DIR . '/templates/shell.php';
        exit;
    }

    // --- auth -----------------------------------------------------------------

    private function me(): never
    {
        Http::json([
            'role' => $this->role,
            'access' => $this->config->access,
            'can_read' => $this->auth->canRead($this->role),
            'can_write' => $this->auth->canWrite($this->role),
            'can_list' => $this->auth->canList($this->role),
            'can_search' => $this->auth->canSearch($this->role),
            'can_see_tags' => $this->auth->canSeeTags($this->role),
            'can_edit_tags' => $this->auth->canEditTags($this->role),
            'csrf' => $this->auth->csrfToken($this->cookie, $this->now),
            'uploads' => $this->role === Auth::ANON ? Config::UPLOADS_OFF : $this->config->uploadMode,
            'code_theme' => $this->config->codeTheme,
            'send_delay_ms' => $this->config->sendDelayMs,
            'style' => $this->styles->current() ?? ['hash' => '', 'title' => ''],
        ]);
    }

    private function login(): never
    {
        $this->rateLimit('login', 10, 900);
        $password = Http::jsonBody(10_000)['password'] ?? null;
        $cookie = is_string($password) ? $this->auth->login($password, $this->now) : null;
        if ($cookie === null) {
            usleep(random_int(200_000, 400_000));
            throw new HttpError(403, 'Wrong password');
        }
        $this->setAuthCookie($cookie, $this->now + Auth::MAX_AGE);
        Http::json(['role' => $this->auth->role($cookie, $this->now)]);
    }

    private function logout(): never
    {
        $this->setAuthCookie('', 1);
        Http::json(['ok' => true]);
    }

    private function setAuthCookie(string $value, int $expires): void
    {
        setcookie(Auth::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            // Secure whenever the browser talks HTTPS, also through a TLS-terminating proxy. Over plain
            // HTTP (e.g. the Docker image on a LAN address) a Secure cookie would be dropped by the browser.
            'secure' => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return ($https !== '' && $https !== 'off') || $forwarded === 'https';
    }

    private function checkCsrf(): void
    {
        $expected = $this->auth->csrfToken($this->cookie, $this->now);
        $given = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($expected === null || !is_string($given) || !hash_equals($expected, $given)) {
            throw new HttpError(403, 'Invalid CSRF token, reload the page');
        }
    }

    /**
     * Per-IP limit; answers 429 when exceeded.
     *
     * @param positive-int $limit
     * @param positive-int $windowSeconds
     * @param positive-int $sample count every n-th request n times (SQLite only; for high limits)
     */
    private function rateLimit(string $name, int $limit, int $windowSeconds, int $sample = 1): void
    {
        if (!$this->config->rateLimits) {
            return;
        }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!$this->counter->allow("$name:$ip", $limit, $windowSeconds, $this->now, $sample)) {
            throw new HttpError(429, 'Too many requests, slow down');
        }
    }

    /**
     * The nchan channel of a pad or presentation. Its name includes the config's access generation, so
     * when a password is removed (or the secret or access level changes), new messages go to a new
     * channel: a live connection opened with the old access stays open in nginx but receives nothing
     * more. Legitimate tabs notice the config change (X-Phpad-Version), reload and subscribe anew.
     * With several tenants, it starts with the tenant's tag: their channels never mix, even with the same secret.
     */
    private function channel(string $kind, string $id): string
    {
        return ($this->tenant === '' ? '' : "{$this->tenant}_") . "{$kind}_{$id}_" . $this->config->accessGeneration();
    }

    private function requireRead(): void
    {
        if (!$this->auth->canRead($this->role)) {
            throw new HttpError(401, 'Login required');
        }
    }

    private function requireWrite(): void
    {
        if (!$this->auth->canWrite($this->role)) {
            throw new HttpError(401, 'Login required to edit');
        }
    }

    private function requireAdmin(): void
    {
        if ($this->role !== Auth::ADMIN) {
            throw new HttpError(403, 'Admins only');
        }
    }

    private function requirePad(string $id): void
    {
        if (!$this->pads->exists($id)) {
            throw new HttpError(404, 'Pad not found');
        }
    }

    // --- pads -----------------------------------------------------------------

    /**
     * Body (optional): {tags: [...]}, a new pad that starts with these tags.
     */
    private function createPad(): never
    {
        $this->requireWrite();
        $this->rateLimit('create', 60, 3600);
        $tags = trim(Http::body(10_000)) === '' ? [] : Http::jsonBody(10_000)['tags'] ?? [];
        $tags = $tags === [] ? [] : $this->tagsFromRequest($tags);
        $id = $this->pads->create($this->now);
        if ($tags !== []) {
            $this->tags->set($id, $tags);
        }
        Http::json(['id' => $id], 201);
    }

    /**
     * GET /api/pads?ids=a,b,c: which of them exist. IDs cannot be guessed, so this reveals nothing new.
     */
    private function existingPads(): never
    {
        $this->requireRead();
        $ids = explode(',', (string) filter_input(INPUT_GET, 'ids'));
        if (count($ids) > 100) {
            throw new HttpError(400, 'At most 100 ids');
        }
        Http::json(['ids' => $this->pads->existing($ids)]);
    }

    private function loadPad(string $id): never
    {
        $this->requireRead();
        $this->requirePad($id);
        $after = filter_input(INPUT_GET, 'after', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        Http::json($this->pads->load($id, is_int($after) ? $after : null));
    }

    private function deletePad(string $id): never
    {
        $this->requireAdmin();
        $this->requirePad($id);
        $this->uploads->removeFiles($this->pads->delete($id));
        $this->publisher->publish($this->channel('pad', $id), ['type' => 'deleted']);
        Http::json(['ok' => true]);
    }

    private function postUpdate(string $id): never
    {
        $this->requireWrite();
        $this->requirePad($id);
        if ($this->role === Auth::ANON) {
            $this->rateLimit('update', 600, 60, sample: 10);  // only reachable when access is "public"
        }

        // A burst of keystrokes as separate Yjs updates, each with its offset in ms from the first one.
        // Every step is stored as its own update, so what others replay is exactly what is stored.
        $steps = Http::jsonBody(self::MAX_UPDATE_BYTES)['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || $steps === [] || count($steps) > self::MAX_STEPS) {
            throw new HttpError(400, 'Expected steps: a list of 1 to ' . self::MAX_STEPS . ' {t, u} objects');
        }
        $updates = [];
        $timeline = [];
        $inlineBytes = 0;
        foreach ($steps as $step) {
            $t = is_array($step) ? ($step['t'] ?? null) : null;
            if (!is_int($t) || $t < 0 || $t > self::MAX_STEP_OFFSET) {
                throw new HttpError(400, 'Each step needs t: milliseconds from 0 to ' . self::MAX_STEP_OFFSET);
            }
            $bytes = Http::base64($step['u'] ?? null, 'u');
            self::checkYjs($bytes, YjsUpdate::check(...));
            $updates[] = $bytes;
            $timeline[] = ['t' => $t, 'u' => base64_encode($bytes)];
            $inlineBytes += 4 * intdiv(strlen($bytes) + 2, 3);
        }
        $seqs = $this->pads->appendUpdates($id, $updates, $this->now);
        $seq = $seqs[count($seqs) - 1];

        $message = $inlineBytes <= self::MAX_INLINE_UPDATE_B64
            ? ['type' => 'update', 'seq' => $seq, 'steps' => $timeline, 'client' => $this->clientId()]
            : ['type' => 'update-ref', 'seq' => $seq, 'client' => $this->clientId()];
        $this->publisher->publish($this->channel('pad', $id), $message);
        Http::json(['seq' => $seq]);
    }

    private function postAwareness(string $id): never
    {
        $this->requireRead();
        $this->requirePad($id);
        // a typing browser sends up to 4 per second; 3000/min leaves room for ~12 people behind one IP
        $this->rateLimit('awareness', 3000, 60, sample: 10);
        $data = Http::base64(Http::jsonBody(self::MAX_AWARENESS_BYTES)['data'] ?? null, 'data');
        self::checkYjs($data, YjsUpdate::checkAwareness(...));
        $this->publisher->publish($this->channel('pad', $id), ['type' => 'awareness', 'data' => base64_encode($data), 'client' => $this->clientId()]);
        Http::json(['ok' => true]);
    }

    /**
     * Random id each browser tab picks, so it can recognise its own messages coming back.
     */
    private function clientId(): string
    {
        $client = $_SERVER['HTTP_X_CLIENT_ID'] ?? '';
        return is_string($client) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $client) ? $client : '';
    }

    // --- history --------------------------------------------------------------

    private function listCheckpoints(string $id): never
    {
        $this->requireRead();
        $this->requirePad($id);
        Http::json($this->pads->checkpoints($id));
    }

    /**
     * Every browser applies what is stored and published: a malformed update would break the pad for
     * everyone who opens it later (see YjsUpdate), so it is refused here.
     *
     * @param \Closure(string): void $check
     */
    private static function checkYjs(string $bytes, \Closure $check): void
    {
        try {
            $check($bytes);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(400, 'Malformed Yjs data: ' . $e->getMessage());
        }
    }

    private function postCheckpoint(string $id): never
    {
        $this->requireWrite();
        $this->requirePad($id);
        $body = Http::jsonBody(self::MAX_CHECKPOINT_BYTES);
        $uptoSeq = $body['upto_seq'] ?? null;
        $text = $body['text'] ?? null;
        $kind = $body['kind'] ?? 'auto';
        if (!is_int($uptoSeq) || $uptoSeq < 0 || !is_string($text) || !in_array($kind, ['auto', 'restore'], true)) {
            throw new HttpError(400, 'Expected upto_seq (int), state (base64), text (string), kind (auto|restore)');
        }
        $state = Http::base64($body['state'] ?? null, 'state');
        self::checkYjs($state, YjsUpdate::check(...));
        $checkpointId = $this->pads->addCheckpoint($id, $uptoSeq, $state, $text, $kind, $this->now, $this->config);
        $this->publisher->publish($this->channel('pad', $id), ['type' => 'checkpoint', 'id' => $checkpointId, 'title' => PadStore::titleOf($text)]);
        Http::json(['id' => $checkpointId], 201);
    }

    private function getCheckpoint(string $id, int $checkpointId): never
    {
        $this->requireRead();
        $this->requirePad($id);
        $text = $this->pads->checkpointText($id, $checkpointId);
        if ($text === null) {
            throw new HttpError(404, 'Checkpoint not found');
        }
        Http::json(['id' => $checkpointId, 'text' => $text]);
    }

    // --- images ---------------------------------------------------------------

    private function postUpload(string $id): never
    {
        if ($this->role === Auth::ANON) {
            throw new HttpError(401, 'Login required to upload');
        }
        if ($this->config->uploadMode === Config::UPLOADS_OFF) {
            throw new HttpError(403, 'Uploads are disabled');
        }
        $this->requirePad($id);
        $this->rateLimit('upload', 60, 3600);
        $file = $_FILES['image'] ?? null;
        if (!is_array($file)) {
            // PHP drops the whole body when it exceeds post_max_size, so the field is simply missing
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $this->iniBytes('post_max_size')) {
                throw new HttpError(413, 'Image larger than the server accepts (PHP post_max_size is ' . ini_get('post_max_size') . ')');
            }
            throw new HttpError(400, 'Expected one image in the "image" field');
        }
        match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new HttpError(413, 'Image larger than the server accepts (PHP upload_max_filesize is ' . ini_get('upload_max_filesize') . ')'),
            UPLOAD_ERR_PARTIAL => throw new HttpError(400, 'The upload was interrupted, please try again'),
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => throw new HttpError(500, 'The server could not store the upload (PHP upload_tmp_dir)'),
            default => throw new HttpError(400, 'Expected one image in the "image" field'),
        };
        if (!is_uploaded_file($file['tmp_name'])) {
            throw new HttpError(400, 'Expected one image in the "image" field');
        }
        $uploadId = $this->uploads->store($id, $file['tmp_name'], $this->config, $this->now);
        Http::json(['url' => '/img/' . $uploadId], 201);
    }

    /**
     * An ini size like "8M" in bytes.
     */
    private function iniBytes(string $key): int
    {
        $value = trim((string) ini_get($key));
        $number = (int) $value;
        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }

    private function getImage(string $id): never
    {
        $this->requireRead();
        $image = $this->uploads->find($id, $this->now);
        if ($image === null || !is_file($image['path'])) {
            throw new HttpError(404, 'Image not found');
        }
        header('Content-Type: ' . $image['mime']);
        header('Content-Length: ' . filesize($image['path']));
        header('Cache-Control: private, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        readfile($image['path']);
        exit;
    }

    // --- presentations --------------------------------------------------------

    private function startPresentation(string $id): never
    {
        $this->requireRead();
        $this->requirePad($id);
        Http::json($this->presentations->start($id, $this->now), 201);
    }

    private function getPresentation(string $pid): never
    {
        $this->requireRead();
        $presentation = $this->presentations->get($pid, $this->now) ?? throw new HttpError(404, 'Presentation not found');
        Http::json($presentation);
    }

    private function presentationSlide(string $pid): never
    {
        $body = Http::jsonBody(1_000);
        $this->presentations->control($pid, $body['token'] ?? null, $this->now);
        $slide = $body['slide'] ?? null;
        if (!is_int($slide) || $slide < 0 || $slide > 10_000) {
            throw new HttpError(400, 'Expected slide (int)');
        }
        $this->presentations->setSlide($pid, $slide, $this->now);
        // client: the presenter's other window (speaker view) follows, the sending one ignores its own echo
        $this->publisher->publish($this->channel('pres', $pid), ['type' => 'slide', 'slide' => $slide, 'client' => $this->clientId()]);
        Http::json(['ok' => true]);
    }

    private function presentationHeartbeat(string $pid): never
    {
        $this->presentations->control($pid, Http::jsonBody(1_000)['token'] ?? null, $this->now);
        $this->presentations->heartbeat($pid, $this->now);
        $this->publisher->publish($this->channel('pres', $pid), ['type' => 'heartbeat']);
        Http::json(['ok' => true]);
    }

    private function presentationEnd(string $pid): never
    {
        // sendBeacon sends text/plain, so parse the body regardless of its content type
        $this->presentations->control($pid, Http::jsonBody(1_000)['token'] ?? null, $this->now);
        $this->presentations->end($pid, $this->now);
        $this->publisher->publish($this->channel('pres', $pid), ['type' => 'ended']);
        Http::json(['ok' => true]);
    }

    // --- admin ----------------------------------------------------------------

    /**
     * GET /api/pads/all[?q=text]: all pads, or those whose title or newest saved version contains q. Who may
     * see it: 'pad_list' in the config; who may search: 'pad_search'.
     */
    private function allPads(): never
    {
        if (!$this->auth->canList($this->role)) {
            throw $this->role === Auth::ANON ? new HttpError(401, 'Login required') : new HttpError(403, 'Not allowed to list all pads');
        }
        $query = trim((string) filter_input(INPUT_GET, 'q'));
        if (mb_strlen($query, 'UTF-8') > 200) {
            throw new HttpError(400, 'Search text too long');
        }
        if ($query !== '' && !$this->auth->canSearch($this->role)) {
            throw new HttpError(403, 'Not allowed to search pads');
        }
        // ?tag=a&tag=b: pads with both. PHP keeps only the last of repeated names without [], so read the query string.
        $filter = [];
        foreach (explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            if (urldecode($name) === 'tag') {
                $filter[] = urldecode($value);
            }
        }
        $seeTags = $this->auth->canSeeTags($this->role);
        if ($filter !== [] && !$seeTags) {
            throw new HttpError(403, 'Not allowed to see tags');
        }
        try {
            $filter = Tags::normalizeList($filter);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(400, $e->getMessage());
        }
        $pads = $query === '' ? $this->pads->all($filter) : $this->pads->search($query, tags: $filter);
        if ($seeTags) {
            $byPad = $this->tags->byPad();
            $pads = array_map(static fn(array $pad): array => [...$pad, 'tags' => $byPad[$pad['id']] ?? []], $pads);
        }
        Http::json($pads);
    }

    // --- tags -----------------------------------------------------------------

    private function requireSeeTags(): void
    {
        if ($this->config->tags === Config::TAGS_OFF) {
            throw new HttpError(404, 'Tags are switched off');
        }
        if (!$this->auth->canSeeTags($this->role)) {
            throw $this->role === Auth::ANON ? new HttpError(401, 'Login required') : new HttpError(403, 'Not allowed to see tags');
        }
    }

    private function requireEditTags(): void
    {
        $this->requireSeeTags();
        if (!$this->auth->canEditTags($this->role)) {
            throw new HttpError(403, 'Only admins set tags');
        }
    }

    /**
     * Tags from a request body, normalized; 403 unless the role may set tags, 400 if they cannot be tags.
     *
     * @return list<string>
     */
    private function tagsFromRequest(mixed $tags): array
    {
        $this->requireEditTags();
        try {
            return Tags::normalizeList($tags);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(400, $e->getMessage());
        }
    }

    private function padTags(string $id): never
    {
        $this->requireSeeTags();
        $this->requirePad($id);
        Http::json(['tags' => $this->tags->of($id)]);
    }

    /**
     * Body: {tags: [...]}, the pad's whole list. Answers with it as stored (normalized, sorted).
     */
    private function setPadTags(string $id): never
    {
        $tags = $this->tagsFromRequest(Http::jsonBody(10_000)['tags'] ?? null);
        $this->requirePad($id);
        $this->rateLimit('tags', 600, 3600);
        $this->tags->set($id, $tags);
        // only that they changed: readers of the pad get the message too, and may not see tags
        $this->publisher->publish($this->channel('pad', $id), ['type' => 'tags', 'client' => $this->clientId()]);
        Http::json(['tags' => $tags]);
    }

    private function tagCounts(): never
    {
        $this->requireSeeTags();
        Http::json($this->tags->counts());
    }

    /**
     * Body: {from, to}. Renames a tag on every pad, or merges it into to if that exists. Admins only.
     */
    private function renameTag(): never
    {
        $this->requireSeeTags();
        $this->requireAdmin();
        $body = Http::jsonBody(1_000);
        if (!is_string($body['from'] ?? null) || !is_string($body['to'] ?? null)) {
            throw new HttpError(400, 'Expected from and to: tag names');
        }
        try {
            $from = Tags::normalize($body['from']);
            $to = Tags::normalize($body['to']);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(400, $e->getMessage());
        }
        Http::json(['tag' => $to, 'pads' => $this->tags->rename($from, $to)]);
    }

    // --- custom style ---------------------------------------------------------

    /**
     * A published stylesheet. Public like the built assets: the login page of a private site uses it too.
     */
    private function customCss(string $hash): never
    {
        $css = $this->styles->css($hash) ?? throw new HttpError(404, 'Not found');
        header('Content-Type: text/css; charset=utf-8');
        // the name is the hash of the content: it never changes
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        echo $css;
        exit;
    }

    /**
     * The source in use (with its hash, for publishing over it), or the template before the first publish.
     */
    private function getStyle(): never
    {
        $this->requireAdmin();
        $latest = $this->styles->latest();
        Http::json(['source' => $latest['source'] ?? Styles::template(), 'hash' => $latest['hash'] ?? '']);
    }

    /**
     * Body: {source, base}. base is the hash the admin started from ('' for none): when someone else published
     * meanwhile, 409, unless force is set.
     */
    private function publishStyle(): never
    {
        $this->requireAdmin();
        $body = Http::jsonBody(Styles::MAX_BYTES * 2 + 1000);
        $source = $body['source'] ?? null;
        if (!is_string($source)) {
            throw new HttpError(400, 'Expected source: the stylesheet');
        }
        $current = $this->styles->current()['hash'] ?? '';
        if (($body['base'] ?? null) !== $current && ($body['force'] ?? false) !== true) {
            throw new HttpError(409, 'Someone else published a style meanwhile');
        }
        try {
            $style = $this->styles->publish($source, $this->now);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(400, $e->getMessage());
        }
        header('X-Phpad-Style: ' . $style['hash']);  // set before it changed
        Http::json($style);
    }

    private function styleVersions(): never
    {
        $this->requireAdmin();
        Http::json($this->styles->versions());
    }

    private function styleVersion(int $id): never
    {
        $this->requireAdmin();
        Http::json(['source' => $this->styles->source($id) ?? throw new HttpError(404, 'Version not found')]);
    }

    // --- live events ----------------------------------------------------------

    private function subscribePad(string $id): never
    {
        $this->requireRead();
        $this->requirePad($id);
        new \Nchan()->subscribe($this->channel('pad', $id));
    }

    private function subscribePresentation(string $pid): never
    {
        $this->requireRead();
        $this->presentations->get($pid, $this->now) ?? throw new HttpError(404, 'Presentation not found');
        new \Nchan()->subscribe($this->channel('pres', $pid));
    }
}
