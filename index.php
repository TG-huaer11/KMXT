<?php
ob_start();

require_once __DIR__ . '/common.php';

// ===================== 处理兑换请求 =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['card_key'])) {
    if (ob_get_length()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');

    try {
        // 1. 清理与严格验证
        $cardKey = trim($_POST['card_key'] ?? '');
        $cardKey = strtoupper($cardKey);
        $cardKey = preg_replace('/\s+/', '', $cardKey); // 去空格

        if ($cardKey === '') {
            throw new Exception('请输入卡密');
        }

        // 长度限制（防止超长导致数据库截断错误）
        if (strlen($cardKey) < 6 || strlen($cardKey) > 32) {
            throw new Exception('卡密长度不正确');
        }

        // 只允许数字和字母（防止注入和乱码）
        if (!preg_match('/^[A-Z0-9]+$/', $cardKey)) {
            throw new Exception('卡密格式错误，只能包含数字和字母');
        }

        // 2. 限流（正确调用方式）
        if (!checkRateLimit($pdo)) {
            throw new Exception('操作过于频繁，请稍后再试');
        }

        // 3. 获取自定义公告
        $customNotice = '当前无法处理，请联系客服。';
        try {
            $row = $pdo->query("SELECT value FROM settings WHERE name = 'out_of_stock_notice'")->fetchColumn();
            if ($row) $customNotice = $row;
        } catch (Exception $e) {}

        $pdo->beginTransaction();

        // 查询卡密
        $stmt = $pdo->prepare("SELECT * FROM cards WHERE card_key = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$cardKey]);
        $card = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$card) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            writeLog($pdo, $cardKey, 'not_found', '卡密不存在');
            throw new Exception('CARD_NOT_FOUND');
        }

        if ($card['status'] == 2) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            writeLog($pdo, $cardKey, 'banned', '卡密已被封禁，禁止兑换/查看');
            throw new Exception('CARD_BANNED');
        }

        // 已使用且查看次数达到上限
        if ($card['status'] == 1 && intval($card['view_count']) >= 3) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            writeLog($pdo, $cardKey, 'view_limit', '达到查看上限');
            throw new Exception('VIEW_LIMIT');
        }

        // 已使用 → 返回已有 API
        if ($card['status'] == 1 && !empty($card['used_api_id'])) {
            $stmt = $pdo->prepare("SELECT * FROM apis WHERE id = ?");
            $stmt->execute([$card['used_api_id']]);
            $api = $stmt->fetch(PDO::FETCH_ASSOC);

            $pdo->prepare("UPDATE cards SET view_count = view_count + 1 WHERE id = ?")->execute([$card['id']]);
            $pdo->commit();

            echo json_encode([
                'code' => 1,
                'msg'  => '查询成功',
                'data' => [
                    'country'  => $card['country'],
                    'year'     => $card['year'],
                    'api'      => $api['api_link'] ?? '',
                    'view'     => intval($card['view_count']) + 1,
                    'max_view' => 3
                ]
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 未使用 → FIFO 取最早入库的 API
        $stmt = $pdo->prepare("SELECT * FROM apis WHERE country = ? AND year = ? AND status = 0 ORDER BY inbound_time ASC LIMIT 1 FOR UPDATE");
        $stmt->execute([$card['country'], $card['year']]);
        $api = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$api) {
            $pdo->rollBack();
            writeLog($pdo, $cardKey, 'out_of_stock', '库存不足');
            throw new Exception('OUT_OF_STOCK');
        }

        // 绑定
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE cards SET status = 1, used_api_id = ?, used_time = ?, view_count = 1 WHERE id = ?")
            ->execute([$api['id'], $now, $card['id']]);

        $outRemark = ($card['remark'] ?: $cardKey);
        $pdo->prepare("UPDATE apis SET status = 1, bound_card_id = ?, used_time = ?, remark = ? WHERE id = ?")
            ->execute([$card['id'], $now, $outRemark, $api['id']]);

        $pdo->commit();

        $renamed = false;
        try {
            $renamed = renameTgFolderByApi($api['api_link'], $outRemark);
        } catch (Throwable $ignore) {
            $renamed = false;
        }
        writeLog($pdo, $cardKey, 'success', $renamed ? '兑换成功，已关联文件夹' : '兑换成功');

        echo json_encode([
            'code' => 1,
            'msg'  => '兑换成功',
            'data' => [
                'country'  => $card['country'],
                'year'     => $card['year'],
                'api'      => $api['api_link'],
                'view'     => 1,
                'max_view' => 3
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit;

    } catch (Exception $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $msg = $e->getMessage();
        $titleMap = [
            'CARD_NOT_FOUND' => '卡密不存在',
            'CARD_BANNED'    => '该卡密已被封禁，无法兑换或查看',
            'OUT_OF_STOCK'   => '暂时缺货',
            'VIEW_LIMIT'     => '已达到最大查看次数（3次）',
            '请输入卡密' => '请输入卡密',
            '卡密长度不正确' => '卡密长度不正确',
            '卡密格式错误，只能包含数字和字母' => '卡密格式错误，只能包含数字和字母',
            '操作过于频繁，请稍后再试' => '操作过于频繁，请稍后再试',
        ];

        echo json_encode([
            'code'   => 0,
            'msg'    => $titleMap[$msg] ?? '系统繁忙，请稍后再试',
            'notice' => $customNotice ?? '当前无法处理，请联系客服。'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ===================== 正常页面输出 =====================
if (ob_get_length()) ob_end_clean();

$urgentNotice = '';
try {
    $urgentNotice = $pdo->query("SELECT value FROM settings WHERE name = 'urgent_notice'")->fetchColumn() ?: '';
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>API 卡密兑换</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif;
            background: linear-gradient(135deg, #f5f7fa 0%, #e4edf9 100%);
            min-height: 100vh;
            padding: 20px 12px;
            color: #333;
        }
        .container { max-width: 480px; margin: 0 auto; }
        h1 { text-align: center; font-size: 24px; margin: 20px 0 24px; color: #1a1a1a; font-weight: 600; }
        .notice-box {
            background: #fff1f0; border: 1px solid #ffa39e; color: #cf1322;
            border-radius: 12px; padding: 16px 18px; margin-bottom: 24px;
            line-height: 1.8; font-size: 14px; white-space: pre-wrap;
        }
        .card {
            background: #fff; border-radius: 16px; padding: 28px 22px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.06);
        }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-size: 15px; font-weight: 500; }
        .form-group input {
            width: 100%; padding: 14px 16px; border: 1px solid #d9d9d9;
            border-radius: 10px; font-size: 16px;
        }
        .form-group input:focus {
            outline: none; border-color: #1890ff;
            box-shadow: 0 0 0 3px rgba(24,144,255,0.1);
        }
        .btn {
            width: 100%; padding: 15px;
            background: linear-gradient(90deg, #1890ff, #36cfc9);
            color: #fff; border: none; border-radius: 10px;
            font-size: 16px; font-weight: 500; cursor: pointer;
        }
        .result {
            margin-top: 24px; border-radius: 12px; padding: 18px; display: none;
        }
        .result.success { background: #f6ffed; border: 1px solid #b7eb8f; }
        .result.error { background: #fff2f0; border: 1px solid #ffccc7; }
        .result-title { font-size: 16px; font-weight: 600; margin-bottom: 12px; }
        .result.success .result-title { color: #389e0d; }
        .result.error .result-title { color: #cf1322; }
        .info-row { margin: 8px 0; font-size: 14px; line-height: 1.6; }
        .api-box {
            background: #fff; border: 1px solid #d9d9d9; border-radius: 8px;
            padding: 12px; margin: 12px 0; word-break: break-all;
            font-size: 13px; line-height: 1.5;
        }
        .copy-btn {
            display: inline-block; margin-top: 10px; padding: 8px 18px;
            background: #1890ff; color: #fff; border: none;
            border-radius: 6px; font-size: 13px; cursor: pointer;
        }
        .notice {
            margin-top: 12px; padding: 12px; background: #fffbe6;
            border: 1px solid #ffe58f; border-radius: 8px;
            font-size: 13px; line-height: 1.7; white-space: pre-wrap; color: #ad6800;
        }
        .links { text-align: center; margin-top: 28px; font-size: 14px; }
        .links a { color: #1890ff; text-decoration: none; margin: 0 10px; }
    </style>
</head>
<body>
<div class="container">
    <h1>API 卡密兑换</h1>

    <?php if (!empty(trim($urgentNotice))): ?>
        <div class="notice-box"><?= nl2br(htmlspecialchars($urgentNotice)) ?></div>
    <?php endif; ?>

    <div class="card">
        <form id="redeemForm">
            <div class="form-group">
                <label>请输入卡密</label>
                <input type="text" id="cardKey" name="card_key" 
                       placeholder="请输入卡密（仅数字和字母）" 
                       maxlength="32" autocomplete="off" required>
            </div>
            <button type="submit" class="btn" id="submitBtn">立即兑换 / 查看</button>
        </form>

        <div class="result" id="result"></div>
    </div>

    <div class="links">
        <a href="chat.php">💬 联系客服（需卡密验证）</a>
    </div>
</div>

<script>
document.getElementById('redeemForm').addEventListener('submit', function(e) {
    e.preventDefault();

    let key = document.getElementById('cardKey').value.trim().toUpperCase();
    key = key.replace(/[^A-Z0-9]/g, '');
    document.getElementById('cardKey').value = key;

    if (key.length < 6 || key.length > 32) {
        showResult(false, '卡密长度不正确');
        return;
    }

    const btn = document.getElementById('submitBtn');
    btn.disabled = true;
    btn.innerText = '处理中...';

    const formData = new FormData();
    formData.append('card_key', key);

    fetch('index.php', {
        method: 'POST',
        body: formData
    })
    .then(async res => {
        const text = await res.text();
        try {
            return JSON.parse(text);
        } catch (e) {
            console.error('返回内容不是JSON:', text);
            throw new Error('服务器返回异常，请截图给管理员\n\n' + text.substring(0, 300));
        }
    })
    .then(data => {
        btn.disabled = false;
        btn.innerText = '立即兑换 / 查看';

        if (data.code === 1) {
            showResult(true, data.msg, data.data);
        } else {
            showResult(false, data.msg, null, data.notice);
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerText = '立即兑换 / 查看';
        showResult(false, err.message || '网络错误，请稍后重试');
    });
});

function showResult(success, msg, data, notice) {
    const resultDiv = document.getElementById('result');
    resultDiv.style.display = 'block';
    resultDiv.className = 'result ' + (success ? 'success' : 'error');
    resultDiv.textContent = '';

    const title = document.createElement('div');
    title.className = 'result-title';
    title.textContent = (success ? '✅ ' : '❌ ') + (msg || '');
    resultDiv.appendChild(title);

    if (success && data) {
        [
            ['国家：', data.country],
            ['年份：', data.year],
            ['查看次数：', (data.view ?? '') + ' / ' + (data.max_view ?? '')]
        ].forEach(function(pair) {
            const row = document.createElement('div');
            row.className = 'info-row';
            const strong = document.createElement('strong');
            strong.textContent = pair[0];
            row.appendChild(strong);
            row.appendChild(document.createTextNode(pair[1] == null ? '' : String(pair[1])));
            resultDiv.appendChild(row);
        });

        const api = document.createElement('div');
        api.className = 'api-box';
        api.id = 'apiContent';
        api.textContent = data.api || '';
        resultDiv.appendChild(api);

        const btn = document.createElement('button');
        btn.className = 'copy-btn';
        btn.type = 'button';
        btn.textContent = '复制 API';
        btn.onclick = copyApi;
        resultDiv.appendChild(btn);
    } else if (notice) {
        const n = document.createElement('div');
        n.className = 'notice';
        n.style.whiteSpace = 'pre-wrap';
        n.textContent = notice;
        resultDiv.appendChild(n);
    }
}

function copyApi() {
    const text = document.getElementById('apiContent').innerText;
    navigator.clipboard.writeText(text).then(() => {
        alert('API 已复制');
    }).catch(() => {
        const input = document.createElement('textarea');
        input.value = text;
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        document.body.removeChild(input);
        alert('API 已复制');
    });
}
</script>
</body>
</html>