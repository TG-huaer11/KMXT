<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/GoogleAuthenticator.php';

// 统一时区为北京时间
date_default_timezone_set('Asia/Shanghai');

// Session 加固
ini_set('session.use_strict_mode', 1);
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443);
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
} else {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_secure', $https ? '1' : '0');
    session_set_cookie_params(0, '/; samesite=Lax', '', $https, true);
}
session_start();

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
    // 让 MySQL 也使用东八区
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    die('数据库连接失败');
}

function isAdmin() {
    return !empty($_SESSION[ADMIN_SESSION]);
}

function requireAdmin() {
    if (!isAdmin()) {
        header('Location: login.php');
        exit;
    }
}

function generateCardKey($length = CARD_LENGTH) {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $key = '';
    for ($i = 0; $i < $length; $i++) {
        $key .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $key;
}

function jsonResponse($data) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getClientIP() {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // 只在本机反代时采信转发头，避免客户端伪造 X-Forwarded-For 绕过限流
    $trusted = ['127.0.0.1', '::1'];
    if (in_array($remote, $trusted, true)) {
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($forwarded !== '') {
            $ip = trim(explode(',', $forwarded)[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return $remote;
}

function checkRateLimit($pdo) {
    $ip = getClientIP();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM logs WHERE ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)");
    $stmt->execute([$ip, RATE_LIMIT_SECONDS]);
    return $stmt->fetchColumn() < RATE_LIMIT_COUNT;
}

function checkActionRate($pdo, $result, $max, $seconds) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM logs WHERE ip = ? AND result = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)");
    $stmt->execute([getClientIP(), $result, $seconds]);
    return (int)$stmt->fetchColumn() < $max;
}

function writeLog($pdo, $cardKey, $result, $message = '') {
    $stmt = $pdo->prepare("INSERT INTO logs (card_key, ip, result, message) VALUES (?, ?, ?, ?)");
    $stmt->execute([$cardKey, getClientIP(), $result, $message]);
}

function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function checkCsrf() {
    $token = $_POST['csrf_token'] ?? '';
    if (!$token || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        die('CSRF 验证失败');
    }
}

function saveChatImage(array $file) {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        return null;
    }
    $size = (int)($file['size'] ?? 0);
    if ($size < 1 || $size > 5 * 1024 * 1024) {
        return null;
    }

    $ext = null;
    $info = @getimagesize($file['tmp_name']);
    $map = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
    ];
    if (defined('IMAGETYPE_WEBP')) {
        $map[IMAGETYPE_WEBP] = 'webp';
    }
    if (is_array($info) && isset($map[$info[2] ?? 0])) {
        $ext = $map[$info[2]];
    }
    if (!$ext) {
        return null;
    }

    $dir = __DIR__ . '/uploads/chat';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return null;
    }
    $name = date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return null;
    }
    @chmod($dir . '/' . $name, 0644);
    return 'uploads/chat/' . $name;
}

function deleteChatImage($relative) {
    $relative = str_replace('\\', '/', (string)$relative);
    if ($relative === '' || strpos($relative, "\0") !== false || strpos($relative, '..') !== false) {
        return;
    }
    if (!preg_match('#^uploads/chat/[A-Za-z0-9._\-]+$#', $relative)) {
        return;
    }
    $base = realpath(__DIR__ . '/uploads/chat');
    $full = realpath(__DIR__ . '/' . $relative);
    if (!$base || !$full || !is_file($full)) {
        return;
    }
    $prefix = $base . DIRECTORY_SEPARATOR;
    if (strpos($full, $prefix) !== 0) {
        return;
    }
    @unlink($full);
}