<?php
declare(strict_types=1);

/**
 * Livestock endpoints.
 *
 * GET    /api/v1/animals
 * POST   /api/v1/animals
 * GET    /api/v1/animals/{id}
 * PATCH  /api/v1/animals/{id}          (admin)
 * DELETE /api/v1/animals/{id}
 * POST   /api/v1/animals/{id}/status
 * POST   /api/v1/animals/{id}/sale
 * GET    /api/v1/animals/{id}/history
 */
function ezoni_api_handle_animals(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    $action = $action === null ? null : strtolower($action);

    if ($id === null || $id === '') {
        if ($method === 'GET') {
            ezoni_api_animals_list($pdo);
            return;
        }
        if ($method === 'POST') {
            ezoni_api_animals_create($pdo, $auth, $body);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'POST']);
        return;
    }

    if (!ctype_digit($id)) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }
    $animalId = (int) $id;
    if ($animalId < 1) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }

    if ($action === null) {
        if ($method === 'GET') {
            $animal = ezoni_api_animal_find($pdo, $animalId);
            if ($animal === null) {
                ezoni_api_error(404, 'not_found', 'Animal not found.');
            }
            ezoni_api_ok(['animal' => ezoni_api_animal_row($animal)]);
            return;
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            ezoni_api_require_admin($auth);
            ezoni_api_animals_update($pdo, $animalId, $body);
            return;
        }
        if ($method === 'DELETE') {
            ezoni_api_animals_delete($pdo, $animalId);
            return;
        }
        ezoni_api_require_method($method, ['GET', 'PATCH', 'PUT', 'DELETE']);
        return;
    }

    if ($action === 'status') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_animals_status($pdo, $auth, $animalId, $body);
        return;
    }
    if ($action === 'sale' || $action === 'sell') {
        ezoni_api_require_method($method, ['POST']);
        ezoni_api_animals_sale($pdo, $auth, $animalId, $body);
        return;
    }
    if ($action === 'history') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_animals_history($pdo, $animalId);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown livestock endpoint.');
}

/** Convert an animals row to the API shape. */
function ezoni_api_animal_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'tag_id' => (string) $row['tag_id'],
        'name' => (string) $row['name'],
        'species' => (string) $row['species'],
        'gender' => (string) $row['gender'],
        'breed' => (string) $row['breed'],
        'buying_price' => (float) $row['buying_price'],
        'dob' => ($row['dob'] ?? null) !== null && $row['dob'] !== '' ? (string) $row['dob'] : null,
        'mother_id' => ($row['mother_id'] ?? null) !== null ? (int) $row['mother_id'] : null,
        'mother_name' => ($row['mother_name'] ?? null) !== null ? (string) $row['mother_name'] : null,
        'quantity' => (int) $row['quantity'],
        'status' => (string) $row['status'],
        'created_at' => ezoni_api_datetime(isset($row['created_at']) ? (string) $row['created_at'] : null),
    ];
}

/** Load one animal with its mother's name. */
function ezoni_api_animal_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT t1.*, t2.name AS mother_name FROM animals t1 '
        . 'LEFT JOIN animals t2 ON t1.mother_id = t2.id WHERE t1.id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/** Convert an animal_logs row to the API shape. */
function ezoni_api_animal_log_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'animal_tag' => (string) $row['animal_tag'],
        'action_type' => (string) $row['action_type'],
        'details' => ($row['details'] ?? null) !== null ? (string) $row['details'] : null,
        'performed_by' => (string) $row['performed_by'],
        'log_date' => ezoni_api_datetime(isset($row['log_date']) ? (string) $row['log_date'] : null),
    ];
}

/** List livestock with optional status, species and text filters. */
function ezoni_api_animals_list(PDO $pdo): void
{
    $where = [];
    $params = [];

    $status = ezoni_api_query_text('status');
    if ($status !== '') {
        $where[] = 't1.status = ?';
        $params[] = $status;
    }
    $species = ezoni_api_query_text('species');
    if ($species !== '') {
        $where[] = 't1.species = ?';
        $params[] = $species;
    }
    $search = ezoni_api_query_text('q');
    if ($search !== '') {
        $where[] = '(LOWER(t1.tag_id) LIKE LOWER(?) OR LOWER(t1.name) LIKE LOWER(?))';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $limit = ezoni_api_limit(200, 500);
    $offset = ezoni_api_offset();
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM animals t1' . $whereSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = 'SELECT t1.*, t2.name AS mother_name FROM animals t1 '
        . 'LEFT JOIN animals t2 ON t1.mother_id = t2.id'
        . $whereSql
        . ' ORDER BY t1.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_animal_row($row);
    }

    ezoni_api_ok([
        'items' => $items,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
    ]);
}

