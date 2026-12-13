<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = json_decode((string)file_get_contents('php://input'), true) ?? $_POST;
$action = $_GET['action'] ?? ($input['action'] ?? 'list');
$eventId = trim((string)($_GET['event_id'] ?? ($input['event_id'] ?? '')));

function nextEntryNumber(array $rows): string {
    $max = 0;
    foreach ($rows as $row) {
        $val = trim((string)($row['entry_number'] ?? ''));
        if (preg_match('/^(\d+)$/', $val, $m)) {
            $num = (int)$m[1];
            if ($num > $max) {
                $max = $num;
            }
        }
    }
    return sprintf('%03d', $max + 1);
}

try {
    if ($eventId === '') {
        $curr = getCurrentEvent();
        $eventId = $curr['event_id'] ?? '';
    }
    if ($eventId === '') {
        jsonResponse(false, ['error' => '対象イベントが選択されていません。'], 400);
    }

    $csvFile = eventCsvPath($eventId, 'participants.csv');

    if ($method === 'GET' && $action === 'list') {
        $rows = readCsvValidated($csvFile, 'participants');
        $includeDeleted = (($_GET['include_deleted'] ?? '0') === '1');
        if (!$includeDeleted) {
            $rows = array_values(array_filter($rows, static fn($r) => $r['is_deleted'] === 'false'));
        }
        jsonResponse(true, ['event_id' => $eventId, 'participants' => $rows]);
    }

    $ev = getEventById($eventId);
    if ($ev === null) {
        jsonResponse(false, ['error' => 'イベントが存在しません。'], 404);
    }
    $reeditMode = (bool)($input['reedit_mode'] ?? false);
    if ($ev['status'] === 'finished' && !$reeditMode) {
        jsonResponse(false, ['error' => '終了済みイベントの変更には再編集モードが必要です。'], 403);
    }

    $lock = acquireLock("evt_{$eventId}_participants");
    try {
        $rows = readCsvValidated($csvFile, 'participants');
        $now = nowIso();

        switch ($action) {
            case 'add': {
                $name = trim((string)($input['name'] ?? ''));
                if ($name === '') {
                    jsonResponse(false, ['error' => '参加者名（ブレーダー名）は必須です。'], 400);
                }

                $entryNo = nextEntryNumber($rows);

                $newRow = [
                    'participant_id' => nextSequentialId($rows, 'participant_id', 'p_'),
                    'entry_number'   => $entryNo,
                    'name'           => $name,
                    'registered_at'  => $now,
                    'updated_at'     => $now,
                    'is_deleted'     => 'false',
                    'deleted_at'     => ''
                ];
                $rows[] = $newRow;
                writeCsvAtomic($csvFile, 'participants', $rows);
                jsonResponse(true, ['participant' => $newRow]);
            }

            case 'delete':
            case 'restore': {
                $pid = trim((string)($input['participant_id'] ?? ''));
                $found = null;
                foreach ($rows as &$r) {
                    if ($r['participant_id'] === $pid) {
                        if ($action === 'delete') {
                            $r['is_deleted'] = 'true';
                            $r['deleted_at'] = $now;
                        } else {
                            $r['is_deleted'] = 'false';
                            $r['deleted_at'] = '';
                        }
                        $r['updated_at'] = $now;
                        $found = $r;
                        break;
                    }
                }
                unset($r);

                if ($found === null) {
                    jsonResponse(false, ['error' => '対象参加者が見つかりません。'], 404);
                }
                writeCsvAtomic($csvFile, 'participants', $rows);
                jsonResponse(true, ['participant' => $found]);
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
