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

    $stmt = $pdo->prepare("SELECT * FROM admin WHERE username = ?");
    $stmt->execute([$username]);
    $admin = $stmt->fetch();

    if ($admin) {
        // 检查是否被锁定
        if ($admin['lock_until'] && strtotime($admin['lock_until']) > time()) {
            $error = '账号已被锁定，请稍后再试（锁定至 ' . $admin['lock_until'] . '）';
        } elseif (password_verify($password, $admin['password'])) {
            // 密码正确
            if (!empty($admin['google_secret'])) {
                $ga = new GoogleAuthenticator();
                if (!$ga->verifyCode($admin['google_secret'], $googleCode)) {
                    $error = '谷歌验证码错误';
                    // 失败次数+1
                    $pdo->prepare("UPDATE admin SET login_fail = login_fail + 1 WHERE id = ?")->execute([$admin['id']]);
                } else {
                    // 登录成功，清空失败次数
                    $pdo->prepare("UPDATE admin SET login_fail = 0, lock_until = NULL WHERE id = ?")->execute([$admin['id']]);
                    $_SESSION[ADMIN_SESSION] = true;
                    $_SESSION['admin_id'] = $admin['id'];
                    header('Location: index.php');
                    exit;
                }
            } else {
                // 未绑定谷歌，直接登录并跳转绑定
                $pdo->prepare("UPDATE admin SET login_fail = 0, lock_until = NULL WHERE id = ?")->execute([$admin['id']]);
                $_SESSION[ADMIN_SESSION] = true;
                $_SESSION['admin_id'] = $admin['id'];
                header('Location: bind_google.php');
                exit;
            }
        } else {
            // 密码错误
            $fail = $admin['login_fail'] + 1;
            if ($fail >= LOGIN_FAIL_MAX) {
                $lockUntil = date('Y-m-d H:i:s', time() + LOGIN_LOCK_MINUTES * 60);
                $pdo->prepare("UPDATE admin SET login_fail = ?, lock_until = ? WHERE id = ?")
                    ->execute([$fail, $lockUntil, $admin['id']]);
                $error = '密码错误次数过多，账号已锁定 ' . LOGIN_LOCK_MINUTES . ' 分钟';
            } else {
                $pdo->prepare("UPDATE admin SET login_fail = ? WHERE id = ?")->execute([$fail, $admin['id']]);
                $error = '用户名或密码错误（还可尝试 ' . (LOGIN_FAIL_MAX - $fail) . ' 次）';
            }
        }
    } else {
        $error = '用户名或密码错误';
    }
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