<?php
declare(strict_types=1);

/**
 * Inventory endpoints.
 *
 * GET    /api/v1/stock
 * GET    /api/v1/stock/low
 * GET    /api/v1/stock/report?date=YYYY-MM-DD
 * POST   /api/v1/stock
 * GET    /api/v1/stock/{id}
 * PATCH  /api/v1/stock/{id}            (admin)
 * DELETE /api/v1/stock/{id}
 * POST   /api/v1/stock/{id}/restock    {quantity, source_type=purchase|harvest, unit_cost|total_cost}
 * POST   /api/v1/stock/{id}/use        {quantity}
 * GET    /api/v1/stock/{id}/history
 */
function ezoni_api_handle_stock(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    $action = $action === null ? null : strtolower($action);

    if ($id === null || $id === '') {
        if ($method === 'GET') {
            ezoni_api_stock_list($pdo, false);
            return;
        }
        if ($method === 'POST') {
            ezoni_api_stock_create($pdo, $auth, $body);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'POST']);
        return;
    }

    if ($id === 'low') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_stock_list($pdo, true);
        return;
    }
    if ($id === 'report') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_stock_report($pdo);
        return;
    }
    if (!ctype_digit($id)) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }
    $itemId = (int) $id;
    if ($itemId < 1) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }

    if ($action === null) {
        if ($method === 'GET') {
            $item = ezoni_api_stock_find($pdo, $itemId);
            if ($item === null) {
                ezoni_api_error(404, 'not_found', 'Stock item not found.');
            }
            ezoni_api_ok(['item' => ezoni_api_stock_row($item)]);
            return;
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            ezoni_api_require_admin($auth);
            ezoni_api_stock_update($pdo, $itemId, $body);
            return;
        }
        if ($method === 'DELETE') {
            ezoni_api_stock_delete($pdo, $itemId);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'PATCH', 'PUT', 'DELETE']);
        return;
    }

    if ($action === 'restock') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_stock_restock($pdo, $auth, $itemId, $body);
        return;
    }
    if ($action === 'use') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_stock_use($pdo, $auth, $itemId, $body);
        return;
    }
    if ($action === 'history') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_stock_history($pdo, $itemId);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown inventory endpoint.');
}

/** Convert a stock row to the API shape. */
function ezoni_api_stock_row(array $row): array
{
    $quantity = (float) $row['quantity'];
    $threshold = (float) $row['min_threshold'];
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'quantity' => $quantity,
        'unit' => (string) $row['unit'],
        'category' => (string) $row['category'],
        'min_threshold' => $threshold,
        'is_low' => $quantity <= $threshold,
        'created_at' => ezoni_api_datetime(isset($row['created_at']) ? (string) $row['created_at'] : null),
    ];
}

/** Load one stock item. */
function ezoni_api_stock_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM stock WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/** Convert a stock_logs row to the API shape. */
function ezoni_api_stock_log_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'item_id' => ($row['item_id'] ?? null) !== null ? (int) $row['item_id'] : null,
        'item_name' => (string) $row['item_name'],
        'action_type' => (string) $row['action_type'],
        'quantity' => (float) $row['quantity'],
        'unit' => (string) $row['unit'],
        'unit_cost' => (float) $row['unit_cost'],
        'total_cost' => (float) $row['total_cost'],
        'performed_by' => (string) $row['performed_by'],
        'log_date' => ezoni_api_datetime(isset($row['log_date']) ? (string) $row['log_date'] : null),
    ];
}

/** List stock, optionally only items at or below their warning level. */
function ezoni_api_stock_list(PDO $pdo, bool $onlyLow): void
{
    $where = [];
    $params = [];

    if ($onlyLow || ezoni_api_query_flag('low')) {
        $where[] = 'quantity <= min_threshold';
    }
    $category = ezoni_api_query_text('category');
    if ($category !== '') {
        $where[] = 'category = ?';
        $params[] = $category;
    }
    $search = ezoni_api_query_text('q');
    if ($search !== '') {
        $where[] = '(LOWER(name) LIKE LOWER(?) OR LOWER(category) LIKE LOWER(?))';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $limit = ezoni_api_limit(200, 500);
    $offset = ezoni_api_offset();
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM stock' . $whereSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $order = $onlyLow ? 'quantity ASC, id DESC' : 'id DESC';
    $stmt = $pdo->prepare('SELECT * FROM stock' . $whereSql . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset);
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_stock_row($row);
    }

    ezoni_api_ok([
        'items' => $items,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
    ]);
}

