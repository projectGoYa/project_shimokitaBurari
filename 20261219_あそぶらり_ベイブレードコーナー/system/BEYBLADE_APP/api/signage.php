<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

$mode = $_GET['mode'] ?? 'full'; // 'full' (5分/手動) or 'live' (短間隔測定中のみ)

function pickLatestInProgress(array $spRows): array {
    $inProgress = array_values(array_filter($spRows, static fn($r) => ($r['status'] ?? '') === 'in_progress'));
    if (empty($inProgress)) {
        return [];
    }
    usort($inProgress, static function (array $a, array $b): int {
        $ta = strtotime((string)($a['updated_at'] ?: ($a['started_at'] ?? ''))) ?: 0;
        $tb = strtotime((string)($b['updated_at'] ?: ($b['started_at'] ?? ''))) ?: 0;
        if ($tb !== $ta) {
            return $tb <=> $ta;
        }
        return strcmp((string)($b['entry_id'] ?? ''), (string)($a['entry_id'] ?? ''));
    });
    return [ $inProgress[0] ];
}

try {
    $current = getCurrentEvent();
    if ($current === null) {
        jsonResponse(true, [
            'has_current' => false,
            'event' => null,
            'in_progress' => [],
            'shoot_power_ranking' => [],
            'win_streak_ranking' => [],
            'fetched_at' => nowIso()
        ]);
    }

    $eventId = $current['event_id'];
    $spRows = readCsvValidated(eventCsvPath($eventId, 'shoot_power.csv'), 'shoot_power');
    $latestInProgress = pickLatestInProgress($spRows);

    if ($mode === 'live') {
        jsonResponse(true, [
            'has_current' => true,
            'event_id' => $eventId,
            'event_status' => $current['status'],
            'in_progress' => $latestInProgress,
            'fetched_at' => nowIso()
        ]);
    }

    $spCompleted = array_values(array_filter($spRows, static fn($r) => $r['status'] === 'completed'));
    $wsRows = readCsvValidated(eventCsvPath($eventId, 'win_streak.csv'), 'win_streak');
    $wsActive = array_values(array_filter($wsRows, static fn($r) => $r['is_deleted'] === 'false'));

    jsonResponse(true, [
        'has_current' => true,
        'event' => $current,
        'in_progress' => $latestInProgress,
        'shoot_power_ranking' => buildGroupedRanking($spCompleted, 'max_value'),
        'win_streak_ranking' => buildGroupedRanking($wsActive, 'win_count'),
        'fetched_at' => nowIso()
    ]);
} catch (Throwable $e) {
    jsonResponse(false, ['error' => $e->getMessage()], 500);
}
