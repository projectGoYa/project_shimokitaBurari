<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . DIRECTORY_SEPARATOR . 'data');
define('EVENTS_CSV', DATA_DIR . DIRECTORY_SEPARATOR . 'events.csv');
define('EVENTS_DIR', DATA_DIR . DIRECTORY_SEPARATOR . 'events');
define('BACKUPS_DIR', DATA_DIR . DIRECTORY_SEPARATOR . 'backups');
define('LOCKS_DIR', DATA_DIR . DIRECTORY_SEPARATOR . 'locks');

const CSV_SCHEMAS = [
    'events' => [
        'event_id', 'event_name', 'event_date', 'venue', 'description',
        'status', 'is_current', 'created_at', 'started_at', 'paused_at',
        'resumed_at', 'ended_at', 'backup_created', 'backup_created_at'
    ],
    'participants' => [
        'participant_id', 'entry_number', 'name',
        'registered_at', 'updated_at', 'is_deleted', 'deleted_at'
    ],
    'shoot_power' => [
        'entry_id', 'participant_id', 'entry_number', 'participant_name',
        'session_id', 'client_ip', 'status',
        'shot1_value', 'shot1_at', 'shot2_value', 'shot2_at', 'shot3_value', 'shot3_at',
        'attempt_count', 'max_value', 'started_at', 'completed_at', 'updated_at',
        'is_deleted', 'deleted_at'
    ],
    'win_streak' => [
        'record_id', 'participant_id', 'entry_number', 'participant_name',
        'win_count', 'client_ip', 'recorded_at', 'updated_at', 'is_deleted', 'deleted_at'
    ]
];

function jsonResponse(bool $ok, array $payload = [], int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode(array_merge(['ok' => $ok], $payload), JSON_UNESCAPED_UNICODE);
    exit;
}

function nowIso(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format('c');
}

function getClientIp(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return trim((string)$ip);
}

function ensureDirectories(): void {
    foreach ([DATA_DIR, EVENTS_DIR, BACKUPS_DIR, LOCKS_DIR] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("ディレクトリの作成に失敗しました: {$dir}");
        }
    }
}

/**
 * 排他ファイルロック取得（タイムアウト付き・短間隔リトライ）
 */
function acquireLock(string $lockName, int $timeoutMs = 3000) {
    ensureDirectories();
    $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $lockName);
    $lockFile = LOCKS_DIR . DIRECTORY_SEPARATOR . "{$safeName}.lock";
    $fp = fopen($lockFile, 'c+');
    if ($fp === false) {
        throw new RuntimeException('ロックファイルを開けません。');
    }

    $deadline = microtime(true) + ($timeoutMs / 1000);
    while (!flock($fp, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $deadline) {
            fclose($fp);
            throw new RuntimeException('現在別の処理が進行中です（ロックタイムアウト）。少し待ってから再試行してください。');
        }
        usleep(100000);
    }
    return $fp;
}

function releaseLock($fp): void {
    if (is_resource($fp)) {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * CSV読み込み＋整合性検証（自動リトライ3回）
 */
function readCsvValidated(string $filePath, string $schemaKey): array {
    $expectedHeaders = CSV_SCHEMAS[$schemaKey] ?? null;
    if ($expectedHeaders === null) {
        throw new InvalidArgumentException("未知のスキーマです: {$schemaKey}");
    }

    if (!file_exists($filePath)) {
        return [];
    }

    $lastError = null;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            $raw = file_get_contents($filePath);
            if ($raw === false) {
                throw new RuntimeException('ファイルの読み込みに失敗しました。');
            }
            if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
                $raw = substr($raw, 3);
            }

            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $raw);
            rewind($stream);

            $headers = fgetcsv($stream);
            if ($headers === false) {
                fclose($stream);
                return [];
            }
            $headers = array_map('trim', $headers);

            if ($headers !== $expectedHeaders) {
                fclose($stream);
                throw new RuntimeException("CSVヘッダーが設計仕様と一致しません（{$schemaKey}）。Excel等で列構成が変更された可能性があります。");
            }

            $rows = [];
            $lineNum = 1;
            while (($cols = fgetcsv($stream)) !== false) {
                $lineNum++;
                if ($cols === [null] || (count($cols) === 1 && trim((string)$cols[0]) === '')) {
                    continue;
                }
                if (count($cols) !== count($expectedHeaders)) {
                    fclose($stream);
                    throw new RuntimeException("{$schemaKey} の {$lineNum} 行目で列数が一致しません（期待:" . count($expectedHeaders) . " / 実際:" . count($cols) . "）。");
                }
                $row = array_combine($expectedHeaders, $cols);
                validateRowTypes($schemaKey, $row, $lineNum);
                $rows[] = $row;
            }
            fclose($stream);
            return $rows;
        } catch (Throwable $e) {
            $lastError = $e;
            if ($attempt < 3) {
                usleep(150000);
            }
        }
    }
    throw $lastError;
}

