<?php
declare(strict_types=1);

/**
 * EZONI Farm JSON API v1 router.
 *
 * Every request reaches this file through api/index.php, which passes the
 * normalized route in $GLOBALS['ezoni_api_route']. The API is stateless:
 * no cookies, no PHP sessions, no CSRF tokens. Clients authenticate with the
 * bearer token returned by POST /api/v1/auth/login.
 */

$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/includes/api.php';

ezoni_api_boot();

foreach (['auth', 'overview', 'animals', 'stock', 'produce', 'sales', 'reports', 'settings', 'users', 'profile'] as $file) {
    require_once __DIR__ . '/endpoints/' . $file . '.php';
}

$route = (string) ($GLOBALS['ezoni_api_route'] ?? '/api/v1');

try {
    $pdo = ezoniCreateDatabaseConnection();
} catch (Throwable $error) {
    error_log('EZONI API database connection failed: ' . $error->getMessage());
    ezoni_api_error(503, 'database_unavailable', 'The database is unavailable. Please try again later.');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    header('Allow: GET, POST, PATCH, PUT, DELETE');
    ezoni_api_no_content();
}

$segments = array_values(array_filter(
    explode('/', trim($route, '/')),
    static function (string $segment): bool {
        return $segment !== '';
    }
));
if (count($segments) < 2 || $segments[0] !== 'api' || $segments[1] !== 'v1') {
    ezoni_api_error(404, 'not_found', 'Unknown API endpoint.');
}
$segments = array_slice($segments, 2);
if (count($segments) > 3) {
    ezoni_api_error(404, 'not_found', 'Unknown API endpoint.');
}

$resource = strtolower($segments[0] ?? '');
$id = isset($segments[1]) && $segments[1] !== '' ? $segments[1] : null;
$action = isset($segments[2]) && $segments[2] !== '' ? $segments[2] : null;

if ($resource === '') {
    ezoni_api_require_method($method, ['GET']);
    ezoni_api_ok([
        'name' => 'EZONI Farm API',
        'version' => EZONI_API_VERSION,
        'authentication' => 'Send Authorization: Bearer <token> using the token returned by POST /api/v1/auth/login.',
        'resources' => [
            'auth' => ['login', 'me', 'logout', 'password'],
            'overview' => ['summary'],
            'alerts' => ['stock', 'produce', 'livestock'],
            'animals' => ['list', 'create', 'show', 'update', 'delete', 'status', 'sale', 'history'],
            'stock' => ['list', 'low', 'report', 'create', 'show', 'update', 'delete', 'restock', 'use', 'history'],
            'produce' => ['list', 'low', 'create', 'show', 'delete', 'harvest', 'sell', 'history'],
            'sales' => ['list', 'show'],
            'reports' => ['summary', 'production', 'transactions'],
            'settings' => ['show', 'species', 'categories'],
            'users' => ['list', 'create', 'show', 'history', 'approve', 'suspend', 'delete'],
            'profile' => ['show', 'update', 'password'],
        ],
    ]);
    exit;
}

if ($resource === 'health') {
    ezoni_api_require_method($method, ['GET']);
    $pdo->query('SELECT 1');
    ezoni_api_ok([
        'status' => 'ok',
        'version' => EZONI_API_VERSION,
        'time' => date('c'),
    ]);
    exit;
}

if ($resource === 'auth') {
    ezoni_api_handle_auth($pdo, $method, $id, ezoni_api_body());
    exit;
}

$protectedResources = ['overview', 'alerts', 'animals', 'stock', 'produce', 'sales', 'reports', 'settings', 'users', 'profile'];
if (!in_array($resource, $protectedResources, true)) {
    ezoni_api_error(404, 'not_found', 'Unknown API endpoint.');
}

$auth = ezoni_api_require_auth($pdo);
$body = ezoni_api_body();

// Replay-safe retries: the Android client sends an Idempotency-Key with every
// queued mutation so a retried offline write can never be applied twice.
ezoni_api_idempotency_start($pdo, $auth, $method, $route, $body);

switch ($resource) {
    case 'overview':
        ezoni_api_handle_overview($pdo, $auth, $method);
        break;
    case 'alerts':
        ezoni_api_handle_alerts($pdo, $auth, $method);
        break;
    case 'animals':
        ezoni_api_handle_animals($pdo, $auth, $method, $id, $action, $body);
        break;
    case 'stock':
        ezoni_api_handle_stock($pdo, $auth, $method, $id, $action, $body);
        break;
    case 'produce':
        ezoni_api_handle_produce($pdo, $auth, $method, $id, $action, $body);
        break;
    case 'sales':
        ezoni_api_handle_sales($pdo, $auth, $method, $id, $action, $body);
        break;
    case 'reports':
        ezoni_api_handle_reports($pdo, $auth, $method, $id);
        break;
    case 'settings':
        ezoni_api_handle_settings($pdo, $auth, $method, $id, $action, $body);
        break;
    case 'users':
        ezoni_api_handle_users($pdo, $auth, $method, $id, $action, $body);
        break;
    case 'profile':
        ezoni_api_handle_profile($pdo, $auth, $method, $id, $action, $body);
        break;
    default:
        ezoni_api_error(404, 'not_found', 'Unknown API endpoint.');
}
