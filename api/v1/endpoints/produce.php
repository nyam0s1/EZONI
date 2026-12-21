<?php
declare(strict_types=1);

/**
 * Produce endpoints.
 *
 * GET    /api/v1/produce
 * GET    /api/v1/produce/low
 * POST   /api/v1/produce
 * GET    /api/v1/produce/{id}
 * DELETE /api/v1/produce/{id}
 * POST   /api/v1/produce/{id}/harvest {quantity}
 * POST   /api/v1/produce/{id}/sell    {quantity, price, customer_name?}
 * GET    /api/v1/produce/{id}/history
 */
function ezoni_api_handle_produce(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    $action = $action === null ? null : strtolower($action);

    if ($id === null || $id === '') {
        if ($method === 'GET') {
            ezoni_api_produce_list($pdo, false);
            return;
        }
        if ($method === 'POST') {
            ezoni_api_produce_create($pdo, $body);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'POST']);
        return;
    }

    if ($id === 'low') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_produce_list($pdo, true);
        return;
    }
    if (!ctype_digit($id)) {
        ezoni_api_error(404, 'not_found', 'Produce item not found.');
    }
    $itemId = (int) $id;
    if ($itemId < 1) {
        ezoni_api_error(404, 'not_found', 'Produce item not found.');
    }

    if ($action === null) {
        if ($method === 'GET') {
            $item = ezoni_api_produce_find($pdo, $itemId);
            if ($item === null) {
                ezoni_api_error(404, 'not_found', 'Produce item not found.');
            }
            ezoni_api_ok(['item' => ezoni_api_produce_row($item)]);
            return;
        }
        if ($method === 'DELETE') {
            ezoni_api_produce_delete($pdo, $itemId);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'DELETE']);
        return;
    }

    if ($action === 'harvest') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_produce_harvest($pdo, $auth, $itemId, $body);
        return;
    }
    if ($action === 'sell' || $action === 'sale') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_produce_sell($pdo, $auth, $itemId, $body);
        return;
    }
    if ($action === 'history') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_produce_history($pdo, $itemId);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown produce endpoint.');
}

/** Convert a produce row to the API shape. */
function ezoni_api_produce_row(array $row): array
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

/** Load one produce item. */
function ezoni_api_produce_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM produce WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/** List produce, optionally only items at or below their warning level. */
function ezoni_api_produce_list(PDO $pdo, bool $onlyLow): void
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

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM produce' . $whereSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $order = $onlyLow ? 'quantity ASC, id DESC' : 'id DESC';
    $stmt = $pdo->prepare('SELECT * FROM produce' . $whereSql . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset);
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_produce_row($row);
    }

    ezoni_api_ok([
        'items' => $items,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
    ]);
}

/** Create a produce type with zero stock. */
function ezoni_api_produce_create(PDO $pdo, array $body): void
{
    $name = ezoni_api_require_text($body, 'name', 100, 'Name');
    $unit = ezoni_api_require_text($body, 'unit', 50, 'Unit');
    $category = ezoni_api_require_text($body, 'category', 100, 'Category');
    $threshold = ezoni_api_integer($body, 'min_threshold', 'Low stock level', 10, 0);

    try {
        $newId = (int) ezoniInsertAndGetId(
            $pdo,
            'INSERT INTO produce (name, quantity, unit, category, min_threshold) VALUES (?, 0, ?, ?, ?)',
            [$name, $unit, $category, $threshold]
        );
    } catch (Throwable $error) {
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'name_in_use', 'A produce item with that name already exists.', [
                'name' => 'A produce item with that name already exists.',
            ]);
        }
        ezoni_api_db_error($error, 'create produce');
    }

    $item = ezoni_api_produce_find($pdo, $newId);
    ezoni_api_ok(['item' => $item === null ? null : ezoni_api_produce_row($item)], 201);
}

/** Delete a produce type; its sales history remains. */
function ezoni_api_produce_delete(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('DELETE FROM produce WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        ezoni_api_error(404, 'not_found', 'Produce item not found.');
    }
    ezoni_api_no_content();
}

