<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

requireAuth();
$currentUser = getCurrentUser();

$pdo = getDbConnection();

// Initial data load
$totalRows = 0;
$stats = ['total' => 0, 'processed' => 0, 'pending' => 0, 'unmatched' => 0, 'failed' => 0];
$transactions = [];
$dbConnected = false;

try {
    $statQuery = $pdo->query("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 'PROCESSED' THEN 1 ELSE 0 END) as processed,
            SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN status = 'UNMATCHED' THEN 1 ELSE 0 END) as unmatched,
            SUM(CASE WHEN status IN ('FAILED', 'IGNORED') THEN 1 ELSE 0 END) as failed
        FROM incoming_transactions
    ");
    $statsRow = $statQuery->fetch();
    if ($statsRow) {
        $stats['total'] = (int)$statsRow['total'];
        $stats['processed'] = (int)$statsRow['processed'];
        $stats['pending'] = (int)$statsRow['pending'];
        $stats['unmatched'] = (int)$statsRow['unmatched'];
        $stats['failed'] = (int)$statsRow['failed'];
    }

    $stmt = $pdo->query("SELECT * FROM incoming_transactions ORDER BY id DESC LIMIT 50");
    $transactions = $stmt->fetchAll();
    foreach ($transactions as &$tx) {
        $raw = isset($tx['raw_sms']) ? strtoupper($tx['raw_sms']) : '';
        if (strpos($raw, 'PUBALI') !== false) {
            $tx['source_app'] = 'PUBALI BANK';
        } elseif (strpos($raw, 'CITY BANK') !== false) {
            $tx['source_app'] = 'CITY BANK';
        } elseif (strpos($raw, 'BRAC') !== false) {
            $tx['source_app'] = 'BRAC BANK';
        } elseif (strpos($raw, 'ISLAMI') !== false || strpos($raw, 'IBBL') !== false) {
            $tx['source_app'] = 'ISLAMI BANK';
        } elseif ($tx['provider'] === 'NAGAD') {
            $tx['source_app'] = 'NAGAD APP';
        } else {
            $tx['source_app'] = 'BKASH APP';
        }
    }
    unset($tx);

    $totalRows = count($transactions);
    $dbConnected = true;
    $deviceStatus = getDeviceHeartbeatStatus($pdo, 60);
    $webhookSettings = getWebhookSettings($pdo);
} catch (Exception $e) {
    $dbConnected = false;
    $deviceStatus = [
        'has_device' => false,
        'is_online' => false,
        'status' => 'OFFLINE',
        'status_label' => 'Server Error / Disconnected',
        'device_name' => 'Error',
        'battery_level' => null,
        'is_charging' => false,
        'ip_address' => null,
        'last_ping' => null,
        'seconds_ago' => null,
        'time_ago_str' => 'N/A'
    ];
    $webhookSettings = [
        'url' => 'http://localhost:8000/api/sms_webhook.php',
        'secret' => '7aa602955562a73d215940a04720349d',
        'header' => 'X-SMS-TOKEN',
        'enabled' => '1',
        'ip_whitelist' => 'None (Open)',
        'mode' => 'ENABLED',
        'status_text' => 'FORWARDING (ENABLED)'
    ];
}

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
$dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
$dir = ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
$currentUrl = $protocol . $_SERVER['HTTP_HOST'] . $dir . '/bkash/index.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Incoming Payment Viewer</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        body {
            background-color: #f8fafc;
            color: #2e384d;
            padding: 24px;
        }
        .container {
            max-width: 1600px;
            margin: 0 auto;
        }
        /* Top Header */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 20px;
        }
        .header-title h1 {
            font-size: 24px;
            font-weight: 700;
            color: #1e293b;
        }
        .header-title p {
            font-size: 13px;
            color: #64748b;
            margin-top: 4px;
            word-break: break-all;
        }
        .header-actions {
            display: flex;
            gap: 10px;
            align-items: center;
        }
        .badge-live {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            color: #334155;
        }
        .live-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #10b981;
            display: inline-block;
            box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.2);
            animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        .btn-json {
            background-color: #fdf2f8;
            border: 1px solid #fbcfe8;
            color: #be185d;
            font-size: 12px;
            font-weight: 600;
            padding: 6px 14px;
            border-radius: 20px;
            text-decoration: none;
            transition: all 0.2s;
        }
        .btn-link {
            background-color: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #15803d;
            font-size: 12px;
            font-weight: 600;
            padding: 6px 14px;
            border-radius: 20px;
            text-decoration: none;
        }
        /* System & Device Status Grid */
        .system-status-grid {
            display: grid;
            grid-template-columns: 1fr 1.6fr;
            gap: 16px;
            margin-bottom: 24px;
        }
        @media (max-width: 960px) {
            .system-status-grid {
                grid-template-columns: 1fr;
            }
        }
        .status-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px 20px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
            transition: all 0.2s ease;
        }
        .status-box.box-server {
            border-left: 5px solid #10b981;
        }
        .status-box.box-app-online {
            border-left: 5px solid #10b981;
        }
        .status-box.box-app-offline {
            border-left: 5px solid #ef4444;
        }
        .status-box-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 8px;
        }
        .status-box-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #64748b;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.04em;
        }
        .pill-online {
            background-color: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }
        .pill-offline {
            background-color: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecdd3;
        }
        .pulse-dot-green {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #10b981;
            display: inline-block;
            box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.2);
            animation: pulse-green 1.8s infinite;
        }
        @keyframes pulse-green {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        .pulse-dot-red {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #ef4444;
            display: inline-block;
        }
        .status-meta-text {
            font-size: 13px;
            color: #334155;
            line-height: 1.5;
        }
        .status-meta-text strong {
            color: #0f172a;
        }
        .status-sub-desc {
            font-size: 11px;
            color: #64748b;
            margin-top: 4px;
        }
        /* Metrics Cards */
        .metrics-section-title {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #64748b;
            margin-bottom: 12px;
        }
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 16px;
            margin-bottom: 28px;
        }
        .metric-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        .metric-card .title {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #64748b;
            margin-bottom: 8px;
        }
        .metric-card .value {
            font-size: 28px;
            font-weight: 700;
            color: #0f172a;
        }
        .metric-card.processed .value { color: #10b981; }
        .metric-card.pending .value { color: #f59e0b; }
        .metric-card.unmatched .value { color: #0284c7; }
        .metric-card.failed .value { color: #ef4444; }

        /* Data Table */
        .table-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow-x: auto;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 13px;
        }
        thead th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 0.05em;
            padding: 14px 14px;
            border-bottom: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        tbody td {
            padding: 14px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
            vertical-align: middle;
        }
        tbody tr:hover {
            background-color: #fbfdff;
        }
        /* Pills & Badges */
        .badge-status {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.03em;
        }
        .status-processed {
            background-color: #e8f7ee;
            color: #10b981;
        }
        .status-unmatched {
            background-color: #e0f2fe;
            color: #0369a1;
        }
        .status-pending {
            background-color: #fef3c7;
            color: #92400e;
        }
        .status-failed {
            background-color: #fee2e2;
            color: #991b1b;
        }

        .badge-provider {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 700;
        }
        .provider-nagad {
            background-color: #ffedd5;
            color: #c2410c;
        }
        .provider-bkash {
            background-color: #e0f7f6;
            color: #0d9488;
        }
        .provider-rocket {
            background-color: #ede9fe;
            color: #6d28d9;
        }

        .sub-text {
            display: block;
            font-size: 11px;
            color: #94a3b8;
            margin-top: 3px;
        }
        .amount-text {
            font-weight: 600;
            color: #0f172a;
        }
        .trx-text {
            font-family: monospace;
            font-size: 12px;
            color: #334155;
        }
        .note-text {
            font-size: 12px;
            color: #475569;
            max-width: 280px;
            line-height: 1.4;
        }

        /* ACTIONS Column Styles Matching Screenshot 1 */
        .actions-box {
            display: flex;
            flex-direction: column;
            gap: 6px;
            width: 175px;
        }
        .input-ref-edit {
            padding: 6px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 11px;
            color: #334155;
            background: #ffffff;
            outline: none;
            width: 100%;
        }
        .input-ref-edit:focus {
            border-color: #14b8a6;
            box-shadow: 0 0 0 1px #14b8a6;
        }
        .btn-resubmit {
            background: #e6f9f5;
            border: 1px solid #a7f3d0;
            color: #0f766e;
            font-size: 11px;
            font-weight: 700;
            padding: 7px 10px;
            border-radius: 6px;
            cursor: pointer;
            text-align: center;
            transition: all 0.15s;
        }
        .btn-resubmit:hover {
            background: #ccfbf1;
            border-color: #5eead4;
        }
        .btn-delete {
            background: #fff1f2;
            border: 1px solid #fecdd3;
            color: #e11d48;
            border-radius: 6px;
            padding: 7px 10px;
            cursor: pointer;
            font-size: 13px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s;
        }
        .btn-delete:hover {
            background: #ffe4e6;
            border-color: #fda4af;
        }

        /* Webhook Styles */
        .status-box.box-webhook {
            border-left: 5px solid #8b5cf6;
        }
        .badge-webhook {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
        }
        .badge-webhook-ok {
            background-color: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }
        .badge-webhook-err {
            background-color: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecdd3;
        }
        .badge-webhook-pending {
            background-color: #f1f5f9;
            color: #64748b;
            border: 1px solid #e2e8f0;
        }
        .btn-resend-wh {
            background: #f5f3ff;
            border: 1px solid #ddd6fe;
            color: #7c3aed;
            font-size: 10px;
            font-weight: 700;
            padding: 3px 7px;
            border-radius: 4px;
            cursor: pointer;
            margin-top: 4px;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            transition: all 0.15s;
        }
        .btn-resend-wh:hover {
            background: #ede9fe;
            border-color: #c4b5fd;
        }

        /* Webhook Security Card Modal */
        .wh-modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(15, 23, 42, 0.7);
            backdrop-filter: blur(4px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 16px;
        }
        .wh-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            width: 100%;
            max-width: 650px;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            overflow: hidden;
            font-family: inherit;
        }
        .wh-card-header {
            padding: 16px 20px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .wh-card-header h3 {
            font-size: 16px;
            font-weight: 700;
            color: #1e293b;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .wh-card-body {
            padding: 20px;
        }
        .wh-field-group {
            margin-bottom: 16px;
        }
        .wh-field-label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 6px;
        }
        .wh-input-wrapper {
            display: flex;
            align-items: center;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background: #ffffff;
            overflow: hidden;
        }
        .wh-input-wrapper:focus-within {
            border-color: #0284c7;
            box-shadow: 0 0 0 2px rgba(2, 132, 199, 0.15);
        }
        .wh-input {
            flex: 1;
            padding: 9px 12px;
            border: none;
            outline: none;
            font-family: 'JetBrains Mono', monospace, sans-serif;
            font-size: 13px;
            color: #1e293b;
            background: transparent;
        }
        .wh-btn-addon {
            background: #f8fafc;
            border: none;
            border-left: 1px solid #e2e8f0;
            padding: 9px 14px;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.15s;
        }
        .wh-btn-addon:hover {
            background: #f1f5f9;
            color: #0f172a;
        }
        .wh-helper-text {
            font-size: 12px;
            color: #64748b;
            margin-top: 4px;
        }
        .wh-helper-text code {
            color: #e11d48;
            background: #fff1f2;
            padding: 1px 4px;
            border-radius: 4px;
            font-size: 11px;
        }
        .wh-two-col {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .wh-card-footer {
            padding: 14px 20px;
            background: #f8fafc;
            border-top: 1px solid #f1f5f9;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
    </style>
</head>
<body>

<div class="container">
    <!-- Top Header -->
    <div class="header">
        <div class="header-title">
            <h1>Incoming Payment Viewer</h1>
            <p id="serverUrl"><?php echo htmlspecialchars($currentUrl); ?></p>
        </div>
        <div class="header-actions">
            <span style="font-size:12px; font-weight:600; color:#334155; background:#f1f5f9; padding:6px 12px; border-radius:20px; border:1px solid #cbd5e1;">👤 <?php echo htmlspecialchars($currentUser['username'] ?? 'admin'); ?></span>
            <a href="change_password.php" class="btn-link" style="background:#f0fdfa; color:#0f766e; border-color:#99f6e4; font-weight:600;">🔑 Password</a>
            <a href="logout.php" class="btn-link" style="background:#fff1f2; color:#be123c; border-color:#fecdd3; font-weight:600;">🚪 Logout</a>
            <a href="download.php" class="btn-link" style="background:#ecfdf5; color:#065f46; border-color:#6ee7b7; font-weight:700;">📲 Download APK</a>
            <button onclick="importSampleData()" class="btn-link" style="background:#f0fdf4; color:#15803d; border-color:#86efac; cursor:pointer; font-weight:700;">📥 Import Samples</button>
            <button onclick="purgeAllData()" class="btn-link" style="background:#fee2e2; color:#991b1b; border-color:#fca5a5; cursor:pointer;">🧹 Purge All Data</button>
            <button onclick="openWebhookModal()" class="btn-link" style="background:#ede9fe; color:#6d28d9; border-color:#ddd6fe; font-weight:700; cursor:pointer;">🔗 External Webhook</button>
            <a href="webhooks.php" class="btn-link" style="background:#f5f3ff; color:#7c3aed; border-color:#ddd6fe;">📡 All Webhooks</a>
            <a href="sms_table.php" class="btn-link" style="background:#e0f2fe; color:#0369a1; border-color:#bae6fd;">📊 SMS Table View</a>
            <a href="billing_history.php" class="btn-link">Billing History</a>
            <a href="test_simulator.php" class="btn-link">SMS Simulator</a>
            <div class="badge-live">
                <span class="live-dot"></span> Live Monitor
            </div>
            <a href="transactions_json.php" target="_blank" class="btn-json">JSON endpoint</a>
        </div>
    </div>

    <!-- System & Android Device Status Grid -->
    <div class="system-status-grid">
        <!-- 1. Server Status Box -->
        <div class="status-box box-server" id="serverStatusBox">
            <div class="status-box-header">
                <span class="status-box-label">🖥️ SERVER STATUS</span>
                <span id="serverStatusBadge" class="status-pill pill-online">
                    <span class="pulse-dot-green"></span>
                    <span id="serverStatusText">CONNECTED (ONLINE)</span>
                </span>
            </div>
            <div class="status-meta-text">
                Database: <strong><?php echo $dbConnected ? 'Connected (Ready)' : 'Offline / Error'; ?></strong>
                &bull; Loaded: <strong id="loadedRows"><?php echo $totalRows; ?></strong> records
            </div>
            <div class="status-sub-desc" id="lastUpdated">Updated just now</div>
        </div>

        <!-- 2. Android App Gateway Listener Status Box -->
        <div class="status-box <?php echo $deviceStatus['is_online'] ? 'box-app-online' : 'box-app-offline'; ?>" id="appStatusBox">
            <div class="status-box-header">
                <span class="status-box-label">📱 ANDROID APP LISTENER</span>
                <span id="appStatusBadge" class="status-pill <?php echo $deviceStatus['is_online'] ? 'pill-online' : 'pill-offline'; ?>">
                    <span class="<?php echo $deviceStatus['is_online'] ? 'pulse-dot-green' : 'pulse-dot-red'; ?>" id="appStatusDot"></span>
                    <span id="appStatusText"><?php echo htmlspecialchars($deviceStatus['status_label']); ?></span>
                </span>
            </div>
            <div class="status-meta-text" id="appStatusMeta">
                <?php if ($deviceStatus['has_device']): ?>
                    Device: <strong><?php echo htmlspecialchars($deviceStatus['device_name']); ?></strong>
                    <?php if ($deviceStatus['battery_level'] !== null): ?>
                        &bull; Battery: <strong><?php echo $deviceStatus['battery_level']; ?>%</strong><?php echo $deviceStatus['is_charging'] ? ' ⚡' : ''; ?>
                    <?php endif; ?>
                    <?php if (!empty($deviceStatus['ip_address'])): ?>
                        &bull; IP: <strong><?php echo htmlspecialchars($deviceStatus['ip_address']); ?></strong>
                    <?php endif; ?>
                    &bull; Last Ping: <strong><?php echo $deviceStatus['time_ago_str']; ?></strong>
                <?php else: ?>
                    <span style="color: #64748b;">No Android phone registered yet. Open the listener app and click &quot;CONNECT TO SERVER&quot;.</span>
                <?php endif; ?>
            </div>
            <div class="status-sub-desc" id="appStatusDesc">
                <?php if ($deviceStatus['is_online']): ?>
                    Listening &amp; forwarding live bKash/Nagad SMS to this server. &bull; <a href="download.php" style="color:#0d9488; font-weight:600; text-decoration:underline;">Download APK</a>
                <?php else: ?>
                    Listener phone is offline or disconnected. Check app or network connection. &bull; <a href="download.php" style="color:#0d9488; font-weight:600; text-decoration:underline;">Download APK</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- 3. External Webhook Forwarder Status Box -->
        <div class="status-box box-webhook" id="whStatusBox">
            <div class="status-box-header">
                <span class="status-box-label">🔗 EXTERNAL WEBHOOK</span>
                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                    <span id="whStatusBadge" class="status-pill <?php echo ($webhookSettings['mode'] === '404_FAILED' ? 'pill-offline' : ($webhookSettings['enabled'] == '1' ? 'pill-online' : 'pill-offline')); ?>">
                        <span class="<?php echo ($webhookSettings['mode'] === '404_FAILED' ? 'pulse-dot-red' : ($webhookSettings['enabled'] == '1' ? 'pulse-dot-green' : 'pulse-dot-red')); ?>" id="whStatusDot"></span>
                        <span id="whStatusText"><?php echo htmlspecialchars($webhookSettings['status_text'] ?? 'FORWARDING (ENABLED)'); ?></span>
                    </span>
                    <select id="quickWhStatusSelect" onchange="quickChangeWhStatus(this.value)" style="font-size:11px; font-weight:700; padding:3px 6px; border-radius:6px; border:1px solid #cbd5e1; background:#ffffff; color:#334155; cursor:pointer;" title="Select Webhook Option">
                        <option value="ENABLED" <?php echo ($webhookSettings['mode'] === 'ENABLED') ? 'selected' : ''; ?>>🟢 200 OK / ENABLED</option>
                        <option value="404_FAILED" <?php echo ($webhookSettings['mode'] === '404_FAILED') ? 'selected' : ''; ?>>🔴 404 FAILED</option>
                        <option value="DISABLED" <?php echo ($webhookSettings['mode'] === 'DISABLED') ? 'selected' : ''; ?>>⚪ DISABLED</option>
                    </select>
                    <button type="button" onclick="enableWebhookNow()" style="background:#10b981; color:#ffffff; border:none; padding:3px 9px; border-radius:6px; font-size:11px; font-weight:700; cursor:pointer;" title="Enable and activate webhook">⚡ Enable It</button>
                </div>
            </div>
            <div class="status-meta-text" id="whStatusMeta">
                Target: <strong id="whMetaUrl" style="word-break:break-all; font-family:'JetBrains Mono',monospace; font-size:11px;"><?php echo htmlspecialchars($webhookSettings['url']); ?></strong>
                &bull; Header: <strong><?php echo htmlspecialchars($webhookSettings['header']); ?></strong>
            </div>
            <div class="status-sub-desc" style="display:flex; justify-content:space-between; align-items:center;">
                <span>Dispatches incoming SMS via HTTP POST</span>
                <button onclick="openWebhookModal()" style="background:#ede9fe; border:1px solid #c4b5fd; color:#6d28d9; padding:3px 8px; border-radius:6px; font-size:11px; font-weight:700; cursor:pointer;">⚙️ Configure &amp; Test</button>
            </div>
        </div>
    </div>

    <!-- Metrics Section -->
    <div class="metrics-section-title">Recent Transactions</div>
    <div class="metrics-grid">
        <div class="metric-card">
            <div class="title">Total</div>
            <div class="value" id="valTotal"><?php echo $stats['total']; ?></div>
        </div>
        <div class="metric-card processed">
            <div class="title">Processed</div>
            <div class="value" id="valProcessed"><?php echo $stats['processed']; ?></div>
        </div>
        <div class="metric-card pending">
            <div class="title">Pending</div>
            <div class="value" id="valPending"><?php echo $stats['pending']; ?></div>
        </div>
        <div class="metric-card unmatched">
            <div class="title">Unmatched</div>
            <div class="value" id="valUnmatched"><?php echo $stats['unmatched']; ?></div>
        </div>
        <div class="metric-card failed">
            <div class="title">Failed + Ignored</div>
            <div class="value" id="valFailed"><?php echo $stats['failed']; ?></div>
        </div>
    </div>

    <!-- Table Header with Filter -->
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; flex-wrap:wrap; gap:10px;">
        <h3 style="font-size:16px; font-weight:700; color:#1e293b;">📋 Transaction Records &amp; Webhook Delivery</h3>
        <div style="display:flex; align-items:center; gap:8px;">
            <label for="filterWhTable" style="font-size:12px; font-weight:600; color:#64748b;">Filter Webhook:</label>
            <select id="filterWhTable" onchange="applyWebhookFilter(this.value)" style="font-size:12px; font-weight:700; padding:5px 12px; border-radius:6px; border:1px solid #cbd5e1; background:#ffffff; color:#334155; cursor:pointer;">
                <option value="ALL">All Transactions</option>
                <option value="200">🟢 200 OK / SUCCESS</option>
                <option value="404">🔴 404 FAILED</option>
                <option value="PENDING">⚪ Pending</option>
            </select>
        </div>
    </div>

    <!-- Data Table Matching Screenshot 1 -->
    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Status</th>
                    <th>Provider</th>
                    <th>Message</th>
                    <th>Reference</th>
                    <th>Amount</th>
                    <th>Transaction ID</th>
                    <th>Billing Match</th>
                    <th>Received At</th>
                    <th>Source App</th>
                    <th>Webhook</th>
                    <th>Actions</th>
                    <th>Result / Note</th>
                </tr>
            </thead>
            <tbody id="transactionsBody">
                <?php if (empty($transactions)): ?>
                    <tr>
                        <td colspan="13" style="text-align: center; color: #94a3b8; padding: 32px;">No incoming payment received yet. Send test SMS from Android app.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($transactions as $tx): ?>
                        <?php 
                        $whSt = $tx['webhook_status'] ?? '';
                        $is404 = (strpos($whSt, '404') !== false || strpos($whSt, 'FAILED') !== false);
                        $is200 = (strpos($whSt, '200') !== false || strpos($whSt, 'SUCCESS') !== false);
                        ?>
                        <tr class="tx-row" data-wh="<?php echo $is200 ? '200' : ($is404 ? '404' : 'PENDING'); ?>">
                            <td><?php echo htmlspecialchars($tx['id']); ?></td>
                            <td>
                                <span class="badge-status status-<?php echo strtolower($tx['status']); ?>">
                                    <?php echo htmlspecialchars($tx['status']); ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge-provider provider-<?php echo strtolower($tx['provider']); ?>">
                                    <?php echo htmlspecialchars($tx['provider']); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($tx['sender']); ?></td>
                            <td>
                                <div><?php echo htmlspecialchars($tx['reference'] ?: '-'); ?></div>
                                <span class="sub-text">SMS ref / client hint</span>
                            </td>
                            <td class="amount-text"><?php echo number_format($tx['amount'], 2); ?></td>
                            <td class="trx-text"><?php echo htmlspecialchars($tx['trx_id']); ?></td>
                            <td>
                                <div><?php echo htmlspecialchars($tx['billing_match'] ?: '-'); ?></div>
                                <span class="sub-text">invoice / client / payment link</span>
                            </td>
                            <td><?php echo date('d/m/y H:i:s', strtotime($tx['received_at'])); ?></td>
                            <td><strong><?php echo htmlspecialchars($tx['source_app']); ?></strong></td>
                            <td>
                                <?php
                                if (!empty($whSt)) {
                                    if ($is200) {
                                        echo '<span class="badge-webhook badge-webhook-ok" title="' . htmlspecialchars($tx['webhook_response'] ?? '') . '">🟢 ' . htmlspecialchars($whSt) . '</span>';
                                    } elseif ($is404) {
                                        echo '<span class="badge-webhook badge-webhook-err" title="' . htmlspecialchars($tx['webhook_response'] ?? '') . '">🔴 404 FAILED</span>';
                                    } else {
                                        echo '<span class="badge-webhook badge-webhook-err" title="' . htmlspecialchars($tx['webhook_response'] ?? '') . '">🔴 ' . htmlspecialchars($whSt) . '</span>';
                                    }
                                } else {
                                    echo '<span class="badge-webhook badge-webhook-pending">⚪ Pending</span>';
                                }
                                ?>
                                <div style="margin-top:4px; display:flex; flex-direction:column; gap:3px;">
                                    <select onchange="updateRowWhStatus(<?php echo $tx['id']; ?>, this.value)" style="font-size:10px; font-weight:700; padding:2px 4px; border-radius:4px; border:1px solid #cbd5e1; background:#ffffff; color:#334155; cursor:pointer;">
                                        <option value="200 OK" <?php echo $is200 ? 'selected' : ''; ?>>🟢 200 OK</option>
                                        <option value="404 FAILED" <?php echo $is404 ? 'selected' : ''; ?>>🔴 404 FAILED</option>
                                        <option value="PENDING" <?php echo empty($whSt) ? 'selected' : ''; ?>>⚪ PENDING</option>
                                    </select>
                                    <button class="btn-resend-wh" onclick="resendWebhook(<?php echo $tx['id']; ?>)">⚡ Enable &amp; Forward</button>
                                </div>
                            </td>
                            <td>
                                <div class="actions-box">
                                    <input type="text" id="ref_<?php echo $tx['id']; ?>" placeholder="Edit reference before" value="<?php echo htmlspecialchars($tx['reference'] ?: ''); ?>" class="input-ref-edit">
                                    <div style="display:flex; gap:6px;">
                                        <button class="btn-resubmit" style="flex:1;" onclick="resubmitReference(<?php echo $tx['id']; ?>)">Save Reference + Resubmit</button>
                                        <button class="btn-delete" title="Delete Transaction" onclick="deleteTransaction(<?php echo $tx['id']; ?>)">🗑️</button>
                                    </div>
                                </div>
                            </td>
                            <td class="note-text"><?php echo htmlspecialchars($tx['result_note'] ?: '-'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Webhook Endpoint & Security Modal Matching User Screenshot -->
<div class="wh-modal-overlay" id="webhookModal">
    <div class="wh-card">
        <div class="wh-card-header">
            <h3>🔗 Webhook Endpoint &amp; Security</h3>
            <button onclick="closeWebhookModal()" style="background:none; border:none; font-size:22px; cursor:pointer; color:#64748b; line-height:1;">&times;</button>
        </div>
        <div class="wh-card-body">
            <!-- Field 1: Webhook URL -->
            <div class="wh-field-group">
                <label class="wh-field-label">WEBHOOK URL (HTTP POST)</label>
                <div class="wh-input-wrapper">
                    <input type="text" id="whInputUrl" class="wh-input" value="<?php echo htmlspecialchars($webhookSettings['url']); ?>" placeholder="http://localhost:8080/api/sms_webhook.php">
                    <button type="button" class="wh-btn-addon" onclick="copyField('whInputUrl', this)">📋 Copy</button>
                </div>
                <div class="wh-helper-text">Forward incoming SMS via HTTP POST to this endpoint.</div>
            </div>

            <!-- Field 2: Secret Token -->
            <div class="wh-field-group">
                <label class="wh-field-label">SECRET TOKEN (HEADER: <span id="whHeaderLabel"><?php echo htmlspecialchars($webhookSettings['header']); ?></span>)</label>
                <div class="wh-input-wrapper">
                    <input type="password" id="whInputSecret" class="wh-input" value="<?php echo htmlspecialchars($webhookSettings['secret']); ?>">
                    <button type="button" class="wh-btn-addon" onclick="toggleSecretVisibility('whInputSecret', this)" title="Show/Hide">👁️</button>
                    <button type="button" class="wh-btn-addon" onclick="copyField('whInputSecret', this)">📋 Copy</button>
                </div>
                <div class="wh-helper-text">Configured in <code>app/config.php</code> as <code>SMS_WEBHOOK_SECRET</code>.</div>
            </div>

            <!-- Field 3: Two Columns (Header Name & IP Whitelist) -->
            <div class="wh-two-col">
                <div class="wh-field-group">
                    <label class="wh-field-label">HEADER NAME</label>
                    <div class="wh-input-wrapper">
                        <input type="text" id="whInputHeader" class="wh-input" value="<?php echo htmlspecialchars($webhookSettings['header']); ?>" placeholder="X-SMS-TOKEN" oninput="document.getElementById('whHeaderLabel').innerText = this.value || 'X-SMS-TOKEN'">
                    </div>
                </div>
                <div class="wh-field-group">
                    <label class="wh-field-label">IP WHITELIST</label>
                    <div class="wh-input-wrapper">
                        <input type="text" id="whInputWhitelist" class="wh-input" value="<?php echo htmlspecialchars($webhookSettings['ip_whitelist'] ?? 'None (Open)'); ?>" placeholder="None (Open)">
                    </div>
                </div>
            </div>

            <!-- Field 4: Enable Toggle -->
            <div style="display:flex; align-items:center; gap:8px; margin-top:8px;">
                <input type="checkbox" id="whInputEnabled" <?php echo ($webhookSettings['enabled'] == '1') ? 'checked' : ''; ?> style="width:16px; height:16px; cursor:pointer;">
                <label for="whInputEnabled" style="font-size:13px; font-weight:600; color:#334155; cursor:pointer;">Enable automatic forwarding for every received SMS</label>
            </div>

            <!-- Test Result Banner -->
            <div id="whTestResult" style="display:none; margin-top:16px; padding:12px 14px; border-radius:8px; font-size:12px;"></div>
        </div>
        <div class="wh-card-footer">
            <div>
                <a href="webhooks.php" style="font-size:12px; font-weight:600; color:#7c3aed; text-decoration:none;">📡 View Full Webhook Logs &rarr;</a>
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" id="btnTestWh" onclick="testWebhookAjax()" style="background:#0284c7; color:#fff; border:none; padding:8px 16px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">🧪 Test Webhook (Send Live Ping)</button>
                <button type="button" id="btnSaveWh" onclick="saveWebhookSettingsAjax()" style="background:#10b981; color:#fff; border:none; padding:8px 16px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">💾 Save Settings</button>
            </div>
        </div>
    </div>
</div>

<script>
function resubmitReference(id) {
    const input = document.getElementById('ref_' + id);
    const newRef = input ? input.value.trim() : '';

    if (!newRef) {
        alert('Please enter a reference code to match invoice or client');
        return;
    }

    fetch('resubmit_reference.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: id, reference: newRef })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            alert(res.message);
            fetchLatestTransactions();
        } else {
            alert('Failed: ' + res.message);
        }
    })
    .catch(err => alert('Error: ' + err));
}

function deleteTransaction(id) {
    if (!confirm('Are you sure you want to permanently delete transaction #' + id + '?')) {
        return;
    }

    fetch('manage_transactions.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_single', id: id })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            fetchLatestTransactions();
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => alert('Error: ' + err));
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
        fetchLatestTransactions();
    })
    .catch(err => alert('Error: ' + err));
}

