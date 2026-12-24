<?php
require_once __DIR__ . '/../common.php';
requireAdmin();
// 未读客服消息数量
$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();
$message = '';
$pageSize = 50;
$generatedKeys = [];

$countryOptions = getCountryOptions($pdo);
$yearOptions = getYearOptions($pdo);

if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
}

if (!empty($_SESSION['last_generated_cards'])) {
    $generatedKeys = $_SESSION['last_generated_cards'];
    unset($_SESSION['last_generated_cards']);
}

// 导出
if (isset($_GET['export'])) {
    $type = $_GET['export'];
    $where = "1=1";
    if ($type === 'unused') $where = "status = 0";
    if ($type === 'used')   $where = "status = 1";
    if ($type === 'disabled') $where = "status = 2";

    $stmt = $pdo->query("SELECT card_key, country, year, remark, status, view_count, created_at, used_time FROM cards WHERE $where ORDER BY id DESC");
    $rows = $stmt->fetchAll();

    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="cards_' . $type . '_' . date('Ymd_His') . '.txt"');
    echo "卡密\t国家\t年份\t备注\t状态\t查看次数\t生成时间\t兑换时间\n";
    foreach ($rows as $r) {
        $statusText = $r['status'] == 1 ? '已使用' : ($r['status'] == 2 ? '已禁用' : '未使用');
        echo $r['card_key'] . "\t" . $r['country'] . "\t" . $r['year'] . "\t" . ($r['remark'] ?? '') . "\t" .
             $statusText . "\t" . $r['view_count'] . "\t" . $r['created_at'] . "\t" . ($r['used_time'] ?? '') . "\n";
    }
    exit;
}

// 单个禁用
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disable') {
    checkCsrf();
    $pdo->prepare("UPDATE cards SET status = 2 WHERE id = ? AND status IN (0, 1)")->execute([(int)$_POST['id']]);
    header("Location: cards.php?msg=" . urlencode('卡密已禁用') . "&page=" . (int)($_POST['page'] ?? 1));
    exit;
}

// 单个启用：只允许从未兑换过的卡密
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'enable') {
    checkCsrf();
    $pdo->prepare("UPDATE cards SET status = 0 WHERE id = ? AND status = 2 AND used_api_id IS NULL")->execute([(int)$_POST['id']]);
    header("Location: cards.php?msg=" . urlencode('卡密已启用') . "&page=" . (int)($_POST['page'] ?? 1));
    exit;
}

// 删除
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    checkCsrf();
    $pdo->prepare("DELETE FROM cards WHERE id = ? AND status = 0")->execute([(int)$_POST['id']]);
    header("Location: cards.php?msg=" . urlencode('删除成功') . "&page=" . (int)($_POST['page'] ?? 1));
    exit;
}

// 批量生成
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate') {
    checkCsrf();
    $country = trim($_POST['country']);
    $year = trim($_POST['year']);
    $remark = trim($_POST['remark'] ?? '');
    $count = max(1, min(500, (int)$_POST['count']));

    if ($country === '' || $year === '' || !in_array($country, $countryOptions, true) || !in_array($year, $yearOptions, true)) {
        header("Location: cards.php?msg=" . urlencode('请选择有效的国家和年份'));
        exit;
    }

    $keys = [];
    $stmt = $pdo->prepare("INSERT INTO cards (card_key, country, year, remark) VALUES (?, ?, ?, ?)");
    for ($i = 0; $i < $count; $i++) {
        do {
            $key = generateCardKey();
            $check = $pdo->prepare("SELECT id FROM cards WHERE card_key = ?");
            $check->execute([$key]);
        } while ($check->fetch());
        $stmt->execute([$key, $country, $year, $remark]);
        $keys[] = $key;
    }

    $_SESSION['last_generated_cards'] = $keys;
    header("Location: cards.php?msg=" . urlencode("成功生成 {$count} 个卡密"));
    exit;
}

// 修改备注
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_remark') {
    checkCsrf();
    $pdo->prepare("UPDATE cards SET remark = ? WHERE id = ?")->execute([trim($_POST['remark']), (int)$_POST['id']]);
    header("Location: cards.php?msg=" . urlencode('备注已更新') . "&page=" . ($_POST['page'] ?? 1));
    exit;
}

