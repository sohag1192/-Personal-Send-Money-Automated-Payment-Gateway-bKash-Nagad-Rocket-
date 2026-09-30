<?php
/**
 * Web-Based SMS Test Simulator
 * Easily test Nagad & bKash SMS parsing and matching logic
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

requireAuth();
$currentUser = getCurrentUser();

$pdo = getDbConnection();
$token = getValidBearerToken($pdo);

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
$dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
$dir = ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
$apiUrl = $protocol . $_SERVER['HTTP_HOST'] . $dir . '/bkash/index.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SMS Payload Test Simulator</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #f8fafc; padding: 30px; color: #1e293b; }
        .container { max-width: 650px; margin: 0 auto; background: white; border-radius: 12px; padding: 24px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); border: 1px solid #e2e8f0; }
        h2 { font-size: 20px; font-weight: 700; margin-bottom: 20px; color: #0f172a; }
        .form-group { margin-bottom: 16px; }
        label { display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px; }
        input, textarea, select { width: 100%; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; box-sizing: border-box; }
        textarea { height: 100px; resize: vertical; }
        .btn { background: #134e4a; color: white; border: none; padding: 12px 20px; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; width: 100%; transition: background 0.2s; }
        .btn:hover { background: #0f3d3a; }
        .quick-buttons { display: flex; gap: 8px; margin-bottom: 16px; }
        .btn-quick { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 6px 12px; border-radius: 6px; font-size: 12px; cursor: pointer; }
        .btn-quick:hover { background: #e2e8f0; }
        #responseBox { margin-top: 20px; padding: 16px; background: #0f172a; color: #38bdf8; border-radius: 8px; font-family: monospace; font-size: 13px; white-space: pre-wrap; display: none; }
        .nav-links { margin-bottom: 16px; }
        .nav-links a { color: #0284c7; text-decoration: none; font-size: 13px; }
    </style>
</head>
<body>

<div class="container">
    <div class="nav-links" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <div>
            <a href="viewer.php">&larr; Back to Payment Viewer</a> | 
            <a href="sms_table.php">SMS Table</a> | 
            <a href="billing_history.php">Billing History</a> | 
            <a href="webhooks.php" style="color: #7c3aed; font-weight: 700;">🔗 Webhooks</a> | 
            <a href="download.php" style="color: #0d9488; font-weight: 700;">📲 Download APK</a>
        </div>
        <div style="display:flex; align-items:center; gap:8px;">
            <span style="font-size:12px; font-weight:600; color:#334155; background:#f1f5f9; padding:4px 10px; border-radius:15px; border:1px solid #cbd5e1;">👤 <?php echo htmlspecialchars($currentUser['username'] ?? 'admin'); ?></span>
            <a href="change_password.php" style="font-size:12px; font-weight:600; color:#0f766e; background:#f0fdfa; padding:4px 10px; border-radius:15px; border:1px solid #99f6e4; text-decoration:none;">🔑 Password</a>
            <a href="logout.php" style="font-size:12px; font-weight:600; color:#be123c; background:#fff1f2; padding:4px 10px; border-radius:15px; border:1px solid #fecdd3; text-decoration:none;">🚪 Logout</a>
        </div>
    </div>

    <h2>📱 SMS Gateway Payload Simulator</h2>

    <div class="quick-buttons">
        <button type="button" class="btn-quick" onclick="setNagadDemo()">Load Nagad Demo</button>
        <button type="button" class="btn-quick" onclick="setBkashDemo()">Load bKash Demo</button>
        <button type="button" class="btn-quick" onclick="setInvoiceDemo()">Load Invoice Match Demo</button>
    </div>

    <form id="testForm">
        <div class="form-group">
            <label>API Endpoint</label>
            <input type="text" id="apiUrl" value="<?php echo htmlspecialchars($apiUrl); ?>">
        </div>

        <div class="form-group">
            <label>Bearer Token</label>
            <input type="text" id="bearerToken" value="<?php echo htmlspecialchars($token); ?>">
        </div>

        <div class="form-group">
            <label>Test Payload Sender Number</label>
            <input type="text" id="senderNumber" value="01712345678">
        </div>

        <div class="form-group">
            <label>Test Payload Full SMS</label>
            <textarea id="smsText">NAGAD: You have received Tk 1200 from 01712345678. Ref myhome2. TrxID 9ABCDE1235.</textarea>
        </div>

        <button type="button" class="btn" onclick="sendSimulatedPayload()">🚀 Send Payload to Server</button>
    </form>

    <div id="responseBox"></div>
</div>

<script>
function setNagadDemo() {
    const randomTrx = 'NAG' + Math.floor(10000000 + Math.random() * 90000000);
    document.getElementById('senderNumber').value = '01712345678';
    document.getElementById('smsText').value = `NAGAD: You have received Tk 1200 from 01712345678. Ref myhome2. TrxID ${randomTrx}.`;
}

function setBkashDemo() {
    const randomTrx = 'BK' + Math.random().toString(36).substring(2, 10).toUpperCase();
    document.getElementById('senderNumber').value = '01812345678';
    document.getElementById('smsText').value = `You have received Tk 500.00 from 01812345678. Ref myhome2. TrxID ${randomTrx} at 28/09/2026 13:10.`;
}

function setInvoiceDemo() {
    const randomTrx = 'INV' + Math.random().toString(36).substring(2, 10).toUpperCase();
    document.getElementById('senderNumber').value = '01912345678';
    document.getElementById('smsText').value = `NAGAD: You have received Tk 1500 from 01912345678. Ref INV-1025. TrxID ${randomTrx}.`;
}

function sendSimulatedPayload() {
    const url = document.getElementById('apiUrl').value;
    const token = document.getElementById('bearerToken').value;
    const sender = document.getElementById('senderNumber').value;
    const sms = document.getElementById('smsText').value;

    const resBox = document.getElementById('responseBox');
    resBox.style.display = 'block';
    resBox.innerText = 'Sending payload to server...';

    fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Authorization': 'Bearer ' + token
        },
        body: JSON.stringify({
            sender: sender,
            sms: sms
        })
    })
    .then(r => r.json())
    .then(data => {
        resBox.innerText = JSON.stringify(data, null, 2);
    })
    .catch(err => {
        resBox.innerText = 'Error: ' + err;
    });
}
</script>

</body>
</html>
