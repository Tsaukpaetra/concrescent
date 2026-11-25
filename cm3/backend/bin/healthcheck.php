#!/usr/bin/env php
<?php
/**
 * Docker healthcheck for the CM3 application.
 *
 * Bootstraps the full application by requiring index.php in CLI mode,
 * spoofing the HTTP environment so Slim's router resolves the correct
 * route.  Verifies HTTP 200 + a valid JSON response body.
 *
 * Exit codes: 0 = healthy, 1 = unhealthy (reason on STDERR). 2 = Pre-check fail
 */

declare(strict_types=1);

// ── 1. Guard: must run as www-data (PHP-FPM user) ─────────────────────

$effectiveUser = function_exists('posix_geteuid') ? posix_geteuid() : null;
try {
    $pw = posix_getpwnam('www-data');
    if ($pw !== false && is_array($pw)) {
        if ($effectiveUser === $pw['uid']) {
            // Running as www-data — proceed.
        } else {
            fwrite(STDERR, "healthcheck: must run as www-data (effective uid {$effectiveUser})\n");
            exit(2);
        }
    } elseif ($effectiveUser !== null) {
        // www-data user not found in /etc/passwd — fall back to uid check.
        fwrite(STDERR, "healthcheck: must run as www-data (effective uid {$effectiveUser})\n");
        exit(2);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "healthcheck: could not determine running user — {$e->getMessage()}\n");
    exit(2);
}

// ── 2. Bootstrap AppConfig ────────────────────────────────────────────

require __DIR__ . '/../vendor/autoload.php';

$container = (new \CM3_Lib\Factory\ContainerFactory())->createInstance();
$appConfig = $container->get(\CM3_Lib\AppConfig::class);

$tokenSecret = $appConfig->get('environment')['token_secret'] ?? '';
if ($tokenSecret === '') {
    fwrite(STDERR, "healthcheck: token_secret is empty — unhealthy\n");
    exit(3);
}

$token = hash('sha256', $tokenSecret);

// ── 2. Spoof HTTP environment ────────────────────────────────────────

// The full URI that nginx sends to PHP-FPM.  Slim strips base_path
// from it before matching, so we include both the base_path and the
// registered group/route path.
$basePath  = rtrim($appConfig->get('environment')['base_path'] ?? '', '/');
$uri       = "{$basePath}/public/Queue/Webhook";
$query     = http_build_query([
    'batch'   => 10,
    'timeout' => 8,
    'token'   => $token,
], '', '&', PHP_QUERY_RFC3986);

$_GET = [
    'batch'   => 10,
    'timeout' => 8,
    'token'   => $token,
];

$_SERVER = [
    'REQUEST_METHOD'  => 'GET',
    'REQUEST_URI'     => "{$uri}?{$query}",
    'QUERY_STRING'    => $query,
    'SCRIPT_NAME'     => '/index.php',
    'PHP_SELF'        => '/index.php',
    'REMOTE_ADDR'     => '127.0.0.1',
    'HTTP_USER_AGENT' => 'Docker Internal Healthcheck',
    'HTTPS'           => 'on',
    'SERVER_PORT'     => '443',
    'SERVER_NAME'     => 'localhost',
    'HTTP_HOST'       => 'localhost',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
];

// ── 3. Run index.php ─────────────────────────────────────────────────

try {
    // Outer buffer — traps any output from request processing / response emitter.
    // index.php has its own ob_start()/ob_get_clean() which continues to work normally.
    ob_start();

    require __DIR__ . '/../index.php';

    // Slim\App::run() always emits at least 200 as default.  Capture
    // everything the emitter wrote (body + any CLI-mode header calls).
    $output = ob_get_clean();
} catch (\Throwable $e) {
    ob_get_clean();
    fwrite(STDERR, "healthcheck: exception — {$e->getMessage()}\n");
    exit(1);
}

// ── 4. Validate ──────────────────────────────────────────────────────

// Verify HTTP status — in CLI mode Slim may not have set it via
// header(), but http_response_code() still reflects the response object.
$status = http_response_code();
if ($status !== 200) {
    fwrite(STDERR, "healthcheck: HTTP {$status}\n");
    fwrite(STDERR, "{$output}\n");
    exit(1);
}

if (!is_array(json_decode($output, true))) {
    fwrite(STDERR, "healthcheck: response is not valid JSON\n");
    fwrite(STDERR, "{$output}\n");
    exit(1);
}

exit(0);
