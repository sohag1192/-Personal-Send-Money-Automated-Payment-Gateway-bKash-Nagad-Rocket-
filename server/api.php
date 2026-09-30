<?php
/**
 * External Integration API for ISP Billing, Hotspot Manager, VPN Panels, WooCommerce
 * Endpoints for checking transactions, verifying payments, creating invoices
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

$pdo = getDbConnection();

// Check Bearer Token
if (!authenticateBearerToken($pdo)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Invalid Bearer Token']);
    exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : (isset($_POST['action']) ? $_POST['action'] : '');

switch ($action) {
    /**
     * 1. Verify a Transaction by TrxID
     * Example: /api.php?action=verify_trx&trx_id=9ABCDE1235
     */
    case 'verify_trx':
        $trxId = isset($_GET['trx_id']) ? trim($_GET['trx_id']) : (isset($_POST['trx_id']) ? trim($_POST['trx_id']) : '');
        if (empty($trxId)) {
            echo json_encode(['success' => false, 'message' => 'TrxID is required']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM incoming_transactions WHERE trx_id = ? LIMIT 1");
        $stmt->execute([$trxId]);
        $row = $stmt->fetch();

        if ($row) {
            echo json_encode([
                'success' => true,
                'found' => true,
                'status' => $row['status'],
                'provider' => $row['provider'],
                'sender' => $row['sender'],
                'reference' => $row['reference'],
                'amount' => (float)$row['amount'],
                'trx_id' => $row['trx_id'],
                'billing_match' => $row['billing_match'],
                'received_at' => $row['received_at']
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'found' => false,
                'message' => 'Transaction ID not found or not yet synced'
            ]);
        }
        break;

    /**
     * 2. Check Client Balance & Status (for ISP / Hotspot / VPN)
     * Example: /api.php?action=get_client&username=myhome2
     */
    case 'get_client':
        $username = isset($_GET['username']) ? trim($_GET['username']) : '';
        $phone = isset($_GET['phone']) ? trim($_GET['phone']) : '';

        $stmt = $pdo->prepare("SELECT id, username, name, phone, advance_balance, status FROM clients WHERE username = ? OR phone = ? LIMIT 1");
        $stmt->execute([$username, $phone]);
        $client = $stmt->fetch();

        if ($client) {
            // Get unpaid invoices
            $invStmt = $pdo->prepare("SELECT * FROM invoices WHERE client_id = ? AND status != 'paid'");
            $invStmt->execute([$client['id']]);
            $invoices = $invStmt->fetchAll();

            echo json_encode([
                'success' => true,
                'client' => $client,
                'unpaid_invoices' => $invoices
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Client not found']);
        }
        break;

    /**
     * 3. Create Due Invoice (for e-Commerce checkout or monthly ISP billing)
     */
    case 'create_invoice':
        $raw = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $invNumber = isset($raw['invoice_number']) ? trim($raw['invoice_number']) : '';
        $clientId = isset($raw['client_id']) ? (int)$raw['client_id'] : 0;
        $amount = isset($raw['amount']) ? (float)$raw['amount'] : 0;

        if (empty($invNumber) || $clientId <= 0 || $amount <= 0) {
            echo json_encode(['success' => false, 'message' => 'invoice_number, client_id and amount are required']);
            exit;
        }

        try {
            $stmt = $pdo->prepare("
                INSERT INTO invoices (invoice_number, client_id, amount, status, due_date)
                VALUES (?, ?, ?, 'unpaid', DATE_ADD(NOW(), INTERVAL 7 DAY))
            ");
            $stmt->execute([$invNumber, $clientId, $amount]);
            echo json_encode(['success' => true, 'invoice_id' => $pdo->lastInsertId(), 'invoice_number' => $invNumber]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        break;

    default:
        echo json_encode([
            'success' => true,
            'service' => 'Personal Payment Gateway API',
            'available_actions' => ['verify_trx', 'get_client', 'create_invoice'],
            'docs' => 'Pass Bearer token and action query param'
        ]);
        break;
}
