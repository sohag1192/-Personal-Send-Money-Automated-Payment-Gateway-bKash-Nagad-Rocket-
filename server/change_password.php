<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

requireAuth();
$currentUser = getCurrentUser();

$errorMsg = '';
$successMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
        $errorMsg = 'সবগুলো ঘর সঠিকভাবে পূরণ করুন (All fields are required)';
    } elseif ($newPassword !== $confirmPassword) {
        $errorMsg = 'নতুন পাসওয়ার্ড দুটি মিলছে না (New passwords do not match)';
    } else {
        $res = changePassword($currentUser['id'], $currentPassword, $newPassword);
        if ($res['success']) {
            $successMsg = $res['message'];
        } else {
            $errorMsg = $res['message'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password - Payment Gateway</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background-color: #0b1329;
            color: #f8fafc;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
        }
        .card {
            background: #111e38;
            border: 1px solid #1e293b;
            border-radius: 16px;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.5), 0 8px 10px -6px rgba(0, 0, 0, 0.5);
            width: 100%;
            max-width: 440px;
            padding: 32px 28px;
        }
        .nav-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #94a3b8;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            margin-bottom: 20px;
            transition: color 0.15s;
        }
        .nav-back:hover {
            color: #14b8a6;
        }
        .header {
            text-align: center;
            margin-bottom: 24px;
        }
        .icon-circle {
            width: 52px;
            height: 52px;
            background: linear-gradient(135deg, #0d9488 0%, #0891b2 100%);
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 16px;
            box-shadow: 0 10px 15px -3px rgba(13, 148, 136, 0.3);
            font-size: 24px;
        }
        .header h1 {
            font-size: 22px;
            font-weight: 700;
            color: #f8fafc;
            margin-bottom: 6px;
        }
        .header p {
            font-size: 13px;
            color: #94a3b8;
        }
        .user-tag {
            display: inline-block;
            background: #1e293b;
            color: #38bdf8;
            padding: 3px 10px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 12px;
            margin-top: 6px;
            border: 1px solid #334155;
        }
        .alert {
            padding: 12px 16px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .alert-error {
            background-color: rgba(239, 68, 68, 0.15);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #fca5a5;
        }
        .alert-success {
            background-color: rgba(16, 185, 129, 0.15);
            border: 1px solid rgba(16, 185, 129, 0.3);
            color: #6ee7b7;
        }
        .form-group {
            margin-bottom: 18px;
        }
        label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #cbd5e1;
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .input-wrapper {
            position: relative;
        }
        input[type="password"],
        input[type="text"] {
            width: 100%;
            background: #0b1329;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 12px 14px;
            color: #f8fafc;
            font-size: 14px;
            transition: all 0.2s;
            outline: none;
        }
        input:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.2);
        }
        .toggle-btn {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #64748b;
            cursor: pointer;
            font-size: 14px;
        }
        .btn-submit {
            width: 100%;
            background: linear-gradient(135deg, #0d9488 0%, #0f766e 100%);
            color: white;
            border: none;
            padding: 13px 20px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            margin-top: 8px;
        }
        .btn-submit:hover {
            opacity: 0.95;
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(13, 148, 136, 0.3);
        }
        .footer-links {
            margin-top: 24px;
            text-align: center;
            border-top: 1px solid #1e293b;
            padding-top: 18px;
            display: flex;
            justify-content: space-around;
            font-size: 13px;
        }
        .footer-links a {
            color: #94a3b8;
            text-decoration: none;
            transition: color 0.15s;
        }
        .footer-links a:hover {
            color: #14b8a6;
        }
    </style>
</head>
<body>

<div class="card">
    <a href="viewer.php" class="nav-back">&larr; Back to Payment Viewer</a>

    <div class="header">
        <div class="icon-circle">🔐</div>
        <h1>Change Password</h1>
        <p>আপনার সার্ভার অ্যাকাউন্টের পাসওয়ার্ড পরিবর্তন করুন</p>
        <span class="user-tag">👤 Logged in as: <?php echo htmlspecialchars($currentUser['username']); ?></span>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="alert alert-error">
            <span>⚠️</span>
            <span><?php echo htmlspecialchars($errorMsg); ?></span>
        </div>
    <?php endif; ?>

    <?php if (!empty($successMsg)): ?>
        <div class="alert alert-success">
            <span>✅</span>
            <span><?php echo htmlspecialchars($successMsg); ?></span>
        </div>
    <?php endif; ?>

    <form method="POST" action="change_password.php">
        <div class="form-group">
            <label for="current_password">বর্তমান পাসওয়ার্ড (Current Password)</label>
            <div class="input-wrapper">
                <input type="password" id="current_password" name="current_password" required placeholder="Enter current password">
            </div>
        </div>

        <div class="form-group">
            <label for="new_password">নতুন পাসওয়ার্ড (New Password)</label>
            <div class="input-wrapper">
                <input type="password" id="new_password" name="new_password" required placeholder="Minimum 4 characters">
            </div>
        </div>

        <div class="form-group">
            <label for="confirm_password">পুনরায় নতুন পাসওয়ার্ড (Confirm New Password)</label>
            <div class="input-wrapper">
                <input type="password" id="confirm_password" name="confirm_password" required placeholder="Re-enter new password">
            </div>
        </div>

        <button type="submit" class="btn-submit">💾 Update Password</button>
    </form>

    <div class="footer-links">
        <a href="viewer.php">📊 Dashboard</a>
        <a href="sms_table.php">📱 SMS Table</a>
        <a href="webhooks.php" style="color:#a78bfa;">🔗 Webhooks</a>
        <a href="logout.php" style="color:#f87171;">🚪 Logout</a>
    </div>
</div>

</body>
</html>