/** Register one animal or a batch. */
function ezoni_api_animals_create(PDO $pdo, array $auth, array $body): void
{
    $tagId = ezoni_api_require_text($body, 'tag_id', 100, 'Tag ID');
    $name = ezoni_api_require_text($body, 'name', 100, 'Name');
    $species = ezoni_api_require_text($body, 'species', 100, 'Species');
    $gender = ezoni_api_optional_text($body, 'gender', 20, 'Female');
    if (!in_array($gender, ['Female', 'Male', 'Mixed'], true)) {
        ezoni_api_field_error('gender', 'Gender must be Female, Male or Mixed.');
    }
    $breed = ezoni_api_optional_text($body, 'breed', 255, '');
    $cost = ezoni_api_number($body, 'buying_price', 'Buying price', 0.0, 0.0);
    $dob = ezoni_api_date($body, 'dob', 'Date of birth', null);
    $quantity = ezoni_api_integer($body, 'quantity', 'Quantity', 1, 1);
    $motherId = ezoni_api_optional_integer($body, 'mother_id', 'Mother ID', 1);

    if ($motherId !== null && ezoni_api_animal_find($pdo, $motherId) === null) {
        ezoni_api_field_error('mother_id', 'The selected mother does not exist.');
    }

    try {
        $pdo->beginTransaction();
        $newId = (int) ezoniInsertAndGetId(
            $pdo,
            'INSERT INTO animals (tag_id, name, species, gender, breed, buying_price, dob, mother_id, quantity) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$tagId, $name, $species, $gender, $breed, $cost, $dob, $motherId, $quantity]
        );
        $pdo->prepare(
            "INSERT INTO animal_logs (animal_tag, action_type, details, performed_by) VALUES (?, 'Registered', ?, ?)"
        )->execute([$tagId, 'Initial Qty: ' . $quantity . ' | Value: KES ' . $cost, $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'tag_in_use', 'That Tag ID is already in use.', ['tag_id' => 'That Tag ID is already in use.']);
        }
        ezoni_api_db_error($error, 'create animal');
    }

    $animal = ezoni_api_animal_find($pdo, $newId);
    ezoni_api_ok(['animal' => $animal === null ? null : ezoni_api_animal_row($animal)], 201);
}

/** Update editable animal details (administrators only, matching the web form). */
function ezoni_api_animals_update(PDO $pdo, int $id, array $body): void
{
    $current = ezoni_api_animal_find($pdo, $id);
    if ($current === null) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }

    $tagId = array_key_exists('tag_id', $body)
        ? ezoni_api_require_text($body, 'tag_id', 100, 'Tag ID')
        : (string) $current['tag_id'];
    $name = array_key_exists('name', $body)
        ? ezoni_api_require_text($body, 'name', 100, 'Name')
        : (string) $current['name'];
    $species = array_key_exists('species', $body)
        ? ezoni_api_require_text($body, 'species', 100, 'Species')
        : (string) $current['species'];
    $breed = array_key_exists('breed', $body)
        ? ezoni_api_optional_text($body, 'breed', 255, '')
        : (string) $current['breed'];
    $cost = array_key_exists('buying_price', $body)
        ? ezoni_api_number($body, 'buying_price', 'Buying price', 0.0, 0.0)
        : (float) $current['buying_price'];
    $dob = array_key_exists('dob', $body)
        ? ezoni_api_date($body, 'dob', 'Date of birth', null)
        : (($current['dob'] ?? null) === null ? null : (string) $current['dob']);
    $quantity = array_key_exists('quantity', $body)
        ? ezoni_api_integer($body, 'quantity', 'Quantity', null, 0)
        : (int) $current['quantity'];

    $motherId = ($current['mother_id'] ?? null) === null ? null : (int) $current['mother_id'];
    if (array_key_exists('mother_id', $body)) {
        $motherId = ezoni_api_optional_integer($body, 'mother_id', 'Mother ID', 1);
        if ($motherId === $id) {
            $motherId = null;
        }
        if ($motherId !== null && ezoni_api_animal_find($pdo, $motherId) === null) {
            ezoni_api_field_error('mother_id', 'The selected mother does not exist.');
        }
    }

    try {
        $pdo->prepare(
            'UPDATE animals SET tag_id = ?, name = ?, species = ?, breed = ?, buying_price = ?, '
            . 'dob = ?, mother_id = ?, quantity = ? WHERE id = ?'
        )->execute([$tagId, $name, $species, $breed, $cost, $dob, $motherId, $quantity, $id]);
    } catch (Throwable $error) {
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'tag_in_use', 'That Tag ID is already in use.', ['tag_id' => 'That Tag ID is already in use.']);
        }
        ezoni_api_db_error($error, 'update animal');
    }

    $animal = ezoni_api_animal_find($pdo, $id);
    ezoni_api_ok(['animal' => $animal === null ? null : ezoni_api_animal_row($animal)]);
}

