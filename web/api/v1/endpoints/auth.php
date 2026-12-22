<?php
declare(strict_types=1);

/**
 * Authentication endpoints.
 *
 * POST /api/v1/auth/login    {username|email, password, device_name?}
 * GET  /api/v1/auth/me
 * POST /api/v1/auth/logout
 * POST /api/v1/auth/password {current_password, new_password}
 */
function ezoni_api_handle_auth(PDO $pdo, string $method, ?string $action, array $body): void
{
    $action = strtolower((string) $action);

    if ($action === 'login') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_auth_login($pdo, $body);
        return;
    }

    $auth = ezoni_api_require_auth($pdo);

    if ($action === 'me' || $action === '') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_ok(['user' => $auth['user']]);
        return;
    }

    if ($action === 'logout') {
        ezoni_api_require_method($method, ['POST']);
        $pdo->prepare('UPDATE api_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')
            ->execute([ezoni_api_now(), $auth['token_id']]);
        ezoni_api_no_content();
        return;
    }

    if ($action === 'password') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_auth_change_password($pdo, $auth, $body);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown authentication endpoint.');
}

/** Verify credentials and issue one opaque token per device. */
function ezoni_api_auth_login(PDO $pdo, array $body): void
{
    $login = ezoni_api_require_text($body, 'username', 254, 'Username or email');
    $password = ezoni_api_raw_string($body, 'password');
    if ($password === null || $password === '') {
        ezoni_api_field_error('password', 'Password is required.');
    }
    if (ezoni_api_length($password) > 200) {
        ezoni_api_field_error('password', 'Password is too long.');
    }

    $device = ezoni_api_optional_text($body, 'device_name', 100, '');
    if ($device === '') {
        $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Android app');
        $device = substr($agent, 0, 100);
    }

    $stmt = $pdo->prepare(
        'SELECT id, username, email, password, role, status, created_at '
        . 'FROM users WHERE username = ? OR email = ?'
    );
    $stmt->execute([$login, $login]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account || !password_verify($password, (string) $account['password'])) {
        ezoni_api_error(401, 'invalid_credentials', 'Invalid username or password.');
    }

    $status = (string) $account['status'];
    if ($status === 'suspended') {
        try {
            $pdo->prepare("INSERT INTO user_logs (user_id, action_type, performed_by) VALUES (?, 'Blocked Login Attempt', 'System')")
                ->execute([(int) $account['id']]);
        } catch (Throwable $error) {
            error_log('EZONI API blocked-login log failed: ' . $error->getMessage());
        }
        ezoni_api_error(403, 'account_suspended', 'Your account is suspended. Contact the administrator.');
    }
    if ($status === 'pending') {
        ezoni_api_error(403, 'account_pending', 'Your account is awaiting approval.');
    }
    if ($status !== 'active') {
        ezoni_api_error(403, 'account_inactive', 'Your account is not active. Contact the administrator.');
    }

    $token = EZONI_API_TOKEN_PREFIX . bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expiresAt = date('Y-m-d H:i:s', time() + EZONI_API_TOKEN_LIFETIME);

    try {
        // Keep the table small by removing this user's already expired tokens.
        $pdo->prepare('DELETE FROM api_tokens WHERE user_id = ? AND expires_at <= ?')
            ->execute([(int) $account['id'], ezoni_api_now()]);
        $pdo->prepare(
            'INSERT INTO api_tokens (user_id, token_hash, device_name, expires_at) VALUES (?, ?, ?, ?)'
        )->execute([(int) $account['id'], $hash, $device, $expiresAt]);
    } catch (Throwable $error) {
        ezoni_api_db_error($error, 'issue token');
    }

    ezoni_api_ok([
        'token' => $token,
        'token_type' => 'Bearer',
        'expires_at' => ezoni_api_datetime($expiresAt),
        'user' => ezoni_api_user($account),
    ]);
}

/** Change the signed-in user's password and revoke their other device tokens. */
function ezoni_api_auth_change_password(PDO $pdo, array $auth, array $body): void
{
    $current = ezoni_api_raw_string($body, 'current_password');
    if ($current === null || $current === '') {
        ezoni_api_field_error('current_password', 'Current password is required.');
    }
    $new = ezoni_api_raw_string($body, 'new_password');
    if ($new === null || $new === '') {
        ezoni_api_field_error('new_password', 'New password is required.');
    }
    $passwordError = ezoni_password_error($new);
    if ($passwordError !== null) {
        ezoni_api_field_error('new_password', $passwordError);
    }

    $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
    $stmt->execute([$auth['user']['id']]);
    $hash = $stmt->fetchColumn();
    if ($hash === false || !password_verify($current, (string) $hash)) {
        ezoni_api_error(403, 'invalid_password', 'The current password is incorrect.');
    }

    try {
        $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $auth['user']['id']]);
        $pdo->prepare('UPDATE api_tokens SET revoked_at = ? WHERE user_id = ? AND id <> ? AND revoked_at IS NULL')
            ->execute([ezoni_api_now(), $auth['user']['id'], $auth['token_id']]);
    } catch (Throwable $error) {
        ezoni_api_db_error($error, 'change password');
    }

    ezoni_api_no_content();
}
