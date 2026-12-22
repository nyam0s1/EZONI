<?php

/**
 * STOCK VIEW - FINAL POLISHED (WITH MEMORY)
 * - Feature: "Add Item" has live Cost Calculator.
 * - Feature: "Restock" remembers the Last Purchase Price automatically.
 * - Feature: "Restock" has Smart Source Toggle (Purchase vs Harvest).
 * - Reporting: All costs appear in Daily Reports.
 */

// --- BACKEND LOGIC ---

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ezoni_require_csrf();
}

// 1. ADD NEW ITEM (With Cost Logic)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_stock'])) {
    $threshold = (isset($_POST['min_threshold']) && $_POST['min_threshold'] !== '') ? (int) $_POST['min_threshold'] : 10;
    $name = trim((string) ($_POST['name'] ?? ''));
    $unit = trim((string) ($_POST['unit'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? ''));
    $qty = isset($_POST['quantity']) && is_numeric($_POST['quantity']) ? (float) $_POST['quantity'] : 0.0;
    $unit_cost = isset($_POST['unit_cost']) && is_numeric($_POST['unit_cost']) ? (float) $_POST['unit_cost'] : 0.0;

    if ($name === '' || $unit === '' || $category === '') {
        echo "<script>alert('Error: Name, unit and category are required.');</script>";
    } elseif ($qty <= 0 || $unit_cost < 0 || $threshold < 0) {
        echo "<script>alert('Error: Enter a positive quantity and non-negative cost/alert level.');</script>";
    } else {
        $total_cost = $qty * $unit_cost;
        try {
            $pdo->beginTransaction();

            $id = ezoniInsertAndGetId(
                $pdo,
                "INSERT INTO stock (name, quantity, unit, category, min_threshold) VALUES (?, ?, ?, ?, ?)",
                [$name, $qty, $unit, $category, $threshold]
            );

            // Log creation
            $pdo->prepare("INSERT INTO stock_logs (item_id, item_name, action_type, quantity, unit, unit_cost, total_cost, performed_by) VALUES (?, ?, 'Created', ?, ?, ?, ?, ?)")
                ->execute([$id, $name, $qty, $unit, $unit_cost, $total_cost, $_SESSION['username']]);

            $pdo->commit();
            echo "<script>window.location.href='?page=stock';</script>";
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo "<script>alert('Error: The item could not be saved. Please try again.');</script>";
        }
    }
}

// 2. EDIT ITEM (admin only)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['edit_stock']) && ($_SESSION['role'] ?? '') === 'admin') {
    $id = (int) ($_POST['id'] ?? 0);
    $name = trim((string) ($_POST['name'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? ''));
    $unit = trim((string) ($_POST['unit'] ?? ''));
    $threshold = (int) ($_POST['min_threshold'] ?? 0);

    if ($id < 1 || $name === '' || $unit === '' || $category === '' || $threshold < 0) {
        echo "<script>alert('Error: Enter a valid name, unit, category and alert level.');</script>";
    } else {
        $pdo->prepare("UPDATE stock SET name = ?, category = ?, unit = ?, min_threshold = ? WHERE id = ?")
            ->execute([$name, $category, $unit, $threshold, $id]);
        echo "<script>window.location.href='?page=stock';</script>";
        exit;
    }
}

// 3. SUBMIT RESTOCK
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_restock'])) {
    $id = (int) ($_POST['id'] ?? 0);
    $qty = isset($_POST['quantity']) && is_numeric($_POST['quantity']) ? (float) $_POST['quantity'] : 0.0;
    $source = (string) ($_POST['source_type'] ?? 'purchase');

    $item_stmt = $pdo->prepare("SELECT * FROM stock WHERE id = ?");
    $item_stmt->execute([$id]);
    $item = $item_stmt->fetch();

    if (!$item) {
        echo "<script>alert('Error: Item not found.');</script>";
    } elseif (!in_array($source, ['purchase', 'harvest'], true)) {
        echo "<script>alert('Error: Invalid restock source.');</script>";
    } elseif ($qty <= 0) {
        echo "<script>alert('Error: Quantity must be greater than zero.');</script>";
    } else {
        if ($source === 'harvest') {
            // Harvest: Total is manual, Unit Cost is calculated
            $total = isset($_POST['total_cost_input']) && is_numeric($_POST['total_cost_input']) ? (float) $_POST['total_cost_input'] : 0.0;
            $cost = $total / $qty;
            $action_label = 'Harvested';
        } else {
            // Purchase: Unit Cost is manual, Total is calculated
            $cost = isset($_POST['unit_cost_input']) && is_numeric($_POST['unit_cost_input']) ? (float) $_POST['unit_cost_input'] : 0.0;
            $total = $qty * $cost;
            $action_label = 'Restocked';
        }

        if ($cost < 0 || $total < 0) {
            echo "<script>alert('Error: Cost cannot be negative.');</script>";
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE stock SET quantity = quantity + ? WHERE id = ?")->execute([$qty, $id]);
                $pdo->prepare("INSERT INTO stock_logs (item_id, item_name, action_type, quantity, unit, unit_cost, total_cost, performed_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$item['id'], $item['name'], $action_label, $qty, $item['unit'], $cost, $total, $_SESSION['username']]);
                $pdo->commit();
                echo "<script>window.location.href='?page=stock';</script>";
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                echo "<script>alert('Error: The restock could not be saved. Please try again.');</script>";
            }
        }
    }
}