/** Create an inventory item and record its opening value. */
function ezoni_api_stock_create(PDO $pdo, array $auth, array $body): void
{
    $name = ezoni_api_require_text($body, 'name', 100, 'Name');
    $unit = ezoni_api_require_text($body, 'unit', 50, 'Unit');
    $category = ezoni_api_require_text($body, 'category', 100, 'Category');
    $quantity = ezoni_api_number($body, 'quantity', 'Quantity', null, 0.0);
    if ($quantity <= 0) {
        ezoni_api_field_error('quantity', 'Quantity must be greater than zero.');
    }
    $unitCost = ezoni_api_number($body, 'unit_cost', 'Unit cost', 0.0, 0.0);
    $threshold = ezoni_api_integer($body, 'min_threshold', 'Low stock level', 10, 0);
    $totalCost = $quantity * $unitCost;

    try {
        $pdo->beginTransaction();
        $newId = (int) ezoniInsertAndGetId(
            $pdo,
            'INSERT INTO stock (name, quantity, unit, category, min_threshold) VALUES (?, ?, ?, ?, ?)',
            [$name, $quantity, $unit, $category, $threshold]
        );
        $pdo->prepare(
            "INSERT INTO stock_logs (item_id, item_name, action_type, quantity, unit, unit_cost, total_cost, performed_by) "
            . "VALUES (?, ?, 'Created', ?, ?, ?, ?, ?)"
        )->execute([$newId, $name, $quantity, $unit, $unitCost, $totalCost, $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'create stock');
    }

    $item = ezoni_api_stock_find($pdo, $newId);
    ezoni_api_ok(['item' => $item === null ? null : ezoni_api_stock_row($item)], 201);
}

/** Update the editable inventory details (administrators only). */
function ezoni_api_stock_update(PDO $pdo, int $id, array $body): void
{
    $current = ezoni_api_stock_find($pdo, $id);
    if ($current === null) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }

    $name = array_key_exists('name', $body)
        ? ezoni_api_require_text($body, 'name', 100, 'Name')
        : (string) $current['name'];
    $unit = array_key_exists('unit', $body)
        ? ezoni_api_require_text($body, 'unit', 50, 'Unit')
        : (string) $current['unit'];
    $category = array_key_exists('category', $body)
        ? ezoni_api_require_text($body, 'category', 100, 'Category')
        : (string) $current['category'];
    $threshold = array_key_exists('min_threshold', $body)
        ? ezoni_api_integer($body, 'min_threshold', 'Low stock level', null, 0)
        : (int) $current['min_threshold'];

    try {
        $pdo->prepare('UPDATE stock SET name = ?, category = ?, unit = ?, min_threshold = ? WHERE id = ?')
            ->execute([$name, $category, $unit, $threshold, $id]);
    } catch (Throwable $error) {
        ezoni_api_db_error($error, 'update stock');
    }

    $item = ezoni_api_stock_find($pdo, $id);
    ezoni_api_ok(['item' => $item === null ? null : ezoni_api_stock_row($item)]);
}

/** Delete an item; its financial history stays in stock_logs. */
function ezoni_api_stock_delete(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('DELETE FROM stock WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }
    ezoni_api_no_content();
}

/** Add quantity by purchase or harvest and record the cost. */
function ezoni_api_stock_restock(PDO $pdo, array $auth, int $id, array $body): void
{
    $item = ezoni_api_stock_find($pdo, $id);
    if ($item === null) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }

    $quantity = ezoni_api_number($body, 'quantity', 'Quantity', null, 0.0);
    if ($quantity <= 0) {
        ezoni_api_field_error('quantity', 'Quantity must be greater than zero.');
    }
    $source = ezoni_api_optional_text($body, 'source_type', 20, 'purchase');
    if (!in_array($source, ['purchase', 'harvest'], true)) {
        ezoni_api_field_error('source_type', 'Source type must be purchase or harvest.');
    }

    if ($source === 'harvest') {
        $total = ezoni_api_number($body, 'total_cost', 'Total cost', 0.0, 0.0);
        $unitCost = $total / $quantity;
        $actionLabel = 'Harvested';
    } else {
        $unitCost = ezoni_api_number($body, 'unit_cost', 'Unit cost', 0.0, 0.0);
        $total = $quantity * $unitCost;
        $actionLabel = 'Restocked';
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE stock SET quantity = quantity + ? WHERE id = ?')->execute([$quantity, $id]);
        $pdo->prepare(
            'INSERT INTO stock_logs (item_id, item_name, action_type, quantity, unit, unit_cost, total_cost, performed_by) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            (int) $item['id'],
            (string) $item['name'],
            $actionLabel,
            $quantity,
            (string) $item['unit'],
            $unitCost,
            $total,
            $auth['user']['username'],
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'restock item');
    }

    $updated = ezoni_api_stock_find($pdo, $id);
    ezoni_api_ok(['item' => $updated === null ? null : ezoni_api_stock_row($updated)], 201);
}

