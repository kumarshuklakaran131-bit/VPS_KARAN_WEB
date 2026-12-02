<?php
// Production me PHP warnings user ko na dikhein (headers/session issues se bachne ke liye)
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Database Configuration
define('DB_FILE', getenv('DB_FILE') ?: __DIR__ . '/database.db');

// Security Configuration
define('UPLOAD_MAX_SIZE', 1 * 1024 * 1024); // 1MB
define('BOTS_DIR', getenv('BOTS_DIR') ?: dirname(__DIR__) . '/fileshare_bots');
define('SESSION_TIMEOUT', 3600 * 24 * 7); // 7 days

// Shared connection: ek hi request me ek hi SQLite connection
function getDB() {
    static $db = null;
    if ($db === null) {
        $db = new SQLite3(DB_FILE, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $db->busyTimeout(10000);              // lock aane par 10 sec wait karega, turant error nahi
        $db->exec('PRAGMA journal_mode = WAL'); // read/write ek saath chal sakte hain
        $db->exec('PRAGMA synchronous = NORMAL');
    }
    return $db;
}

// Initialize Database (tables banata hai)
function initDatabase() {
    $db = getDB();

    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT UNIQUE NOT NULL,
        email TEXT UNIQUE NOT NULL,
        password TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_login DATETIME,
        is_admin INTEGER DEFAULT 0
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS files (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        file_type TEXT NOT NULL,
        original_name TEXT NOT NULL,
        stored_name TEXT NOT NULL,
        file_size INTEGER NOT NULL,
        download_link TEXT NOT NULL,
        downloads INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS remember_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token TEXT UNIQUE NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS image_shares (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        file_id INTEGER NOT NULL,
        shared_with_user_id INTEGER NOT NULL,
        shared_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (file_id) REFERENCES files(id),
        FOREIGN KEY (shared_with_user_id) REFERENCES users(id)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS websites (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        site_name TEXT NOT NULL,
        site_url TEXT NOT NULL,
        views INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )");

    return $db;
}

// Start session with security
function startSecureSession() {
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.cookie_httponly', 1);
        ini_set('session.use_only_cookies', 1);
        ini_set('session.cookie_secure', 0); // HTTPS chalu hone ke baad 1 karo
        session_start();
    }
}

// Check if user is logged in
function isLoggedIn() {
    startSecureSession();
    return isset($_SESSION['user_id']) && isset($_SESSION['username']);
}

// Get current user ID
function getCurrentUserId() {
    return $_SESSION['user_id'] ?? null;
}

// Get current username
function getCurrentUsername() {
    return $_SESSION['username'] ?? null;
}

// Redirect to login if not authenticated
function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
}

// Format file size
function formatFileSize($bytes) {
    if ($bytes == 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, 2) . ' ' . $units[$pow];
}

// Generate random string
function generateRandomString($length = 16) {
    return bin2hex(random_bytes($length / 2));
}

// Clean filename
function cleanFilename($filename) {
    return preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
}

// Get base URL
function getBaseUrl() {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'];
    $path = dirname($_SERVER['PHP_SELF']);
    return rtrim($protocol . '://' . $host . $path, '/');
}

// Generate remember me token
function generateRememberToken($user_id, $days = 7) {
    $db = getDB();
    $token = bin2hex(random_bytes(32));
    $expires_at = date('Y-m-d H:i:s', time() + ($days * 24 * 3600));

    $stmt = $db->prepare('INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (:user_id, :token, :expires_at)');
    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $stmt->bindValue(':expires_at', $expires_at, SQLITE3_TEXT);
    $stmt->execute();

    return $token;
}

// Verify remember me token
function verifyRememberToken($token) {
    $db = getDB();
    $stmt = $db->prepare('SELECT user_id FROM remember_tokens WHERE token = :token AND expires_at > CURRENT_TIMESTAMP');
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    return $row ? $row['user_id'] : null;
}

// Clean expired tokens
function cleanExpiredTokens() {
    getDB()->exec('DELETE FROM remember_tokens WHERE expires_at < CURRENT_TIMESTAMP');
}

// Rename file
function renameFile($file_id, $user_id, $new_name) {
    if (empty($new_name)) {
        return false;
    }

    $db = getDB();
    $stmt = $db->prepare('UPDATE files SET original_name = :new_name WHERE id = :id AND user_id = :user_id');
    $stmt->bindValue(':new_name', $new_name, SQLITE3_TEXT);
    $stmt->bindValue(':id', $file_id, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $user_id, SQLITE3_INTEGER);
    return $stmt->execute();
}

// ---------- Admin & security helpers ----------

// Admin account seed/promote. Write sirf tab hota hai jab zarurat ho.
function ensureSchema() {
    $db = getDB();

    // is_admin column (purane database ke liye)
    $has_column = false;
    $res = $db->query('PRAGMA table_info(users)');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        if ($row['name'] === 'is_admin') {
            $has_column = true;
        }
    }
    if (!$has_column) {
        $db->exec('ALTER TABLE users ADD COLUMN is_admin INTEGER DEFAULT 0');
    }

    // Telegram/bot hosting table (purane database me bhi ban jaye)
    $db->exec("CREATE TABLE IF NOT EXISTS bots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        source TEXT NOT NULL,
        repo_url TEXT,
        runtime TEXT NOT NULL,
        entry_file TEXT NOT NULL,
        packages TEXT,
        start_cmd TEXT,
        env_text TEXT,
        pid INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_started DATETIME
    )");

    $adminUser = getenv('ADMIN_USERNAME');
    if (!$adminUser) {
        return;
    }
    $adminPass = getenv('ADMIN_PASSWORD');
    $adminEmail = getenv('ADMIN_EMAIL') ?: 'admin@fileshare.local';

    $stmt = $db->prepare('SELECT id, is_admin FROM users WHERE username = :u');
    $stmt->bindValue(':u', $adminUser, SQLITE3_TEXT);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    if (!$user) {
        // Admin account pehli baar banao (password env var se)
        if ($adminPass) {
            $stmt = $db->prepare('INSERT OR IGNORE INTO users (username, email, password, is_admin) VALUES (:u, :e, :p, 1)');
            $stmt->bindValue(':u', $adminUser, SQLITE3_TEXT);
            $stmt->bindValue(':e', $adminEmail, SQLITE3_TEXT);
            $stmt->bindValue(':p', password_hash($adminPass, PASSWORD_DEFAULT), SQLITE3_TEXT);
            $stmt->execute();
        }
    } elseif ((int)$user['is_admin'] !== 1) {
        $stmt = $db->prepare('UPDATE users SET is_admin = 1 WHERE id = :id');
        $stmt->bindValue(':id', $user['id'], SQLITE3_INTEGER);
        $stmt->execute();
    }
}

// Role turant check hoti hai (DB se)
function isAdmin() {
    if (!isLoggedIn()) {
        return false;
    }
    $db = getDB();
    $stmt = $db->prepare('SELECT is_admin FROM users WHERE id = :id');
    $stmt->bindValue(':id', getCurrentUserId(), SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    return $row && (int)$row['is_admin'] === 1;
}

function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        http_response_code(403);
        die('Access denied: sirf admin ke liye.');
    }
}

function csrfToken() {
    startSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf() {
    $sent = $_POST['csrf_token'] ?? '';
    return is_string($sent) && hash_equals(csrfToken(), $sent);
}

// ---------- Startup ----------
if (!file_exists(DB_FILE)) {
    initDatabase();
}
ensureSchema();
?>
