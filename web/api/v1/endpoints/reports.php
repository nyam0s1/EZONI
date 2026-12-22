<?php
declare(strict_types=1);

/**
 * Financial and production reports.
 *
 * GET /api/v1/reports/summary?start=YYYY-MM-DD&end=YYYY-MM-DD
 * GET /api/v1/reports/production?start=YYYY-MM-DD&end=YYYY-MM-DD
 * GET /api/v1/reports/transactions?start=YYYY-MM-DD&end=YYYY-MM-DD&limit=50
 */
function ezoni_api_handle_reports(PDO $pdo, array $auth, string $method, ?string $id): void
{
    ezoni_api_require_method($method, ['GET']);
    $report = $id === null || $id === '' ? 'summary' : strtolower($id);

    if ($report === 'summary' || $report === 'overview') {
        ezoni_api_report_summary($pdo);
        return;
    }
    if ($report === 'production') {
        ezoni_api_report_production($pdo);
        return;
    }
    if ($report === 'transactions' || $report === 'history') {
        ezoni_api_report_transactions($pdo);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown report.');
}

/** Validated reporting window, defaulting to the last 30 days. */
function ezoni_api_report_range(): array
{
    $start = ezoni_api_query_date('start', date('Y-m-d', strtotime('-30 days')));
    $end = ezoni_api_query_date('end', date('Y-m-d'));
    if ($start === null || $end === null) {
        ezoni_api_field_error('start', 'A reporting range is required.');
    }
    if ($start > $end) {
        ezoni_api_field_error('end', 'The end date must be on or after the start date.');
    }
    return [$start, $end];
}

/** Income, expenses, profit, production and the daily income trend. */
function ezoni_api_report_summary(PDO $pdo): void
{
    [$start, $end] = ezoni_api_report_range();

    $stmt = $pdo->prepare("SELECT SUM(total_revenue) FROM sales_logs WHERE action_type = 'Sold' AND DATE(log_date) BETWEEN ? AND ?");
    $stmt->execute([$start, $end]);
    $income = (float) ($stmt->fetchColumn() ?: 0);

    $stmt = $pdo->prepare("SELECT SUM(total_cost) FROM stock_logs WHERE action_type = 'Restocked' AND DATE(log_date) BETWEEN ? AND ?");
    $stmt->execute([$start, $end]);
    $expenses = (float) ($stmt->fetchColumn() ?: 0);

    $stmt = $pdo->prepare("SELECT SUM(quantity) FROM sales_logs WHERE action_type = 'Harvest' AND DATE(log_date) BETWEEN ? AND ?");
    $stmt->execute([$start, $end]);
    $production = (float) ($stmt->fetchColumn() ?: 0);

    $stmt = $pdo->prepare(
        "SELECT DATE(log_date) AS day, SUM(total_revenue) AS income FROM sales_logs "
        . "WHERE action_type = 'Sold' AND DATE(log_date) BETWEEN ? AND ? "
        . 'GROUP BY DATE(log_date) ORDER BY DATE(log_date) ASC'
    );
    $stmt->execute([$start, $end]);

    $chart = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $chart[] = [
            'date' => (string) $row['day'],
            'income' => (float) $row['income'],
        ];
    }

    ezoni_api_ok([
        'start' => $start,
        'end' => $end,
        'income' => $income,
        'expenses' => $expenses,
        'net_profit' => $income - $expenses,
        'production_units' => $production,
        'chart' => $chart,
    ]);
}

/** Harvest ledger for the reporting window. */
function ezoni_api_report_production(PDO $pdo): void
{
    [$start, $end] = ezoni_api_report_range();

    $totalStmt = $pdo->prepare(
        "SELECT SUM(quantity) FROM sales_logs WHERE action_type = 'Harvest' AND DATE(log_date) BETWEEN ? AND ?"
    );
    $totalStmt->execute([$start, $end]);
    $total = (float) ($totalStmt->fetchColumn() ?: 0);

    $stmt = $pdo->prepare(
        "SELECT * FROM sales_logs WHERE action_type = 'Harvest' AND DATE(log_date) BETWEEN ? AND ? ORDER BY log_date DESC"
    );
    $stmt->execute([$start, $end]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_sale_row($row);
    }

    ezoni_api_ok([
        'start' => $start,
        'end' => $end,
        'total_units' => $total,
        'items' => $items,
    ]);
}

/** Combined income and expense ledger for the reporting window. */
function ezoni_api_report_transactions(PDO $pdo): void
{
    [$start, $end] = ezoni_api_report_range();
    $limit = ezoni_api_limit(50, 200);

    $sql = "(SELECT log_date, 'Income' AS type, product_name AS item, customer_name, "
        . "CONCAT('Qty: ', quantity) AS detail, total_revenue AS amount FROM sales_logs "
        . "WHERE action_type = 'Sold' AND DATE(log_date) BETWEEN ? AND ?) "
        . 'UNION '
        . "(SELECT log_date, 'Expense' AS type, item_name AS item, NULL AS customer_name, "
        . "CONCAT('Restock Qty: ', quantity) AS detail, total_cost AS amount FROM stock_logs "
        . "WHERE action_type = 'Restocked' AND DATE(log_date) BETWEEN ? AND ?) "
        . 'ORDER BY log_date DESC LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$start, $end, $start, $end]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'log_date' => ezoni_api_datetime(isset($row['log_date']) ? (string) $row['log_date'] : null),
            'type' => (string) $row['type'],
            'item' => (string) $row['item'],
            'customer_name' => ($row['customer_name'] ?? null) !== null ? (string) $row['customer_name'] : null,
            'detail' => (string) $row['detail'],
            'amount' => (float) $row['amount'],
        ];
    }

    ezoni_api_ok([
        'start' => $start,
        'end' => $end,
        'items' => $items,
        'limit' => $limit,
    ]);
}
