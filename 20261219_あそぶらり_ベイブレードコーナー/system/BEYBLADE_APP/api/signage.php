<?php
declare(strict_types=1);
require_once __DIR__ . '/csv_helper.php';

$mode = $_GET['mode'] ?? 'full';
$sinceVersion = isset($_GET['since_version']) ? (int)$_GET['since_version'] : -1;
$sinceEventId = trim((string)($_GET['since_event_id'] ?? ''));

function pickLatestInProgress(array $spRows): array {
    $inProgress = array_values(array_filter($spRows, static fn($r) => ($r['is_deleted'] ?? 'false') === 'false' && ($r['status'] ?? '') === 'in_progress'));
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
            'changed' => ($sinceEventId !== '' || $sinceVersion > 0),
            'event' => null,
            'in_progress' => [],
            'shoot_power_ranking' => [],
            'win_streak_ranking' => [],
            'exact_prize_name' => 'ピッタリ',
            'exact_targets' => [],
            'exact_prizes' => [['prize_name' => 'ピッタリ', 'targets' => []]],
            'exact_matches' => [],
            'activity' => ['version' => 0, 'updated_at' => '', 'microtime' => 0],
            'fetched_at' => nowIso()
        ]);
    }

    $eventId = $current['event_id'];
    $activity = getEventActivityMeta($eventId);

    if ($mode === 'watch') {
        $changed = ($sinceEventId !== $eventId) || ((int)$activity['version'] !== $sinceVersion);
        jsonResponse(true, [
            'has_current' => true,
            'event_id' => $eventId,
            'changed' => $changed,
            'activity' => $activity,
            'fetched_at' => nowIso()
        ]);
    }

    $spRows = readCsvValidated(eventCsvPath($eventId, 'shoot_power.csv'), 'shoot_power');
    $latestInProgress = pickLatestInProgress($spRows);
    $exactTargets = getExactTargets($eventId);

    $spActive = array_values(array_filter($spRows, static fn($r) => ($r['is_deleted'] ?? 'false') === 'false'));
    $spCompleted = array_values(array_filter($spActive, static fn($r) => $r['status'] === 'completed'));
    $exactMatches = findExactMatches($spCompleted, $exactTargets);

    if ($mode === 'live') {
        jsonResponse(true, [
            'has_current' => true,
            'event_id' => $eventId,
            'event_status' => $current['status'],
            'in_progress' => $latestInProgress,
            'exact_prize_name' => $exactTargets['prize_name'] ?? 'ピッタリ',
            'exact_targets' => $exactTargets['targets'] ?? [],
            'exact_prizes' => $exactTargets['prizes'] ?? [],
            'exact_matches' => $exactMatches,
            'activity' => $activity,
            'fetched_at' => nowIso()
        ]);
    }

    $wsRows = readCsvValidated(eventCsvPath($eventId, 'win_streak.csv'), 'win_streak');
    $wsActive = array_values(array_filter($wsRows, static fn($r) => $r['is_deleted'] === 'false'));

    jsonResponse(true, [
        'has_current' => true,
        'event' => $current,
        'in_progress' => $latestInProgress,
        'shoot_power_ranking' => buildGroupedRanking($spCompleted, 'max_value'),
        'win_streak_ranking' => buildGroupedRanking($wsActive, 'win_count'),
        'exact_prize_name' => $exactTargets['prize_name'] ?? 'ピッタリ',
        'exact_targets' => $exactTargets['targets'] ?? [],
        'exact_prizes' => $exactTargets['prizes'] ?? [],
        'exact_matches' => $exactMatches,
        'activity' => $activity,
        'fetched_at' => nowIso()
    ]);
} catch (Throwable $e) {
    jsonResponse(false, ['error' => $e->getMessage()], 500);
}
