<?php
declare(strict_types=1);

/**
 * Shared helpers for the versioned JSON API used by the native Android client.
 *
 * The API is stateless. It never starts a PHP session and authenticates every
 * protected request with an opaque bearer token. Only the SHA-256 hash of the
 * token is stored in api_tokens, so a database leak cannot reveal live tokens.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database_connection.php';

const EZONI_API_VERSION = 'v1';
const EZONI_API_TOKEN_PREFIX = 'ez1_';
const EZONI_API_TOKEN_LIFETIME = 7776000; // 90 days
const EZONI_API_MAX_BODY_BYTES = 1048576; // 1 MB

/** Configure the JSON API runtime: no sessions, no leaked warnings, no caching. */
function ezoni_api_boot(): void
{
    date_default_timezone_set('Africa/Nairobi');
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);

    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
    }

    // A fatal error must still produce JSON instead of a blank 500 page.
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        error_log('EZONI API fatal: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        if (empty($GLOBALS['ezoni_api_response_sent'])) {
            echo json_encode([
                'ok' => false,
                'error' => [
                    'code' => 'server_error',
                    'message' => 'An unexpected server error occurred.',
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
    });
}

/** Emit a JSON response and stop. */
function ezoni_api_send(int $status, array $payload): void
{
    ezoni_api_idempotency_finish($status, $payload);
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $GLOBALS['ezoni_api_response_sent'] = true;
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
}

/** Successful response envelope: {"ok":true,"data":...}. */
function ezoni_api_ok($data = null, int $status = 200): void
{
    ezoni_api_send($status, ['ok' => true, 'data' => $data]);
}

/** Error response envelope: {"ok":false,"error":{...}}. */
function ezoni_api_error(int $status, string $code, string $message, ?array $fields = null): void
{
    $error = ['code' => $code, 'message' => $message];
    if ($fields !== null && $fields !== []) {
        $error['fields'] = $fields;
    }
    ezoni_api_send($status, ['ok' => false, 'error' => $error]);
    exit;
}

/** 204 response with no body. */
function ezoni_api_no_content(): void
{
    ezoni_api_idempotency_finish(204, null);
    http_response_code(204);
    $GLOBALS['ezoni_api_response_sent'] = true;
    exit;
}

/** Enforce an HTTP method and advertise the allowed methods. */
function ezoni_api_require_method(string $method, array $allowed): void
{
    $allowed = array_values(array_map('strtoupper', $allowed));
    if (!in_array(strtoupper($method), $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        ezoni_api_error(405, 'method_not_allowed', 'Use ' . implode(' or ', $allowed) . ' for this endpoint.');
    }
}

/** Decode a JSON or form-encoded request body once. */
function ezoni_api_body(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }

    $raw = file_get_contents('php://input');
    if ($raw === false) {
        $raw = '';
    }
    if (strlen($raw) > EZONI_API_MAX_BODY_BYTES) {
        ezoni_api_error(413, 'payload_too_large', 'The request body must be smaller than 1 MB.');
    }
    if (trim($raw) === '') {
        $body = $_POST;
        return $body;
    }

    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $firstCharacter = substr(ltrim($raw), 0, 1);
    $looksJson = str_contains($contentType, 'json') || $firstCharacter === '{' || $firstCharacter === '[';
    if ($looksJson) {
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            ezoni_api_error(400, 'invalid_json', 'The request body must be a JSON object.');
        }
        $body = $decoded;
        return $body;
    }

    $body = $_POST;
    return $body;
}

/** Length in characters, matching PostgreSQL char_length checks. */
function ezoni_api_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

/** Report a single field validation error. */
function ezoni_api_field_error(string $key, string $message): void
{
    ezoni_api_error(422, 'validation_failed', $message, [$key => $message]);
}

/** Read a trimmed string field. */
function ezoni_api_string(array $body, string $key, ?string $default = null): ?string
{
    if (!array_key_exists($key, $body) || $body[$key] === null) {
        return $default;
    }
    if (!is_scalar($body[$key])) {
        ezoni_api_field_error($key, 'The value for "' . $key . '" must be text.');
    }
    return trim((string) $body[$key]);
}