function validateRowTypes(string $schemaKey, array $row, int $lineNum): void {
    $intFields = [
        'shoot_power' => ['shot1_value', 'shot2_value', 'shot3_value', 'attempt_count', 'max_value'],
        'win_streak'  => ['win_count']
    ];
    $boolFields = [
        'events'       => ['is_current', 'backup_created'],
        'participants' => ['is_deleted'],
        'shoot_power'  => ['is_deleted'],
        'win_streak'   => ['is_deleted']
    ];

    foreach ($intFields[$schemaKey] ?? [] as $field) {
        $val = trim((string)($row[$field] ?? ''));
        if ($val !== '' && !preg_match('/^\d+$/', $val)) {
            throw new RuntimeException("{$schemaKey} の {$lineNum} 行目 [{$field}] に整数以外の値（{$val}）が含まれています。");
        }
    }

    foreach ($boolFields[$schemaKey] ?? [] as $field) {
        $val = trim((string)($row[$field] ?? ''));
        if (!in_array($val, ['true', 'false'], true)) {
            throw new RuntimeException("{$schemaKey} の {$lineNum} 行目 [{$field}] が true/false ではありません（{$val}）。");
        }
    }
}

function writeCsvAtomic(string $filePath, string $schemaKey, array $rows): void {
    $headers = CSV_SCHEMAS[$schemaKey] ?? null;
    if ($headers === null) {
        throw new InvalidArgumentException("未知のスキーマです: {$schemaKey}");
    }

    $dir = dirname($filePath);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("保存先ディレクトリを作成できません: {$dir}");
    }

    $lastError = null;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $tmpFile = $filePath . '.tmp.' . getmypid() . '.' . uniqid('', true);
        try {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, "\xEF\xBB\xBF");
            writeCsvLineCrlf($stream, $headers);
            foreach ($rows as $row) {
                $line = [];
                foreach ($headers as $col) {
                    $line[] = (string)($row[$col] ?? '');
                }
                writeCsvLineCrlf($stream, $line);
            }

            rewind($stream);
            $content = stream_get_contents($stream);
            fclose($stream);

            if (file_put_contents($tmpFile, $content, LOCK_EX) === false) {
                throw new RuntimeException('一時ファイルへの書き込みに失敗しました。');
            }

            readCsvValidated($tmpFile, $schemaKey);

            if (!@rename($tmpFile, $filePath)) {
                if (file_exists($filePath)) {
                    @unlink($filePath);
                }
                if (!@rename($tmpFile, $filePath)) {
                    throw new RuntimeException('本ファイルへの置換に失敗しました。');
                }
            }
            return;
        } catch (Throwable $e) {
            $lastError = $e;
            if (file_exists($tmpFile)) {
                @unlink($tmpFile);
            }
            if ($attempt < 3) {
                usleep(150000);
            }
        }
    }
    throw $lastError;
}

function writeCsvLineCrlf($stream, array $fields): void {
    $temp = fopen('php://temp', 'r+');
    fputcsv($temp, $fields);
    rewind($temp);
    $line = rtrim((string)fgets($temp), "\r\n") . "\r\n";
    fclose($temp);
    fwrite($stream, $line);
}

function nextSequentialId(array $rows, string $idField, string $prefix): string {
    $max = 0;
    $pattern = '/^' . preg_quote($prefix, '/') . '(\d+)$/';
    foreach ($rows as $row) {
        $val = (string)($row[$idField] ?? '');
        if (preg_match($pattern, $val, $m)) {
            $num = (int)$m[1];
            if ($num > $max) {
                $max = $num;
            }
        }
    }
    return sprintf('%s%06d', $prefix, $max + 1);
}

function getCurrentEvent(): ?array {
    ensureDirectories();
    if (!file_exists(EVENTS_CSV)) {
        writeCsvAtomic(EVENTS_CSV, 'events', []);
        return null;
    }
    $events = readCsvValidated(EVENTS_CSV, 'events');
    foreach ($events as $ev) {
        if ($ev['is_current'] === 'true') {
            return $ev;
        }
    }
    return null;
}