// 批量禁用
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'batch_disable') {
    checkCsrf();
    $where = "status = 0";
    $params = [];
    if (!empty($_POST['country'])) { $where .= " AND country = ?"; $params[] = trim($_POST['country']); }
    if (!empty($_POST['year'])) { $where .= " AND year = ?"; $params[] = trim($_POST['year']); }
    if (!empty($_POST['remark'])) { $where .= " AND remark LIKE ?"; $params[] = '%' . trim($_POST['remark']) . '%'; }
    
    $stmt = $pdo->prepare("UPDATE cards SET status = 2 WHERE $where");
    $stmt->execute($params);
    header("Location: cards.php?msg=" . urlencode("成功批量禁用 " . $stmt->rowCount() . " 个卡密"));
    exit;
}

// 批量启用
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'batch_enable') {
    checkCsrf();
    $where = "status = 2 AND used_api_id IS NULL";
    $params = [];
    if (!empty($_POST['country'])) { $where .= " AND country = ?"; $params[] = trim($_POST['country']); }
    if (!empty($_POST['year'])) { $where .= " AND year = ?"; $params[] = trim($_POST['year']); }
    if (!empty($_POST['remark'])) { $where .= " AND remark LIKE ?"; $params[] = '%' . trim($_POST['remark']) . '%'; }
    
    $stmt = $pdo->prepare("UPDATE cards SET status = 0 WHERE $where");
    $stmt->execute($params);
    header("Location: cards.php?msg=" . urlencode("成功批量启用 " . $stmt->rowCount() . " 个卡密"));
    exit;
}

// 查询条件
$where = "1=1";
$params = [];
if (!empty($_GET['card_key'])) { $where .= " AND card_key LIKE ?"; $params[] = '%' . trim($_GET['card_key']) . '%'; }
if (!empty($_GET['country'])) { $where .= " AND country = ?"; $params[] = $_GET['country']; }
if (!empty($_GET['year'])) { $where .= " AND year = ?"; $params[] = $_GET['year']; }
if (isset($_GET['status']) && $_GET['status'] !== '') { $where .= " AND status = ?"; $params[] = (int)$_GET['status']; }
if (!empty($_GET['remark'])) { $where .= " AND remark LIKE ?"; $params[] = '%' . trim($_GET['remark']) . '%'; }

// 分页
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM cards WHERE $where");
$countStmt->execute($params);
$total = $countStmt->fetchColumn();
$totalPages = max(1, ceil($total / $pageSize));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;

$stmt = $pdo->prepare("SELECT * FROM cards WHERE $where ORDER BY id DESC LIMIT $pageSize OFFSET $offset");
$stmt->execute($params);
$cards = $stmt->fetchAll();

