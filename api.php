<?php
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    echo json_encode(['error' => 'Chybi konfigurace serveru.']);
    exit;
}

require_once __DIR__ . '/config.php';

// Podrobnosti chyb patří do logu, ne návštěvníkům.
ini_set('display_errors', '0');
set_exception_handler(function (Throwable $e) {
    error_log('rank-graph: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Na serveru se něco pokazilo, zkuste to prosím později.']);
});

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

/** Od tohoto roku jsou v ORISu žebříčky, starší registrace k ničemu nejsou. */
const FIRST_REGISTRATION_YEAR = 2013;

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

/**
 * Registrace sekce OB po letech: pod jakou registračkou byl člověk (ORIS ID) v daném roce.
 * Podle nich se spojí umístění závodníka, který změnil oddíl. Z ORISu se nic dalšího neukládá.
 */
function hasRegistrations(PDO $pdo): bool {
    static $has = null;
    if ($has === null) {
        // Účet na hostingu tabulky zakládat nesmí, bez nich se jen nespojí čáry po změně oddílu.
        try {
            $pdo->query('SELECT 1 FROM registrations LIMIT 1');
            $pdo->query('SELECT 1 FROM registration_years LIMIT 1');
            $has = true;
        } catch (PDOException $e) {
            $has = false;
        }
    }
    return $has;
}

