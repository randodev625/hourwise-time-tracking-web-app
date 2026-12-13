<?php
function public_root_path(string $path = ''): string {
    $root = dirname(__DIR__, 2);
    if ($path === '') {
        return $root;
    }

    return $root . '/' . ltrim($path, '/');
}

function secrets_root_path(string $path = ''): string {
    $root = dirname(public_root_path()) . '/secrets';
    if ($path === '') {
        return $root;
    }

    return $root . '/' . ltrim($path, '/');
}

function start_session(array $config): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name($config['app']['session_name'] ?? 'tt_sess');
    $lifetime = (int)($config['app']['session_lifetime'] ?? 0);
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => '/',
        'secure' => $config['app']['session_secure'] ?? false,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    // Enforce the same lifetime on the server, even before PHP collects old sessions.
    $issuedAt = $_SESSION['__regenerated'] ?? null;
    if (!is_int($issuedAt) || ($lifetime > 0 && time() - $issuedAt >= $lifetime)) {
        clear_auth_session();
    }
}

function normalize_app_path(string $path): string {
    $path = str_replace('\\', '/', trim($path));
    if ($path === '') {
        return '/';
    }

    if (!str_starts_with($path, '/')) {
        $path = '/' . $path;
    }

    $path = preg_replace('#/+#', '/', $path) ?? '/';

    if ($path === '/index.php') {
        return '/';
    }

    if (str_starts_with($path, '/index.php/')) {
        $path = substr($path, strlen('/index.php'));
        if ($path === false || $path === '') {
            return '/';
        }
    }

    if ($path !== '/') {
        $path = rtrim($path, '/');
    }

    return $path !== '' ? $path : '/';
}

function request_path(): string {
    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($requestUri, PHP_URL_PATH) ?? '/');
    return normalize_app_path($path);
}

function app_routes(): array {
    static $routes = null;
    if ($routes === null) {
        $routes = require public_root_path('inc/core/routes.php');
    }

    return $routes;
}

function app_routes_by_name(): array {
    static $routesByName = null;
    if ($routesByName !== null) {
        return $routesByName;
    }

    $routesByName = [];
    foreach (app_routes() as $path => $route) {
        $name = (string)($route['name'] ?? '');
        if ($name === '') {
            continue;
        }

        $route['path'] = $path;
        $routesByName[$name] = $route;
    }

    return $routesByName;
}

function route_canonical_name(array $route): string {
    return (string)($route['canonical'] ?? $route['name'] ?? '');
}

function route_param_names(string $path): array {
    preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $path, $matches);
    return $matches[1] ?? [];
}

function route_is_dynamic_path(string $path): bool {
    return str_contains($path, '{') && str_contains($path, '}');
}

function match_dynamic_route_path(string $routePath, string $path): ?array {
    $normalizedRoutePath = normalize_app_path($routePath);
    $normalizedPath = normalize_app_path($path);

    $routeSegments = explode('/', trim($normalizedRoutePath, '/'));
    $pathSegments = explode('/', trim($normalizedPath, '/'));

    if (count($routeSegments) !== count($pathSegments)) {
        return null;
    }

    $params = [];
    foreach ($routeSegments as $index => $routeSegment) {
        $pathSegment = $pathSegments[$index] ?? '';

        if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/', $routeSegment, $matches)) {
            $params[$matches[1]] = rawurldecode($pathSegment);
            continue;
        }

        if ($routeSegment !== $pathSegment) {
            return null;
        }
    }

    return $params;
}

function resolve_route(string $path): ?array {
    $path = normalize_app_path($path);
    $routes = app_routes();

    foreach ($routes as $routePath => $route) {
        if (route_is_dynamic_path($routePath)) {
            continue;
        }

        $normalizedRoutePath = normalize_app_path($routePath);
        if ($normalizedRoutePath !== $path) {
            continue;
        }

        $route['path'] = $normalizedRoutePath;
        $route['params'] = [];
        return $route;
    }

    foreach ($routes as $routePath => $route) {
        if (!route_is_dynamic_path($routePath)) {
            continue;
        }

        $params = match_dynamic_route_path($routePath, $path);
        if ($params === null) {
            continue;
        }

        $route['path'] = normalize_app_path($routePath);
        $route['params'] = $params;
        return $route;
    }

    return null;
}

function app_routes_by_script_path(): array {
    static $routesByScriptPath = null;
    if ($routesByScriptPath !== null) {
        return $routesByScriptPath;
    }

    $routesByScriptPath = [];
    $baseDir = str_replace('\\', '/', public_root_path());

    foreach (app_routes_by_name() as $route) {
        $file = str_replace('\\', '/', (string)($route['file'] ?? ''));
        if ($file === '' || !str_starts_with($file, $baseDir)) {
            continue;
        }

        if ((string)($route['name'] ?? '') !== route_canonical_name($route)) {
            continue;
        }

        $scriptPath = substr($file, strlen($baseDir));
        if ($scriptPath === false || $scriptPath === '') {
            continue;
        }

        $scriptPath = normalize_app_path($scriptPath);
        $routesByScriptPath[$scriptPath] = $route;
    }

    return $routesByScriptPath;
}

function current_route(): ?array {
    $routeName = trim((string)($_SERVER['HOURWISE_ROUTE_NAME'] ?? ''));
    if ($routeName !== '') {
        $route = app_routes_by_name()[$routeName] ?? null;
        if ($route !== null && !isset($route['params'])) {
            $route['params'] = (array)($_SERVER['HOURWISE_ROUTE_PARAMS'] ?? []);
            $route['path'] = (string)($route['path'] ?? $_SERVER['HOURWISE_ROUTE_PATH'] ?? '');
        }
        return $route;
    }

    $path = request_path();
    $route = resolve_route($path);
    if ($route !== null) {
        return $route;
    }

    $scriptCandidates = [
        normalize_app_path((string)($_SERVER['PHP_SELF'] ?? '')),
        normalize_app_path((string)($_SERVER['SCRIPT_NAME'] ?? '')),
        $path,
    ];

    $routesByScriptPath = app_routes_by_script_path();
    foreach ($scriptCandidates as $candidate) {
        if (isset($routesByScriptPath[$candidate])) {
            return $routesByScriptPath[$candidate];
        }
    }

    return null;
}

function current_route_name(): string {
    $route = current_route();
    if ($route === null) {
        return '';
    }

    return route_canonical_name($route);
}

