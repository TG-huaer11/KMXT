<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();
$message = '';
$error = '';

if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'batch_delete') {
    checkCsrf();
    $names = $_POST['names'] ?? [];
    if (!is_array($names) || !$names) {
        header('Location: folders.php?msg=' . urlencode('请先选择文件夹'));
        exit;
    }
    $ok = 0;
    foreach (array_slice($names, 0, 100) as $name) {
        if (deleteTgFolder($name)) {
            $ok++;
        }
    }
    header('Location: folders.php?msg=' . urlencode("已删除 {$ok} 个文件夹"));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'batch_download') {
    checkCsrf();
    $names = $_POST['names'] ?? [];
    if (!is_array($names) || !$names || !class_exists('ZipArchive')) {
        header('Location: folders.php?msg=' . urlencode('无法批量下载'));
        exit;
    }
    $base = tgFoldersDir();
    $picked = [];
    foreach (array_slice($names, 0, 50) as $name) {
        $name = str_replace(["\0", '/', '\\', "\r", "\n"], '', (string)$name);
        $path = $base . DIRECTORY_SEPARATOR . $name;
        if ($name !== '' && is_dir($path) && tgFolderPathOk($path, $base)) {
            $picked[$name] = $path;
        }
    }
    if (!$picked) {
        header('Location: folders.php?msg=' . urlencode('没有可下载的文件夹'));
        exit;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'tgzip');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        header('Location: folders.php?msg=' . urlencode('打包失败'));
        exit;
    }
    foreach ($picked as $name => $path) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $zip->addEmptyDir($name);
        foreach ($it as $file) {
            $local = substr($file->getPathname(), strlen($path) + 1);
            $local = str_replace('\\', '/', $local);
            if (strpos($local, '..') !== false) {
                continue;
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($name . '/' . $local);
            } else {
                $zip->addFile($file->getPathname(), $name . '/' . $local);
            }
        }
    }
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="folders_' . date('Ymd_His') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    checkCsrf();
    $name = $_POST['name'] ?? '';
    if (deleteTgFolder($name)) {
        header('Location: folders.php?msg=' . urlencode('文件夹已删除'));
    } else {
        header('Location: folders.php?msg=' . urlencode('删除失败'));
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'relink') {
    checkCsrf();
    $rows = $pdo->query("SELECT l.card_key, c.remark AS card_remark, a.api_link
        FROM logs l
        LEFT JOIN cards c ON l.card_key = c.card_key
        LEFT JOIN apis a ON c.used_api_id = a.id
        WHERE l.result = 'success' AND a.api_link IS NOT NULL AND a.api_link <> ''
        ORDER BY l.id DESC
        LIMIT 300")->fetchAll();
    $ok = 0;
    foreach ($rows as $row) {
        $remark = $row['card_remark'] ?: $row['card_key'];
        if (renameTgFolderByApi($row['api_link'], $remark)) {
            $ok++;
        }
    }
    header('Location: folders.php?msg=' . urlencode("已补关联 {$ok} 个文件夹"));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_folder') {
    checkCsrf();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json; charset=utf-8');
    $account = preg_replace('/\D/', '', (string)($_POST['account'] ?? ''));
    $inner = str_replace('\\', '/', (string)($_POST['inner'] ?? ''));
    $inner = str_replace("\0", '', $inner);
    $file = $_FILES['file'] ?? null;
    if (!preg_match('/^\d{4,20}$/', $account)) {
        echo json_encode(['ok' => false, 'msg' => '账号文件夹名不是 4-20 位数字'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        $code = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        echo json_encode(['ok' => false, 'msg' => '文件未收到，错误码 ' . $code], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $parts = array_values(array_filter(explode('/', $inner), function ($p) {
        return $p !== '' && $p !== '.' && $p !== '..';
    }));
    if (!$parts) {
        echo json_encode(['ok' => false, 'msg' => '缺少相对路径'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $safe = [];
    foreach ($parts as $part) {
        $part = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|', "\r", "\n", "\t"], '_', $part);
        $part = rtrim($part, ". ");
        if ($part === '' || $part === '.' || $part === '..') {
            $part = '_';
        }
        $safe[] = $part;
    }
    $base = tgFoldersDir();
    $destRoot = $base . DIRECTORY_SEPARATOR . $account;
    if (!is_dir($destRoot) && !@mkdir($destRoot, 0755, true)) {
        echo json_encode(['ok' => false, 'msg' => '无法创建账号目录'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $target = $destRoot . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $safe);
    $parent = dirname($target);
    if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
        echo json_encode(['ok' => false, 'msg' => '无法创建子目录 ' . implode('/', $safe)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!tgFolderPathOk($parent, $base)) {
        echo json_encode(['ok' => false, 'msg' => '路径越界'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $tmp = $file['tmp_name'];
    $ok = @move_uploaded_file($tmp, $target);
    if (!$ok && @copy($tmp, $target)) {
        @unlink($tmp);
        $ok = true;
    }
    if (!$ok) {
        $data = @file_get_contents($tmp);
        if ($data !== false && @file_put_contents($target, $data) !== false) {
            @unlink($tmp);
            $ok = true;
        }
    }
    if (!$ok || !is_file($target)) {
        echo json_encode(['ok' => false, 'msg' => '保存失败'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    @chmod($target, 0644);
    echo json_encode([
        'ok' => true,
        'saved' => 1,
        'path' => $account . '/' . implode('/', $safe),
        'size' => filesize($target)
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (isset($_GET['download'])) {
    $name = str_replace(["\0", '/', '\\', "\r", "\n"], '', (string)$_GET['download']);
    $base = tgFoldersDir();
    $path = $base . DIRECTORY_SEPARATOR . $name;
    if ($name === '' || !is_dir($path) || !tgFolderPathOk($path, $base) || !class_exists('ZipArchive')) {
        header('Location: folders.php?msg=' . urlencode('无法打包下载'));
        exit;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'tgzip');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        header('Location: folders.php?msg=' . urlencode('打包失败'));
        exit;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $file) {
        $local = substr($file->getPathname(), strlen($path) + 1);
        $local = str_replace('\\', '/', $local);
        if (strpos($local, '..') !== false) {
            continue;
        }
        if ($file->isDir()) {
            $zip->addEmptyDir($name . '/' . $local);
        } else {
            $zip->addFile($file->getPathname(), $name . '/' . $local);
        }
    }
    $zip->close();
    $safeFile = preg_replace('/[^\w.\- ]/u', '_', $name);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $safeFile . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

$listName = '';
$listFiles = [];
if (isset($_GET['list'])) {
    $listName = str_replace(["\0", '/', '\\', "\r", "\n"], '', (string)$_GET['list']);
    $base = tgFoldersDir();
    $path = $base . DIRECTORY_SEPARATOR . $listName;
    if ($listName !== '' && is_dir($path) && tgFolderPathOk($path, $base)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isFile()) {
                $local = substr($file->getPathname(), strlen($path) + 1);
                $listFiles[] = str_replace('\\', '/', $local) . '  (' . number_format($file->getSize() / 1024, 1) . ' KB)';
            }
        }
        sort($listFiles);
    }
}

$q = trim($_GET['q'] ?? '');
$state = $_GET['state'] ?? '';
$folders = listTgFolders();
if ($q !== '') {
    $folders = array_values(array_filter($folders, function ($f) use ($q) {
        return mb_stripos($f['name'], $q) !== false;
    }));
}
if ($state === 'raw') {
    $folders = array_values(array_filter($folders, function ($f) {
        return preg_match('/^\d+$/', $f['name']);
    }));
} elseif ($state === 'renamed') {
    $folders = array_values(array_filter($folders, function ($f) {
        return !preg_match('/^\d+$/', $f['name']);
    }));
}
$canZip = class_exists('ZipArchive');
$pageSize = 20;
$total = count($folders);
$totalPages = max(1, (int)ceil($total / $pageSize));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$pageFolders = array_slice($folders, ($page - 1) * $pageSize, $pageSize);
$queryBase = ['q' => $q, 'state' => $state];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Telegram 文件夹</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Microsoft YaHei", sans-serif; background: #f5f5f5; }
        .header { background: #001529; color: #fff; padding: 14px 24px; display: flex; justify-content: space-between; align-items: center; }
        .header a { color: #fff; text-decoration: none; margin-left: 16px; font-size: 14px; }
        .container { max-width: 1100px; margin: 20px auto; padding: 0 16px; }
        .card { background: #fff; border-radius: 8px; padding: 20px; box-shadow: 0 1px 4px rgba(0,0,0,.08); margin-bottom: 18px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { padding: 10px 8px; border-bottom: 1px solid #eee; text-align: left; }
        th { background: #fafafa; }
        .btn, button { padding: 7px 12px; background: #1890ff; color: #fff; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; display: inline-block; font-size: 13px; }
        .toolbar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin: 14px 0; }
        .toolbar input[type=text], .toolbar select { padding: 8px; border: 1px solid #d9d9d9; border-radius: 4px; }
        .btn-danger { background: #ff4d4f; }
        .msg { padding: 10px; background: #f6ffed; color: #389e0d; margin-bottom: 12px; border-radius: 4px; }
        .err { padding: 10px; background: #fff2f0; color: #cf1322; margin-bottom: 12px; border-radius: 4px; word-break: break-all; }
        .tip { color: #888; font-size: 13px; line-height: 1.7; margin-top: 8px; }
        input[type=file] { margin: 12px 0; }
        .pager { margin-top: 16px; display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
        .pager a, .pager span { padding: 6px 10px; border: 1px solid #d9d9d9; border-radius: 4px; text-decoration: none; color: #333; font-size: 13px; }
        .pager .current { background: #1890ff; color: #fff; border-color: #1890ff; }
    </style>
</head>
<body>
<?php adminHeader('文件夹'); ?>
<div class="container">
    <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="card" id="upload">
        <h2>上传文件夹</h2>
        <p class="tip">支持纯数字账号，也支持带 + 的手机号文件夹（如 +8801302718477），保存时会去掉 +。可直接选包含多个账号的父目录。上传前请完全退出 Telegram。失败文件会列在下面。</p>
        <form id="uploadForm" onsubmit="return false;">
            <input type="hidden" id="uploadCsrf" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES) ?>">
            <input type="file" id="dirInput" webkitdirectory directory multiple>
            <div>
                <button type="button" id="uploadBtn" onclick="startFolderUpload()">开始上传</button>
            </div>
        </form>
        <p class="tip" id="uploadStatus"></p>
        <pre id="uploadReport" style="display:none;margin-top:10px;max-height:240px;overflow:auto;background:#fff2f0;color:#cf1322;padding:10px;border-radius:6px;white-space:pre-wrap"></pre>
        <p class="tip">选完后看文件数是否包含 tdata。上传时会显示进度，结束后如有遗漏会列出文件名。</p>
    </div>

    <div class="card" id="list">
        <h2>已上传文件夹</h2>
        <p class="tip">每个文件夹对应一个 Telegram 数字账号。API 首次出库时，会取链接最前面的号码（忽略空格和 +）去匹配文件夹名；匹配到就把文件夹改成「出库备注 原数字名」。号码写成 62 81270563784 也能对上 6281270563784。超过 <?= $pageSize ?> 个自动分页，全选只作用于当前页。</p>
        <form method="post" style="margin:10px 0">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="relink">
            <button type="submit" class="btn" onclick="return confirm('按最近 300 条成功兑换记录，给还没改名的文件夹补关联？')">补关联未出库文件夹</button>
        </form>
        <form method="get" class="toolbar">
            <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="搜索文件夹名关键词">
            <select name="state">
                <option value="">全部</option>
                <option value="raw" <?= $state === 'raw' ? 'selected' : '' ?>>未出库（纯数字）</option>
                <option value="renamed" <?= $state === 'renamed' ? 'selected' : '' ?>>已改名</option>
            </select>
            <button type="submit">搜索</button>
            <?php if ($q !== '' || $state !== ''): ?><a href="folders.php">清除</a><?php endif; ?>
            <span style="color:#888">共 <?= $total ?> 个，第 <?= $page ?> / <?= $totalPages ?> 页</span>
        </form>
        <?php if (!$pageFolders): ?>
            <p style="margin-top:16px;color:#999">没有匹配的文件夹</p>
        <?php else: ?>
            <form method="post" id="batchForm">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" id="batchAction" value="">
                <div class="toolbar">
                    <label><input type="checkbox" id="checkAll"> 全选本页</label>
                    <span id="picked">已选 0</span>
                    <?php if ($canZip): ?>
                        <button type="button" class="btn" onclick="runBatch('batch_download')">批量下载</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-danger" onclick="runBatch('batch_delete')">批量删除</button>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th style="width:36px"></th>
                            <th>文件夹名</th>
                            <th>状态</th>
                            <th>文件数</th>
                            <th>大小</th>
                            <th>更新时间</th>
                            <th>操作</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pageFolders as $f): ?>
                        <?php $isRaw = (bool)preg_match('/^\d+$/', $f['name']); ?>
                        <tr>
                            <td><input type="checkbox" class="row-check" name="names[]" value="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>"></td>
                            <td><?= htmlspecialchars($f['name']) ?></td>
                            <td><?= $isRaw ? '未出库' : '已改名' ?></td>
                            <td><?= (int)$f['files'] ?></td>
                            <td><?= number_format($f['size'] / 1024, 1) ?> KB</td>
                            <td><?= date('Y-m-d H:i:s', $f['mtime']) ?></td>
                            <td>
                                <?php if ($canZip): ?>
                                    <a class="btn" href="?download=<?= urlencode($f['name']) ?>">下载</a>
                                <?php endif; ?>
                                <a class="btn" href="?list=<?= urlencode($f['name']) ?>&q=<?= urlencode($q) ?>&state=<?= urlencode($state) ?>&page=<?= $page ?>">查看</a>
                                <button type="button" class="btn btn-danger" onclick="deleteOne(this)" data-name="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>">删除</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($totalPages > 1): ?>
                <div class="pager">
                    <?php if ($page > 1): ?>
                        <a href="?<?= http_build_query($queryBase + ['page' => $page - 1]) ?>">上一页</a>
                    <?php endif; ?>
                    <?php
                    $start = max(1, $page - 3);
                    $end = min($totalPages, $page + 3);
                    for ($i = $start; $i <= $end; $i++):
                    ?>
                        <?php if ($i === $page): ?>
                            <span class="current"><?= $i ?></span>
                        <?php else: ?>
                            <a href="?<?= http_build_query($queryBase + ['page' => $i]) ?>"><?= $i ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a href="?<?= http_build_query($queryBase + ['page' => $page + 1]) ?>">下一页</a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
        <?php if ($listName !== ''): ?>
            <div style="margin-top:16px;padding:12px;background:#fafafa;border-radius:6px">
                <strong><?= htmlspecialchars($listName) ?> 内的文件（<?= count($listFiles) ?>）</strong>
                <?php if (!$listFiles): ?>
                    <p class="tip">没有文件</p>
                <?php else: ?>
                    <pre style="margin-top:8px;white-space:pre-wrap;font-size:13px;line-height:1.6"><?= htmlspecialchars(implode("\n", $listFiles)) ?></pre>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<form method="post" id="oneDelete" style="display:none">
    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="name" id="oneDeleteName">
</form>
<script>
function selectedCount() {
    return document.querySelectorAll('.row-check:checked').length;
}
function refreshPicked() {
    const n = selectedCount();
    const el = document.getElementById('picked');
    if (el) el.textContent = '已选 ' + n;
    const all = document.getElementById('checkAll');
    const boxes = document.querySelectorAll('.row-check');
    if (all) all.checked = boxes.length > 0 && n === boxes.length;
}
document.getElementById('checkAll')?.addEventListener('change', function () {
    document.querySelectorAll('.row-check').forEach(box => box.checked = this.checked);
    refreshPicked();
});
document.querySelectorAll('.row-check').forEach(box => box.addEventListener('change', refreshPicked));
function runBatch(action) {
    if (!selectedCount()) {
        alert('请先选择文件夹');
        return;
    }
    if (action === 'batch_delete' && !confirm('确定删除选中的文件夹？此操作不可恢复。')) {
        return;
    }
    document.getElementById('batchAction').value = action;
    document.getElementById('batchForm').submit();
}
function deleteOne(btn) {
    if (!confirm('确定删除这个文件夹？')) return;
    document.getElementById('oneDeleteName').value = btn.dataset.name;
    document.getElementById('oneDelete').submit();
}
function parseAccountPath(rel) {
    const parts = String(rel || '').replace(/\\/g, '/').split('/').filter(function (p) {
        return p && p !== '.' && p !== '..';
    });
    const idx = parts.findIndex(function (p) { return /^\+?\d{4,20}$/.test(p); });
    if (idx < 0 || idx === parts.length - 1) return null;
    return { account: parts[idx].replace(/^\+/, ''), inner: parts.slice(idx + 1).join('/') };
}
function startFolderUpload() {
    const input = document.getElementById('dirInput');
    const status = document.getElementById('uploadStatus');
    const report = document.getElementById('uploadReport');
    const btn = document.getElementById('uploadBtn');
    const tokenEl = document.getElementById('uploadCsrf');
    report.style.display = 'none';
    report.textContent = '';
    if (!input || !input.files || !input.files.length) {
        status.textContent = '请先选择文件夹';
        return;
    }
    if (!tokenEl || !tokenEl.value) {
        status.textContent = '页面缺少验证信息，请刷新后重试';
        return;
    }
    const jobs = [];
    const bad = [];
    Array.prototype.forEach.call(input.files, function (file) {
        const rel = file.webkitRelativePath || file.name;
        const parsed = parseAccountPath(rel);
        if (!parsed) {
            bad.push(rel + '：不在数字账号文件夹内');
            return;
        }
        jobs.push({ file: file, rel: rel, account: parsed.account, inner: parsed.inner });
    });
    if (!jobs.length) {
        status.textContent = '未找到数字账号文件夹。文件夹名需是纯数字，或 + 加数字，例如 6281270563784、+8801302718477';
        return;
    }
    btn.disabled = true;
    let saved = 0;
    const failed = bad.slice();
    const run = function (i) {
        if (i >= jobs.length) {
            btn.disabled = false;
            if (failed.length) {
                status.textContent = '完成：成功 ' + saved + ' 个，失败 ' + failed.length + ' 个。可再传一次补缺失文件。';
                report.style.display = 'block';
                report.textContent = failed.join('\n');
            } else {
                location.href = 'folders.php?msg=' + encodeURIComponent('上传完成，保存 ' + saved + ' 个文件');
            }
            return;
        }
        const job = jobs[i];
        status.textContent = '正在上传 ' + (i + 1) + ' / ' + jobs.length + '：' + job.inner;
        const fd = new FormData();
        fd.append('csrf_token', tokenEl.value);
        fd.append('action', 'upload_folder');
        fd.append('account', job.account);
        fd.append('inner', job.inner);
        fd.append('file', job.file, 'part.bin');
        fetch('folders.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.text(); })
            .then(function (text) {
                let data = null;
                try { data = JSON.parse(text); } catch (e) { data = null; }
                if (data && data.ok) {
                    saved++;
                } else {
                    failed.push(job.rel + '：' + (data && data.msg ? data.msg : '服务器返回异常'));
                }
                run(i + 1);
            })
            .catch(function () {
                failed.push(job.rel + '：网络失败');
                run(i + 1);
            });
    };
    run(0);
}
document.getElementById('dirInput').addEventListener('change', function () {
    const status = document.getElementById('uploadStatus');
    const n = this.files.length;
    if (!n) {
        status.textContent = '';
        return;
    }
    let bytes = 0;
    const names = [];
    for (const file of this.files) {
        bytes += file.size;
        names.push(file.webkitRelativePath || file.name);
    }
    status.textContent = '浏览器读到 ' + n + ' 个文件，共 ' + (bytes / 1024).toFixed(1) + ' KB。确认后点「开始上传」。';
});
</script>
</body>
</html>
