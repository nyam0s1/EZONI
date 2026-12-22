<?php
declare(strict_types=1);

/**
 * Dashboard endpoints.
 *
 * GET /api/v1/overview
 * GET /api/v1/alerts
 */
function ezoni_api_handle_overview(PDO $pdo, array $auth, string $method): void
{
    ezoni_api_require_method($method, ['GET']);

    $today = date('Y-m-d');

    $revenueStmt = $pdo->prepare("SELECT SUM(total_revenue) FROM sales_logs WHERE DATE(log_date) = ? AND action_type = 'Sold'");
    $revenueStmt->execute([$today]);
    $revenueToday = (float) ($revenueStmt->fetchColumn() ?: 0);

    $productionStmt = $pdo->prepare("SELECT SUM(quantity) FROM sales_logs WHERE DATE(log_date) = ? AND action_type = 'Harvest'");
    $productionStmt->execute([$today]);
    $productionToday = (float) ($productionStmt->fetchColumn() ?: 0);

    $stockLow = (int) $pdo->query('SELECT COUNT(*) FROM stock WHERE quantity <= min_threshold')->fetchColumn();
    $produceLow = (int) $pdo->query('SELECT COUNT(*) FROM produce WHERE quantity <= min_threshold')->fetchColumn();

    $livestockLowSql = 'SELECT COUNT(*) FROM ('
        . 'SELECT a.species, COUNT(*) AS qty, l.min_threshold FROM animals a '
        . "JOIN species_limits l ON a.species = l.species WHERE a.status = 'Active' "
        . 'GROUP BY a.species, l.min_threshold HAVING COUNT(*) <= l.min_threshold'
        . ') AS alerts';
    $livestockLow = (int) $pdo->query($livestockLowSql)->fetchColumn();

    $activeAnimals = (int) $pdo->query("SELECT COUNT(*) FROM animals WHERE status = 'Active'")->fetchColumn();
    $totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $pendingUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'pending'")->fetchColumn();

    $recentStmt = $pdo->query(
        'SELECT s.*, p.id AS produce_id FROM sales_logs s '
        . 'LEFT JOIN produce p ON s.product_name = p.name ORDER BY s.id DESC LIMIT 8'
    );
    $recent = [];
    foreach ($recentStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sale = ezoni_api_sale_row($row);
        $sale['produce_id'] = ($row['produce_id'] ?? null) !== null ? (int) $row['produce_id'] : null;
        $recent[] = $sale;
    }

    ezoni_api_ok([
        'date' => $today,
        'metrics' => [
            'revenue_today' => $revenueToday,
            'production_today' => $productionToday,
            'active_animals' => $activeAnimals,
            'total_users' => $totalUsers,
            'pending_users' => $pendingUsers,
            'alerts' => [
                'total' => $stockLow + $produceLow + $livestockLow,
                'stock' => $stockLow,
                'produce' => $produceLow,
                'livestock' => $livestockLow,
            ],
        ],
        'recent_activity' => $recent,
    ]);
}

/** Everything that needs attention, grouped by source. */
function ezoni_api_handle_alerts(PDO $pdo, array $auth, string $method): void
{
    ezoni_api_require_method($method, ['GET']);

    $stock = [];
    foreach ($pdo->query('SELECT * FROM stock WHERE quantity <= min_threshold ORDER BY quantity ASC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stock[] = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'category' => (string) $row['category'],
            'quantity' => (float) $row['quantity'],
            'unit' => (string) $row['unit'],
            'min_threshold' => (float) $row['min_threshold'],
            'type' => 'stock',
        ];
    }

    $produce = [];
    foreach ($pdo->query('SELECT * FROM produce WHERE quantity <= min_threshold ORDER BY quantity ASC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $produce[] = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'category' => (string) $row['category'],
            'quantity' => (float) $row['quantity'],
            'unit' => (string) $row['unit'],
            'min_threshold' => (float) $row['min_threshold'],
            'type' => 'produce',
        ];
    }

    $livestockSql = 'SELECT a.species AS name, COUNT(*) AS quantity, l.min_threshold '
        . 'FROM animals a JOIN species_limits l ON a.species = l.species '
        . "WHERE a.status = 'Active' GROUP BY a.species, l.min_threshold "
        . 'HAVING COUNT(*) <= l.min_threshold ORDER BY a.species ASC';
    $livestock = [];
    foreach ($pdo->query($livestockSql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $livestock[] = [
            'id' => null,
            'name' => (string) $row['name'],
            'category' => 'Livestock',
            'quantity' => (float) $row['quantity'],
            'unit' => 'Heads',
            'min_threshold' => (float) $row['min_threshold'],
            'type' => 'livestock',
        ];
    }

    ezoni_api_ok([
        'stock' => $stock,
        'produce' => $produce,
        'livestock' => $livestock,
        'total' => count($stock) + count($produce) + count($livestock),
    ]);
}
