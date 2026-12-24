<?php
require_once __DIR__ . '/../common.php';
requireAdmin();
// 未读客服消息数量
$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();
$message = '';
$pageSize = 50;

$countryOptions = getCountryOptions($pdo);
$yearOptions = getYearOptions($pdo);

if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
}

// 导出
if (isset($_GET['export'])) {
    $type = $_GET['export'];
    $where = "1=1";
    if ($type === 'unused') $where = "status = 0";
    if ($type === 'used')   $where = "status = 1";

    $stmt = $pdo->query("SELECT country, year, api_link, remark, status, inbound_time, used_time FROM apis WHERE $where ORDER BY id DESC");
    $rows = $stmt->fetchAll();

    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="apis_' . $type . '_' . date('Ymd_His') . '.txt"');
    echo "国家\t年份\tAPI内容\t备注\t状态\t入库时间\t出库时间\n";
    foreach ($rows as $r) {
        echo $r['country'] . "\t" . $r['year'] . "\t" . $r['api_link'] . "\t" . ($r['remark'] ?? '') . "\t" .
             ($r['status'] ? '已使用' : '未使用') . "\t" . $r['inbound_time'] . "\t" . ($r['used_time'] ?? '') . "\n";
    }
    exit;
}

// 删除
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    checkCsrf();
    $pdo->prepare("DELETE FROM apis WHERE id = ? AND status = 0")->execute([(int)$_POST['id']]);
    header("Location: apis.php?msg=" . urlencode('删除成功') . "&page=" . (int)($_POST['page'] ?? 1));
    exit;
}

// 批量导入（防重复提交）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    checkCsrf();
    $country = trim($_POST['country']);
    $year = trim($_POST['year']);
    $remark = trim($_POST['remark'] ?? '');
    $links = array_filter(array_map('trim', explode("\n", $_POST['api_links'])));

    if ($country === '' || $year === '' || !in_array($country, $countryOptions, true) || !in_array($year, $yearOptions, true)) {
        header("Location: apis.php?msg=" . urlencode('请选择有效的国家和年份'));
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO apis (country, year, api_link, remark, inbound_time) VALUES (?, ?, ?, ?, NOW())");
    $count = 0;
    foreach ($links as $link) {
        if ($link) {
            $stmt->execute([$country, $year, $link, $remark]);
            $count++;
        }
    }
    header("Location: apis.php?msg=" . urlencode("成功导入 {$count} 条 API"));
    exit;
}

// 修改备注
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_remark') {
    checkCsrf();
    $pdo->prepare("UPDATE apis SET remark = ? WHERE id = ?")->execute([trim($_POST['remark']), (int)$_POST['id']]);
    header("Location: apis.php?msg=" . urlencode('备注已更新') . "&page=" . ($_POST['page'] ?? 1));
    exit;
}

// 修改年份
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_year') {
    checkCsrf();
    $year = trim($_POST['year']);
    if ($year !== '') {
        // 允许当前值或配置中的值
        $pdo->prepare("UPDATE apis SET year = ? WHERE id = ?")->execute([$year, (int)$_POST['id']]);
        header("Location: apis.php?msg=" . urlencode('年份已更新') . "&page=" . ($_POST['page'] ?? 1));
        exit;
    } else {
        header("Location: apis.php?msg=" . urlencode('年份不能为空') . "&page=" . ($_POST['page'] ?? 1));
        exit;
    }
}

// 修改 API 内容
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_api') {
    checkCsrf();
    $api_link = trim($_POST['api_link']);
    if ($api_link !== '') {
        $pdo->prepare("UPDATE apis SET api_link = ? WHERE id = ?")->execute([$api_link, (int)$_POST['id']]);
        header("Location: apis.php?msg=" . urlencode('API内容已更新') . "&page=" . ($_POST['page'] ?? 1));
        exit;
    }
}

