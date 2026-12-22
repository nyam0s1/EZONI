<?php
declare(strict_types=1);

/**
 * Signed-in user's own profile.
 *
 * GET   /api/v1/profile
 * PATCH /api/v1/profile              {username?, email?}
 * POST  /api/v1/profile/password     {current_password, new_password}
 */
function ezoni_api_handle_profile(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    $id = $id === null ? '' : strtolower($id);

    if ($id === '') {
        if ($method === 'GET') {
            $user = ezoni_api_profile_user($pdo, (int) $auth['user']['id']);
            if ($user === null) {
                ezoni_api_error(404, 'not_found', 'User not found.');
            }
            ezoni_api_ok(['user' => $user]);
            return;
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            ezoni_api_profile_update($pdo, $auth, $body);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'PATCH', 'PUT']);
        return;
    }

    if ($id === 'password') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_profile_password($pdo, $auth, $body);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown profile endpoint.');
}

/** Load the signed-in account fresh from the database. */
function ezoni_api_profile_user(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, username, email, role, status, created_at FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ezoni_api_user($row);
}

/** Update the signed-in account's username and/or email. */
function ezoni_api_profile_update(PDO $pdo, array $auth, array $body): void
{
    $id = (int) $auth['user']['id'];
    $current = ezoni_api_profile_user($pdo, $id);
    if ($current === null) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }

    $username = array_key_exists('username', $body)
        ? ezoni_api_require_text($body, 'username', 100, 'Username')
        : (string) $current['username'];
    $email = array_key_exists('email', $body)
        ? ezoni_api_require_text($body, 'email', 254, 'Email')
        : (string) $current['email'];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        ezoni_api_field_error('email', 'Enter a valid email address.');
    }

    $check = $pdo->prepare('SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ?');
    $check->execute([$username, $email, $id]);
    if ($check->fetchColumn() !== false) {
        ezoni_api_error(409, 'account_exists', 'That username or email is already in use.', [
            'username' => 'That username or email is already in use.',
        ]);
    }

    try {
        $pdo->prepare('UPDATE users SET username = ?, email = ? WHERE id = ?')
            ->execute([$username, $email, $id]);
    } catch (Throwable $error) {
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'account_exists', 'That username or email is already in use.');
        }
        ezoni_api_db_error($error, 'update profile');
    }

    ezoni_api_ok(['user' => ezoni_api_profile_user($pdo, $id)]);
}

/** Change the signed-in account's password and revoke other device tokens. */
function ezoni_api_profile_password(PDO $pdo, array $auth, array $body): void
{
    $id = (int) $auth['user']['id'];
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
    $stmt->execute([$id]);
    $hash = $stmt->fetchColumn();
    if ($hash === false || !password_verify($current, (string) $hash)) {
        ezoni_api_error(403, 'invalid_password', 'The current password is incorrect.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $id]);
        $pdo->prepare('UPDATE api_tokens SET revoked_at = ? WHERE user_id = ? AND id <> ? AND revoked_at IS NULL')
            ->execute([ezoni_api_now(), $id, $auth['token_id']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'change profile password');
    }

    ezoni_api_no_content();
}
