<?php
declare(strict_types=1);

/**
 * User administration endpoints (administrators only).
 *
 * GET    /api/v1/users?filter=all|active|suspended|pending&q=
 * POST   /api/v1/users                         {username, email, password, role?}
 * GET    /api/v1/users/{id}
 * GET    /api/v1/users/{id}/history
 * POST   /api/v1/users/{id}/approve            {admin_password}
 * POST   /api/v1/users/{id}/suspend            {admin_password}
 * DELETE /api/v1/users/{id}                    {admin_password}
 */
function ezoni_api_handle_users(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    ezoni_api_require_admin($auth);
    $action = $action === null ? null : strtolower($action);

    if ($id === null || $id === '') {
        if ($method === 'GET') {
            ezoni_api_users_list($pdo);
            return;
        }
        if ($method === 'POST') {
            ezoni_api_users_create($pdo, $auth, $body);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'POST']);
        return;
    }

    if (!ctype_digit($id)) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }
    $userId = (int) $id;
    if ($userId < 1) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }

    if ($action === null) {
        if ($method === 'GET') {
            $user = ezoni_api_user_find($pdo, $userId);
            if ($user === null) {
                ezoni_api_error(404, 'not_found', 'User not found.');
            }
            ezoni_api_ok(['user' => $user]);
            return;
        }
        if ($method === 'DELETE') {
            ezoni_api_users_delete($pdo, $auth, $userId, $body);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'DELETE']);
        return;
    }

    if ($action === 'history') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_users_history($pdo, $userId);
        return;
    }
    if ($action === 'approve' || $action === 'activate') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_users_activate($pdo, $auth, $userId, $body);
        return;
    }
    if ($action === 'suspend') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_users_suspend($pdo, $auth, $userId, $body);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown user endpoint.');
}

/** Load one public user shape. */
function ezoni_api_user_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, username, email, role, status, created_at FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ezoni_api_user($row);
}

/** List accounts with filters and account statistics. */
function ezoni_api_users_list(PDO $pdo): void
{
    $filter = ezoni_api_query_text('filter', 'all');
    if (!in_array($filter, ['all', 'active', 'suspended', 'pending'], true)) {
        ezoni_api_field_error('filter', 'Filter must be all, active, suspended or pending.');
    }

    $where = [];
    $params = [];
    if ($filter !== 'all') {
        $where[] = 'status = ?';
        $params[] = $filter;
    }
    $search = ezoni_api_query_text('q');
    if ($search !== '') {
        $where[] = '(LOWER(username) LIKE LOWER(?) OR LOWER(email) LIKE LOWER(?))';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $limit = ezoni_api_limit(200, 1000);
    $offset = ezoni_api_offset();
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM users' . $whereSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT id, username, email, role, status, created_at FROM users'
        . $whereSql . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_user($row);
    }

    $stats = ['total' => 0, 'active' => 0, 'suspended' => 0, 'pending' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) AS amount FROM users GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $amount = (int) $row['amount'];
        $stats['total'] += $amount;
        if (isset($stats[(string) $row['status']])) {
            $stats[(string) $row['status']] += $amount;
        }
    }

    ezoni_api_ok([
        'items' => $items,
        'total' => $total,
        'filter' => $filter,
        'stats' => $stats,
        'limit' => $limit,
        'offset' => $offset,
    ]);
}

/** Create an already-active account (same as Admin > Users > Add User). */
function ezoni_api_users_create(PDO $pdo, array $auth, array $body): void
{
    $username = ezoni_api_require_text($body, 'username', 100, 'Username');
    $email = ezoni_api_require_text($body, 'email', 254, 'Email');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        ezoni_api_field_error('email', 'Enter a valid email address.');
    }
    $password = ezoni_api_raw_string($body, 'password');
    if ($password === null || $password === '') {
        ezoni_api_field_error('password', 'Password is required.');
    }
    $passwordError = ezoni_password_error($password);
    if ($passwordError !== null) {
        ezoni_api_field_error('password', $passwordError);
    }
    $role = ezoni_api_optional_text($body, 'role', 20, 'user');
    if (!in_array($role, ['user', 'admin'], true)) {
        ezoni_api_field_error('role', 'Role must be user or admin.');
    }

    $check = $pdo->prepare('SELECT id FROM users WHERE username = ? OR email = ?');
    $check->execute([$username, $email]);
    if ($check->fetchColumn() !== false) {
        ezoni_api_error(409, 'account_exists', 'Username or email is already taken.', [
            'username' => 'Username or email is already taken.',
        ]);
    }

    try {
        $pdo->beginTransaction();
        $newId = (int) ezoniInsertAndGetId(
            $pdo,
            "INSERT INTO users (username, email, password, role, status) VALUES (?, ?, ?, ?, 'active')",
            [$username, $email, password_hash($password, PASSWORD_DEFAULT), $role]
        );
        $pdo->prepare("INSERT INTO user_logs (user_id, action_type, performed_by) VALUES (?, 'Account Created', ?)")
            ->execute([$newId, $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'account_exists', 'Username or email is already taken.');
        }
        ezoni_api_db_error($error, 'create user');
    }

    ezoni_api_ok(['user' => ezoni_api_user_find($pdo, $newId)], 201);
}

