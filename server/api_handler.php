<?php
/**
 * Core API Engine - SMS Parsing, Bearer Authentication & Auto Billing Match
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

// Allow CORS for modern web portals / dashboard
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$pdo = getDbConnection();

// Check Bearer Token Authorization
if (!authenticateBearerToken($pdo)) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'code' => 401,
        'message' => 'Unauthorized: Invalid or missing Bearer Token'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Read incoming input (JSON body or POST data)
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

if (!$data) {
    $data = $_POST;
}

// 1. Device Info & Connection Ping Check
$action = isset($_GET['action']) ? $_GET['action'] : (isset($data['action']) ? $data['action'] : '');

$deviceId = isset($data['device_id']) ? trim($data['device_id']) : (isset($_GET['device_id']) ? trim($_GET['device_id']) : '');
$deviceName = isset($data['device_name']) ? trim($data['device_name']) : (isset($_GET['device_name']) ? trim($_GET['device_name']) : '');
$deviceModel = isset($data['model']) ? trim($data['model']) : (isset($_GET['model']) ? trim($_GET['model']) : '');
$batteryLevel = isset($data['battery']) ? $data['battery'] : (isset($_GET['battery']) ? $_GET['battery'] : null);
$isCharging = isset($data['charging']) ? $data['charging'] : (isset($_GET['charging']) ? $_GET['charging'] : null);

if ($action === 'disconnect') {
    updateDeviceHeartbeat($pdo, $deviceId, $deviceName, $deviceModel, $batteryLevel, $isCharging, 'DISCONNECTED');
    echo json_encode([
        'status' => 'success',
        'code' => 200,
        'server_status' => 'ONLINE',
        'device_status' => 'DISCONNECTED',
        'message' => 'Device marked disconnected. Server is ONLINE',
        'server_time' => date('Y-m-d H:i:s')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' || $action === 'ping' || $action === 'heartbeat' || (empty($data['sms']) && empty($data['message']))) {
    updateDeviceHeartbeat($pdo, $deviceId, $deviceName, $deviceModel, $batteryLevel, $isCharging, 'ONLINE');
    echo json_encode([
        'status' => 'success',
        'code' => 200,
        'server_status' => 'ONLINE',
        'device_status' => 'CONNECTED',
        'message' => 'Connected to server successfully',
        'server_time' => date('Y-m-d H:i:s'),
        'provider_support' => ['BKASH', 'NAGAD', 'ROCKET', 'UPAY']
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Update device heartbeat on incoming SMS
updateDeviceHeartbeat($pdo, $deviceId, $deviceName, $deviceModel, $batteryLevel, $isCharging, 'ONLINE');

// 2. Process Received SMS Payload
$rawSender = isset($data['sender']) ? trim($data['sender']) : '';
$rawSms = isset($data['sms']) ? trim($data['sms']) : (isset($data['message']) ? trim($data['message']) : '');

if (empty($rawSms)) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'code' => 400,
        'message' => 'Missing SMS message payload'
    ], JSON_PRETTY_PRINT);
    exit;
}

// 3. Provider Detection
$provider = 'BKASH';
if (stripos($rawSms, 'NAGAD') !== false || stripos($rawSender, 'NAGAD') !== false || $rawSender === '16167') {
    $provider = 'NAGAD';
} elseif (stripos($rawSms, 'Rocket') !== false || $rawSender === '16216') {
    $provider = 'ROCKET';
} elseif (stripos($rawSms, 'Upay') !== false) {
    $provider = 'UPAY';
} elseif (stripos($rawSms, 'bKash') !== false || $rawSender === '16247') {
    $provider = 'BKASH';
}

// 4. Regex Parsing for Amount, TrxID, Reference, Sender
$amount = 0.00;
$trxId = '';
$reference = '';
$senderNumber = $rawSender;

// Regex: Amount
if (preg_match('/(?:Tk|TK|BDT)\s*([0-9,]+(?:\.[0-9]{1,2})?)/i', $rawSms, $matches)) {
    $amount = (float) str_replace(',', '', $matches[1]);
}

// Regex: TrxID
if (preg_match('/(?:TrxID|TxnID|Trx\s*ID|Txn\s*ID)\s*:?\s*([A-Za-z0-9]+)/i', $rawSms, $matches)) {
    $trxId = trim($matches[1]);
}

// Regex: Reference
if (preg_match('/(?:Ref|Reference)\s*:?\s*([^.\r\n]+?)(?:\.|\sat\s|TrxID|TxnID|$)/i', $rawSms, $matches)) {
    $reference = trim($matches[1]);
}

// Regex: Customer Sender Phone Number (from 017xxxxxxxx)
if (preg_match('/(?:from|sender)\s*:?\s*([0-9\+]{11,14})/i', $rawSms, $matches)) {
    $senderNumber = trim($matches[1]);
}

// Fallback TrxID check
if (empty($trxId)) {
    // Generate dummy/hash if unparseable to avoid DB unique constraint crash
    $trxId = 'UNKN_' . substr(md5($rawSms . microtime()), 0, 10);
    $status = 'FAILED';
    $billingMatch = null;
    $resultNote = 'Could not parse TrxID from SMS.';
} else {
    // Check if TrxID already recorded
    $stmt = $pdo->prepare("SELECT id, status, trx_id FROM incoming_transactions WHERE trx_id = ? LIMIT 1");
    $stmt->execute([$trxId]);
    $existingTx = $stmt->fetch();

    if ($existingTx) {
        echo json_encode([
            'status' => 'duplicate',
            'code' => 200,
            'message' => 'Transaction already processed previously',
            'trx_id' => $trxId,
            'existing_status' => $existingTx['status']
        ], JSON_PRETTY_PRINT);
        exit;
    }

    // 5. Intelligent Billing & Invoice Match Logic
    $status = 'UNMATCHED';
    $billingMatch = !empty($reference) ? $reference : $senderNumber;
    $resultNote = 'No invoice or client matched from reference/sender.';

    // A. Check if reference matches an unpaid invoice (e.g. INV-1025)
    $invStmt = $pdo->prepare("SELECT * FROM invoices WHERE invoice_number = ? AND status != 'paid' LIMIT 1");
    $invStmt->execute([$reference]);
    $invoice = $invStmt->fetch();

    if ($invoice) {
        // Mark Invoice as Paid
        $newPaidAmount = $invoice['paid_amount'] + $amount;
        $invStatus = ($newPaidAmount >= $invoice['amount']) ? 'paid' : 'partially_paid';

        $updateInv = $pdo->prepare("UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?");
        $updateInv->execute([$newPaidAmount, $invStatus, $invoice['id']]);

        // Insert into payments
        $payStmt = $pdo->prepare("
            INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) 
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $payStmt->execute([
            $invoice['client_id'],
            $invoice['id'],
            $amount,
            strtolower($provider) . '_personal',
            $trxId,
            strtolower($provider) . '_personal'
        ]);
        $paymentId = $pdo->lastInsertId();

        $status = 'PROCESSED';
        $billingMatch = $invoice['invoice_number'];
        $resultNote = 'Invoice ' . $invoice['invoice_number'] . ' paid successfully. Payment #' . $paymentId . '.';
    } else {
        // B. Check if Reference or Sender phone matches a Client (e.g. 'myhome2' or '01712345678')
        $clientStmt = $pdo->prepare("SELECT * FROM clients WHERE username = ? OR phone = ? LIMIT 1");
        $clientStmt->execute([$reference, $senderNumber]);
        $client = $clientStmt->fetch();

        if ($client) {
            // Check if client has unpaid invoices
            $dueInvStmt = $pdo->prepare("
                SELECT * FROM invoices 
                WHERE client_id = ? AND status != 'paid' 
                ORDER BY created_at ASC LIMIT 1
            ");
            $dueInvStmt->execute([$client['id']]);
            $dueInvoice = $dueInvStmt->fetch();

            if ($dueInvoice) {
                // Apply to oldest due invoice
                $newPaid = $dueInvoice['paid_amount'] + $amount;
                $invStatus = ($newPaid >= $dueInvoice['amount']) ? 'paid' : 'partially_paid';

                $updateInv = $pdo->prepare("UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?");
                $updateInv->execute([$newPaid, $invStatus, $dueInvoice['id']]);

                $payStmt = $pdo->prepare("
                    INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) 
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $payStmt->execute([
                    $client['id'],
                    $dueInvoice['id'],
                    $amount,
                    strtolower($provider) . '_personal',
                    $trxId,
                    strtolower($provider) . '_personal'
                ]);
                $paymentId = $pdo->lastInsertId();

                $status = 'PROCESSED';
                $billingMatch = 'client:' . $client['id'];
                $resultNote = 'Matched client:' . $client['id'] . '. Applied to invoice #' . $dueInvoice['invoice_number'] . '. Payment #' . $paymentId . '.';
            } else {
                // No due invoice found: Store as advance payment for client
                $upClient = $pdo->prepare("UPDATE clients SET advance_balance = advance_balance + ? WHERE id = ?");
                $upClient->execute([$amount, $client['id']]);

                // Insert into payments table
                $payStmt = $pdo->prepare("
                    INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) 
                    VALUES (?, NULL, ?, ?, ?, ?)
                ");
                $payStmt->execute([
                    $client['id'],
                    $amount,
                    strtolower($provider) . '_personal',
                    $trxId,
                    strtolower($provider) . '_personal'
                ]);
                $paymentId = $pdo->lastInsertId();

                $status = 'PROCESSED';
                $billingMatch = 'client:' . $client['id'];
                $resultNote = 'No due invoice found. Stored as advance payment. Payment #' . $paymentId . '.';
            }
        }
    }
}

// 6. Save Record in incoming_transactions (Used by Live Incoming Payment Viewer)
$receivedAt = date('Y-m-d H:i:s');
$insStmt = $pdo->prepare("
    INSERT INTO incoming_transactions 
    (status, provider, sender, reference, amount, trx_id, billing_match, result_note, raw_sms, received_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$insStmt->execute([
    $status,
    $provider,
    $senderNumber,
    $reference,
    $amount,
    $trxId,
    $billingMatch,
    $resultNote,
    $rawSms,
    $receivedAt
]);
$txRecordId = $pdo->lastInsertId();

// Dispatch Webhook Notification to External APIs
$webhookDelivery = null;
try {
    require_once __DIR__ . '/webhook_helper.php';
    $webhookEvent = ($status === 'PROCESSED') ? 'payment.processed' : (($status === 'UNMATCHED') ? 'payment.unmatched' : 'payment.received');
    $webhookData = [
        'id' => (int)$txRecordId,
        'status' => $status,
        'provider' => $provider,
        'sender' => $senderNumber,
        'reference' => $reference,
        'amount' => number_format($amount, 2, '.', ''),
        'trx_id' => $trxId,
        'billing_match' => $billingMatch,
        'result_note' => $resultNote,
        'raw_sms' => $rawSms,
        'received_at' => $receivedAt
    ];
    $whResult = dispatchWebhooks($pdo, $webhookEvent, $webhookData);
    if (!empty($whResult['results'])) {
        $firstRes = $whResult['results'][0];
        $whStatus = ($firstRes['http_code'] > 0 ? $firstRes['http_code'] . ' ' : '') . $firstRes['status'];
        $whResponse = mb_substr($firstRes['response'] ?? '', 0, 500);
        $pdo->prepare("UPDATE incoming_transactions SET webhook_status = ?, webhook_response = ? WHERE id = ?")
            ->execute([$whStatus, $whResponse, $txRecordId]);
        $webhookDelivery = [
            'status' => $whStatus,
            'http_code' => $firstRes['http_code'],
            'url' => $firstRes['url']
        ];
    }
} catch (Exception $whErr) {
    error_log("Webhook dispatch error: " . $whErr->getMessage());
}

// 7. Output Response for Android App
echo json_encode([
    'status' => 'success',
    'id' => $txRecordId,
    'payment_status' => $status,
    'provider' => $provider,
    'sender' => $senderNumber,
    'reference' => $reference,
    'amount' => number_format($amount, 2, '.', ''),
    'trx_id' => $trxId,
    'billing_match' => $billingMatch,
    'result_note' => $resultNote,
    'webhook' => $webhookDelivery
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

