<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$ga = new GoogleAuthenticator();
$stmt = $pdo->prepare("SELECT * FROM admin WHERE id = ?");
$stmt->execute([$_SESSION['admin_id']]);
$admin = $stmt->fetch();

$message = '';
$secret = $admin['google_secret'];

if (empty($secret) || isset($_GET['reset'])) {
    $secret = $ga->createSecret();
    $pdo->prepare("UPDATE admin SET google_secret = ? WHERE id = ?")->execute([$secret, $admin['id']]);
}

$qrCodeUrl = $ga->getQRCodeGoogleUrl('API卡密系统', $secret, 'huaer.shop');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = trim($_POST['code'] ?? '');
    if ($ga->verifyCode($secret, $code)) {
        $message = '<div style="color:green;margin:12px 0">绑定成功！请妥善保管验证器。</div>';
    } else {
        $message = '<div style="color:red;margin:12px 0">验证码错误，请重试</div>';
    }
}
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
<div class="box">
    <h2>绑定谷歌验证器</h2>
    <p>请使用 Google Authenticator / Microsoft Authenticator 扫描下方二维码：</p>
    <img src="<?= $qrCodeUrl ?>" alt="QR Code">
    <p>密钥（手动输入）：<code><?= $secret ?></code></p>
    <form method="post">
        <p>输入验证器上的 6 位验证码确认绑定：</p>
        <input type="text" name="code" maxlength="6" required>
        <button type="submit">确认绑定</button>
    </form>
    <?= $message ?>
    <p style="margin-top:20px"><a href="index.php">返回后台</a></p>
</div>
</body>
</html>