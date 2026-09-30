<?php
/**
 * Emergency Password Reset CLI Tool
 * Usage: php reset_password.php <username> <new_password>
 * Example: php reset_password.php admin admin123
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line interface (CLI).\n");
}

$username = $argv[1] ?? null;
$newPassword = $argv[2] ?? null;

if (!$username || !$newPassword) {
    echo "========================================================\n";
    echo " 🔐 Payment Gateway - Emergency Password Reset Tool\n";
    echo "========================================================\n";
    echo "Usage: php reset_password.php <username> <new_password>\n";
    echo "Example: php reset_password.php admin mynewpassword123\n\n";

    echo "Available Users:\n";
    $pdo = getDbConnection();
    $users = $pdo->query("SELECT id, username, email, role FROM users")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($users as $u) {
        echo " - ID: {$u['id']} | Username: {$u['username']} | Email: " . ($u['email'] ?: 'none') . "\n";
    }
    echo "\n";
    exit(1);
}

$res = resetPasswordByUsername($username, $newPassword);
if ($res['success']) {
    echo "\n[SUCCESS] {$res['message']}\n";
    echo "You can now login with:\n";
    echo " - Username: {$username}\n";
    echo " - Password: {$newPassword}\n\n";
    exit(0);
} else {
    echo "\n[ERROR] {$res['message']}\n\n";
    exit(1);
}
