<?php
/**
 * AJAX Handler for External Webhook Settings, Live Testing, and Resending
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/webhook_helper.php';

$pdo = getDbConnection();

// Allow either browser session login or Bearer/X-SMS-TOKEN authentication
if (!isLoggedIn() && !authenticateBearerToken($pdo)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please login or provide valid API token.']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true) ?: $_POST;
$action = $data['action'] ?? ($_GET['action'] ?? '');

if ($action === 'get_settings') {
    $settings = getWebhookSettings($pdo);
    echo json_encode(['success' => true, 'settings' => $settings]);
    exit;
}

if ($action === 'save_settings') {
    $url = trim($data['url'] ?? '');
    $secret = trim($data['secret'] ?? '');
    $header = trim($data['header'] ?? 'X-SMS-TOKEN') ?: 'X-SMS-TOKEN';
    $enabled = isset($data['enabled']) ? ($data['enabled'] ? '1' : '0') : '1';
    $ipWhitelist = trim($data['ip_whitelist'] ?? 'None (Open)') ?: 'None (Open)';

    if (empty($url)) {
        echo json_encode(['success' => false, 'message' => 'Webhook URL is required.']);
        exit;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid Webhook URL format.']);
        exit;
    }

    saveWebhookSettings($pdo, $url, $secret, $header, $enabled, $ipWhitelist);

    echo json_encode([
        'success' => true,
        'message' => 'External Webhook settings saved successfully!',
        'settings' => getWebhookSettings($pdo)
    ]);
    exit;
}

if ($action === 'test_connection') {
    $whSettings = getWebhookSettings($pdo);
    $url = !empty($data['url']) ? trim($data['url']) : $whSettings['url'];
    $secret = !empty($data['secret']) ? trim($data['secret']) : $whSettings['secret'];
    $header = !empty($data['header']) ? trim($data['header']) : $whSettings['header'];

    if (empty($url)) {
        echo json_encode(['success' => false, 'message' => 'Please provide a valid Webhook URL to test.']);
        exit;
    }

    // Build realistic test transaction payload
    $testId = rand(1000, 9999);
    $testTrxId = 'TEST' . strtoupper(substr(md5(uniqid()), 0, 6));
    $timestamp = time();
    $rawSms = "You have received Tk 500.00 from 01712345678. Ref myhome2. TrxID {$testTrxId} at " . date('d/m/Y H:i') . ".";

    $payload = [
        'sms' => $rawSms,
        'message' => $rawSms,
        'raw_sms' => $rawSms,
        'sender' => '01712345678',
        'from' => '01712345678',
        'phone' => '01712345678',
        'amount' => '500.00',
        'trx_id' => $testTrxId,
        'trxId' => $testTrxId,
        'reference' => 'myhome2',
        'ref' => 'myhome2',
        'provider' => 'BKASH',
        'status' => 'PROCESSED',
        'billing_match' => 'client:913',
        'result_note' => 'Live test webhook ping from Payment Gateway.',
        'timestamp' => $timestamp,
        'datetime' => date('Y-m-d H:i:s', $timestamp),
        'event' => 'payment.test',
        'event_id' => 'evt_test_' . uniqid(),
        'data' => [
            'id' => $testId,
            'provider' => 'BKASH',
            'amount' => '500.00',
            'trx_id' => $testTrxId,
            'status' => 'PROCESSED',
            'sender' => '01712345678',
            'reference' => 'myhome2'
        ]
    ];

    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $headers = [
        'Content-Type: application/json; charset=utf-8',
        'X-Gateway-Event: payment.test',
        'X-Gateway-Delivery: test_' . uniqid(),
        'User-Agent: bKashNagadGateway-Webhook/1.0'
    ];

    if (!empty($secret)) {
        $headers[] = "{$header}: {$secret}";
        if (strcasecmp($header, 'X-SMS-TOKEN') !== 0) {
            $headers[] = "X-SMS-TOKEN: {$secret}";
        }
        $headers[] = "Authorization: Bearer {$secret}";
        $headers[] = 'X-Gateway-Signature: sha256=' . hash_hmac('sha256', $payloadJson, $secret);
    }

    $startTime = microtime(true);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 6);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

    $responseBody = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $executionTimeMs = round((microtime(true) - $startTime) * 1000, 2);
    curl_close($ch);

    $isSuccess = ($httpCode >= 200 && $httpCode < 300);

    // Also log to webhook_logs
    try {
        ensureWebhookTables($pdo);
        $logStmt = $pdo->prepare("
            INSERT INTO webhook_logs 
            (webhook_id, event, url, request_payload, response_code, response_body, execution_time_ms, status, created_at)
            VALUES (NULL, 'payment.test', ?, ?, ?, ?, ?, ?, ?)
        ");
        $logStmt->execute([
            $url,
            $payloadJson,
            $httpCode,
            mb_substr($responseBody ?: ($curlError ?: 'No response'), 0, 5000),
            $executionTimeMs,
            $isSuccess ? 'SUCCESS' : 'FAILED',
            date('Y-m-d H:i:s')
        ]);
    } catch (Exception $e) {}

    echo json_encode([
        'success' => $isSuccess,
        'http_code' => $httpCode,
        'status_text' => $isSuccess ? 'HTTP ' . $httpCode . ' OK' : ($httpCode > 0 ? 'HTTP ' . $httpCode . ' Error' : 'Connection Failed'),
        'execution_time_ms' => $executionTimeMs,
        'response' => $responseBody ?: ($curlError ?: 'No response from server'),
        'url' => $url,
        'token_sent' => !empty($secret)
    ]);
    exit;
}

if ($action === 'resend_transaction') {
    $txId = (int)($data['transaction_id'] ?? 0);
    if ($txId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid transaction ID.']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM incoming_transactions WHERE id = ? LIMIT 1");
    $stmt->execute([$txId]);
    $tx = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$tx) {
        echo json_encode(['success' => false, 'message' => 'Transaction not found.']);
        exit;
    }

    $event = ($tx['status'] === 'PROCESSED') ? 'payment.processed' : 'payment.unmatched';
    $dataPayload = [
        'id' => (int)$tx['id'],
        'status' => $tx['status'],
        'provider' => $tx['provider'],
        'sender' => $tx['sender'],
        'reference' => $tx['reference'],
        'amount' => number_format((float)$tx['amount'], 2, '.', ''),
        'trx_id' => $tx['trx_id'],
        'billing_match' => $tx['billing_match'],
        'result_note' => $tx['result_note'],
        'raw_sms' => $tx['raw_sms'],
        'received_at' => $tx['received_at']
    ];

    $res = dispatchWebhooks($pdo, $event, $dataPayload);

    if (!empty($res['results'])) {
        $first = $res['results'][0];
        $stStr = ($first['http_code'] > 0 ? $first['http_code'] . ' ' : '') . $first['status'];
        $respStr = mb_substr($first['response'] ?? '', 0, 500);
        $pdo->prepare("UPDATE incoming_transactions SET webhook_status = ?, webhook_response = ? WHERE id = ?")
            ->execute([$stStr, $respStr, $txId]);
    }

    echo json_encode([
        'success' => $res['success'] ?? false,
        'message' => 'Webhook dispatched for transaction #' . $tx['trx_id'],
        'results' => $res['results'] ?? []
    ]);
    exit;
}

if ($action === 'update_tx_webhook_status') {
    $txId = (int)($data['transaction_id'] ?? 0);
    $status = trim($data['webhook_status'] ?? '404 FAILED');
    if ($txId > 0) {
        $pdo->prepare("UPDATE incoming_transactions SET webhook_status = ? WHERE id = ?")->execute([$status, $txId]);
        echo json_encode(['success' => true, 'message' => "Transaction #{$txId} webhook status set to {$status}"]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid transaction ID']);
    }
    exit;
}

if ($action === 'set_webhook_mode') {
    $mode = trim($data['mode'] ?? 'ENABLED');
    $enabled = ($mode === 'DISABLED') ? '0' : '1';
    $statusText = ($mode === '404_FAILED') ? '404 FAILED' : (($mode === 'ENABLED') ? 'FORWARDING (ENABLED)' : 'DISABLED');
    
    foreach (['webhook_enabled' => $enabled, 'webhook_mode' => $mode, 'webhook_status_text' => $statusText] as $k => $v) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM gateway_settings WHERE setting_key = ?");
        $chk->execute([$k]);
        if ($chk->fetchColumn() > 0) {
            $pdo->prepare("UPDATE gateway_settings SET setting_value = ? WHERE setting_key = ?")->execute([$v, $k]);
        } else {
            $pdo->prepare("INSERT INTO gateway_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
        }
    }
    
    echo json_encode([
        'success' => true,
        'mode' => $mode,
        'enabled' => $enabled,
        'status_text' => $statusText,
        'message' => "Webhook mode updated to {$statusText}"
    ]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid action.']);
