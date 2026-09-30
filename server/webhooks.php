<?php
/**
 * External Webhook Management & Live Delivery Logs
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/webhook_helper.php';

requireAuth();
$currentUser = getCurrentUser();
$pdo = getDbConnection();
ensureWebhookTables($pdo);

$message = '';
$error = '';

// Handle AJAX actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true);
    if (!$data) {
        $data = $_POST;
    }

    $action = $data['action'] ?? '';

    if ($action === 'test_webhook') {
        header('Content-Type: application/json; charset=utf-8');
        $webhookId = (int)($data['id'] ?? 0);
        $testData = [
            'id' => 9999,
            'status' => 'PROCESSED',
            'provider' => 'BKASH',
            'sender' => '01712345678',
            'reference' => 'DEMO-INV-101',
            'amount' => '1500.00',
            'trx_id' => 'TEST' . strtoupper(substr(md5(time()), 0, 6)),
            'billing_match' => 'client:913',
            'result_note' => 'Test webhook notification from bKash & Nagad Payment Gateway.',
            'raw_sms' => 'You have received Tk 1500.00 from 01712345678. Ref DEMO-INV-101. TrxID TEST1234 at ' . date('d/m/Y H:i') . '.',
            'received_at' => date('Y-m-d H:i:s')
        ];

        $res = dispatchWebhooks($pdo, 'payment.test', $testData, $webhookId);
        echo json_encode($res);
        exit;
    }

    if ($action === 'save_webhook') {
        header('Content-Type: application/json; charset=utf-8');
        $id = (int)($data['id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $url = trim($data['url'] ?? '');
        $secretKey = trim($data['secret_key'] ?? '');
        $events = trim($data['events'] ?? 'all');
        $isActive = isset($data['is_active']) ? (int)$data['is_active'] : 1;

        if (empty($name) || empty($url)) {
            echo json_encode(['success' => false, 'message' => 'Name and External URL are required.']);
            exit;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            echo json_encode(['success' => false, 'message' => 'Invalid URL format. Must start with http:// or https://']);
            exit;
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE webhooks SET name = ?, url = ?, secret_key = ?, events = ?, is_active = ? WHERE id = ?");
            $stmt->execute([$name, $url, $secretKey, $events, $isActive, $id]);
            echo json_encode(['success' => true, 'message' => 'Webhook endpoint updated successfully!']);
        } else {
            $stmt = $pdo->prepare("INSERT INTO webhooks (name, url, secret_key, events, is_active) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$name, $url, $secretKey, $events, $isActive]);
            echo json_encode(['success' => true, 'message' => 'External Webhook added successfully!']);
        }
        exit;
    }

    if ($action === 'delete_webhook') {
        header('Content-Type: application/json; charset=utf-8');
        $id = (int)($data['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("DELETE FROM webhooks WHERE id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM webhook_logs WHERE webhook_id = ?")->execute([$id]);
            echo json_encode(['success' => true, 'message' => 'Webhook deleted successfully!']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid ID']);
        }
        exit;
    }

    if ($action === 'toggle_webhook') {
        header('Content-Type: application/json; charset=utf-8');
        $id = (int)($data['id'] ?? 0);
        $isActive = (int)($data['is_active'] ?? 0);
        $pdo->prepare("UPDATE webhooks SET is_active = ? WHERE id = ?")->execute([$isActive, $id]);
        echo json_encode(['success' => true, 'message' => 'Status updated!']);
        exit;
    }

    if ($action === 'redeliver') {
        header('Content-Type: application/json; charset=utf-8');
        $logId = (int)($data['log_id'] ?? 0);
        $res = redeliverWebhookLog($pdo, $logId);
        echo json_encode($res);
        exit;
    }

    if ($action === 'add_local_receiver') {
        header('Content-Type: application/json; charset=utf-8');
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'];
        $dir = dirname($_SERVER['SCRIPT_NAME']);
        $dir = ($dir === '/' || $dir === '\\' || $dir === '.') ? '' : rtrim(str_replace('\\', '/', $dir), '/');
        $localReceiverUrl = $proto . $host . $dir . '/webhook_receiver.php';

        $check = $pdo->prepare("SELECT id FROM webhooks WHERE url = ? LIMIT 1");
        $check->execute([$localReceiverUrl]);
        if ($check->fetch()) {
            echo json_encode(['success' => true, 'message' => 'Local test receiver is already added!']);
            exit;
        }

        $ins = $pdo->prepare("INSERT INTO webhooks (name, url, secret_key, events, is_active) VALUES (?, ?, ?, 'all', 1)");
        $ins->execute(['Local Test Receiver', $localReceiverUrl, 'whsec_local_test_key']);

        echo json_encode(['success' => true, 'message' => 'Local test receiver added successfully!']);
        exit;
    }

    if ($action === 'clear_logs') {
        header('Content-Type: application/json; charset=utf-8');
        $pdo->exec("DELETE FROM webhook_logs");
        echo json_encode(['success' => true, 'message' => 'Webhook delivery logs cleared!']);
        exit;
    }
}

// Fetch Webhooks
$webhooksStmt = $pdo->query("SELECT * FROM webhooks ORDER BY id DESC");
$webhooks = $webhooksStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch Webhook Logs
$logsStmt = $pdo->query("
    SELECT l.*, w.name as webhook_name 
    FROM webhook_logs l
    LEFT JOIN webhooks w ON l.webhook_id = w.id
    ORDER BY l.id DESC LIMIT 50
");
$logs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

// Summary Stats
$totalWebhooks = count($webhooks);
$activeWebhooks = count(array_filter($webhooks, fn($w) => $w['is_active'] == 1));
$totalLogsCount = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs")->fetchColumn();
$successLogsCount = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs WHERE status = 'SUCCESS'")->fetchColumn();
$whGlobalSettings = getWebhookSettings($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Webhooks & External API Integrations - Payment Gateway</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background-color: #0b1329;
            color: #f8fafc;
            min-height: 100vh;
            padding: 24px;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
        }
        /* Top Navigation */
        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            background: #111e38;
            border: 1px solid #1e293b;
            border-radius: 12px;
            padding: 14px 20px;
            margin-bottom: 24px;
        }
        .nav-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .nav-links a {
            color: #94a3b8;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            padding: 6px 12px;
            border-radius: 6px;
            background: #1e293b;
            border: 1px solid #334155;
            transition: all 0.15s;
        }
        .nav-links a:hover {
            color: #14b8a6;
            border-color: #0d9488;
        }
        .user-nav {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        /* Hero / Page Header */
        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }
        .page-title h1 {
            font-size: 24px;
            font-weight: 800;
            display: flex;
            align-items: center;
            gap: 10px;
            color: #f8fafc;
        }
        .page-title p {
            font-size: 14px;
            color: #94a3b8;
            margin-top: 4px;
        }
        .btn-add {
            background: linear-gradient(135deg, #0d9488 0%, #0891b2 100%);
            color: white;
            border: none;
            padding: 10px 18px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 4px 12px rgba(13, 148, 136, 0.3);
            transition: all 0.2s;
        }
        .btn-add:hover {
            transform: translateY(-1px);
            opacity: 0.95;
        }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }
        .stat-card {
            background: #111e38;
            border: 1px solid #1e293b;
            border-radius: 12px;
            padding: 18px 20px;
        }
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            color: #94a3b8;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .stat-value {
            font-size: 26px;
            font-weight: 800;
            color: #f8fafc;
            margin-top: 6px;
        }
        .stat-sub {
            font-size: 12px;
            color: #64748b;
            margin-top: 4px;
        }

        /* Cards & Tables */
        .card {
            background: #111e38;
            border: 1px solid #1e293b;
            border-radius: 12px;
            overflow: hidden;
            margin-bottom: 28px;
        }
        .card-header {
            padding: 16px 20px;
            border-bottom: 1px solid #1e293b;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .card-header h2 {
            font-size: 16px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 13px;
        }
        th {
            background: #0f172a;
            color: #94a3b8;
            font-weight: 700;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 12px 18px;
            border-bottom: 1px solid #1e293b;
        }
        td {
            padding: 14px 18px;
            border-bottom: 1px solid #1e293b;
            color: #cbd5e1;
            vertical-align: middle;
        }
        tr:last-child td {
            border-bottom: none;
        }
        tr:hover td {
            background: rgba(255, 255, 255, 0.02);
        }

        .code-url {
            font-family: 'JetBrains Mono', monospace;
            font-size: 12px;
            color: #38bdf8;
            word-break: break-all;
        }
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
        }
        .badge-active { background: rgba(16, 185, 129, 0.15); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.3); }
        .badge-inactive { background: rgba(148, 163, 184, 0.15); color: #94a3b8; border: 1px solid rgba(148, 163, 184, 0.3); }
        .badge-200 { background: rgba(16, 185, 129, 0.15); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.3); }
        .badge-err { background: rgba(239, 68, 68, 0.15); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }
        .badge-event { background: rgba(56, 189, 248, 0.15); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.3); margin: 2px; }

        .btn-action {
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all 0.15s;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            text-decoration: none;
        }
        .btn-test { background: #0e7490; color: #fff; border-color: #0891b2; }
        .btn-test:hover { background: #0891b2; }
        .btn-edit { background: #1e293b; color: #cbd5e1; border-color: #334155; }
        .btn-edit:hover { background: #334155; color: #fff; }
        .btn-del { background: rgba(239, 68, 68, 0.15); color: #f87171; border-color: rgba(239, 68, 68, 0.3); }
        .btn-del:hover { background: rgba(239, 68, 68, 0.25); }

        /* Modal */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.75);
            backdrop-filter: blur(4px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 16px;
        }
        .modal-box {
            background: #111e38;
            border: 1px solid #1e293b;
            border-radius: 16px;
            width: 100%;
            max-width: 580px;
            padding: 24px 28px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6);
            max-height: 90vh;
            overflow-y: auto;
        }
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }
        .modal-header h3 {
            font-size: 18px;
            font-weight: 700;
        }
        .btn-close {
            background: none;
            border: none;
            color: #94a3b8;
            font-size: 20px;
            cursor: pointer;
        }
        .form-group {
            margin-bottom: 16px;
        }
        label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #cbd5e1;
            margin-bottom: 6px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        input[type="text"], input[type="url"], select {
            width: 100%;
            background: #0b1329;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 10px 14px;
            color: #f8fafc;
            font-size: 13px;
            outline: none;
        }
        input:focus, select:focus {
            border-color: #0d9488;
        }
        .checkbox-group {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 6px;
        }
        .checkbox-label {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            color: #cbd5e1;
            cursor: pointer;
            text-transform: none;
        }

        /* Documentation Accordion */
        .doc-box {
            background: #0f172a;
            border: 1px solid #1e293b;
            border-radius: 10px;
            padding: 18px;
            margin-top: 20px;
        }
        .doc-box h4 {
            font-size: 14px;
            color: #38bdf8;
            margin-bottom: 10px;
        }
        pre {
            background: #050b18;
            border: 1px solid #1e293b;
            border-radius: 8px;
            padding: 12px 16px;
            font-family: 'JetBrains Mono', monospace;
            font-size: 12px;
            color: #a5f3fc;
            overflow-x: auto;
            margin: 10px 0;
        }
    </style>
</head>
<body>

<div class="container">
    <!-- Top Bar -->
    <div class="top-bar">
        <div class="nav-links">
            <a href="viewer.php">&larr; Payment Viewer</a>
            <a href="sms_table.php">📊 SMS Table</a>
            <a href="billing_history.php">💳 Billing History</a>
            <a href="test_simulator.php">📱 Simulator</a>
            <a href="download.php" style="color:#2dd4bf; font-weight:700;">📲 Download APK</a>
        </div>
        <div class="user-nav">
            <span style="font-size:12px; font-weight:600; color:#38bdf8; background:#1e293b; padding:5px 12px; border-radius:20px; border:1px solid #334155;">👤 <?php echo htmlspecialchars($currentUser['username']); ?></span>
            <a href="change_password.php" style="color:#14b8a6; text-decoration:none; font-size:12px; font-weight:600; background:#1e293b; padding:5px 10px; border-radius:6px; border:1px solid #334155;">🔑 Password</a>
            <a href="logout.php" style="color:#f87171; text-decoration:none; font-size:12px; font-weight:600; background:#1e293b; padding:5px 10px; border-radius:6px; border:1px solid #334155;">🚪 Logout</a>
        </div>
    </div>

    <!-- Header -->
    <div class="page-header">
        <div class="page-title">
            <h1>🔗 Webhook & External API Integrations</h1>
            <p>Connect your external billing software, CRM, WHMCS, Radius, or custom API to receive instant real-time payment notifications</p>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <button class="btn-add" onclick="openAddModal()">➕ Add External Webhook URL</button>
            <button class="btn-add" style="background:#0284c7; box-shadow:0 4px 12px rgba(2, 132, 199, 0.3);" onclick="addLocalTestReceiver()">📥 Add Local Receiver</button>
            <a href="webhook_receiver.php" target="_blank" class="btn-add" style="background:#334155; text-decoration:none; box-shadow:none;">👁️ View Payloads</a>
            <a href="webhook_stream.php?token=BKASH_PERSONAL_2026_SECRET_KEY" target="_blank" class="btn-add" style="background:#7c3aed; text-decoration:none; box-shadow:0 4px 12px rgba(124, 58, 237, 0.3);">📡 Live SSE Stream</a>
        </div>
    </div>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-label">Total Endpoints</div>
            <div class="stat-value"><?php echo $totalWebhooks; ?></div>
            <div class="stat-sub"><?php echo $activeWebhooks; ?> Active / Enabled</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Total Dispatched</div>
            <div class="stat-value"><?php echo $totalLogsCount; ?></div>
            <div class="stat-sub">Webhook notifications sent</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Delivery Success</div>
            <div class="stat-value" style="color: #34d399;"><?php echo $totalLogsCount > 0 ? round(($successLogsCount / $totalLogsCount) * 100) . '%' : '100%'; ?></div>
            <div class="stat-sub"><?php echo $successLogsCount; ?> Successful HTTP 2xx</div>
        </div>
    </div>

    <!-- Dedicated Webhook Endpoint & Security Box Matching User Interface -->
    <div class="card" style="background:#ffffff; color:#1e293b; border:1px solid #e2e8f0; margin-bottom:28px;">
        <div class="card-header" style="background:#ffffff; border-bottom:1px solid #f1f5f9;">
            <h2 style="color:#0f172a; font-size:16px;">🔗 Webhook Endpoint &amp; Security</h2>
            <div style="display:flex; align-items:center; gap:8px;">
                <span id="badgeGlobalWh" style="font-size:12px; font-weight:700; color:<?php echo ($whGlobalSettings['enabled'] == '1') ? '#15803d' : '#991b1b'; ?>; background:<?php echo ($whGlobalSettings['enabled'] == '1') ? '#dcfce7' : '#fee2e2'; ?>; padding:4px 12px; border-radius:20px;">
                    <?php echo ($whGlobalSettings['enabled'] == '1') ? '🟢 Forwarder Enabled' : '🔴 Disabled'; ?>
                </span>
            </div>
        </div>
        <div style="padding:22px 24px;">
            <!-- Field 1: Webhook URL -->
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:11px; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:6px;">WEBHOOK URL (HTTP POST)</label>
                <div style="display:flex; border:1px solid #cbd5e1; border-radius:6px; background:#ffffff; overflow:hidden;">
                    <input type="text" id="globalWhUrl" value="<?php echo htmlspecialchars($whGlobalSettings['url']); ?>" placeholder="http://localhost:8000/api/sms_webhook.php" style="flex:1; padding:9px 12px; border:none; outline:none; font-family:'JetBrains Mono',monospace; font-size:13px; color:#1e293b; background:transparent;">
                    <button type="button" onclick="copyToClip('globalWhUrl', this)" style="background:#f8fafc; border:none; border-left:1px solid #e2e8f0; padding:9px 14px; font-size:12px; font-weight:600; color:#475569; cursor:pointer;">📋 Copy</button>
                </div>
                <div style="font-size:12px; color:#64748b; margin-top:4px;">Forward incoming SMS via HTTP POST to this endpoint.</div>
            </div>

            <!-- Field 2: Secret Token -->
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:11px; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:6px;">SECRET TOKEN (HEADER: <span id="lblWhHeader"><?php echo htmlspecialchars($whGlobalSettings['header']); ?></span>)</label>
                <div style="display:flex; border:1px solid #cbd5e1; border-radius:6px; background:#ffffff; overflow:hidden;">
                    <input type="password" id="globalWhSecret" value="<?php echo htmlspecialchars($whGlobalSettings['secret']); ?>" style="flex:1; padding:9px 12px; border:none; outline:none; font-family:'JetBrains Mono',monospace; font-size:13px; color:#1e293b; background:transparent;">
                    <button type="button" onclick="toggleSecret('globalWhSecret', this)" style="background:#f8fafc; border:none; border-left:1px solid #e2e8f0; padding:9px 14px; font-size:12px; font-weight:600; color:#475569; cursor:pointer;" title="Show/Hide">👁️</button>
                    <button type="button" onclick="copyToClip('globalWhSecret', this)" style="background:#f8fafc; border:none; border-left:1px solid #e2e8f0; padding:9px 14px; font-size:12px; font-weight:600; color:#475569; cursor:pointer;">📋 Copy</button>
                </div>
                <div style="font-size:12px; color:#64748b; margin-top:4px;">Configured in <code>app/config.php</code> as <code>SMS_WEBHOOK_SECRET</code>.</div>
            </div>

            <!-- Field 3: Two Columns -->
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
                <div>
                    <label style="display:block; font-size:11px; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:6px;">HEADER NAME</label>
                    <div style="display:flex; border:1px solid #cbd5e1; border-radius:6px; background:#ffffff; overflow:hidden;">
                        <input type="text" id="globalWhHeader" value="<?php echo htmlspecialchars($whGlobalSettings['header']); ?>" oninput="document.getElementById('lblWhHeader').innerText = this.value || 'X-SMS-TOKEN'" style="width:100%; padding:9px 12px; border:none; outline:none; font-size:13px; color:#1e293b; background:transparent;">
                    </div>
                </div>
                <div>
                    <label style="display:block; font-size:11px; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:6px;">IP WHITELIST</label>
                    <div style="display:flex; border:1px solid #cbd5e1; border-radius:6px; background:#ffffff; overflow:hidden;">
                        <input type="text" id="globalWhWhitelist" value="<?php echo htmlspecialchars($whGlobalSettings['ip_whitelist'] ?? 'None (Open)'); ?>" style="width:100%; padding:9px 12px; border:none; outline:none; font-size:13px; color:#1e293b; background:transparent;">
                    </div>
                </div>
            </div>

            <!-- Toggle -->
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:18px;">
                <input type="checkbox" id="globalWhEnabled" <?php echo ($whGlobalSettings['enabled'] == '1') ? 'checked' : ''; ?> style="width:16px; height:16px; cursor:pointer;">
                <label for="globalWhEnabled" style="font-size:13px; font-weight:600; color:#334155; cursor:pointer;">Automatically forward every incoming SMS to this Webhook endpoint</label>
            </div>

            <!-- Action buttons & Test result -->
            <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                <button type="button" id="btnTestGlobal" onclick="testGlobalWebhook()" style="background:#0284c7; color:#fff; border:none; padding:9px 16px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">🧪 Test Webhook (Send Live Ping)</button>
                <button type="button" id="btnSaveGlobal" onclick="saveGlobalWebhook()" style="background:#10b981; color:#fff; border:none; padding:9px 16px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">💾 Save Webhook Settings</button>
            </div>

            <div id="globalWhResult" style="display:none; margin-top:16px; padding:12px 14px; border-radius:8px; font-size:12px;"></div>
        </div>
    </div>

    <!-- Webhooks Table -->
    <div class="card">
        <div class="card-header">
            <h2>📡 Configured Webhook Endpoints (External URLs)</h2>
            <button class="btn-add" style="font-size:12px; padding:6px 12px;" onclick="openAddModal()">➕ New Webhook</button>
        </div>
        <table>
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 180px;">Name / Service</th>
                    <th>Target URL</th>
                    <th style="width: 140px;">Subscribed Events</th>
                    <th style="width: 100px;">Status</th>
                    <th style="width: 220px; text-align: right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($webhooks)): ?>
                    <tr>
                        <td colspan="6" style="text-align: center; color: #94a3b8; padding: 36px;">
                            No external webhook URLs configured yet. Click <strong>"Add External Webhook URL"</strong> to connect your billing API.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($webhooks as $wh): ?>
                        <tr>
                            <td>#<?php echo $wh['id']; ?></td>
                            <td><strong><?php echo htmlspecialchars($wh['name']); ?></strong></td>
                            <td>
                                <div class="code-url"><?php echo htmlspecialchars($wh['url']); ?></div>
                                <?php if (!empty($wh['secret_key'])): ?>
                                    <div style="font-size: 11px; color: #64748b; margin-top: 4px;">
                                        Secret: <code><?php echo htmlspecialchars(substr($wh['secret_key'], 0, 6) . '...' . substr($wh['secret_key'], -4)); ?></code>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php 
                                $evList = explode(',', $wh['events'] ?? 'all');
                                foreach ($evList as $ev): ?>
                                    <span class="badge badge-event"><?php echo htmlspecialchars(trim($ev)); ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td>
                                <?php if ($wh['is_active']): ?>
                                    <span class="badge badge-active">🟢 Active</span>
                                <?php else: ?>
                                    <span class="badge badge-inactive">⚪ Disabled</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: right;">
                                <button class="btn-action btn-test" onclick="testWebhook(<?php echo $wh['id']; ?>)">⚡ Ping Test</button>
                                <button class="btn-action btn-edit" onclick='openEditModal(<?php echo json_encode($wh); ?>)'>✏️ Edit</button>
                                <button class="btn-action btn-del" onclick="deleteWebhook(<?php echo $wh['id']; ?>)">🗑️</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Webhook Delivery Logs -->
    <div class="card">
        <div class="card-header">
            <h2>📋 Real-Time Webhook Delivery Logs</h2>
            <div>
                <button class="btn-action btn-del" onclick="clearLogs()">🧹 Clear Logs</button>
                <button class="btn-action btn-edit" onclick="location.reload()">🔄 Refresh</button>
            </div>
        </div>
        <table>
            <thead>
                <tr>
                    <th style="width: 140px;">Timestamp</th>
                    <th style="width: 140px;">Event</th>
                    <th>Target Destination</th>
                    <th style="width: 90px;">HTTP Code</th>
                    <th style="width: 90px;">Latency</th>
                    <th style="width: 100px;">Status</th>
                    <th style="width: 140px; text-align: center;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; color: #94a3b8; padding: 36px;">
                            No webhook deliveries recorded yet. When a payment is received or when you click "Ping Test", logs will appear here.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td style="font-size: 12px; color: #94a3b8;"><?php echo htmlspecialchars($log['created_at']); ?></td>
                            <td><span class="badge badge-event"><?php echo htmlspecialchars($log['event']); ?></span></td>
                            <td>
                                <div style="font-weight: 600; color: #f8fafc; font-size: 12px;"><?php echo htmlspecialchars($log['webhook_name'] ?? 'Custom Endpoint'); ?></div>
                                <div class="code-url"><?php echo htmlspecialchars($log['url']); ?></div>
                            </td>
                            <td>
                                <?php if ($log['response_code'] >= 200 && $log['response_code'] < 300): ?>
                                    <span class="badge badge-200"><?php echo $log['response_code']; ?> OK</span>
                                <?php else: ?>
                                    <span class="badge badge-err"><?php echo $log['response_code'] ?: 'ERR'; ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size: 12px; color: #a5f3fc; font-family: monospace;"><?php echo $log['execution_time_ms']; ?>ms</td>
                            <td>
                                <?php if ($log['status'] === 'SUCCESS'): ?>
                                    <span class="badge badge-active">SUCCESS</span>
                                <?php else: ?>
                                    <span class="badge badge-err">FAILED</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center; white-space: nowrap;">
                                <button class="btn-action btn-test" style="font-size: 11px; padding: 3px 7px;" onclick="redeliverLog(<?php echo $log['id']; ?>)">🔁 Resend</button>
                                <button class="btn-action btn-edit" style="font-size: 11px; padding: 3px 7px;" onclick='viewLogDetails(<?php echo json_encode($log); ?>)'>🔍 View</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Live Real-Time Webhook Event Stream (SSE) Monitor -->
    <div class="card" style="background:#0f172a; border:1px solid #1e293b; margin-bottom:28px;">
        <div class="card-header" style="background:#111e38; border-bottom:1px solid #1e293b;">
            <h2 style="font-size:15px; color:#f8fafc;">📡 Live Webhook Event Stream (Real-Time SSE)</h2>
            <div style="display:flex; align-items:center; gap:8px;">
                <span id="sseStatusBadge" class="badge badge-active"><span style="width:6px; height:6px; border-radius:50%; background:#10b981; display:inline-block;"></span> STREAM CONNECTED</span>
                <a href="webhook_stream.php?token=BKASH_PERSONAL_2026_SECRET_KEY" target="_blank" style="color:#38bdf8; font-size:12px; text-decoration:none; background:#1e293b; padding:4px 10px; border-radius:6px; border:1px solid #334155;">Open Raw SSE Stream &rarr;</a>
            </div>
        </div>
        <div style="padding:16px;">
            <div style="font-size:12px; color:#94a3b8; margin-bottom:8px;">
                Live payment events and delivery notifications streamed in real-time via Server-Sent Events (<code>/webhook_stream.php</code>):
            </div>
            <div id="liveStreamFeed" style="background:#050b18; border:1px solid #1e293b; border-radius:8px; padding:12px 14px; font-family:'JetBrains Mono', monospace; font-size:12px; max-height:160px; overflow-y:auto; color:#a5f3fc;">
                <div style="color:#64748b;">[Connecting to live webhook event stream...]</div>
            </div>
        </div>
    </div>

    <!-- Documentation Box -->
    <div class="doc-box">
        <h4>📖 Main Webhook REST API & Event Stream Endpoints</h4>
        <p style="font-size: 13px; color: #94a3b8; margin-bottom: 12px;">
            Your payment gateway provides full programmatic access to manage webhooks and consume real-time payment streams:
        </p>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap:16px; margin-bottom:16px;">
            <div style="background:#050b18; padding:14px; border-radius:8px; border:1px solid #1e293b;">
                <div style="font-weight:700; color:#38bdf8; font-size:13px; margin-bottom:6px;">🚀 Main Webhook REST API</div>
                <div class="code-url" style="margin-bottom:8px;">POST /webhook_api.php</div>
                <div style="font-size:12px; color:#cbd5e1; line-height:1.5;">
                    &bull; <code>action=list</code> : List all registered endpoints<br>
                    &bull; <code>action=create</code> : Register new webhook URL<br>
                    &bull; <code>action=test</code> : Trigger instant test ping<br>
                    &bull; <code>action=redeliver</code> : Resend past webhook by <code>log_id</code><br>
                    &bull; <code>action=dispatch</code> : Dispatch custom payment event
                </div>
            </div>
            <div style="background:#050b18; padding:14px; border-radius:8px; border:1px solid #1e293b;">
                <div style="font-weight:700; color:#c084fc; font-size:13px; margin-bottom:6px;">📡 Real-Time Event Stream (SSE)</div>
                <div class="code-url" style="color:#c084fc; margin-bottom:8px;">GET /webhook_stream.php?token=...</div>
                <div style="font-size:12px; color:#cbd5e1; line-height:1.5;">
                    &bull; Real-time <code>text/event-stream</code> push<br>
                    &bull; Zero polling required, push notifications<br>
                    &bull; Streams <code>payment.processed</code>, <code>payment.unmatched</code><br>
                    &bull; Auto-reconnect &amp; keep-alive heartbeat
                </div>
            </div>
        </div>

        <h4 style="margin-top:16px;">📦 Webhook Payload Format</h4>
        <pre>{
  "event": "payment.processed",
  "event_id": "evt_66f81a2b3c4d5",
  "timestamp": 1727618400,
  "datetime": "2026-09-29 20:10:00",
  "data": {
    "id": 105,
    "provider": "BKASH",
    "status": "PROCESSED",
    "sender": "01712345678",
    "reference": "myhome2",
    "amount": "1200.00",
    "trx_id": "9ABCDE1235",
    "billing_match": "client:913",
    "result_note": "Stored as advance payment.",
    "raw_sms": "You have received Tk 1200.00 from 01712345678...",
    "received_at": "2026-09-29 20:10:00"
  }
}</pre>
        <p style="font-size: 12px; color: #64748b;">
            💡 <strong>Security Tip:</strong> Verify incoming webhooks in your external server using the <code>X-Gateway-Signature</code> header: <code>hash_hmac('sha256', $rawBody, $yourSecretKey)</code>.
        </p>
    </div>
</div>

<!-- Add / Edit Modal -->
<div class="modal-overlay" id="webhookModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 id="modalTitle">➕ Add External Webhook URL</h3>
            <button class="btn-close" onclick="closeModal('webhookModal')">&times;</button>
        </div>
        <form id="webhookForm" onsubmit="handleSaveWebhook(event)">
            <input type="hidden" id="wh_id" value="0">

            <div class="form-group">
                <label for="wh_name">Webhook Name / Description</label>
                <input type="text" id="wh_name" required placeholder="e.g. WHMCS Billing, MikroTik Radius, Custom API">
            </div>

            <div class="form-group">
                <label for="wh_url">External Target URL (Endpoint)</label>
                <input type="url" id="wh_url" required placeholder="https://your-domain.com/api/payment_webhook">
            </div>

            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                    <label style="margin-bottom:0;" for="wh_secret">Secret Key (For HMAC SHA256 Signature)</label>
                    <button type="button" onclick="generateSecret()" style="background:none; border:none; color:#14b8a6; font-size:11px; cursor:pointer; font-weight:600;">⚡ Generate Random</button>
                </div>
                <input type="text" id="wh_secret" placeholder="Optional secret key for signature verification">
            </div>

            <div class="form-group">
                <label>Subscribed Events</label>
                <div class="checkbox-group">
                    <label class="checkbox-label"><input type="checkbox" id="ev_all" value="all" checked onchange="handleAllEventsToggle(this)"> All Events</label>
                    <label class="checkbox-label"><input type="checkbox" class="ev-sub" value="payment.processed"> payment.processed</label>
                    <label class="checkbox-label"><input type="checkbox" class="ev-sub" value="payment.unmatched"> payment.unmatched</label>
                    <label class="checkbox-label"><input type="checkbox" class="ev-sub" value="payment.updated"> payment.updated</label>
                </div>
            </div>

            <div class="form-group">
                <label class="checkbox-label" style="font-weight:600; color:#f8fafc;">
                    <input type="checkbox" id="wh_active" checked> Enable this Webhook
                </label>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:24px;">
                <button type="button" class="btn-action btn-edit" onclick="closeModal('webhookModal')">Cancel</button>
                <button type="submit" class="btn-add" id="btnSaveWebhook">💾 Save Webhook</button>
            </div>
        </form>
    </div>
</div>

<!-- Log Details Modal -->
<div class="modal-overlay" id="logModal">
    <div class="modal-box" style="max-width: 680px;">
        <div class="modal-header">
            <h3>🔍 Webhook Delivery Payload & Response</h3>
            <button class="btn-close" onclick="closeModal('logModal')">&times;</button>
        </div>
        <div style="margin-bottom: 14px;">
            <div style="font-size: 13px; color: #94a3b8;">Destination URL:</div>
            <div class="code-url" id="logModalUrl" style="margin-top: 4px;"></div>
        </div>
        <div style="margin-bottom: 14px;">
            <div style="font-size: 12px; font-weight: 700; color: #cbd5e1; margin-bottom: 6px;">REQUEST PAYLOAD (SENT):</div>
            <pre id="logModalPayload" style="max-height: 180px;"></pre>
        </div>
        <div>
            <div style="font-size: 12px; font-weight: 700; color: #cbd5e1; margin-bottom: 6px;">SERVER RESPONSE (RECEIVED):</div>
            <pre id="logModalResponse" style="max-height: 180px;"></pre>
        </div>
    </div>
</div>

<script>
function openAddModal() {
    document.getElementById('modalTitle').innerText = '➕ Add External Webhook URL';
    document.getElementById('wh_id').value = '0';
    document.getElementById('wh_name').value = '';
    document.getElementById('wh_url').value = '';
    document.getElementById('wh_secret').value = generateRandomKey();
    document.getElementById('ev_all').checked = true;
    document.querySelectorAll('.ev-sub').forEach(el => el.checked = false);
    document.getElementById('wh_active').checked = true;
    document.getElementById('webhookModal').style.display = 'flex';
}

function openEditModal(wh) {
    document.getElementById('modalTitle').innerText = '✏️ Edit Webhook Endpoint';
    document.getElementById('wh_id').value = wh.id;
    document.getElementById('wh_name').value = wh.name;
    document.getElementById('wh_url').value = wh.url;
    document.getElementById('wh_secret').value = wh.secret_key || '';
    
    const events = (wh.events || 'all').split(',').map(s => s.trim());
    if (events.includes('all')) {
        document.getElementById('ev_all').checked = true;
        document.querySelectorAll('.ev-sub').forEach(el => el.checked = false);
    } else {
        document.getElementById('ev_all').checked = false;
        document.querySelectorAll('.ev-sub').forEach(el => {
            el.checked = events.includes(el.value);
        });
    }

    document.getElementById('wh_active').checked = (wh.is_active == 1);
    document.getElementById('webhookModal').style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

function generateRandomKey() {
    const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    let result = 'whsec_';
    for (let i = 0; i < 28; i++) {
        result += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    return result;
}

function generateSecret() {
    document.getElementById('wh_secret').value = generateRandomKey();
}

function handleAllEventsToggle(chk) {
    if (chk.checked) {
        document.querySelectorAll('.ev-sub').forEach(el => el.checked = false);
    }
}

document.querySelectorAll('.ev-sub').forEach(el => {
    el.addEventListener('change', function() {
        if (this.checked) {
            document.getElementById('ev_all').checked = false;
        }
    });
});

function handleSaveWebhook(e) {
    e.preventDefault();
    const id = document.getElementById('wh_id').value;
    const name = document.getElementById('wh_name').value.trim();
    const url = document.getElementById('wh_url').value.trim();
    const secretKey = document.getElementById('wh_secret').value.trim();
    const isActive = document.getElementById('wh_active').checked ? 1 : 0;

    let events = [];
    if (document.getElementById('ev_all').checked) {
        events = ['all'];
    } else {
        document.querySelectorAll('.ev-sub:checked').forEach(el => events.push(el.value));
        if (events.length === 0) events = ['all'];
    }

    fetch('webhooks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'save_webhook',
            id: id,
            name: name,
            url: url,
            secret_key: secretKey,
            events: events.join(','),
            is_active: isActive
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            alert(res.message);
            location.reload();
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => alert('Request failed: ' + err));
}

function deleteWebhook(id) {
    if (!confirm('Are you sure you want to delete this Webhook endpoint?')) return;
    fetch('webhooks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_webhook', id: id })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        location.reload();
    });
}

function testWebhook(id) {
    const btn = event.target;
    btn.innerText = '⏳ Testing...';
    btn.disabled = true;

    fetch('webhooks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'test_webhook', id: id })
    })
    .then(r => r.json())
    .then(res => {
        btn.innerText = '⚡ Ping Test';
        btn.disabled = false;
        if (res.results && res.results.length > 0) {
            const r0 = res.results[0];
            const statIcon = r0.status === 'SUCCESS' ? '✅' : '⚠️';
            alert(`${statIcon} Webhook Ping Test Result:\n\nTarget: ${r0.url}\nHTTP Code: ${r0.http_code}\nStatus: ${r0.status}\nExecution Time: ${r0.execution_time_ms}ms\nResponse Body:\n${r0.response}`);
            location.reload();
        } else {
            alert('Test completed: ' + JSON.stringify(res));
        }
    })
    .catch(err => {
        btn.innerText = '⚡ Ping Test';
        btn.disabled = false;
        alert('Test failed: ' + err);
    });
}