/** Remove used quantity without allowing stock to go negative. */
function ezoni_api_stock_use(PDO $pdo, array $auth, int $id, array $body): void
{
    $item = ezoni_api_stock_find($pdo, $id);
    if ($item === null) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }

    $quantity = ezoni_api_number($body, 'quantity', 'Quantity', null, 0.0);
    if ($quantity <= 0) {
        ezoni_api_field_error('quantity', 'Quantity must be greater than zero.');
    }

    $available = (float) $item['quantity'];
    if ($quantity > $available) {
        ezoni_api_error(409, 'insufficient_quantity', 'Only ' . ezoni_api_number_label($available) . ' available.', [
            'quantity' => 'Only ' . ezoni_api_number_label($available) . ' available.',
        ]);
    }

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE stock SET quantity = quantity - ? WHERE id = ? AND quantity >= ?');
        $update->execute([$quantity, $id, $quantity]);
        if ($update->rowCount() !== 1) {
            ezoni_api_rollback($pdo);
            ezoni_api_error(409, 'insufficient_quantity', 'Not enough stock available.');
        }
        $pdo->prepare(
            "INSERT INTO stock_logs (item_id, item_name, action_type, quantity, unit, performed_by) "
            . "VALUES (?, ?, 'Used', ?, ?, ?)"
        )->execute([(int) $item['id'], (string) $item['name'], $quantity, (string) $item['unit'], $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'use stock');
    }

    $updated = ezoni_api_stock_find($pdo, $id);
    ezoni_api_ok(['item' => $updated === null ? null : ezoni_api_stock_row($updated)], 201);
}

/** Today's (or a chosen day's) inventory activity. */
function ezoni_api_stock_report(PDO $pdo): void
{
    $date = ezoni_api_query_date('date', date('Y-m-d'));
    $stmt = $pdo->prepare('SELECT * FROM stock_logs WHERE DATE(log_date) = ? ORDER BY id DESC');
    $stmt->execute([$date]);

    $items = [];
    $totals = ['created' => 0.0, 'restocked' => 0.0, 'harvested' => 0.0, 'used' => 0.0, 'expense' => 0.0];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_stock_log_row($row);
        $quantity = (float) $row['quantity'];
        switch ((string) $row['action_type']) {
            case 'Created':
                $totals['created'] += $quantity;
                break;
            case 'Restocked':
                $totals['restocked'] += $quantity;
                $totals['expense'] += (float) $row['total_cost'];
                break;
            case 'Harvested':
                $totals['harvested'] += $quantity;
                break;
            case 'Used':
                $totals['used'] += $quantity;
                break;
        }
    }

    ezoni_api_ok(['date' => $date, 'items' => $items, 'totals' => $totals]);
}

/** Full activity history for one item. */
function ezoni_api_stock_history(PDO $pdo, int $id): void
{
    $item = ezoni_api_stock_find($pdo, $id);
    if ($item === null) {
        ezoni_api_error(404, 'not_found', 'Stock item not found.');
    }

    $stmt = $pdo->prepare('SELECT * FROM stock_logs WHERE item_id = ? ORDER BY id DESC');
    $stmt->execute([$id]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_stock_log_row($row);
    }
    ezoni_api_ok(['item' => ezoni_api_stock_row($item), 'items' => $items]);
}