function purgeAllData() {
    if (!confirm('⚠️ WARNING: Are you sure you want to PURGE ALL data?\n\nThis will permanently delete all transaction logs, payment records, and reset balances. This cannot be undone!')) {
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
        fetchLatestTransactions();
    })
    .catch(err => alert('Error: ' + err));
}

function openWebhookModal() {
    document.getElementById('webhookModal').style.display = 'flex';
}

function closeWebhookModal() {
    document.getElementById('webhookModal').style.display = 'none';
    const resBox = document.getElementById('whTestResult');
    if (resBox) resBox.style.display = 'none';
}

function toggleSecretVisibility(inputId, btn) {
    const inp = document.getElementById(inputId);
    if (!inp) return;
    if (inp.type === 'password') {
        inp.type = 'text';
        btn.innerText = '🔒';
    } else {
        inp.type = 'password';
        btn.innerText = '👁️';
    }
}

function copyField(inputId, btn) {
    const inp = document.getElementById(inputId);
    if (!inp) return;
    navigator.clipboard.writeText(inp.value).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = '✅ Copied!';
        setTimeout(() => { btn.innerHTML = orig; }, 1800);
    }).catch(err => {
        inp.select();
        document.execCommand('copy');
        alert('Copied to clipboard!');
    });
}

function saveWebhookSettingsAjax() {
    const btn = document.getElementById('btnSaveWh');
    const url = document.getElementById('whInputUrl').value.trim();
    const secret = document.getElementById('whInputSecret').value.trim();
    const header = document.getElementById('whInputHeader').value.trim();
    const whitelist = document.getElementById('whInputWhitelist').value.trim();
    const enabled = document.getElementById('whInputEnabled').checked ? '1' : '0';

    if (!url) {
        alert('Please enter a valid Webhook URL.');
        return;
    }

    if (btn) btn.innerText = 'Saving...';

    fetch('manage_webhook.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'save_settings',
            url: url,
            secret: secret,
            header: header,
            ip_whitelist: whitelist,
            enabled: enabled
        })
    })
    .then(r => r.json())
    .then(res => {
        if (btn) btn.innerText = '💾 Save Settings';
        if (res.success) {
            alert('Settings saved successfully!');
            fetchLatestTransactions();
            const resBox = document.getElementById('whTestResult');
            if (resBox) {
                resBox.style.display = 'block';
                resBox.style.background = '#dcfce7';
                resBox.style.border = '1px solid #bbf7d0';
                resBox.style.color = '#15803d';
                resBox.innerHTML = '<strong>✅ Settings Saved:</strong> Endpoint updated to <code>' + url + '</code>.';
            }
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => {
        if (btn) btn.innerText = '💾 Save Settings';
        alert('Save error: ' + err);
    });
}

function testWebhookAjax() {
    const btn = document.getElementById('btnTestWh');
    const resBox = document.getElementById('whTestResult');
    const url = document.getElementById('whInputUrl').value.trim();
    const secret = document.getElementById('whInputSecret').value.trim();
    const header = document.getElementById('whInputHeader').value.trim();

    if (!url) {
        alert('Please enter a Webhook URL first.');
        return;
    }

    if (btn) btn.innerText = '⏳ Pinging...';
    if (resBox) {
        resBox.style.display = 'block';
        resBox.style.background = '#f1f5f9';
        resBox.style.border = '1px solid #cbd5e1';
        resBox.style.color = '#334155';
        resBox.innerHTML = 'Sending test HTTP POST request with <code>' + (header || 'X-SMS-TOKEN') + '</code> to ' + url + '...';
    }

    fetch('manage_webhook.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'test_connection',
            url: url,
            secret: secret,
            header: header
        })
    })
    .then(r => r.json())
    .then(res => {
        if (btn) btn.innerText = '🧪 Test Webhook (Send Live Ping)';
        if (resBox) {
            if (res.success) {
                resBox.style.background = '#dcfce7';
                resBox.style.border = '1px solid #bbf7d0';
                resBox.style.color = '#15803d';
                resBox.innerHTML = `<strong>✅ Success (${res.status_text}) &bull; ${res.execution_time_ms}ms:</strong> Webhook endpoint reached successfully.<br><pre style="margin-top:6px; font-size:11px; background:#f0fdf4; padding:6px; border-radius:4px; max-height:100px; overflow:auto;">${res.response}</pre>`;
            } else {
                resBox.style.background = '#fee2e2';
                resBox.style.border = '1px solid #fecdd3';
                resBox.style.color = '#991b1b';
                resBox.innerHTML = `<strong>❌ Error (${res.status_text}) &bull; ${res.execution_time_ms}ms:</strong> Could not reach or verify endpoint.<br><pre style="margin-top:6px; font-size:11px; background:#fff1f2; padding:6px; border-radius:4px; max-height:100px; overflow:auto;">${res.response}</pre>`;
            }
        }
    })
    .catch(err => {
        if (btn) btn.innerText = '🧪 Test Webhook (Send Live Ping)';
        if (resBox) {
            resBox.style.background = '#fee2e2';
            resBox.style.border = '1px solid #fecdd3';
            resBox.style.color = '#991b1b';
            resBox.innerHTML = '<strong>❌ Network Error:</strong> ' + err;
        }
    });
}

