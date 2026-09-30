<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

requireAuth();
$currentUser = getCurrentUser();

$pdo = getDbConnection();

// Fetch initial transactions
$query = "
    SELECT 
        t.id,
        t.received_at,
        t.provider,
        t.sender as mobile_acc,
        t.reference,
        t.amount,
        t.trx_id,
        t.status,
        t.billing_match,
        t.result_note,
        t.raw_sms,
        COALESCE(c.name, c.username, t.billing_match, 'Unregistered') as customer_name
    FROM incoming_transactions t
    LEFT JOIN clients c ON (t.billing_match = 'client:' || c.id OR t.reference = c.username OR t.sender = c.phone)
    ORDER BY t.id DESC
";
$transactions = [];
$totalAmount = 0.00;
$deviceStatus = getDeviceHeartbeatStatus($pdo, 60);

try {
    $stmt = $pdo->query($query);
    $transactions = $stmt->fetchAll();
    foreach ($transactions as $tx) {
        $totalAmount += (float)$tx['amount'];
    }
} catch (Exception $e) {
    // Error fallback
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SMS Transaction Log - bKash & Nagad</title>

    <!-- DataTables CSS & jQuery -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/jquery.dataTables.min.css">
    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>

    <style>
        * {
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }
        body {
            background-color: #ffffff;
            margin: 0;
            padding: 20px;
            color: #333333;
        }
        .top-nav {
            margin-bottom: 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .top-nav a {
            color: #00838f;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            margin-right: 15px;
        }
        .live-status {
            font-size: 13px;
            font-weight: 600;
            color: #15803d;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .live-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background-color: #22c55e;
            display: inline-block;
            box-shadow: 0 0 0 2px rgba(34, 197, 94, 0.3);
            animation: pulse 1.8s infinite;
        }
        @keyframes pulse {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(34, 197, 94, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(34, 197, 94, 0); }
        }

        /* Container */
        .table-container {
            width: 100%;
            overflow-x: auto;
            border: 1px solid #c2c7cf;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            background: #fff;
        }

        table.dataTable {
            width: 100% !important;
            margin: 0 !important;
            border-collapse: collapse !important;
            border-spacing: 0 !important;
            table-layout: auto !important;
        }

        /* Teal Header Bar Matching Screenshot */
        table.dataTable thead th {
            background-color: #0093a2 !important;
            color: #0a2530 !important;
            font-weight: 700 !important;
            font-size: 13px !important;
            padding: 12px 14px !important;
            border: 1px solid #00818e !important;
            border-top: none !important;
            vertical-align: middle !important;
            white-space: nowrap !important;
        }

        table.dataTable thead th.sorting:after,
        table.dataTable thead th.sorting_asc:after,
        table.dataTable thead th.sorting_desc:after {
            color: #0a2530 !important;
            opacity: 0.6;
        }

        /* Table Body Rows - Fixing Text Overlapping Bug */
        table.dataTable tbody tr {
            background-color: #ffffff;
            height: auto !important;
        }
        table.dataTable tbody tr:nth-child(even) {
            background-color: #fbfcfd;
        }
        table.dataTable tbody tr:hover {
            background-color: #f1f7f9 !important;
        }

        table.dataTable tbody td {
            padding: 12px 14px !important;
            border: 1px solid #e2e8f0 !important;
            font-size: 13px !important;
            color: #2d3748 !important;
            vertical-align: top !important;
            white-space: normal !important; /* Prevents text colliding/overlapping */
            line-height: 1.5 !important;
            height: auto !important;
        }

        /* Structure for Remarks & Note (prevents overlapping) */
        .remarks-container {
            display: flex;
            flex-direction: column;
            gap: 4px;
            line-height: 1.4;
        }
        .remarks-primary {
            font-size: 12px;
            font-weight: 600;
            color: #1e293b;
        }
        .remarks-note {
            font-size: 11px;
            color: #64748b;
            line-height: 1.3;
        }

        /* Structure for Message */
        .message-box {
            font-size: 12px;
            color: #334155;
            line-height: 1.45;
            max-width: 340px;
            word-break: break-word;
        }

        /* Footer Row for Total Matching Screenshot */
        table.dataTable tfoot th,
        table.dataTable tfoot td {
            background-color: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            padding: 12px 14px !important;
            font-size: 13px !important;
            font-weight: 700 !important;
            color: #1a202c !important;
        }

        .amount-col {
            text-align: right !important;
            font-weight: 600;
            white-space: nowrap;
        }
        .sender-badge {
            font-weight: 600;
            color: #00838f;
        }
        .btn-delete-sm {
            background: #fff1f2;
            border: 1px solid #fecdd3;
            color: #e11d48;
            border-radius: 4px;
            padding: 4px 8px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s;
        }
        .btn-delete-sm:hover {
            background: #ffe4e6;
            border-color: #fda4af;
        }
    </style>
</head>
<body>

<div class="top-nav">
    <div style="display: flex; align-items: center; gap: 12px;">
        <a href="download.php" style="background:#ecfdf5; border:1px solid #6ee7b7; color:#065f46; padding:6px 12px; border-radius:6px; font-size:12px; font-weight:700; text-decoration:none;">📲 Download APK</a>
        <button onclick="importSampleData()" style="background:#f0fdf4; border:1px solid #86efac; color:#15803d; padding:6px 12px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">📥 Import Samples</button>
        <button onclick="purgeAllData()" style="background:#fee2e2; border:1px solid #fca5a5; color:#991b1b; padding:6px 12px; border-radius:6px; font-size:12px; font-weight:600; cursor:pointer;">🧹 Purge All Data</button>
        <a href="viewer.php">&larr; Switch to Incoming Payment Viewer</a>
        <a href="test_simulator.php">SMS Test Simulator</a>
        <a href="webhooks.php" style="background:#ede9fe; border:1px solid #ddd6fe; color:#6d28d9; padding:6px 12px; border-radius:6px; font-size:12px; font-weight:700; text-decoration:none;">🔗 Webhooks</a>
        <a href="billing_history.php">Billing History</a>
    </div>
    <div style="display:flex; align-items:center; gap:16px;">
        <div style="font-size:12px; font-weight:600; padding:4px 12px; border-radius:14px; background:<?php echo $deviceStatus['is_online'] ? '#dcfce7' : '#fee2e2'; ?>; color:<?php echo $deviceStatus['is_online'] ? '#15803d' : '#991b1b'; ?>; border:1px solid <?php echo $deviceStatus['is_online'] ? '#bbf7d0' : '#fecdd3'; ?>; display:flex; align-items:center; gap:6px;">
            <span style="width:7px; height:7px; border-radius:50%; background:<?php echo $deviceStatus['is_online'] ? '#10b981' : '#ef4444'; ?>; display:inline-block;"></span>
            📱 App Listener: <?php echo $deviceStatus['is_online'] ? 'CONNECTED' : ($deviceStatus['status'] === 'DISCONNECTED' ? 'DISCONNECTED' : 'OFFLINE'); ?> (<?php echo htmlspecialchars($deviceStatus['device_name']); ?>)
        </div>
        <div class="live-status">
            <span class="live-dot"></span> Server: ONLINE
        </div>
        <span style="font-size:12px; font-weight:600; color:#334155; background:#f1f5f9; padding:4px 10px; border-radius:14px; border:1px solid #cbd5e1;">👤 <?php echo htmlspecialchars($currentUser['username'] ?? 'admin'); ?></span>
        <a href="change_password.php" style="background:#f0fdfa; border:1px solid #99f6e4; color:#0f766e; padding:4px 10px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none;">🔑 Password</a>
        <a href="logout.php" style="background:#fff1f2; border:1px solid #fecdd3; color:#be123c; padding:4px 10px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none;">🚪 Logout</a>
    </div>
</div>

<div class="table-container">
    <table id="smsTable" class="display" style="width:100%">
        <thead>
            <tr>
                <th style="width: 140px;">Date</th>
                <th style="width: 150px;">Customer</th>
                <th style="min-width: 260px;">Message</th>
                <th style="min-width: 220px;">Remarks</th>
                <th class="amount-col" style="width: 110px;">Amount</th>
                <th style="width: 90px;">Sender</th>
                <th style="width: 130px;">Acc(Mobile)</th>
                <th style="width: 80px; text-align: center;">Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($transactions as $tx): ?>
                <tr>
                    <td><?php echo date('Y-m-d H:i', strtotime($tx['received_at'])); ?></td>
                    <td><strong><?php echo htmlspecialchars($tx['customer_name']); ?></strong></td>
                    <td>
                        <div class="message-box">
                            <?php echo htmlspecialchars($tx['raw_sms']); ?>
                        </div>
                    </td>
                    <td>
                        <div class="remarks-container">
                            <div class="remarks-primary">
                                <?php 
                                    echo "TrxID: " . htmlspecialchars($tx['trx_id']);
                                    if (!empty($tx['reference'])) {
                                        echo " | Ref: " . htmlspecialchars($tx['reference']);
                                    }
                                ?>
                            </div>
                            <?php if (!empty($tx['result_note'])): ?>
                                <div class="remarks-note">
                                    <?php echo htmlspecialchars($tx['result_note']); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td class="amount-col"><?php echo number_format($tx['amount'], 2); ?></td>
                    <td><span class="sender-badge"><?php echo htmlspecialchars($tx['provider']); ?></span></td>
                    <td><?php echo htmlspecialchars($tx['mobile_acc']); ?></td>
                    <td style="text-align: center;">
                        <button class="btn-delete-sm" onclick="deleteTransaction(<?php echo $tx['id']; ?>)">🗑️ Delete</button>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <th></th>
                <th></th>
                <th></th>
                <th style="text-align: right;">Total:</th>
                <th class="amount-col" id="totalAmountCell"><?php echo number_format($totalAmount, 2); ?></th>
                <th></th>
                <th></th>
                <th></th>
            </tr>
        </tfoot>
    </table>
</div>

<script>
function deleteTransaction(id) {
    if (!confirm('Are you sure you want to permanently delete transaction #' + id + '?')) {
        return;
    }
    $.ajax({
        url: 'manage_transactions.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ action: 'delete_single', id: id }),
        success: function(res) {
            if (res.success) {
                location.reload();
            } else {
                alert('Error: ' + res.message);
            }
        },
        error: function(err) {
            alert('Request failed');
        }
    });
}

function importSampleData() {
    $.ajax({
        url: 'manage_transactions.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ action: 'import_sample_data' }),
        success: function(res) {
            alert(res.message);
            location.reload();
        },
        error: function(err) {
            alert('Request failed');
        }
    });
}

function purgeAllData() {
    if (!confirm('⚠️ WARNING: Are you sure you want to PURGE ALL data?\n\nThis will permanently delete all transaction logs, payment records, and reset balances. This cannot be undone!')) {
        return;
    }
    $.ajax({
        url: 'manage_transactions.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ action: 'purge_all' }),
        success: function(res) {
            alert(res.message);
            location.reload();
        },
        error: function(err) {
            alert('Request failed');
        }
    });
}

$(document).ready(function() {
    var table = $('#smsTable').DataTable({
        "order": [[0, "desc"]],
        "pageLength": 25,
        "autoWidth": false,
        "language": {
            "emptyTable": "No data available in table"
        },
        "footerCallback": function (row, data, start, end, display) {
            var api = this.api();
            
            var intVal = function (i) {
                return typeof i === 'string' ?
                    i.replace(/[\$,]/g, '') * 1 :
                    typeof i === 'number' ? i : 0;
            };

            var total = api
                .column(4)
                .data()
                .reduce(function (a, b) {
                    return intVal(a) + intVal(b);
                }, 0);

            $(api.column(4).footer()).html(total.toFixed(2));
        }
    });

    // Auto-polling for new incoming SMS every 3 seconds
    setInterval(function() {
        $.ajax({
            url: 'transactions_json.php',
            dataType: 'json',
            success: function(res) {
                if (res.status === 'success' && res.data) {
                    if (res.data.length !== table.rows().count()) {
                        table.clear();
                        res.data.forEach(function(tx) {
                            var amt = parseFloat(tx.amount || 0);
                            
                            var remarksHtml = '<div class="remarks-container">' +
                                '<div class="remarks-primary">TrxID: ' + tx.trx_id + (tx.reference ? ' | Ref: ' + tx.reference : '') + '</div>' +
                                (tx.result_note ? '<div class="remarks-note">' + tx.result_note + '</div>' : '') +
                                '</div>';

                            var messageHtml = '<div class="message-box">' + (tx.raw_sms || '') + '</div>';
                            var customer = tx.billing_match || (tx.reference || 'Unregistered');
                            var actionBtn = '<div style="text-align:center;"><button class="btn-delete-sm" onclick="deleteTransaction(' + tx.id + ')">🗑️ Delete</button></div>';

                            table.row.add([
                                tx.received_at,
                                "<strong>" + customer + "</strong>",
                                messageHtml,
                                remarksHtml,
                                amt.toFixed(2),
                                "<span class='sender-badge'>" + tx.provider + "</span>",
                                tx.sender,
                                actionBtn
                            ]);
                        });
                        table.draw(false);
                    }
                }
            }
        });
    }, 3000);
});
</script>

</body>
</html>
