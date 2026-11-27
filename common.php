<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/GoogleAuthenticator.php';

// 统一时区为北京时间
date_default_timezone_set('Asia/Shanghai');

// Session 加固
ini_set('session.cookie_httponly', 1);
ini_set('session.use_strict_mode', 1);
if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
    ini_set('session.cookie_secure', 1);
}
session_start();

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
    return $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function checkRateLimit($pdo) {
    $ip = getClientIP();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM logs WHERE ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)");
    $stmt->execute([$ip, RATE_LIMIT_SECONDS]);
    return $stmt->fetchColumn() < RATE_LIMIT_COUNT;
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