function current_route_path(): string {
    $route = current_route();
    return (string)($route['path'] ?? request_path());
}

function route_is(string|array $names): bool {
    $current = current_route_name();
    if ($current === '') {
        return false;
    }

    if (is_string($names)) {
        return $current === $names;
    }

    return in_array($current, $names, true);
}

function current_route_option(string $key, mixed $default = null): mixed {
    $route = current_route();
    if ($route === null) {
        return $default;
    }

    if (array_key_exists($key, $route)) {
        return $route[$key];
    }

    $canonicalName = trim((string)($route['canonical'] ?? ''));
    if ($canonicalName === '') {
        return $default;
    }

    $canonicalRoute = app_routes_by_name()[$canonicalName] ?? null;
    if (!is_array($canonicalRoute) || !array_key_exists($key, $canonicalRoute)) {
        return $default;
    }

    return $canonicalRoute[$key];
}

function current_route_layout(): string {
    $layout = trim((string)current_route_option('layout', 'app'));
    return $layout !== '' ? $layout : 'app';
}

function current_route_title(): string {
    return trim((string)current_route_option('title', ''));
}

function page_title(): string {
    global $page_title;

    $override = isset($page_title) ? trim((string)$page_title) : '';
    if ($override !== '') {
        return $override;
    }

    $title = current_route_title();
    return $title !== '' ? $title : 'HourWise';
}

function page_heading(): string {
    global $page_heading;

    $override = isset($page_heading) ? trim((string)$page_heading) : '';
    if ($override !== '') {
        return $override;
    }

    $heading = trim((string)current_route_option('heading', ''));
    if ($heading !== '') {
        return $heading;
    }

    return page_title();
}

function page_subtitle(): string {
    global $page_subtitle;

    $override = isset($page_subtitle) ? trim((string)$page_subtitle) : '';
    if ($override !== '') {
        return $override;
    }

    return trim((string)current_route_option('subtitle', ''));
}

function page_message(): string {
    global $page_message;

    $override = isset($page_message) ? trim((string)$page_message) : '';
    if ($override !== '') {
        return $override;
    }

    $message = trim((string)current_route_option('message', ''));
    if ($message !== '') {
        return $message;
    }

    return page_subtitle();
}

function page_body_class(): string {
    global $page_body_class;

    return trim((string)($page_body_class ?? ''));
}

function document_title(): string {
    $title = page_title();
    return $title === 'HourWise' ? 'HourWise' : $title . ' - HourWise';
}

function layout_header_path(?string $layout = null): string {
    $layout = trim((string)($layout ?? current_route_layout()));

    return match ($layout) {
        'auth' => public_root_path('inc/layout/auth_header.php'),
        'error' => public_root_path('inc/layout/error_header.php'),
        'setup' => public_root_path('inc/layout/setup_header.php'),
        default => public_root_path('inc/layout/header.php'),
    };
}

function layout_footer_path(?string $layout = null): string {
    $layout = trim((string)($layout ?? current_route_layout()));

    return match ($layout) {
        'auth' => public_root_path('inc/layout/auth_footer.php'),
        'error' => public_root_path('inc/layout/error_footer.php'),
        'setup' => public_root_path('inc/layout/setup_footer.php'),
        default => public_root_path('inc/layout/footer.php'),
    };
}

function render_layout_header(?string $layout = null): void {
    require layout_header_path($layout);
}

function render_layout_footer(?string $layout = null): void {
    require layout_footer_path($layout);
}

function route_url(string $name, array $query = []): string {
    $route = app_routes_by_name()[$name] ?? null;
    $path = (string)($route['path'] ?? '/');

    foreach (route_param_names($path) as $paramName) {
        if (!array_key_exists($paramName, $query)) {
            continue;
        }

        $replacement = rawurlencode((string)$query[$paramName]);
        $path = str_replace('{' . $paramName . '}', $replacement, $path);
        unset($query[$paramName]);
    }

    if ($query !== []) {
        $path .= '?' . http_build_query($query);
    }

    return $path;
}

function redirect_to_route(string $name, array $query = [], int $status = 302): void {
    header('Location: ' . route_url($name, $query), true, $status);
    exit;
}

function should_redirect_to_canonical_route(): bool {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return false;
    }

    $route = current_route();
    if ($route === null) {
        return false;
    }

    $requestedPath = request_path();
    $canonicalRouteName = current_route_name();
    if ($canonicalRouteName === '') {
        return false;
    }

    $canonicalUrl = route_url($canonicalRouteName, array_merge((array)($route['params'] ?? []), $_GET));
    if (str_contains($canonicalUrl, '{') || str_contains($canonicalUrl, '}')) {
        return false;
    }

    $canonicalPath = normalize_app_path((string)(parse_url($canonicalUrl, PHP_URL_PATH) ?? ''));
    if ($canonicalPath === '' || $requestedPath === $canonicalPath) {
        return false;
    }

    return str_ends_with($requestedPath, '.php') || !route_is_dynamic_path((string)($route['path'] ?? ''));
}

function redirect_to_canonical_route_if_needed(int $status = 302): void {
    if (!should_redirect_to_canonical_route()) {
        return;
    }

    $route = current_route();
    if ($route === null) {
        return;
    }

    $routeName = current_route_name();
    if ($routeName === '') {
        return;
    }

    $redirectToQuery = array_merge((array)($route['params'] ?? []), $_GET);
    redirect_to_route($routeName, $redirectToQuery, $status);
}

function require_login(): void {
    if (empty($_SESSION['user'])) {
        redirect_to_route('login');
    }
}

function user_id(): ?int { return $_SESSION['user']['id'] ?? null; }

function current_user(): ?array { return $_SESSION['user'] ?? null; }

function current_running_timer(): ?array {
    static $runningTimer = false;

    if ($runningTimer !== false) {
        return $runningTimer;
    }

    if (!isset($GLOBALS['pdo']) || !($GLOBALS['pdo'] instanceof PDO)) {
        $runningTimer = null;
        return $runningTimer;
    }

    $userId = user_id();
    if ($userId === null || $userId <= 0) {
        $runningTimer = null;
        return $runningTimer;
    }

    $stmt = $GLOBALS['pdo']->prepare('
        SELECT id, start_time
        FROM time_records
        WHERE user_id = ? AND duration IS NULL
        ORDER BY start_time DESC
        LIMIT 1
    ');
    $stmt->execute([$userId]);
    $runningTimer = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    return $runningTimer;
}

function app_log_path(string $filename): string {
    return secrets_root_path('logs/' . ltrim($filename, '/'));
}

function write_log_line(string $filename, array $entry): void {
    $dir = dirname(app_log_path($filename));
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        error_log('Could not create application log directory.');
        return;
    }

    $path = app_log_path($filename);
    $entry['timestamp'] = gmdate('c');
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($line === false || error_log($line . PHP_EOL, 3, $path) === false) {
        error_log('Could not write application log entry.');
        return;
    }

    @chmod($path, 0600);
}

