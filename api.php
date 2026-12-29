<?php
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    echo json_encode(['error' => 'Chybi konfigurace serveru.']);
    exit;
}

require_once __DIR__ . '/config.php';

/**
 * Žebříčky z ORISu a období, ze kterého v nich jsou data. Standardní ranking v roce 2025 běžel
 * souběžně s dnešními a počítal se jinak, proto na ně nenavazuje.
 */
const RANKING_TYPES = [
    2 => ['name' => 'Lesní ranking (od roku 2025)', 'from' => '2025-03', 'to' => null],
    8 => ['name' => 'Sprintový ranking (od roku 2025)', 'from' => '2025-03', 'to' => null],
    1 => ['name' => 'Standardní ranking (2013–2025)', 'from' => '2013-03', 'to' => '2025-12'],
];

/** Měsíce uložené dřív mohou mít špatné pořadí závodníka, který je v obou žebříčcích, stáhnou se znovu. */
const STORED_VALID_FROM = '2026-12-29 14:00:00';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log('DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba připojení k databázi.']);
    exit;
}

$action = $_GET['action'] ?? '';

function normalizeTypeId(int $rawTypeId): int {
    return isset(RANKING_TYPES[$rawTypeId]) ? $rawTypeId : 2;
}

function normalizeYearMonthOrDate(string $val, string $fallback): string {
    $val = trim($val);
    if (preg_match('/^\d{4}-\d{2}$/', $val)) {
        return $val . '-01';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
        $dt = DateTime::createFromFormat('Y-m-d', $val);
        if ($dt && $dt->format('Y-m-d') === $val) {
            return $val;
        }
    }
    return $fallback;
}

/** Prázdné pole znamená, že ORIS k datu nic nemá, null, že neodpověděl. */
function fetchCsvForGender(string $date, int $rankType, string $gender): ?array {
    if (!in_array($gender, ['M', 'F'], true)) {
        return [];
    }

    $url = 'https://oris.ceskyorientak.cz/ranking_export?' . http_build_query([
        'date' => $date,
        'sport' => 1,
        'gender' => $gender,
        'ranktype' => $rankType,
        'csv' => 1,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'ORIS-Ranking-App/1.1',
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $code !== 200 || trim($raw) === '') {
        return null;
    }

    if (function_exists('mb_check_encoding') && !mb_check_encoding($raw, 'UTF-8')) {
        $conv = @iconv('CP1250', 'UTF-8//IGNORE', $raw);
        if ($conv !== false && $conv !== '') {
            $raw = $conv;
        }
    }
    $raw = str_replace("\xEF\xBB\xBF", '', $raw);

    $lines = preg_split('/\r\n|\r|\n/', trim($raw));
    if (!is_array($lines) || count($lines) < 2) {
        return [];
    }

    $rows = [];
    for ($i = 1; $i < count($lines); $i++) {
        if (trim($lines[$i]) === '') {
            continue;
        }
        $c = str_getcsv($lines[$i], ';');
        if (count($c) < 4) {
            continue;
        }

        $rankPos = (int)trim((string)$c[0]);
        $surname = trim((string)$c[1]);
        $firstName = trim((string)$c[2]);
        $regNo = strtoupper(trim((string)$c[3]));

        if ($regNo === '' || $rankPos <= 0) {
            continue;
        }

        $fullName = trim($firstName . ' ' . $surname);
        if ($fullName === '') {
            $fullName = $regNo;
        }

        $rows[] = [
            'reg_no' => $regNo,
            'name' => $fullName,
            'club' => substr($regNo, 0, 3),
            'gender' => $gender,
            'rank_pos' => $rankPos,
        ];
    }

    return $rows;
}

/**
 * Data rankingů, které ORIS opravdu vydal, od nejstaršího. Export pro nevydané datum totiž
 * bez varování vrátí ten nejnovější. Seznam se pamatuje 6 hodin, při výpadku ORISu platí starší.
 */
function publishedDates(int $typeId): array {
    $cacheFile = sys_get_temp_dir() . '/rank-graph-' . md5(__DIR__) . '-' . $typeId . '.txt';
    $cached = (string)@file_get_contents($cacheFile);

    if ($cached === '' || time() - (int)@filemtime($cacheFile) > 21600) {
        $ch = curl_init('https://oris.ceskyorientak.cz/Ranking?' . http_build_query([
            'sport' => 1,
            'gender' => 'M',
            'ranktype' => $typeId,
        ]));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'ORIS-Ranking-App/1.1',
        ]);
        $html = (string)curl_exec($ch);
        curl_close($ch);

        if (preg_match_all('/<option[^>]*value="(\d{4}-\d{2}-\d{2})"/i', $html, $found)) {
            $cached = implode("\n", $found[1]);
            @file_put_contents($cacheFile, $cached, LOCK_EX);
        }
    }

    preg_match_all('/^\d{4}-\d{2}-\d{2}$/m', $cached, $dates);
    ['from' => $from, 'to' => $to] = RANKING_TYPES[$typeId];
    $dates = array_filter($dates[0], fn($d) => substr($d, 0, 7) >= $from && ($to === null || substr($d, 0, 7) <= $to));
    sort($dates);
    return $dates;
}