/** Roky, které chybí nebo se ještě mění. Letošek se obnovuje jednou za týden, uzavřený rok už ne. */
function missingRegistrationYears(PDO $pdo): array {
    if (!hasRegistrations($pdo)) {
        return [];
    }
    $done = $pdo->query("
        SELECT year FROM registration_years
        WHERE fetched_at >= MAKEDATE(year + 1, 2) OR fetched_at > NOW() - INTERVAL 7 DAY
    ")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_diff(range((int)date('Y'), FIRST_REGISTRATION_YEAR), array_map('intval', $done)));
}

/** Stáhne registrace jednoho roku. Seznam má přes 1 MB a ORIS ho někdy skládá i desítky sekund. */
function syncRegistrationYear(PDO $pdo, int $year): bool {
    $ch = curl_init('https://oris.ceskyorientak.cz/API/?' . http_build_query([
        'format' => 'json',
        'method' => 'getRegistration',
        'sport' => 1,
        'year' => $year,
    ]));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 50,
        CURLOPT_USERAGENT => 'ORIS-Ranking-App/1.1',
    ]);
    $answer = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    if (($answer['Status'] ?? '') !== 'OK') {
        return false;
    }

    $rows = [];
    foreach ((array)($answer['Data'] ?? []) as $item) {
        $reg = strtoupper(trim((string)($item['RegNo'] ?? '')));
        $id = (int)($item['UserID'] ?? 0);
        if ($id > 0 && preg_match('/^[A-Z0-9]{3}\d{4}$/', $reg)) {
            $rows[$reg] = [$year, $reg, $id, substr($reg, 0, 3)];
        }
    }

    $pdo->beginTransaction();
    try {
        // Prázdná odpověď nesmí smazat rok, který už je uložený.
        if ($rows) {
            $pdo->prepare('DELETE FROM registrations WHERE year = ?')->execute([$year]);
            foreach (array_chunk($rows, 500) as $chunk) {
                $values = implode(',', array_fill(0, count($chunk), '(?,?,?,?)'));
                $pdo->prepare("INSERT INTO registrations (year, reg_no, oris_id, club) VALUES $values")
                    ->execute(array_merge(...$chunk));
            }
        }
        $pdo->prepare('REPLACE INTO registration_years (year, rows_count, fetched_at) VALUES (?, ?, NOW())')
            ->execute([$year, count($rows)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Registration sync error: ' . $e->getMessage());
        return false;
    }
    return true;
}

/**
 * Ke každé registračce člověk, kterému patří: 'reg' je jeho poslední registračka a 'years' rok => registračka.
 * Když registračku měli postupně dva lidé, platí ten poslední. Kdo v registracích není, má jen tu svoji.
 */
function findPeople(PDO $pdo, array $regNos): array {
    $people = [];
    foreach ($regNos as $reg) {
        $people[$reg] = ['id' => 0, 'reg' => $reg, 'years' => []];
    }
    if (!$regNos || !hasRegistrations($pdo)) {
        return $people;
    }

    $marks = implode(',', array_fill(0, count($regNos), '?'));
    $stmt = $pdo->prepare("SELECT reg_no, oris_id FROM registrations WHERE reg_no IN ($marks) ORDER BY year");
    $stmt->execute($regNos);
    $idByReg = array_column($stmt->fetchAll(), 'oris_id', 'reg_no');
    if (!$idByReg) {
        return $people;
    }

    $ids = array_values(array_unique($idByReg));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT oris_id, year, reg_no FROM registrations WHERE oris_id IN ($marks) ORDER BY year");
    $stmt->execute($ids);
    $yearsById = [];
    foreach ($stmt->fetchAll() as $row) {
        $yearsById[$row['oris_id']][(int)$row['year']] = $row['reg_no'];
    }
    foreach ($idByReg as $reg => $id) {
        $people[$reg] = ['id' => (int)$id, 'reg' => end($yearsById[$id]), 'years' => $yearsById[$id]];
    }
    return $people;
}

/** Závodníci z hledání, každý jednou a pod poslední registračkou. */
function mergeAthletes(PDO $pdo, array $rows): array {
    $people = findPeople($pdo, array_column($rows, 'reg_no'));
    $merged = [];
    foreach ($rows as $row) {
        $reg = $people[$row['reg_no']]['reg'];
        $isCurrent = $row['reg_no'] === $reg;
        $best = min((int)$row['best_rank'], $merged[$reg]['best_rank'] ?? PHP_INT_MAX);
        if (!isset($merged[$reg]) || $isCurrent) {
            $merged[$reg] = ['reg_no' => $reg, 'club' => substr($reg, 0, 3)] + $row;
        }
        $merged[$reg]['best_rank'] = $best;
    }
    return array_values($merged);
}

/** Registračky, pod kterými může být člověk v žebříčku z daného roku, od nejpravděpodobnější. */
function regsForYear(array $person, int $year): array {
    if (isset($person['years'][$year])) {
        return [$person['years'][$year]];
    }
    if (!$person['years']) {
        return [$person['reg']];
    }
    // Rok bez registrace: v žebříčku ještě může být z loňska.
    $years = $person['years'];
    uksort($years, fn($a, $b) => [abs($a - $year), $a] <=> [abs($b - $year), $b]);
    return array_values(array_unique($years));
}

if ($action === 'types') {
    $types = [];
    foreach (RANKING_TYPES as $id => $type) {
        $types[] = ['id' => $id] + $type;
    }
    echo json_encode(['types' => $types]);
    exit;
}

// Stránka si o chybějící roky řekne sama, po jednom na požadavek.
if ($action === 'registrations') {
    $missing = missingRegistrationYears($pdo);
    $synced = false;
    if ($missing && $pdo->query("SELECT GET_LOCK('rank-graph-registrations', 0)")->fetchColumn()) {
        $synced = syncRegistrationYear($pdo, $missing[0]);
        $pdo->query("SELECT RELEASE_LOCK('rank-graph-registrations')");
    }
    echo json_encode(['synced' => $synced ? $missing[0] : null, 'remaining' => count($missing) - ($synced ? 1 : 0)]);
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
        echo json_encode(['athletes' => mergeAthletes($pdo, $stmt->fetchAll())]);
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
    echo json_encode(['athletes' => mergeAthletes($pdo, $stmt->fetchAll())]);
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
    $athletes = $stmt->fetchAll();
    $people = findPeople($pdo, array_column($athletes, 'reg_no'));
    foreach ($athletes as &$athlete) {
        $athlete['reg_no'] = $people[$athlete['reg_no']]['reg'];
    }
    unset($athlete);

    echo json_encode([
        'date' => $date,
        'gender' => $gender,
        'athletes' => $athletes,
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

    $asked = findPeople($pdo, $regNos);
    $people = [];
    foreach ($asked as $reg => $person) {
        $people[$person['reg']] ??= $person + ['aliases' => []];
        $people[$person['reg']]['aliases'][] = $reg;
    }

    $allRegs = [];
    foreach ($people as $person) {
        $allRegs = array_merge($allRegs, [$person['reg']], array_values($person['years']));
    }
    $allRegs = array_values(array_unique($allRegs));
    $regPlaceholders = implode(',', array_fill(0, count($allRegs), '?'));
    $datePlaceholders = implode(',', array_fill(0, count($dates), '?'));

    $stmt = $pdo->prepare("
        SELECT reg_no, name, ranking_date, rank_pos
        FROM rankings
        WHERE type_id = ?
          AND reg_no IN ($regPlaceholders)
          AND ranking_date IN ($datePlaceholders)
    ");
    $stmt->execute(array_merge([$typeId], $allRegs, $dates));
    $ranks = [];
    foreach ($stmt->fetchAll() as $row) {
        $ranks[$row['reg_no']][$row['ranking_date']] = $row;
    }

    // Stejnou registračku mohl v jiném roce mít někdo jiný, jeho umístění sem nepatří.
    $owners = [];
    if (hasRegistrations($pdo)) {
        $stmt = $pdo->prepare("SELECT year, reg_no, oris_id FROM registrations WHERE reg_no IN ($regPlaceholders)");
        $stmt->execute($allRegs);
        foreach ($stmt->fetchAll() as $row) {
            $owners[$row['reg_no']][(int)$row['year']] = (int)$row['oris_id'];
        }
    }

    $series = [];
    foreach ($people as $person) {
        $item = ['reg_no' => $person['reg'], 'aliases' => $person['aliases'], 'name' => $person['reg'], 'data' => [], 'clubs' => []];
        foreach ($dates as $date) {
            $year = (int)substr($date, 0, 4);
            $row = null;
            foreach (regsForYear($person, $year) as $reg) {
                if (isset($ranks[$reg][$date]) && ($owners[$reg][$year] ?? $person['id']) === $person['id']) {
                    $row = $ranks[$reg][$date];
                    $item['name'] = $row['name'];
                    break;
                }
            }
            $item['data'][] = $row ? (int)$row['rank_pos'] : null;
            $item['clubs'][] = $row ? substr($row['reg_no'], 0, 3) : null;
        }
        $series[] = $item;
    }

    echo json_encode([
        'dates' => $dates,
        'series' => $series,
        'remaining' => $remaining,
        'registrations_due' => count(missingRegistrationYears($pdo)) > 0,
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Neznama akce API']);
