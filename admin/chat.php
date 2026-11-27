<?php
require_once __DIR__ . '/../common.php';
requireAdmin();

$currentCard = trim($_GET['card'] ?? '');
$unreadChat = $pdo->query("SELECT COUNT(*) FROM chat_messages WHERE from_type = 0 AND is_read = 0")->fetchColumn();

// ===================== 清除会话记录 =====================
if (isset($_GET['clear']) && $currentCard) {
    // 删除服务器上的图片文件
    $stmt = $pdo->prepare("SELECT image FROM chat_messages WHERE card_key = ? AND image IS NOT NULL");
    $stmt->execute([$currentCard]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $img) {
        $file = __DIR__ . '/../' . $img;
        if ($img && is_file($file)) {
            @unlink($file);
        }
    }
    // 删除数据库记录
    $pdo->prepare("DELETE FROM chat_messages WHERE card_key = ?")->execute([$currentCard]);
    
    header('Location: chat.php?msg=cleared');
    exit;
}

// 回复消息
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reply') {
    checkCsrf();
    $cardKey = trim($_POST['card_key']);
    $content = trim($_POST['content'] ?? '');
    $imagePath = null;

    if (!empty($_FILES['image']['name'])) {
        $file = $_FILES['image'];
        $allow = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (in_array($file['type'], $allow) && $file['size'] < 5 * 1024 * 1024) {
            $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
            $newName = date('YmdHis') . '_' . uniqid() . '.' . $ext;
            $dir = __DIR__ . '/../uploads/chat/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            if (move_uploaded_file($file['tmp_name'], $dir . $newName)) {
                $imagePath = 'uploads/chat/' . $newName;
            }
        }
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
        echo '<div class="msg ' . $class . '">';
        echo '<div class="bubble">';
        if ($m['content']) echo nl2br(htmlspecialchars($m['content']));
        if ($m['image']) echo '<img src="../' . htmlspecialchars($m['image']) . '" onclick="window.open(this.src)">';
        echo '</div>';
        echo '<div class="time">' . date('m-d H:i', strtotime($m['created_at'])) . '</div>';
        echo '</div>';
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
        .chat-header { background: #fff; padding: 12px 16px; border-bottom: 1px solid #eee; font-weight: 500; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center; }
        .messages { flex: 1; overflow-y: auto; padding: 16px; }
        .msg { margin-bottom: 16px; display: flex; flex-direction: column; }
        .msg.user { align-items: flex-start; }
        .msg.admin { align-items: flex-end; }
        .bubble {
            display: inline-block; max-width: 75%; padding: 10px 14px; border-radius: 12px;
            line-height: 1.6; font-size: 14px; word-wrap: break-word; word-break: break-word;
            white-space: normal; text-align: left;
        }
        .msg.user .bubble { background: #fff; border: 1px solid #e8e8e8; border-bottom-left-radius: 4px; }
        .msg.admin .bubble { background: #1890ff; color: #fff; border-bottom-right-radius: 4px; }
        .bubble img { max-width: 200px; max-height: 200px; border-radius: 6px; margin-top: 6px; display: block; cursor: pointer; }
        .time { font-size: 11px; color: #999; margin-top: 4px; }
        .reply-area { background: #fff; padding: 12px; border-top: 1px solid #eee; flex-shrink: 0; }
        .reply-area textarea { width: 100%; height: 70px; padding: 10px; border: 1px solid #d9d9d9; border-radius: 6px; resize: none; font-size: 14px; margin-bottom: 8px; }
        .reply-actions { display: flex; gap: 10px; }
        .reply-actions button { padding: 8px 18px; background: #1890ff; color: #fff; border: none; border-radius: 6px; cursor: pointer; }
        .btn-img { background: #52c41a !important; }
        .empty { text-align: center; color: #999; padding: 80px 0; }
        .back-btn { display: none; color: #1890ff; cursor: pointer; margin-right: 12px; }
        .clear-btn { color: #ff4d4f; font-size: 13px; text-decoration: none; }
        .clear-btn:hover { text-decoration: underline; }
        @media (max-width: 768px) {
            .sidebar { position: absolute; left: 0; top: 48px; bottom: 0; width: 100%; z-index: 20; display: <?= $currentCard ? 'none' : 'block' ?>; }
            .chat-panel { display: <?= $currentCard ? 'flex' : 'none' ?>; }
            .back-btn { display: inline; }
            .bubble { max-width: 85%; }
        }
    </style>
</head>
<body>
<div class="header">
    <div>
        <span class="back-btn" onclick="location.href='chat.php'">← 返回</span>
        客服聊天管理
    </div>
    <div>
        <a href="index.php">首页</a>
        <a href="cards.php">卡密</a>
        <a href="apis.php">API</a>
        <a href="chat.php">客服聊天<?php if ($unreadChat > 0): ?><span class="chat-dot"></span><?php endif; ?></a>
        <a href="logout.php">退出</a>
    </div>
</div>

<div class="main">
    <!-- 左侧会话列表 -->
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

    <!-- 右侧聊天内容 -->
    <div class="chat-panel">
        <?php if (!$currentCard): ?>
            <div class="empty">请从左侧选择一个会话</div>
        <?php else: ?>
            <div class="chat-header">
                <div>当前卡密：<?= htmlspecialchars($currentCard) ?></div>
                <a href="?card=<?= urlencode($currentCard) ?>&clear=1"
                   class="clear-btn"
                   onclick="return confirm('确定要清除此会话的所有聊天记录吗？\n图片文件也会一并删除，此操作不可恢复！');">
                    清除此会话记录
                </a>
            </div>

            <div class="messages" id="messages">
                <?php foreach ($messages as $m): ?>
                    <div class="msg <?= $m['from_type'] == 0 ? 'user' : 'admin' ?>">
                        <div class="bubble">
                            <?php if ($m['content']): ?>
                                <?= nl2br(htmlspecialchars($m['content'])) ?>
                            <?php endif; ?>
                            <?php if ($m['image']): ?>
                                <img src="../<?= htmlspecialchars($m['image']) ?>" onclick="window.open(this.src)">
                            <?php endif; ?>
                        </div>
                        <div class="time"><?= date('m-d H:i', strtotime($m['created_at'])) ?></div>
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

<script>
    const msgBox = document.getElementById('messages');
    if (msgBox) msgBox.scrollTop = msgBox.scrollHeight;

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
        fetch('chat.php?card=<?= urlencode($currentCard) ?>', {
            method: 'POST',
            body: formData,
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(() => {
            document.getElementById('content').value = '';
            document.getElementById('imageInput').value = '';
            loadMessages(true);
        });
    }

    function loadMessages(forceScroll = false) {
        if (!msgBox) return;
        const wasAtBottom = msgBox.scrollHeight - msgBox.scrollTop - msgBox.clientHeight < 80;
        fetch('chat.php?card=<?= urlencode($currentCard) ?>&ajax=1')
            .then(res => res.text())
            .then(html => {
                msgBox.innerHTML = html;
                if (forceScroll || wasAtBottom) msgBox.scrollTop = msgBox.scrollHeight;
            });
    }

    <?php if ($currentCard): ?>
    setInterval(loadMessages, 5000);
    <?php endif; ?>
</script>
</body>
</html>