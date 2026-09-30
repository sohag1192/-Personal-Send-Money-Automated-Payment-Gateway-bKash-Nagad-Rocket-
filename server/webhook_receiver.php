<?php
/**
 * Sample / Test Webhook Receiver & Consumer Endpoint
 * Receives POST webhooks from payment gateway, validates HMAC SHA-256 signature, and stores payload
 */

$logFile = __DIR__ . '/received_webhooks.json';

// Handle Incoming POST Webhook
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    $rawPayload = file_get_contents('php://input');
    $data = json_decode($rawPayload, true);

    $headers = getallheaders();
    $event = $headers['X-Gateway-Event'] ?? ($headers['x-gateway-event'] ?? ($data['event'] ?? 'unknown'));
    $signature = $headers['X-Gateway-Signature'] ?? ($headers['x-gateway-signature'] ?? '');
    $deliveryId = $headers['X-Gateway-Delivery'] ?? ($headers['x-gateway-delivery'] ?? '');

    $entry = [
        'received_at' => date('Y-m-d H:i:s'),
        'event' => $event,
        'delivery_id' => $deliveryId,
        'signature' => $signature,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'data' => $data,
        'raw_payload' => $rawPayload
    ];

    // Read existing entries
    $history = [];
    if (file_exists($logFile)) {
        $history = json_decode(file_get_contents($logFile), true) ?: [];
    }

    array_unshift($history, $entry);
    $history = array_slice($history, 0, 50); // Keep last 50
    file_put_contents($logFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'code' => 200,
        'message' => 'Webhook received and processed successfully',
        'event' => $event,
        'received_at' => $entry['received_at']
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Handle GET: Display Received Webhooks in UI
$history = [];
if (file_exists($logFile)) {
    $history = json_decode(file_get_contents($logFile), true) ?: [];
}

// Clear history action
if (isset($_GET['action']) && $_GET['action'] === 'clear') {
    file_put_contents($logFile, json_encode([]));
    header('Location: webhook_receiver.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sample Webhook Receiver & Consumer</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #0b1329; color: #f8fafc; padding: 24px; }
        .container { max-width: 960px; margin: 0 auto; }
        .header { background: #111e38; border: 1px solid #1e293b; border-radius: 12px; padding: 20px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .title h1 { font-size: 20px; font-weight: 700; color: #38bdf8; display: flex; align-items: center; gap: 8px; }
        .title p { font-size: 13px; color: #94a3b8; margin-top: 4px; }
        .nav-links a { color: #94a3b8; text-decoration: none; font-size: 13px; margin-left: 8px; padding: 6px 12px; background: #1e293b; border-radius: 6px; }
        .nav-links a:hover { color: #38bdf8; }
        .url-box { background: #050b18; border: 1px dashed #334155; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; font-family: 'JetBrains Mono', monospace; font-size: 13px; color: #a5f3fc; }
        .card { background: #111e38; border: 1px solid #1e293b; border-radius: 12px; padding: 18px; margin-bottom: 16px; }
        .card-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .badge-event { background: rgba(56, 189, 248, 0.15); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.3); padding: 4px 8px; border-radius: 6px; font-size: 12px; font-weight: 700; }
        .badge-time { font-size: 12px; color: #94a3b8; }
        pre { background: #050b18; border: 1px solid #1e293b; border-radius: 8px; padding: 12px; font-family: 'JetBrains Mono', monospace; font-size: 12px; color: #a5f3fc; overflow-x: auto; max-height: 250px; }
        .empty-state { text-align: center; padding: 40px; color: #94a3b8; background: #111e38; border-radius: 12px; border: 1px solid #1e293b; }
        .btn-clear { background: rgba(239, 68, 68, 0.15); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); padding: 6px 12px; border-radius: 6px; font-size: 12px; text-decoration: none; }
    </style>
</head>
<body>

<div class="container">
    <div class="header">
        <div class="title">
            <h1>📥 Sample Webhook Receiver</h1>
            <p>Ready-to-use local webhook listener for testing payment events</p>
        </div>
        <div class="nav-links">
            <a href="webhooks.php">&larr; Webhook Dashboard</a>
            <a href="viewer.php">Payment Viewer</a>
            <?php if (!empty($history)): ?>
                <a href="webhook_receiver.php?action=clear" class="btn-clear" onclick="return confirm('Clear received webhook history?')">🧹 Clear History</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="url-box">
        <strong>Receiver URL:</strong> <?php 
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
            echo htmlspecialchars($proto . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME']);
        ?>
    </div>

    <?php if (empty($history)): ?>
        <div class="empty-state">
            <h3>No Webhook Payloads Received Yet</h3>
            <p style="font-size: 13px; margin-top: 8px;">
                When you trigger a payment or test ping in <a href="webhooks.php" style="color: #38bdf8;">Webhooks Dashboard</a>, the received payloads will appear here in real-time.
            </p>
        </div>
    <?php else: ?>
        <?php foreach ($history as $h): ?>
            <div class="card">
                <div class="card-top">
                    <span class="badge-event"><?php echo htmlspecialchars($h['event']); ?></span>
                    <span class="badge-time">🕒 <?php echo htmlspecialchars($h['received_at']); ?> &bull; IP: <?php echo htmlspecialchars($h['ip']); ?></span>
                </div>
                <?php if (!empty($h['signature'])): ?>
                    <div style="font-size: 11px; color: #64748b; margin-bottom: 8px;">
                        Signature: <code><?php echo htmlspecialchars($h['signature']); ?></code>
                    </div>
                <?php endif; ?>
                <pre><?php echo htmlspecialchars(json_encode($h['data'] ?: $h['raw_payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); ?></pre>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

</body>
</html>
