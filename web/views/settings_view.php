<?php

/**
 * SETTINGS VIEW - SHORT TITLES VERSION
 * - Feature: Header titles shortened to "Inventory" and "Produce" to fit mobile screens.
 * - Feature: Header "Add" buttons (Top-Right).
 * - Feature: Dedicated Add Pages.
 */

// --- BACKEND LOGIC ---

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ezoni_require_csrf();
}

$allowed_sections = ['main', 'livestock', 'add_species', 'edit_species', 'inventory', 'add_inv_cat', 'sales', 'add_prod_cat'];
$allowed_option_types = ['stock_category', 'produce_category'];

// 1. ADD NEW SPECIES (From Dedicated Page)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_species'])) {
    $type = 'animal_species';
    $val = trim((string) ($_POST['option_value'] ?? ''));
    $limit = max(0, (int) ($_POST['limit'] ?? 0));

    if ($val !== '') {
        try {
            $pdo->beginTransaction();
            $chk = $pdo->prepare("SELECT id FROM system_options WHERE option_type = ? AND option_value = ?");
            $chk->execute([$type, $val]);

            if ($chk->rowCount() == 0) {
                $pdo->prepare("INSERT INTO system_options (option_type, option_value) VALUES (?, ?)")->execute([$type, $val]);
                $pdo->prepare("INSERT INTO species_limits (species, min_threshold) VALUES (?, ?)")->execute([$val, $limit]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo "<script>alert('Error: The species could not be saved. Please try again.');</script>";
        }
    }
    echo "<script>window.location.href='?page=settings&section=livestock';</script>";
    exit;
}

// 2. DELETE SPECIES (POST only)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_species'])) {
    $species = trim((string) ($_POST['species'] ?? ''));
    if ($species !== '') {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM system_options WHERE option_type='animal_species' AND option_value = ?")->execute([$species]);
            $pdo->prepare("DELETE FROM species_limits WHERE species = ?")->execute([$species]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo "<script>alert('Error: The species could not be deleted. Please try again.');</script>";
        }
    }
    echo "<script>window.location.href='?page=settings&section=livestock';</script>";
    exit;
}

// 3. EDIT SPECIES
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_species_data'])) {
    $old_name = trim((string) ($_POST['original_name'] ?? ''));
    $new_name = trim((string) ($_POST['species_name'] ?? ''));
    $new_limit = max(0, (int) ($_POST['min_threshold'] ?? 0));

    if ($old_name === '' || $new_name === '') {
        echo "<script>alert('Error: Species name is required.');</script>";
    } else {
        try {
            $exists = $pdo->prepare("SELECT species FROM species_limits WHERE species = ? AND species != ?");
            $exists->execute([$new_name, $old_name]);
            if ($old_name !== $new_name && $exists->rowCount() > 0) {
                echo "<script>alert('Error: A species with that name already exists.');</script>";
            } else {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE species_limits SET species = ?, min_threshold = ? WHERE species = ?")->execute([$new_name, $new_limit, $old_name]);
                $pdo->prepare("UPDATE system_options SET option_value = ? WHERE option_type='animal_species' AND option_value = ?")->execute([$new_name, $old_name]);

                if ($old_name !== $new_name) {
                    $pdo->prepare("UPDATE animals SET species = ? WHERE species = ?")->execute([$new_name, $old_name]);
                }
                $pdo->commit();
                echo "<script>window.location.href='?page=settings&section=livestock';</script>";
                exit;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo "<script>alert('Error: The species could not be updated. Please try again.');</script>";
        }
    }
}

// 4. GENERIC ADD (From Dedicated Pages)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_generic_option'])) {
    $option_type = (string) ($_POST['option_type'] ?? '');
    $option_value = trim((string) ($_POST['option_value'] ?? ''));
    $section_redirect = (string) ($_POST['section_redirect'] ?? '');

    if (in_array($option_type, $allowed_option_types, true) && $option_value !== '') {
        $pdo->prepare("INSERT INTO system_options (option_type, option_value) VALUES (?, ?)")->execute([$option_type, $option_value]);
    }
    $target = in_array($section_redirect, $allowed_sections, true) ? $section_redirect : 'main';
    echo "<script>window.location.href='?page=settings&section=" . $target . "';</script>";
    exit;
}

// 5. GENERIC DELETE (POST only)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_opt'])) {
    $delete_id = (int) ($_POST['delete_opt'] ?? 0);
    if ($delete_id > 0) {
        $pdo->prepare("DELETE FROM system_options WHERE id = ?")->execute([$delete_id]);
    }
    $section = (string) ($_POST['section'] ?? 'main');
    $target = in_array($section, $allowed_sections, true) ? $section : 'main';
    echo "<script>window.location.href='?page=settings&section=" . $target . "';</script>";
    exit;
}

// FETCH OPTIONS
$opts = $pdo->query("SELECT option_type, id, option_value FROM system_options ORDER BY option_value ASC")->fetchAll(PDO::FETCH_GROUP);
function get_opts($data, $key) { return isset($data[$key]) ? $data[$key] : []; }

