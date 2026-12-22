<?php
declare(strict_types=1);

/**
 * Settings endpoints. Reads are available to every signed-in user so the
 * Android forms can populate species and category lists. Writes are admin-only.
 *
 * GET    /api/v1/settings
 * POST   /api/v1/settings/species              {name, min_threshold?}
 * PATCH  /api/v1/settings/species/{oldName}    {name?, min_threshold?}
 * DELETE /api/v1/settings/species/{oldName}
 * POST   /api/v1/settings/categories           {type: stock|produce, value}
 * DELETE /api/v1/settings/categories/{id}
 */
function ezoni_api_handle_settings(PDO $pdo, array $auth, string $method, ?string $id, ?string $action, array $body): void
{
    $id = $id === null ? '' : strtolower($id);

    if ($id === '') {
        ezoni_api_require_method($method, ['GET']);
        ezoni_api_settings_show($pdo);
        return;
    }

    if ($id === 'species') {
        if ($action === null || $action === '') {
            ezoni_api_require_method($method, ['POST']);
            ezoni_api_require_admin($auth);
            ezoni_api_settings_add_species($pdo, $body);
            return;
        }
        if ($method === 'PATCH' || $method === 'PUT') {
            ezoni_api_require_admin($auth);
            ezoni_api_settings_update_species($pdo, $action, $body);
            return;
        }
        if ($method === 'DELETE') {
            ezoni_api_require_admin($auth);
            ezoni_api_settings_delete_species($pdo, $action);
            return;
        }
        ezoni_api_require_method($method, ['PATCH', 'PUT', 'DELETE']);
        return;
    }

    if ($id === 'categories' || $id === 'options') {
        if ($action === null || $action === '') {
            ezoni_api_require_method($method, ['POST']);
            ezoni_api_require_admin($auth);
            ezoni_api_settings_add_category($pdo, $body);
            return;
        }
        if ($method === 'DELETE') {
            ezoni_api_require_admin($auth);
            ezoni_api_settings_delete_category($pdo, $action);
            return;
        }
        ezoni_api_require_method($method, ['DELETE']);
        return;
    }

    ezoni_api_error(404, 'not_found', 'Unknown settings endpoint.');
}

/** Species, category options and known units in one payload. */
function ezoni_api_settings_show(PDO $pdo): void
{
    $species = [];
    foreach ($pdo->query('SELECT species, min_threshold FROM species_limits ORDER BY species ASC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $species[] = [
            'name' => (string) $row['species'],
            'min_threshold' => (int) $row['min_threshold'],
        ];
    }

    $stockCategories = [];
    $produceCategories = [];
    foreach ($pdo->query('SELECT id, option_type, option_value FROM system_options ORDER BY option_value ASC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $option = ['id' => (int) $row['id'], 'value' => (string) $row['option_value']];
        if ($row['option_type'] === 'stock_category') {
            $stockCategories[] = $option;
        } elseif ($row['option_type'] === 'produce_category') {
            $produceCategories[] = $option;
        }
    }

    $units = $pdo->query("SELECT DISTINCT unit FROM stock WHERE unit <> '' ORDER BY unit ASC")->fetchAll(PDO::FETCH_COLUMN);

    ezoni_api_ok([
        'species' => $species,
        'stock_categories' => $stockCategories,
        'produce_categories' => $produceCategories,
        'units' => array_values(array_map('strval', $units)),
    ]);
}

/** Add a species and its low-stock warning level. */
function ezoni_api_settings_add_species(PDO $pdo, array $body): void
{
    $name = ezoni_api_require_text($body, 'name', 100, 'Species name');
    $threshold = ezoni_api_integer($body, 'min_threshold', 'Low stock level', 5, 0);

    $check = $pdo->prepare('SELECT 1 FROM species_limits WHERE species = ?');
    $check->execute([$name]);
    if ($check->fetchColumn() !== false) {
        ezoni_api_error(409, 'species_exists', 'That species already exists.', ['name' => 'That species already exists.']);
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO species_limits (species, min_threshold) VALUES (?, ?)')->execute([$name, $threshold]);
        $pdo->prepare("INSERT INTO system_options (option_type, option_value) VALUES ('animal_species', ?)")->execute([$name]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'species_exists', 'That species already exists.', ['name' => 'That species already exists.']);
        }
        ezoni_api_db_error($error, 'add species');
    }

    ezoni_api_ok(['species' => ['name' => $name, 'min_threshold' => $threshold]], 201);
}

