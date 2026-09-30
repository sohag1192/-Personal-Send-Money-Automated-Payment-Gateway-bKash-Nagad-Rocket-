<?php
/**
 * Live Webhook Event Stream (Server-Sent Events / SSE)
 * Streams real-time payment events and webhook deliveries to connected clients
 */

// Disable output buffering and set execution time
if (function_exists('set_time_limit')) {
    @set_time_limit(0);
}
@ini_set('zlib.output_compression', 0);
@ini_set('implicit_flush', 1);
while (ob_get_level()) {
    ob_end_flush();
}
ob_implicit_flush(1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/webhook_helper.php';

$pdo = getDbConnection();
ensureWebhookTables($pdo);

// Authentication: Token in query (?token=...), Bearer header, or active session
$providedToken = isset($_GET['token']) ? trim($_GET['token']) : '';
$expectedToken = getValidBearerToken($pdo);

$isTokenAuth = !empty($providedToken) && hash_equals($expectedToken, $providedToken);
$isBearerAuth = authenticateBearerToken($pdo);
$isSessionAuth = isLoggedIn();

if (!$isTokenAuth && !$isBearerAuth && !$isSessionAuth) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'error',
        'code' => 401,
        'message' => 'Unauthorized: Please provide a valid ?token=... or Bearer Token'
    ]);
    exit;
}

// SSE Headers
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
header('Access-Control-Allow-Origin: *');

// Track last ID
$lastTxId = isset($_SERVER['HTTP_LAST_EVENT_ID']) 
    ? (int)$_SERVER['HTTP_LAST_EVENT_ID'] 
    : (isset($_GET['last_id']) ? (int)$_GET['last_id'] : 0);

if ($lastTxId <= 0) {
    // Start from the latest transaction ID
    $maxStmt = $pdo->query("SELECT MAX(id) FROM incoming_transactions");
    $lastTxId = (int)$maxStmt->fetchColumn();
}

$lastLogId = (int)$pdo->query("SELECT MAX(id) FROM webhook_logs")->fetchColumn();

// Send initial connection event
echo "event: connected\n";
echo "data: " . json_encode([
    'status' => 'connected',
    'server_time' => date('Y-m-d H:i:s'),
    'last_transaction_id' => $lastTxId,
    'message' => 'Connected to Live Webhook & Payment Event Stream'
]) . "\n\n";
flush();

$heartbeatCount = 0;
$maxIterations = 120; // 120 iterations * 1s = 2 minutes max per connection (auto reconnects smoothly)
$iteration = 0;

while ($iteration < $maxIterations) {
    if (connection_aborted()) {
        break;
    }

    $iteration++;

    // 1. Check for new incoming transactions
    try {
        $stmt = $pdo->prepare("
            SELECT * FROM incoming_transactions 
            WHERE id > ? 
            ORDER BY id ASC LIMIT 10
        ");
        $stmt->execute([$lastTxId]);
        $newTxs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($newTxs)) {
            foreach ($newTxs as $tx) {
                $lastTxId = (int)$tx['id'];
                $eventName = ($tx['status'] === 'PROCESSED') ? 'payment.processed' : (($tx['status'] === 'UNMATCHED') ? 'payment.unmatched' : 'payment.received');
                
                echo "id: {$lastTxId}\n";
                echo "event: {$eventName}\n";
                echo "data: " . json_encode($tx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            }
        }
    } catch (Exception $e) {
        // Silent pass
    }

    // 2. Check for new webhook delivery logs
    try {
        $logStmt = $pdo->prepare("
            SELECT * FROM webhook_logs 
            WHERE id > ? 
            ORDER BY id ASC LIMIT 10
        ");
        $logStmt->execute([$lastLogId]);
        $newLogs = $logStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($newLogs)) {
            foreach ($newLogs as $l) {
                $lastLogId = (int)$l['id'];
                echo "event: webhook.delivery\n";
                echo "data: " . json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            }
        }
    } catch (Exception $e) {
        // Silent pass
    }

    // 3. Heartbeat Ping every 10 seconds to keep connection alive
    $heartbeatCount++;
    if ($heartbeatCount >= 10) {
        $heartbeatCount = 0;
        echo ": ping " . time() . "\n\n";
        flush();
    }

    sleep(1);
}
