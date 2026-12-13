<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

// ハートビート有効期限（秒）
const LOCK_TTL_SECONDS = 15;

try {
    $input = json_decode((string)file_get_contents('php://input'), true) ?? $_POST;
    $action = $input['action'] ?? ($_GET['action'] ?? 'acquire');
    $screen = trim((string)($input['screen'] ?? ($_GET['screen'] ?? '')));
    $tabId = trim((string)($input['tab_id'] ?? ($_GET['tab_id'] ?? '')));
    $forceTakeover = (bool)($input['force'] ?? false);

    if (!in_array($screen, ['admin', 'shoot_power', 'win_streak'], true)) {
        jsonResponse(false, ['error' => '不正な画面種別です。'], 400);
    }
    if ($tabId === '') {
        jsonResponse(false, ['error' => 'tab_id が指定されていません。'], 400);
    }

    $clientIp = getClientIp();
    $lock = acquireLock('screen_sessions');
    try {
        $stateFile = LOCKS_DIR . DIRECTORY_SEPARATOR . 'active_screens.json';
        $sessions = [];
        if (file_exists($stateFile)) {
            $decoded = json_decode((string)file_get_contents($stateFile), true);
            if (is_array($decoded)) {
                $sessions = $decoded;
            }
        }

        $now = time();
        // 期限切れセッション掃除
        foreach ($sessions as $k => $info) {
            if (($now - (int)($info['last_seen'] ?? 0)) > LOCK_TTL_SECONDS) {
                unset($sessions[$k]);
            }
        }

        // キー設計:
        // admin -> 全クライアントで1つのみ ("admin")
        // shoot_power / win_streak -> クライアントIP単位 ("shoot_power:192.168.x.x")
        $sessionKey = ($screen === 'admin') ? 'admin' : ($screen . ':' . $clientIp);

        if ($action === 'release') {
            if (isset($sessions[$sessionKey]) && ($sessions[$sessionKey]['tab_id'] ?? '') === $tabId) {
                unset($sessions[$sessionKey]);
                file_put_contents($stateFile, json_encode($sessions, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            }
            jsonResponse(true, ['released' => true, 'client_ip' => $clientIp]);
        }

        $existing = $sessions[$sessionKey] ?? null;
        if ($existing !== null && ($existing['tab_id'] ?? '') !== $tabId && !$forceTakeover) {
            file_put_contents($stateFile, json_encode($sessions, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $msg = ($screen === 'admin')
                ? "総合管理画面は既に別のタブまたは端末（IP: {$existing['client_ip']}）で開かれています。"
                : "この端末（IP: {$clientIp}）では既に同じ入力画面が開かれています。別端末（別IP）からのアクセスは同時に許可されます。";
            jsonResponse(false, [
                'locked_by_other' => true,
                'client_ip' => $clientIp,
                'holder_ip' => $existing['client_ip'] ?? '',
                'error' => $msg
            ], 409);
        }

        $sessions[$sessionKey] = [
            'screen' => $screen,
            'tab_id' => $tabId,
            'client_ip' => $clientIp,
            'last_seen' => $now
        ];
        file_put_contents($stateFile, json_encode($sessions, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        jsonResponse(true, [
            'acquired' => true,
            'screen' => $screen,
            'client_ip' => $clientIp,
            'session_key' => $sessionKey
        ]);
    } finally {
        releaseLock($lock);
    }
} catch (Throwable $e) {
    jsonResponse(false, ['error' => $e->getMessage()], 500);
}
