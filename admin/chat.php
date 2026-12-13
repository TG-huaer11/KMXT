<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$currentCard = trim($_GET['card'] ?? '');
$flashMsg = trim($_GET['msg'] ?? '');

// ===================== 清除会话记录 =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear') {
    checkCsrf();
    $clearCard = trim($_POST['card_key'] ?? '');
    if ($clearCard !== '') {
        $stmt = $pdo->prepare("SELECT image FROM chat_messages WHERE card_key = ? AND image IS NOT NULL");
        $stmt->execute([$clearCard]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $img) {
            deleteChatImage($img);
        }
        $pdo->prepare("DELETE FROM chat_messages WHERE card_key = ?")->execute([$clearCard]);
        writeLog($pdo, $clearCard, 'chat_clear', '管理员清除会话全部消息');
    }
    header('Location: chat.php?msg=' . urlencode('已清除该会话全部记录'));
    exit;
}

// ===================== 删除单条消息 =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_msg') {
    checkCsrf();
    $msgId = (int)($_POST['msg_id'] ?? 0);
    $cardKey = trim($_POST['card_key'] ?? '');
    $ok = false;
    if ($msgId > 0 && $cardKey !== '') {
        $stmt = $pdo->prepare("SELECT id, image, content FROM chat_messages WHERE id = ? AND card_key = ?");
        $stmt->execute([$msgId, $cardKey]);
        $row = $stmt->fetch();
        if ($row) {
            if (!empty($row['image'])) {
                deleteChatImage($row['image']);
            }
            $pdo->prepare("DELETE FROM chat_messages WHERE id = ?")->execute([$msgId]);
            writeLog($pdo, $cardKey, 'chat_delete', '删除消息 #' . $msgId);
            $ok = true;
        }
    }
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        exit($ok ? 'ok' : 'fail');
    }
    header('Location: chat.php?card=' . urlencode($cardKey) . ($ok ? '' : '&msg=' . urlencode('删除失败')));
    exit;
}

// ===================== 批量删除消息 =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_batch') {
    checkCsrf();
    $cardKey = trim($_POST['card_key'] ?? '');
    $ids = $_POST['msg_ids'] ?? [];
    if (!is_array($ids)) {
        $ids = [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) {
        return $v > 0;
    })));
    $deleted = 0;
    if ($cardKey !== '' && $ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = $ids;
        $params[] = $cardKey;
        $stmt = $pdo->prepare("SELECT id, image FROM chat_messages WHERE id IN ($placeholders) AND card_key = ?");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            if (!empty($row['image'])) {
                deleteChatImage($row['image']);
            }
            $pdo->prepare("DELETE FROM chat_messages WHERE id = ?")->execute([$row['id']]);
            $deleted++;
        }
        if ($deleted > 0) {
            writeLog($pdo, $cardKey, 'chat_delete_batch', '批量删除 ' . $deleted . ' 条消息');
        }
    }
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        exit($deleted > 0 ? 'ok' : 'fail');
    }
    header('Location: chat.php?card=' . urlencode($cardKey) . '&msg=' . urlencode($deleted > 0 ? "已删除 {$deleted} 条消息" : '未删除任何消息'));
    exit;
}

// 回复消息
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reply') {
    checkCsrf();
    $cardKey = trim($_POST['card_key']);
    $content = trim($_POST['content'] ?? '');
    $imagePath = null;

    if (!empty($_FILES['image']['name'])) {
        $imagePath = saveChatImage($_FILES['image']);
    }

    if ($content !== '' || $imagePath) {
        $pdo->prepare("INSERT INTO chat_messages (card_key, from_type, content, image) VALUES (?, 1, ?, ?)")
            ->execute([$cardKey, $content ?: null, $imagePath]);
    }

    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) exit('ok');
    header('Location: chat.php?card=' . urlencode($cardKey));
    exit;
}

