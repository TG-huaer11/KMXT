<?php
require_once __DIR__ . '/../common.php';

if (isAdmin()) {
    header('Location: index.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $googleCode = trim($_POST['google_code'] ?? '');

    if (!checkActionRate($pdo, 'login_fail', 20, 600)) {
        $error = '尝试过于频繁，请 10 分钟后再试';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM admin WHERE username = ?");
        $stmt->execute([$username]);
        $admin = $stmt->fetch();

        if ($admin && $admin['lock_until'] && strtotime($admin['lock_until']) > time()) {
            $error = '账号已被锁定，请稍后再试（锁定至 ' . $admin['lock_until'] . '）';
        } elseif ($admin && password_verify($password, $admin['password'])) {
            $gaOk = true;
            if (!empty($admin['google_secret'])) {
                $ga = new GoogleAuthenticator();
                $gaOk = $ga->verifyCode($admin['google_secret'], $googleCode);
            }
            if ($gaOk) {
                $pdo->prepare("UPDATE admin SET login_fail = 0, lock_until = NULL WHERE id = ?")->execute([$admin['id']]);
                session_regenerate_id(true);
                $_SESSION[ADMIN_SESSION] = true;
                $_SESSION['admin_id'] = $admin['id'];
                unset($_SESSION['csrf_token']);
                header('Location: ' . (empty($admin['google_secret']) ? 'bind_google.php' : 'index.php'));
                exit;
            }
            writeLog($pdo, 'LOGIN', 'login_fail', '验证码错误');
            $error = adminLoginFail($pdo, $admin, '用户名、密码或验证码错误');
        } else {
            if ($admin) {
                writeLog($pdo, 'LOGIN', 'login_fail', '密码错误');
                $error = adminLoginFail($pdo, $admin, '用户名、密码或验证码错误');
            } else {
                writeLog($pdo, 'LOGIN', 'login_fail', '用户不存在');
                $error = '用户名、密码或验证码错误';
            }
        }
    }
}

function adminLoginFail($pdo, $admin, $normalMsg) {
    $fail = (int)$admin['login_fail'] + 1;
    if ($fail >= LOGIN_FAIL_MAX) {
        $lockUntil = date('Y-m-d H:i:s', time() + LOGIN_LOCK_MINUTES * 60);
        $pdo->prepare("UPDATE admin SET login_fail = ?, lock_until = ? WHERE id = ?")
            ->execute([$fail, $lockUntil, $admin['id']]);
        return '错误次数过多，账号已锁定 ' . LOGIN_LOCK_MINUTES . ' 分钟';
    }
    $pdo->prepare("UPDATE admin SET login_fail = ? WHERE id = ?")->execute([$fail, $admin['id']]);
    return $normalMsg . '（还可尝试 ' . (LOGIN_FAIL_MAX - $fail) . ' 次）';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理员登录</title>
    <style>
        body{font-family:sans-serif;background:#f0f2f5;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
        .box{background:#fff;padding:40px;border-radius:12px;width:380px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
        h2{text-align:center;margin-bottom:24px}
        input{width:100%;padding:12px;margin-bottom:16px;border:1px solid #d9d9d9;border-radius:6px;box-sizing:border-box}
        button{width:100%;padding:12px;background:#1890ff;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:16px}
        .error{color:#cf1322;margin-bottom:12px;text-align:center;font-size:14px}
        .tip{font-size:13px;color:#999;text-align:center;margin-top:12px}
    </style>
</head>
<body>
<div class="box">
    <h2>管理员登录</h2>
    <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="post">
        <input type="text" name="username" placeholder="用户名" required value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">
        <input type="password" name="password" placeholder="密码" required>
        <input type="text" name="google_code" placeholder="谷歌验证码（未绑定可留空）" maxlength="6" autocomplete="off">
        <button type="submit">登录</button>
    </form>
    <div class="tip">首次登录后请立即绑定谷歌验证器</div>
</div>
</body>
</html>