// 4. USE ITEM
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_use'])) {
    $id = (int) ($_POST['id'] ?? 0);
    $qty = isset($_POST['quantity']) && is_numeric($_POST['quantity']) ? (float) $_POST['quantity'] : 0.0;

    $item_stmt = $pdo->prepare("SELECT * FROM stock WHERE id = ?");
    $item_stmt->execute([$id]);
    $item = $item_stmt->fetch();
    $curr = $item ? (float) $item['quantity'] : 0.0;

    if (!$item) {
        echo "<script>alert('Error: Item not found.');</script>";
    } elseif ($qty <= 0) {
        echo "<script>alert('Error: Enter a quantity greater than zero.');</script>";
    } elseif ($curr < $qty) {
        echo "<script>alert('Error: Not enough stock!');</script>";
    } else {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE stock SET quantity = quantity - ? WHERE id = ?")->execute([$qty, $item['id']]);
            $pdo->prepare("INSERT INTO stock_logs (item_id, item_name, action_type, quantity, unit, performed_by) VALUES (?, ?, 'Used', ?, ?, ?)")
                ->execute([$item['id'], $item['name'], $qty, $item['unit'], $_SESSION['username']]);
            $pdo->commit();
            echo "<script>window.location.href='?page=stock';</script>";
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo "<script>alert('Error: The usage could not be recorded. Please try again.');</script>";
        }
    }
}

// 5. DELETE ITEM (POST only)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_stock'])) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0) {
        $pdo->prepare("DELETE FROM stock WHERE id = ?")->execute([$id]);
    }
    echo "<script>window.location.href='?page=stock';</script>";
    exit;
}

// --- FETCH DATA ---
$cats = $pdo->query("SELECT option_value FROM system_options WHERE option_type = 'stock_category' ORDER BY option_value ASC")->fetchAll(PDO::FETCH_COLUMN);
$units = $pdo->query("SELECT DISTINCT unit FROM stock WHERE unit != '' ORDER BY unit ASC")->fetchAll(PDO::FETCH_COLUMN);

$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : 'list';
?>

<?php if ($action == 'add' || ($action == 'edit' && isset($_GET['id']) && $_SESSION['role'] == 'admin')):
    $is_edit = ($action == 'edit');
    $item = null;
    if ($is_edit) {
        $item_stmt = $pdo->prepare("SELECT * FROM stock WHERE id = ?");
        $item_stmt->execute([(int) $_GET['id']]);
        $item = $item_stmt->fetch();
    }
    $pre_cat = isset($_GET['pre_cat']) ? trim(urldecode((string) $_GET['pre_cat'])) : '';