// 查询条件
$where = "1=1";
$params = [];
if (!empty($_GET['country'])) { $where .= " AND country = ?"; $params[] = $_GET['country']; }
if (!empty($_GET['year'])) { $where .= " AND year = ?"; $params[] = $_GET['year']; }
if (isset($_GET['status']) && $_GET['status'] !== '') { $where .= " AND status = ?"; $params[] = (int)$_GET['status']; }
if (!empty($_GET['api_link'])) { $where .= " AND api_link LIKE ?"; $params[] = '%' . trim($_GET['api_link']) . '%'; }

// 分页
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM apis WHERE $where");
$countStmt->execute($params);
$total = $countStmt->fetchColumn();
$totalPages = max(1, ceil($total / $pageSize));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;

// 最新导入的排在前面
$stmt = $pdo->prepare("SELECT * FROM apis WHERE $where ORDER BY id DESC LIMIT $pageSize OFFSET $offset");
$stmt->execute($params);
$apis = $stmt->fetchAll();

$queryParams = $_GET;
unset($queryParams['page'], $queryParams['msg']);
$queryString = http_build_query($queryParams);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>API 管理</title>
    <style>
        body{font-family:sans-serif;margin:0;background:#f5f5f5}
        .header{background:#001529;color:#fff;padding:16px 24px;display:flex;justify-content:space-between}
        .header a{color:#fff;text-decoration:none;margin-left:16px}
        .container{max-width:1400px;margin:20px auto;padding:0 16px}
        .section{background:#fff;padding:20px;border-radius:8px;margin-bottom:20px}
        table{width:100%;border-collapse:collapse;font-size:13px}
        th,td{padding:8px 10px;border-bottom:1px solid #eee;text-align:left}
        th{background:#fafafa}
        input,select,textarea{padding:7px;border:1px solid #d9d9d9;border-radius:4px}
        button,.btn{padding:6px 12px;background:#1890ff;color:#fff;border:none;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;font-size:12px}
        .btn-danger{background:#ff4d4f}
        .btn-export{background:#52c41a}
        .btn-view{background:#722ed1}
        .msg{padding:10px;background:#f6ffed;color:#389e0d;margin-bottom:12px;border-radius:4px}
        .pagination{margin-top:16px;text-align:center}
        .pagination a,.pagination span{display:inline-block;padding:6px 12px;margin:0 3px;border:1px solid #d9d9d9;border-radius:4px;text-decoration:none;color:#333}
        .pagination .current{background:#1890ff;color:#fff;border-color:#1890ff}
        .modal{display:none;position:fixed;z-index:1000;left:0;top:0;width:100%;height:100%;background:rgba(0,0,0,0.5)}
        .modal-content{background:#fff;margin:8% auto;padding:24px;border-radius:8px;width:90%;max-width:700px;position:relative}
        .modal-close{position:absolute;right:16px;top:12px;font-size:24px;cursor:pointer;color:#999}
        .full-api{width:100%;height:120px;padding:10px;border:1px solid #d9d9d9;border-radius:4px;font-family:monospace;font-size:13px;resize:vertical}
        .modal-actions{margin-top:12px}
    </style>
</head>
<body>
<?php adminHeader('API 管理'); ?>
<div class="container">
    <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <div class="section">
        <h3>批量导入 API（按入库时间 FIFO）</h3>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="import">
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
            <input type="text" name="remark" placeholder="备注" style="width:180px"><br><br>
            <textarea name="api_links" rows="6" style="width:100%" placeholder="每行一个 API 链接"></textarea><br>
            <button type="submit">导入</button>
            <?php if (empty($countryOptions) || empty($yearOptions)): ?>
                <div style="color:#ff4d4f;font-size:12px;margin-top:6px">请先在「系统设置」中配置国家选项和年份选项</div>
            <?php endif; ?>
        </form>
    </div>

    <div class="section">
        <form method="get" style="display:inline-block;margin-right:12px">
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
            <input type="text" name="api_link" placeholder="API内容关键词" value="<?= htmlspecialchars($_GET['api_link'] ?? '') ?>" style="width:160px">
            <select name="status">
                <option value="">全部状态</option>
                <option value="0" <?= (isset($_GET['status']) && $_GET['status']==='0')?'selected':'' ?>>未使用</option>
                <option value="1" <?= (isset($_GET['status']) && $_GET['status']==='1')?'selected':'' ?>>已使用</option>
            </select>
            <button type="submit">查询</button>
        </form>
        <a class="btn btn-export" href="?export=unused">导出未使用</a>
        <a class="btn btn-export" href="?export=used">导出已使用</a>
        <a class="btn btn-export" href="?export=all">导出全部</a>
    </div>

    <div class="section">
        <div style="margin-bottom:10px;color:#666">共 <?= $total ?> 条，第 <?= $page ?> / <?= $totalPages ?> 页</div>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>国家</th>
                    <th>年份</th>
                    <th>API内容（已隐藏）</th>
                    <th>备注</th>
                    <th>状态</th>
                    <th>入库时间</th>
                    <th>出库时间</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($apis as $a): ?>
                <tr>
                    <td><?= $a['id'] ?></td>
                    <td><?= htmlspecialchars($a['country']) ?></td>
                    <td>
                        <form method="post" style="display:inline">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="edit_year">
                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                            <input type="hidden" name="page" value="<?= $page ?>">
                            <select name="year" style="width:90px">
                                <?php 
                                $currentYear = $a['year'];
                                $yearsToShow = $yearOptions;
                                if ($currentYear && !in_array($currentYear, $yearsToShow, true)) {
                                    $yearsToShow[] = $currentYear;
                                }
                                foreach ($yearsToShow as $opt): ?>
                                    <option value="<?= htmlspecialchars($opt) ?>" <?= $currentYear === $opt ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit">改</button>
                        </form>
                    </td>
                    <td>
                        <span style="color:#999"><?= htmlspecialchars(mb_substr($a['api_link'], 0, 18)) ?>...</span>
                        <button type="button" class="btn btn-view" data-id="<?= (int)$a['id'] ?>" data-api="<?= htmlspecialchars($a['api_link'], ENT_QUOTES) ?>" onclick="showApi(this.dataset.id, this.dataset.api)">查看/复制</button>
                    </td>
                    <td>
                        <form method="post" style="display:inline">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="action" value="edit_remark">
                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                            <input type="hidden" name="page" value="<?= $page ?>">
                            <input type="text" name="remark" value="<?= htmlspecialchars($a['remark'] ?? '') ?>" style="width:100px">
                            <button type="submit">改</button>
                        </form>
                    </td>
                    <td><?= $a['status'] ? '已使用' : '未使用' ?></td>
                    <td><?= $a['inbound_time'] ?></td>
                    <td><?= $a['used_time'] ?: '-' ?></td>
                    <td>
                        <?php if (!$a['status']): ?>
                            <form method="post" style="display:inline" onsubmit="return confirm('确定删除？')">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                <input type="hidden" name="page" value="<?= $page ?>">
                                <button type="submit" class="btn btn-danger">删除</button>
                            </form>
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

<!-- 查看/编辑弹窗 -->
<div id="apiModal" class="modal">
    <div class="modal-content">
        <span class="modal-close" onclick="closeModal()">&times;</span>
        <h3>API 完整内容</h3>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="edit_api">
            <input type="hidden" name="id" id="edit_id">
            <input type="hidden" name="page" value="<?= $page ?>">
            <textarea name="api_link" id="fullApiContent" class="full-api"></textarea>
            <div class="modal-actions">
                <button type="button" class="btn btn-export" onclick="copyFullApi()">一键复制</button>
                <button type="submit" class="btn">保存修改</button>
                <button type="button" class="btn" style="background:#999" onclick="closeModal()">关闭</button>
            </div>
        </form>
    </div>
</div>

<script>
function showApi(id, content) {
    document.getElementById('edit_id').value = id;
    document.getElementById('fullApiContent').value = content;
    document.getElementById('apiModal').style.display = 'block';
}
function closeModal() {
    document.getElementById('apiModal').style.display = 'none';
}
function copyFullApi() {
    const text = document.getElementById('fullApiContent').value;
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
window.onclick = function(e) {
    if (e.target == document.getElementById('apiModal')) closeModal();
}
</script>
</body>
</html>
