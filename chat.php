<?php
require_once __DIR__ . '/common.php';

function chatText($text) {
    $safe = htmlspecialchars((string)$text, ENT_QUOTES);
    $linked = preg_replace(
        '~(https?://[^\s<]+)~i',
        '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>',
        $safe
    );
    return nl2br($linked);
}

if (isset($_GET['logout'])) {
    unset($_SESSION['chat_card_key']);
    header('Location: chat.php');
    exit;
}

$error = '';
$cardKey = $_SESSION['chat_card_key'] ?? '';

// 验证卡密
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['card_key'])) {
    $inputKey = trim(strtoupper($_POST['card_key']));
    if (!checkRateLimit($pdo)) {
        $error = '操作过于频繁，请稍后再试';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM cards WHERE card_key = ?");
        $stmt->execute([$inputKey]);
        $card = $stmt->fetch();

        if (!$card) {
            writeLog($pdo, $inputKey, 'chat_fail', '客服验证失败');
            $error = '卡密不存在';
        } elseif ($card['status'] == 2) {
            writeLog($pdo, $inputKey, 'chat_fail', '封禁卡密尝试进入客服');
            $error = '该卡密已被禁用';
        } else {
            session_regenerate_id(true);
            $_SESSION['chat_card_key'] = $inputKey;
            header('Location: chat.php');
            exit;
        }
    }
}

$isLogged = !empty($cardKey);
$quickItems = [];
if ($isLogged) {
    $quickRaw = $pdo->query("SELECT value FROM settings WHERE name = 'chat_quick_replies'")->fetchColumn();
    $decoded = json_decode($quickRaw ?: '[]', true);
    if (is_array($decoded)) {
        foreach ($decoded as $item) {
            $name = trim((string)($item['name'] ?? ''));
            $content = trim((string)($item['content'] ?? ''));
            if ($name !== '' && $content !== '') {
                $quickItems[] = ['name' => $name, 'content' => $content];
            }
        }
    }
}

// 常用入口点击回复
if ($isLogged && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'quick') {
    $flood = $pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE card_key = ? AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)");
    $flood->execute([$cardKey]);
    if ((int)$flood->fetchColumn() >= 20) {
        header('HTTP/1.1 429 Too Many Requests');
        exit('too many');
    }
    $idx = (int)($_POST['index'] ?? -1);
    if (isset($quickItems[$idx])) {
        $pdo->prepare("INSERT INTO chat_messages (card_key, from_type, content, image) VALUES (?, 0, ?, NULL)")
            ->execute([$cardKey, $quickItems[$idx]['name']]);
        $pdo->prepare("INSERT INTO chat_messages (card_key, from_type, content, image) VALUES (?, 1, ?, NULL)")
            ->execute([$cardKey, $quickItems[$idx]['content']]);
    }
    exit('ok');
}

// 发送消息 + 自动回复
if ($isLogged && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send') {
    $content = trim($_POST['content'] ?? '');
    $imagePath = null;

    $flood = $pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE card_key = ? AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)");
    $flood->execute([$cardKey]);
    if ((int)$flood->fetchColumn() >= 20) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            header('HTTP/1.1 429 Too Many Requests');
            exit('too many');
        }
        header('Location: chat.php');
        exit;
    }

    if (!empty($_FILES['image']['name'])) {
        $imagePath = saveChatImage($_FILES['image']);
    }

    if ($content !== '' || $imagePath) {
        // 插入用户消息
        $stmt = $pdo->prepare("INSERT INTO chat_messages (card_key, from_type, content, image) VALUES (?, 0, ?, ?)");
        $stmt->execute([$cardKey, $content ?: null, $imagePath]);

        // 自动回复
        $autoEnabled = $pdo->query("SELECT value FROM settings WHERE name = 'auto_reply_enabled'")->fetchColumn();
        if ($autoEnabled == '1') {
            $autoContent = $pdo->query("SELECT value FROM settings WHERE name = 'auto_reply_content'")->fetchColumn();
            if (!empty($autoContent)) {
                $pdo->prepare("INSERT INTO chat_messages (card_key, from_type, content, image) VALUES (?, 1, ?, NULL)")
                    ->execute([$cardKey, $autoContent]);
            }
        }
    }

    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        exit('ok');
    }
    header('Location: chat.php');
    exit;
}

