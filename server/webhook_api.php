<?php
/**
 * Main Webhook REST API Endpoint
 * Provides programmatic management and dispatching for external payment webhooks
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/webhook_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$pdo = getDbConnection();
ensureWebhookTables($pdo);

// Authentication: Allow valid Bearer Token OR active logged-in session
$isBearerAuth = authenticateBearerToken($pdo);
$isSessionAuth = isLoggedIn();

if (!$isBearerAuth && !$isSessionAuth) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'code' => 401,
        'message' => 'Unauthorized: Valid Bearer Token or active login session required'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Read input parameters
$action = isset($_GET['action']) ? trim($_GET['action']) : '';
$rawInput = file_get_contents('php://input');
$postData = json_decode($rawInput, true);
if (!$postData) {
    $postData = $_POST;
}
if (empty($action) && isset($postData['action'])) {
    $action = trim($postData['action']);
}

try {
    switch ($action) {
        /**
         * 1. System Status & Summary Stats
         * GET /webhook_api.php?action=status
         */
        case 'status':
        case '':
            $stats = getWebhookStats($pdo);
            echo json_encode([
                'status' => 'success',
                'service' => 'Main Webhook API System',
                'version' => '1.0',
                'server_time' => date('Y-m-d H:i:s'),
                'stream_endpoint' => '/webhook_stream.php',
                'receiver_endpoint' => '/webhook_receiver.php',
                'stats' => $stats
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 2. List All Registered Webhooks
         * GET /webhook_api.php?action=list
         */
        case 'list':
            $stmt = $pdo->query("SELECT * FROM webhooks ORDER BY id DESC");
            $webhooks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Add delivery count and success rate per webhook
            foreach ($webhooks as &$wh) {
                $whId = (int)$wh['id'];
                $totalDeliv = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs WHERE webhook_id = $whId")->fetchColumn();
                $successDeliv = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs WHERE webhook_id = $whId AND status = 'SUCCESS'")->fetchColumn();
                $wh['total_deliveries'] = $totalDeliv;
                $wh['successful_deliveries'] = $successDeliv;
                $wh['events_array'] = array_map('trim', explode(',', $wh['events'] ?? 'all'));
            }

            echo json_encode([
                'status' => 'success',
                'count' => count($webhooks),
                'data' => $webhooks
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 3. Get Single Webhook Details
         * GET /webhook_api.php?action=get&id=1
         */
        case 'get':
            $id = isset($_GET['id']) ? (int)$_GET['id'] : (int)($postData['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM webhooks WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $webhook = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($webhook) {
                $logsStmt = $pdo->prepare("SELECT * FROM webhook_logs WHERE webhook_id = ? ORDER BY id DESC LIMIT 20");
                $logsStmt->execute([$id]);
                $webhook['recent_logs'] = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

                echo json_encode([
                    'status' => 'success',
                    'data' => $webhook
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Webhook endpoint not found'], JSON_PRETTY_PRINT);
            }
            break;

        /**
         * 4. List Delivery Logs
         * GET /webhook_api.php?action=logs&limit=50&webhook_id=1
         */
        case 'logs':
            $limit = isset($_GET['limit']) ? min((int)$_GET['limit'], 200) : 50;
            $webhookId = isset($_GET['webhook_id']) ? (int)$_GET['webhook_id'] : 0;

            if ($webhookId > 0) {
                $stmt = $pdo->prepare("
                    SELECT l.*, w.name as webhook_name 
                    FROM webhook_logs l
                    LEFT JOIN webhooks w ON l.webhook_id = w.id
                    WHERE l.webhook_id = ?
                    ORDER BY l.id DESC LIMIT ?
                ");
                $stmt->execute([$webhookId, $limit]);
            } else {
                $stmt = $pdo->prepare("
                    SELECT l.*, w.name as webhook_name 
                    FROM webhook_logs l
                    LEFT JOIN webhooks w ON l.webhook_id = w.id
                    ORDER BY l.id DESC LIMIT ?
                ");
                $stmt->execute([$limit]);
            }

            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'status' => 'success',
                'count' => count($logs),
                'data' => $logs
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 5. Register New Webhook Endpoint
         * POST /webhook_api.php?action=create
         */
        case 'create':
            $name = trim($postData['name'] ?? '');
            $url = trim($postData['url'] ?? '');
            $secretKey = trim($postData['secret_key'] ?? '');
            $events = trim($postData['events'] ?? 'all');
            $isActive = isset($postData['is_active']) ? (int)$postData['is_active'] : 1;

            if (empty($name) || empty($url)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Name and URL are required'], JSON_PRETTY_PRINT);
                exit;
            }

            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Invalid URL format'], JSON_PRETTY_PRINT);
                exit;
            }

            if (empty($secretKey)) {
                $secretKey = 'whsec_' . bin2hex(random_bytes(16));
            }

            $stmt = $pdo->prepare("INSERT INTO webhooks (name, url, secret_key, events, is_active) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$name, $url, $secretKey, $events, $isActive]);
            $newId = $pdo->lastInsertId();

            echo json_encode([
                'status' => 'success',
                'message' => 'External webhook registered successfully',
                'id' => (int)$newId,
                'data' => [
                    'id' => (int)$newId,
                    'name' => $name,
                    'url' => $url,
                    'secret_key' => $secretKey,
                    'events' => $events,
                    'is_active' => $isActive
                ]
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 6. Update Webhook Endpoint
         * POST /webhook_api.php?action=update
         */
        case 'update':
            $id = (int)($postData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid ID is required'], JSON_PRETTY_PRINT);
                exit;
            }

            $stmt = $pdo->prepare("SELECT * FROM webhooks WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $existing = $stmt->fetch();

            if (!$existing) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Webhook not found'], JSON_PRETTY_PRINT);
                exit;
            }

            $name = isset($postData['name']) ? trim($postData['name']) : $existing['name'];
            $url = isset($postData['url']) ? trim($postData['url']) : $existing['url'];
            $secretKey = isset($postData['secret_key']) ? trim($postData['secret_key']) : $existing['secret_key'];
            $events = isset($postData['events']) ? trim($postData['events']) : $existing['events'];
            $isActive = isset($postData['is_active']) ? (int)$postData['is_active'] : $existing['is_active'];

            $up = $pdo->prepare("UPDATE webhooks SET name = ?, url = ?, secret_key = ?, events = ?, is_active = ? WHERE id = ?");
            $up->execute([$name, $url, $secretKey, $events, $isActive, $id]);

            echo json_encode([
                'status' => 'success',
                'message' => 'Webhook updated successfully',
                'id' => $id
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 7. Delete Webhook Endpoint
         * POST /webhook_api.php?action=delete
         */
        case 'delete':
            $id = (int)($postData['id'] ?? (isset($_GET['id']) ? $_GET['id'] : 0));
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid ID is required'], JSON_PRETTY_PRINT);
                exit;
            }

            $pdo->prepare("DELETE FROM webhooks WHERE id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM webhook_logs WHERE webhook_id = ?")->execute([$id]);

            echo json_encode([
                'status' => 'success',
                'message' => 'Webhook and associated delivery logs deleted successfully'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 8. Send Test Ping
         * POST /webhook_api.php?action=test
         */
        case 'test':
            $id = (int)($postData['id'] ?? (isset($_GET['id']) ? $_GET['id'] : 0));
            $testData = [
                'id' => 9999,
                'status' => 'PROCESSED',
                'provider' => 'BKASH',
                'sender' => '01712345678',
                'reference' => 'DEMO-PING-101',
                'amount' => '1500.00',
                'trx_id' => 'TEST' . strtoupper(substr(md5(time()), 0, 6)),
                'billing_match' => 'client:913',
                'result_note' => 'Test webhook ping from Payment Gateway API.',
                'raw_sms' => 'You have received Tk 1500.00 from 01712345678. Ref DEMO-PING-101. TrxID TEST1234.',
                'received_at' => date('Y-m-d H:i:s')
            ];

            $res = dispatchWebhooks($pdo, 'payment.test', $testData, $id > 0 ? $id : null);
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 9. Redeliver / Resend Past Webhook Delivery
         * POST /webhook_api.php?action=redeliver
         */
        case 'redeliver':
            $logId = (int)($postData['log_id'] ?? (isset($_GET['log_id']) ? $_GET['log_id'] : 0));
            if ($logId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid log_id is required'], JSON_PRETTY_PRINT);
                exit;
            }

            $res = redeliverWebhookLog($pdo, $logId);
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 10. Programmatic Webhook Event Dispatch
         * POST /webhook_api.php?action=dispatch
         */
        case 'dispatch':
            $event = trim($postData['event'] ?? 'payment.received');
            $data = is_array($postData['data'] ?? null) ? $postData['data'] : $postData;
            $webhookId = isset($postData['webhook_id']) ? (int)$postData['webhook_id'] : null;

            $res = dispatchWebhooks($pdo, $event, $data, $webhookId);
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        /**
         * 11. Clear Webhook Logs
         * POST /webhook_api.php?action=clear_logs
         */
        case 'clear_logs':
            $pdo->exec("DELETE FROM webhook_logs");
            echo json_encode([
                'status' => 'success',
                'message' => 'Webhook delivery logs cleared successfully'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;

        default:
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => "Unknown action '{$action}'. Valid actions: status, list, get, logs, create, update, delete, test, redeliver, dispatch, clear_logs"
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            break;
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Server error: ' . $e->getMessage()
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
