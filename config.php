<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'config.php') {
    http_response_code(404);
    exit;
}
define('DB_HOST', 'localhost');
define('DB_NAME', 'kmxt');
define('DB_USER', '数据库用户名');
define('DB_PASS', '密码');          // ← 修改这里

define('CARD_LENGTH', 16);
define('SITE_NAME', 'API卡密兑换系统');
define('ADMIN_SESSION', 'api_admin_login');

// 安全配置
define('RATE_LIMIT_COUNT', 8);      // 1分钟内最多尝试次数
define('RATE_LIMIT_SECONDS', 60);
define('LOGIN_FAIL_MAX', 5);        // 登录失败次数
define('LOGIN_LOCK_MINUTES', 30);   // 锁定分钟