/** Add harvested quantity and record the production ledger row. */
function ezoni_api_produce_harvest(PDO $pdo, array $auth, int $id, array $body): void
{
    $item = ezoni_api_produce_find($pdo, $id);
    if ($item === null) {
        ezoni_api_error(404, 'not_found', 'Produce item not found.');
    }

    $quantity = ezoni_api_number($body, 'quantity', 'Quantity', null, 0.0);
    if ($quantity <= 0) {
        ezoni_api_field_error('quantity', 'Quantity must be greater than zero.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE produce SET quantity = quantity + ? WHERE id = ?')->execute([$quantity, $id]);
        $pdo->prepare(
            "INSERT INTO sales_logs (product_name, action_type, quantity, unit, total_revenue, performed_by) "
            . "VALUES (?, 'Harvest', ?, ?, 0, ?)"
        )->execute([(string) $item['name'], $quantity, (string) $item['unit'], $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'harvest produce');
    }

    $updated = ezoni_api_produce_find($pdo, $id);
    ezoni_api_ok(['item' => $updated === null ? null : ezoni_api_produce_row($updated)], 201);
}

/** Sell produce without allowing stock to go negative. */
function ezoni_api_produce_sell(PDO $pdo, array $auth, int $id, array $body): void
{
    $item = ezoni_api_produce_find($pdo, $id);
    if ($item === null) {
        ezoni_api_error(404, 'not_found', 'Produce item not found.');
    }

    $quantity = ezoni_api_number($body, 'quantity', 'Quantity', null, 0.0);
    if ($quantity <= 0) {
        ezoni_api_field_error('quantity', 'Quantity must be greater than zero.');
    }
    $price = ezoni_api_number($body, 'price', 'Price per unit', null, 0.0);
    $customer = ezoni_api_optional_text($body, 'customer_name', 255, '');
    if ($customer === '') {
        $customer = 'Walk-in';
    }

    $available = (float) $item['quantity'];
    if ($quantity > $available) {
        ezoni_api_error(409, 'insufficient_quantity', 'Only ' . ezoni_api_number_label($available) . ' available to sell.', [
            'quantity' => 'Only ' . ezoni_api_number_label($available) . ' available to sell.',
        ]);
    }

    $total = $quantity * $price;
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE produce SET quantity = quantity - ? WHERE id = ? AND quantity >= ?');
        $update->execute([$quantity, $id, $quantity]);
        if ($update->rowCount() !== 1) {
            ezoni_api_rollback($pdo);
            ezoni_api_error(409, 'insufficient_quantity', 'Not enough produce available to sell.');
        }
        $saleId = (int) ezoniInsertAndGetId(
            $pdo,
            "INSERT INTO sales_logs (product_name, action_type, quantity, unit, unit_price, total_revenue, customer_name, performed_by) "
            . "VALUES (?, 'Sold', ?, ?, ?, ?, ?, ?)",
            [(string) $item['name'], $quantity, (string) $item['unit'], $price, $total, $customer, $auth['user']['username']]
        );
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'sell produce');
    }

    $updated = ezoni_api_produce_find($pdo, $id);
    ezoni_api_ok([
        'item' => $updated === null ? null : ezoni_api_produce_row($updated),
        'sale' => ezoni_api_sale_find($pdo, $saleId),
    ], 201);
}

/** Sales and harvest history for one produce type. */
function ezoni_api_produce_history(PDO $pdo, int $id): void
{
    $item = ezoni_api_produce_find($pdo, $id);
    if ($item === null) {
        ezoni_api_error(404, 'not_found', 'Produce item not found.');
    }

    $stmt = $pdo->prepare('SELECT * FROM sales_logs WHERE product_name = ? ORDER BY id DESC');
    $stmt->execute([(string) $item['name']]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_sale_row($row);
    }
    ezoni_api_ok(['item' => ezoni_api_produce_row($item), 'items' => $items]);
}
