<?php
/**
 * External SMS Webhook Receiver Endpoint
 * Target URL: http://localhost:8080/api/sms_webhook.php
 * Accepts incoming SMS via HTTP POST with header X-SMS-TOKEN
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../webhook_helper.php';

$pdo = getDbConnection();
$whSettings = getWebhookSettings($pdo);
$expectedToken = $whSettings['secret'] ?: '7aa602955562a73d215940a04720349d';
$headerKey = $whSettings['header'] ?: 'X-SMS-TOKEN';

// Handle GET diagnostic check (e.g. browser check)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'status' => 'online',
        'service' => 'External SMS Webhook Receiver',
        'method_required' => 'POST',
        'auth_header' => $headerKey,
        'token_configured' => !empty($expectedToken),
        'message' => 'Ready to receive incoming bKash/Nagad SMS via HTTP POST.',
        'sample_curl' => "curl -X POST http://localhost:8080/api/sms_webhook.php -H '{$headerKey}: {$expectedToken}' -H 'Content-Type: application/json' -d '{\"sms\":\"You have received Tk 500.00 from 01712345678. Ref myhome2. TrxID DEM4HT5C1K.\",\"sender\":\"01712345678\"}'"
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// 1. Verify Authentication Header
$headers = getallheaders();
$receivedToken = '';

// Check configured header (e.g. X-SMS-TOKEN)
foreach ([$headerKey, 'X-SMS-TOKEN', 'x-sms-token', 'X-Sms-Token'] as $hk) {
    if (isset($headers[$hk])) {
        $receivedToken = trim($headers[$hk]);
        break;
    }
    $srvKey = 'HTTP_' . strtoupper(str_replace('-', '_', $hk));
    if (isset($_SERVER[$srvKey])) {
        $receivedToken = trim($_SERVER[$srvKey]);
        break;
    }
}

// Also check Authorization: Bearer <token>
if (empty($receivedToken)) {
    $authHdr = $headers['Authorization'] ?? ($headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (!empty($authHdr) && preg_match('/Bearer\s(\S+)/', $authHdr, $matches)) {
        $receivedToken = trim($matches[1]);
    }
}

// Also check post body token if provided
$rawBody = file_get_contents('php://input');
$bodyData = json_decode($rawBody, true) ?: [];
if (empty($receivedToken) && !empty($bodyData['token'])) {
    $receivedToken = trim($bodyData['token']);
}

$bearerToken = getValidBearerToken($pdo);
$candidateTokens = [];
if (!empty($receivedToken)) {
    $parts = explode(',', $receivedToken);
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '') $candidateTokens[] = $p;
    }
}

$isValid = false;
foreach ($candidateTokens as $tk) {
    if (hash_equals($expectedToken, $tk) || hash_equals($bearerToken, $tk)) {
        $isValid = true;
        break;
    }
}

if (!$isValid) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'code' => 401,
        'message' => "Unauthorized. Missing or invalid {$headerKey} header.",
        'required_header' => $headerKey
    ], JSON_PRETTY_PRINT);
    exit;
}

// 2. Extract SMS payload data (supporting JSON and form post)
$input = !empty($bodyData) ? $bodyData : $_POST;

$rawSms = $input['sms'] ?? ($input['message'] ?? ($input['raw_sms'] ?? ($input['text'] ?? '')));
$sender = $input['sender'] ?? ($input['from'] ?? ($input['phone'] ?? ''));
$trxId = $input['trx_id'] ?? ($input['trxId'] ?? ($input['transaction_id'] ?? ''));
$amount = $input['amount'] ?? null;
$reference = $input['reference'] ?? ($input['ref'] ?? '');
$provider = strtoupper($input['provider'] ?? '');

if (empty($rawSms) && empty($trxId)) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'code' => 400,
        'message' => 'Invalid payload. Missing SMS body text or transaction details.',
        'received_data' => $input
    ], JSON_PRETTY_PRINT);
    exit;
}

// 3. Fallback regex extraction if raw SMS was supplied without parsed fields
if (empty($trxId) || empty($amount) || empty($provider)) {
    $cleanSms = trim($rawSms);

    // Detect Provider
    if (empty($provider)) {
        if (stripos($cleanSms, 'bkash') !== false || stripos($sender, 'bkash') !== false) {
            $provider = 'BKASH';
        } elseif (stripos($cleanSms, 'nagad') !== false || stripos($sender, 'nagad') !== false) {
            $provider = 'NAGAD';
        } elseif (stripos($cleanSms, 'rocket') !== false) {
            $provider = 'ROCKET';
        } else {
            $provider = 'BKASH';
        }
    }

    // Extract TrxID
    if (empty($trxId)) {
        if (preg_match('/TrxID\s+([A-Za-z0-9]+)/i', $cleanSms, $m)) {
            $trxId = trim($m[1]);
        } elseif (preg_match('/(?:TxnID|Txn ID|Transaction ID)[\s:]+([A-Za-z0-9]+)/i', $cleanSms, $m)) {
            $trxId = trim($m[1]);
        }
    }

    // Extract Amount
    if (empty($amount)) {
        if (preg_match('/Tk\s*([0-9]+(?:\.[0-9]{1,2})?)/i', $cleanSms, $m)) {
            $amount = floatval(str_replace(',', '', $m[1]));
        }
    }

    // Extract Reference
    if (empty($reference)) {
        if (preg_match('/Ref\s+([^\s.]+)/i', $cleanSms, $m)) {
            $reference = trim($m[1]);
        }
    }

    // Extract Sender Phone if in SMS text
    if (empty($sender)) {
        if (preg_match('/from\s+([0-9]{11})/i', $cleanSms, $m)) {
            $sender = trim($m[1]);
        }
    }
}

if (empty($trxId)) {
    $trxId = 'WH' . strtoupper(substr(md5(uniqid()), 0, 8));
}
$amount = floatval($amount ?? 0);
$sender = $sender ?: '01712345678';
$reference = $reference ?: '';
$provider = $provider ?: 'BKASH';
if (empty($rawSms)) {
    $rawSms = "You have received Tk " . number_format($amount, 2, '.', '') . " from {$sender}. Ref {$reference}. TrxID {$trxId}.";
}

// 4. Duplicate Check
$dupStmt = $pdo->prepare("SELECT id, status FROM incoming_transactions WHERE trx_id = ? LIMIT 1");
$dupStmt->execute([$trxId]);
$existingTx = $dupStmt->fetch();

if ($existingTx) {
    echo json_encode([
        'status' => 'duplicate',
        'message' => "Transaction {$trxId} already exists.",
        'id' => (int)$existingTx['id'],
        'existing_status' => $existingTx['status'],
        'trx_id' => $trxId
    ], JSON_PRETTY_PRINT);
    exit;
}

// 5. Intelligent Billing Matching (Invoices & Clients)
$status = 'UNMATCHED';
$billingMatch = !empty($reference) ? $reference : $sender;
$resultNote = 'No invoice or client matched from reference/sender.';

// A. Check Unpaid Invoices
$invStmt = $pdo->prepare("SELECT * FROM invoices WHERE invoice_number = ? AND status != 'paid' LIMIT 1");
$invStmt->execute([$reference]);
$invoice = $invStmt->fetch();

if ($invoice) {
    $newPaid = $invoice['paid_amount'] + $amount;
    $invStatus = ($newPaid >= $invoice['amount']) ? 'paid' : 'partially_paid';
    $pdo->prepare("UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?")->execute([$newPaid, $invStatus, $invoice['id']]);

    $payStmt = $pdo->prepare("INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) VALUES (?, ?, ?, ?, ?, ?)");
    $payStmt->execute([$invoice['client_id'], $invoice['id'], $amount, strtolower($provider) . '_personal', $trxId, 'webhook']);
    $payId = $pdo->lastInsertId();

    $status = 'PROCESSED';
    $billingMatch = $invoice['invoice_number'];
    $resultNote = "Invoice {$invoice['invoice_number']} paid via webhook. Payment #{$payId}.";
} else {
    // B. Check Clients by username or phone
    $clientStmt = $pdo->prepare("SELECT * FROM clients WHERE username = ? OR phone = ? LIMIT 1");
    $clientStmt->execute([$reference, $sender]);
    $client = $clientStmt->fetch();

    if ($client) {
        $dueStmt = $pdo->prepare("SELECT * FROM invoices WHERE client_id = ? AND status != 'paid' ORDER BY created_at ASC LIMIT 1");
        $dueStmt->execute([$client['id']]);
        $dueInvoice = $dueStmt->fetch();

        if ($dueInvoice) {
            $newPaid = $dueInvoice['paid_amount'] + $amount;
            $invStatus = ($newPaid >= $dueInvoice['amount']) ? 'paid' : 'partially_paid';
            $pdo->prepare("UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?")->execute([$newPaid, $invStatus, $dueInvoice['id']]);

            $payStmt = $pdo->prepare("INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) VALUES (?, ?, ?, ?, ?, ?)");
            $payStmt->execute([$client['id'], $dueInvoice['id'], $amount, strtolower($provider) . '_personal', $trxId, 'webhook']);
            $payId = $pdo->lastInsertId();

            $status = 'PROCESSED';
            $billingMatch = 'client:' . $client['id'];
            $resultNote = "Matched client:{$client['id']}. Applied to invoice #{$dueInvoice['invoice_number']}. Payment #{$payId}.";
        } else {
            $pdo->prepare("UPDATE clients SET advance_balance = advance_balance + ? WHERE id = ?")->execute([$amount, $client['id']]);
            $payStmt = $pdo->prepare("INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) VALUES (?, NULL, ?, ?, ?, ?)");
            $payStmt->execute([$client['id'], $amount, strtolower($provider) . '_personal', $trxId, 'webhook']);
            $payId = $pdo->lastInsertId();

            $status = 'PROCESSED';
            $billingMatch = 'client:' . $client['id'];
            $resultNote = "Stored as advance balance for client #{$client['id']}. Payment #{$payId}.";
        }
    }
}

// 6. Save in incoming_transactions
$receivedAt = date('Y-m-d H:i:s');
$insStmt = $pdo->prepare("
    INSERT INTO incoming_transactions 
    (status, provider, sender, reference, amount, trx_id, billing_match, result_note, raw_sms, received_at, webhook_status, webhook_response)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'RECEIVED_WEBHOOK', 'Processed by webhook endpoint')
");
$insStmt->execute([
    $status,
    $provider,
    $sender,
    $reference,
    $amount,
    $trxId,
    $billingMatch,
    $resultNote,
    $rawSms,
    $receivedAt
]);
$txRecordId = $pdo->lastInsertId();

// 7. Output Success Response
http_response_code(200);
echo json_encode([
    'status' => 'success',
    'id' => (int)$txRecordId,
    'payment_status' => $status,
    'provider' => $provider,
    'sender' => $sender,
    'reference' => $reference,
    'amount' => number_format($amount, 2, '.', ''),
    'trx_id' => $trxId,
    'billing_match' => $billingMatch,
    'result_note' => $resultNote,
    'received_at' => $receivedAt
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
