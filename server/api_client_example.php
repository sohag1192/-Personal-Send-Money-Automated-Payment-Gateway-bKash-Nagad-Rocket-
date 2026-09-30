<?php
/**
 * Example Client Integration Code
 * Use this in your ISP Billing, Hotspot Manager, VPN Reseller, or WooCommerce site
 */

class PaymentGatewayClient {
    private $apiUrl;
    private $bearerToken;

    public function __construct($apiUrl, $bearerToken) {
        $this->apiUrl = rtrim($apiUrl, '/');
        $this->bearerToken = $bearerToken;
    }

    /**
     * Verify whether a customer's TrxID was received and processed
     * @param string $trxId
     * @return array|null
     */
    public function verifyTrx($trxId) {
        $url = $this->apiUrl . '/api.php?action=verify_trx&trx_id=' . urlencode(trim($trxId));
        return $this->sendRequest($url);
    }

    /**
     * Check customer balance / advance balance
     * @param string $username
     * @return array|null
     */
    public function getCustomerInfo($username) {
        $url = $this->apiUrl . '/api.php?action=get_client&username=' . urlencode(trim($username));
        return $this->sendRequest($url);
    }

    /**
     * Create an unpaid invoice before redirecting customer to pay via Send Money
     * @param string $invoiceNumber
     * @param int $clientId
     * @param float $amount
     * @return array|null
     */
    public function createInvoice($invoiceNumber, $clientId, $amount) {
        $url = $this->apiUrl . '/api.php?action=create_invoice';
        $payload = [
            'invoice_number' => $invoiceNumber,
            'client_id' => $clientId,
            'amount' => $amount
        ];
        return $this->sendRequest($url, 'POST', $payload);
    }

    private function sendRequest($url, $method = 'GET', $data = null) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $this->bearerToken,
            'Content-Type: application/json',
            'Accept: application/json'
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && $response) {
            return json_decode($response, true);
        }
        return ['success' => false, 'http_code' => $httpCode, 'raw' => $response];
    }
}

// ==========================================
// Usage Example in ISP Billing / Web Store:
// ==========================================

/*
$gateway = new PaymentGatewayClient('http://your-server-ip', 'BKASH_PERSONAL_2026_SECRET_KEY');

// 1. Customer submits TrxID '9ABCDE1235' on checkout form:
$result = $gateway->verifyTrx('9ABCDE1235');

if (!empty($result['found']) && $result['status'] === 'PROCESSED') {
    $paidAmount = $result['amount'];
    $provider = $result['provider']; // 'BKASH' or 'NAGAD'
    $reference = $result['reference']; // e.g. 'myhome2'
    
    // -> Automatically activate MikroTik Hotspot or unblock ISP client:
    // activateUserOnMikrotik($reference);
    
    echo "Payment verified successfully! Tk " . $paidAmount . " via " . $provider;
} else {
    echo "Payment not yet received or invalid TrxID. Please try again after 30 seconds.";
}
*/
