<?php
/**
 * Payment Gateway Configuration & Database Connection
 */

// Database Credentials
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'payment_gateway');

// Fallback Bearer Token (can also be read from gateway_settings table)
define('DEFAULT_BEARER_TOKEN', 'BKASH_PERSONAL_2026_SECRET_KEY');

// Timezone
date_default_timezone_set('Asia/Dhaka');

// Polyfill for getallheaders() on CLI/Nginx/Windows FastCGI
if (!function_exists('getallheaders')) {
    function getallheaders() {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) === 'HTTP_') {
                $rawName = substr($name, 5);
                $cleanName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $rawName))));
                $headers[$cleanName] = $value;
                $headers[strtolower($cleanName)] = $value;
                $headers[strtoupper($cleanName)] = $value;
                $headers[str_replace('_', '-', $rawName)] = $value;
                $headers[strtolower(str_replace('_', '-', $rawName))] = $value;
                $headers[strtoupper(str_replace('_', '-', $rawName))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['Content-Length'] = $_SERVER['CONTENT_LENGTH'];
        }
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
        }
        return $headers;
    }
}

// Establish PDO Database Connection (MySQL with automatic SQLite fallback)
function getDbConnection() {
    static $pdo = null;
    if ($pdo === null) {
        // First try MySQL
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            return $pdo;
        } catch (Exception $mysqlError) {
            // MySQL offline -> Fallback to SQLite database file
            $sqlitePath = __DIR__ . '/payment_gateway.sqlite';
            $isNew = !file_exists($sqlitePath);
            try {
                $pdo = new PDO("sqlite:" . $sqlitePath, null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);

                if ($isNew) {
                    initSqliteDb($pdo);
                }
            } catch (Exception $e) {
                http_response_code(500);
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => false,
                    'message' => 'Database connection failed: ' . $e->getMessage()
                ]);
                exit;
            }
        }
        ensureGatewayDevicesTable($pdo);
        ensureUsersTable($pdo);
        ensureWebhookSystem($pdo);
    }
    return $pdo;
}