?>
    <?php if ($is_edit && !$item): ?>
        <div class="form-container">
            <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
                <h2>Edit Item</h2>
            </div>
            <div class="card"><p style="color:#aaa;">Item not found.</p></div>
        </div>
    <?php else: ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
            <h2><?php echo $is_edit ? 'Edit Item' : 'Add Inventory'; ?></h2>
        </div>
        <div class="card" style="text-align:left; border-top: 3px solid #4CAF50;">
            <form method="POST" style="display:flex; flex-direction:column; gap:15px;">
                <?php echo csrf_field(); ?>
                <?php if ($is_edit): ?><input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>"><?php endif; ?>

                <label style="color:#aaa;">Item Name</label>
                <input type="text" name="name" value="<?php echo $is_edit ? escape($item['name']) : ''; ?>" maxlength="100" placeholder="Item Name" required>

                <div style="display:flex; gap:10px;">
                    <div style="flex:1;">
                        <label style="color:#aaa;">Quantity</label>
                        <input type="number" step="0.01" min="0" name="quantity" id="init_qty" value="<?php echo $is_edit ? escape($item['quantity']) : ''; ?>" placeholder="Qty" required <?php echo $is_edit ? 'readonly style="opacity:0.6"' : ''; ?> oninput="calcInitTotal()">
                    </div>
                    <div style="flex:1;">
                        <label style="color:#aaa;">Unit</label>
                        <input type="text" name="unit" list="unit_list" maxlength="50" value="<?php echo $is_edit ? escape($item['unit']) : ''; ?>" placeholder="e.g. kg" required>
                        <datalist id="unit_list"><?php foreach ($units as $u): ?><option value="<?php echo escape($u); ?>"><?php endforeach; ?></datalist>
                    </div>
                </div>

                <?php if (!$is_edit): ?>
                    <div style="display:flex; gap:10px;">
                        <div style="flex:1;">
                            <label style="color:#aaa;">Cost per Unit</label>
                            <input type="number" step="0.01" min="0" name="unit_cost" id="init_cost" placeholder="Price/Unit" required oninput="calcInitTotal()">
                        </div>
                        <div style="flex:1; display:flex; align-items:center; justify-content:center; background:rgba(0,0,0,0.2); border-radius:5px; flex-direction:column;">
                            <span style="font-size:0.8rem; color:#aaa;">Total Value</span>
                            <strong style="color:#ff4b4b; font-size:1.2rem;">Ksh <span id="init_total">0.00</span></strong>
                        </div>
                    </div>
                <?php endif; ?>

                <div style="flex:1;">
                    <label style="color:#aaa;">Low Stock Warning Level</label>
                    <input type="number" min="0" name="min_threshold" value="<?php echo $is_edit ? (int) $item['min_threshold'] : '10'; ?>" placeholder="Alert me when below..." required>
                </div>

                <label style="color:#aaa;">Category</label>
                <select name="category" required style="padding:10px; background:rgba(0,0,0,0.4); color:white; border:1px solid #555; border-radius:5px;">
                    <option value="">-- Select Category --</option>
                    <?php foreach ($cats as $c): ?>
                        <?php $selected = '';
                        if ($is_edit && $item['category'] == $c) $selected = 'selected';
                        elseif (!$is_edit && strcasecmp(trim($c), $pre_cat) == 0) $selected = 'selected'; ?>
                        <option value="<?php echo escape($c); ?>" <?php echo $selected; ?>><?php echo escape($c); ?></option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" name="<?php echo $is_edit ? 'edit_stock' : 'add_stock'; ?>" style="background:#4CAF50;">
                    <?php echo $is_edit ? 'Update Details' : 'Save Item'; ?>
                </button>
            </form>
        </div>
        <script>
            function calcInitTotal() {
                const qty = parseFloat(document.getElementById('init_qty').value) || 0;
                const cost = parseFloat(document.getElementById('init_cost').value) || 0;
                const total = qty * cost;
                document.getElementById('init_total').innerText = total.toFixed(2);
            }
        </script>
    </div>
    <?php endif; ?>

