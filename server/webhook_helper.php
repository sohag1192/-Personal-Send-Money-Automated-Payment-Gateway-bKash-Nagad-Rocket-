<?php
/**
 * Webhook Dispatcher & Manager for External API Connections
 */

require_once __DIR__ . '/config.php';

/**
 * Ensure webhooks and webhook_logs tables exist
 */
function ensureWebhookTables($pdo) {
    static $ensured = false;
    if ($ensured) return;

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS webhooks (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    url TEXT NOT NULL,
                    secret_key TEXT,
                    events TEXT DEFAULT 'all',
                    is_active INTEGER DEFAULT 1,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS webhook_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    webhook_id INTEGER,
                    event TEXT NOT NULL,
                    url TEXT NOT NULL,
                    request_payload TEXT NOT NULL,
                    response_code INTEGER DEFAULT 0,
                    response_body TEXT,
                    execution_time_ms REAL DEFAULT 0,
                    status TEXT DEFAULT 'PENDING',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `webhooks` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `name` VARCHAR(150) NOT NULL,
                    `url` TEXT NOT NULL,
                    `secret_key` VARCHAR(255) DEFAULT NULL,
                    `events` VARCHAR(255) DEFAULT 'all',
                    `is_active` TINYINT(1) DEFAULT 1,
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS `webhook_logs` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `webhook_id` INT DEFAULT NULL,
                    `event` VARCHAR(50) NOT NULL,
                    `url` TEXT NOT NULL,
                    `request_payload` LONGTEXT NOT NULL,
                    `response_code` INT DEFAULT 0,
                    `response_body` LONGTEXT DEFAULT NULL,
                    `execution_time_ms` DECIMAL(10,2) DEFAULT 0.00,
                    `status` ENUM('SUCCESS', 'FAILED') DEFAULT 'PENDING',
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX (`webhook_id`),
                    INDEX (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }
        $ensured = true;
    } catch (Exception $e) {
        error_log("Webhook table ensure error: " . $e->getMessage());
    }
}

/**
 * Dispatch webhooks to all active external endpoints subscribing to the event
 * 
 * @param PDO $pdo
 * @param string $event (e.g. 'payment.received', 'payment.processed', 'payment.unmatched', 'payment.updated', 'payment.test')
 * @param array $data Transaction or event data
 * @param int|null $specificWebhookId If set, only sends to this webhook (for test ping)
 * @return array
 */
