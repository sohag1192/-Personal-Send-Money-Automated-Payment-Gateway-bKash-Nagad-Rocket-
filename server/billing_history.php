<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

requireAuth();
$currentUser = getCurrentUser();

$pdo = getDbConnection();

// Fetch sample or selected client (default to 913 from screenshots)
$clientId = isset($_GET['client_id']) ? (int)$_GET['client_id'] : 913;

$clientStmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
$clientStmt->execute([$clientId]);
$client = $clientStmt->fetch();

if (!$client) {
    $cStmt = $pdo->query("SELECT * FROM clients ORDER BY id ASC LIMIT 1");
    $client = $cStmt->fetch();
    $clientId = $client ? $client['id'] : 0;
}

// Fetch invoices and payments combined for timeline history
$historyItems = [];

if ($client) {
    // Get invoices
    $invStmt = $pdo->prepare("SELECT id, amount, status, created_at, 'Invoice' as item_type FROM invoices WHERE client_id = ?");
    $invStmt->execute([$clientId]);
    $invoices = $invStmt->fetchAll();

    // Get payments
    $payStmt = $pdo->prepare("SELECT id, amount, discount, method, trx_id, entry_by, created_at, 'Payment' as item_type FROM payments WHERE client_id = ?");
    $payStmt->execute([$clientId]);
    $payments = $payStmt->fetchAll();

    // Merge and sort
    $merged = array_merge($invoices, $payments);
    usort($merged, function($a, $b) {
        return strtotime($a['created_at']) - strtotime($b['created_at']);
    });
    $historyItems = $merged;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Billing & Payment History</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Inter', sans-serif;
        }
        body {
            background-color: #f0f4f8;
            padding: 30px;
        }
        .container {
            max-width: 1100px;
            margin: 0 auto;
        }
        .top-links {
            margin-bottom: 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .nav-left {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        .top-links a {
            color: #0284c7;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }
        .btn-purge {
            background-color: #fee2e2;
            border: 1px solid #fca5a5;
            color: #991b1b;
            font-size: 12px;
            font-weight: 600;
            padding: 6px 14px;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.2s;
        }
        .btn-purge:hover {
            background-color: #fecdd3;
        }

        .card {
            background: #ffffff;
            border: 1px solid #dbeafe;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 2px 5px rgba(0,0,0,0.02);
        }
        .card-header {
            background-color: #f8fafc;
            padding: 16px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e2e8f0;
        }
        .card-header h2 {
            font-size: 18px;
            font-weight: 700;
            color: #1e3a5f;
        }
        .advance-badge {
            font-size: 16px;
            font-weight: 700;
            color: #15803d;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        thead th {
            text-align: left;
            padding: 12px 18px;
            font-size: 12px;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            border-bottom: 1px solid #e2e8f0;
            border-right: 1px solid #f1f5f9;
        }
        tbody td {
            padding: 14px 18px;
            border-bottom: 1px solid #f1f5f9;
            border-right: 1px solid #f8fafc;
            color: #334155;
            vertical-align: middle;
        }
        tbody tr:hover {
            background-color: #fbfdff;
        }
        .badge-type {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
            margin-left: 8px;
        }
        .badge-invoice {
            background-color: #e0f2fe;
            color: #0284c7;
        }
        .badge-payment {
            background-color: #dcfce7;
            color: #16a34a;
        }
        .action-btn {
            border: 1px solid #e2e8f0;
            background: #fff;
            width: 30px;
            height: 30px;
            border-radius: 4px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            margin-right: 4px;
            color: #64748b;
            text-decoration: none;
            transition: all 0.15s;
        }
        .action-btn:hover {
            background-color: #f8fafc;
            border-color: #cbd5e1;
        }
        .action-btn.delete {
            color: #ef4444;
            background-color: #fff1f2;
            border-color: #ffe4e6;
        }
        .action-btn.delete:hover {
            background-color: #fee2e2;
            border-color: #fecdd3;
        }
    </style>
</head>
<body>

<div class="container">
    <div class="top-links">
        <div class="nav-left">
            <a href="viewer.php">&larr; Back to Incoming Payment Viewer</a>
            <a href="download.php" style="color:#0d9488; font-weight:700;">📲 Download APK</a>
            <a href="sms_table.php">SMS Table View</a>
            <a href="test_simulator.php">SMS Test Simulator</a>
            <a href="webhooks.php" style="color:#7c3aed; font-weight:700;">🔗 Webhooks</a>
        </div>
        <div style="display: flex; align-items: center; gap: 10px;">
            <span style="font-size:12px; font-weight:600; color:#334155; background:#f1f5f9; padding:5px 12px; border-radius:14px; border:1px solid #cbd5e1;">👤 <?php echo htmlspecialchars($currentUser['username'] ?? 'admin'); ?></span>
            <a href="change_password.php" style="background:#f0fdfa; border:1px solid #99f6e4; color:#0f766e; padding:5px 12px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none;">🔑 Password</a>
            <a href="logout.php" style="background:#fff1f2; border:1px solid #fecdd3; color:#be123c; padding:5px 12px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none;">🚪 Logout</a>
            <button onclick="importSampleData()" class="btn-purge" style="background:#f0fdf4; border-color:#86efac; color:#15803d; font-weight:700;">📥 Import Samples</button>
            <button onclick="purgeAllData()" class="btn-purge">🧹 Clear / Purge All Data</button>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2>Billing & Payment History</h2>
            <div class="advance-badge">
                Advance: <?php echo number_format($client ? $client['advance_balance'] : 0, 2); ?> tk
            </div>
        </div>
        <table>
            <thead>
                <tr>
                    <th style="width: 200px;">DATE</th>
                    <th>DISCOUNT</th>
                    <th>PAYMENT</th>
                    <th>METHOD</th>
                    <th>MR/TRXID</th>
                    <th>ENTRY BY</th>
                    <th style="text-align: center; width: 110px;">ACTION</th>
                </tr>
            </thead>
            <tbody id="historyBody">
                <?php if (empty($historyItems)): ?>
                    <tr id="emptyRow">
                        <td colspan="7" style="text-align: center; color: #94a3b8; padding: 36px;">
                            No billing or payment records found. (Data is clean)
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($historyItems as $item): ?>
                        <tr id="row_<?php echo strtolower($item['item_type']) . '_' . $item['id']; ?>">
                            <td>
                                <?php echo date('d/m/y H:i', strtotime($item['created_at'])); ?>
                                <?php if ($item['item_type'] === 'Invoice'): ?>
                                    <span class="badge-type badge-invoice">Invoice</span>
                                <?php else: ?>
                                    <span class="badge-type badge-payment">Payment</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo (!empty($item['discount']) && $item['discount'] > 0) ? number_format($item['discount'], 2) : ''; ?></td>
                            <td><?php echo ($item['item_type'] === 'Payment') ? number_format($item['amount'], 2) : ''; ?></td>
                            <td><?php echo isset($item['method']) ? htmlspecialchars($item['method']) : ''; ?></td>
                            <td><?php echo isset($item['trx_id']) ? htmlspecialchars($item['trx_id']) : ''; ?></td>
                            <td><?php echo isset($item['entry_by']) ? htmlspecialchars($item['entry_by']) : ($client ? htmlspecialchars($client['name']) : 'system'); ?></td>
                            <td style="text-align: center;">
                                <button class="action-btn" title="Print Invoice / Money Receipt" onclick="window.print()">🖨️</button>
                                <button class="action-btn delete" title="Delete this entry" onclick="deleteHistoryItem('<?php echo $item['item_type']; ?>', <?php echo $item['id']; ?>)">🗑️</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function deleteHistoryItem(itemType, id) {
    if (!confirm('Are you sure you want to permanently delete this ' + itemType + ' (#' + id + ')?')) {
        return;
    }

    fetch('manage_transactions.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'delete_history_item',
            item_type: itemType,
            id: id
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            // Remove the row from UI
            const rowId = 'row_' + itemType.toLowerCase() + '_' + id;
            const el = document.getElementById(rowId);
            if (el) el.remove();

            // If table has no rows left, show empty row
            const rows = document.querySelectorAll('#historyBody tr');
            if (rows.length === 0) {
                document.getElementById('historyBody').innerHTML = '<tr><td colspan="7" style="text-align: center; color: #94a3b8; padding: 36px;">No billing or payment records found. (Data is clean)</td></tr>';
            }
            alert(res.message);
            location.reload();
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => alert('Request failed: ' + err));
}

function importSampleData() {
    fetch('manage_transactions.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'import_sample_data' })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        location.reload();
    })
    .catch(err => alert('Request failed: ' + err));
}

function purgeAllData() {
    if (!confirm('⚠️ WARNING: Are you sure you want to PURGE ALL data?\n\nThis will delete all transaction logs, invoices, payment records, and reset the advance balance to 0.00 tk. This cannot be undone!')) {
        return;
    }

    fetch('manage_transactions.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'purge_all' })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        location.reload();
    })
    .catch(err => alert('Request failed: ' + err));
}
</script>

</body>
</html>
