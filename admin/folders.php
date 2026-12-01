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
    $paths = [];
    if (!empty($_POST['paths_json'])) {
        $decoded = json_decode((string)$_POST['paths_json'], true);
        if (is_array($decoded)) {
            $paths = $decoded;
        }
    }
    if (!$paths && isset($_POST['paths']) && is_array($_POST['paths'])) {
        $paths = $_POST['paths'];
    }
    $files = $_FILES['files'] ?? null;
    $expected = (int)($_POST['expected_count'] ?? 0);
    if (!$files || empty($files['name']) || !is_array($files['name'])) {
        $error = '没有收到文件夹内容。若文件夹较大，请把 PHP 的 post_max_size、upload_max_filesize、max_file_uploads 调大。';
    } else {
        $count = count($files['name']);
        $iniUploads = (int)ini_get('max_file_uploads');
        if ($expected > $count) {
            $error = "浏览器选择了 {$expected} 个文件，服务器只收到 {$count} 个。请把 max_file_uploads 调到大于文件数（当前 {$iniUploads}），并确认 Telegram 已完全退出，否则 tdata 里被占用的文件读不到。";
        } elseif ($count > 5000) {
            $error = '一次最多上传 5000 个文件';
        } else {
            $base = tgFoldersDir();
            $groups = [];
            $ignored = [];
            for ($i = 0; $i < $count; $i++) {
                $rel = str_replace('\\', '/', (string)($paths[$i] ?? ''));
                $rel = str_replace("\0", '', $rel);
                if ($rel === '' || strpos($rel, '..') !== false) {
                    $ignored[] = ($files['name'][$i] ?? '未知') . '：路径无效';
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
                    $ignored[] = $rel . '：不在数字账号文件夹内';
                    continue;
                }
                $groups[$folder][] = [
                    'i' => $i,
                    'parts' => $parts,
                    'folderIndex' => $folderIndex,
                    'rel' => $rel,
                ];
            }
            if (!$groups) {
                $error = '未找到有效的 Telegram 数字账号文件夹（文件夹名必须是 4-20 位数字）';
                if ($ignored) {
                    $error .= '。' . implode('；', array_slice($ignored, 0, 8));
                }
            } else {
                $results = [];
                $anyError = false;
                foreach ($groups as $folder => $items) {
                    $destRoot = $base . DIRECTORY_SEPARATOR . $folder;
                    $existed = is_dir($destRoot);
                    if (!$existed && !mkdir($destRoot, 0755, true)) {
                        $results[] = "{$folder}：创建失败";
                        $anyError = true;
                        continue;
                    }
                    $saved = 0;
                    $skipped = [];
                    $totalSize = 0;
                    foreach ($items as $item) {
                        $i = $item['i'];
                        $label = $item['rel'];
                        $errCode = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                        if ($errCode !== UPLOAD_ERR_OK) {
                            $map = [
                                UPLOAD_ERR_INI_SIZE => '超过 upload_max_filesize',
                                UPLOAD_ERR_FORM_SIZE => '超过表单限制',
                                UPLOAD_ERR_PARTIAL => '上传不完整',
                                UPLOAD_ERR_NO_FILE => '空文件未收到',
                                UPLOAD_ERR_NO_TMP_DIR => '缺少临时目录',
                                UPLOAD_ERR_CANT_WRITE => '临时文件写失败',
                                UPLOAD_ERR_EXTENSION => '被服务器扩展拦截',
                            ];
                            $skipped[] = $label . '：' . ($map[$errCode] ?? ('错误' . $errCode));
                            continue;
                        }
                        $tmp = $files['tmp_name'][$i] ?? '';
                        if ($tmp === '' || !is_uploaded_file($tmp)) {
                            $skipped[] = $label . '：临时文件无效';
                            continue;
                        }
                        $size = (int)($files['size'][$i] ?? 0);
                        if ($size > 80 * 1024 * 1024) {
                            $skipped[] = $label . '：单文件超过 80MB';
                            continue;
                        }
                        $totalSize += $size;
                        if ($totalSize > 500 * 1024 * 1024) {
                            $skipped[] = $label . '：该账号累计超过 500MB，后续已停止';
                            break;
                        }
                        $relParts = array_slice($item['parts'], $item['folderIndex']);
                        $bad = false;
                        foreach ($relParts as $part) {
                            if ($part === '' || strpbrk($part, "/\\:*?\"<>|\r\n\t") !== false) {
                                $bad = true;
                                break;
                            }
                        }
                        if ($bad || count($relParts) < 2) {
                            $skipped[] = $label . '：路径不合法';
                            continue;
                        }
                        $relSafe = implode('/', $relParts);
                        $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relSafe);
                        $parent = dirname($target);
                        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
                            $skipped[] = $label . '：无法创建子目录';
                            continue;
                        }
                        if (!tgFolderPathOk($parent, $base)) {
                            $skipped[] = $label . '：路径越界';
                            continue;
                        }
                        $ok = @move_uploaded_file($tmp, $target);
                        if (!$ok) {
                            $ok = @copy($tmp, $target);
                            if ($ok) {
                                @unlink($tmp);
                            }
                        }
                        if (!$ok) {
                            $data = @file_get_contents($tmp);
                            if ($data !== false && @file_put_contents($target, $data) !== false) {
                                @unlink($tmp);
                                $ok = true;
                            }
                        }
                        if ($ok) {
                            @chmod($target, 0644);
                            $saved++;
                        } else {
                            $skipped[] = $label . '：保存失败（服务器可能拦截了该后缀）';
                        }
                    }
                    $prefix = $existed ? "{$folder}：补传成功 {$saved} 个" : "{$folder}：成功 {$saved} 个";
                    if ($skipped) {
                        $anyError = true;
                        $show = array_slice($skipped, 0, 12);
                        $more = count($skipped) > 12 ? ' 等共 ' . count($skipped) . ' 个失败' : '';
                        $results[] = $prefix . '，失败 ' . count($skipped) . ' 个：' . implode('；', $show) . $more;
                    } elseif ($saved === 0) {
                        if (!$existed) {
                            deleteTgFolder($folder);
                        }
                        $anyError = true;
                        $results[] = "{$folder}：没有成功保存任何文件";
                    } else {
                        $results[] = $prefix . '文件';
                    }
                }
                if ($ignored) {
                    $anyError = true;
                    $results[] = '忽略 ' . count($ignored) . ' 个：' . implode('；', array_slice($ignored, 0, 6));
                }
                $msg = implode(' | ', $results);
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
        <p class="tip">上传前请先完全退出 Telegram，否则 tdata 里被占用的文件浏览器读不到。支持一次选多个数字账号文件夹，或选包含它们的父目录。已存在的账号会补传缺失文件，不会整夹跳过。选择后会显示浏览器读到的文件数，上传结果会列出失败文件。</p>
        <form id="uploadForm" onsubmit="return false;">
            <input type="hidden" id="uploadCsrf" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES) ?>">
            <input type="file" id="dirInput" webkitdirectory directory multiple>
            <div>
                <button type="button" id="uploadBtn" onclick="startFolderUpload()">开始上传</button>
            </div>
        </form>
        <p class="tip" id="uploadStatus"></p>
        <p class="tip">单文件不超过 80MB，单个账号不超过 500MB。若提示收到的文件少于选择的数量，把 PHP 的 max_file_uploads、upload_max_filesize、post_max_size 调大。</p>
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
function startFolderUpload() {
    const input = document.getElementById('dirInput');
    const status = document.getElementById('uploadStatus');
    const btn = document.getElementById('uploadBtn');
    const tokenEl = document.getElementById('uploadCsrf');
    try {
        if (!input || !input.files || !input.files.length) {
            status.textContent = '请先选择文件夹';
            return;
        }
        status.textContent = '正在准备 ' + input.files.length + ' 个文件...';
        let hasValid = false;
        const paths = [];
        for (const file of input.files) {
            const rel = file.webkitRelativePath || file.name;
            paths.push(rel);
            const parts = rel.split(/[/\\]/);
            for (const part of parts) {
                if (/^\d{4,20}$/.test(part)) {
                    hasValid = true;
                    break;
                }
            }
        }
        if (!hasValid) {
            status.textContent = '未找到 4-20 位数字的 Telegram 账号文件夹';
            return;
        }
        if (!tokenEl || !tokenEl.value) {
            status.textContent = '页面缺少验证信息，请刷新后重试';
            return;
        }
        const fd = new FormData();
        fd.append('csrf_token', tokenEl.value);
        fd.append('action', 'upload_folder');
        fd.append('expected_count', String(input.files.length));
        fd.append('paths_json', JSON.stringify(paths));
        for (let i = 0; i < input.files.length; i++) {
            fd.append('files[]', input.files[i], 'part' + i + '.bin');
        }
        btn.disabled = true;
        status.textContent = '正在上传 ' + input.files.length + ' 个文件，请不要关闭页面...';
        fetch('folders.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.text(); })
            .then(function (html) {
                if (!html || html.length < 50) {
                    btn.disabled = false;
                    status.textContent = '服务器返回为空，请检查 PHP 上传限制后重试';
                    return;
                }
                document.open();
                document.write(html);
                document.close();
            })
            .catch(function (err) {
                btn.disabled = false;
                status.textContent = '上传失败：' + (err && err.message ? err.message : '请检查网络或 PHP 上传大小限制');
            });
    } catch (err) {
        btn.disabled = false;
        status.textContent = '无法开始上传：' + (err && err.message ? err.message : '未知错误');
    }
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