/** Read a string field without trimming (used for passwords). */
function ezoni_api_raw_string(array $body, string $key, ?string $default = null): ?string
{
    if (!array_key_exists($key, $body) || $body[$key] === null) {
        return $default;
    }
    if (!is_scalar($body[$key])) {
        ezoni_api_field_error($key, 'The value for "' . $key . '" must be text.');
    }
    return (string) $body[$key];
}

/** Require a non-empty string field with a maximum length. */
function ezoni_api_require_text(array $body, string $key, int $max, string $label): string
{
    $value = ezoni_api_string($body, $key);
    if ($value === null || $value === '') {
        ezoni_api_field_error($key, $label . ' is required.');
    }
    if (ezoni_api_length($value) > $max) {
        ezoni_api_field_error($key, $label . ' must be at most ' . $max . ' characters.');
    }
    return $value;
}

/** Optional string field with a maximum length; empty values become the default. */
function ezoni_api_optional_text(array $body, string $key, int $max, string $default = ''): string
{
    $value = ezoni_api_string($body, $key);
    if ($value === null || $value === '') {
        return $default;
    }
    if (ezoni_api_length($value) > $max) {
        ezoni_api_field_error($key, ucfirst(str_replace('_', ' ', $key)) . ' must be at most ' . $max . ' characters.');
    }
    return $value;
}

/** Format a number for an error message. */
function ezoni_api_number_label(float $value): string
{
    $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    return $text === '' || $text === '-' ? '0' : $text;
}

/** Read a numeric field, enforcing range and required/default behaviour. */
function ezoni_api_number(array $body, string $key, string $label, ?float $default = null, float $min = -INF, float $max = INF): float
{
    $raw = $body[$key] ?? null;
    if ($raw === null || $raw === '') {
        if ($default === null) {
            ezoni_api_field_error($key, $label . ' is required.');
        }
        return $default;
    }
    if (is_bool($raw) || !is_numeric($raw)) {
        ezoni_api_field_error($key, $label . ' must be a number.');
    }
    $value = (float) $raw;
    if (!is_finite($value)) {
        ezoni_api_field_error($key, $label . ' must be a number.');
    }
    if ($value < $min) {
        ezoni_api_field_error($key, $label . ' must be at least ' . ezoni_api_number_label($min) . '.');
    }
    if ($value > $max) {
        ezoni_api_field_error($key, $label . ' must be at most ' . ezoni_api_number_label($max) . '.');
    }
    return $value;
}

/** Read a whole-number field. */
function ezoni_api_integer(array $body, string $key, string $label, ?int $default = null, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
{
    $value = ezoni_api_number(
        $body,
        $key,
        $label,
        $default === null ? null : (float) $default,
        (float) $min,
        (float) $max
    );
    if (floor($value) !== $value) {
        ezoni_api_field_error($key, $label . ' must be a whole number.');
    }
    return (int) $value;
}

/** Read an optional whole-number field; missing/empty values become null. */
function ezoni_api_optional_integer(array $body, string $key, string $label, int $min = 1): ?int
{
    $raw = $body[$key] ?? null;
    if ($raw === null || $raw === '') {
        return null;
    }
    return ezoni_api_integer($body, $key, $label, null, $min);
}

/** Read an optional YYYY-MM-DD field. */
function ezoni_api_date(array $body, string $key, string $label, ?string $default = null): ?string
{
    $raw = $body[$key] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    if (!is_string($raw) || !ezoni_valid_date($raw)) {
        ezoni_api_field_error($key, $label . ' must use YYYY-MM-DD.');
    }
    return $raw;
}

/** Read a query-string text value. */
function ezoni_api_query_text(string $key, string $default = ''): string
{
    $raw = $_GET[$key] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    if (!is_scalar($raw)) {
        ezoni_api_field_error($key, ucfirst($key) . ' must be text.');
    }
    return trim((string) $raw);
}

/** Read a query-string date value. */
function ezoni_api_query_date(string $key, ?string $default = null): ?string
{
    $raw = $_GET[$key] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    if (!is_string($raw) || !ezoni_valid_date($raw)) {
        ezoni_api_field_error($key, ucfirst($key) . ' must use YYYY-MM-DD.');
    }
    return $raw;
}

/** Read a query-string flag such as ?low=1. */
function ezoni_api_query_flag(string $key): bool
{
    $raw = $_GET[$key] ?? null;
    if ($raw === null || $raw === '') {
        return false;
    }
    return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
}

/** Pagination limit from ?limit=. */
function ezoni_api_limit(int $default = 100, int $max = 500): int
{
    $raw = $_GET['limit'] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    if (!is_numeric($raw)) {
        ezoni_api_field_error('limit', 'Limit must be a number.');
    }
    $limit = (int) $raw;
    if ($limit < 1) {
        $limit = 1;
    }
    return min($limit, $max);
}

/** Pagination offset from ?offset=. */
function ezoni_api_offset(): int
{
    $raw = $_GET['offset'] ?? null;
    if ($raw === null || $raw === '') {
        return 0;
    }
    if (!is_numeric($raw)) {
        ezoni_api_field_error('offset', 'Offset must be a number.');
    }
    return max(0, (int) $raw);
}

/** Current farm timestamp as a database-comparable string. */
function ezoni_api_now(): string
{
    return date('Y-m-d H:i:s');
}

/** Convert a stored Nairobi timestamp to ISO 8601 with an explicit offset. */
function ezoni_api_datetime(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return $value;
    }
    return date('c', $timestamp);
}