function log_exception(Throwable $e, string $message, array $context = []): void {
    write_log_line('app.log', [
        'level' => 'error',
        'message' => $message,
        'exception' => get_class($e),
        'exception_message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'context' => sanitize_log_context($context),
    ]);
}

function audit_log(string $event, array $context = []): void {
    write_log_line('audit.log', [
        'event' => $event,
        'user_id' => user_id(),
        'ip_hash' => hash('sha256', client_ip_address()),
        'context' => sanitize_log_context($context),
    ]);
}

function sanitize_log_context(array $context): array {
    $safe = [];
    foreach ($context as $key => $value) {
        $key = (string)$key;
        if (preg_match('/pass(word)?|secret|token|csrf|credential/i', $key)) {
            $safe[$key] = '[redacted]';
            continue;
        }

        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            $safe[$key] = $value;
            continue;
        }

        if (is_string($value)) {
            $safe[$key] = mb_substr($value, 0, 500);
            continue;
        }

        $safe[$key] = '[unsupported]';
    }
    return $safe;
}

function pdo_connection_options(array $overrides = []): array {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $initCommandAttr = PHP_VERSION_ID >= 80400
        ? Pdo\Mysql::ATTR_INIT_COMMAND
        : PDO::MYSQL_ATTR_INIT_COMMAND;

    $options[$initCommandAttr] = "SET sql_mode='STRICT_ALL_TABLES', time_zone='+00:00'";

    foreach ($overrides as $key => $value) {
        $options[$key] = $value;
    }

    return $options;
}

function set_user_session(array $user): void {
    $timezone = (string)($user['timezone'] ?? app_default_timezone());
    if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        $timezone = app_default_timezone();
    }

    $_SESSION['user'] = [
        'id' => (int)($user['id'] ?? 0),
        'email' => (string)($user['email'] ?? ''),
        'display_name' => (string)($user['display_name'] ?? ''),
        'avatar_path' => (string)($user['avatar_path'] ?? ''),
        'timezone' => $timezone,
    ];
}

function avatar_url(?string $path): ?string {
    $path = trim((string)$path);
    if ($path === '') return null;
    if (!preg_match('#^/uploads/avatars/avatar_[0-9]+_[a-f0-9]{16}\.(jpg|png|webp)$#', $path)) {
        return null;
    }
    return $path;
}

function avatar_file_path(?string $path): ?string {
    $path = avatar_url($path);
    if ($path === null) {
        return null;
    }

    $dir = realpath(public_root_path('uploads/avatars'));
    if ($dir === false) {
        return null;
    }

    $fullPath = $dir . '/' . basename($path);
    $realPath = realpath($fullPath);
    if ($realPath === false || !str_starts_with($realPath, $dir . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $realPath;
}

function user_display_name(?array $user): string {
    $display = trim((string)($user['display_name'] ?? ''));
    if ($display !== '') return $display;
    $email = trim((string)($user['email'] ?? ''));
    if ($email !== '') return preg_replace('/@.*$/', '', $email);
    return 'Account';
}

function user_initials(?array $user): string {
    $name = trim((string)($user['display_name'] ?? ''));
    if ($name !== '') {
        $parts = preg_split('/\s+/', $name) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        if ($initials !== '') return $initials;
    }
    $email = trim((string)($user['email'] ?? ''));
    if ($email !== '') return strtoupper(substr($email, 0, 1));
    return 'U';
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): bool {
    $expected = $_SESSION['csrf'] ?? null;
    $submitted = $_POST['csrf'] ?? null;
    return is_string($expected) && $expected !== ''
        && is_string($submitted) && hash_equals($expected, $submitted);
}

function rotate_csrf_token(): string {
    unset($_SESSION['csrf']);
    return csrf_token();
}

function refresh_session_security(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    session_regenerate_id(true);
    $_SESSION['__regenerated'] = time();
    rotate_csrf_token();
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function base32_encode_no_padding(string $bytes): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    $encoded = '';
    $length = strlen($bytes);

    for ($i = 0; $i < $length; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }

    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $encoded .= $alphabet[bindec($chunk)];
    }

    return $encoded;
}

function base32_decode_no_padding(string $encoded): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $encoded = strtoupper(preg_replace('/[^A-Z2-7]/', '', $encoded) ?? '');
    $bits = '';
    $bytes = '';

    $length = strlen($encoded);
    for ($i = 0; $i < $length; $i++) {
        $position = strpos($alphabet, $encoded[$i]);
        if ($position === false) {
            return '';
        }
        $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
    }

    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $bytes .= chr(bindec($chunk));
        }
    }

    return $bytes;
}

function two_factor_generate_secret(): string {
    return base32_encode_no_padding(random_bytes(20));
}

function two_factor_code(string $secret, ?int $timestamp = null): string {
    $key = base32_decode_no_padding($secret);
    if ($key === '') {
        return '';
    }

    $counter = intdiv($timestamp ?? time(), 30);
    $binaryCounter = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binaryCounter, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $value = (
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF)
    );

    return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
}

function two_factor_verify_code(string $secret, string $code, int $window = 1): bool {
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (!preg_match('/^\d{6}$/', $code)) {
        return false;
    }

    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(two_factor_code($secret, $now + ($i * 30)), $code)) {
            return true;
        }
    }

    return false;
}

function two_factor_otpauth_uri(string $secret, string $email): string {
    $issuer = 'Hourwise';
    $label = rawurlencode($issuer . ':' . $email);
    return 'otpauth://totp/' . $label
        . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=6&period=30';
}

function two_factor_settings(PDO $pdo, int $userId): ?array {
    static $tableReady = null;
    if ($tableReady === null) {
        $tableReady = table_exists($pdo, 'user_two_factor');
    }
    if (!$tableReady) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT user_id, secret, recovery_codes_json, enabled_at FROM user_two_factor WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);
    return $settings ?: null;
}