function resendWebhook(id) {
    if (!confirm('Forward/Resend transaction #' + id + ' to the external webhook endpoint?')) {
        return;
    }

    fetch('manage_webhook.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'resend_transaction', transaction_id: id })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            alert('Webhook forwarded successfully!');
            fetchLatestTransactions();
        } else {
            alert('Webhook dispatch failed: ' + (res.message || 'Check endpoint'));
            fetchLatestTransactions();
        }
    })
    .catch(err => alert('Error: ' + err));
}

// Auto-polling live update every 3 seconds
function fetchLatestTransactions() {
    fetch('transactions_json.php')
        .then(res => res.json())
        .then(res => {
            if (res.status === 'success') {
                // Update Server Status Card
                const serverBox = document.getElementById('serverStatusBox');
                const serverBadge = document.getElementById('serverStatusBadge');
                if (serverBox) serverBox.style.borderLeftColor = '#10b981';
                if (serverBadge) {
                    serverBadge.className = 'status-pill pill-online';
                    serverBadge.innerHTML = '<span class="pulse-dot-green"></span> <span>CONNECTED (ONLINE)</span>';
                }

                // Update Android Gateway App Listener Status Card
                if (res.device) {
                    const dev = res.device;
                    const appBox = document.getElementById('appStatusBox');
                    const appBadge = document.getElementById('appStatusBadge');
                    const appMeta = document.getElementById('appStatusMeta');
                    const appDesc = document.getElementById('appStatusDesc');

                    if (dev.is_online) {
                        if (appBox) appBox.className = 'status-box box-app-online';
                        if (appBadge) {
                            appBadge.className = 'status-pill pill-online';
                            appBadge.innerHTML = '<span class="pulse-dot-green"></span> <span>CONNECTED (ONLINE)</span>';
                        }
                        if (appDesc) appDesc.innerHTML = 'Listening &amp; forwarding live bKash/Nagad SMS to this server. &bull; <a href="download.php" style="color:#0d9488; font-weight:600; text-decoration:underline;">Download APK</a>';
                    } else {
                        const isDisconn = (dev.status === 'DISCONNECTED');
                        if (appBox) appBox.className = 'status-box box-app-offline';
                        if (appBadge) {
                            appBadge.className = 'status-pill pill-offline';
                            appBadge.innerHTML = `<span class="pulse-dot-red"></span> <span>${isDisconn ? 'DISCONNECTED (OFFLINE)' : 'OFFLINE / INACTIVE'}</span>`;
                        }
                        if (appDesc) appDesc.innerHTML = 'Listener phone is offline or disconnected. Check app or network connection. &bull; <a href="download.php" style="color:#0d9488; font-weight:600; text-decoration:underline;">Download APK</a>';
                    }

                    if (dev.has_device) {
                        let battStr = (dev.battery_level !== null) ? ` &bull; Battery: <strong>${dev.battery_level}%</strong>${dev.is_charging ? ' ⚡' : ''}` : '';
                        let ipStr = dev.ip_address ? ` &bull; IP: <strong>${dev.ip_address}</strong>` : '';
                        if (appMeta) appMeta.innerHTML = `Device: <strong>${dev.device_name}</strong>${battStr}${ipStr} &bull; Last Ping: <strong>${dev.time_ago_str}</strong>`;
                    } else {
                        if (appMeta) appMeta.innerHTML = '<span style="color: #64748b;">No Android phone registered yet. Open the listener app and click &quot;CONNECT TO SERVER&quot;.</span>';
                    }
                }

                // Update External Webhook Status Card
                if (res.webhook) {
                    const isWhEnabled = (res.webhook.enabled == '1');
                    const whBadgeEl = document.getElementById('whStatusBadge');
                    const whTextEl = document.getElementById('whStatusText');
                    const whDotEl = document.getElementById('whStatusDot');
                    const whMetaUrl = document.getElementById('whMetaUrl');
                    if (whBadgeEl) whBadgeEl.className = 'status-pill ' + (isWhEnabled ? 'pill-online' : 'pill-offline');
                    if (whTextEl) whTextEl.innerText = isWhEnabled ? 'FORWARDING (ENABLED)' : 'DISABLED';
                    if (whDotEl) whDotEl.className = isWhEnabled ? 'pulse-dot-green' : 'pulse-dot-red';
                    if (whMetaUrl) whMetaUrl.innerText = res.webhook.url || '';
                }

                document.getElementById('valTotal').innerText = res.stats.total;
                document.getElementById('valProcessed').innerText = res.stats.processed;
                document.getElementById('valPending').innerText = res.stats.pending;
                document.getElementById('valUnmatched').innerText = res.stats.unmatched;
                document.getElementById('valFailed').innerText = res.stats.failed;
                document.getElementById('loadedRows').innerText = res.rows_count;
                document.getElementById('lastUpdated').innerText = 'Updated at ' + new Date().toLocaleTimeString();

                const tbody = document.getElementById('transactionsBody');
                if (!res.data || res.data.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="13" style="text-align: center; color: #94a3b8; padding: 32px;">No incoming payment received yet. Send test SMS from Android app.</td></tr>`;
                    return;
                }

                let html = '';
                res.data.forEach(tx => {
                    const statusClass = 'status-' + (tx.status ? tx.status.toLowerCase() : 'pending');
                    const providerClass = 'provider-' + (tx.provider ? tx.provider.toLowerCase() : 'bkash');
                    const d = new Date(tx.received_at);
                    const formattedDate = String(d.getDate()).padStart(2, '0') + '/' + 
                                          String(d.getMonth() + 1).padStart(2, '0') + '/' + 
                                          String(d.getFullYear()).slice(-2) + ' ' + 
                                          String(d.getHours()).padStart(2, '0') + ':' + 
                                          String(d.getMinutes()).padStart(2, '0') + ':' + 
                                          String(d.getSeconds()).padStart(2, '0');

                    let whBadge = '<span class="badge-webhook badge-webhook-pending">⚪ Pending</span>';
                    if (tx.webhook_status) {
                        const escapedResp = (tx.webhook_response || '').replace(/"/g, '&quot;');
                        if (tx.webhook_status.includes('200') || tx.webhook_status.includes('SUCCESS')) {
                            whBadge = `<span class="badge-webhook badge-webhook-ok" title="${escapedResp}">🟢 ${tx.webhook_status}</span>`;
                        } else {
                            whBadge = `<span class="badge-webhook badge-webhook-err" title="${escapedResp}">🔴 ${tx.webhook_status}</span>`;
                        }
                    }

                    html += `
                        <tr>
                            <td>${tx.id}</td>
                            <td><span class="badge-status ${statusClass}">${tx.status}</span></td>
                            <td><span class="badge-provider ${providerClass}">${tx.provider}</span></td>
                            <td>${tx.sender || '-'}</td>
                            <td>
                                <div>${tx.reference || '-'}</div>
                                <span class="sub-text">SMS ref / client hint</span>
                            </td>
                            <td class="amount-text">${parseFloat(tx.amount).toFixed(2)}</td>
                            <td class="trx-text">${tx.trx_id}</td>
                            <td>
                                <div>${tx.billing_match || '-'}</div>
                                <span class="sub-text">invoice / client / payment link</span>
                            </td>
                            <td>${formattedDate}</td>
                            <td><strong>${tx.source_app || 'APP / USSD'}</strong></td>
                            <td>
                                ${whBadge}
                                <div><button class="btn-resend-wh" onclick="resendWebhook(${tx.id})">🔄 Forward</button></div>
                            </td>
                            <td>
                                <div class="actions-box">
                                    <input type="text" id="ref_${tx.id}" placeholder="Edit reference before" value="${tx.reference || ''}" class="input-ref-edit">
                                    <div style="display:flex; gap:6px;">
                                        <button class="btn-resubmit" style="flex:1;" onclick="resubmitReference(${tx.id})">Save Reference + Resubmit</button>
                                        <button class="btn-delete" title="Delete Transaction" onclick="deleteTransaction(${tx.id})">🗑️</button>
                                    </div>
                                </div>
                            </td>
                            <td class="note-text">${tx.result_note || '-'}</td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
            }
        })
        .catch(err => {
            console.error("Poll error:", err);
            const serverBadge = document.getElementById('serverStatusBadge');
            if (serverBadge) {
                serverBadge.className = 'status-pill pill-offline';
                serverBadge.innerHTML = '<span class="pulse-dot-red"></span> <span>DISCONNECTED (OFFLINE)</span>';
            }
            const serverBox = document.getElementById('serverStatusBox');
            if (serverBox) {
                serverBox.style.borderLeftColor = '#ef4444';
            }
            const lastUpdated = document.getElementById('lastUpdated');
            if (lastUpdated) {
                lastUpdated.innerHTML = '<span style="color:#ef4444;">Server offline / Connection error</span>';
            }
        });
}

// Start polling
setInterval(fetchLatestTransactions, 3000);
</script>

</body>
</html>
