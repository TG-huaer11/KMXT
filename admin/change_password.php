<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    
    $oldPassword = $_POST['old_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $stmt = $pdo->prepare("SELECT * FROM admin WHERE id = ?");
    $stmt->execute([$_SESSION['admin_id']]);
    $admin = $stmt->fetch();

    if (!password_verify($oldPassword, $admin['password'])) {
        $error = '原密码错误';
    } elseif (strlen($newPassword) < 6) {
        $error = '新密码长度不能少于6位';
    } elseif ($newPassword !== $confirmPassword) {
        $error = '两次输入的新密码不一致';
    } else {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE admin SET password = ? WHERE id = ?")->execute([$hash, $admin['id']]);
        $message = '密码修改成功！请牢记新密码。';
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>修改密码</title>
    <style>
        body{font-family:sans-serif;margin:0;background:#f5f5f5}
        .header{background:#001529;color:#fff;padding:16px 24px;display:flex;justify-content:space-between}
        .header a{color:#fff;text-decoration:none;margin-left:16px}
        .container{max-width:500px;margin:40px auto;background:#fff;padding:30px;border-radius:8px}
        .form-group{margin-bottom:18px}
        label{display:block;margin-bottom:6px;font-weight:500}
        input{width:100%;padding:10px;border:1px solid #d9d9d9;border-radius:4px;box-sizing:border-box}
        button{padding:10px 24px;background:#1890ff;color:#fff;border:none;border-radius:4px;cursor:pointer}
        .msg{color:green;margin-bottom:16px}
        .error{color:#cf1322;margin-bottom:16px}
    </style>
</head>
<body>
<div class="header">
    <div>修改密码</div>
    <div>
        <a href="index.php">首页</a>
        <a href="logout.php">退出</a>
    </div>
</div>
<div class="container">
    <h2>修改管理员密码</h2>
    <?php if ($message): ?><div class="msg"><?= $message ?></div><?php endif; ?>
    <?php if ($error): ?><div class="error"><?= $error ?></div><?php endif; ?>
    
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <div class="form-group">
            <label>原密码</label>
            <input type="password" name="old_password" required>
        </div>
        <div class="form-group">
            <label>新密码（至少6位）</label>
            <input type="password" name="new_password" required minlength="6">
        </div>
        <div class="form-group">
            <label>确认新密码</label>
            <input type="password" name="confirm_password" required minlength="6">
        </div>
        <button type="submit">确认修改</button>
    </form>
</div>
</body>
</html>