function two_factor_enabled(PDO $pdo, int $userId): bool {
    return two_factor_settings($pdo, $userId) !== null;
}

function two_factor_generate_recovery_codes(int $count = 8): array {
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $codes[] = strtoupper(bin2hex(random_bytes(4)));
    }
    return $codes;
}

function two_factor_hash_recovery_codes(array $codes): string {
    $hashes = [];
    foreach ($codes as $code) {
        $hashes[] = password_hash(two_factor_normalize_recovery_code((string)$code), PASSWORD_DEFAULT);
    }
    return json_encode($hashes, JSON_UNESCAPED_SLASHES) ?: '[]';
}

function two_factor_normalize_recovery_code(string $code): string {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
}

function two_factor_use_recovery_code(PDO $pdo, int $userId, string $code): bool {
    $settings = two_factor_settings($pdo, $userId);
    if (!$settings) {
        return false;
    }

    $normalized = two_factor_normalize_recovery_code($code);
    if ($normalized === '') {
        return false;
    }

    $hashes = json_decode((string)($settings['recovery_codes_json'] ?? '[]'), true);
    if (!is_array($hashes)) {
        $hashes = [];
    }

    foreach ($hashes as $index => $hash) {
        if (is_string($hash) && password_verify($normalized, $hash)) {
            unset($hashes[$index]);
            $updated = json_encode(array_values($hashes), JSON_UNESCAPED_SLASHES) ?: '[]';
            $stmt = $pdo->prepare('UPDATE user_two_factor SET recovery_codes_json = ? WHERE user_id = ?');
            $stmt->execute([$updated, $userId]);
            return true;
        }
    }

    return false;
}

function two_factor_complete_login(PDO $pdo, int $userId): ?array {
    $stmt = $pdo->prepare('SELECT id, email, display_name, avatar_path, timezone FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return null;
    }

    set_user_session($user);
    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_started_at']);
    auth_rate_limit_clear($pdo, 'two_factor', (string)$userId);
    refresh_session_security();
    audit_log('login_success');

    return $user;
}

function safe_redirect_path(string $value, string $fallback = '/entries', array $allowedPaths = []): string {
    $value = trim($value);
    $normalizedFallback = normalize_app_path($fallback);
    if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value)) {
        return $normalizedFallback;
    }

    if (str_contains($value, '\\') || str_starts_with($value, '//')) {
        return $normalizedFallback;
    }

    $parts = parse_url($value);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
        return $normalizedFallback;
    }

    $path = (string)($parts['path'] ?? '');
    if ($path === '' || str_contains($path, '..')) {
        return $normalizedFallback;
    }

    $normalizedPath = normalize_app_path($path);
    $allowedPaths = $allowedPaths ?: [
        '/entries',
        '/track',
        '/dashboard',
        '/entries.php',
        '/track.php',
        '/dashboard.php',
    ];
    $normalizedAllowedPaths = array_map(static fn(string $allowedPath): string => normalize_app_path($allowedPath), $allowedPaths);
    if (!in_array($normalizedPath, $normalizedAllowedPaths, true)) {
        return $normalizedFallback;
    }

    $safePath = $normalizedPath;
    if (isset($parts['query']) && $parts['query'] !== '') {
        $safePath .= '?' . $parts['query'];
    }

    return $safePath;
}

function add_query_arg(string $path, string $key, string $value): string {
    $separator = str_contains($path, '?') ? '&' : '?';
    return $path . $separator . rawurlencode($key) . '=' . rawurlencode($value);
}

function client_ip_address(): string {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip !== '' ? $ip : 'unknown';
}

function auth_rate_limit_policy(string $action): array {
    return match ($action) {
        'login' => [
            'max_attempts' => 10,
            'window_minutes' => 15,
            'lock_minutes' => 15,
        ],
        'password_reset' => [
            'max_attempts' => 5,
            'window_minutes' => 60,
            'lock_minutes' => 60,
        ],
        'email_verification' => [
            'max_attempts' => 5,
            'window_minutes' => 60,
            'lock_minutes' => 60,
        ],
        'two_factor' => [
            'max_attempts' => 10,
            'window_minutes' => 15,
            'lock_minutes' => 15,
        ],
        default => [
            'max_attempts' => 10,
            'window_minutes' => 15,
            'lock_minutes' => 15,
        ],
    };
}

function auth_rate_limit_table_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready === null) {
        $ready = table_exists($pdo, 'auth_rate_limits');
    }
    return $ready;
}

function auth_rate_limit_keys(string $subject): array {
    $subject = strtolower(trim($subject));
    return [
        hash('sha256', $subject),
        hash('sha256', client_ip_address()),
    ];
}

