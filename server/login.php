<?php
require_once __DIR__ . '/auth.php';

startAppSession();

// If already logged in, redirect to viewer.php
if (isLoggedIn()) {
    $redirect = $_GET['redirect'] ?? 'viewer.php';
    header("Location: " . $redirect);
    exit;
}

$errorMsg = '';
$successMsg = '';
$activeTab = 'login';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';

    if ($action === 'login') {
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if (empty($username) || empty($password)) {
            $errorMsg = 'Please enter both username and password';
        } else {
            $res = attemptLogin($username, $password);
            if ($res['success']) {
                $redirect = $_GET['redirect'] ?? 'viewer.php';
                header("Location: " . $redirect);
                exit;
            } else {
                $errorMsg = $res['message'];
            }
        }
    } elseif ($action === 'register') {
        $activeTab = 'register';
        $username = trim($_POST['reg_username'] ?? $_POST['username'] ?? '');
        $email = trim($_POST['reg_email'] ?? $_POST['email'] ?? '');
        $password = trim($_POST['reg_password'] ?? $_POST['password'] ?? '');
        $confirmPassword = trim($_POST['reg_confirm_password'] ?? $_POST['confirm_password'] ?? '');

        if (empty($username) || empty($password)) {
            $errorMsg = 'Username and password are required';
        } elseif ($password !== $confirmPassword) {
            $errorMsg = 'Passwords do not match';
        } else {
            $res = attemptRegister($username, $email, $password);
            if ($res['success']) {
                $redirect = $_GET['redirect'] ?? 'viewer.php';
                header("Location: " . $redirect);
                exit;
            } else {
                $errorMsg = $res['message'];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Server Login - Personal Payment Gateway</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Inter', sans-serif;
        }
        body {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            color: #1e293b;
        }
        .login-card {
            background: #ffffff;
            width: 100%;
            max-width: 440px;
            border-radius: 16px;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.3), 0 10px 10px -5px rgba(0, 0, 0, 0.2);
            overflow: hidden;
        }
        .card-header {
            background: #134e4a;
            color: white;
            padding: 30px 24px 24px;
            text-align: center;
        }
        .gateway-badge {
            display: inline-block;
            background: rgba(255, 255, 255, 0.15);
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            margin-bottom: 12px;
        }
        .card-header h1 {
            font-size: 20px;
            font-weight: 700;
        }
        .card-header p {
            font-size: 13px;
            color: #99f6e4;
            margin-top: 6px;
        }

        /* Tabs */
        .tab-switch {
            display: flex;
            background: #f1f5f9;
            border-bottom: 1px solid #e2e8f0;
        }
        .tab-btn {
            flex: 1;
            padding: 14px;
            text-align: center;
            font-size: 13px;
            font-weight: 600;
            color: #64748b;
            cursor: pointer;
            border: none;
            background: none;
            transition: all 0.2s;
        }
        .tab-btn.active {
            color: #134e4a;
            background: #ffffff;
            border-bottom: 2px solid #134e4a;
        }

        .card-body {
            padding: 28px 24px;
        }

        .alert-error {
            background-color: #fee2e2;
            border: 1px solid #fca5a5;
            color: #991b1b;
            padding: 12px 14px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 20px;
        }
        .alert-success {
            background-color: #dcfce7;
            border: 1px solid #86efac;
            color: #166534;
            padding: 12px 14px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 18px;
        }
        label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            margin-bottom: 6px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        input[type="text"],
        input[type="email"],
        input[type="password"] {
            width: 100%;
            padding: 12px 14px;
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            color: #0f172a;
            outline: none;
            transition: border 0.2s;
        }
        input:focus {
            border-color: #134e4a;
            box-shadow: 0 0 0 3px rgba(19, 78, 74, 0.15);
        }

        .btn-submit {
            width: 100%;
            background: #134e4a;
            color: #ffffff;
            border: none;
            padding: 13px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
            margin-top: 8px;
        }
        .btn-submit:hover {
            background: #0f3d3a;
        }

        .credentials-hint {
            margin-top: 24px;
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 8px;
            padding: 12px 14px;
            font-size: 12px;
            color: #475569;
            line-height: 1.5;
        }
        .credentials-hint strong {
            color: #0f172a;
        }
    </style>
</head>
<body>

<div class="login-card">
    <div class="card-header">
        <span class="gateway-badge">bKash & Nagad Automation</span>
        <h1>Server Account Login</h1>
        <p>Login to access payment viewer & billing controls</p>
    </div>

    <div class="tab-switch">
        <button type="button" class="tab-btn <?php echo $activeTab === 'login' ? 'active' : ''; ?>" onclick="showTab('login')">
            🔒 Login
        </button>
        <button type="button" class="tab-btn <?php echo $activeTab === 'register' ? 'active' : ''; ?>" onclick="showTab('register')">
            ✨ Create Account
        </button>
    </div>

    <div class="card-body">
        <?php if (!empty($errorMsg)): ?>
            <div class="alert-error"><?php echo htmlspecialchars($errorMsg); ?></div>
        <?php endif; ?>

        <?php if (!empty($successMsg)): ?>
            <div class="alert-success"><?php echo htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>

        <!-- Login Form -->
        <div id="tabLogin" style="<?php echo $activeTab === 'login' ? '' : 'display:none;'; ?>">
            <form method="POST" action="">
                <input type="hidden" name="action" value="login">

                <div class="form-group">
                    <label>Username or Email</label>
                    <input type="text" name="username" placeholder="admin" value="admin" required autofocus>
                </div>

                <div class="form-group">
                    <label>Password</label>
                    <input type="password" name="password" placeholder="••••••••" value="admin123" required>
                </div>

                <button type="submit" class="btn-submit">🚀 Login to Dashboard</button>
            </form>

            <div class="credentials-hint">
                🔑 <strong>Default Master Admin:</strong><br>
                Username: <code>admin</code><br>
                Password: <code>admin123</code>
            </div>
        </div>

        <!-- Register / Create Account Form -->
        <div id="tabRegister" style="<?php echo $activeTab === 'register' ? '' : 'display:none;'; ?>">
            <form method="POST" action="">
                <input type="hidden" name="action" value="register">

                <div class="form-group">
                    <label>Desired Username</label>
                    <input type="text" name="reg_username" placeholder="e.g. manager" required>
                </div>

                <div class="form-group">
                    <label>Email Address</label>
                    <input type="email" name="reg_email" placeholder="manager@yourdomain.com">
                </div>

                <div class="form-group">
                    <label>New Password</label>
                    <input type="password" name="reg_password" placeholder="••••••••" required>
                </div>

                <div class="form-group">
                    <label>Confirm Password</label>
                    <input type="password" name="reg_confirm_password" placeholder="••••••••" required>
                </div>

                <button type="submit" class="btn-submit">✨ Create Server Account</button>
            </form>
        </div>
    </div>
</div>

<script>
function showTab(tabName) {
    if (tabName === 'login') {
        document.getElementById('tabLogin').style.display = 'block';
        document.getElementById('tabRegister').style.display = 'none';
        document.querySelectorAll('.tab-btn')[0].classList.add('active');
        document.querySelectorAll('.tab-btn')[1].classList.remove('active');
    } else {
        document.getElementById('tabLogin').style.display = 'none';
        document.getElementById('tabRegister').style.display = 'block';
        document.querySelectorAll('.tab-btn')[0].classList.remove('active');
        document.querySelectorAll('.tab-btn')[1].classList.add('active');
    }
}
</script>

</body>
</html>