/** Rename a species and/or change its warning level. */
function ezoni_api_settings_update_species(PDO $pdo, string $oldName, array $body): void
{
    $oldName = trim($oldName);
    if ($oldName === '') {
        ezoni_api_error(404, 'not_found', 'Species not found.');
    }

    $stmt = $pdo->prepare('SELECT species, min_threshold FROM species_limits WHERE species = ?');
    $stmt->execute([$oldName]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($current === false) {
        ezoni_api_error(404, 'not_found', 'Species not found.');
    }

    $newName = array_key_exists('name', $body)
        ? ezoni_api_require_text($body, 'name', 100, 'Species name')
        : (string) $current['species'];
    $threshold = array_key_exists('min_threshold', $body)
        ? ezoni_api_integer($body, 'min_threshold', 'Low stock level', null, 0)
        : (int) $current['min_threshold'];

    if ($newName !== (string) $current['species']) {
        $check = $pdo->prepare('SELECT 1 FROM species_limits WHERE species = ? AND species <> ?');
        $check->execute([$newName, (string) $current['species']]);
        if ($check->fetchColumn() !== false) {
            ezoni_api_error(409, 'species_exists', 'A species with that name already exists.', ['name' => 'A species with that name already exists.']);
        }
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE species_limits SET species = ?, min_threshold = ? WHERE species = ?')
            ->execute([$newName, $threshold, (string) $current['species']]);
        $pdo->prepare("UPDATE system_options SET option_value = ? WHERE option_type = 'animal_species' AND option_value = ?")
            ->execute([$newName, (string) $current['species']]);
        if ($newName !== (string) $current['species']) {
            $pdo->prepare('UPDATE animals SET species = ? WHERE species = ?')
                ->execute([$newName, (string) $current['species']]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        if (ezoni_api_is_unique_violation($error)) {
            ezoni_api_error(409, 'species_exists', 'A species with that name already exists.', ['name' => 'A species with that name already exists.']);
        }
        ezoni_api_db_error($error, 'update species');
    }

    ezoni_api_ok(['species' => ['name' => $newName, 'min_threshold' => $threshold]]);
}

/** Remove a species option and its warning level. */
function ezoni_api_settings_delete_species(PDO $pdo, string $name): void
{
    $name = trim($name);
    if ($name === '') {
        ezoni_api_error(404, 'not_found', 'Species not found.');
    }

    $stmt = $pdo->prepare('SELECT 1 FROM species_limits WHERE species = ?');
    $stmt->execute([$name]);
    if ($stmt->fetchColumn() === false) {
        ezoni_api_error(404, 'not_found', 'Species not found.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM species_limits WHERE species = ?')->execute([$name]);
        $pdo->prepare("DELETE FROM system_options WHERE option_type = 'animal_species' AND option_value = ?")->execute([$name]);
        $pdo->commit();
    } catch (Throwable $error) {
        ezoni_api_rollback($pdo);
        ezoni_api_db_error($error, 'delete species');
    }

    ezoni_api_no_content();
}

/** Normalize a category type from the request. */
function ezoni_api_category_type(array $body): string
{
    $type = strtolower(ezoni_api_optional_text($body, 'type', 40, ''));
    if ($type === 'stock' || $type === 'stock_category') {
        return 'stock_category';
    }
    if ($type === 'produce' || $type === 'produce_category') {
        return 'produce_category';
    }
    ezoni_api_field_error('type', 'Type must be stock or produce.');
}

/** Add an inventory or produce category. */
function ezoni_api_settings_add_category(PDO $pdo, array $body): void
{
    $type = ezoni_api_category_type($body);
    $value = ezoni_api_require_text($body, 'value', 100, 'Category name');

    $check = $pdo->prepare('SELECT 1 FROM system_options WHERE option_type = ? AND option_value = ?');
    $check->execute([$type, $value]);
    if ($check->fetchColumn() !== false) {
        ezoni_api_error(409, 'category_exists', 'That category already exists.', ['value' => 'That category already exists.']);
    }

    try {
        $id = (int) ezoniInsertAndGetId(
            $pdo,
            'INSERT INTO system_options (option_type, option_value) VALUES (?, ?)',
            [$type, $value]
        );
    } catch (Throwable $error) {
        ezoni_api_db_error($error, 'add category');
    }

    ezoni_api_ok([
        'category' => [
            'id' => $id,
            'type' => $type === 'stock_category' ? 'stock' : 'produce',
            'value' => $value,
        ],
    ], 201);
}

/** Delete an inventory or produce category by option id. */
function ezoni_api_settings_delete_category(PDO $pdo, string $id): void
{
    if (!ctype_digit($id) || (int) $id < 1) {
        ezoni_api_error(404, 'not_found', 'Category not found.');
    }
    $optionId = (int) $id;

    $stmt = $pdo->prepare('SELECT option_type FROM system_options WHERE id = ?');
    $stmt->execute([$optionId]);
    $type = $stmt->fetchColumn();
    if ($type === false || !in_array($type, ['stock_category', 'produce_category'], true)) {
        ezoni_api_error(404, 'not_found', 'Category not found.');
    }

    $pdo->prepare('DELETE FROM system_options WHERE id = ?')->execute([$optionId]);
    ezoni_api_no_content();
}