function getEventById(string $eventId): ?array {
    ensureDirectories();
    if (!file_exists(EVENTS_CSV)) {
        return null;
    }
    $events = readCsvValidated(EVENTS_CSV, 'events');
    foreach ($events as $ev) {
        if ($ev['event_id'] === $eventId) {
            return $ev;
        }
    }
    return null;
}

function eventCsvPath(string $eventId, string $fileName): string {
    $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $eventId);
    return EVENTS_DIR . DIRECTORY_SEPARATOR . $safeId . DIRECTORY_SEPARATOR . $fileName;
}

function normalizeExactPrizeEntries($decoded): array {
    $entries = [];
    if (is_array($decoded) && array_key_exists('prizes', $decoded) && is_array($decoded['prizes'])) {
        foreach ($decoded['prizes'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pName = trim((string)($item['prize_name'] ?? ''));
            if ($pName === '') {
                $pName = 'ピッタリ';
            }
            $rawNums = is_array($item['targets'] ?? null) ? $item['targets'] : [];
            $nums = [];
            foreach ($rawNums as $v) {
                if (is_int($v) || (is_string($v) && preg_match('/^\d+$/', trim($v)))) {
                    $num = (int)$v;
                    if ($num > 0 && !in_array($num, $nums, true)) {
                        $nums[] = $num;
                    }
                }
            }
            sort($nums, SORT_NUMERIC);
            if (true) {
                $entries[] = [
                    'prize_name' => $pName,
                    'targets' => $nums,
                ];
            }
            if (count($entries) >= 5) {
                break;
            }
        }
    } elseif (is_array($decoded)) {
        $rawTargets = array_key_exists('targets', $decoded) && is_array($decoded['targets'])
            ? $decoded['targets']
            : (array_is_list($decoded) ? $decoded : []);
        $pName = trim((string)($decoded['prize_name'] ?? ''));
        if ($pName === '') {
            $pName = 'ピッタリ';
        }
        $nums = [];
        foreach ($rawTargets as $v) {
            if (is_int($v) || (is_string($v) && preg_match('/^\d+$/', trim($v)))) {
                $num = (int)$v;
                if ($num > 0 && !in_array($num, $nums, true)) {
                    $nums[] = $num;
                }
            }
        }
        sort($nums, SORT_NUMERIC);
        if (!empty($nums) || $pName !== 'ピッタリ') {
            $entries[] = [
                'prize_name' => $pName,
                'targets' => $nums,
            ];
        }
    }

    if (empty($entries)) {
        $entries[] = [
            'prize_name' => 'ピッタリ',
            'targets' => [],
        ];
    }
    return array_slice($entries, 0, 5);
}

function getExactTargets(string $eventId): array {
    $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $eventId);
    $file = EVENTS_DIR . DIRECTORY_SEPARATOR . $safeId . DIRECTORY_SEPARATOR . 'exact_targets.json';
    if (!file_exists($file)) {
        return [
            'prize_name' => 'ピッタリ',
            'targets' => [],
            'prizes' => [
                ['prize_name' => 'ピッタリ', 'targets' => []]
            ],
        ];
    }
    $decoded = json_decode((string)file_get_contents($file), true);
    $prizes = normalizeExactPrizeEntries($decoded);
    $first = $prizes[0] ?? ['prize_name' => 'ピッタリ', 'targets' => []];
    $allTargets = [];
    foreach ($prizes as $pr) {
        foreach ($pr['targets'] as $t) {
            if (!in_array($t, $allTargets, true)) {
                $allTargets[] = $t;
            }
        }
    }
    sort($allTargets, SORT_NUMERIC);
    return [
        'prize_name' => $first['prize_name'],
        'targets' => $allTargets,
        'prizes' => $prizes,
    ];
}

