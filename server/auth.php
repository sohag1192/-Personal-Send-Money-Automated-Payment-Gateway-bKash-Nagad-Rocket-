<?php
/**
 * Server Authentication & Session Management Module
 */

require_once __DIR__ . '/config.php';

function startAppSession() {
    if (session_status() === PHP_SESSION_NONE) {
        // Set secure session cookie parameters
        session_set_cookie_params([
            'lifetime' => 86400 * 7, // 7 days
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
}

/**
 * Check if current user is logged in
 */
function isLoggedIn() {
    startAppSession();
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

/**
 * Get current logged in user information
 */
function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['user_username'] ?? 'admin',
        'email' => $_SESSION['user_email'] ?? '',
        'role' => $_SESSION['user_role'] ?? 'admin'
    ];
}

/**
 * Require authentication on protected pages. Redirects to login.php if not logged in.
 */
function requireAuth() {
    if (!isLoggedIn()) {
        $currentUri = $_SERVER['REQUEST_URI'] ?? 'viewer.php';
        header("Location: login.php?redirect=" . urlencode($currentUri));
        exit;
    }
}

/**
 * Attempt to login user with username/email and password
 */
function attemptLogin($usernameOrEmail, $password) {
    startAppSession();
    $pdo = getDbConnection();

    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1");
    $stmt->execute([$usernameOrEmail, $usernameOrEmail]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_username'] = $user['username'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_role'] = $user['role'];
        return ['success' => true, 'user' => $user];
    }

    return ['success' => false, 'message' => 'Invalid username/email or password'];
}

/**
 * Register a new server account
 */
function attemptRegister($username, $email, $password) {
    startAppSession();
    $pdo = getDbConnection();

    $username = trim($username);
    $email = trim($email);

    if (strlen($username) < 3) {
        return ['success' => false, 'message' => 'Username must be at least 3 characters long'];
    }
    if (strlen($password) < 4) {
        return ['success' => false, 'message' => 'Password must be at least 4 characters long'];
    }

    // Check if username or email already exists
    $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR (email IS NOT NULL AND email = ?) LIMIT 1");
    $checkStmt->execute([$username, $email]);
    if ($checkStmt->fetch()) {
        return ['success' => false, 'message' => 'Username or Email is already registered'];
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $ins = $pdo->prepare("INSERT INTO users (username, email, password, role) VALUES (?, ?, ?, 'admin')");
    $ins->execute([$username, !empty($email) ? $email : null, $hash]);

    $newId = $pdo->lastInsertId();

    // Auto-login newly registered user
    $_SESSION['user_id'] = $newId;
    $_SESSION['user_username'] = $username;
    $_SESSION['user_email'] = $email;
    $_SESSION['user_role'] = 'admin';

    return ['success' => true, 'message' => 'Account created successfully!'];
}

/**
 * Log out current user
 */
function logoutUser() {
    startAppSession();
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
}

/**
 * Change password for logged-in user
 */
function changePassword($userId, $currentPassword, $newPassword) {
    $pdo = getDbConnection();
    
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['success' => false, 'message' => 'User not found.'];
    }

    if (!password_verify($currentPassword, $user['password'])) {
        return ['success' => false, 'message' => 'বর্তমান পাসওয়ার্ডটি সঠিক নয় (Incorrect current password).'];
    }

    if (strlen($newPassword) < 4) {
        return ['success' => false, 'message' => 'নতুন পাসওয়ার্ড কমপক্ষে ৪ অক্ষরের হতে হবে (Minimum 4 characters).'];
    }

    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
    $updateStmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
    $updateStmt->execute([$newHash, $userId]);

    return ['success' => true, 'message' => 'পাসওয়ার্ড সফলভাবে পরিবর্তন করা হয়েছে (Password updated successfully)!'];
}

/**
 * Direct reset password by username (CLI or Admin use)
 */
function resetPasswordByUsername($username, $newPassword) {
    $pdo = getDbConnection();
    if (strlen($newPassword) < 4) {
        return ['success' => false, 'message' => 'New password must be at least 4 characters long.'];
    }

    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    if (!$stmt->fetch()) {
        return ['success' => false, 'message' => "User '{$username}' not found."];
    }

    $hash = password_hash($newPassword, PASSWORD_BCRYPT);
    $update = $pdo->prepare("UPDATE users SET password = ? WHERE username = ?");
    $update->execute([$hash, $username]);
    return ['success' => true, 'message' => "Password for '{$username}' has been updated successfully!"];
}
