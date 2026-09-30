<?php
/**
 * JSON Endpoint for Incoming Payment Viewer
 */
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = getDbConnection();

    // Fetch Stats
    $stats = [
        'total' => 0,
        'processed' => 0,
        'pending' => 0,
        'unmatched' => 0,
        'failed' => 0
    ];

    $statQuery = $pdo->query("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 'PROCESSED' THEN 1 ELSE 0 END) as processed,
            SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN status = 'UNMATCHED' THEN 1 ELSE 0 END) as unmatched,
            SUM(CASE WHEN status IN ('FAILED', 'IGNORED') THEN 1 ELSE 0 END) as failed
        FROM incoming_transactions
    ");
    if ($row = $statQuery->fetch()) {
        $stats['total'] = (int)$row['total'];
        $stats['processed'] = (int)$row['processed'];
        $stats['pending'] = (int)$row['pending'];
        $stats['unmatched'] = (int)$row['unmatched'];
        $stats['failed'] = (int)$row['failed'];
    }

    // Fetch Transactions (latest first)
    $stmt = $pdo->query("SELECT * FROM incoming_transactions ORDER BY id DESC LIMIT 100");
    $rows = $stmt->fetchAll();

    foreach ($rows as &$tx) {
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

    $deviceInfo = getDeviceHeartbeatStatus($pdo, 60);
    $webhookSettings = getWebhookSettings($pdo);

    echo json_encode([
        'status' => 'success',
        'server_status' => 'ONLINE',
        'server_time' => date('Y-m-d H:i:s'),
        'database_connected' => true,
        'device' => $deviceInfo,
        'webhook' => $webhookSettings,
        'stats' => $stats,
        'rows_count' => count($rows),
        'data' => $rows
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'server_status' => 'ERROR',
        'database_connected' => false,
        'device' => [
            'has_device' => false,
            'is_online' => false,
            'status' => 'OFFLINE',
            'status_label' => 'Server Error / Disconnected',
            'device_name' => 'N/A',
            'battery_level' => null,
            'last_ping' => null,
            'seconds_ago' => null,
            'time_ago_str' => 'N/A'
        ],
        'message' => $e->getMessage()
    ]);
}
