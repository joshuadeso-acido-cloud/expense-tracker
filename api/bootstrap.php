<?php
declare(strict_types=1);

// ---------- Error handling: never expose internals ----------
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../error.log');
error_reporting(E_ALL);

class HttpException extends RuntimeException
{
    public array $errors;
    public function __construct(int $status, string $message, array $errors = [])
    {
        parent::__construct($message, $status);
        $this->errors = $errors;
    }
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof HttpException) {
        $body = ['ok' => false, 'error' => $e->getMessage()];
        if ($e->errors) $body['fields'] = $e->errors;
        if (!headers_sent()) json_out($body, $e->getCode());
        return;
    }
    error_log(sprintf('[%s] %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    if (!headers_sent()) {
        json_out(['ok' => false, 'error' => 'An unexpected server error occurred. Please try again later.'], 500);
    }
});

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("[FATAL] {$err['message']} in {$err['file']}:{$err['line']}");
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'An unexpected server error occurred.']);
        }
    }
});

// ---------- Headers ----------
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

const SESSION_IDLE_TIMEOUT = 1800; // 30 min
const MAX_LOGIN_ATTEMPTS   = 5;
const LOGIN_LOCK_SECONDS   = 300;

// ---------- PDO ----------
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $name = getenv('DB_NAME') ?: 'expense_tracker';
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') ?: '';
        try {
            $pdo = new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            error_log('DB connection failed: ' . $e->getMessage());
            throw new HttpException(503, 'Service temporarily unavailable.');
        }
    }
    return $pdo;
}

// ---------- Session ----------
function start_secure_session(): void
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('EXPSESS');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $https,
        'httponly' => true, 'samesite' => 'Strict',
    ]);
    session_start();

    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > SESSION_IDLE_TIMEOUT) {
        destroy_session();
        session_start();
    }
    $_SESSION['last_activity'] = time();

    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function destroy_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

start_secure_session();

function require_auth(): int
{
    if (empty($_SESSION['user_id'])) throw new HttpException(401, 'Authentication required.');
    return (int) $_SESSION['user_id'];
}

function require_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        throw new HttpException(403, 'Invalid or missing security token. Reload the page and try again.');
    }
}

// ---------- Request helpers ----------
function method(): string { return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'); }

function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    if (strlen($raw) > 20000) throw new HttpException(413, 'Request body too large.');
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new HttpException(400, 'Malformed JSON body.');
    return $data;
}

function guard(array $allowed): string
{
    $m = method();
    if (!in_array($m, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        throw new HttpException(405, 'Method not allowed.');
    }
    if ($m !== 'GET') require_csrf();
    return $m;
}

// ---------- Validation / sanitization ----------
function clean_text(mixed $v): string
{
    if (!is_string($v)) return '';
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
    $v = preg_replace('/\s+/u', ' ', $v) ?? '';
    return trim($v);
}

function v_int(mixed $v): ?int
{
    if (is_int($v)) return $v > 0 ? $v : null;
    if (is_string($v) && ctype_digit($v) && (int) $v > 0) return (int) $v;
    return null;
}

function v_amount(mixed $v): ?string
{
    if (is_int($v) || is_float($v)) $v = (string) $v;
    if (!is_string($v) || !preg_match('/^\d{1,8}(\.\d{1,2})?$/', trim($v))) return null;
    $n = (float) $v;
    return $n > 0 ? number_format($n, 2, '.', '') : null;
}

function v_date(mixed $v): ?string
{
    if (!is_string($v)) return null;
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}

function v_month(mixed $v): ?string
{
    return (is_string($v) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v)) ? $v : null;
}

function fail_validation(array $errors): never
{
    throw new HttpException(422, 'Validation failed.', $errors);
}

function owned_category(int $userId, int $categoryId): bool
{
    $s = db()->prepare('SELECT 1 FROM categories WHERE id = ? AND user_id = ?');
    $s->execute([$categoryId, $userId]);
    return (bool) $s->fetchColumn();
}