/** Delete an animal; offspring keep their records with no mother reference. */
function ezoni_api_animals_delete(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('DELETE FROM animals WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }
    ezoni_api_no_content();
}

/** Change health/status and keep the livestock history. */
function ezoni_api_animals_status(PDO $pdo, array $auth, int $id, array $body): void
{
    $animal = ezoni_api_animal_find($pdo, $id);
    if ($animal === null) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }
    $status = ezoni_api_require_text($body, 'status', 20, 'Status');
    if (!in_array($status, ['Active', 'Sick', 'Deceased'], true)) {
        ezoni_api_field_error('status', 'Status must be Active, Sick or Deceased.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE animals SET status = ? WHERE id = ?')->execute([$status, $id]);
        $pdo->prepare(
            "INSERT INTO animal_logs (animal_tag, action_type, details, performed_by) VALUES (?, 'Status Change', ?, ?)"
        )->execute([(string) $animal['tag_id'], $status, $auth['user']['username']]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'change animal status');
    }

    $updated = ezoni_api_animal_find($pdo, $id);
    ezoni_api_ok(['animal' => $updated === null ? null : ezoni_api_animal_row($updated)]);
}

/** Sell one or more heads and record the revenue in the shared sales ledger. */
function ezoni_api_animals_sale(PDO $pdo, array $auth, int $id, array $body): void
{
    $animal = ezoni_api_animal_find($pdo, $id);
    if ($animal === null) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }

    $quantity = ezoni_api_integer($body, 'quantity', 'Quantity to sell', null, 1);
    $salePrice = ezoni_api_number($body, 'sale_price', 'Sale price', null, 0.0);
    $customer = ezoni_api_optional_text($body, 'customer_name', 255, '');
    if ($customer === '') {
        $customer = 'Walk-in';
    }

    $available = (int) $animal['quantity'];
    if ($quantity > $available) {
        ezoni_api_error(409, 'insufficient_quantity', 'Only ' . $available . ' available to sell.', [
            'quantity' => 'Only ' . $available . ' available to sell.',
        ]);
    }

    $tag = (string) $animal['tag_id'];
    $username = (string) $auth['user']['username'];

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE animals SET quantity = quantity - ? WHERE id = ? AND quantity >= ?');
        $update->execute([$quantity, $id, $quantity]);
        if ($update->rowCount() !== 1) {
            ezoni_api_rollback($pdo);
            ezoni_api_error(409, 'insufficient_quantity', 'Not enough animals available to sell.');
        }
        $pdo->prepare("UPDATE animals SET status = 'Sold' WHERE id = ? AND quantity <= 0")->execute([$id]);

        $saleId = (int) ezoniInsertAndGetId(
            $pdo,
            "INSERT INTO sales_logs (product_name, quantity, unit, total_revenue, customer_name, action_type, performed_by) "
            . "VALUES (?, ?, 'Heads', ?, ?, 'Sold', ?)",
            [$tag . ' (Livestock)', $quantity, $salePrice, $customer, $username]
        );
        $pdo->prepare(
            "INSERT INTO animal_logs (animal_tag, action_type, details, performed_by) VALUES (?, 'Sold', ?, ?)"
        )->execute([$tag, 'Sold ' . $quantity . ' for KES ' . $salePrice, $username]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'sell animal');
    }

    $updated = ezoni_api_animal_find($pdo, $id);
    ezoni_api_ok([
        'animal' => $updated === null ? null : ezoni_api_animal_row($updated),
        'sale' => ezoni_api_sale_find($pdo, $saleId),
    ], 201);
}

/** Livestock history for one animal. */
function ezoni_api_animals_history(PDO $pdo, int $id): void
{
    $animal = ezoni_api_animal_find($pdo, $id);
    if ($animal === null) {
        ezoni_api_error(404, 'not_found', 'Animal not found.');
    }

    $stmt = $pdo->prepare('SELECT * FROM animal_logs WHERE animal_tag = ? ORDER BY id DESC');
    $stmt->execute([(string) $animal['tag_id']]);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = ezoni_api_animal_log_row($row);
    }
    ezoni_api_ok(['items' => $items, 'animal' => ezoni_api_animal_row($animal)]);
}