function auth_rate_limit_status(PDO $pdo, string $action, string $subject): array {
    if (!auth_rate_limit_table_ready($pdo)) {
        return ['limited' => false, 'available' => false];
    }

    [$subjectHash, $ipHash] = auth_rate_limit_keys($subject);
    $stmt = $pdo->prepare(
        'SELECT attempts, first_attempt_at, locked_until
         FROM auth_rate_limits
         WHERE action = ? AND subject_hash = ? AND ip_hash = ?
         LIMIT 1'
    );
    $stmt->execute([$action, $subjectHash, $ipHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['limited' => false, 'available' => true];
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    if (!empty($row['locked_until'])) {
        $lockedUntil = new DateTimeImmutable($row['locked_until'], new DateTimeZone('UTC'));
        if ($lockedUntil > $now) {
            return [
                'limited' => true,
                'available' => true,
                'locked_until' => $lockedUntil,
            ];
        }
    }

    $policy = auth_rate_limit_policy($action);
    $firstAttemptAt = new DateTimeImmutable($row['first_attempt_at'], new DateTimeZone('UTC'));
    if ($firstAttemptAt->modify('+' . (int)$policy['window_minutes'] . ' minutes') <= $now) {
        return ['limited' => false, 'available' => true];
    }

    return ['limited' => false, 'available' => true];
}

function auth_rate_limit_record_attempt(PDO $pdo, string $action, string $subject): void {
    if (!auth_rate_limit_table_ready($pdo)) {
        return;
    }

    [$subjectHash, $ipHash] = auth_rate_limit_keys($subject);
    $policy = auth_rate_limit_policy($action);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowSql = $now->format('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, attempts, first_attempt_at
             FROM auth_rate_limits
             WHERE action = ? AND subject_hash = ? AND ip_hash = ?
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->execute([$action, $subjectHash, $ipHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $insert = $pdo->prepare(
                'INSERT INTO auth_rate_limits
                    (action, subject_hash, ip_hash, attempts, first_attempt_at, last_attempt_at, locked_until)
                 VALUES (?, ?, ?, 1, ?, ?, NULL)'
            );
            $insert->execute([$action, $subjectHash, $ipHash, $nowSql, $nowSql]);
            $pdo->commit();
            return;
        }

        $firstAttemptAt = new DateTimeImmutable($row['first_attempt_at'], new DateTimeZone('UTC'));
        $windowExpired = $firstAttemptAt->modify('+' . (int)$policy['window_minutes'] . ' minutes') <= $now;
        $attempts = $windowExpired ? 1 : ((int)$row['attempts'] + 1);
        $firstAttemptSql = $windowExpired ? $nowSql : $row['first_attempt_at'];
        $lockedUntilSql = null;

        if ($attempts >= (int)$policy['max_attempts']) {
            $lockedUntilSql = $now->modify('+' . (int)$policy['lock_minutes'] . ' minutes')->format('Y-m-d H:i:s');
        }

        $update = $pdo->prepare(
            'UPDATE auth_rate_limits
             SET attempts = ?, first_attempt_at = ?, last_attempt_at = ?, locked_until = ?
             WHERE id = ?'
        );
        $update->execute([$attempts, $firstAttemptSql, $nowSql, $lockedUntilSql, (int)$row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function auth_rate_limit_clear(PDO $pdo, string $action, string $subject): void {
    if (!auth_rate_limit_table_ready($pdo)) {
        return;
    }

    [$subjectHash, $ipHash] = auth_rate_limit_keys($subject);
    $stmt = $pdo->prepare('DELETE FROM auth_rate_limits WHERE action = ? AND subject_hash = ? AND ip_hash = ?');
    $stmt->execute([$action, $subjectHash, $ipHash]);
}

function iso_datetime(string $dt): string { return date('Y-m-d H:i:s', strtotime($dt)); }

function week_bounds(DateTime $ref): array {
    $start = clone $ref;

    // Sunday-start week
    if ($start->format('w') !== '0') {
        $start->modify('last sunday');
    }

    $start->setTime(0, 0, 0);

    $end = clone $start;
    $end->modify('+6 days')->setTime(23, 59, 59);

    return [$start, $end];
}

function token64(): string { return bin2hex(random_bytes(32)); }

function base_url(string $path = ''): string {
    $cfg = require public_root_path('inc/core/config.php');
    return rtrim($cfg['app']['base_url'], '/') . '/' . ltrim($path, '/');
}

function app_default_timezone(): string {
    $cfg = require public_root_path('inc/core/config.php');
    $tz = (string)($cfg['app']['timezone'] ?? 'UTC');
    return in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
}

function user_timezone(): string {
    $tz = (string)($_SESSION['user']['timezone'] ?? '');
    if ($tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) {
        return $tz;
    }
    return app_default_timezone();
}

function user_timezone_object(): DateTimeZone {
    return new DateTimeZone(user_timezone());
}

function parse_local_datetime(
    string $value,
    DateTimeZone $localTz,
    DateTimeZone $utcTz,
    ?string $originalUtc
): ?string {
    $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
    $dt = DateTimeImmutable::createFromFormat('!' . $format, $value, $localTz);
    if (!$dt || $dt->format($format) !== $value) {
        return null;
    }

    // A local clock reading can represent two instants when daylight saving ends.
    if ($originalUtc !== null) {
        $original = new DateTimeImmutable($originalUtc, $utcTz);
        if ($original->setTimezone($localTz)->format('Y-m-d H:i:s') === $dt->format('Y-m-d H:i:s')) {
            return $originalUtc;
        }
    }
    return $dt->setTimezone($utcTz)->format('Y-m-d H:i:s');
}

function formatLocalTime($utc_time, $format = 'Y-m-d\TH:i') {
    if (!$utc_time) return '';
    $dt = new DateTime($utc_time, new DateTimeZone('UTC'));
    $dt->setTimezone(user_timezone_object());
    return $dt->format($format);
}

function formatLocalTimeRecentEntries($utc_time, $format = 'M j, Y g:i A') {
    if (!$utc_time) return '';
    $dt = new DateTime($utc_time, new DateTimeZone('UTC'));
    $dt->setTimezone(user_timezone_object());
    return $dt->format($format);
}

function fmt_dur($secs) {
    if (!$secs) return "0:00";
    $h = floor($secs / 3600);
    $m = floor(($secs % 3600) / 60);
    $s = $secs % 60;
    return $h > 0 ? sprintf("%d:%02d:%02d", $h, $m, $s) : sprintf("%d:%02d", $m, $s);
}

function entry_project_label(array $row): string {
    $client = trim((string)($row['client_name'] ?? ''));
    $project = trim((string)($row['project_name'] ?? ''));
    $legacy = trim((string)($row['legacy_job_name'] ?? ''));

    if ($client !== '' && $project !== '') return $client . ' — ' . $project;
    if ($project !== '') return $project;
    if ($legacy !== '') return $legacy;
    return '—';
}

function entry_category_label(array $row): string {
    $category = trim((string)($row['category_name'] ?? ''));
    return $category !== '' ? $category : '—';
}

function buildTimeRecordsQuery($filters = []) {
    $sql = "SELECT
                tr.*,
                p.name AS project_name,
                cl.name AS client_name,
                wc.name AS category_name,
                j.name AS legacy_job_name
            FROM time_records tr
            LEFT JOIN projects p ON p.id = tr.project_id
            LEFT JOIN clients cl ON cl.id = p.client_id
            LEFT JOIN work_categories wc ON wc.id = tr.category_id
            LEFT JOIN jobs j ON j.id = tr.job_id
            WHERE tr.user_id = :user_id";

    $params = [':user_id' => $filters['user_id'] ?? user_id()];

    if (!empty($filters['project_name'])) {
        $sql .= " AND p.name LIKE :project_name";
        $params[':project_name'] = "%{$filters['project_name']}%";
    }

    if (!empty($filters['client_name'])) {
        $sql .= " AND cl.name LIKE :client_name";
        $params[':client_name'] = "%{$filters['client_name']}%";
    }

    if (!empty($filters['category_name'])) {
        $sql .= " AND wc.name LIKE :category_name";
        $params[':category_name'] = "%{$filters['category_name']}%";
    }

    $tz = user_timezone_object();
    $utc = new DateTimeZone('UTC');
    foreach (['start_date', 'end_date'] as $key) {
        if (empty($filters[$key])) {
            continue;
        }
        $value = $filters[$key];
        $day = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz) : false;
        if (!$day || $day->format('Y-m-d') !== $value) {
            $sql .= ' AND 1 = 0';
            break;
        }

        if ($key === 'start_date') {
            $sql .= ' AND tr.start_time >= :start';
            $params[':start'] = $day->setTimezone($utc)->format('Y-m-d H:i:s');
        } else {
            $sql .= ' AND tr.start_time < :end';
            $params[':end'] = $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        }
    }

    if (isset($filters['visible_ids'])) {
        $placeholders = [];
        foreach ($filters['visible_ids'] as $index => $id) {
            $placeholder = ':visible_id_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $id;
        }
        $sql .= $placeholders ? ' AND tr.id IN (' . implode(', ', $placeholders) . ')' : ' AND 1 = 0';
    }

    if (isset($filters['limit']) && isset($filters['offset'])) {
        $sql .= " ORDER BY tr.start_time DESC, tr.id DESC LIMIT :limit OFFSET :offset";
        $params[':limit'] = (int)$filters['limit'];
        $params[':offset'] = (int)$filters['offset'];
    } else {
        $sql .= " ORDER BY tr.start_time DESC, tr.id DESC";
    }

    return [$sql, $params];
}

function executeQuery($sql, $params) {
    global $pdo;
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        if (in_array($key, [':limit', ':offset'], true)) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        } else {
            $stmt->bindValue($key, $value);
        }
    }
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sanitizeFilename(string $s): string {
    return preg_replace('/[^A-Za-z0-9_\-]/', '_', $s);
}


function clear_auth_session(): void {
    $_SESSION = [];
    refresh_session_security();
}

function is_admin_user(): bool {
    return (int)($_SESSION['user']['id'] ?? 0) === 1;
}

function require_admin(): void {
    require_login();
    if (!is_admin_user()) {
        $_SERVER['HOURWISE_ROUTE_NAME'] = 'error_403';
        $_SERVER['HOURWISE_ROUTE_PATH'] = '/403';
        $_SERVER['HOURWISE_ROUTE_PARAMS'] = [];
        require public_root_path('inc/views/errors/status.php');
        exit;
    }
}

function write_php_array_file(string $path, array $data): void {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        throw new RuntimeException('Could not create target directory.');
    }

    $php = "<?php\nreturn " . var_export($data, true) . ";\n";
    if (file_put_contents($path, $php, LOCK_EX) === false) {
        throw new RuntimeException('Could not write file: ' . basename($path));
    }

    @chmod($path, 0600);
}

function table_exists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function app_setup_required(PDO $pdo): bool {
    if (!table_exists($pdo, 'users')) {
        return true;
    }
    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    return $count === 0;
}

function tt_mail_config(): array {
    static $mailConfig = null;
    if ($mailConfig !== null) {
        return $mailConfig;
    }

    $cfg = require public_root_path('inc/core/config.php');
    $mailConfig = $cfg['mail'] ?? [];

    $mailConfig['host'] = (string)($mailConfig['host'] ?? '');
    $mailConfig['username'] = (string)($mailConfig['username'] ?? '');
    $mailConfig['password'] = (string)($mailConfig['password'] ?? '');
    $mailConfig['port'] = (int)($mailConfig['port'] ?? 465);
    $mailConfig['from_email'] = (string)($mailConfig['from_email'] ?? '');
    $mailConfig['from_name'] = (string)($mailConfig['from_name'] ?? 'Hourwise');
    $mailConfig['encryption'] = strtolower((string)($mailConfig['encryption'] ?? 'ssl'));
    $mailConfig['phpmailer_path'] = rtrim((string)($mailConfig['phpmailer_path'] ?? ''), '/');

    return $mailConfig;
}

function tt_require_phpmailer(): void {
    static $loaded = false;
    if ($loaded) {
        return;
    }

    $mailConfig = tt_mail_config();
    $basePath = rtrim((string)($mailConfig['phpmailer_path'] ?? ''), '/');
    if ($basePath === '') {
        throw new RuntimeException('PHPMailer path is not configured.');
    }

    $required = [
        $basePath . '/src/PHPMailer.php',
        $basePath . '/src/SMTP.php',
        $basePath . '/src/Exception.php',
    ];

    foreach ($required as $file) {
        if (!is_file($file)) {
            throw new RuntimeException('Missing PHPMailer file: ' . $file);
        }
        require_once $file;
    }

    $loaded = true;
}


function validate_password_strength(string $password): ?string {
    if (strlen($password) < 12) {
        return 'Password must be at least 12 characters long.';
    }

    if (!preg_match('/[A-Z]/', $password)) {
        return 'Password must include at least one uppercase letter.';
    }

    if (!preg_match('/[a-z]/', $password)) {
        return 'Password must include at least one lowercase letter.';
    }

    if (!preg_match('/[0-9]/', $password)) {
        return 'Password must include at least one number.';
    }

    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        return 'Password must include at least one special character.';
    }

    return null;
}

function password_reset_expires_minutes(): int {
    $cfg = require public_root_path('inc/core/config.php');
    $minutes = (int)($cfg['auth']['password_reset_expires_minutes'] ?? 60);
    return $minutes > 0 ? $minutes : 60;
}

function email_verification_expires_minutes(): int {
    $cfg = require public_root_path('inc/core/config.php');
    $minutes = (int)($cfg['auth']['email_verification_expires_minutes'] ?? 1440);
    return $minutes > 0 ? $minutes : 1440;
}

function invalidate_password_reset_tokens(PDO $pdo, int $userId): void {
    if ($userId <= 0) {
        return;
    }

    $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
}

function issue_email_verification_token(PDO $pdo, int $userId): string {
    if ($userId <= 0) {
        throw new InvalidArgumentException('Invalid user id.');
    }

    $rawToken = token64();
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = (new DateTime('now', new DateTimeZone('UTC')))
        ->modify('+' . email_verification_expires_minutes() . ' minutes')
        ->format('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM email_verification_tokens WHERE user_id = ?')->execute([$userId]);
        $insert = $pdo->prepare('INSERT INTO email_verification_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)');
        $insert->execute([$userId, $tokenHash, $expiresAt]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return $rawToken;
}

function send_account_verification_email(string $toEmail, string $displayName, string $verificationUrl): void {
    tt_require_phpmailer();

    $mailConfig = tt_mail_config();
    if (($mailConfig['host'] ?? '') === '' || ($mailConfig['username'] ?? '') === '' || ($mailConfig['from_email'] ?? '') === '') {
        throw new RuntimeException('Mail settings are incomplete.');
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = (string)$mailConfig['host'];
    $mail->SMTPAuth = true;
    $mail->Username = (string)$mailConfig['username'];
    $mail->Password = (string)($mailConfig['password'] ?? '');

    if (($mailConfig['encryption'] ?? 'ssl') === 'tls') {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    }

    $mail->Port = (int)($mailConfig['port'] ?? 465);
    $mail->CharSet = 'UTF-8';
    $mail->setFrom((string)$mailConfig['from_email'], (string)($mailConfig['from_name'] ?? 'Hourwise'));
    $mail->addAddress($toEmail, trim($displayName) !== '' ? $displayName : $toEmail);
    $mail->isHTML(true);
    $mail->Subject = 'Verify your Hourwise email';

    $safeUrl = h($verificationUrl);
    $safeName = h(trim($displayName) !== '' ? $displayName : 'there');
    $expiresHours = max(1, (int)ceil(email_verification_expires_minutes() / 60));

    $mail->Body = "
        <html>
          <body style=\"font-family: Arial, Helvetica, sans-serif; background-color: #f8f9fa; padding: 20px; color: #212529;\">
            <div style=\"max-width: 600px; margin: 0 auto; background: #ffffff; padding: 32px; border-radius: 10px; border: 1px solid #e9ecef;\">
              <h2 style=\"margin-top: 0;\">Verify your email</h2>
              <p>Hello {$safeName},</p>
              <p>Thanks for creating a Hourwise account. Verify your email address to finish setting up your account.</p>
              <p style=\"margin: 28px 0;\">
                <a href=\"{$safeUrl}\" style=\"display: inline-block; background: #0d6efd; color: #ffffff; text-decoration: none; padding: 12px 18px; border-radius: 6px;\">Verify Email</a>
              </p>
              <p>This link will expire in {$expiresHours} hours.</p>
              <p>If you did not create this account, you can safely ignore this email.</p>
              <hr style=\"border: 0; border-top: 1px solid #e9ecef; margin: 24px 0;\">
              <p style=\"font-size: 12px; color: #6c757d; word-break: break-all;\">If the button does not work, copy and paste this URL into your browser:<br>{$safeUrl}</p>
            </div>
          </body>
        </html>
    ";

    $mail->AltBody = "Verify your Hourwise email\n\n" .
        "Use the link below to verify your email address:\n{$verificationUrl}\n\n" .
        "This link expires in {$expiresHours} hours. If you did not create this account, you can ignore this email.";

    $mail->send();
}

function send_account_verification_for_user(PDO $pdo, int $userId): void {
    $stmt = $pdo->prepare('SELECT id, email, pending_email, display_name, email_verified_at FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return;
    }

    $targetEmail = trim((string)($user['pending_email'] ?? ''));
    if ($targetEmail === '' && !empty($user['email_verified_at'])) {
        return;
    }
    if ($targetEmail === '') {
        $targetEmail = (string)($user['email'] ?? '');
    }

    $rawToken = issue_email_verification_token($pdo, $userId);
    $verificationUrl = base_url(route_url('verify_email', ['token' => $rawToken]));
    send_account_verification_email($targetEmail, (string)($user['display_name'] ?? ''), $verificationUrl);
}

function verify_account_email(PDO $pdo, string $rawToken): bool {
    $rawToken = trim($rawToken);
    if ($rawToken === '' || !preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
        return false;
    }

    $tokenHash = hash('sha256', $rawToken);
    $stmt = $pdo->prepare(
        'SELECT evt.id, evt.user_id, evt.expires_at, evt.used_at, u.email_verified_at, u.pending_email
         FROM email_verification_tokens evt
         INNER JOIN users u ON u.id = evt.user_id
         WHERE evt.token_hash = ?
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !empty($row['used_at'])) {
        return false;
    }
    $pendingEmail = trim((string)($row['pending_email'] ?? ''));
    if ($pendingEmail === '' && !empty($row['email_verified_at'])) {
        return true;
    }

    $nowUtc = new DateTime('now', new DateTimeZone('UTC'));
    $expiresUtc = new DateTime($row['expires_at'], new DateTimeZone('UTC'));
    if ($expiresUtc < $nowUtc) {
        return false;
    }

    $pdo->beginTransaction();
    try {
        if ($pendingEmail !== '') {
            $pdo->prepare('
                UPDATE users
                SET email = ?,
                    pending_email = NULL,
                    email_verified_at = CURRENT_TIMESTAMP(),
                    updated_at = CURRENT_TIMESTAMP()
                WHERE id = ?
            ')->execute([$pendingEmail, (int)$row['user_id']]);
        } else {
            $pdo->prepare('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP(), updated_at = CURRENT_TIMESTAMP() WHERE id = ?')
                ->execute([(int)$row['user_id']]);
        }
        $pdo->prepare('UPDATE email_verification_tokens SET used_at = CURRENT_TIMESTAMP() WHERE id = ?')
            ->execute([(int)$row['id']]);
        $pdo->prepare('DELETE FROM email_verification_tokens WHERE user_id = ? AND id <> ?')
            ->execute([(int)$row['user_id'], (int)$row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    audit_log('email_verified', ['verified_user_id' => (int)$row['user_id']]);
    return true;
}

function issue_password_reset_token(PDO $pdo, string $email): void {
    $email = trim(strtolower($email));
    if ($email === '') {
        return;
    }

    $stmt = $pdo->prepare('SELECT id, email, display_name FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return;
    }

    $rawToken = token64();
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = (new DateTime('now', new DateTimeZone('UTC')))
        ->modify('+' . password_reset_expires_minutes() . ' minutes')
        ->format('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        invalidate_password_reset_tokens($pdo, (int)$user['id']);
        $insert = $pdo->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)');
        $insert->execute([(int)$user['id'], $tokenHash, $expiresAt]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $resetUrl = base_url(route_url('reset_password', ['token' => $rawToken]));
    send_password_reset_email((string)$user['email'], (string)($user['display_name'] ?? ''), $resetUrl);
}

function get_password_reset_record(PDO $pdo, string $rawToken): ?array {
    $rawToken = trim($rawToken);
    if ($rawToken === '' || !preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
        return null;
    }

    $tokenHash = hash('sha256', $rawToken);
    $stmt = $pdo->prepare(
        'SELECT prt.id, prt.user_id, prt.expires_at, prt.used_at, u.email, u.display_name
         FROM password_reset_tokens prt
         INNER JOIN users u ON u.id = prt.user_id
         WHERE prt.token_hash = ?
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    if (!empty($row['used_at'])) {
        return null;
    }

    $nowUtc = new DateTime('now', new DateTimeZone('UTC'));
    $expiresUtc = new DateTime($row['expires_at'], new DateTimeZone('UTC'));
    if ($expiresUtc < $nowUtc) {
        return null;
    }

    return $row;
}

function reset_user_password(PDO $pdo, string $rawToken, string $newPassword): bool {
    $record = get_password_reset_record($pdo, $rawToken);
    if (!$record) {
        return false;
    }

    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP() WHERE id = ?')
            ->execute([$passwordHash, (int)$record['user_id']]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP() WHERE id = ?')
            ->execute([(int)$record['id']]);
        $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ? AND id <> ?')
            ->execute([(int)$record['user_id'], (int)$record['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return true;
}

function send_password_reset_email(string $toEmail, string $displayName, string $resetUrl): void {
    tt_require_phpmailer();

    $mailConfig = tt_mail_config();
    if (($mailConfig['host'] ?? '') === '' || ($mailConfig['username'] ?? '') === '' || ($mailConfig['from_email'] ?? '') === '') {
        throw new RuntimeException('Mail settings are incomplete.');
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = (string)$mailConfig['host'];
    $mail->SMTPAuth = true;
    $mail->Username = (string)$mailConfig['username'];
    $mail->Password = (string)($mailConfig['password'] ?? '');

    if (($mailConfig['encryption'] ?? 'ssl') === 'tls') {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    }

    $mail->Port = (int)($mailConfig['port'] ?? 465);
    $mail->CharSet = 'UTF-8';
    $mail->setFrom((string)$mailConfig['from_email'], (string)($mailConfig['from_name'] ?? 'Hourwise'));
    $mail->addAddress($toEmail, trim($displayName) !== '' ? $displayName : $toEmail);
    $mail->isHTML(true);
    $mail->Subject = 'Reset your Hourwise password';

    $safeUrl = h($resetUrl);
    $safeName = h(trim($displayName) !== '' ? $displayName : 'there');
    $expires = password_reset_expires_minutes();

    $mail->Body = "
        <html>
          <body style=\"font-family: Arial, Helvetica, sans-serif; background-color: #f8f9fa; padding: 20px; color: #212529;\">
            <div style=\"max-width: 600px; margin: 0 auto; background: #ffffff; padding: 32px; border-radius: 10px; border: 1px solid #e9ecef;\">
              <h2 style=\"margin-top: 0;\">Reset your password</h2>
              <p>Hello {$safeName},</p>
              <p>We received a request to reset the password for your Hourwise account.</p>
              <p style=\"margin: 28px 0;\">
                <a href=\"{$safeUrl}\" style=\"display: inline-block; background: #0d6efd; color: #ffffff; text-decoration: none; padding: 12px 18px; border-radius: 6px;\">Reset Password</a>
              </p>
              <p>This link will expire in {$expires} minutes.</p>
              <p>If you did not request a password reset, you can safely ignore this email.</p>
              <hr style=\"border: 0; border-top: 1px solid #e9ecef; margin: 24px 0;\">
              <p style=\"font-size: 12px; color: #6c757d; word-break: break-all;\">If the button does not work, copy and paste this URL into your browser:<br>{$safeUrl}</p>
            </div>
          </body>
        </html>
    ";

    $mail->AltBody = "Reset your Hourwise password\n\n" .
        "Use the link below to reset your password:\n{$resetUrl}\n\n" .
        "This link expires in {$expires} minutes. If you did not request this, you can ignore this email.";

    $mail->send();
}

function create_default_user_workspace(PDO $pdo, int $userId): void {
    if ($userId <= 0) {
        throw new InvalidArgumentException('Invalid user id.');
    }

    $defaultClientName = 'Sample Client';
    $defaultProjectName = 'Website Refresh';
    $defaultCategories = [
        'Planning',
        'Design',
        'Development',
        'Meetings',
        'Admin',
    ];

    $clientStmt = $pdo->prepare('INSERT INTO clients (user_id, name, is_active) VALUES (?, ?, 1)');
    $clientStmt->execute([$userId, $defaultClientName]);
    $clientId = (int)$pdo->lastInsertId();

    $projectStmt = $pdo->prepare('INSERT INTO projects (user_id, client_id, name, is_active) VALUES (?, ?, ?, 1)');
    $projectStmt->execute([$userId, $clientId, $defaultProjectName]);

    $categoryStmt = $pdo->prepare('INSERT INTO work_categories (user_id, name, is_active) VALUES (?, ?, 1)');
    foreach ($defaultCategories as $categoryName) {
        $categoryStmt->execute([$userId, $categoryName]);
    }
}

function delete_user_account(PDO $pdo, int $userId): void {
    if ($userId <= 0) {
        throw new InvalidArgumentException('Invalid user id.');
    }

    $stmt = $pdo->prepare('SELECT avatar_path FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('User not found.');
    }
    $avatarPath = trim((string)($row['avatar_path'] ?? ''));

    $tableHasUserId = static function (string $table) use ($pdo): bool {
        $sql = 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?';
        $check = $pdo->prepare($sql);
        $check->execute([$table, 'user_id']);
        return (int)$check->fetchColumn() > 0;
    };

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM time_records WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM projects WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM clients WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM work_categories WHERE user_id = ?')->execute([$userId]);

        foreach (['jobs', 'report_links'] as $optionalTable) {
            if ($tableHasUserId($optionalTable)) {
                $pdo->prepare("DELETE FROM {$optionalTable} WHERE user_id = ?")->execute([$userId]);
            }
        }

        $pdo->prepare('DELETE FROM users WHERE id = ? LIMIT 1')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($avatarPath !== '') {
        $avatarFullPath = avatar_file_path($avatarPath);
        if ($avatarFullPath !== null && is_file($avatarFullPath)) {
            @unlink($avatarFullPath);
        }
    }
}