<?php elseif ($action == 'restock' && isset($_GET['id'])):
    $i = $pdo->prepare("SELECT * FROM stock WHERE id = ?");
    $i->execute([(int) $_GET['id']]);
    $item = $i->fetch();

    $prefill_price = '';
    if ($item) {
        // FETCH LAST KNOWN PRICE (Logic added here)
        $stmt_price = $pdo->prepare("SELECT unit_cost FROM stock_logs WHERE item_id = ? AND unit_cost > 0 ORDER BY id DESC LIMIT 1");
        $stmt_price->execute([$item['id']]);
        $last_price = $stmt_price->fetchColumn();
        $prefill_price = $last_price ? $last_price : '';
    }
    ?>
    <?php if (!$item): ?>
        <div class="form-container">
            <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
                <h2>Add Inventory</h2>
            </div>
            <div class="card"><p style="color:#aaa;">Item not found.</p></div>
        </div>
    <?php else: ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
            <h2>Add Inventory</h2>
        </div>
        <div class="card" style="text-align:left; border-top: 3px solid #4CAF50;">
            <h3 style="margin:0; margin-bottom:15px;"><?php echo escape($item['name']); ?></h3>

            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>">

                <div style="margin-bottom:20px; background:#2c3e50; padding:10px; border-radius:8px; display:flex; gap:10px;">
                    <label style="flex:1; cursor:pointer;">
                        <input type="radio" name="source_type" value="purchase" checked onchange="toggleSource()" style="margin-right:5px;">
                        🛒 Purchase (Buy)
                    </label>
                    <label style="flex:1; cursor:pointer;">
                        <input type="radio" name="source_type" value="harvest" onchange="toggleSource()" style="margin-right:5px;">
                        🌾 Harvest (Create)
                    </label>
                </div>

                <div style="display:flex; gap:15px; margin-bottom:15px;">
                    <div style="flex:1;">
                        <label style="display:block; margin-bottom:5px; color:#ccc;">Add Quantity</label>
                        <input type="number" step="0.01" min="0.01" name="quantity" id="qty" placeholder="0" required oninput="calcCost()">
                    </div>

                    <div style="flex:1;">
                        <label id="cost_label" style="display:block; margin-bottom:5px; color:#ccc;">Cost per Unit</label>

                        <input type="number" step="0.01" min="0" name="unit_cost_input" id="unit_cost_input"
                            value="<?php echo escape($prefill_price); ?>"
                            placeholder="Price per item" oninput="calcCost()">

                        <input type="number" step="0.01" min="0" name="total_cost_input" id="total_cost_input" placeholder="Total Expense" style="display:none;" oninput="calcCost()">
                    </div>
                </div>

                <div style="background:rgba(0,0,0,0.3); padding:15px; border-radius:5px; margin-bottom:20px; text-align:center;">
                    <span id="summary_text" style="color:#aaa;">Total Expense:</span>
                    <strong style="color:#ff4b4b; font-size:1.5rem;">Ksh <span id="display_total">0.00</span></strong>
                    <div id="unit_summary" style="font-size:0.9rem; color:#4CAF50; display:none;">
                        (approx Ksh <span id="calc_unit_cost">0.00</span> / unit)
                    </div>
                </div>

                <button type="submit" name="submit_restock" style="background:#4CAF50; width:100%;">+ Confirm Add</button>
            </form>
        </div>

        <script>
            function toggleSource() {
                const isHarvest = document.querySelector('input[name="source_type"][value="harvest"]').checked;

                document.getElementById('unit_cost_input').style.display = isHarvest ? 'none' : 'block';
                document.getElementById('total_cost_input').style.display = isHarvest ? 'block' : 'none';
                document.getElementById('cost_label').innerText = isHarvest ? 'Total Production Cost' : 'Cost per Unit';
                document.getElementById('summary_text').innerText = isHarvest ? 'Recorded Value:' : 'Total Expense:';

                // IMPORTANT: Removed line that clears unit_cost_input so the prefilled price stays
                document.getElementById('total_cost_input').value = '';
                document.getElementById('display_total').innerText = '0.00';

                calcCost();
            }

            function calcCost() {
                const qty = parseFloat(document.getElementById('qty').value) || 0;
                const isHarvest = document.querySelector('input[name="source_type"][value="harvest"]').checked;

                if (isHarvest) {
                    const total = parseFloat(document.getElementById('total_cost_input').value) || 0;
                    document.getElementById('display_total').innerText = total.toFixed(2);
                    if (qty > 0) {
                        document.getElementById('unit_summary').style.display = 'block';
                        document.getElementById('calc_unit_cost').innerText = (total / qty).toFixed(2);
                    } else {
                        document.getElementById('unit_summary').style.display = 'none';
                    }
                } else {
                    const unitCost = parseFloat(document.getElementById('unit_cost_input').value) || 0;
                    const total = qty * unitCost;
                    document.getElementById('display_total').innerText = total.toFixed(2);
                    document.getElementById('unit_summary').style.display = 'none';
                }
            }
        </script>
    </div>
    <?php endif; ?>

