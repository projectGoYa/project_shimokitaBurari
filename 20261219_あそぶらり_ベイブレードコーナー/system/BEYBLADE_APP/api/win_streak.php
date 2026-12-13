<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = json_decode((string)file_get_contents('php://input'), true) ?? $_POST;
$action = $_GET['action'] ?? ($input['action'] ?? 'list');
$eventId = trim((string)($_GET['event_id'] ?? ($input['event_id'] ?? '')));
$clientIp = getClientIp();

try {
    if ($eventId === '') {
        $curr = getCurrentEvent();
        $eventId = $curr['event_id'] ?? '';
    }
    if ($eventId === '') {
        jsonResponse(false, ['error' => '対象イベントが選択されていません。'], 400);
    }

    $csvFile = eventCsvPath($eventId, 'win_streak.csv');

    if ($method === 'GET' && $action === 'list') {
        $rows = readCsvValidated($csvFile, 'win_streak');
        $activeRows = array_values(array_filter($rows, static fn($r) => $r['is_deleted'] === 'false'));
        $rankingGroups = buildGroupedRanking($activeRows, 'win_count');

        $includeDeleted = (($_GET['include_deleted'] ?? '0') === '1');
        $listRows = $includeDeleted ? $rows : $activeRows;

        jsonResponse(true, [
            'event_id' => $eventId,
            'client_ip' => $clientIp,
            'records' => array_reverse($listRows),
            'ranking_groups' => $rankingGroups,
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

    $lock = acquireLock("evt_{$eventId}_win_streak");
    try {
        $rows = readCsvValidated($csvFile, 'win_streak');
        $now = nowIso();

        switch ($action) {
            case 'add': {
                $pid = trim((string)($input['participant_id'] ?? ''));
                $winRaw = trim((string)($input['win_count'] ?? ''));
                if (!preg_match('/^\d+$/', $winRaw) || (int)$winRaw < 1) {
                    jsonResponse(false, ['error' => '連勝数は1以上の半角整数で入力してください。'], 400);
                }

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
                    'record_id'        => nextSequentialId($rows, 'record_id', 'ws_'),
                    'participant_id'   => $participant['participant_id'],
                    'entry_number'     => $participant['entry_number'],
                    'participant_name' => $participant['name'],
                    'win_count'        => (string)((int)$winRaw),
                    'client_ip'        => $clientIp,
                    'recorded_at'      => $now,
                    'updated_at'       => $now,
                    'is_deleted'       => 'false',
                    'deleted_at'       => ''
                ];

                $rows[] = $newRow;
                writeCsvAtomic($csvFile, 'win_streak', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $newRow, 'activity' => getEventActivityMeta($eventId)]);
            }

            case 'edit': {
                $recordId = trim((string)($input['record_id'] ?? ''));
                $winRaw = trim((string)($input['win_count'] ?? ''));
                if (!preg_match('/^\d+$/', $winRaw) || (int)$winRaw < 1) {
                    jsonResponse(false, ['error' => '連勝数は1以上の半角整数で入力してください。'], 400);
                }

                $updated = null;
                foreach ($rows as &$r) {
                    if ($r['record_id'] === $recordId) {
                        $r['win_count'] = (string)((int)$winRaw);
                        $r['updated_at'] = $now;
                        $updated = $r;
                        break;
                    }
                }
                unset($r);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象の連勝記録が見つかりません。'], 404);
                }
                writeCsvAtomic($csvFile, 'win_streak', $rows);
                touchEventActivity($eventId);
                jsonResponse(true, ['record' => $updated, 'activity' => getEventActivityMeta($eventId)]);
            }

            case 'delete':
            case 'restore': {
                $recordId = trim((string)($input['record_id'] ?? ''));
                $updated = null;
                foreach ($rows as &$r) {
                    if ($r['record_id'] === $recordId) {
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
                    jsonResponse(false, ['error' => '対象の連勝記録が見つかりません。'], 404);
                }
                writeCsvAtomic($csvFile, 'win_streak', $rows);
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
