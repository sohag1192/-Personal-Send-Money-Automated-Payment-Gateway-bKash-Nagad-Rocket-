<?php
/**
 * Resubmit Reference Handler
 * Allows admin to edit the reference of an unmatched or existing transaction and re-run billing match
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = getDbConnection();

$raw = json_decode(file_get_contents('php://input'), true);
if (!$raw) {
    $raw = $_POST;
}

$txId = isset($raw['id']) ? (int)$raw['id'] : 0;
$newReference = isset($raw['reference']) ? trim($raw['reference']) : '';

if ($txId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid transaction ID']);
    exit;
}

try {
    // 1. Fetch Transaction
    $stmt = $pdo->prepare("SELECT * FROM incoming_transactions WHERE id = ? LIMIT 1");
    $stmt->execute([$txId]);
    $tx = $stmt->fetch();

    if (!$tx) {
        echo json_encode(['success' => false, 'message' => 'Transaction not found']);
        exit;
    }

    $amount = (float)$tx['amount'];
    $provider = $tx['provider'];
    $trxId = $tx['trx_id'];
    $senderNumber = $tx['sender'];

    $status = 'UNMATCHED';
    $billingMatch = !empty($newReference) ? $newReference : $senderNumber;
    $resultNote = 'No invoice or client matched from reference/sender.';

    // 2. Re-evaluate Billing Match Logic with new reference
    if (!empty($newReference)) {
        // A. Check if reference matches an unpaid invoice (e.g. INV-1025)
        $invStmt = $pdo->prepare("SELECT * FROM invoices WHERE invoice_number = ? AND status != 'paid' LIMIT 1");
        $invStmt->execute([$newReference]);
        $invoice = $invStmt->fetch();

        if ($invoice) {
            $newPaidAmount = $invoice['paid_amount'] + $amount;
            $invStatus = ($newPaidAmount >= $invoice['amount']) ? 'paid' : 'partially_paid';

            $updateInv = $pdo->prepare("UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?");
            $updateInv->execute([$newPaidAmount, $invStatus, $invoice['id']]);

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
                'admin_resubmit'
            ]);
            $paymentId = $pdo->lastInsertId();

            $status = 'PROCESSED';
            $billingMatch = $invoice['invoice_number'];
            $resultNote = 'Invoice ' . $invoice['invoice_number'] . ' paid successfully. Payment #' . $paymentId . '.';
        } else {
            // B. Check if newReference matches a Client username or phone
            $clientStmt = $pdo->prepare("SELECT * FROM clients WHERE username = ? OR phone = ? LIMIT 1");
            $clientStmt->execute([$newReference, $newReference]);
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
                        'admin_resubmit'
                    ]);
                    $paymentId = $pdo->lastInsertId();

                    $status = 'PROCESSED';
                    $billingMatch = 'client:' . $client['id'];
                    $resultNote = 'Matched client:' . $client['id'] . '. Applied to invoice #' . $dueInvoice['invoice_number'] . '. Payment #' . $paymentId . '.';
                } else {
                    // Store as advance payment
                    $upClient = $pdo->prepare("UPDATE clients SET advance_balance = advance_balance + ? WHERE id = ?");
                    $upClient->execute([$amount, $client['id']]);

                    $payStmt = $pdo->prepare("
                        INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) 
                        VALUES (?, NULL, ?, ?, ?, ?)
                    ");
                    $payStmt->execute([
                        $client['id'],
                        $amount,
                        strtolower($provider) . '_personal',
                        $trxId,
                        'admin_resubmit'
                    ]);
                    $paymentId = $pdo->lastInsertId();

                    $status = 'PROCESSED';
                    $billingMatch = 'client:' . $client['id'];
                    $resultNote = 'No due invoice found. Stored as advance payment. Payment #' . $paymentId . '.';
                }
            }
        }
    }

    // 3. Update incoming_transactions
    $upStmt = $pdo->prepare("
        UPDATE incoming_transactions 
        SET reference = ?, status = ?, billing_match = ?, result_note = ?
        WHERE id = ?
    ");
    $upStmt->execute([$newReference, $status, $billingMatch, $resultNote, $txId]);

    // Dispatch Webhook on payment update
    try {
        require_once __DIR__ . '/webhook_helper.php';
        $webhookData = [
            'id' => (int)$txId,
            'status' => $status,
            'provider' => $provider,
            'sender' => $senderNumber,
            'reference' => $newReference,
            'amount' => number_format($amount, 2, '.', ''),
            'trx_id' => $trxId,
            'billing_match' => $billingMatch,
            'result_note' => $resultNote,
            'raw_sms' => $tx['raw_sms'] ?? '',
            'received_at' => $tx['received_at'] ?? date('Y-m-d H:i:s')
        ];
        dispatchWebhooks($pdo, 'payment.updated', $webhookData);
    } catch (Exception $whErr) {
        error_log("Webhook dispatch error: " . $whErr->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Reference updated and re-processed successfully!',
        'id' => $txId,
        'status' => $status,
        'reference' => $newReference,
        'billing_match' => $billingMatch,
        'result_note' => $resultNote
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
