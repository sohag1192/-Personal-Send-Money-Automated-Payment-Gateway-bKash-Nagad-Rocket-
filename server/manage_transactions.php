<?php
/**
 * Transaction & Billing Management API
 * Supports manual deletion of transactions, payments, invoices, and full database purge
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = getDbConnection();

$raw = json_decode(file_get_contents('php://input'), true);
if (!$raw) {
    $raw = $_POST;
}

$action = isset($raw['action']) ? trim($raw['action']) : '';

try {
    switch ($action) {
        /**
         * 1. Delete a single transaction from incoming_transactions
         */
        case 'delete_single':
            $id = isset($raw['id']) ? (int)$raw['id'] : 0;
            if ($id <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid transaction ID']);
                exit;
            }

            $stmt = $pdo->prepare("SELECT trx_id FROM incoming_transactions WHERE id = ?");
            $stmt->execute([$id]);
            $tx = $stmt->fetch();

            if ($tx) {
                // Also remove matching payment if any
                $delPay = $pdo->prepare("DELETE FROM payments WHERE trx_id = ?");
                $delPay->execute([$tx['trx_id']]);

                $delTx = $pdo->prepare("DELETE FROM incoming_transactions WHERE id = ?");
                $delTx->execute([$id]);

                echo json_encode(['success' => true, 'message' => "Transaction #$id deleted successfully!"]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Transaction not found']);
            }
            break;

        /**
         * 2. Delete single payment or invoice from Billing History
         */
        case 'delete_history_item':
            $itemType = isset($raw['item_type']) ? strtolower(trim($raw['item_type'])) : '';
            $id = isset($raw['id']) ? (int)$raw['id'] : 0;

            if ($id <= 0 || empty($itemType)) {
                echo json_encode(['success' => false, 'message' => 'Invalid item ID or type']);
                exit;
            }

            if ($itemType === 'invoice') {
                $stmt = $pdo->prepare("DELETE FROM invoices WHERE id = ?");
                $stmt->execute([$id]);
                echo json_encode(['success' => true, 'message' => "Invoice #$id deleted successfully!"]);
            } elseif ($itemType === 'payment') {
                // Get trx_id before deleting
                $pStmt = $pdo->prepare("SELECT trx_id FROM payments WHERE id = ?");
                $pStmt->execute([$id]);
                $pay = $pStmt->fetch();

                $stmt = $pdo->prepare("DELETE FROM payments WHERE id = ?");
                $stmt->execute([$id]);

                // Also delete or mark incoming transaction if matching
                if ($pay && !empty($pay['trx_id'])) {
                    $upTx = $pdo->prepare("DELETE FROM incoming_transactions WHERE trx_id = ?");
                    $upTx->execute([$pay['trx_id']]);
                }

                echo json_encode(['success' => true, 'message' => "Payment #$id deleted successfully!"]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Unknown item type: ' . $itemType]);
            }
            break;

        /**
         * 3. Purge all data (Clean wipe for fresh production/testing)
         */
        case 'purge_all':
            // 1. Delete all incoming transactions
            $pdo->exec("DELETE FROM incoming_transactions");

            // 2. Delete all payments
            $pdo->exec("DELETE FROM payments");

            // 3. Delete all invoices
            $pdo->exec("DELETE FROM invoices");

            // 4. Reset client advance balances to 0.00
            $pdo->exec("UPDATE clients SET advance_balance = 0.00");

            // 5. Reset auto-increment
            try {
                // SQLite
                $pdo->exec("DELETE FROM sqlite_sequence WHERE name IN ('incoming_transactions', 'payments', 'invoices')");
            } catch (Exception $e) {
                // MySQL
                try {
                    $pdo->exec("ALTER TABLE incoming_transactions AUTO_INCREMENT = 1");
                    $pdo->exec("ALTER TABLE payments AUTO_INCREMENT = 1");
                    $pdo->exec("ALTER TABLE invoices AUTO_INCREMENT = 1");
                } catch (Exception $ex) {
                    // Ignore
                }
            }

            echo json_encode([
                'success' => true,
                'message' => 'All transactions, invoices, and payments purged completely! Advance balance is now 0.00 tk.'
            ]);
            break;

        /**
         * 4. Import Sample Payments (bKash, Nagad, Rocket demo dataset)
         */
        case 'import_sample_data':
            // 1. Ensure Clients
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                $insClient = $pdo->prepare("
                    INSERT INTO clients (id, username, name, phone, advance_balance)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE username = VALUES(username), name = VALUES(name), phone = VALUES(phone), advance_balance = VALUES(advance_balance)
                ");
            } else {
                $insClient = $pdo->prepare("
                    INSERT INTO clients (id, username, name, phone, advance_balance)
                    VALUES (?, ?, ?, ?, ?)
                    ON CONFLICT(id) DO UPDATE SET username = excluded.username, name = excluded.name, phone = excluded.phone, advance_balance = excluded.advance_balance
                ");
            }

            $insClient->execute([913, 'myhome2', 'Swapon Kumar', '01712345678', 1200.00]);
            $insClient->execute([914, 'rashid_isp', 'Md. Rashid', '01819223344', 0.00]);
            $insClient->execute([915, 'hasan_net', 'Kamrul Hasan', '01911445566', 500.00]);

            // 2. Ensure Invoices
            $insInv = ($driver === 'mysql') 
                ? $pdo->prepare("INSERT INTO invoices (id, invoice_number, client_id, amount, paid_amount, status) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)")
                : $pdo->prepare("INSERT OR IGNORE INTO invoices (id, invoice_number, client_id, amount, paid_amount, status) VALUES (?, ?, ?, ?, ?, ?)");
            $insInv->execute([1, 'INV-1025', 914, 1200.00, 0.00, 'unpaid']);
            $insInv->execute([2, 'INV-1026', 915, 800.00, 800.00, 'paid']);

            // 3. Insert Sample Incoming Transactions
            $insTx = ($driver === 'mysql')
                ? $pdo->prepare("INSERT INTO incoming_transactions (id, status, provider, sender, reference, amount, trx_id, billing_match, result_note, raw_sms, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE trx_id = VALUES(trx_id)")
                : $pdo->prepare("INSERT OR IGNORE INTO incoming_transactions (id, status, provider, sender, reference, amount, trx_id, billing_match, result_note, raw_sms, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

            $insTx->execute([
                25, 'PROCESSED', 'BKASH', '01712345678', 'myhome2', 500.00, 'DEM4HT5C1K', 'client:913',
                'No due invoice found. Stored as advance payment. Payment #18.',
                'You have received Tk 500.00 from 01712345678. Ref myhome2. TrxID DEM4HT5C1K at 22/05/2026 10:51.',
                '2026-05-22 10:51:00'
            ]);

            $insTx->execute([
                26, 'UNMATCHED', 'NAGAD', '01712345678', 'INV-1025', 1200.00, '9ABCDE1234', 'INV-1025',
                'No invoice or client matched from reference/sender.',
                'NAGAD: You have received Tk 1200 from 01712345678. Ref INV-1025. TrxID 9ABCDE1234.',
                '2026-05-24 12:50:00'
            ]);

            $insTx->execute([
                27, 'PROCESSED', 'NAGAD', '01712345678', 'myhome2', 1200.00, '9ABCDE1235', 'client:913',
                'No due invoice found. Stored as advance payment. Payment #20.',
                'NAGAD: You have received Tk 1200 from 01712345678. Ref myhome2. TrxID 9ABCDE1235.',
                '2026-05-24 13:04:00'
            ]);

            $insTx->execute([
                28, 'PROCESSED', 'ROCKET', '01819223344', 'hasan_net', 800.00, 'RCK9876543', 'client:915',
                'Matched client:915. Applied to invoice #INV-1026. Payment #21.',
                'Rocket: Tk 800.00 received from 01819223344. Ref hasan_net. TrxID RCK9876543 at 25/05/2026 15:30.',
                '2026-05-25 15:30:00'
            ]);

            // 4. Insert Matching Payments
            $insPay = ($driver === 'mysql')
                ? $pdo->prepare("INSERT INTO payments (id, client_id, invoice_id, amount, method, trx_id, entry_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE trx_id = VALUES(trx_id)")
                : $pdo->prepare("INSERT OR IGNORE INTO payments (id, client_id, invoice_id, amount, method, trx_id, entry_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");

            $insPay->execute([18, 913, null, 500.00, 'bkash_personal', 'DEM4HT5C1K', 'bkash_personal', '2026-05-22 10:51:00']);
            $insPay->execute([20, 913, null, 1200.00, 'nagad_personal', '9ABCDE1235', 'nagad_personal', '2026-05-24 13:04:00']);
            $insPay->execute([21, 915, 2, 800.00, 'rocket_personal', 'RCK9876543', 'rocket_personal', '2026-05-25 15:30:00']);

            echo json_encode([
                'success' => true,
                'message' => 'Sample payments (bKash, Nagad, Rocket) and customer records imported successfully!'
            ]);
            break;

        /**
         * 5. Import Custom / Manual Payment
         */
        case 'import_custom_payment':
            $provider = strtoupper(trim($raw['provider'] ?? 'BKASH'));
            $sender = trim($raw['sender'] ?? '01712345678');
            $reference = trim($raw['reference'] ?? '');
            $amount = (float)($raw['amount'] ?? 0);
            $trxId = trim($raw['trx_id'] ?? '');
            $rawSms = trim($raw['raw_sms'] ?? '');

            if ($amount <= 0 || empty($trxId)) {
                echo json_encode(['success' => false, 'message' => 'Amount and TrxID are required.']);
                exit;
            }

            if (empty($rawSms)) {
                $rawSms = "{$provider}: You have received Tk " . number_format($amount, 2) . " from {$sender}. Ref {$reference}. TrxID {$trxId} at " . date('d/m/Y H:i') . ".";
            }

            // Billing match
            $status = 'UNMATCHED';
            $billingMatch = !empty($reference) ? $reference : $sender;
            $resultNote = 'No invoice or client matched from reference/sender.';

            if (!empty($reference)) {
                $cStmt = $pdo->prepare("SELECT * FROM clients WHERE username = ? LIMIT 1");
                $cStmt->execute([$reference]);
                $client = $cStmt->fetch();
                if ($client) {
                    $status = 'PROCESSED';
                    $billingMatch = 'client:' . $client['id'];
                    $resultNote = "Stored as advance payment for {$client['name']}.";
                    $upClient = $pdo->prepare("UPDATE clients SET advance_balance = advance_balance + ? WHERE id = ?");
                    $upClient->execute([$amount, $client['id']]);

                    $insPay = $pdo->prepare("INSERT INTO payments (client_id, invoice_id, amount, method, trx_id, entry_by) VALUES (?, NULL, ?, ?, ?, ?)");
                    $insPay->execute([$client['id'], $amount, strtolower($provider) . '_personal', $trxId, 'manual_import']);
                }
            }

            $receivedAt = date('Y-m-d H:i:s');
            $insTx = $pdo->prepare("
                INSERT INTO incoming_transactions (status, provider, sender, reference, amount, trx_id, billing_match, result_note, raw_sms, received_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insTx->execute([$status, $provider, $sender, $reference, $amount, $trxId, $billingMatch, $resultNote, $rawSms, $receivedAt]);
            $newId = $pdo->lastInsertId();

            // Dispatch webhook
            try {
                require_once __DIR__ . '/webhook_helper.php';
                $whData = [
                    'id' => (int)$newId,
                    'status' => $status,
                    'provider' => $provider,
                    'sender' => $sender,
                    'reference' => $reference,
                    'amount' => number_format($amount, 2, '.', ''),
                    'trx_id' => $trxId,
                    'billing_match' => $billingMatch,
                    'result_note' => $resultNote,
                    'raw_sms' => $rawSms,
                    'received_at' => $receivedAt
                ];
                dispatchWebhooks($pdo, 'payment.received', $whData);
            } catch (Exception $whE) {}

            echo json_encode([
                'success' => true,
                'message' => "Payment #{$trxId} imported successfully!",
                'id' => $newId
            ]);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action parameter']);
            break;
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