<?php elseif ($action == 'use' && isset($_GET['id'])):
    $i = $pdo->prepare("SELECT * FROM stock WHERE id = ?");
    $i->execute([(int) $_GET['id']]);
    $item = $i->fetch();
    ?>
    <?php if (!$item): ?>
        <div class="form-container">
            <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
                <h2>Record Usage</h2>
            </div>
            <div class="card"><p style="color:#aaa;">Item not found.</p></div>
        </div>
    <?php else: ?>
    <div class="form-container">
        <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
            <h2>Record Usage</h2>
        </div>
        <div class="card" style="text-align:left; border-top: 3px solid #ff4b4b;">
            <h3 style="margin-bottom:5px;"><?php echo escape($item['name']); ?></h3>
            <p style="color:#aaa; margin-bottom:20px;">Available: <strong><?php echo escape($item['quantity']) . ' ' . escape($item['unit']); ?></strong></p>

            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>">

                <label style="display:block; margin-bottom:5px; color:#ccc;">Quantity Used / Removed</label>
                <input type="number" step="0.01" min="0.01" name="quantity" placeholder="0.00" required style="margin-bottom:20px; font-size:1.2rem;">

                <button type="submit" name="submit_use" style="background:#ff4b4b; width:100%;">- Confirm Usage</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