/** Za každý měsíc v rozsahu poslední vydaný ranking. Měsíce, kdy žádný nevyšel, chybí. */
function datesInRange(array $published, string $from, string $to): array {
    $fromMonth = substr(min($from, $to), 0, 7);
    $toMonth = substr(max($from, $to), 0, 7);

    $byMonth = [];
    foreach ($published as $date) {
        $month = substr($date, 0, 7);
        if ($month >= $fromMonth && $month <= $toMonth) {
            $byMonth[$month] = $date;
        }
    }
    return array_values($byMonth);
}

/** Data, která v databázi chybí nebo ještě nemusí být konečná. */
function missingDates(PDO $pdo, int $typeId, array $dates): array {
    if (empty($dates)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($dates), '?'));
    // Znovu se stahují měsíce uložené dřív než 10 dní po datu rankingu, protože nemusely být konečné,
    // a prázdné měsíce, dokud nejsou starší než 60 dní. Obnova probíhá nejvýš jednou za 12 hodin.
    $stmt = $pdo->prepare("
        SELECT ranking_date FROM ranking_snapshots
        WHERE type_id = ? AND ranking_date IN ($placeholders)
          AND (rows_count > 0 OR ranking_date < NOW() - INTERVAL 60 DAY)
          AND (fetched_at >= ranking_date + INTERVAL 11 DAY OR fetched_at > NOW() - INTERVAL 12 HOUR)
          AND fetched_at >= ?
    ");
    $stmt->execute(array_merge([$typeId], $dates, [STORED_VALID_FROM]));
    return array_values(array_diff($dates, array_column($stmt->fetchAll(), 'ranking_date')));
}

/**
 * Kdo je v žebříčku mužů i žen (závodil v obou kategoriích), patří do toho podle registračky:
 * ženy mají poslední dvojčíslí od 50.
 */
function mergeGenders(array $rowsM, array $rowsF): array {
    $byReg = array_column($rowsM, null, 'reg_no');
    foreach ($rowsF as $row) {
        $isWoman = (int)substr($row['reg_no'], -2) >= 50;
        if ($isWoman || !isset($byReg[$row['reg_no']])) {
            $byReg[$row['reg_no']] = $row;
        }
    }
    return array_values($byReg);
}

