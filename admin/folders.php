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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_folder') {
    checkCsrf();
    $paths = $_POST['paths'] ?? [];
    $files = $_FILES['files'] ?? null;
    if (!is_array($paths) || !$files || empty($files['name']) || !is_array($files['name'])) {
        $error = '没有收到文件夹内容';
    } else {
        $count = count($files['name']);
        if ($count > 2000) {
            $error = '一次最多上传 2000 个文件';
        } else {
            $base = tgFoldersDir();
            // 按账号文件夹分组：路径中第一个符合 4-20 位数字的段作为账号文件夹名
            $groups = [];
            for ($i = 0; $i < $count; $i++) {
                $rel = str_replace('\\', '/', (string)($paths[$i] ?? ''));
                $rel = str_replace("\0", '', $rel);
                if ($rel === '' || strpos($rel, '..') !== false) {
                    continue;
                }
                $parts = array_values(array_filter(explode('/', $rel), function ($p) {
                    return $p !== '' && $p !== '.' && $p !== '..';
                }));
                $folder = null;
                $folderIndex = -1;
                foreach ($parts as $idx => $part) {
                    if (preg_match('/^\d{4,20}$/', $part)) {
                        $folder = $part;
                        $folderIndex = $idx;
                        break;
                    }
                }
                if ($folder === null) {
                    continue;
                }
                if (!isset($groups[$folder])) {
                    $groups[$folder] = [];
                }
                $groups[$folder][] = [
                    'i' => $i,
                    'parts' => $parts,
                    'folderIndex' => $folderIndex,
                ];
            }
            if (!$groups) {
                $error = '未找到有效的 Telegram 数字账号文件夹（文件夹名必须是 4-20 位数字）';
            } else {
                $results = [];
                $anyError = false;
                foreach ($groups as $folder => $items) {
                    if (count($items) > 500) {
                        $results[] = "{$folder}：文件数超过 500，已跳过";
                        $anyError = true;
                        continue;
                    }
                    $destRoot = $base . DIRECTORY_SEPARATOR . $folder;
                    if (is_dir($destRoot)) {
                        $results[] = "{$folder}：已存在，已跳过";
                        $anyError = true;
                        continue;
                    }
                    if (!mkdir($destRoot, 0755, true)) {
                        $results[] = "{$folder}：创建失败";
                        $anyError = true;
                        continue;
                    }
                    $saved = 0;
                    $totalSize = 0;
                    $folderError = '';
                    foreach ($items as $item) {
                        $i = $item['i'];
                        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                            continue;
                        }
                        $tmp = $files['tmp_name'][$i] ?? '';
                        if (!is_uploaded_file($tmp)) {
                            continue;
                        }
                        $size = (int)($files['size'][$i] ?? 0);
                        if ($size < 0 || $size > 50 * 1024 * 1024) {
                            continue;
                        }
                        $totalSize += $size;
                        if ($totalSize > 200 * 1024 * 1024) {
                            $folderError = '总大小超过 200MB';
                            break;
                        }
                        $parts = $item['parts'];
                        // 从账号文件夹开始重建相对路径
                        $relParts = array_slice($parts, $item['folderIndex']);
                        $bad = false;
                        foreach ($relParts as $part) {
                            if (preg_match('/[\/\\\\:*?"<>|\r\n\t]/', $part)) {
                                $bad = true;
                                break;
                            }
                        }
                        if ($bad || !$relParts) {
                            continue;
                        }
                        $relSafe = implode('/', $relParts);
                        $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relSafe);
                        $parent = dirname($target);
                        if (!is_dir($parent) && !mkdir($parent, 0755, true)) {
                            continue;
                        }
                        if (!tgFolderPathOk($parent, $base)) {
                            continue;
                        }
                        if (@move_uploaded_file($tmp, $target)) {
                            @chmod($target, 0644);
                            $saved++;
                        }
                    }
                    if ($folderError !== '') {
                        deleteTgFolder($folder);
                        $results[] = "{$folder}：{$folderError}";
                        $anyError = true;
                    } elseif ($saved === 0) {
                        deleteTgFolder($folder);
                        $results[] = "{$folder}：没有成功保存任何文件";
                        $anyError = true;
                    } else {
                        $results[] = "{$folder}：成功 {$saved} 个文件";
                    }
                }
                $msg = implode('；', $results);
                if ($anyError) {
                    $error = $msg;
                } else {
                    header('Location: folders.php?msg=' . urlencode($msg));
                    exit;
                }
            }
        }
    }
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
        .err { padding: 10px; background: #fff2f0; color: #cf1322; margin-bottom: 12px; border-radius: 4px; }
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
        <p class="tip">选择本地文件夹上传。支持一次上传多个账号文件夹：请选择一个包含多个数字账号子文件夹的父目录（或直接选择单个数字账号文件夹）。文件夹名必须是 Telegram 数字账号，例如 <code>7123456789</code>。请用 Chrome 或 Edge。</p>
        <form id="uploadForm">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="upload_folder">
            <input type="file" id="dirInput" webkitdirectory directory multiple required>
            <div>
                <button type="submit" id="uploadBtn">开始上传</button>
            </div>
        </form>
        <p class="tip" id="uploadStatus"></p>
        <p class="tip">单文件不超过 50MB，每个账号文件夹不超过 200MB / 500 个文件。一次最多 2000 个文件。若上传失败，把 PHP 的 upload_max_filesize 和 post_max_size 调大后重试。</p>
    </div>

    <div class="card" id="list">
        <h2>已上传文件夹</h2>
        <p class="tip">每个文件夹对应一个 Telegram 数字账号。API 首次出库时，会取链接最前面的数字去匹配文件夹名；匹配到就把文件夹改成「出库备注 原数字名」。超过 <?= $pageSize ?> 个自动分页，全选只作用于当前页。</p>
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
document.getElementById('uploadForm').addEventListener('submit', function (e) {
    e.preventDefault();
    const input = document.getElementById('dirInput');
    const status = document.getElementById('uploadStatus');
    const btn = document.getElementById('uploadBtn');
    if (!input.files.length) {
        status.textContent = '请先选择文件夹';
        return;
    }
    // 放宽前端校验，允许多个数字账号文件夹或包含它们的父目录
    let hasValid = false;
    for (const file of input.files) {
        const parts = (file.webkitRelativePath || file.name).split('/');
        for (const part of parts) {
            if (/^\d{4,20}$/.test(part)) {
                hasValid = true;
                break;
            }
        }
        if (hasValid) break;
    }
    if (!hasValid) {
        status.textContent = '未找到 4-20 位数字的 Telegram 账号文件夹';
        return;
    }
    const fd = new FormData();
    fd.append('csrf_token', document.querySelector('[name=csrf_token]').value);
    fd.append('action', 'upload_folder');
    for (const file of input.files) {
        fd.append('files[]', file, file.name);
        fd.append('paths[]', file.webkitRelativePath || file.name);
    }
    btn.disabled = true;
    status.textContent = '上传中，请不要关闭页面...';
    fetch('folders.php', { method: 'POST', body: fd })
        .then(res => res.text())
        .then(html => {
            document.open();
            document.write(html);
            document.close();
        })
        .catch(() => {
            btn.disabled = false;
            status.textContent = '上传失败，请检查网络或 PHP 上传大小限制';
        });
});
</script>
</body>
</html>