<?php elseif ($action == 'report'): ?>
    <?php
    $today = date('Y-m-d');
    $records_stmt = $pdo->prepare("SELECT * FROM stock_logs WHERE DATE(log_date) = ? ORDER BY id DESC");
    $records_stmt->execute([$today]);
    $records = $records_stmt->fetchAll();
    ?>
    <div class="form-container" style="max-width:800px;">
        <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
            <h2>Stock Activity: Today</h2>
        </div>
        <div class="card" style="text-align:left;">
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Time</th>
                            <th>Item</th>
                            <th>Action</th>
                            <th>Qty</th>
                            <th>Cost</th>
                            <th>User</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($records as $r): ?>
                            <tr>
                                <td data-label="Time" style="color:#888;"><?php echo date('H:i', strtotime($r['log_date'])); ?></td>
                                <td data-label="Item"><?php echo escape($r['item_name']); ?></td>
                                <td data-label="Action">
                                    <span class="badge <?php echo ($r['action_type'] == 'Restocked' || $r['action_type'] == 'Created' || $r['action_type'] == 'Harvested') ? 'badge-green' : 'badge-red'; ?>">
                                        <?php echo escape($r['action_type']); ?>
                                    </span>
                                </td>
                                <td data-label="Qty"><strong><?php echo escape($r['quantity']) . ' ' . escape($r['unit']); ?></strong></td>
                                <td data-label="Cost">
                                    <?php echo ($r['total_cost'] > 0) ? '<span style="color:#ff4b4b">-' . escape($r['total_cost']) . '</span>' : '-'; ?>
                                </td>
                                <td data-label="User"><?php echo escape($r['performed_by']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($action == 'history' && isset($_GET['id'])): ?>
    <?php
    $n = $pdo->prepare("SELECT name FROM stock WHERE id = ?");
    $n->execute([(int) $_GET['id']]);
    $name = $n->fetchColumn();
    $logs = $pdo->prepare("SELECT * FROM stock_logs WHERE item_id = ? ORDER BY id DESC");
    $logs->execute([(int) $_GET['id']]);
    $history = $logs->fetchAll();
    ?>
    <div class="form-container" style="max-width:800px;">
        <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
            <h2>History: <?php echo $name !== false ? escape($name) : 'Item not found'; ?></h2>
        </div>
        <div class="card" style="text-align:left;">
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Action</th>
                            <th>Qty</th>
                            <th>Cost</th>
                            <th>User</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td data-label="Date" style="color:#888;"><?php echo date('d M Y, H:i', strtotime($h['log_date'])); ?></td>
                                <td data-label="Action">
                                    <span class="badge <?php echo ($h['action_type'] == 'Restocked' || $h['action_type'] == 'Created' || $h['action_type'] == 'Harvested') ? 'badge-green' : 'badge-red'; ?>">
                                        <?php echo escape($h['action_type']); ?>
                                    </span>
                                </td>
                                <td data-label="Qty"><strong><?php echo escape($h['quantity']) . ' ' . escape($h['unit']); ?></strong></td>
                                <td data-label="Cost"><?php echo ($h['total_cost'] > 0) ? escape($h['total_cost']) : '-'; ?></td>
                                <td data-label="User"><?php echo escape($h['performed_by']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($action == 'low_stock'): ?>
    <?php
    $low_items = $pdo->query("SELECT * FROM stock WHERE quantity <= min_threshold ORDER BY quantity ASC")->fetchAll();
    ?>
    <div class="form-container" style="max-width: 800px;">
        <div class="form-header"><a href="?page=stock" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
            <h2 style="color:#ff4b4b;">⚠️ Low Stock Report</h2>
        </div>
        <div class="card" style="border-top: 3px solid #ff4b4b;">
            <p style="color:#aaa; margin-bottom:15px;">Inventory items requiring restocking:</p>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Category</th>
                            <th>Current Qty</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($low_items as $item): ?>
                            <tr>
                                <td data-label="Item"><strong><?php echo escape($item['name']); ?></strong></td>
                                <td data-label="Category"><span class="badge badge-blue"><?php echo escape($item['category']); ?></span></td>
                                <td data-label="Qty"><span style="color:#ff4b4b; font-weight:bold;"><?php echo escape($item['quantity']) . ' ' . escape($item['unit']); ?></span></td>
                                <td data-label="Action" style="text-align:right;">
                                    <a href="?page=stock&action=restock&id=<?php echo (int) $item['id']; ?>" class="badge badge-green" style="text-decoration:none;">Restock 📥</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($low_items)): ?>
                            <tr>
                                <td colspan="4" style="text-align:center; padding:30px; color:#4CAF50;">✅ All stock levels are healthy!</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php else: ?>
    <?php
    $low_stock = (int) $pdo->query("SELECT COUNT(*) FROM stock WHERE quantity <= min_threshold")->fetchColumn();
    $today = date('Y-m-d');
    $act_stmt = $pdo->prepare("SELECT COUNT(*) FROM stock_logs WHERE DATE(log_date) = ?");
    $act_stmt->execute([$today]);
    $act_today = (int) $act_stmt->fetchColumn();
    $items = $pdo->query("SELECT * FROM stock ORDER BY id DESC")->fetchAll();
    ?>

    <div class="metrics-grid">
        <a href="?page=stock&action=report" style="text-decoration:none;">
            <div class="metric-card" style="border-left:4px solid #2196F3;">
                <h4>Activity Today</h4>
                <div class="value" style="color:#2196F3;"><?php echo $act_today; ?> <small>actions</small></div>
                <div class="sub-text">Click for report</div>
            </div>
        </a>

        <a href="?page=stock&action=low_stock" style="text-decoration:none; color:inherit;">
            <div class="metric-card" style="border-left:4px solid #FF9800; cursor:pointer;">
                <h4>Low Stock</h4>
                <div class="value" style="<?php echo ($low_stock > 0) ? 'color:#FF9800' : ''; ?>"><?php echo $low_stock; ?></div>
                <div class="sub-text">Items needing attention</div>
            </div>
        </a>
    </div>

    <div class="list-header" style="display: flex; justify-content: space-between; align-items: center;">
        <h2>📦 Stock Inventory</h2>
        <a href="?page=stock&action=add" style="background:#4CAF50; color:white; padding:8px 15px; text-decoration:none; border-radius:5px;">+ Add Item</a>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Qty</th>
                        <th>Category</th>
                        <th style="text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td data-label="Name"><?php echo escape($item['name']); ?></td>
                            <td data-label="Quantity">
                                <span style="font-weight:bold; color:<?php echo ($item['quantity'] <= $item['min_threshold']) ? '#FF9800' : '#4CAF50'; ?>;">
                                    <?php echo escape($item['quantity']) . ' ' . escape($item['unit']); ?>
                                </span>
                            </td>
                            <td data-label="Category"><span class="badge" style="background:#444;"><?php echo escape($item['category']); ?></span></td>
                            <td data-label="Actions" style="text-align:right;">
                                <?php if ($_SESSION['role'] == 'admin'): ?>
                                    <a href="?page=stock&action=edit&id=<?php echo (int) $item['id']; ?>" class="badge badge-blue" style="text-decoration:none; margin-right:5px;">Edit ✏️</a>
                                <?php endif; ?>
                                <a href="?page=stock&action=restock&id=<?php echo (int) $item['id']; ?>" class="badge badge-green" style="text-decoration:none; margin-right:5px;">Restock 📥</a>
                                <a href="?page=stock&action=use&id=<?php echo (int) $item['id']; ?>" class="badge badge-red" style="text-decoration:none; margin-right:10px;">Use 📉</a>
                                <a href="?page=stock&action=history&id=<?php echo (int) $item['id']; ?>" style="color:#ccc; margin-right:10px;" title="History"><i class="fas fa-history"></i></a>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this item?');">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>">
                                    <button type="submit" name="delete_stock" value="1" title="Delete" style="background:none; border:none; padding:0; cursor:pointer; color:#ff4b4b;"><i class="fas fa-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