function clearLogs() {
    if (!confirm('Are you sure you want to clear all webhook delivery logs?')) return;
    fetch('webhooks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'clear_logs' })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        location.reload();
    });
}

function viewLogDetails(log) {
    document.getElementById('logModalUrl').innerText = log.url;
    try {
        const payloadObj = JSON.parse(log.request_payload);
        document.getElementById('logModalPayload').innerText = JSON.stringify(payloadObj, null, 2);
    } catch(e) {
        document.getElementById('logModalPayload').innerText = log.request_payload;
    }
    document.getElementById('logModalResponse').innerText = log.response_body || '(No response received)';
    document.getElementById('logModal').style.display = 'flex';
}

function toggleSecret(inputId, btn) {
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

function copyToClip(inputId, btn) {
    const inp = document.getElementById(inputId);
    if (!inp) return;
    navigator.clipboard.writeText(inp.value).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = '✅ Copied!';
        setTimeout(() => { btn.innerHTML = orig; }, 1800);
    }).catch(() => {
        inp.select();
        document.execCommand('copy');
        alert('Copied to clipboard!');
    });
}

function saveGlobalWebhook() {
    const btn = document.getElementById('btnSaveGlobal');
    const url = document.getElementById('globalWhUrl').value.trim();
    const secret = document.getElementById('globalWhSecret').value.trim();
    const header = document.getElementById('globalWhHeader').value.trim();
    const whitelist = document.getElementById('globalWhWhitelist').value.trim();
    const enabled = document.getElementById('globalWhEnabled').checked ? '1' : '0';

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
        if (btn) btn.innerText = '💾 Save Webhook Settings';
        if (res.success) {
            alert('Settings saved successfully!');
            const resBox = document.getElementById('globalWhResult');
            if (resBox) {
                resBox.style.display = 'block';
                resBox.style.background = '#dcfce7';
                resBox.style.border = '1px solid #bbf7d0';
                resBox.style.color = '#15803d';
                resBox.innerHTML = '<strong>✅ Settings Saved:</strong> Endpoint updated to <code>' + url + '</code>.';
            }
            const b = document.getElementById('badgeGlobalWh');
            if (b) {
                b.style.color = (enabled === '1') ? '#15803d' : '#991b1b';
                b.style.background = (enabled === '1') ? '#dcfce7' : '#fee2e2';
                b.innerText = (enabled === '1') ? '🟢 Forwarder Enabled' : '🔴 Disabled';
            }
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => {
        if (btn) btn.innerText = '💾 Save Webhook Settings';
        alert('Save error: ' + err);
    });
}

