<?php
/**
 * Direct APK Download Endpoint & Info Page
 */

$apkFileName = 'PaymentGateway-bKash-Nagad.apk';
$possiblePaths = [
    __DIR__ . '/' . $apkFileName,
    dirname(__DIR__) . '/' . $apkFileName,
    dirname(__DIR__) . '/android/app/build/outputs/apk/debug/app-debug.apk'
];

$apkPath = null;
foreach ($possiblePaths as $path) {
    if (file_exists($path) && filesize($path) > 100000) {
        $apkPath = $path;
        break;
    }
}

// If direct download requested (default or action=file)
$action = isset($_GET['action']) ? $_GET['action'] : 'download';

if ($action === 'download' && $apkPath) {
    // Clear any previous output
    if (ob_get_level()) {
        ob_end_clean();
    }

    header('Content-Description: File Transfer');
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="' . $apkFileName . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
    header('Pragma: public');
    header('Content-Length: ' . filesize($apkPath));
    readfile($apkPath);
    exit;
}

// Otherwise show APK Download Information Page
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : (isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'localhost');
$dir = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])) : '';
$dir = ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
$downloadUrl = $protocol . $host . $dir . '/download.php?action=download';
$fileSizeMb = $apkPath ? number_format(filesize($apkPath) / (1024 * 1024), 2) : '7.30';
$lastModified = $apkPath ? date('d M Y, h:i A', filemtime($apkPath)) : date('d M Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Download Android SMS Gateway App</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', -apple-system, sans-serif; }
        body { background-color: #f8fafc; color: #1e293b; padding: 40px 20px; }
        .card { max-width: 580px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 36px; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.05); text-align: center; }
        .icon-circle { width: 72px; height: 72px; border-radius: 50%; background: #e6f9f5; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; font-size: 32px; color: #0d9488; }
        h1 { font-size: 22px; font-weight: 700; color: #0f172a; margin-bottom: 8px; }
        p.subtitle { font-size: 14px; color: #64748b; line-height: 1.5; margin-bottom: 24px; }
        .meta-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px; margin-bottom: 24px; text-align: left; font-size: 13px; color: #334155; }
        .meta-row { display: flex; justify-content: space-between; padding: 4px 0; }
        .meta-row strong { color: #0f172a; }
        .btn-download { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 100%; background: #0d9488; color: #ffffff; text-decoration: none; padding: 14px 24px; border-radius: 10px; font-weight: 700; font-size: 15px; transition: background 0.2s; box-shadow: 0 4px 6px -1px rgba(13, 148, 136, 0.2); }
        .btn-download:hover { background: #0f766e; }
        .qr-section { margin-top: 28px; padding-top: 24px; border-top: 1px solid #f1f5f9; }
        .qr-section h3 { font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 12px; }
        .qr-img { width: 140px; height: 140px; border-radius: 8px; border: 1px solid #e2e8f0; padding: 6px; background: #ffffff; }
        .guide-box { margin-top: 24px; text-align: left; font-size: 12px; color: #64748b; line-height: 1.6; background: #fffbeb; border: 1px solid #fef3c7; border-radius: 8px; padding: 12px 16px; }
        .nav-back { margin-top: 24px; display: block; font-size: 13px; color: #0284c7; text-decoration: none; font-weight: 600; }
        .nav-back:hover { text-decoration: underline; }
    </style>
</head>
<body>

<div class="card">
    <div class="icon-circle">📲</div>
    <h1>Payment Gateway Listener App</h1>
    <p class="subtitle">Personal bKash &amp; Nagad automated SMS listener for Android phones.</p>

    <div class="meta-box">
        <div class="meta-row"><span>Package Name:</span> <strong>com.paygateway.smslistener</strong></div>
        <div class="meta-row"><span>File Name:</span> <strong><?php echo htmlspecialchars($apkFileName); ?></strong></div>
        <div class="meta-row"><span>File Size:</span> <strong><?php echo $fileSizeMb; ?> MB</strong></div>
        <div class="meta-row"><span>Updated:</span> <strong><?php echo $lastModified; ?></strong></div>
        <div class="meta-row"><span>Features:</span> <strong>Auto Heartbeat, Battery &amp; Online Status</strong></div>
    </div>

    <a href="<?php echo htmlspecialchars($downloadUrl); ?>" class="btn-download">
        ⬇️ Download APK Now (<?php echo $fileSizeMb; ?> MB)
    </a>

    <div class="qr-section">
        <h3>📱 Scan QR from Mobile to Download Directly:</h3>
        <img class="qr-img" src="https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=<?php echo urlencode($downloadUrl); ?>" alt="Scan to Download APK">
    </div>

    <div class="guide-box">
        <strong>💡 Installation Tip:</strong> When downloading on Android, tap <em>&quot;Download anyway&quot;</em> if prompted. After opening the APK, allow <em>&quot;Install unknown apps&quot;</em> in your browser settings.
    </div>

    <a href="viewer.php" class="nav-back">&larr; Back to Payment Viewer Dashboard</a>
</div>

</body>
</html>
