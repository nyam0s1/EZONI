<?php
session_start();
require_once 'includes/db.php';

if ($_SERVER["REQUEST_METHOD"] != "POST") {
    header("Location: index.php");
    exit();
}
ezoni_require_csrf();

$action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

// ==========================================
// 1. LOGIN LOGIC
// ==========================================
if ($action == 'login') {
    $user = trim((string) ($_POST['username'] ?? ''));
    // Passwords are compared exactly as typed; trimming them would break valid passwords.
    $pass = (string) ($_POST['password'] ?? '');

    // Check DB
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR email = ?");
    $stmt->execute([$user, $user]);
    $account = $stmt->fetch();

    // Verify Password
    if ($user !== '' && $pass !== '' && $account && password_verify($pass, $account['password'])) {

        // CHECK 1: IS ACCOUNT SUSPENDED?
        if ($account['status'] === 'suspended') {
            try {
                $pdo->prepare("INSERT INTO user_logs (user_id, action_type, performed_by) VALUES (?, 'Blocked Login Attempt', 'System')")->execute([$account['id']]);
            } catch (Exception $e) {
            }
            header("Location: index.php?error=Your account is suspended. Contact Admin.");
            exit();
        }

        // CHECK 2: IS ACCOUNT PENDING?
        if ($account['status'] === 'pending') {
            header("Location: index.php?error=Awaiting Validation");
            exit();
        }

        // CHECK 3: ONLY ACTIVE ACCOUNTS MAY SIGN IN
        if ($account['status'] !== 'active') {
            header("Location: index.php?error=Your account is not active. Contact Admin.");
            exit();
        }

        // CHECK 4: SUCCESS
        session_regenerate_id(true);
        $_SESSION['user_id'] = $account['id'];
        $_SESSION['username'] = $account['username'];
        $_SESSION['role'] = $account['role'];
        $_SESSION['last_activity'] = time();
        // Issue a fresh CSRF token after the privilege level changes.
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        if ($account['role'] == 'admin') {
            header("Location: admin_dashboard.php");
        } else {
            header("Location: user_dashboard.php");
        }
        exit();
    } else {
        header("Location: index.php?error=Invalid Username or Password");
        exit();
    }
}

// ==========================================
// 2. REGISTRATION LOGIC
// ==========================================
elseif ($action == 'register') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($password !== $confirm) {
        header("Location: register.php?error=" . rawurlencode("Passwords do not match"));
        exit();
    }

    if ($username === '' || strlen($username) > 100) {
        header("Location: register.php?error=" . rawurlencode("Username must be 1 to 100 characters"));
        exit();
    }
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        header("Location: register.php?error=" . rawurlencode("Enter a valid email address"));
        exit();
    }
    $passwordError = ezoni_password_error($password);
    if ($passwordError !== null) {
        header("Location: register.php?error=" . rawurlencode($passwordError));
        exit();
    }

    $check = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
    $check->execute([$username, $email]);

    if ($check->rowCount() > 0) {
        header("Location: register.php?error=" . rawurlencode("Username or Email already taken"));
        exit();
    }

    $hashed_pass = password_hash($password, PASSWORD_DEFAULT);

    try {
        // Status is 'pending' by default
        $new_id = ezoniInsertAndGetId(
            $pdo,
            "INSERT INTO users (username, email, password, role, status) VALUES (?, ?, ?, 'user', 'pending')",
            [$username, $email, $hashed_pass]
        );

        if ($new_id !== '') {
            $pdo->prepare("INSERT INTO user_logs (user_id, action_type, performed_by) VALUES (?, 'Registration Request', 'Self-Register')")->execute([$new_id]);

            // UPDATE: Specific pending flag
            header("Location: index.php?registered=pending");
            exit();
        }
    } catch (PDOException $e) {
        // Unique constraint race: another registration used the same username or email.
        header("Location: register.php?error=" . rawurlencode("Username or Email already taken"));
        exit();
    }

    header("Location: register.php?error=" . rawurlencode("Something went wrong"));
    exit();
} else {
    header("Location: index.php");
    exit();
}
?>