// AJAX 获取消息
if (isset($_GET['ajax']) && $currentCard) {
    $stmt = $pdo->prepare("SELECT * FROM chat_messages WHERE card_key = ? ORDER BY id ASC");
    $stmt->execute([$currentCard]);
    $messages = $stmt->fetchAll();
    $pdo->prepare("UPDATE chat_messages SET is_read = 1 WHERE card_key = ? AND from_type = 0")->execute([$currentCard]);

    foreach ($messages as $m) {
        $class = $m['from_type'] == 0 ? 'user' : 'admin';
        $id = (int)$m['id'];
        echo '<div class="msg ' . $class . '" data-id="' . $id . '">';
        echo '<label class="msg-check"><input type="checkbox" name="msg_ids[]" value="' . $id . '"></label>';
        echo '<div class="msg-body">';
        echo '<div class="bubble">';
        if ($m['content']) echo nl2br(htmlspecialchars($m['content']));
        if ($m['image']) echo '<img src="../' . htmlspecialchars($m['image']) . '" onclick="window.open(this.src)">';
        echo '</div>';
        echo '<div class="time">' . date('m-d H:i', strtotime($m['created_at']));
        echo ' <button type="button" class="del-msg-btn" onclick="deleteMsg(' . $id . ')">删除</button>';
        echo '</div></div></div>';
    }
    exit;
}