/** Stáhne nejvýš $limit chybějících měsíců a vrátí, kolik jich uložil. */
function syncDates(PDO $pdo, int $typeId, array $dates, int $limit): int {
    $missing = missingDates($pdo, $typeId, $dates);
    // Když už stahuje jiný návštěvník, druhé stahování by ORIS jen zatěžovalo.
    if (empty($missing) || !$pdo->query("SELECT GET_LOCK('rank-graph-sync', 0)")->fetchColumn()) {
        return 0;
    }

    $synced = 0;
    $delRows = $pdo->prepare('DELETE FROM rankings WHERE type_id = ? AND ranking_date = ?');

    $insRow = $pdo->prepare("
        INSERT INTO rankings (type_id, ranking_date, reg_no, name, club, gender, rank_pos)
        VALUES (:type_id, :ranking_date, :reg_no, :name, :club, :gender, :rank_pos)
        ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            club = VALUES(club),
            gender = VALUES(gender),
            rank_pos = VALUES(rank_pos)
    ");

    $insSnap = $pdo->prepare("
        INSERT INTO ranking_snapshots (type_id, ranking_date, rows_count)
        VALUES (:type_id, :ranking_date, :rows_count)
        ON DUPLICATE KEY UPDATE rows_count = VALUES(rows_count), fetched_at = NOW()
    ");

    foreach (array_reverse($missing) as $date) { // od nejnovějších
        if ($synced >= $limit) {
            break;
        }

        $rowsM = fetchCsvForGender($date, $typeId, 'M');
        $rowsF = $rowsM === null ? null : fetchCsvForGender($date, $typeId, 'F');
        if ($rowsM === null || $rowsF === null) {
            break; // ORIS neodpovídá, nic se neukládá a zkusí se to příště
        }
        $all = mergeGenders($rowsM, $rowsF);

        $pdo->beginTransaction();
        try {
            $delRows->execute([$typeId, $date]);
            foreach ($all as $r) {
                $insRow->execute([
                    ':type_id' => $typeId,
                    ':ranking_date' => $date,
                    ':reg_no' => $r['reg_no'],
                    ':name' => $r['name'],
                    ':club' => $r['club'],
                    ':gender' => $r['gender'],
                    ':rank_pos' => $r['rank_pos'],
                ]);
            }
            $insSnap->execute([
                ':type_id' => $typeId,
                ':ranking_date' => $date,
                ':rows_count' => count($all),
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Sync transaction error: ' . $e->getMessage());
            continue;
        }

        $synced++;
    }
    $pdo->query("SELECT RELEASE_LOCK('rank-graph-sync')");

    return $synced;
}

if ($action === 'types') {
    $types = [];
    foreach (RANKING_TYPES as $id => $type) {
        $types[] = ['id' => $id] + $type;
    }
    echo json_encode(['types' => $types]);
    exit;
}

if ($action === 'search') {
    $typeId = normalizeTypeId((int)($_GET['type_id'] ?? 2));
    $q = trim((string)($_GET['q'] ?? ''));
    $club = strtoupper(trim((string)($_GET['club'] ?? '')));

    $published = publishedDates($typeId);
    syncDates($pdo, $typeId, array_slice($published, -1), 1);

    if ($club !== '') {
        if (!preg_match('/^[A-Z0-9]{2,6}$/', $club)) {
            echo json_encode(['athletes' => []]);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT reg_no, MAX(name) AS name, club, MAX(gender) AS gender, MIN(rank_pos) AS best_rank
            FROM rankings
            WHERE type_id = :type_id
              AND club = :club
              AND rank_pos IS NOT NULL
              AND rank_pos > 0
            GROUP BY reg_no, club
            HAVING MIN(rank_pos) > 0
            ORDER BY best_rank ASC, name ASC
        ");
        $stmt->execute([':type_id' => $typeId, ':club' => $club]);
        echo json_encode(['athletes' => $stmt->fetchAll()]);
        exit;
    }

    if (mb_strlen($q) < 2) {
        echo json_encode(['athletes' => []]);
        exit;
    }

    $q = mb_substr($q, 0, 80);
    $like = '%' . $q . '%';
    $stmt = $pdo->prepare("
        SELECT reg_no, MAX(name) AS name, club, MAX(gender) AS gender, MIN(rank_pos) AS best_rank
        FROM rankings
        WHERE type_id = :type_id AND (reg_no LIKE :q1 OR name LIKE :q2)
        GROUP BY reg_no, club
        ORDER BY best_rank ASC, name ASC
        LIMIT 30
    ");
    $stmt->execute([':type_id' => $typeId, ':q1' => $like, ':q2' => $like]);
    echo json_encode(['athletes' => $stmt->fetchAll()]);
    exit;
}

if ($action === 'top') {
    $typeId = normalizeTypeId((int)($_GET['type_id'] ?? 2));
    $gender = strtoupper(trim((string)($_GET['gender'] ?? 'M')));
    if (!in_array($gender, ['M', 'F'], true)) {
        $gender = 'M';
    }
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 10)));
    $date = trim((string)($_GET['date'] ?? ''));

    $published = publishedDates($typeId);
    syncDates($pdo, $typeId, array_slice($published, -1), 1);

    if ($date === '') {
        $stmtDate = $pdo->prepare("
            SELECT MAX(ranking_date) AS latest_date
            FROM rankings
            WHERE type_id = :type_id AND gender = :gender AND rank_pos > 0 AND ranking_date <= :newest
        ");
        $stmtDate->execute([':type_id' => $typeId, ':gender' => $gender, ':newest' => end($published) ?: date('Y-m-d')]);
        $date = (string)($stmtDate->fetchColumn() ?: date('Y-m-t'));
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-t');
    }

    $stmt = $pdo->prepare("
        SELECT reg_no, name, club, gender, rank_pos, ranking_date
        FROM rankings
        WHERE type_id = :type_id
          AND gender = :gender
          AND ranking_date = :ranking_date
          AND rank_pos IS NOT NULL
          AND rank_pos > 0
        ORDER BY rank_pos ASC
        LIMIT :lim
    ");
    $stmt->bindValue(':type_id', $typeId, PDO::PARAM_INT);
    $stmt->bindValue(':gender', $gender, PDO::PARAM_STR);
    $stmt->bindValue(':ranking_date', $date, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();

    echo json_encode([
        'date' => $date,
        'gender' => $gender,
        'athletes' => $stmt->fetchAll(),
    ]);
    exit;
}

if ($action === 'series') {
    $typeId = normalizeTypeId((int)($_GET['type_id'] ?? 2));
    ['from' => $minMonth, 'to' => $maxMonth] = RANKING_TYPES[$typeId];
    $from = normalizeYearMonthOrDate((string)($_GET['from'] ?? ''), $minMonth . '-01');
    $to = normalizeYearMonthOrDate((string)($_GET['to'] ?? ''), ($maxMonth ?? date('Y-m')) . '-01');

    $regNosRaw = (string)($_GET['reg_nos'] ?? '');

    $regNos = array_values(array_unique(array_filter(array_map(
        function ($r) {
            $clean = strtoupper(trim($r));
            return preg_match('/^[A-Z0-9]{2,12}$/', $clean) ? $clean : '';
        },
        explode(',', $regNosRaw)
    ))));
    $regNos = array_slice($regNos, 0, 80);

    $published = publishedDates($typeId);
    if (empty($published)) {
        http_response_code(503);
        echo json_encode(['error' => 'ORIS teď neodpovídá, zkuste to prosím později.']);
        exit;
    }
    $dates = datesInRange($published, $from, $to);
    syncDates($pdo, $typeId, $dates, 4);
    // Delší historie se stahuje po částech, stránka si o další řekne sama.
    $remaining = count(missingDates($pdo, $typeId, $dates));

    if (empty($regNos) || empty($dates)) {
        echo json_encode([
            'dates' => $dates,
            'series' => [],
            'remaining' => $remaining,
        ]);
        exit;
    }

    $regPlaceholders = implode(',', array_fill(0, count($regNos), '?'));
    $datePlaceholders = implode(',', array_fill(0, count($dates), '?'));

    $sql = "
        SELECT reg_no, name, ranking_date, rank_pos
        FROM rankings
        WHERE type_id = ?
          AND reg_no IN ($regPlaceholders)
          AND ranking_date IN ($datePlaceholders)
        ORDER BY ranking_date ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$typeId], $regNos, $dates));
    $rows = $stmt->fetchAll();

    $byAthlete = [];
    foreach ($regNos as $reg) {
        $byAthlete[$reg] = [
            'reg_no' => $reg,
            'name' => $reg,
            'points' => array_fill_keys($dates, null),
        ];
    }

    foreach ($rows as $row) {
        $reg = $row['reg_no'];
        if (isset($byAthlete[$reg])) {
            $byAthlete[$reg]['name'] = $row['name'];
            $byAthlete[$reg]['points'][$row['ranking_date']] = (int)$row['rank_pos'];
        }
    }

    $series = [];
    foreach ($byAthlete as $item) {
        $series[] = [
            'reg_no' => $item['reg_no'],
            'name' => $item['name'],
            'data' => array_values($item['points']),
        ];
    }

    echo json_encode([
        'dates' => $dates,
        'series' => $series,
        'remaining' => $remaining,
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Neznama akce API']);
