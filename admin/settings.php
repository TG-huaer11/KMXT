<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();

// 获取所有设置
$settings = [];
$stmt = $pdo->query("SELECT name, value FROM settings");
while ($row = $stmt->fetch()) {
    $settings[$row['name']] = $row['value'];
}

$autoEnabled   = $settings['auto_reply_enabled'] ?? '0';
$autoContent   = $settings['auto_reply_content'] ?? '您好，已收到您的消息，客服稍后回复，请稍等。';
$outOfStock    = $settings['out_of_stock_notice'] ?? '';
$urgentNotice  = $settings['urgent_notice'] ?? '';
$stockThreshold = $settings['stock_warning_threshold'] ?? 5;

// 保存设置
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();

    $items = [
        'auto_reply_enabled'      => $_POST['auto_reply_enabled'] ?? '0',
        'auto_reply_content'      => trim($_POST['auto_reply_content'] ?? ''),
        'out_of_stock_notice'     => trim($_POST['out_of_stock_notice'] ?? ''),
        'urgent_notice'           => trim($_POST['urgent_notice'] ?? ''),
        'stock_warning_threshold' => intval($_POST['stock_warning_threshold'] ?? 5),
    ];

    foreach ($items as $name => $value) {
        $pdo->prepare("INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?")
            ->execute([$name, $value, $value]);
    }

    header('Location: settings.php?msg=1');
    exit;
}

$msg = isset($_GET['msg']) ? '保存成功！' : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>系统设置</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Microsoft YaHei", sans-serif; background: #f5f5f5; }
        .header {
            background: #001529; color: #fff; padding: 14px 24px;
            display: flex; justify-content: space-between; align-items: center;
        }
        .header a { color: #fff; text-decoration: none; margin-left: 16px; font-size: 14px; }
        .chat-dot {
            display: inline-block; width: 8px; height: 8px; background: #ff4d4f;
            border-radius: 50%; margin-left: 5px; vertical-align: middle;
        }
        .container { max-width: 800px; margin: 20px auto; padding: 0 16px; }
        .card {
            background: #fff; border-radius: 8px; padding: 24px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.08);
        }
        h2 { margin-bottom: 20px; font-size: 18px; }
        .form-group { margin-bottom: 20px; }
        .form-group label {
            display: block; margin-bottom: 6px; font-weight: 500; font-size: 14px;
        }
        .form-group input[type="text"],
        .form-group input[type="number"],
        .form-group select,
        .form-group textarea {
            width: 100%; padding: 10px 12px; border: 1px solid #d9d9d9;
            border-radius: 6px; font-size: 14px;
        }
        .form-group textarea { min-height: 100px; resize: vertical; line-height: 1.6; }
        .form-group select { width: 200px; }
        .btn {
            padding: 10px 24px; background: #1890ff; color: #fff; border: none;
            border-radius: 6px; font-size: 14px; cursor: pointer;
        }
        .btn:hover { background: #40a9ff; }
        .success {
            background: #f6ffed; color: #389e0d; padding: 10px 16px;
            border-radius: 6px; margin-bottom: 16px; border: 1px solid #b7eb8f;
        }
        .tip { font-size: 12px; color: #999; margin-top: 4px; }
    </style>
</head>
<body>
<div class="header">
    <div>系统设置</div>
    <div>
        <a href="index.php">首页</a>
        <a href="cards.php">卡密管理</a>
        <a href="apis.php">API管理</a>
        <a href="logs.php">兑换日志</a>
        <a href="chat.php">客服聊天<?php if ($unreadChat > 0): ?><span class="chat-dot"></span><?php endif; ?></a>
        <a href="settings.php">系统设置</a>
        <a href="change_password.php">修改密码</a>
        <a href="logout.php">退出</a>
    </div>
</div>

<div class="container">
    <div class="card">
        <h2>系统设置</h2>

        <?php if ($msg): ?>
            <div class="success"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

            <div class="form-group">
                <label>自动回复开关</label>
                <select name="auto_reply_enabled">
                    <option value="0" <?= $autoEnabled == '0' ? 'selected' : '' ?>>关闭</option>
                    <option value="1" <?= $autoEnabled == '1' ? 'selected' : '' ?>>开启</option>
                </select>
                <div class="tip">开启后，用户发送消息会自动回复下方内容</div>
            </div>

            <div class="form-group">
                <label>自动回复内容</label>
                <textarea name="auto_reply_content" rows="3"><?= htmlspecialchars($autoContent) ?></textarea>
            </div>

            <div class="form-group">
                <label>缺货 / 异常公告（兑换失败时显示）</label>
                <textarea name="out_of_stock_notice" rows="4"><?= htmlspecialchars($outOfStock) ?></textarea>
            </div>

            <div class="form-group">
                <label>紧急公告（兑换页面顶部显示）</label>
                <textarea name="urgent_notice" rows="3"><?= htmlspecialchars($urgentNotice) ?></textarea>
                <div class="tip">留空则不显示</div>
            </div>

            <div class="form-group">
                <label>库存预警阈值</label>
                <input type="number" name="stock_warning_threshold" value="<?= intval($stockThreshold) ?>" min="0">
                <div class="tip">当某国家+年份可用API数量 ≤ 此值时，首页显示预警</div>
            </div>

            <button type="submit" class="btn">保存设置</button>
        </form>
    </div>
</div>
</body>
</html>