// AJAX 获取消息
if ($isLogged && isset($_GET['ajax'])) {
    $stmt = $pdo->prepare("SELECT * FROM chat_messages WHERE card_key = ? ORDER BY id ASC LIMIT 300");
    $stmt->execute([$cardKey]);
    $messages = $stmt->fetchAll();
    
    foreach ($messages as $m) {
        $class = $m['from_type'] == 0 ? 'user' : 'admin';
        echo '<div class="msg ' . $class . '">';
        echo '<div class="bubble">';
        if ($m['content']) echo chatText($m['content']);
        if ($m['image']) echo '<img src="' . htmlspecialchars($m['image']) . '" onclick="window.open(this.src)">';
        echo '</div>';
        echo '<div class="time">' . date('m-d H:i', strtotime($m['created_at'])) . '</div>';
        echo '</div>';
    }
    exit;
}

// 正常加载消息
$messages = [];
if ($isLogged) {
    $stmt = $pdo->prepare("SELECT * FROM chat_messages WHERE card_key = ? ORDER BY id ASC LIMIT 300");
    $stmt->execute([$cardKey]);
    $messages = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>在线客服</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif;
            background: #f0f2f5;
            height: 100vh;
            height: 100dvh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .header {
            background: #001529;
            color: #fff;
            padding: 12px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
        }
        .header a { color: #fff; text-decoration: none; font-size: 14px; }

        .login-box {
            width: 92%;
            max-width: 400px;
            margin: 60px auto;
            background: #fff;
            padding: 30px 24px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
        }
        .login-box h2 { text-align: center; margin-bottom: 20px; font-size: 20px; }
        .login-box input {
            width: 100%;
            padding: 14px;
            border: 1px solid #d9d9d9;
            border-radius: 8px;
            font-size: 16px;
            margin-bottom: 16px;
        }
        .login-box button {
            width: 100%;
            padding: 14px;
            background: #1890ff;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 16px;
            cursor: pointer;
        }
        .error { color: #cf1322; text-align: center; margin-bottom: 12px; }

        .chat-container {
            flex: 1;
            display: flex;
            flex-direction: column;
            max-width: 800px;
            margin: 0 auto;
            width: 100%;
            background: #f5f5f5;
            overflow: hidden;
        }
        .messages {
            flex: 1;
            overflow-y: auto;
            padding: 16px;
            -webkit-overflow-scrolling: touch;
        }
        .msg {
            margin-bottom: 16px;
            display: flex;
            flex-direction: column;
        }
        .msg.user { align-items: flex-end; }
        .msg.admin { align-items: flex-start; }

        .bubble {
            display: inline-block;
            max-width: 80%;
            padding: 10px 14px;
            border-radius: 12px;
            line-height: 1.6;
            font-size: 15px;
            word-wrap: break-word;
            word-break: break-word;
            white-space: normal;
            text-align: left;
        }
        .msg.user .bubble {
            background: #1890ff;
            color: #fff;
            border-bottom-right-radius: 4px;
        }
        .msg.admin .bubble {
            background: #fff;
            border: 1px solid #e8e8e8;
            border-bottom-left-radius: 4px;
        }
        .bubble a {
            color: #1890ff;
            text-decoration: underline;
            word-break: break-all;
        }
        .msg.user .bubble a { color: #fff; }
            max-width: 220px;
            max-height: 220px;
            border-radius: 6px;
            margin-top: 6px;
            display: block;
            cursor: pointer;
        }
        .time {
            font-size: 11px;
            color: #999;
            margin-top: 4px;
        }

        .input-area {
            padding: 10px 12px;
            background: #fff;
            border-top: 1px solid #eee;
            display: flex;
            gap: 8px;
            align-items: flex-end;
            flex-shrink: 0;
        }
        .input-area textarea {
            flex: 1;
            height: 46px;
            max-height: 100px;
            padding: 10px;
            border: 1px solid #d9d9d9;
            border-radius: 8px;
            resize: none;
            font-size: 15px;
            line-height: 1.4;
        }
        .input-area .btns {
            display: flex;
            flex-direction: row;
            gap: 8px;
            flex-shrink: 0;
        }
        .input-area button {
            height: 46px;
            padding: 0 16px;
            background: #1890ff;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 14px;
            cursor: pointer;
            white-space: nowrap;
        }
        .btn-img { background: #1890ff !important; }
        .quick-bar {
            background: #fff;
            border-top: 1px solid #eee;
            padding: 8px 12px 0;
            display: flex;
            gap: 8px;
            overflow-x: auto;
            flex-shrink: 0;
        }
        .quick-btn {
            flex: 0 0 auto;
            padding: 6px 12px;
            background: #f0f7ff;
            color: #1890ff;
            border: 1px solid #91d5ff;
            border-radius: 16px;
            font-size: 13px;
            cursor: pointer;
            white-space: nowrap;
        }
        .quick-btn:active { background: #e6f7ff; }

        @media (max-width: 600px) {
            .bubble { max-width: 85%; }
        }
    </style>
</head>
<body>
<?php if (!$isLogged): ?>
    <div class="login-box">
        <h2>进入客服聊天</h2>
        <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="post">
            <input type="text" name="card_key" placeholder="请输入您的卡密" required autocomplete="off">
            <button type="submit">验证并进入</button>
        </form>
        <div style="text-align:center;margin-top:18px;">
            <a href="index.php" style="color:#999;font-size:13px;">返回兑换页面</a>
        </div>
    </div>
<?php else: ?>
    <div class="header">
        <div>客服聊天</div>
        <div><a href="?logout=1">退出</a></div>
    </div>

    <div class="chat-container">
        <div class="messages" id="messages">
            <?php foreach ($messages as $m): ?>
                <div class="msg <?= $m['from_type'] == 0 ? 'user' : 'admin' ?>">
                    <div class="bubble">
                        <?php if ($m['content']): ?>
                            <?= chatText($m['content']) ?>
                        <?php endif; ?>
                        <?php if ($m['image']): ?>
                            <img src="<?= htmlspecialchars($m['image']) ?>" onclick="window.open(this.src)">
                        <?php endif; ?>
                    </div>
                    <div class="time"><?= date('m-d H:i', strtotime($m['created_at'])) ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($quickItems): ?>
            <div class="quick-bar" id="quickBar">
                <?php foreach ($quickItems as $i => $item): ?>
                    <button type="button" class="quick-btn" data-index="<?= (int)$i ?>"><?= htmlspecialchars($item['name']) ?></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form class="input-area" method="post" enctype="multipart/form-data" id="sendForm">
            <input type="hidden" name="action" value="send">
            <textarea name="content" id="content"></textarea>
            <div class="btns">
                <input type="file" name="image" id="imageInput" accept="image/*" style="display:none">
                <button type="button" class="btn-img" onclick="document.getElementById('imageInput').click()">图片</button>
                <button type="submit">发送</button>
            </div>
        </form>
    </div>

    <script>
        const msgBox = document.getElementById('messages');
        msgBox.scrollTop = msgBox.scrollHeight;

        // 图片自动发送
        document.getElementById('imageInput').addEventListener('change', function() {
            if (this.files.length) submitForm();
        });

        // 表单提交
        document.getElementById('sendForm').addEventListener('submit', function(e) {
            e.preventDefault();
            submitForm();
        });

        // 回车发送
        document.getElementById('content').addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                submitForm();
            }
        });

        document.querySelectorAll('.quick-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                btn.disabled = true;
                const data = new FormData();
                data.append('action', 'quick');
                data.append('index', btn.dataset.index);
                fetch('chat.php', {
                    method: 'POST',
                    body: data,
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                }).then(() => {
                    loadMessages(true);
                }).finally(() => {
                    btn.disabled = false;
                });
            });
        });

        function submitForm() {
            const form = document.getElementById('sendForm');
            const content = document.getElementById('content').value.trim();
            const hasImage = document.getElementById('imageInput').files.length > 0;
            if (!content && !hasImage) return;

            const formData = new FormData(form);
            fetch('chat.php', {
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
            const wasAtBottom = msgBox.scrollHeight - msgBox.scrollTop - msgBox.clientHeight < 50;
            fetch('chat.php?ajax=1')
                .then(res => res.text())
                .then(html => {
                    msgBox.innerHTML = html;
                    if (forceScroll || wasAtBottom) {
                        msgBox.scrollTop = msgBox.scrollHeight;
                    }
                });
        }

        // 每5秒静默刷新
        setInterval(loadMessages, 5000);
    </script>
<?php endif; ?>
</body>
</html>


