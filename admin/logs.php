<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();

// 搜索与分页
$search = trim($_GET['search'] ?? '');
$page = max(1, intval($_GET['page'] ?? 1));
$pageSize = 50;
$offset = ($page - 1) * $pageSize;

$where = "1=1";
$params = [];

if ($search !== '') {
    $where .= " AND (
        l.card_key LIKE ? OR 
        l.ip LIKE ? OR 
        l.message LIKE ? OR 
        c.remark LIKE ? OR 
        c.country LIKE ? OR 
        c.year LIKE ? OR
        a.remark LIKE ? OR
        a.api_link LIKE ?
    )";
    $like = '%' . $search . '%';
    $params = array_merge($params, [$like, $like, $like, $like, $like, $like, $like, $like]);
}

// 总记录数
$countSql = "SELECT COUNT(*) 
             FROM logs l 
             LEFT JOIN cards c ON l.card_key = c.card_key 
             LEFT JOIN apis a ON c.used_api_id = a.id
             WHERE $where";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$total = $countStmt->fetchColumn();
$totalPages = max(1, ceil($total / $pageSize));

// 查询数据（关联卡密表 + API表）
$sql = "SELECT 
            l.*,
            c.country,
            c.year,
            c.remark AS card_remark,
            c.status AS card_status,
            c.used_api_id,
            a.api_link,
            a.remark AS api_remark,
            a.inbound_time AS api_inbound_time,
            a.used_time AS api_used_time
        FROM logs l
        LEFT JOIN cards c ON l.card_key = c.card_key
        LEFT JOIN apis a ON c.used_api_id = a.id
        WHERE $where
        ORDER BY l.id DESC
        LIMIT $offset, $pageSize";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>兑换日志</title>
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
        .container { max-width: 1800px; margin: 20px auto; padding: 0 16px; }
        .card {
            background: #fff; border-radius: 8px; padding: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.08); margin-bottom: 20px;
        }
        h2 { margin-bottom: 16px; font-size: 18px; }
        .search-box { margin-bottom: 16px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .search-box input {
            padding: 8px 12px; border: 1px solid #d9d9d9; border-radius: 6px;
            width: 320px; font-size: 14px;
        }
        .search-box button {
            padding: 8px 18px; background: #1890ff; color: #fff; border: none;
            border-radius: 6px; cursor: pointer; font-size: 14px;
        }
        .search-box a { color: #666; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 10px 8px; border-bottom: 1px solid #f0f0f0; text-align: left; vertical-align: top; }
        th { background: #fafafa; font-weight: 500; white-space: nowrap; }
        tr:hover { background: #f9f9f9; }
        .result-success { color: #52c41a; font-weight: 500; }
        .result-fail { color: #ff4d4f; }
        .pagination { margin-top: 16px; text-align: center; }
        .pagination a, .pagination span {
            display: inline-block; padding: 6px 12px; margin: 0 3px;
            border: 1px solid #d9d9d9; border-radius: 4px; text-decoration: none; color: #333; font-size: 13px;
        }
        .pagination a:hover { background: #e6f7ff; border-color: #1890ff; }
        .pagination .current { background: #1890ff; color: #fff; border-color: #1890ff; }
        .empty { text-align: center; color: #999; padding: 40px 0; }
        .remark { color: #666; max-width: 160px; word-break: break-all; }
        .card-key { font-family: monospace; font-size: 12px; }
        .api-link {
            max-width: 180px;
            word-break: break-all;
            font-size: 12px;
            color: #1890ff;
            cursor: pointer;
        }
        .api-link:hover { text-decoration: underline; }
    </style>
</head>
<body>
<div class="header">
    <div>兑换日志</div>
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
        <h2>兑换日志（共 <?= $total ?> 条）</h2>

        <form class="search-box" method="get">
            <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" 
                   placeholder="搜索卡密 / 备注 / 国家 / 年份 / API / IP / 消息">
            <button type="submit">搜索</button>
            <?php if ($search !== ''): ?>
                <a href="logs.php">清除搜索</a>
            <?php endif; ?>
        </form>

        <?php if (empty($logs)): ?>
            <div class="empty">暂无日志记录</div>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>卡密</th>
                            <th>国家</th>
                            <th>年份</th>
                            <th>卡密备注</th>
                            <th>API备注</th>
                            <th>API链接</th>
                            <th>API入库时间</th>
                            <th>API出库时间</th>
                            <th>结果</th>
                            <th>消息</th>
                            <th>IP</th>
                            <th>时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td><?= $log['id'] ?></td>
                                <td class="card-key"><?= htmlspecialchars($log['card_key'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($log['country'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($log['year'] ?? '-') ?></td>
                                <td class="remark"><?= htmlspecialchars($log['card_remark'] ?? '-') ?></td>
                                <td class="remark"><?= htmlspecialchars($log['api_remark'] ?? '-') ?></td>
                                <td>
                                    <?php if (!empty($log['api_link'])): ?>
                                        <div class="api-link" title="<?= htmlspecialchars($log['api_link'], ENT_QUOTES) ?>"
                                             data-api="<?= htmlspecialchars($log['api_link'], ENT_QUOTES) ?>"
                                             onclick="copyText(this.dataset.api)">
                                            <?= htmlspecialchars(mb_substr($log['api_link'], 0, 30)) ?><?= mb_strlen($log['api_link']) > 30 ? '...' : '' ?>
                                        </div>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?= $log['api_inbound_time'] ?? '-' ?></td>
                                <td><?= $log['api_used_time'] ?? '-' ?></td>
                                <td class="<?= strpos($log['result'], 'success') !== false ? 'result-success' : 'result-fail' ?>">
                                    <?= htmlspecialchars($log['result']) ?>
                                </td>
                                <td><?= htmlspecialchars($log['message'] ?? '') ?></td>
                                <td><?= htmlspecialchars($log['ip']) ?></td>
                                <td><?= $log['created_at'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?page=<?= $page-1 ?>&search=<?= urlencode($search) ?>">上一页</a>
                    <?php endif; ?>

                    <?php
                    $start = max(1, $page - 3);
                    $end = min($totalPages, $page + 3);
                    for ($i = $start; $i <= $end; $i++):
                    ?>
                        <?php if ($i == $page): ?>
                            <span class="current"><?= $i ?></span>
                        <?php else: ?>
                            <a href="?page=<?= $i ?>&search=<?= urlencode($search) ?>"><?= $i ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="?page=<?= $page+1 ?>&search=<?= urlencode($search) ?>">下一页</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
function copyText(text) {
    navigator.clipboard.writeText(text).then(() => {
        alert('API链接已复制');
    }).catch(() => {
        // 兼容旧浏览器
        const input = document.createElement('input');
        input.value = text;
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        document.body.removeChild(input);
        alert('API链接已复制');
    });
}
</script>
</body>
</html>