$section = isset($_GET['section']) && is_string($_GET['section']) && in_array($_GET['section'], $allowed_sections, true) ? $_GET['section'] : 'main';
?>

<style>
    .setting-box { transition: transform 0.2s; cursor: pointer; text-decoration: none; display: block; color: inherit; }
    .setting-box:hover { transform: translateY(-5px); background: rgba(255,255,255,0.02); }
    .set-row { display: flex; justify-content: space-between; align-items: center; padding: 12px; border-bottom: 1px solid rgba(255,255,255,0.05); }
    .set-row:last-child { border-bottom: none; }
</style>

<?php if ($section == 'main'): ?>

    <div class="form-header"><h2>⚙️ Settings</h2></div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px;">
        <a href="?page=settings&section=inventory" class="card setting-box" style="border-top: 3px solid #FF9800;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;"><h3 style="color:#FF9800; margin:0;">📦 Inventory Categories</h3><i class="fas fa-arrow-right" style="color:#555;"></i></div><p style="color:#aaa; font-size:0.9rem;">Manage groups like Feeds, Meds.</p></a>
        <a href="?page=settings&section=livestock" class="card setting-box" style="border-top: 3px solid #2196F3;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;"><h3 style="color:#2196F3; margin:0;">🐄 Livestock Species</h3><i class="fas fa-arrow-right" style="color:#555;"></i></div><p style="color:#aaa; font-size:0.9rem;">Manage Species & Alert Limits.</p></a>
        <a href="?page=settings&section=sales" class="card setting-box" style="border-top: 3px solid #4CAF50;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;"><h3 style="color:#4CAF50; margin:0;">💰 Produce Categories</h3><i class="fas fa-arrow-right" style="color:#555;"></i></div><p style="color:#aaa; font-size:0.9rem;">Manage groups like Dairy, Crops.</p></a>
    </div>

<?php elseif ($section == 'livestock'): ?>
    <?php $limits = $pdo->query("SELECT * FROM species_limits ORDER BY species ASC")->fetchAll(); ?>
    <div class="form-container" style="max-width: 900px;">

        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <div style="display:flex; align-items:center;">
                <a href="?page=settings" style="text-decoration:none; color:#ccc; margin-right:15px; font-size:1rem;"><i class="fas fa-arrow-left"></i> Back</a>
                <h2 style="margin:0;">🐄 Livestock</h2>
            </div>
            <a href="?page=settings&section=add_species" style="background:#4CAF50; color:white; padding:10px 20px; text-decoration:none; border-radius:5px; font-weight:bold;">+ Add</a>
        </div>

        <div class="card" style="text-align:left; border-top: 3px solid #2196F3;">
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Species Name</th><th>Low Alert Limit</th><th style="text-align:right;">Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($limits as $l): ?>
                        <tr><td style="font-weight:bold;"><?php echo escape($l['species']); ?></td><td><span class="badge badge-orange"><?php echo (int) $l['min_threshold']; ?> Head(s)</span></td><td style="text-align:right;"><a href="?page=settings&section=edit_species&species=<?php echo urlencode($l['species']); ?>" class="badge badge-blue" style="text-decoration:none; margin-right:10px;">Edit ✏️</a><form method="POST" style="display:inline;" onsubmit="return confirm(<?php echo escape(json_encode('Delete ' . $l['species'] . '?', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?>)"><?php echo csrf_field(); ?><input type="hidden" name="species" value="<?php echo escape($l['species']); ?>"><button type="submit" name="delete_species" value="1" title="Delete" style="background:none; border:none; padding:0; cursor:pointer; color:#ff4b4b;"><i class="fas fa-trash"></i></button></form></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($section == 'add_species'): ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=settings&section=livestock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a><h2>Add New Species</h2></div>
        <div class="card" style="text-align:left; border-top: 3px solid #4CAF50;">
            <form method="POST">
                <?php echo csrf_field(); ?>
                <label style="color:#aaa;">Species Name</label>
                <input type="text" name="option_value" placeholder="e.g. Duck" maxlength="100" required>
                <label style="color:#aaa;">Low Stock Alert Limit</label>
                <input type="number" min="0" name="limit" placeholder="e.g. 5" value="5" required>
                <button type="submit" name="add_species" style="background:#4CAF50; width:100%; margin-top:20px;">+ Create Species</button>
            </form>
        </div>
    </div>