function ensureGatewayDevicesTable($pdo) {
    static $ensured = false;
    if ($ensured) return;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS gateway_devices (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    device_id TEXT UNIQUE NOT NULL,
                    device_name TEXT,
                    model TEXT,
                    battery_level INTEGER DEFAULT 100,
                    is_charging INTEGER DEFAULT 0,
                    ip_address TEXT,
                    status TEXT DEFAULT 'ONLINE',
                    last_ping DATETIME DEFAULT CURRENT_TIMESTAMP,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gateway_devices` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `device_id` VARCHAR(100) UNIQUE NOT NULL,
                    `device_name` VARCHAR(150) DEFAULT NULL,
                    `model` VARCHAR(100) DEFAULT NULL,
                    `battery_level` INT DEFAULT 100,
                    `is_charging` TINYINT(1) DEFAULT 0,
                    `ip_address` VARCHAR(50) DEFAULT NULL,
                    `status` ENUM('ONLINE', 'OFFLINE', 'DISCONNECTED') DEFAULT 'ONLINE',
                    `last_ping` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }
        $ensured = true;
    } catch (Exception $e) {
        // Table already exists or silent pass
    }
}

function ensureUsersTable($pdo) {
    static $ensured = false;
    if ($ensured) return;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT UNIQUE NOT NULL,
                    email TEXT UNIQUE,
                    password TEXT NOT NULL,
                    role TEXT DEFAULT 'admin',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `users` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `username` VARCHAR(100) UNIQUE NOT NULL,
                    `email` VARCHAR(150) UNIQUE DEFAULT NULL,
                    `password` VARCHAR(255) NOT NULL,
                    `role` VARCHAR(50) DEFAULT 'admin',
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }

        // Seed default admin if table is empty
        $stmt = $pdo->query("SELECT COUNT(*) FROM users");
        if ($stmt->fetchColumn() == 0) {
            $hash = password_hash('admin123', PASSWORD_BCRYPT);
            $ins = $pdo->prepare("INSERT INTO users (username, email, password, role) VALUES (?, ?, ?, ?)");
            $ins->execute(['admin', 'admin@rootbd.xyz', $hash, 'admin']);
        }
        $ensured = true;
    } catch (Exception $e) {
        // Silent pass
    }
}

function ensureWebhookSystem($pdo) {
    static $ensured = false;
    if ($ensured) return;

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $cols = $pdo->query("PRAGMA table_info(incoming_transactions)")->fetchAll(PDO::FETCH_ASSOC);
            $colNames = array_column($cols, 'name');
            if (!in_array('webhook_status', $colNames)) {
                $pdo->exec("ALTER TABLE incoming_transactions ADD COLUMN webhook_status TEXT DEFAULT NULL");
            }
            if (!in_array('webhook_response', $colNames)) {
                $pdo->exec("ALTER TABLE incoming_transactions ADD COLUMN webhook_response TEXT DEFAULT NULL");
            }
        } else {
            // MySQL
            try {
                $pdo->exec("ALTER TABLE `incoming_transactions` ADD COLUMN `webhook_status` VARCHAR(100) DEFAULT NULL");
            } catch (Exception $e) {}
            try {
                $pdo->exec("ALTER TABLE `incoming_transactions` ADD COLUMN `webhook_response` TEXT DEFAULT NULL");
            } catch (Exception $e) {}
        }

        // Default webhook settings from user configuration
        $defaultWebhookSettings = [
            'webhook_url' => 'http://localhost:8000/api/sms_webhook.php',
            'webhook_secret' => '7aa602955562a73d215940a04720349d',
            'webhook_header' => 'X-SMS-TOKEN',
            'webhook_enabled' => '1'
        ];

        foreach ($defaultWebhookSettings as $k => $v) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM gateway_settings WHERE setting_key = ?");
            $stmt->execute([$k]);
            if ($stmt->fetchColumn() == 0) {
                $ins = $pdo->prepare("INSERT INTO gateway_settings (setting_key, setting_value) VALUES (?, ?)");
                $ins->execute([$k, $v]);
            }
        }

        $ensured = true;
    } catch (Exception $e) {
        // Silent pass
    }
}

function initSqliteDb($pdo) {
    ensureGatewayDevicesTable($pdo);
    ensureUsersTable($pdo);
    ensureWebhookSystem($pdo);
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS gateway_settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            setting_key TEXT UNIQUE NOT NULL,
            setting_value TEXT NOT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        INSERT OR IGNORE INTO gateway_settings (setting_key, setting_value) 
        VALUES ('bearer_token', 'BKASH_PERSONAL_2026_SECRET_KEY');

        CREATE TABLE IF NOT EXISTS clients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            name TEXT NOT NULL,
            phone TEXT NOT NULL,
            email TEXT,
            advance_balance REAL DEFAULT 0.00,
            status TEXT DEFAULT 'active',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        INSERT OR IGNORE INTO clients (id, username, name, phone, advance_balance) 
        VALUES (913, 'myhome2', 'Swapon Kumar', '01712345678', 1200.00);

        CREATE TABLE IF NOT EXISTS invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_number TEXT UNIQUE NOT NULL,
            client_id INTEGER,
            amount REAL NOT NULL,
            paid_amount REAL DEFAULT 0.00,
            status TEXT DEFAULT 'unpaid',
            due_date DATE,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_id INTEGER,
            invoice_id INTEGER,
            amount REAL NOT NULL,
            discount REAL DEFAULT 0.00,
            method TEXT DEFAULT 'bkash_personal',
            trx_id TEXT NOT NULL,
            entry_by TEXT DEFAULT 'bkash_personal',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS incoming_transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status TEXT DEFAULT 'PENDING',
            provider TEXT NOT NULL,
            sender TEXT NOT NULL,
            reference TEXT,
            amount REAL NOT NULL,
            trx_id TEXT UNIQUE NOT NULL,
            billing_match TEXT,
            result_note TEXT,
            raw_sms TEXT NOT NULL,
            received_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        INSERT OR IGNORE INTO incoming_transactions (id, status, provider, sender, reference, amount, trx_id, billing_match, result_note, raw_sms, received_at) VALUES
        (25, 'PROCESSED', 'BKASH', '01712345678', 'myhome2', 500.00, 'DEM4HT5C1K', 'client:913', 'No due invoice found. Stored as advance payment. Payment #18.', 'You have received Tk 500.00 from 01712345678. Ref myhome2. TrxID DEM4HT5C1K at 22/05/2026 10:51.', '2026-05-22 10:51:00'),
        (26, 'UNMATCHED', 'NAGAD', '01712345678', 'INV-1025', 1200.00, '9ABCDE1234', 'INV-1025', 'No invoice or client matched from reference/sender.', 'NAGAD: You have received Tk 1200 from 01712345678. Ref INV-1025. TrxID 9ABCDE1234.', '2026-05-24 12:50:00'),
        (27, 'PROCESSED', 'NAGAD', '01712345678', 'myhome2', 1200.00, '9ABCDE1235', 'client:913', 'No due invoice found. Stored as advance payment. Payment #20.', 'NAGAD: You have received Tk 1200 from 01712345678. Ref myhome2. TrxID 9ABCDE1235.', '2026-05-24 13:04:00');
    ");
}

// Retrieve valid bearer token from DB or config
function getValidBearerToken($pdo) {
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM gateway_settings WHERE setting_key = 'bearer_token' LIMIT 1");
        $stmt->execute();
        $row = $stmt->fetch();
        if ($row && !empty($row['setting_value'])) {
            return trim($row['setting_value']);
        }
    } catch (Exception $e) {
        // Fallback to default
    }
    return DEFAULT_BEARER_TOKEN;
}

// Retrieve External Webhook settings
function getWebhookSettings($pdo) {
    ensureWebhookSystem($pdo);
    $defaults = [
        'url' => 'http://localhost:8000/api/sms_webhook.php',
        'secret' => '7aa602955562a73d215940a04720349d',
        'header' => 'X-SMS-TOKEN',
        'enabled' => '1',
        'ip_whitelist' => 'None (Open)',
        'mode' => 'ENABLED',
        'status_text' => 'FORWARDING (ENABLED)'
    ];

    try {
        $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM gateway_settings WHERE setting_key IN ('webhook_url', 'webhook_secret', 'webhook_header', 'webhook_enabled', 'webhook_ip_whitelist', 'webhook_mode', 'webhook_status_text')");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $enabled = isset($rows['webhook_enabled']) ? (string)$rows['webhook_enabled'] : $defaults['enabled'];
        $mode = !empty($rows['webhook_mode']) ? trim($rows['webhook_mode']) : ($enabled == '1' ? 'ENABLED' : 'DISABLED');
        $statusText = !empty($rows['webhook_status_text']) ? trim($rows['webhook_status_text']) : ($mode === '404_FAILED' ? '404 FAILED' : ($enabled == '1' ? 'FORWARDING (ENABLED)' : 'DISABLED'));
        return [
            'url' => !empty($rows['webhook_url']) ? trim($rows['webhook_url']) : $defaults['url'],
            'secret' => !empty($rows['webhook_secret']) ? trim($rows['webhook_secret']) : $defaults['secret'],
            'header' => !empty($rows['webhook_header']) ? trim($rows['webhook_header']) : $defaults['header'],
            'enabled' => $enabled,
            'ip_whitelist' => !empty($rows['webhook_ip_whitelist']) ? trim($rows['webhook_ip_whitelist']) : $defaults['ip_whitelist'],
            'mode' => $mode,
            'status_text' => $statusText
        ];
    } catch (Exception $e) {
        return $defaults;
    }
}

// Save External Webhook settings and sync with webhooks table
function saveWebhookSettings($pdo, $url, $secret, $header = 'X-SMS-TOKEN', $enabled = '1', $ipWhitelist = 'None (Open)') {
    ensureWebhookSystem($pdo);
    ensureWebhookTables($pdo);

    $settings = [
        'webhook_url' => trim($url),
        'webhook_secret' => trim($secret),
        'webhook_header' => trim($header) ?: 'X-SMS-TOKEN',
        'webhook_enabled' => $enabled ? '1' : '0',
        'webhook_ip_whitelist' => trim($ipWhitelist) ?: 'None (Open)'
    ];

    foreach ($settings as $k => $v) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM gateway_settings WHERE setting_key = ?");
        $stmt->execute([$k]);
        if ($stmt->fetchColumn() > 0) {
            $up = $pdo->prepare("UPDATE gateway_settings SET setting_value = ?, updated_at = CURRENT_TIMESTAMP WHERE setting_key = ?");
            $up->execute([$v, $k]);
        } else {
            $ins = $pdo->prepare("INSERT INTO gateway_settings (setting_key, setting_value) VALUES (?, ?)");
            $ins->execute([$k, $v]);
        }
    }

    // Sync with webhooks table for dispatcher
    try {
        $find = $pdo->prepare("SELECT id FROM webhooks WHERE url = ? LIMIT 1");
        $find->execute([$url]);
        $existingId = $find->fetchColumn();

        if ($existingId) {
            $upWh = $pdo->prepare("UPDATE webhooks SET secret_key = ?, is_active = ? WHERE id = ?");
            $upWh->execute([$secret, $enabled ? 1 : 0, $existingId]);
        } else {
            $insWh = $pdo->prepare("INSERT INTO webhooks (name, url, secret_key, events, is_active) VALUES (?, ?, ?, 'all', ?)");
            $insWh->execute([$url, $url, $secret, $enabled ? 1 : 0]);
        }
    } catch (Exception $e) {
        // Silent pass
    }

    return true;
}

// Helper to authenticate Bearer Token or X-SMS-TOKEN
function authenticateBearerToken($pdo) {
    $headers = getallheaders();
    $authHeader = '';

    if (isset($headers['Authorization'])) {
        $authHeader = $headers['Authorization'];
    } elseif (isset($headers['authorization'])) {
        $authHeader = $headers['authorization'];
    } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    }

    $providedToken = '';
    if (!empty($authHeader) && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        $providedToken = trim($matches[1]);
    }

    // Also check X-SMS-TOKEN or custom header
    $whSettings = getWebhookSettings($pdo);
    $customHeaderName = $whSettings['header'] ?? 'X-SMS-TOKEN';

    if (empty($providedToken)) {
        foreach ([$customHeaderName, 'X-SMS-TOKEN', 'x-sms-token', 'X-Sms-Token'] as $hName) {
            if (isset($headers[$hName])) {
                $providedToken = trim($headers[$hName]);
                break;
            }
            $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $hName));
            if (isset($_SERVER[$serverKey])) {
                $providedToken = trim($_SERVER[$serverKey]);
                break;
            }
        }
    }

    if (empty($providedToken)) {
        return false;
    }

    $expectedBearer = getValidBearerToken($pdo);
    if (hash_equals($expectedBearer, $providedToken)) {
        return true;
    }

    if (!empty($whSettings['secret']) && hash_equals($whSettings['secret'], $providedToken)) {
        return true;
    }

    // Fallback default secret
    if (hash_equals('7aa602955562a73d215940a04720349d', $providedToken)) {
        return true;
    }

    return false;
}


/**
 * Record or update Android listener device heartbeat and battery/status
 */
function updateDeviceHeartbeat($pdo, $deviceId, $deviceName = '', $model = '', $battery = null, $isCharging = null, $status = 'ONLINE', $ip = '') {
    ensureGatewayDevicesTable($pdo);
    if (empty($deviceId)) {
        $deviceId = 'default_listener_device';
    }
    if (empty($ip)) {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1';
    }
    $now = date('Y-m-d H:i:s');

    try {
        $stmt = $pdo->prepare("SELECT id, device_name, model, battery_level, is_charging FROM gateway_devices WHERE device_id = ? LIMIT 1");
        $stmt->execute([$deviceId]);
        $existing = $stmt->fetch();

        if ($existing) {
            $finalName = !empty($deviceName) ? $deviceName : $existing['device_name'];
            $finalModel = !empty($model) ? $model : $existing['model'];
            $finalBattery = ($battery !== null && $battery !== '') ? (int)$battery : $existing['battery_level'];
            $finalCharging = ($isCharging !== null && $isCharging !== '') ? (int)$isCharging : $existing['is_charging'];

            $upStmt = $pdo->prepare("
                UPDATE gateway_devices 
                SET device_name = ?, model = ?, battery_level = ?, is_charging = ?, ip_address = ?, status = ?, last_ping = ?
                WHERE device_id = ?
            ");
            $upStmt->execute([$finalName, $finalModel, $finalBattery, $finalCharging, $ip, $status, $now, $deviceId]);
        } else {
            $finalName = !empty($deviceName) ? $deviceName : 'Android Phone';
            $finalModel = !empty($model) ? $model : 'Android Listener';
            $finalBattery = ($battery !== null && $battery !== '') ? (int)$battery : 100;
            $finalCharging = ($isCharging !== null && $isCharging !== '') ? (int)$isCharging : 0;

            $insStmt = $pdo->prepare("
                INSERT INTO gateway_devices (device_id, device_name, model, battery_level, is_charging, ip_address, status, last_ping, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insStmt->execute([$deviceId, $finalName, $finalModel, $finalBattery, $finalCharging, $ip, $status, $now, $now]);
        }
    } catch (Exception $e) {
        error_log("Heartbeat update error: " . $e->getMessage());
    }
}

/**
 * Get Android listener device real-time online/offline status
 * @param PDO $pdo
 * @param int $thresholdSeconds Consider offline if last ping is older than this (default 60 seconds)
 * @return array
 */
function getDeviceHeartbeatStatus($pdo, $thresholdSeconds = 60) {
    ensureGatewayDevicesTable($pdo);
    try {
        $stmt = $pdo->query("SELECT * FROM gateway_devices ORDER BY last_ping DESC LIMIT 1");
        $dev = $stmt ? $stmt->fetch() : null;

        if (!$dev) {
            return [
                'has_device' => false,
                'is_online' => false,
                'status' => 'OFFLINE',
                'status_label' => 'No Device Connected',
                'device_name' => 'No Android Listener',
                'model' => 'N/A',
                'battery_level' => null,
                'is_charging' => false,
                'ip_address' => null,
                'last_ping' => null,
                'seconds_ago' => null,
                'time_ago_str' => 'Never connected'
            ];
        }

        $lastTime = strtotime($dev['last_ping']);
        $diff = time() - $lastTime;
        if ($diff < 0) $diff = 0;

        // If app explicitly reported DISCONNECTED or last ping exceeded threshold
        $isOnline = ($diff <= $thresholdSeconds) && ($dev['status'] === 'ONLINE');

        if ($diff < 60) {
            $timeAgo = $diff . 's ago';
        } elseif ($diff < 3600) {
            $timeAgo = floor($diff / 60) . 'm ago';
        } else {
            $timeAgo = floor($diff / 3600) . 'h ago';
        }

        $statusStr = $isOnline ? 'CONNECTED' : ($dev['status'] === 'DISCONNECTED' ? 'DISCONNECTED' : 'OFFLINE');
        $labelStr = $isOnline ? 'Connected (Online)' : ($dev['status'] === 'DISCONNECTED' ? 'Disconnected (Offline)' : 'Offline / Inactive');

        return [
            'has_device' => true,
            'is_online' => $isOnline,
            'status' => $statusStr,
            'status_label' => $labelStr,
            'device_name' => $dev['device_name'] ?: 'Android Phone',
            'model' => $dev['model'] ?: '',
            'battery_level' => $dev['battery_level'] !== null ? (int)$dev['battery_level'] : null,
            'is_charging' => (bool)$dev['is_charging'],
            'ip_address' => $dev['ip_address'],
            'last_ping' => $dev['last_ping'],
            'seconds_ago' => $diff,
            'time_ago_str' => $timeAgo
        ];
    } catch (Exception $e) {
        return [
            'has_device' => false,
            'is_online' => false,
            'status' => 'OFFLINE',
            'status_label' => 'Error checking device status',
            'device_name' => 'Error',
            'model' => 'N/A',
            'battery_level' => null,
            'is_charging' => false,
            'ip_address' => null,
            'last_ping' => null,
            'seconds_ago' => null,
            'time_ago_str' => 'N/A'
        ];
    }
}