function saveExactTargets(string $eventId, array $targets, string $prizeName = 'ピッタリ', array $prizesInput = []): array {
    $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $eventId);
    $dir = EVENTS_DIR . DIRECTORY_SEPARATOR . $safeId;
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    $normalizedPrizes = [];
    if (!empty($prizesInput)) {
        foreach ($prizesInput as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pName = trim((string)($item['prize_name'] ?? ''));
            if ($pName === '') {
                $pName = 'ピッタリ';
            }
            $rawNums = is_array($item['targets'] ?? null) ? $item['targets'] : [];
            $nums = [];
            foreach ($rawNums as $v) {
                $s = trim((string)$v);
                if ($s !== '' && preg_match('/^\d+$/', $s)) {
                    $num = (int)$s;
                    if ($num > 0 && !in_array($num, $nums, true)) {
                        $nums[] = $num;
                    }
                }
            }
            sort($nums, SORT_NUMERIC);
            if (true) {
                $normalizedPrizes[] = [
                    'prize_name' => $pName,
                    'targets' => $nums,
                ];
            }
            if (count($normalizedPrizes) >= 5) {
                break;
            }
        }
    }

    if (empty($normalizedPrizes)) {
        $cleanPrizeName = trim($prizeName);
        if ($cleanPrizeName === '') {
            $cleanPrizeName = 'ピッタリ';
        }
        $clean = [];
        foreach ($targets as $v) {
            $s = trim((string)$v);
            if ($s !== '' && preg_match('/^\d+$/', $s)) {
                $num = (int)$s;
                if ($num > 0 && !in_array($num, $clean, true)) {
                    $clean[] = $num;
                }
            }
        }
        sort($clean, SORT_NUMERIC);
        $normalizedPrizes[] = [
            'prize_name' => $cleanPrizeName,
            'targets' => $clean,
        ];
    }

    $first = $normalizedPrizes[0];
    $allTargets = [];
    foreach ($normalizedPrizes as $pr) {
        foreach ($pr['targets'] as $t) {
            if (!in_array($t, $allTargets, true)) {
                $allTargets[] = $t;
            }
        }
    }
    sort($allTargets, SORT_NUMERIC);

    $payload = [
        'prize_name' => $first['prize_name'],
        'targets' => $allTargets,
        'prizes' => $normalizedPrizes,
    ];
    $file = $dir . DIRECTORY_SEPARATOR . 'exact_targets.json';
    file_put_contents($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    touchEventActivity($eventId);
    return $payload;
}

function findExactMatches(array $spRows, $targetsConfig): array {
    $prizes = [];
    if (is_array($targetsConfig) && !empty($targetsConfig['prizes']) && is_array($targetsConfig['prizes'])) {
        $prizes = $targetsConfig['prizes'];
    } else {
        $targets = is_array($targetsConfig) && array_key_exists('targets', $targetsConfig)
            ? (array)$targetsConfig['targets']
            : (array)$targetsConfig;
        $prizeName = is_array($targetsConfig) && !empty($targetsConfig['prize_name'])
            ? (string)$targetsConfig['prize_name']
            : 'ピッタリ';
        if (!empty($targets)) {
            $prizes[] = ['prize_name' => $prizeName, 'targets' => $targets];
        }
    }

    // 数値 -> 該当する賞名のリスト（複数賞で同数値を設定している場合にも対応）
    $valueToPrizes = [];
    foreach ($prizes as $pr) {
        $pName = trim((string)($pr['prize_name'] ?? ''));
        if ($pName === '') {
            $pName = 'ピッタリ';
        }
        foreach ((array)($pr['targets'] ?? []) as $t) {
            $num = (int)$t;
            if ($num > 0) {
                if (!isset($valueToPrizes[$num])) {
                    $valueToPrizes[$num] = [];
                }
                if (!in_array($pName, $valueToPrizes[$num], true)) {
                    $valueToPrizes[$num][] = $pName;
                }
            }
        }
    }

    if (empty($valueToPrizes)) {
        return [];
    }

    $matches = [];
    foreach ($spRows as $r) {
        if (($r['is_deleted'] ?? 'false') === 'true') {
            continue;
        }
        $status = (string)($r['status'] ?? '');
        if ($status !== 'completed') {
            continue;
        }
        $matchedShots = [];
        for ($i = 1; $i <= 3; $i++) {
            $raw = trim((string)($r["shot{$i}_value"] ?? ''));
            if ($raw !== '' && preg_match('/^\d+$/', $raw)) {
                $val = (int)$raw;
                if (isset($valueToPrizes[$val])) {
                    $shotTime = trim((string)($r["shot{$i}_at"] ?? ''));
                    $resolvedTime = $shotTime !== '' ? $shotTime : (string)($r['completed_at'] ?? ($r['updated_at'] ?? ''));
                    foreach ($valueToPrizes[$val] as $pName) {
                        $prizeTargetList = [];
                        foreach ($prizes as $prItem) {
                            $prNameItem = trim((string)($prItem['prize_name'] ?? ''));
                            if ($prNameItem === '') {
                                $prNameItem = 'ピッタリ';
                            }
                            if ($prNameItem === $pName) {
                                $prizeTargetList = array_values((array)($prItem['targets'] ?? []));
                                break;
                            }
                        }
                        $matchedShots[] = [
                            'prize_name' => $pName,
                            'prize_targets' => $prizeTargetList,
                            'shot_number' => $i,
                            'value' => $val,
                            'shot_at' => $resolvedTime,
                            'is_provisional' => false
                        ];
                    }
                }
            }
        }
        if (!empty($matchedShots)) {
            $item = $r;
            $item['prize_name'] = (string)($matchedShots[0]['prize_name'] ?? 'ピッタリ');
            $item['matched_shots'] = $matchedShots;
            $item['matched_values'] = array_values(array_unique(array_map(static fn($m) => $m['value'], $matchedShots)));
            $matches[] = $item;
        }
    }
    usort($matches, static function (array $a, array $b): int {
        $ta = strtotime((string)($a['completed_at'] ?: ($a['updated_at'] ?: ($a['started_at'] ?? '')))) ?: 0;
        $tb = strtotime((string)($b['completed_at'] ?: ($b['updated_at'] ?: ($b['started_at'] ?? '')))) ?: 0;
        if ($tb !== $ta) {
            return $tb <=> $ta;
        }
        return strcmp((string)($b['entry_id'] ?? ''), (string)($a['entry_id'] ?? ''));
    });
    return $matches;
}

