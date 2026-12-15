<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? ($_POST['action'] ?? 'list');

try {
    if ($method === 'GET' && $action === 'list') {
        ensureDirectories();
        if (!file_exists(EVENTS_CSV)) {
            writeCsvAtomic(EVENTS_CSV, 'events', []);
        }
        $events = readCsvValidated(EVENTS_CSV, 'events');
        $current = null;
        foreach ($events as $ev) {
            if ($ev['is_current'] === 'true') {
                $current = $ev;
                break;
            }
        }
        jsonResponse(true, [
            'events' => $events,
            'current_event' => $current,
            'client_ip' => getClientIp()
        ]);
    }

    $input = json_decode((string)file_get_contents('php://input'), true) ?? $_POST;
    $action = $input['action'] ?? $action;

    $lock = acquireLock('global_events');
    try {
        ensureDirectories();
        if (!file_exists(EVENTS_CSV)) {
            writeCsvAtomic(EVENTS_CSV, 'events', []);
        }
        $events = readCsvValidated(EVENTS_CSV, 'events');

        switch ($action) {
            case 'create': {
                $name = trim((string)($input['event_name'] ?? ''));
                $date = trim((string)($input['event_date'] ?? ''));
                $venue = trim((string)($input['venue'] ?? ''));
                $desc = trim((string)($input['description'] ?? ''));
                $autoStart = (bool)($input['auto_start'] ?? true);

                if ($name === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    jsonResponse(false, ['error' => 'イベント名と開催日（YYYY-MM-DD）は必須です。'], 400);
                }

                $baseId = 'evt_' . str_replace('-', '', $date);
                $sameDayCount = 0;
                foreach ($events as $ev) {
                    if ($ev['event_id'] === $baseId || strpos($ev['event_id'], $baseId . '_') === 0) {
                        $sameDayCount++;
                    }
                }
                $eventId = $sameDayCount === 0 ? $baseId : ($baseId . '_' . ($sameDayCount + 1));

                if ($autoStart) {
                    foreach ($events as &$ev) {
                        $ev['is_current'] = 'false';
                    }
                    unset($ev);
                }

                $now = nowIso();
                $newEvent = [
                    'event_id'          => $eventId,
                    'event_name'        => $name,
                    'event_date'        => $date,
                    'venue'             => $venue,
                    'description'       => $desc,
                    'status'            => $autoStart ? 'active' : 'scheduled',
                    'is_current'        => $autoStart ? 'true' : 'false',
                    'created_at'        => $now,
                    'started_at'        => $autoStart ? $now : '',
                    'paused_at'         => '',
                    'resumed_at'        => '',
                    'ended_at'          => '',
                    'backup_created'    => 'false',
                    'backup_created_at' => ''
                ];

                writeCsvAtomic(eventCsvPath($eventId, 'participants.csv'), 'participants', []);
                writeCsvAtomic(eventCsvPath($eventId, 'shoot_power.csv'), 'shoot_power', []);
                writeCsvAtomic(eventCsvPath($eventId, 'win_streak.csv'), 'win_streak', []);
                saveExactTargets($eventId, []);
                touchEventActivity($eventId);

                $events[] = $newEvent;
                writeCsvAtomic(EVENTS_CSV, 'events', $events);

                jsonResponse(true, ['event' => $newEvent]);
            }

            case 'rename': {
                $eventId = trim((string)($input['event_id'] ?? ''));
                $newName = trim((string)($input['event_name'] ?? ''));
                $hasVenue = array_key_exists('venue', $input);
                $hasDescription = array_key_exists('description', $input);
                $newVenue = $hasVenue ? trim((string)$input['venue']) : null;
                $newDescription = $hasDescription ? trim((string)$input['description']) : null;
                if ($eventId === '') {
                    jsonResponse(false, ['error' => 'イベントIDが指定されていません。'], 400);
                }
                if ($newName === '') {
                    jsonResponse(false, ['error' => '新しいイベント名は必須です。'], 400);
                }

                $updated = null;
                foreach ($events as &$ev) {
                    if ($ev['event_id'] === $eventId) {
                        $ev['event_name'] = $newName;
                        if ($hasVenue) {
                            $ev['venue'] = $newVenue;
                        }
                        if ($hasDescription) {
                            $ev['description'] = $newDescription;
                        }
                        $updated = $ev;
                        break;
                    }
                }
                unset($ev);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象イベントが見つかりません。'], 404);
                }

                writeCsvAtomic(EVENTS_CSV, 'events', $events);
                touchEventActivity($eventId);
                jsonResponse(true, ['event' => $updated]);
            }

            case 'set_main': {
                $eventId = trim((string)($input['event_id'] ?? ''));
                if ($eventId === '') {
                    jsonResponse(false, ['error' => 'イベントIDが指定されていません。'], 400);
                }

                $now = nowIso();
                $updated = null;
                foreach ($events as &$ev) {
                    if ($ev['event_id'] === $eventId) {
                        if ($ev['status'] === 'finished') {
                            jsonResponse(false, ['error' => '終了済みイベントはメインに設定できません（開始/再開してください）。'], 400);
                        }
                        foreach ($events as &$other) {
                            $other['is_current'] = 'false';
                        }
                        unset($other);

                        $ev['is_current'] = 'true';
                        if ($ev['status'] === 'paused') {
                            $ev['status'] = 'active';
                            $ev['resumed_at'] = $now;
                        } elseif ($ev['status'] !== 'active') {
                            $ev['status'] = 'active';
                            if ($ev['started_at'] === '') {
                                $ev['started_at'] = $now;
                            }
                        }
                        $updated = $ev;
                        break;
                    }
                }
                unset($ev);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象イベントが見つかりません。'], 404);
                }

                writeCsvAtomic(EVENTS_CSV, 'events', $events);
                touchEventActivity($eventId);
                jsonResponse(true, ['event' => $updated]);
            }

            case 'set_status': {
                $eventId = trim((string)($input['event_id'] ?? ''));
                $targetStatus = trim((string)($input['status'] ?? ''));
                if (!in_array($targetStatus, ['active', 'paused', 'finished'], true)) {
                    jsonResponse(false, ['error' => '不正なステータス指定です。'], 400);
                }

                $now = nowIso();
                $updated = null;

                foreach ($events as &$ev) {
                    if ($ev['event_id'] === $eventId) {
                        if ($targetStatus === 'active') {
                            foreach ($events as &$other) {
                                $other['is_current'] = 'false';
                            }
                            unset($other);
                            if ($ev['status'] === 'paused') {
                                $ev['resumed_at'] = $now;
                            } elseif ($ev['started_at'] === '') {
                                $ev['started_at'] = $now;
                            }
                            $ev['status'] = 'active';
                            $ev['is_current'] = 'true';
                        } elseif ($targetStatus === 'paused') {
                            $ev['status'] = 'paused';
                            $ev['paused_at'] = $now;
                        } elseif ($targetStatus === 'finished') {
                            $ev['status'] = 'finished';
                            $ev['is_current'] = 'false';
                            $ev['ended_at'] = $now;

                            $backupTargetDir = BACKUPS_DIR . DIRECTORY_SEPARATOR . $eventId;
                            if (!is_dir($backupTargetDir)) {
                                mkdir($backupTargetDir, 0777, true);
                                foreach (['participants.csv', 'shoot_power.csv', 'win_streak.csv'] as $csvName) {
                                    $srcFile = eventCsvPath($eventId, $csvName);
                                    if (file_exists($srcFile)) {
                                        copy($srcFile, $backupTargetDir . DIRECTORY_SEPARATOR . $csvName);
                                    }
                                }
                                $targetsFile = EVENTS_DIR . DIRECTORY_SEPARATOR . $eventId . DIRECTORY_SEPARATOR . 'exact_targets.json';
                                if (file_exists($targetsFile)) {
                                    copy($targetsFile, $backupTargetDir . DIRECTORY_SEPARATOR . 'exact_targets.json');
                                }
                                $ev['backup_created'] = 'true';
                                $ev['backup_created_at'] = $now;
                            }
                        }
                        $updated = $ev;
                        break;
                    }
                }
                unset($ev);

                if ($updated === null) {
                    jsonResponse(false, ['error' => '対象イベントが見つかりません。'], 404);
                }

                writeCsvAtomic(EVENTS_CSV, 'events', $events);
                touchEventActivity($eventId);
                jsonResponse(true, ['event' => $updated]);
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
