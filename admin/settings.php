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
$quickItems = json_decode($settings['chat_quick_replies'] ?? '[]', true);
if (!is_array($quickItems)) {
    $quickItems = [];
}

$countryOptions = getCountryOptions($pdo);
$yearOptions = getYearOptions($pdo);
$countryText = implode("\n", $countryOptions);
$yearText = implode("\n", $yearOptions);

// 保存设置
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();

    $quick = [];
    $names = $_POST['quick_name'] ?? [];
    $contents = $_POST['quick_content'] ?? [];
    if (is_array($names) && is_array($contents)) {
        $count = min(count($names), count($contents), 12);
        for ($i = 0; $i < $count; $i++) {
            $name = trim((string)$names[$i]);
            $content = trim((string)$contents[$i]);
            if ($name === '' || $content === '') {
                continue;
            }
            if (function_exists('mb_substr')) {
                $name = mb_substr($name, 0, 20);
                $content = mb_substr($content, 0, 2000);
            }
            $quick[] = ['name' => $name, 'content' => $content];
        }
    }

    // 处理国家和年份选项（每行一个）
    $countryLines = array_filter(array_map('trim', explode("\n", $_POST['country_options'] ?? '')));
    $yearLines = array_filter(array_map('trim', explode("\n", $_POST['year_options'] ?? '')));
    $countryLines = array_values(array_unique($countryLines));
    $yearLines = array_values(array_unique($yearLines));

    $items = [
        'auto_reply_enabled'      => $_POST['auto_reply_enabled'] ?? '0',
        'auto_reply_content'      => trim($_POST['auto_reply_content'] ?? ''),
        'out_of_stock_notice'     => trim($_POST['out_of_stock_notice'] ?? ''),
        'urgent_notice'           => trim($_POST['urgent_notice'] ?? ''),
        'stock_warning_threshold' => intval($_POST['stock_warning_threshold'] ?? 5),
        'chat_quick_replies'      => json_encode($quick, JSON_UNESCAPED_UNICODE),
        'country_options'         => json_encode($countryLines, JSON_UNESCAPED_UNICODE),
        'year_options'            => json_encode($yearLines, JSON_UNESCAPED_UNICODE),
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
        .quick-row {
            border: 1px solid #eee;
            border-radius: 6px;
            padding: 10px;
            margin: 10px 0;
            background: #fafafa;
        }
        .quick-head { display: flex; gap: 8px; align-items: center; margin-bottom: 8px; }
        .quick-head input { flex: 1; width: auto; }
        .quick-row textarea { width: 100%; min-height: 90px; }
        .quick-row .btn-del { background: #ff4d4f; padding: 8px 12px; flex-shrink: 0; }
        .btn-add { background: #52c41a; margin-top: 4px; }
    </style>
</head>
<body>
<?php adminHeader('系统设置'); ?>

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
                <label>聊天常用入口</label>
                <div class="tip">用户进入客服后，这些按钮显示在输入框上方。点击后会发送按钮名，并以客服身份回复对应内容。最多 12 个，名称为空的不保存。</div>
                <div id="quickList">
                    <?php foreach ($quickItems as $item): ?>
                        <div class="quick-row">
                            <div class="quick-head">
                                <input type="text" name="quick_name[]" maxlength="20" value="<?= htmlspecialchars($item['name'] ?? '') ?>" placeholder="入口名称，如：卡密问题">
                                <button type="button" class="btn btn-del" onclick="this.closest('.quick-row').remove()">删除</button>
                            </div>
                            <textarea name="quick_content[]" placeholder="点击后的回复内容"><?= htmlspecialchars($item['content'] ?? '') ?></textarea>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-add" onclick="addQuick()">添加入口</button>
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

            <div class="form-group">
                <label>国家选项配置（每行一个）</label>
                <textarea name="country_options" rows="6" placeholder="中国&#10;美国&#10;日本&#10;韩国"><?= htmlspecialchars($countryText) ?></textarea>
                <div class="tip">卡密生成和API导入时的国家下拉选项。每行填写一个国家名称，空行会被忽略。</div>
            </div>

            <div class="form-group">
                <label>年份选项配置（每行一个）</label>
                <textarea name="year_options" rows="6" placeholder="2024&#10;2025&#10;2026&#10;2027"><?= htmlspecialchars($yearText) ?></textarea>
                <div class="tip">卡密生成和API导入时的年份下拉选项。每行填写一个年份，空行会被忽略。</div>
            </div>

            <button type="submit" class="btn">保存设置</button>
        </form>
    </div>
</div>
<script>
function addQuick() {
    const list = document.getElementById('quickList');
    if (list.querySelectorAll('.quick-row').length >= 12) {
        alert('最多 12 个入口');
        return;
    }
    const row = document.createElement('div');
    row.className = 'quick-row';
    row.innerHTML = '<div class="quick-head">'
        + '<input type="text" name="quick_name[]" maxlength="20" placeholder="入口名称，如：卡密问题">'
        + '<button type="button" class="btn btn-del" onclick="this.closest(\'.quick-row\').remove()">删除</button>'
        + '</div>'
        + '<textarea name="quick_content[]" placeholder="点击后的回复内容"></textarea>';
    list.appendChild(row);
}
</script>
</body>
</html>