<?php elseif ($section == 'edit_species'):
    $s = isset($_GET['species']) ? urldecode((string) $_GET['species']) : '';
    $curr = $pdo->prepare("SELECT * FROM species_limits WHERE species=?");
    $curr->execute([$s]);
    $c = $curr->fetch();
    if (!$c) {
        echo '<div class="form-container"><div class="form-header"><a href="?page=settings&section=livestock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a><h2>Edit Species</h2></div><div class="card"><p style="color:#aaa;">Species not found.</p></div></div>';
    } else { ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=settings&section=livestock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a><h2>Edit Species</h2></div>
        <div class="card" style="text-align:left; border-top: 3px solid #2196F3;">
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="original_name" value="<?php echo escape($c['species']); ?>">
                <input type="hidden" name="update_species_data" value="1">
                <label style="color:#aaa;">Species Name</label><input type="text" name="species_name" maxlength="100" value="<?php echo escape($c['species']); ?>" required><p style="font-size:0.8rem; color:#666; margin-bottom:15px;">⚠️ Renaming will update all existing animal records.</p>
                <label style="color:#aaa;">Low Stock Alert Limit</label><input type="number" min="0" name="min_threshold" value="<?php echo (int) $c['min_threshold']; ?>" required>
                <button type="submit" style="background:#2196F3; width:100%; margin-top:20px;">Save Changes</button>
            </form>
        </div>
    </div>
    <?php } ?>

<?php elseif ($section == 'inventory'): ?>
    <div class="form-container" style="max-width: 800px;">

        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <div style="display:flex; align-items:center;">
                <a href="?page=settings" style="text-decoration:none; color:#ccc; margin-right:15px; font-size:1rem;"><i class="fas fa-arrow-left"></i> Back</a>
                <h2 style="margin:0;">📦 Inventory</h2>
            </div>
            <a href="?page=settings&section=add_inv_cat" style="background:#4CAF50; color:white; padding:10px 20px; text-decoration:none; border-radius:5px; font-weight:bold;">+ Add</a>
        </div>

        <div class="card" style="text-align:left; border-top: 3px solid #FF9800;">
            <div style="max-height: 400px; overflow-y:auto;">
                <?php foreach(get_opts($opts, 'stock_category') as $o): ?><div class="set-row"><span><?php echo escape($o['option_value']); ?></span><form method="POST" style="display:inline;" onsubmit="return confirm('Delete?')"><?php echo csrf_field(); ?><input type="hidden" name="section" value="inventory"><button type="submit" name="delete_opt" value="<?php echo (int) $o['id']; ?>" style="background:none; border:none; padding:0; cursor:pointer; color:#ff4b4b;"><i class="fas fa-trash"></i> Delete</button></form></div><?php endforeach; ?>
            </div>
        </div>
    </div>

<?php elseif ($section == 'add_inv_cat'): ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=settings&section=inventory" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a><h2>Add Inventory Category</h2></div>
        <div class="card" style="text-align:left; border-top: 3px solid #FF9800;">
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="section_redirect" value="inventory"><input type="hidden" name="option_type" value="stock_category">
                <label style="color:#aaa;">Category Name</label><input type="text" name="option_value" placeholder="e.g. Tools" maxlength="100" required>
                <button type="submit" name="add_generic_option" style="background:#FF9800; width:100%; margin-top:20px;">+ Create Category</button>
            </form>
        </div>
    </div>

<?php elseif ($section == 'sales'): ?>
    <div class="form-container" style="max-width: 800px;">

        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <div style="display:flex; align-items:center;">
                <a href="?page=settings" style="text-decoration:none; color:#ccc; margin-right:15px; font-size:1rem;"><i class="fas fa-arrow-left"></i> Back</a>
                <h2 style="margin:0;">💰 Produce</h2>
            </div>
            <a href="?page=settings&section=add_prod_cat" style="background:#4CAF50; color:white; padding:10px 20px; text-decoration:none; border-radius:5px; font-weight:bold;">+ Add</a>
        </div>

        <div class="card" style="text-align:left; border-top: 3px solid #4CAF50;">
            <div style="max-height: 400px; overflow-y:auto;">
                <?php foreach(get_opts($opts, 'produce_category') as $o): ?><div class="set-row"><span><?php echo escape($o['option_value']); ?></span><form method="POST" style="display:inline;" onsubmit="return confirm('Delete?')"><?php echo csrf_field(); ?><input type="hidden" name="section" value="sales"><button type="submit" name="delete_opt" value="<?php echo (int) $o['id']; ?>" style="background:none; border:none; padding:0; cursor:pointer; color:#ff4b4b;"><i class="fas fa-trash"></i> Delete</button></form></div><?php endforeach; ?>
            </div>
        </div>
    </div>

<?php elseif ($section == 'add_prod_cat'): ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=settings&section=sales" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a><h2>Add Produce Category</h2></div>
        <div class="card" style="text-align:left; border-top: 3px solid #4CAF50;">
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="section_redirect" value="sales"><input type="hidden" name="option_type" value="produce_category">
                <label style="color:#aaa;">Category Name</label><input type="text" name="option_value" placeholder="e.g. Fruits" maxlength="100" required>
                <button type="submit" name="add_generic_option" style="background:#4CAF50; width:100%; margin-top:20px;">+ Create Category</button>
            </form>
        </div>
    </div>

<?php endif; ?>
