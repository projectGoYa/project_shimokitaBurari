<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = json_decode((string)file_get_contents('php://input'), true) ?? $_POST;
$action = $_GET['action'] ?? ($input['action'] ?? 'list');
$eventId = trim((string)($_GET['event_id'] ?? ($input['event_id'] ?? '')));
$clientIp = getClientIp();

function normalizeShootPowerRow(array $r): array {
    if (!array_key_exists('is_deleted', $r) || trim((string)$r['is_deleted']) === '') {
        $r['is_deleted'] = 'false';
    }
    if (!array_key_exists('deleted_at', $r)) {
        $r['deleted_at'] = '';
    }
    return $r;
}

try {
    if ($eventId === '') {
        $curr = getCurrentEvent();
        $eventId = $curr['event_id'] ?? '';
    }
    if ($eventId === '') {
        jsonResponse(false, ['error' => '対象イベントが選択されていません。'], 400);
    }

    $csvFile = eventCsvPath($eventId, 'shoot_power.csv');

    if ($method === 'GET' && $action === 'list') {
        $rows = array_map('normalizeShootPowerRow', readCsvValidated($csvFile, 'shoot_power'));
        $includeDeleted = (($_GET['include_deleted'] ?? '0') === '1');
        $activeRows = array_values(array_filter($rows, static fn($r) => $r['is_deleted'] === 'false'));

        $completed = array_values(array_filter($activeRows, static fn($r) => $r['status'] === 'completed'));
        $inProgressAll = array_values(array_filter($activeRows, static fn($r) => $r['status'] === 'in_progress'));
        $myInProgress = array_values(array_filter($inProgressAll, static fn($r) => $r['client_ip'] === $clientIp));

        $exactConfig = getExactTargets($eventId);
        $exactTargets = $exactConfig['targets'];
        $exactPrizeName = $exactConfig['prize_name'];
        $exactPrizes = $exactConfig['prizes'];
        $exactMatches = findExactMatches($activeRows, $exactConfig);
        $rankingGroups = buildGroupedRanking($completed, 'max_value');

        $listRows = $includeDeleted ? $rows : $activeRows;

        jsonResponse(true, [
            'event_id' => $eventId,
            'client_ip' => $clientIp,
            'records' => array_reverse($listRows),
            'in_progress_all' => $inProgressAll,
            'my_in_progress' => $myInProgress[0] ?? null,
            'ranking_groups' => $rankingGroups,
            'exact_prize_name' => $exactPrizeName,
            'exact_targets' => $exactTargets,
            'exact_prizes' => $exactPrizes,
            'exact_matches' => $exactMatches,
            'activity' => getEventActivityMeta($eventId)
        ]);
    }

    $ev = getEventById($eventId);
    if ($ev === null) {
        jsonResponse(false, ['error' => 'イベントが存在しません。'], 404);
    }
    $reeditMode = (bool)($input['reedit_mode'] ?? false);
    if ($ev['status'] === 'finished' && !$reeditMode) {
        jsonResponse(false, ['error' => '終了済みイベントの変更には再編集モードが必要です。'], 403);
    }

    if ($action === 'set_exact_targets') {
        $lock = acquireLock("evt_{$eventId}_exact_targets");
        try {
            $rawPrizes = $input['prizes'] ?? null;
            if ($rawPrizes !== null) {
                if (!is_array($rawPrizes)) {
                    jsonResponse(false, ['error' => '賞の設定形式が不正です。'], 400);
                }
                if (count($rawPrizes) > 5) {
                    jsonResponse(false, ['error' => '賞は最大5個まで設定できます。'], 400);
                }
                $savedConfig = saveExactTargets($eventId, [], 'ピッタリ', $rawPrizes);
            } else {
                $rawTargets = $input['targets'] ?? [];
                if (!is_array($rawTargets)) {
                    jsonResponse(false, ['error' => 'ピッタリ賞の指定形式が不正です。'], 400);
                }
                $prizeName = trim((string)($input['prize_name'] ?? 'ピッタリ'));
                $savedConfig = saveExactTargets($eventId, $rawTargets, $prizeName);
            }
            $spRows = array_map('normalizeShootPowerRow', readCsvValidated($csvFile, 'shoot_power'));
            $activeRows = array_values(array_filter($spRows, static fn($r) => $r['is_deleted'] === 'false'));
            $exactMatches = findExactMatches($activeRows, $savedConfig);

            jsonResponse(true, [
                'exact_prize_name' => $savedConfig['prize_name'],
                'exact_targets' => $savedConfig['targets'],
                'exact_prizes' => $savedConfig['prizes'],
                'exact_matches' => $exactMatches,
                'activity' => getEventActivityMeta($eventId)
            ]);
        } finally {
            releaseLock($lock);
        }
    }

    $lock = acquireLock("evt_{$eventId}_shoot_power");
    try {
        $rows = array_map('normalizeShootPowerRow', readCsvValidated($csvFile, 'shoot_power'));
        $now = nowIso();

        switch ($action) {
            case 'start': {
                foreach ($rows as $r) {
                    if ($r['is_deleted'] === 'false' && $r['status'] === 'in_progress' && $r['client_ip'] === $clientIp) {
                        jsonResponse(false, [
                            'error' => "この端末（IP: {$clientIp}）には未確定の測定データ（{$r['entry_id']}）が残っています。先に復旧操作（再開・確定・取消・削除）を行ってください。"
                        ], 409);
                    }
                }

                $pid = trim((string)($input['participant_id'] ?? ''));
                $pRows = readCsvValidated(eventCsvPath($eventId, 'participants.csv'), 'participants');
                $participant = null;
                foreach ($pRows as $p) {
                    if ($p['participant_id'] === $pid && $p['is_deleted'] === 'false') {
                        $participant = $p;
                        break;
                    }
                }
                if ($participant === null) {
                    jsonResponse(false, ['error' => '有効な参加者を選択してください。'], 400);
                }

                $newRow = [
                    'entry_id'         => nextSequentialId($rows, 'entry_id', 'sp_'),
                    'participant_id'   => $participant['participant_id'],
                    'entry_number'     => $participant['entry_number'],
                    'participant_name' => $participant['name'],
                    'session_id'       => nextSequentialId($rows, 'session_id', 'sess_'),
                    'client_ip'        => $clientIp,
                    'status'           => 'in_progress',
                    'shot1_value'      => '',
                    'shot1_at'         => '',
                    'shot2_value'      => '',
                    'shot2_at'         => '',
                    'shot3_value'      => '',
                    'shot3_at'         => '',
                    'attempt_count'    => '0',
                    'max_value'        => '',
                    'started_at'       => $now,
                    'completed_at'     => '',
                    'updated_at'       => $now,
                    'is_deleted'       => 'false',
                    'deleted_at'       => ''
                ];

                $rows[] = $newRow;
                writeCsvAtomic($csvFile, 'shoot_power', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $newRow, 'activity' => getEventActivityMeta($eventId)]);
            }

            case 'record_shot': {
                $entryId = trim((string)($input['entry_id'] ?? ''));
                $shotValRaw = trim((string)($input['value'] ?? ''));
                if (!preg_match('/^\d+$/', $shotValRaw)) {
                    jsonResponse(false, ['error' => '測定値は半角整数で入力してください。'], 400);
                }
                $shotVal = (int)$shotValRaw;
                if ($shotVal <= 0) {
                    jsonResponse(false, ['error' => '測定値は1以上の整数を指定してください。'], 400);
                }

                $updated = null;
                foreach ($rows as &$r) {
                    if ($r['entry_id'] === $entryId) {
                        if ($r['is_deleted'] === 'true') {
                            jsonResponse(false, ['error' => '削除済みの測定記録は更新できません。'], 409);
                        }
                        if ($r['status'] !== 'in_progress') {
                            jsonResponse(false, ['error' => 'この記録は測定中ではありません。'], 409);
                        }
                        $count = (int)$r['attempt_count'];
                        if ($count >= 3) {
                            jsonResponse(false, ['error' => '既に3回測定済みです。記録を確定してください。'], 409);
                        }
                        $nextShot = $count + 1;
                        $r["shot{$nextShot}_value"] = (string)$shotVal;
                        $r["shot{$nextShot}_at"] = $now;
                        $r['attempt_count'] = (string)$nextShot;

                        $vals = [];
                        for ($i = 1; $i <= $nextShot; $i++) {
                            if ($r["shot{$i}_value"] !== '') {
                                $vals[] = (int)$r["shot{$i}_value"];
                            }
                        }
                        $r['max_value'] = (string)max($vals);
                        $r['updated_at'] = $now;
                        $updated = $r;
                        break;
                    }
                }
                unset($r);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象の測定記録が見つかりません。'], 404);
                }

                writeCsvAtomic($csvFile, 'shoot_power', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $updated, 'activity' => getEventActivityMeta($eventId)]);
            }

            case 'complete': {
                $entryId = trim((string)($input['entry_id'] ?? ''));
                $updated = null;
                foreach ($rows as &$r) {
                    if ($r['entry_id'] === $entryId) {
                        if ($r['is_deleted'] === 'true') {
                            jsonResponse(false, ['error' => '削除済みの測定記録は確定できません。'], 409);
                        }
                        if ($r['status'] !== 'in_progress') {
                            jsonResponse(false, ['error' => '既に確定または取消済みの記録です。'], 409);
                        }
                        $count = (int)$r['attempt_count'];
                        if ($count < 1) {
                            jsonResponse(false, ['error' => '1回も測定されていないため確定できません。取消または削除を選択してください。'], 400);
                        }
                        $vals = [];
                        for ($i = 1; $i <= 3; $i++) {
                            if ($r["shot{$i}_value"] !== '') {
                                $vals[] = (int)$r["shot{$i}_value"];
                            }
                        }
                        $r['max_value'] = (string)max($vals);
                        $r['status'] = 'completed';
                        $r['completed_at'] = $now;
                        $r['updated_at'] = $now;
                        $updated = $r;
                        break;
                    }
                }
                unset($r);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象の測定記録が見つかりません。'], 404);
                }

                writeCsvAtomic($csvFile, 'shoot_power', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $updated, 'activity' => getEventActivityMeta($eventId)]);
            }

            case 'cancel': {
                $entryId = trim((string)($input['entry_id'] ?? ''));
                $updated = null;
                foreach ($rows as &$r) {
                    if ($r['entry_id'] === $entryId) {
                        if ($r['status'] !== 'in_progress') {
                            jsonResponse(false, ['error' => '既に確定または取消済みの記録です。'], 409);
                        }
                        $r['status'] = 'cancelled';
                        $r['updated_at'] = $now;
                        $updated = $r;
                        break;
                    }
                }
                unset($r);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象の測定記録が見つかりません。'], 404);
                }

                writeCsvAtomic($csvFile, 'shoot_power', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $updated, 'activity' => getEventActivityMeta($eventId)]);
            }

            case 'delete':
            case 'restore': {
                $entryId = trim((string)($input['entry_id'] ?? ''));
                $updated = null;
                foreach ($rows as &$r) {
                    if ($r['entry_id'] === $entryId) {
                        if ($action === 'delete') {
                            $r['is_deleted'] = 'true';
                            $r['deleted_at'] = $now;
                        } else {
                            $r['is_deleted'] = 'false';
                            $r['deleted_at'] = '';
                        }
                        $r['updated_at'] = $now;
                        $updated = $r;
                        break;
                    }
                }
                unset($r);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象の測定記録が見つかりません。'], 404);
                }

                writeCsvAtomic($csvFile, 'shoot_power', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $updated, 'activity' => getEventActivityMeta($eventId)]);
            }

            default:
                jsonResponse(false, ['error' => '未対応のアクションです。'], 400);
        }
    } finally {
        releaseLock($lock);
    }
} catch (Throwable $e) {
    jsonResponse(false, ['error' => $e->getMessage()], 500);
}
