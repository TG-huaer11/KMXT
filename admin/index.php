<?php
require_once __DIR__ . '/../common.php';
requireAdmin();
// 未读客服消息数量
$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();
// 基础统计
$stats = [
    'card_unused'   => $pdo->query("SELECT COUNT(*) FROM cards WHERE status=0")->fetchColumn(),
    'card_used'     => $pdo->query("SELECT COUNT(*) FROM cards WHERE status=1")->fetchColumn(),
    'card_disabled' => $pdo->query("SELECT COUNT(*) FROM cards WHERE status=2")->fetchColumn(),
    'api_unused'    => $pdo->query("SELECT COUNT(*) FROM apis WHERE status=0")->fetchColumn(),
    'api_used'      => $pdo->query("SELECT COUNT(*) FROM apis WHERE status=1")->fetchColumn(),
];

// 今日统计
$today = date('Y-m-d');
$todayCardRedeem = $pdo->query("SELECT COUNT(*) FROM cards WHERE DATE(used_time) = '$today'")->fetchColumn();
$todayApiOut     = $pdo->query("SELECT COUNT(*) FROM apis WHERE DATE(used_time) = '$today'")->fetchColumn();
$todayViews      = $pdo->query("SELECT COUNT(*) FROM logs WHERE DATE(created_at) = '$today' AND result = 'success'")->fetchColumn();