function testGlobalWebhook() {
    const btn = document.getElementById('btnTestGlobal');
    const resBox = document.getElementById('globalWhResult');
    const url = document.getElementById('globalWhUrl').value.trim();
    const secret = document.getElementById('globalWhSecret').value.trim();
    const header = document.getElementById('globalWhHeader').value.trim();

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
        resBox.innerHTML = 'Sending test HTTP POST ping with <code>' + (header || 'X-SMS-TOKEN') + '</code> to ' + url + '...';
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
function redeliverLog(logId) {
    if (!confirm('Re-dispatch this webhook delivery to the destination URL?')) return;
    
    fetch('webhooks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'redeliver', log_id: logId })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            alert(`✅ ${res.message}\n\nHTTP Code: ${res.http_code}\nLatency: ${res.execution_time_ms}ms\nResponse:\n${res.response}`);
            location.reload();
        } else {
            alert('❌ ' + (res.message || 'Redelivery failed'));
        }
    })
    .catch(err => alert('Request error: ' + err));
}

function addLocalTestReceiver() {
    fetch('webhooks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'add_local_receiver' })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        location.reload();
    })
    .catch(err => alert('Error: ' + err));
}

// Initialize Live SSE Stream Monitor
(function initSseStream() {
    const feed = document.getElementById('liveStreamFeed');
    const badge = document.getElementById('sseStatusBadge');
    if (!feed) return;

    try {
        const evtSource = new EventSource('webhook_stream.php?token=BKASH_PERSONAL_2026_SECRET_KEY');

        evtSource.addEventListener('connected', function(e) {
            const data = JSON.parse(e.data);
            feed.innerHTML = `<div style="color:#34d399;">🟢 [${data.server_time}] ${data.message}</div>`;
            if (badge) badge.innerHTML = '<span style="width:6px; height:6px; border-radius:50%; background:#10b981; display:inline-block;"></span> LIVE STREAM ACTIVE';
        });

        evtSource.addEventListener('payment.processed', function(e) {
            const tx = JSON.parse(e.data);
            const line = document.createElement('div');
            line.style.marginTop = '4px';
            line.innerHTML = `<span style="color:#38bdf8;">⚡ [${tx.received_at || 'NOW'}] EVENT: payment.processed</span> &bull; <strong>${tx.provider}</strong> Tk <strong>${tx.amount}</strong> &bull; TrxID: <code>${tx.trx_id}</code> &bull; Ref: ${tx.reference || '-'}`;
            feed.prepend(line);
        });

        evtSource.addEventListener('payment.unmatched', function(e) {
            const tx = JSON.parse(e.data);
            const line = document.createElement('div');
            line.style.marginTop = '4px';
            line.innerHTML = `<span style="color:#fbbf24;">⚠️ [${tx.received_at || 'NOW'}] EVENT: payment.unmatched</span> &bull; <strong>${tx.provider}</strong> Tk <strong>${tx.amount}</strong> &bull; TrxID: <code>${tx.trx_id}</code>`;
            feed.prepend(line);
        });

        evtSource.addEventListener('webhook.delivery', function(e) {
            const l = JSON.parse(e.data);
            const line = document.createElement('div');
            line.style.marginTop = '4px';
            const color = (l.status === 'SUCCESS') ? '#34d399' : '#f87171';
            line.innerHTML = `<span style="color:${color};">📤 [${l.created_at || 'NOW'}] WEBHOOK DISPATCH: ${l.event}</span> &rarr; ${l.url} (HTTP ${l.response_code} &bull; ${l.execution_time_ms}ms)`;
            feed.prepend(line);
        });

        evtSource.onerror = function() {
            if (badge) badge.innerHTML = '<span style="width:6px; height:6px; border-radius:50%; background:#f59e0b; display:inline-block;"></span> STREAM RECONNECTING...';
        };
    } catch(e) {
        console.warn('SSE stream init warning:', e);
    }
})();
</script>

</body>
</html>