$queryParams = $_GET;
unset($queryParams['page'], $queryParams['msg']);
$queryString = http_build_query($queryParams);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>卡密管理</title>
    <style>
        body{font-family:sans-serif;margin:0;background:#f5f5f5}
        .header{background:#001529;color:#fff;padding:16px 24px;display:flex;justify-content:space-between}
        .header a{color:#fff;text-decoration:none;margin-left:16px}
        .container{max-width:1400px;margin:20px auto;padding:0 16px}
        .section{background:#fff;padding:20px;border-radius:8px;margin-bottom:20px}
        table{width:100%;border-collapse:collapse;font-size:13px}
        th,td{padding:8px 10px;border-bottom:1px solid #eee;text-align:left}
        th{background:#fafafa}
        input,select{padding:7px;border:1px solid #d9d9d9;border-radius:4px}
        button,.btn{padding:7px 12px;background:#1890ff;color:#fff;border:none;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;font-size:12px}
        .btn-danger{background:#ff4d4f}
        .btn-export{background:#52c41a}
        .btn-warning{background:#fa8c16}
        .btn-success{background:#52c41a}
        .msg{padding:10px;background:#f6ffed;color:#389e0d;margin-bottom:12px;border-radius:4px}
        .pagination{margin-top:16px;text-align:center}
        .pagination a,.pagination span{display:inline-block;padding:6px 12px;margin:0 3px;border:1px solid #d9d9d9;border-radius:4px;text-decoration:none;color:#333}
        .pagination .current{background:#1890ff;color:#fff;border-color:#1890ff}

        .modal{display:none;position:fixed;z-index:1000;left:0;top:0;width:100%;height:100%;background:rgba(0,0,0,0.5)}
        .modal-content{background:#fff;margin:5% auto;padding:24px;border-radius:10px;width:90%;max-width:600px;position:relative;max-height:80vh;overflow:auto}
        .modal-close{position:absolute;right:16px;top:12px;font-size:24px;cursor:pointer;color:#999}
        #generatedKeys{width:100%;height:280px;padding:12px;border:1px solid #d9d9d9;border-radius:6px;font-family:Consolas,Monaco,monospace;font-size:14px;line-height:1.6;resize:vertical}
        .modal-actions{margin-top:16px;text-align:center}
        .modal-actions button{margin:0 8px;padding:10px 24px;font-size:14px}
    </style>
</head>
<body>
<?php adminHeader('卡密管理'); ?>
<div class="container">
    <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <div class="section">
        <h3>批量生成卡密</h3>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="generate">
            <select name="country" required style="width:120px">
                <option value="">请选择国家</option>
                <?php foreach ($countryOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="year" required style="width:100px">
                <option value="">请选择年份</option>
                <?php foreach ($yearOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="remark" placeholder="备注" style="width:180px">
            <input type="number" name="count" value="10" min="1" max="500" style="width:70px">
            <button type="submit">生成</button>
            <?php if (empty($countryOptions) || empty($yearOptions)): ?>
                <div style="color:#ff4d4f;font-size:12px;margin-top:6px">请先在「系统设置」中配置国家选项和年份选项</div>
            <?php endif; ?>
        </form>
    </div>

    <div class="section">
        <h3>按条件批量禁用 / 启用卡密</h3>
        <form method="post" style="display:inline-block;margin-right:20px;" onsubmit="return confirm('确定批量禁用符合条件的未使用卡密吗？')">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="batch_disable">
            <select name="country" style="width:120px">
                <option value="">全部国家</option>
                <?php foreach ($countryOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="year" style="width:100px">
                <option value="">全部年份</option>
                <?php foreach ($yearOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="remark" placeholder="备注关键词" style="width:130px">
            <button type="submit" class="btn-warning">批量禁用</button>
        </form>

        <form method="post" style="display:inline-block;" onsubmit="return confirm('只启用从未兑换过的已禁用卡密。已兑换后封禁的不会恢复。确定继续？')">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="batch_enable">
            <select name="country" style="width:120px">
                <option value="">全部国家</option>
                <?php foreach ($countryOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="year" style="width:100px">
                <option value="">全部年份</option>
                <?php foreach ($yearOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="remark" placeholder="备注关键词" style="width:130px">
            <button type="submit" class="btn-success">批量启用</button>
        </form>
    </div>

    <div class="section">
        <form method="get" style="display:inline-block;margin-right:12px">
            <input type="text" name="card_key" placeholder="卡密关键词" value="<?= htmlspecialchars($_GET['card_key'] ?? '') ?>" style="width:140px">
            <select name="country" style="width:120px">
                <option value="">全部国家</option>
                <?php foreach ($countryOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>" <?= (isset($_GET['country']) && $_GET['country'] === $opt) ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="year" style="width:100px">
                <option value="">全部年份</option>
                <?php foreach ($yearOptions as $opt): ?>
                    <option value="<?= htmlspecialchars($opt) ?>" <?= (isset($_GET['year']) && $_GET['year'] === $opt) ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="remark" placeholder="备注关键词" value="<?= htmlspecialchars($_GET['remark'] ?? '') ?>" style="width:120px">
            <select name="status">
                <option value="">全部状态</option>
                <option value="0" <?= (isset($_GET['status']) && $_GET['status']==='0')?'selected':'' ?>>未使用</option>
                <option value="1" <?= (isset($_GET['status']) && $_GET['status']==='1')?'selected':'' ?>>已使用</option>
                <option value="2" <?= (isset($_GET['status']) && $_GET['status']==='2')?'selected':'' ?>>已禁用</option>
            </select>
            <button type="submit">查询</button>
        </form>
        <a class="btn btn-export" href="?export=unused">导出未使用</a>
        <a class="btn btn-export" href="?export=used">导出已使用</a>
        <a class="btn btn-export" href="?export=disabled">导出已禁用</a>
        <a class="btn btn-export" href="?export=all">导出全部</a>
    </div>

    <div class="section">
        <div style="margin-bottom:10px;color:#666">共 <?= $total ?> 条，第 <?= $page ?> / <?= $totalPages ?> 页</div>
        <table>
            <thead>
                <tr>
                    <th>ID</th><th>卡密</th><th>国家</th><th>年份</th><th>备注</th>
                    <th>状态</th><th>查看次数</th><th>生成时间</th><th>兑换时间</th><th>操作</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($cards as $c): ?>
                <tr>
                    <td><?= $c['id'] ?></td>
                    <td><?= htmlspecialchars($c['card_key']) ?></td>
                    <td><?= htmlspecialchars($c['country']) ?></td>
                    <td><?= htmlspecialchars($c['year']) ?></td>
                    <td>
                        <form method="post" style="display:inline">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="edit_remark">
                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                            <input type="hidden" name="page" value="<?= $page ?>">
                            <input type="text" name="remark" value="<?= htmlspecialchars($c['remark'] ?? '') ?>" style="width:110px">
                            <button type="submit">改</button>
                        </form>
                    </td>
                    <td>
                        <?php
                        if ($c['status'] == 1) echo '已使用';
                        elseif ($c['status'] == 2) echo '<span style="color:#ff4d4f">已禁用</span>';
                        else echo '未使用';
                        ?>
                    </td>
                    <td><?= $c['view_count'] ?></td>
                    <td><?= $c['created_at'] ?></td>
                    <td><?= $c['used_time'] ?: '-' ?></td>
                    <td>
                        <?php if ($c['status'] == 0 || $c['status'] == 1): ?>
                            <form method="post" style="display:inline" onsubmit="return confirm('确定禁用此卡密？禁用后不可再兑换/查看。')">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="disable">
                                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                <input type="hidden" name="page" value="<?= $page ?>">
                                <button type="submit" class="btn btn-warning">禁用</button>
                            </form>
                            <?php if ($c['status'] == 0): ?>
                            <form method="post" style="display:inline" onsubmit="return confirm('确定删除？')">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                <input type="hidden" name="page" value="<?= $page ?>">
                                <button type="submit" class="btn btn-danger">删除</button>
                            </form>
                            <?php endif; ?>
                        <?php elseif ($c['status'] == 2 && empty($c['used_api_id'])): ?>
                            <form method="post" style="display:inline" onsubmit="return confirm('确定启用这个未使用卡密吗？')">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="enable">
                                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                <input type="hidden" name="page" value="<?= $page ?>">
                                <button type="submit" class="btn btn-success">启用</button>
                            </form>
                        <?php elseif ($c['status'] == 2): ?>
                            <span style="color:#999">已封禁（已兑换过）</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <div class="pagination">
            <?php if ($page > 1): ?>
                <a href="?<?= $queryString ?>&page=1">首页</a>
                <a href="?<?= $queryString ?>&page=<?= $page-1 ?>">上一页</a>
            <?php endif; ?>
            <?php for ($i = max(1, $page-3); $i <= min($totalPages, $page+3); $i++): ?>
                <?= $i == $page ? "<span class='current'>$i</span>" : "<a href='?$queryString&page=$i'>$i</a>" ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a href="?<?= $queryString ?>&page=<?= $page+1 ?>">下一页</a>
                <a href="?<?= $queryString ?>&page=<?= $totalPages ?>">末页</a>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- 生成成功弹窗 -->
<div id="keysModal" class="modal">
    <div class="modal-content">
        <span class="modal-close" onclick="closeKeysModal()">&times;</span>
        <h3>生成成功（共 <?= count($generatedKeys) ?> 个）</h3>
        <p style="color:#666;margin:8px 0 12px;">以下是本次生成的卡密，可直接复制使用：</p>
        <textarea id="generatedKeys" readonly><?= htmlspecialchars(implode("\n", $generatedKeys)) ?></textarea>
        <div class="modal-actions">
            <button type="button" class="btn btn-export" onclick="copyGeneratedKeys()">一键复制全部</button>
            <button type="button" class="btn" style="background:#999" onclick="closeKeysModal()">关闭</button>
        </div>
    </div>
</div>

<script>
<?php if (!empty($generatedKeys)): ?>
window.onload = function() {
    document.getElementById('keysModal').style.display = 'block';
};
<?php endif; ?>

function closeKeysModal() {
    document.getElementById('keysModal').style.display = 'none';
}

function copyGeneratedKeys() {
    const text = document.getElementById('generatedKeys').value;
    if (navigator.clipboard) {
        navigator.clipboard.writeText(text).then(() => alert('复制成功！'));
    } else {
        const i = document.createElement('textarea');
        i.value = text;
        document.body.appendChild(i);
        i.select();
        document.execCommand('copy');
        document.body.removeChild(i);
        alert('复制成功！');
    }
}
</script>
</body>
</html>