function touchEventActivity(string $eventId): void {
    $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $eventId);
    if ($safeId === '') {
        return;
    }
    $dir = EVENTS_DIR . DIRECTORY_SEPARATOR . $safeId;
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $versionFile = $dir . DIRECTORY_SEPARATOR . 'activity_version.json';
    $currentVersion = 0;
    if (file_exists($versionFile)) {
        $decoded = json_decode((string)file_get_contents($versionFile), true);
        if (is_array($decoded) && isset($decoded['version'])) {
            $currentVersion = (int)$decoded['version'];
        }
    }
    $nextVersion = $currentVersion + 1;
    $payload = [
        'version' => $nextVersion,
        'updated_at' => nowIso(),
        'microtime' => microtime(true)
    ];
    file_put_contents($versionFile, json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function getEventActivityMeta(string $eventId): array {
    $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $eventId);
    if ($safeId === '') {
        return ['version' => 0, 'updated_at' => '', 'microtime' => 0];
    }
    $versionFile = EVENTS_DIR . DIRECTORY_SEPARATOR . $safeId . DIRECTORY_SEPARATOR . 'activity_version.json';
    if (!file_exists($versionFile)) {
        return ['version' => 0, 'updated_at' => '', 'microtime' => 0];
    }
    $decoded = json_decode((string)file_get_contents($versionFile), true);
    if (!is_array($decoded)) {
        return ['version' => 0, 'updated_at' => '', 'microtime' => 0];
    }
    return [
        'version' => (int)($decoded['version'] ?? 0),
        'updated_at' => (string)($decoded['updated_at'] ?? ''),
        'microtime' => (float)($decoded['microtime'] ?? 0)
    ];
}

function buildGroupedRanking(array $records, string $scoreField): array {
    usort($records, static function (array $a, array $b) use ($scoreField): int {
        return ((int)$b[$scoreField]) <=> ((int)$a[$scoreField]);
    });

    $ranked = [];
    $prevScore = null;
    $currentRank = 0;
    foreach ($records as $idx => $rec) {
        $score = (int)$rec[$scoreField];
        if ($prevScore === null || $score < $prevScore) {
            $currentRank = $idx + 1;
            $prevScore = $score;
        }
        $rec['rank'] = $currentRank;
        $rec['score'] = $score;
        $ranked[] = $rec;
    }

    $cutoffScore = null;
    if (count($ranked) >= 5) {
        $cutoffScore = $ranked[4]['score'];
    }
    $filtered = array_filter($ranked, static function (array $rec) use ($cutoffScore): bool {
        if ($cutoffScore === null) {
            return true;
        }
        return $rec['score'] >= $cutoffScore;
    });

    // 同点グループ化
    $groups = [];
    foreach ($filtered as $rec) {
        $key = $rec['rank'] . '_' . $rec['score'];
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'rank' => $rec['rank'],
                'score' => $rec['score'],
                'count' => 0,
                'is_tied' => false,
                'items' => []
            ];
        }
        $groups[$key]['items'][] = $rec;
        $groups[$key]['count']++;
        $groups[$key]['is_tied'] = ($groups[$key]['count'] > 1);
    }

    return array_values($groups);
}