/** Public user shape; never includes the password hash. */
function ezoni_api_user(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
        'email' => (string) $row['email'],
        'role' => (string) $row['role'],
        'status' => (string) $row['status'],
        'created_at' => ezoni_api_datetime(isset($row['created_at']) ? (string) $row['created_at'] : null),
    ];
}

/** Extract a bearer token from the Authorization header. */
function ezoni_api_bearer_token(): ?string
{
    $header = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
            $header = $_SERVER[$key];
            break;
        }
    }
    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }
    }
    if (preg_match('/^\s*Bearer\s+([A-Za-z0-9._~+\/=-]{20,200})\s*$/i', $header, $matches) !== 1) {
        return null;
    }
    return $matches[1];
}

/**
 * Authenticate the request. Returns ['token_id' => int, 'user' => array].
 * Also refreshes last_used_at so the Android client can show active devices.
 */
function ezoni_api_require_auth(PDO $pdo): array
{
    $token = ezoni_api_bearer_token();
    if ($token === null) {
        ezoni_api_error(401, 'unauthenticated', 'Sign in to continue.');
    }

    $stmt = $pdo->prepare(
        'SELECT t.id AS token_id, t.last_used_at, u.id, u.username, u.email, u.role, u.status, u.created_at '
        . 'FROM api_tokens t JOIN users u ON u.id = t.user_id '
        . 'WHERE t.token_hash = ? AND t.revoked_at IS NULL AND t.expires_at > ?'
    );
    $stmt->execute([hash('sha256', $token), ezoni_api_now()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        ezoni_api_error(401, 'invalid_token', 'Your session has expired. Sign in again.');
    }
    if (($row['status'] ?? '') !== 'active') {
        ezoni_api_error(403, 'account_inactive', 'This account is not active. Contact the administrator.');
    }

    // Avoid a database write on every read; five-minute resolution is plenty
    // for showing which devices are active.
    $lastUsed = $row['last_used_at'] ?? null;
    if ($lastUsed === null || strtotime((string) $lastUsed) < time() - 300) {
        try {
            $pdo->prepare('UPDATE api_tokens SET last_used_at = ? WHERE id = ?')
                ->execute([ezoni_api_now(), (int) $row['token_id']]);
        } catch (Throwable $error) {
            error_log('EZONI API token touch failed: ' . $error->getMessage());
        }
    }

    return ['token_id' => (int) $row['token_id'], 'user' => ezoni_api_user($row)];
}

/** Require the authenticated user to be an administrator. */
function ezoni_api_require_admin(array $auth): void
{
    if (($auth['user']['role'] ?? '') !== 'admin') {
        ezoni_api_error(403, 'forbidden', 'Administrator access is required.');
    }
}

/** True when a PDO error is a unique-constraint violation on either engine. */
function ezoni_api_is_unique_violation(Throwable $error): bool
{
    if (!$error instanceof PDOException) {
        return false;
    }
    $state = (string) $error->getCode();
    return $state === '23505' || $state === '23000'
        || str_contains(strtolower($error->getMessage()), 'duplicate');
}

/** Log a database failure without leaking SQL details to the client. */
function ezoni_api_db_error(Throwable $error, string $context): void
{
    error_log('EZONI API database error (' . $context . '): ' . $error->getMessage());
    ezoni_api_error(500, 'database_error', 'The record could not be saved. Please try again.');
}

/** Roll back if a transaction is still open. */
function ezoni_api_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

/**
 * Begin an idempotent mutation when the client sends an Idempotency-Key.
 * The key is scoped to the signed-in user and the request body, so a retried
 * offline mutation can never be applied twice.
 */
function ezoni_api_idempotency_start(PDO $pdo, array $auth, string $method, string $route, array $body): void
{
    $GLOBALS['ezoni_api_idempotency'] = null;
    if (!in_array(strtoupper($method), ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
        return;
    }
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if ($key === '') {
        return;
    }
    if (preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $key) !== 1) {
        ezoni_api_error(422, 'validation_failed', 'Idempotency-Key must be 8-100 URL-safe characters.', [
            'idempotency_key' => 'Idempotency-Key must be 8-100 URL-safe characters.',
        ]);
    }

    $userId = (int) $auth['user']['id'];
    $hash = hash('sha256', strtoupper($method) . ' ' . $route . ' ' . json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $now = ezoni_api_now();
    $stale = date('Y-m-d H:i:s', time() - 600);

    try {
        $pdo->prepare('DELETE FROM api_idempotency WHERE created_at < ?')->execute([date('Y-m-d H:i:s', time() - 604800)]);
        $find = $pdo->prepare('SELECT id, request_hash, response_status, response_body, created_at FROM api_idempotency WHERE user_id = ? AND idempotency_key = ?');
        $find->execute([$userId, $key]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);

        if ($existing !== false) {
            if (!hash_equals((string) $existing['request_hash'], $hash)) {
                ezoni_api_error(409, 'idempotency_conflict', 'That Idempotency-Key was already used for a different request.');
            }
            if ($existing['response_status'] === null) {
                if ((string) $existing['created_at'] > $stale) {
                    ezoni_api_error(409, 'idempotency_in_progress', 'That request is already being processed. Try again shortly.');
                }
                $pdo->prepare('DELETE FROM api_idempotency WHERE id = ?')->execute([(int) $existing['id']]);
            } else {
                $status = (int) $existing['response_status'];
                $payload = $existing['response_body'] === null ? null : json_decode((string) $existing['response_body'], true);
                if ($status === 204) {
                    ezoni_api_no_content();
                }
                if (is_array($payload)) {
                    ezoni_api_send($status, $payload);
                    exit;
                }
                $pdo->prepare('DELETE FROM api_idempotency WHERE id = ?')->execute([(int) $existing['id']]);
            }
        }

        $pdo->prepare('INSERT INTO api_idempotency (user_id, idempotency_key, request_hash, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $key, $hash, $now]);
    } catch (Throwable $error) {
        error_log('EZONI API idempotency setup failed: ' . $error->getMessage());
        return;
    }

    $GLOBALS['ezoni_api_idempotency'] = [
        'pdo' => $pdo,
        'user_id' => $userId,
        'key' => $key,
    ];
}

/** Persist the final response for a retried mutation, or release a failed reservation. */
function ezoni_api_idempotency_finish(int $status, ?array $payload): void
{
    $state = $GLOBALS['ezoni_api_idempotency'] ?? null;
    if (!is_array($state)) {
        return;
    }
    $GLOBALS['ezoni_api_idempotency'] = null;

    try {
        $pdo = $state['pdo'];
        if (($status >= 200 && $status < 300) || in_array($status, [409, 422], true)) {
            $pdo->prepare('UPDATE api_idempotency SET response_status = ?, response_body = ?, completed_at = ? WHERE user_id = ? AND idempotency_key = ?')
                ->execute([
                    $status,
                    $payload === null ? null : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                    ezoni_api_now(),
                    (int) $state['user_id'],
                    (string) $state['key'],
                ]);
        } else {
            $pdo->prepare('DELETE FROM api_idempotency WHERE user_id = ? AND idempotency_key = ?')
                ->execute([(int) $state['user_id'], (string) $state['key']]);
        }
    } catch (Throwable $error) {
        error_log('EZONI API idempotency finish failed: ' . $error->getMessage());
    }
}