function dispatchWebhooks($pdo, $event, array $data, $specificWebhookId = null) {
    ensureWebhookTables($pdo);

    try {
        if ($specificWebhookId !== null) {
            $stmt = $pdo->prepare("SELECT * FROM webhooks WHERE id = ? LIMIT 1");
            $stmt->execute([$specificWebhookId]);
            $webhooks = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->query("SELECT * FROM webhooks WHERE is_active = 1");
            $webhooks = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        if (empty($webhooks)) {
            return [
                'success' => true,
                'dispatched' => 0,
                'message' => 'No active webhooks configured'
            ];
        }

        $results = [];
        $eventId = 'evt_' . uniqid() . '_' . bin2hex(random_bytes(3));
        $timestamp = time();
        $datetime = date('Y-m-d H:i:s', $timestamp);

        $rawSmsText = $data['raw_sms'] ?? ($data['message'] ?? ($data['sms'] ?? ''));
        $senderPhone = $data['sender'] ?? ($data['from'] ?? ($data['phone'] ?? ''));
        $trxIdVal = $data['trx_id'] ?? ($data['trxId'] ?? '');
        $amountVal = $data['amount'] ?? '';
        $refVal = $data['reference'] ?? ($data['ref'] ?? '');
        $providerVal = $data['provider'] ?? '';

        $payloadArray = array_merge([
            // Standard SMS webhook fields expected by MikroTik / ISP Billing / external SMS panels
            'sms' => $rawSmsText,
            'message' => $rawSmsText,
            'raw_sms' => $rawSmsText,
            'sender' => $senderPhone,
            'from' => $senderPhone,
            'phone' => $senderPhone,
            'amount' => $amountVal,
            'trx_id' => $trxIdVal,
            'trxId' => $trxIdVal,
            'reference' => $refVal,
            'ref' => $refVal,
            'provider' => $providerVal,
            'status' => $data['status'] ?? 'PROCESSED',
            'billing_match' => $data['billing_match'] ?? '',
            'result_note' => $data['result_note'] ?? '',
            'timestamp' => $timestamp,
            'datetime' => $datetime,
            'event' => $event,
            'event_id' => $eventId,
            'data' => $data
        ], $data);

        $payloadJson = json_encode($payloadArray, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $whGlobalSettings = function_exists('getWebhookSettings') ? getWebhookSettings($pdo) : null;
        $globalHeaderName = !empty($whGlobalSettings['header']) ? $whGlobalSettings['header'] : 'X-SMS-TOKEN';

        foreach ($webhooks as $wh) {
            // Check event subscription
            $subscribedEvents = array_map('trim', explode(',', $wh['events'] ?? 'all'));
            if (!in_array('all', $subscribedEvents) && !in_array($event, $subscribedEvents) && $event !== 'payment.test') {
                continue;
            }

            $url = $wh['url'];
            $secret = !empty($wh['secret_key']) ? trim($wh['secret_key']) : ($whGlobalSettings['secret'] ?? '');
            $signature = !empty($secret) ? hash_hmac('sha256', $payloadJson, $secret) : '';

            $headers = [
                'Content-Type: application/json; charset=utf-8',
                'X-Gateway-Event: ' . $event,
                'X-Gateway-Delivery: ' . $eventId,
                'User-Agent: bKashNagadGateway-Webhook/1.0'
            ];

            if (!empty($secret)) {
                $headers[] = $globalHeaderName . ': ' . $secret;
                if (strcasecmp($globalHeaderName, 'X-SMS-TOKEN') !== 0) {
                    $headers[] = 'X-SMS-TOKEN: ' . $secret;
                }
                $headers[] = 'Authorization: Bearer ' . $secret;
                $headers[] = 'X-Gateway-Signature: sha256=' . $signature;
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
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);

            $responseBody = curl_exec($ch);
            $curlError = curl_error($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $executionTimeMs = round((microtime(true) - $startTime) * 1000, 2);
            curl_close($ch);

            $isSuccess = ($httpCode >= 200 && $httpCode < 300);
            $statusStr = $isSuccess ? 'SUCCESS' : 'FAILED';
            $finalResponse = $responseBody !== false && $responseBody !== '' ? $responseBody : ($curlError ?: 'No response');

            // Log to webhook_logs
            try {
                $logStmt = $pdo->prepare("
                    INSERT INTO webhook_logs 
                    (webhook_id, event, url, request_payload, response_code, response_body, execution_time_ms, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $logStmt->execute([
                    $wh['id'],
                    $event,
                    $url,
                    $payloadJson,
                    $httpCode,
                    mb_substr($finalResponse, 0, 5000),
                    $executionTimeMs,
                    $statusStr,
                    $datetime
                ]);
            } catch (Exception $logErr) {
                error_log("Failed to insert webhook log: " . $logErr->getMessage());
            }

            $results[] = [
                'webhook_id' => $wh['id'],
                'name' => $wh['name'],
                'url' => $url,
                'http_code' => $httpCode,
                'status' => $statusStr,
                'execution_time_ms' => $executionTimeMs,
                'response' => mb_substr($finalResponse, 0, 200)
            ];
        }

        return [
            'success' => true,
            'dispatched' => count($results),
            'results' => $results
        ];

    } catch (Exception $e) {
        return [
            'success' => false,
            'dispatched' => 0,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Re-deliver / Resend a past webhook delivery from webhook_logs
 * 
 * @param PDO $pdo
 * @param int $logId ID from webhook_logs
 * @return array
 */
function redeliverWebhookLog($pdo, $logId) {
    ensureWebhookTables($pdo);

    $stmt = $pdo->prepare("SELECT * FROM webhook_logs WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$logId]);
    $log = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$log) {
        return ['success' => false, 'message' => 'Webhook log not found'];
    }

    $url = $log['url'];
    $event = $log['event'];
    $payloadJson = $log['request_payload'];
    $webhookId = $log['webhook_id'];

    // Get secret key if available
    $secret = '';
    if ($webhookId) {
        $whStmt = $pdo->prepare("SELECT secret_key FROM webhooks WHERE id = ? LIMIT 1");
        $whStmt->execute([$webhookId]);
        $whRow = $whStmt->fetch(PDO::FETCH_ASSOC);
        if ($whRow && !empty($whRow['secret_key'])) {
            $secret = trim($whRow['secret_key']);
        }
    }

    $signature = !empty($secret) ? hash_hmac('sha256', $payloadJson, $secret) : '';
    $eventId = 'redeliv_' . uniqid();

    $headers = [
        'Content-Type: application/json; charset=utf-8',
        'X-Gateway-Event: ' . $event,
        'X-Gateway-Delivery: ' . $eventId,
        'X-Gateway-Redelivery: true',
        'User-Agent: bKashNagadGateway-Webhook/1.0'
    ];

    if (!empty($secret)) {
        $headers[] = 'X-SMS-TOKEN: ' . $secret;
        $headers[] = 'Authorization: Bearer ' . $secret;
        $headers[] = 'X-Gateway-Signature: sha256=' . $signature;
    }

    $startTime = microtime(true);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);

    $responseBody = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $executionTimeMs = round((microtime(true) - $startTime) * 1000, 2);
    curl_close($ch);

    $isSuccess = ($httpCode >= 200 && $httpCode < 300);
    $statusStr = $isSuccess ? 'SUCCESS' : 'FAILED';
    $finalResponse = $responseBody !== false && $responseBody !== '' ? $responseBody : ($curlError ?: 'No response');
    $now = date('Y-m-d H:i:s');

    // Insert new delivery record into webhook_logs
    try {
        $insStmt = $pdo->prepare("
            INSERT INTO webhook_logs 
            (webhook_id, event, url, request_payload, response_code, response_body, execution_time_ms, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insStmt->execute([
            $webhookId,
            $event . ' (redelivery)',
            $url,
            $payloadJson,
            $httpCode,
            mb_substr($finalResponse, 0, 5000),
            $executionTimeMs,
            $statusStr,
            $now
        ]);
    } catch (Exception $e) {
        error_log("Failed to log redelivery: " . $e->getMessage());
    }

    return [
        'success' => true,
        'http_code' => $httpCode,
        'status' => $statusStr,
        'execution_time_ms' => $executionTimeMs,
        'response' => mb_substr($finalResponse, 0, 500),
        'message' => $isSuccess ? "Webhook redelivered successfully with HTTP {$httpCode}" : "Webhook redelivered with HTTP {$httpCode} ({$statusStr})"
    ];
}

/**
 * Get Webhook system summary statistics
 */
function getWebhookStats($pdo) {
    ensureWebhookTables($pdo);

    $totalWebhooks = (int)$pdo->query("SELECT COUNT(*) FROM webhooks")->fetchColumn();
    $activeWebhooks = (int)$pdo->query("SELECT COUNT(*) FROM webhooks WHERE is_active = 1")->fetchColumn();
    $totalLogs = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs")->fetchColumn();
    $successLogs = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs WHERE status = 'SUCCESS'")->fetchColumn();
    $failedLogs = (int)$pdo->query("SELECT COUNT(*) FROM webhook_logs WHERE status = 'FAILED'")->fetchColumn();

    $successRate = $totalLogs > 0 ? round(($successLogs / $totalLogs) * 100, 1) : 100.0;

    return [
        'total_webhooks' => $totalWebhooks,
        'active_webhooks' => $activeWebhooks,
        'inactive_webhooks' => $totalWebhooks - $activeWebhooks,
        'total_deliveries' => $totalLogs,
        'success_deliveries' => $successLogs,
        'failed_deliveries' => $failedLogs,
        'success_rate' => $successRate
    ];
}