// 会话列表
$chatList = $pdo->query("
    SELECT card_key, MAX(created_at) as last_time,
           SUM(CASE WHEN from_type = 0 AND is_read = 0 THEN 1 ELSE 0 END) as unread
    FROM chat_messages
    GROUP BY card_key
    ORDER BY last_time DESC
")->fetchAll();

// 当前消息
$messages = [];
if ($currentCard) {
    $stmt = $pdo->prepare("SELECT * FROM chat_messages WHERE card_key = ? ORDER BY id ASC");
    $stmt->execute([$currentCard]);
    $messages = $stmt->fetchAll();
    $pdo->prepare("UPDATE chat_messages SET is_read = 1 WHERE card_key = ? AND from_type = 0")->execute([$currentCard]);
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>客服聊天管理</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f5f5f5; height: 100vh; height: 100dvh; display: flex; flex-direction: column; overflow: hidden; }
        .header { background: #001529; color: #fff; padding: 12px 16px; display: flex; justify-content: space-between; align-items: center; flex-shrink: 0; }
        .header a { color: #fff; text-decoration: none; margin-left: 14px; font-size: 14px; }
        .chat-dot { display: inline-block; width: 8px; height: 8px; background: #ff4d4f; border-radius: 50%; margin-left: 5px; vertical-align: middle; }
        .main { flex: 1; display: flex; overflow: hidden; }
        .sidebar { width: 300px; background: #fff; border-right: 1px solid #eee; overflow-y: auto; flex-shrink: 0; }
        .chat-item { padding: 14px 16px; border-bottom: 1px solid #f0f0f0; cursor: pointer; }
        .chat-item:hover, .chat-item.active { background: #e6f7ff; }
        .chat-item .card { font-weight: 500; margin-bottom: 4px; word-break: break-all; }
        .chat-item .time { font-size: 12px; color: #999; }
        .unread { background: #ff4d4f; color: #fff; font-size: 12px; padding: 1px 7px; border-radius: 10px; margin-left: 6px; }
        .chat-panel { flex: 1; display: flex; flex-direction: column; background: #f5f5f5; overflow: hidden; }
        .chat-header { background: #fff; padding: 12px 16px; border-bottom: 1px solid #eee; font-weight: 500; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .chat-header-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .messages { flex: 1; overflow-y: auto; padding: 16px; }
        .msg { margin-bottom: 16px; display: flex; align-items: flex-start; gap: 8px; }
        .msg.user { flex-direction: row; }
        .msg.admin { flex-direction: row-reverse; }
        .msg-check { flex-shrink: 0; margin-top: 12px; cursor: pointer; }
        .msg-check input { width: 14px; height: 14px; cursor: pointer; }
        .msg-body { display: flex; flex-direction: column; max-width: calc(75% + 20px); }
        .msg.user .msg-body { align-items: flex-start; }
        .msg.admin .msg-body { align-items: flex-end; }
        .bubble {
            display: inline-block; max-width: 100%; padding: 10px 14px; border-radius: 12px;
            line-height: 1.6; font-size: 14px; word-wrap: break-word; word-break: break-word;
            white-space: normal; text-align: left;
        }
        .msg.user .bubble { background: #fff; border: 1px solid #e8e8e8; border-bottom-left-radius: 4px; }
        .msg.admin .bubble { background: #1890ff; color: #fff; border-bottom-right-radius: 4px; }
        .bubble img { max-width: 200px; max-height: 200px; border-radius: 6px; margin-top: 6px; display: block; cursor: pointer; }
        .time { font-size: 11px; color: #999; margin-top: 4px; opacity: 1; }
        .del-msg-btn {
            margin-left: 6px;
            padding: 1px 8px;
            font-size: 11px;
            color: #ff4d4f;
            background: #fff;
            border: 1px solid #ffccc7;
            border-radius: 4px;
            cursor: pointer;
            vertical-align: middle;
            opacity: 0.65;
        }
        .msg:hover .del-msg-btn { opacity: 1; }
        .del-msg-btn:hover { background: #fff1f0; border-color: #ff4d4f; }
        .batch-bar {
            display: none;
            background: #fff7e6;
            border-bottom: 1px solid #ffd591;
            padding: 8px 16px;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
            font-size: 13px;
        }
        .batch-bar.show { display: flex; flex-wrap: wrap; }
        .batch-bar button {
            padding: 4px 12px;
            border-radius: 4px;
            border: none;
            cursor: pointer;
            font-size: 13px;
        }
        .batch-del { background: #ff4d4f; color: #fff; }
        .batch-cancel { background: #f0f0f0; color: #333; }
        .reply-area { background: #fff; padding: 12px; border-top: 1px solid #eee; flex-shrink: 0; }
        .reply-area textarea { width: 100%; height: 70px; padding: 10px; border: 1px solid #d9d9d9; border-radius: 6px; resize: none; font-size: 14px; margin-bottom: 8px; }
        .reply-actions { display: flex; gap: 10px; }
        .reply-actions button { padding: 8px 18px; background: #1890ff; color: #fff; border: none; border-radius: 6px; cursor: pointer; }
        .btn-img { background: #52c41a !important; }
        .empty { text-align: center; color: #999; padding: 80px 0; }
        .back-btn { display: none; color: #1890ff; cursor: pointer; margin-right: 12px; }
        .clear-btn { color: #ff4d4f; font-size: 13px; text-decoration: none; background: none; border: none; cursor: pointer; padding: 0; }
        .clear-btn:hover { text-decoration: underline; }
        .flash {
            background: #f6ffed;
            color: #389e0d;
            border: 1px solid #b7eb8f;
            padding: 8px 16px;
            font-size: 13px;
            flex-shrink: 0;
        }
        .toast {
            position: fixed;
            left: 50%;
            bottom: 80px;
            transform: translateX(-50%);
            background: rgba(0,0,0,.78);
            color: #fff;
            padding: 10px 18px;
            border-radius: 6px;
            font-size: 13px;
            z-index: 100;
            display: none;
        }
        @media (max-width: 768px) {
            .sidebar { position: absolute; left: 0; top: 48px; bottom: 0; width: 100%; z-index: 20; display: <?= $currentCard ? 'none' : 'block' ?>; }
            .chat-panel { display: <?= $currentCard ? 'flex' : 'none' ?>; }
            .back-btn { display: inline; }
            .msg-body { max-width: calc(85% + 10px); }
        }
    </style>
</head>
<body>
<?php adminHeader('客服聊天管理'); ?>

<?php if ($flashMsg !== ''): ?>
    <div class="flash"><?= htmlspecialchars($flashMsg) ?></div>
<?php endif; ?>

<div class="main">
    <div class="sidebar">
        <?php if (empty($chatList)): ?>
            <div class="empty">暂无聊天记录</div>
        <?php else: ?>
            <?php foreach ($chatList as $item): ?>
                <div class="chat-item <?= $currentCard === $item['card_key'] ? 'active' : '' ?>"
                     onclick="location.href='?card=<?= urlencode($item['card_key']) ?>'">
                    <div class="card">
                        <?= htmlspecialchars($item['card_key']) ?>
                        <?php if ($item['unread'] > 0): ?>
                            <span class="unread"><?= $item['unread'] ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="time"><?= $item['last_time'] ?></div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="chat-panel">
        <?php if (!$currentCard): ?>
            <div class="empty">请从左侧选择一个会话</div>
        <?php else: ?>
            <div class="chat-header">
                <div>
                    <span class="back-btn" onclick="location.href='chat.php'">← 返回</span>
                    当前卡密：<?= htmlspecialchars($currentCard) ?>
                </div>
                <div class="chat-header-actions">
                    <button type="button" class="clear-btn" onclick="toggleBatchMode()">批量选择</button>
                    <form method="post" style="display:inline" onsubmit="return confirm('确定要清除此会话的所有聊天记录吗？图片文件也会一并删除，此操作不可恢复！');">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="action" value="clear">
                        <input type="hidden" name="card_key" value="<?= htmlspecialchars($currentCard) ?>">
                        <button type="submit" class="clear-btn">清除此会话记录</button>
                    </form>
                </div>
            </div>

            <div class="batch-bar" id="batchBar">
                <span>已选 <strong id="batchCount">0</strong> 条</span>
                <button type="button" class="batch-del" onclick="deleteBatch()">删除所选</button>
                <button type="button" class="batch-cancel" onclick="toggleBatchMode(false)">取消</button>
            </div>

            <div class="messages" id="messages">
                <?php foreach ($messages as $m): ?>
                    <?php $id = (int)$m['id']; ?>
                    <div class="msg <?= $m['from_type'] == 0 ? 'user' : 'admin' ?>" data-id="<?= $id ?>">
                        <label class="msg-check"><input type="checkbox" name="msg_ids[]" value="<?= $id ?>"></label>
                        <div class="msg-body">
                            <div class="bubble">
                                <?php if ($m['content']): ?>
                                    <?= nl2br(htmlspecialchars($m['content'])) ?>
                                <?php endif; ?>
                                <?php if ($m['image']): ?>
                                    <img src="../<?= htmlspecialchars($m['image']) ?>" onclick="window.open(this.src)">
                                <?php endif; ?>
                            </div>
                            <div class="time">
                                <?= date('m-d H:i', strtotime($m['created_at'])) ?>
                                <button type="button" class="del-msg-btn" onclick="deleteMsg(<?= $id ?>)">删除</button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="reply-area">
                <form id="replyForm" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="reply">
                    <input type="hidden" name="card_key" value="<?= htmlspecialchars($currentCard) ?>">
                    <textarea name="content" id="content" placeholder="输入回复内容...（Enter发送）"></textarea>
                    <div class="reply-actions">
                        <input type="file" name="image" id="imageInput" accept="image/*" style="display:none">
                        <button type="button" class="btn-img" onclick="document.getElementById('imageInput').click()">发送图片</button>
                        <button type="submit">发送回复</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="toast" id="toast"></div>

<script>
    const currentCard = <?= json_encode($currentCard, JSON_UNESCAPED_UNICODE) ?>;
    const csrfToken = <?= json_encode(csrfToken(), JSON_UNESCAPED_UNICODE) ?>;
    const msgBox = document.getElementById('messages');
    let batchMode = false;

    if (msgBox) msgBox.scrollTop = msgBox.scrollHeight;

    function showToast(text) {
        const el = document.getElementById('toast');
        if (!el) return;
        el.textContent = text;
        el.style.display = 'block';
        clearTimeout(showToast._t);
        showToast._t = setTimeout(() => { el.style.display = 'none'; }, 2200);
    }

    document.getElementById('imageInput')?.addEventListener('change', function() {
        if (this.files.length) submitReply();
    });

    document.getElementById('replyForm')?.addEventListener('submit', function(e) {
        e.preventDefault();
        submitReply();
    });

    document.getElementById('content')?.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            submitReply();
        }
    });

    function submitReply() {
        const form = document.getElementById('replyForm');
        const content = document.getElementById('content').value.trim();
        const hasImage = document.getElementById('imageInput').files.length > 0;
        if (!content && !hasImage) return;

        const formData = new FormData(form);
        fetch('chat.php?card=' + encodeURIComponent(currentCard), {
            method: 'POST',
            body: formData,
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(r => r.text()).then(() => {
            document.getElementById('content').value = '';
            document.getElementById('imageInput').value = '';
            loadMessages(true);
        }).catch(() => showToast('发送失败，请重试'));
    }

    function deleteMsg(msgId) {
        if (!confirm('确定删除这条消息？图片也会一并删除，不可恢复。')) return;
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('action', 'delete_msg');
        formData.append('msg_id', msgId);
        formData.append('card_key', currentCard);
        fetch('chat.php?card=' + encodeURIComponent(currentCard), {
            method: 'POST',
            body: formData,
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(r => r.text()).then(text => {
            if (text.trim() === 'ok') {
                loadMessages(true);
                showToast('已删除');
            } else {
                showToast('删除失败，请刷新重试');
            }
        }).catch(() => showToast('删除失败，请重试'));
    }

    function selectedIds() {
        if (!msgBox) return [];
        return Array.from(msgBox.querySelectorAll('input[type="checkbox"]:checked')).map(el => el.value);
    }

    function updateBatchCount() {
        const n = selectedIds().length;
        const el = document.getElementById('batchCount');
        if (el) el.textContent = n;
    }

    function toggleBatchMode(force) {
        batchMode = typeof force === 'boolean' ? force : !batchMode;
        const bar = document.getElementById('batchBar');
        if (!bar || !msgBox) return;
        bar.classList.toggle('show', batchMode);
        msgBox.querySelectorAll('.msg-check').forEach(el => {
            el.style.visibility = batchMode ? 'visible' : 'hidden';
        });
        if (!batchMode) {
            msgBox.querySelectorAll('input[type="checkbox"]').forEach(el => { el.checked = false; });
        }
        updateBatchCount();
    }

    function deleteBatch() {
        const ids = selectedIds();
        if (!ids.length) {
            showToast('请先选择消息');
            return;
        }
        if (!confirm('确定删除选中的 ' + ids.length + ' 条消息？不可恢复。')) return;
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('action', 'delete_batch');
        formData.append('card_key', currentCard);
        ids.forEach(id => formData.append('msg_ids[]', id));
        fetch('chat.php?card=' + encodeURIComponent(currentCard), {
            method: 'POST',
            body: formData,
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(r => r.text()).then(text => {
            if (text.trim() === 'ok') {
                toggleBatchMode(false);
                loadMessages(true);
                showToast('批量删除成功');
            } else {
                showToast('批量删除失败');
            }
        }).catch(() => showToast('批量删除失败'));
    }

    function bindMessageEvents() {
        if (!msgBox) return;
        msgBox.querySelectorAll('input[type="checkbox"]').forEach(el => {
            el.addEventListener('change', updateBatchCount);
        });
        msgBox.querySelectorAll('.msg-check').forEach(el => {
            el.style.visibility = batchMode ? 'visible' : 'hidden';
        });
        updateBatchCount();
    }

    function loadMessages(forceScroll = false) {
        if (!msgBox) return;
        const wasAtBottom = msgBox.scrollHeight - msgBox.scrollTop - msgBox.clientHeight < 80;
        const checked = new Set(selectedIds());
        fetch('chat.php?card=' + encodeURIComponent(currentCard) + '&ajax=1')
            .then(res => res.text())
            .then(html => {
                msgBox.innerHTML = html;
                bindMessageEvents();
                if (batchMode) {
                    msgBox.querySelectorAll('input[type="checkbox"]').forEach(el => {
                        if (checked.has(el.value)) el.checked = true;
                    });
                    updateBatchCount();
                }
                if (forceScroll || wasAtBottom) msgBox.scrollTop = msgBox.scrollHeight;
            })
            .catch(() => {});
    }

    bindMessageEvents();

    <?php if ($currentCard): ?>
    setInterval(() => loadMessages(false), 4000);
    <?php endif; ?>
</script>
</body>
</html>
