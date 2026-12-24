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

function tgFoldersDir() {
    $dir = __DIR__ . '/uploads/tg';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function tgFolderPathOk($path, $base) {
    $realBase = realpath($base);
    $real = realpath($path);
    if (!$realBase || !$real) {
        return false;
    }
    $prefix = $realBase . DIRECTORY_SEPARATOR;
    return $real === $realBase || strpos($real, $prefix) === 0;
}

function listTgFolders() {
    $base = tgFoldersDir();
    $items = [];
    foreach (scandir($base) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $base . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($path) || !tgFolderPathOk($path, $base)) {
            continue;
        }
        $count = 0;
        $size = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $file) {
            if ($file->isFile()) {
                $count++;
                $size += $file->getSize();
            }
        }
        $items[] = [
            'name' => $name,
            'files' => $count,
            'size' => $size,
            'mtime' => filemtime($path) ?: 0,
        ];
    }
    usort($items, function ($a, $b) {
        return $b['mtime'] <=> $a['mtime'];
    });
    return $items;
}

function deleteTgFolder($name) {
    $base = tgFoldersDir();
    $name = str_replace(["\0", '/', '\\'], '', (string)$name);
    if ($name === '' || $name === '.' || $name === '..') {
        return false;
    }
    $path = $base . DIRECTORY_SEPARATOR . $name;
    if (!is_dir($path) || !tgFolderPathOk($path, $base)) {
        return false;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    return @rmdir($path);
}

function extractApiAccountId($apiLink) {
    $apiLink = trim((string)$apiLink);
    $head = $apiLink;
    $bar = strpos($apiLink, '|');
    if ($bar !== false) {
        $head = substr($apiLink, 0, $bar);
    }
    $head = trim($head);
    if (!preg_match('/^[+\s]*\d/', $head)) {
        return '';
    }
    if (preg_match('/^[+\s]*([\d\s().\-]+)/', $head, $m)) {
        $head = $m[1];
    }
    $digits = preg_replace('/\D+/', '', $head);
    if (preg_match('/^\d{4,20}$/', $digits)) {
        return $digits;
    }
    return '';
}

function renameTgFolderByApi($apiLink, $remark) {
    $id = extractApiAccountId($apiLink);
    if ($id === '') {
        return false;
    }
    $base = tgFoldersDir();
    $src = $base . DIRECTORY_SEPARATOR . $id;
    if (!is_dir($src)) {
        $src = $base . DIRECTORY_SEPARATOR . '+' . $id;
    }
    if (!is_dir($src) || !tgFolderPathOk($src, $base)) {
        return false;
    }
    $safeRemark = preg_replace('/[\/\\\\:*?"<>|\r\n\t]+/u', ' ', (string)$remark);
    $safeRemark = trim(preg_replace('/\s+/u', ' ', $safeRemark));
    if ($safeRemark === '') {
        $safeRemark = '已出库';
    }
    if (function_exists('mb_substr') && mb_strlen($safeRemark) > 80) {
        $safeRemark = mb_substr($safeRemark, 0, 80);
    }
    $newName = $safeRemark . ' ' . $id;
    $dest = $base . DIRECTORY_SEPARATOR . $newName;
    if (file_exists($dest)) {
        $dest = $base . DIRECTORY_SEPARATOR . $newName . ' ' . date('His');
    }
    return @rename($src, $dest);
}

function adminHeader($title) {
    global $pdo;
    static $cssDone = false;
    $unread = 0;
    try {
        $unread = (int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();
    } catch (Exception $e) {
    }
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $items = [
        'index.php' => '首页',
        'cards.php' => '卡密管理',
        'apis.php' => 'API管理',
        'folders.php' => '文件夹',
        'logs.php' => '兑换日志',
        'chat.php' => '客服聊天',
        'settings.php' => '系统设置',
        'change_password.php' => '修改密码',
        'bind_google.php' => '谷歌验证器',
    ];
    if (!$cssDone) {
        echo '<style>
        .admin-header{position:sticky;top:0;z-index:40;background:#001529;color:#fff;padding:12px 20px;display:flex;justify-content:space-between;align-items:center;gap:16px}
        .admin-title{font-size:16px;white-space:nowrap}
        .admin-nav{display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end}
        .admin-nav a{color:#fff;text-decoration:none;margin-left:6px;font-size:14px;padding:6px 10px;border-radius:4px}
        .admin-nav a:hover{background:rgba(255,255,255,.12)}
        .admin-nav a.active{background:#1890ff}
        .admin-nav .chat-dot{display:inline-block;width:8px;height:8px;background:#ff4d4f;border-radius:50%;margin-left:5px;vertical-align:middle}
        </style>';
        $cssDone = true;
    }
    echo '<div class="header admin-header">';
    echo '<div class="admin-title">' . htmlspecialchars($title) . '</div>';
    echo '<div class="admin-nav">';
    foreach ($items as $href => $label) {
        $active = $current === $href ? ' class="active"' : '';
        echo '<a href="' . $href . '"' . $active . '>' . $label;
        if ($href === 'chat.php' && $unread > 0) {
            echo '<span class="chat-dot"></span>';
        }
        echo '</a>';
    }
    echo '<a href="logout.php">退出</a>';
    echo '</div></div>';
}

function getCountryOptions($pdo) {
    try {
        $val = $pdo->query("SELECT value FROM settings WHERE name = 'country_options'")->fetchColumn();
        $arr = json_decode($val ?: '[]', true);
        return is_array($arr) ? array_values(array_filter(array_map('trim', $arr))) : [];
    } catch (Exception $e) {
        return [];
    }
}

function getYearOptions($pdo) {
    try {
        $val = $pdo->query("SELECT value FROM settings WHERE name = 'year_options'")->fetchColumn();
        $arr = json_decode($val ?: '[]', true);
        return is_array($arr) ? array_values(array_filter(array_map('trim', $arr))) : [];
    } catch (Exception $e) {
        return [];
    }
}
