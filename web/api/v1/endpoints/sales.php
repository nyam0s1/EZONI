<?php
declare(strict_types=1);

/**
 * Sales ledger endpoints.
 *
 * GET /api/v1/sales?type=Sold|Harvest&from=YYYY-MM-DD&to=YYYY-MM-DD&q=&limit=&offset=
 */
function ezoni_api_handle_sales(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    ezoni_api_require_method($method, ['GET']);

    if ($id === null || $id === '') {
        ezoni_api_sales_list($pdo);
        return;
    }
    if (!ctype_digit($id)) {
        ezoni_api_error(404, 'not_found', 'Sale not found.');
    }
    $sale = ezoni_api_sale_find($pdo, (int) $id);
    if ($sale === null) {
        ezoni_api_error(404, 'not_found', 'Sale not found.');
    }
    ezoni_api_ok(['sale' => $sale]);
}

/** Convert a sales_logs row to the API shape. */
function ezoni_api_sale_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'product_name' => (string) $row['product_name'],
        'action_type' => (string) $row['action_type'],
        'quantity' => (float) $row['quantity'],
        'unit' => (string) $row['unit'],
        'unit_price' => (float) $row['unit_price'],
        'total_revenue' => (float) $row['total_revenue'],
        'customer_name' => ($row['customer_name'] ?? null) !== null ? (string) $row['customer_name'] : null,
        'performed_by' => (string) $row['performed_by'],
        'log_date' => ezoni_api_datetime(isset($row['log_date']) ? (string) $row['log_date'] : null),
    ];
}

/** Load one sales ledger row. */
function ezoni_api_sale_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM sales_logs WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ezoni_api_sale_row($row);
}

/** List sales and harvest ledger rows. */
function ezoni_api_sales_list(PDO $pdo): void
{
    $where = [];
    $params = [];

    $type = ezoni_api_query_text('type');
    if ($type !== '') {
        if (!in_array($type, ['Sold', 'Harvest'], true)) {
            ezoni_api_field_error('type', 'Type must be Sold or Harvest.');
        }
        $where[] = 'action_type = ?';
        $params[] = $type;
    }

    $from = ezoni_api_query_date('from');
    if ($from !== null) {
        $where[] = 'DATE(log_date) >= ?';
        $params[] = $from;
    }
    $to = ezoni_api_query_date('to');
    if ($to !== null) {
        $where[] = 'DATE(log_date) <= ?';
        $params[] = $to;
    }
    if ($from !== null && $to !== null && $from > $to) {
        ezoni_api_field_error('to', 'The end date must be on or after the start date.');
    }

    $search = ezoni_api_query_text('q');
    if ($search !== '') {
        $where[] = '(LOWER(product_name) LIKE LOWER(?) OR LOWER(COALESCE(customer_name, \'\')) LIKE LOWER(?))';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $limit = ezoni_api_limit(100, 500);
    $offset = ezoni_api_offset();
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM sales_logs' . $whereSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT * FROM sales_logs' . $whereSql . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_sale_row($row);
    }

    ezoni_api_ok([
        'items' => $items,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
    ]);
}