// 今日补卡数量（当日成功兑换日志中，关联API备注含有“补卡”）
$todayBuKa = $pdo->query("
    SELECT COUNT(*) 
    FROM logs l
    LEFT JOIN cards c ON l.card_key = c.card_key
    LEFT JOIN apis a ON c.used_api_id = a.id
    WHERE DATE(l.created_at) = '$today'
      AND l.result = 'success'
      AND a.remark LIKE '%补卡%'
")->fetchColumn();

// 库存预警阈值
$threshold = (int)($pdo->query("SELECT value FROM settings WHERE name = 'stock_warning_threshold'")->fetchColumn() ?: 5);

// 获取所有出现过的国家+年份（来自卡密表，保证即使API全没了也能看到）
$allTypes = $pdo->query("
    SELECT country, year 
    FROM cards 
    GROUP BY country, year
    ORDER BY country, year
")->fetchAll();

// 计算每个类型的可用库存
$stockList = [];
foreach ($allTypes as $type) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM apis WHERE country = ? AND year = ? AND status = 0");
    $stmt->execute([$type['country'], $type['year']]);
    $cnt = (int)$stmt->fetchColumn();
    
    $stockList[] = [
        'country' => $type['country'],
        'year'    => $type['year'],
        'cnt'     => $cnt
    ];
}

// 分类
$zeroStock = [];      // 已缺货（0）
$lowStock  = [];      // 库存预警（1 ~ threshold）

foreach ($stockList as $item) {
    if ($item['cnt'] === 0) {
        $zeroStock[] = $item;
    } elseif ($item['cnt'] <= $threshold) {
        $lowStock[] = $item;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>后台管理</title>
    <style>
        body{font-family:sans-serif;margin:0;background:#f5f5f5}
        .header{background:#001529;color:#fff;padding:16px 24px;display:flex;justify-content:space-between;align-items:center}
        .header a{color:#fff;text-decoration:none;margin-left:18px}
        .container{max-width:1200px;margin:24px auto;padding:0 16px}
        .stats{display:grid;grid-template-columns:repeat(5,1fr);gap:16px;margin-bottom:24px}
        .stat-card{background:#fff;padding:20px;border-radius:8px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.1)}
        .stat-card .num{font-size:28px;font-weight:bold;color:#1890ff}
        .menu a{display:inline-block;padding:12px 24px;background:#1890ff;color:#fff;text-decoration:none;border-radius:6px;margin-right:12px;margin-bottom:12px}
        
        .today-box{background:#f6ffed;border:1px solid #b7eb8f;padding:16px 20px;border-radius:8px;margin-bottom:24px}
        .today-box h3{color:#389e0d;margin:0 0 12px 0}
        .today-item{display:inline-block;background:#fff;padding:8px 16px;margin:4px;border-radius:4px;border:1px solid #b7eb8f;color:#389e0d;font-size:15px}
        
        .warning-box{background:#fff2f0;border:1px solid #ffccc7;padding:16px 20px;border-radius:8px;margin-bottom:20px}
        .warning-box h3{color:#cf1322;margin:0 0 12px 0}
        .warning-item{display:inline-block;background:#fff;padding:6px 12px;margin:4px;border-radius:4px;border:1px solid #ffccc7;color:#cf1322;font-size:14px}
        
        .zero-box{background:#fff1f0;border:1px solid #ffa39e;padding:16px 20px;border-radius:8px;margin-bottom:24px}
        .zero-box h3{color:#a8071a;margin:0 0 12px 0}
        .zero-item{display:inline-block;background:#fff;padding:6px 12px;margin:4px;border-radius:4px;border:1px solid #ffa39e;color:#a8071a;font-size:14px;font-weight:500}
        .chat-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    background: #ff4d4f;
    border-radius: 50%;
    margin-left: 5px;
    vertical-align: middle;
    box-shadow: 0 0 0 2px rgba(255, 77, 79, 0.2);
}
    </style>
</head>
<body>
<div class="header">
    <div>API 卡密管理系统</div>
    <div>
        <a href="index.php">首页</a>
        <a href="cards.php">卡密管理</a>
        <a href="apis.php">API管理</a>
        <a href="logs.php">兑换日志</a>
        <a href="chat.php">
             客服聊天
            <?php if ($unreadChat > 0): ?>
            <span class="chat-dot"></span>
            <?php endif; ?>
        </a>
        <a href="settings.php">系统设置</a>
        <a href="change_password.php">修改密码</a>
        <a href="bind_google.php">谷歌验证器</a>
        <a href="logout.php">退出</a>
    </div>
</div>
<div class="container">

    <!-- 今日数据 -->
    <div class="today-box">
        <h3>📅 今日数据（<?= $today ?>）</h3>
        <span class="today-item">今日卡密兑换：<strong><?= $todayCardRedeem ?></strong> 次</span>
        <span class="today-item">今日API出库：<strong><?= $todayApiOut ?></strong> 条</span>
        <span class="today-item">今日总查看：<strong><?= $todayViews ?></strong> 次</span>
        <span class="today-item">今日补卡：<strong><?= $todayBuKa ?></strong> 条</span>
    </div>

    <!-- 总体统计 -->
    <div class="stats">
        <div class="stat-card">
            <div class="num"><?= $stats['card_unused'] ?></div>
            <div>未使用卡密</div>
        </div>
        <div class="stat-card">
            <div class="num"><?= $stats['card_used'] ?></div>
            <div>已使用卡密</div>
        </div>
        <div class="stat-card">
            <div class="num"><?= $stats['card_disabled'] ?></div>
            <div>已禁用卡密</div>
        </div>
        <div class="stat-card">
            <div class="num"><?= $stats['api_unused'] ?></div>
            <div>可用 API</div>
        </div>
        <div class="stat-card">
            <div class="num"><?= $stats['api_used'] ?></div>
            <div>已发放 API</div>
        </div>
    </div>

    <!-- 已缺货（库存 = 0） -->
    <?php if ($zeroStock): ?>
    <div class="zero-box">
        <h3>🚨 已缺货（库存为 0）</h3>
        <?php foreach ($zeroStock as $item): ?>
            <span class="zero-item">
                <?= htmlspecialchars($item['country']) ?> <?= htmlspecialchars($item['year']) ?> ：缺货
            </span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- 库存预警（1 ~ 阈值） -->
    <?php if ($lowStock): ?>
    <div class="warning-box">
        <h3>⚠ 库存预警（可用数量 ≤ <?= $threshold ?>）</h3>
        <?php foreach ($lowStock as $item): ?>
            <span class="warning-item">
                <?= htmlspecialchars($item['country']) ?> <?= htmlspecialchars($item['year']) ?> ：剩余 <?= $item['cnt'] ?> 条
            </span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="menu">
        <a href="cards.php">卡密管理</a>
        <a href="apis.php">API 管理</a>
        <a href="logs.php">查看日志</a>
        <a href="settings.php">修改设置</a>
        <a href="change_password.php">修改密码</a>
    </div>
</div>
</body>
</html>