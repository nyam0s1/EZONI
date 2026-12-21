<?php
// Shared helpers for escaping output and protecting state-changing requests.

/** Escape a value for safe output in HTML text or attributes. */
function escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Return this session's CSRF token, creating it on first use. */
function ezoni_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden input that must be included in every POST form. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . escape(ezoni_csrf_token()) . '">';
}

/** Constant-time check of a submitted CSRF token. */
function ezoni_csrf_valid($token): bool
{
    return is_string($token)
        && !empty($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

/** Stop the request unless the POST carries a valid CSRF token. */
function ezoni_require_csrf(): void
{
    if (!ezoni_csrf_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Your session expired or the request was invalid. Go back, refresh the page and try again.');
    }
}

/** True when a value is a real calendar date in YYYY-MM-DD form. */
function ezoni_valid_date($value): bool
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

/** Password rule shared by registration, admin account creation and password changes. */
function ezoni_password_error($password): ?string
{
    if (!is_string($password) || strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (strlen($password) > 72) {
        return 'Password must be at most 72 characters long.';
    }
    return null;
}
?>