/** Verify the signed-in administrator's password before sensitive actions. */
function ezoni_api_require_admin_password(PDO $pdo, array $auth, array $body): void
{
    $password = ezoni_api_raw_string($body, 'admin_password');
    if ($password === null || $password === '') {
        ezoni_api_field_error('admin_password', 'Administrator password is required.');
    }
    $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
    $stmt->execute([$auth['user']['id']]);
    $hash = $stmt->fetchColumn();
    if ($hash === false || !password_verify($password, (string) $hash)) {
        ezoni_api_error(403, 'invalid_admin_password', 'The administrator password is incorrect.');
    }
}

/** Approve or re-activate an account. */
function ezoni_api_users_activate(PDO $pdo, array $auth, int $id, array $body): void
{
    $target = ezoni_api_user_find($pdo, $id);
    if ($target === null) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }
    ezoni_api_require_admin_password($pdo, $auth, $body);

    try {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$id]);
        $pdo->prepare("INSERT INTO user_logs (user_id, action_type, performed_by) VALUES (?, 'Account Activated', ?)")
            ->execute([$id, $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'activate user');
    }

    ezoni_api_ok(['user' => ezoni_api_user_find($pdo, $id)]);
}

/** Suspend an account and revoke its device tokens. */
function ezoni_api_users_suspend(PDO $pdo, array $auth, int $id, array $body): void
{
    $target = ezoni_api_user_find($pdo, $id);
    if ($target === null) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }
    ezoni_api_require_admin_password($pdo, $auth, $body);

    if ($id === (int) $auth['user']['id']) {
        ezoni_api_error(409, 'cannot_modify_self', 'You cannot suspend your own account.');
    }
    if ($target['role'] === 'admin') {
        ezoni_api_error(403, 'admin_protected', 'Administrator accounts cannot be suspended.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE users SET status = 'suspended' WHERE id = ?")->execute([$id]);
        $pdo->prepare('UPDATE api_tokens SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL')
            ->execute([ezoni_api_now(), $id]);
        $pdo->prepare("INSERT INTO user_logs (user_id, action_type, performed_by) VALUES (?, 'Account Suspended', ?)")
            ->execute([$id, $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'suspend user');
    }

    ezoni_api_ok(['user' => ezoni_api_user_find($pdo, $id)]);
}

/** Permanently delete a non-admin account. */
function ezoni_api_users_delete(PDO $pdo, array $auth, int $id, array $body): void
{
    $target = ezoni_api_user_find($pdo, $id);
    if ($target === null) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }
    ezoni_api_require_admin_password($pdo, $auth, $body);

    if ($id === (int) $auth['user']['id']) {
        ezoni_api_error(409, 'cannot_modify_self', 'You cannot delete your own account.');
    }
    if ($target['role'] === 'admin') {
        ezoni_api_error(403, 'admin_protected', 'Administrator accounts cannot be deleted.');
    }

    $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }
    ezoni_api_no_content();
}

/** Account audit trail. */
function ezoni_api_users_history(PDO $pdo, int $id): void
{
    $user = ezoni_api_user_find($pdo, $id);
    if ($user === null) {
        ezoni_api_error(404, 'not_found', 'User not found.');
    }

    $stmt = $pdo->prepare('SELECT * FROM user_logs WHERE user_id = ? ORDER BY log_date DESC, id DESC');
    $stmt->execute([$id]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'action_type' => (string) $row['action_type'],
            'performed_by' => (string) $row['performed_by'],
            'log_date' => ezoni_api_datetime(isset($row['log_date']) ? (string) $row['log_date'] : null),
        ];
    }

    ezoni_api_ok(['user' => $user, 'items' => $items]);
}
