<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$ga = new GoogleAuthenticator();
$stmt = $pdo->prepare("SELECT * FROM admin WHERE id = ?");
$stmt->execute([$_SESSION['admin_id']]);
$admin = $stmt->fetch();

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'reset') {
        if (!password_verify($_POST['password'] ?? '', $admin['password'])) {
            $error = '密码错误，未重置验证器';
        } else {
            $_SESSION['pending_google_secret'] = $ga->createSecret();
            $message = '已生成新密钥。输入验证器上的验证码并确认后，才会替换旧密钥。';
        }
    } elseif ($action === 'confirm') {
        $pending = $_SESSION['pending_google_secret'] ?? '';
        if ($pending === '') {
            $error = '没有待确认的密钥，请重新打开本页';
        } elseif ($ga->verifyCode($pending, trim($_POST['code'] ?? ''))) {
            $pdo->prepare("UPDATE admin SET google_secret = ?, login_fail = 0, lock_until = NULL WHERE id = ?")
                ->execute([$pending, $admin['id']]);
            unset($_SESSION['pending_google_secret']);
            $admin['google_secret'] = $pending;
            $message = '绑定成功。请妥善保管验证器，旧密钥已失效。';
        } else {
            $error = '验证码错误，请重试。密钥尚未更换。';
        }
    }
}

if (empty($admin['google_secret']) && empty($_SESSION['pending_google_secret'])) {
    $_SESSION['pending_google_secret'] = $ga->createSecret();
}

$pendingSecret = $_SESSION['pending_google_secret'] ?? '';
$otpauth = $pendingSecret !== ''
    ? 'otpauth://totp/' . rawurlencode('API卡密系统') . '?secret=' . rawurlencode($pendingSecret) . '&issuer=' . rawurlencode('KMXT')
    : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>绑定谷歌验证器</title>
    <style>
        body{font-family:sans-serif;background:#f5f5f5;padding:40px}
        .box{max-width:500px;margin:0 auto;background:#fff;padding:30px;border-radius:10px}
        img{display:block;margin:20px auto}
        input{padding:10px;width:180px}
        button{padding:10px 20px;background:#1890ff;color:#fff;border:none;border-radius:4px;cursor:pointer}
    </style>
</head>
<body>
<?php adminHeader('绑定谷歌验证器'); ?>
<div class="box">
    <h2>绑定谷歌验证器</h2>
    <?php if ($message): ?><p style="color:green"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <?php if ($error): ?><p style="color:#cf1322"><?= htmlspecialchars($error) ?></p><?php endif; ?>

    <?php if ($pendingSecret !== ''): ?>
        <p>请在 Google Authenticator / Microsoft Authenticator 中手动添加账号。密钥只在本页显示，不会发送到外部二维码网站。</p>
        <p>账号名：API卡密系统</p>
        <p>密钥（手动输入）：<code><?= htmlspecialchars($pendingSecret) ?></code></p>
        <p style="word-break:break-all">或复制此链接到验证器：<br><code><?= htmlspecialchars($otpauth) ?></code></p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="confirm">
            <p>输入验证器上的 6 位验证码确认绑定：</p>
            <input type="text" name="code" maxlength="6" required autocomplete="off">
            <button type="submit">确认绑定</button>
        </form>
    <?php else: ?>
        <p style="color:green">谷歌验证器已绑定。登录时必须填写动态验证码。</p>
        <form method="post" onsubmit="return confirm('确定重置验证器？旧验证器会在新验证码确认后失效。')">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="reset">
            <p>重置需要再次输入登录密码：</p>
            <input type="password" name="password" required>
            <button type="submit">重置验证器</button>
        </form>
    <?php endif; ?>
    <p style="margin-top:20px"><a href="index.php">返回后台</a></p>
</div>
</body>
</html>