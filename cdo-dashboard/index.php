<?php
/**
 * 
 * CDO Dashboard — Live Command Center (Neon Dark Theme)
 * Data: live MCC report tables with a From/To date-range filter.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'auth.php';
global $pdo;

$stationId = $_SESSION['station_id'] ?? 1;
$tz        = new DateTimeZone('Asia/Kolkata');
$today     = new DateTimeImmutable('now', $tz);

/* ------------------------------------------------------------------ */
/* 0. DATE RANGE FILTER (From / To) + previous period for deltas      */
/* ------------------------------------------------------------------ */
$rangeEnd   = (isset($_GET['to'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']))   ? $_GET['to']   : $today->format('Y-m-d');
$rangeStart = (isset($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'])) ? $_GET['from'] : $today->modify('-6 days')->format('Y-m-d');
if ($rangeStart > $rangeEnd) {
    [$rangeStart, $rangeEnd] = [$rangeEnd, $rangeStart];
}
$startDt   = new DateTimeImmutable($rangeStart);
$endDt     = new DateTimeImmutable($rangeEnd);
$rangeDays = (int) $startDt->diff($endDt)->format('%a') + 1;

$prevEndDt  = $startDt->modify('-1 day');
$prevStartF = $prevEndDt->modify('-' . ($rangeDays - 1) . ' days')->format('Y-m-d');
$prevEndF   = $prevEndDt->format('Y-m-d');

// Editor-maintained dashboard counts.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS cdo_dashboard_counts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        station_id INT NOT NULL,
        report_date DATE NOT NULL,
        toiletries_count INT NOT NULL DEFAULT 0,
        acwp_manpower_count INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_cdo_dashboard_counts_station_date (station_id, report_date),
        KEY idx_cdo_dashboard_counts_date (report_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {}

$dashboardCounts = ['toiletries' => 0, 'acwp' => 0];
$dashboardCountsPrev = ['toiletries' => 0, 'acwp' => 0];
try {
    $countStmt = $pdo->prepare("SELECT COALESCE(SUM(toiletries_count), 0), COALESCE(SUM(acwp_manpower_count), 0)
        FROM cdo_dashboard_counts WHERE station_id = :sid AND report_date BETWEEN :from_date AND :to_date");
    $countStmt->execute([':sid' => $stationId, ':from_date' => $rangeStart, ':to_date' => $rangeEnd]);
    [$dashboardCounts['toiletries'], $dashboardCounts['acwp']] = array_map('intval', $countStmt->fetch(PDO::FETCH_NUM) ?: [0, 0]);
    $countStmt->execute([':sid' => $stationId, ':from_date' => $prevStartF, ':to_date' => $prevEndF]);
    [$dashboardCountsPrev['toiletries'], $dashboardCountsPrev['acwp']] = array_map('intval', $countStmt->fetch(PDO::FETCH_NUM) ?: [0, 0]);
} catch (Throwable $e) {}

$qsToday = '?from=' . $today->format('Y-m-d') . '&to=' . $today->format('Y-m-d');
$qs7     = '?from=' . $today->modify('-6 days')->format('Y-m-d') . '&to=' . $today->format('Y-m-d');
$qs30    = '?from=' . $today->modify('-29 days')->format('Y-m-d') . '&to=' . $today->format('Y-m-d');

$scoreRe = '^[0-9]+(\\.[0-9]+)?$';

$mccPctDelta = function ($cur, $prev): float {
    $cur = floatval($cur);
    $prev = floatval($prev);
    if ($prev <= 0) {
        return $cur > 0 ? 100.0 : 0.0;
    }
    return round((($cur - $prev) / $prev) * 100, 1);
};

/* ------------------------------------------------------------------ */
/* 1. OPERATION CATEGORIES + PERIOD AGGREGATES                        */
/* ------------------------------------------------------------------ */
// Fetch active report module keys & subreport urls for current station dynamically
$activeReportIds = [];
$activeAppKeys = [];
$activeSubreportUrls = [];
$reportNames = [];
try {
    $st = $pdo->prepare("SELECT report_id, report_name, app_key FROM mcc_reports WHERE station_id = :sid AND status = 'Active'");
    $st->execute([':sid' => $stationId]);
    $repRows = $st->fetchAll(PDO::FETCH_ASSOC);
    $activeReportIds = array_column($repRows, 'report_id');
    $activeAppKeys = array_column($repRows, 'app_key');
    foreach ($repRows as $r) {
        $reportNames[$r['report_id']] = $r['report_name'];
        if (!empty($r['app_key'])) {
            $reportNames[$r['app_key']] = $r['report_name'];
        }
    }

    if (!empty($activeReportIds)) {
        $inClause = implode(',', array_map('intval', $activeReportIds));
        $subSt = $pdo->query("SELECT report_url, aap_key FROM mcc_subreports WHERE report_id IN ($inClause) AND status = 'Active'");
        $subRows = $subSt->fetchAll(PDO::FETCH_ASSOC);
        $activeSubreportUrls = array_column($subRows, 'report_url');
    }
} catch (Exception $e) {}

$hasNormal    = in_array('normal_cleaning', $activeAppKeys) || in_array(1, $activeReportIds) || in_array('normal-report.php', $activeSubreportUrls);
$hasIntensive = in_array('intensive_cleaning', $activeAppKeys) || in_array(2, $activeReportIds) || in_array('intensive-report.php', $activeSubreportUrls) || in_array('intensive_scorecard_2.php', $activeSubreportUrls);
$hasDc        = in_array('dc_cleaning', $activeAppKeys) || in_array(3, $activeReportIds) || in_array('DC-Scorecard.php', $activeSubreportUrls);
$hasPrt       = in_array('prt_cleaning', $activeAppKeys) || in_array(4, $activeReportIds) || in_array('Platform-Return-TrainsScorecard.php', $activeSubreportUrls);
$hasPantry    = in_array('pantry_car', $activeAppKeys) || in_array(5, $activeReportIds) || in_array('intensive_pantry_scorecard.php', $activeSubreportUrls);
$hasVande     = in_array('vande_bharat_modules', $activeAppKeys) || in_array(7, $activeReportIds) || in_array('vande-bharat-report.php', $activeSubreportUrls);

// Score-card sources must follow the station's assigned subreports. A parent
// module assignment alone must not make every chemical/machine/manpower score
// contribute to the overall cards.
$hasNormalChem = in_array('chemical-report.php', $activeSubreportUrls, true);
$hasIntensiveChem = in_array('intensive-chemical-report.php', $activeSubreportUrls, true);
$hasPrtChem = in_array('Platform-Return-Chemical.php', $activeSubreportUrls, true);
$hasDcChem = in_array('dc-chemical.php', $activeSubreportUrls, true);
$hasPantryChem = in_array('pantry-chemical.php', $activeSubreportUrls, true);
$hasVandeChem = in_array('vande-bharat-chemical.php', $activeSubreportUrls, true);

$hasNormalMachine = in_array('machine-report.php', $activeSubreportUrls, true);
$hasIntensiveMachine = in_array('machine-report-intensive.php', $activeSubreportUrls, true);
$hasPrtMachine = in_array('Platform-Return-Machine.php', $activeSubreportUrls, true);
$hasDcMachine = in_array('dc-machine.php', $activeSubreportUrls, true);
$hasPantryMachine = in_array('pantry-machine.php', $activeSubreportUrls, true);
$hasVandeMachine = in_array('vande-bharat-machine.php', $activeSubreportUrls, true);

$hasManpowerScore = in_array('man-power-log.php', $activeSubreportUrls, true)
    || in_array('biometeric_manpower_log.php', $activeSubreportUrls, true);

// Detect which intensive scorecard table is configured (scorecard 1 vs scorecard 2)
$intensiveTable = (in_array('intensive-report.php', $activeSubreportUrls) && !in_array('intensive_scorecard_2.php', $activeSubreportUrls))
    ? 'mcc_intensive_scorecard_report'
    : 'mcc_intensive_scorecard_2_report';

$categories = [];

if ($hasNormal) {
    // 1. Normal Cleaning (Interior / general)
    $categories['normal'] = [
        'label'      => 'Normal Cleaning',
        'short'      => 'Normal',
        'table'      => 'mcc_normal_scorecard_report',
        'filter_sql' => "sub_parameter_id IN (SELECT id FROM mcc_normal_scorecard_sub_param WHERE parameter_id IN (SELECT id FROM mcc_normal_scorecard_param WHERE parameter_name LIKE '%Interior%'))",
        'color'      => '#2f8bff',
        'icon'       => 'bi-bus-front-fill'
    ];
}

if ($hasIntensive) {
    $intLabel = $reportNames['intensive_cleaning'] ?? $reportNames[2] ?? 'Intensive Cleaning';
    $categories['intensive'] = ['label' => $intLabel, 'short' => 'Intensive', 'table' => $intensiveTable, 'color' => '#a55eea', 'icon' => 'bi-droplet-fill'];
}

if ($hasNormal) {
    // 2. Exterior washing without acwp (Exterior Washing / Cleaning) - displayed after Intensive Cleaning
    $categories['normal_ext'] = [
        'label'      => 'Exterior washing without acwp',
        'short'      => 'Ext Washing',
        'table'      => 'mcc_normal_scorecard_report',
        'filter_sql' => "sub_parameter_id IN (SELECT id FROM mcc_normal_scorecard_sub_param WHERE parameter_id IN (SELECT id FROM mcc_normal_scorecard_param WHERE parameter_name LIKE '%Exterior%'))",
        'color'      => '#00d2d3',
        'icon'       => 'bi-water'
    ];
}

if ($hasDc) {
    $dcLabel = $reportNames['dc_cleaning'] ?? $reportNames[3] ?? 'Depot Cleaning';
    $categories['dc'] = ['label' => $dcLabel, 'short' => 'Depot', 'table' => 'dc_mcc_report', 'color' => '#10b981', 'icon' => 'bi-shield-check', 'unit' => 'Depot Cleaned'];
}

if ($hasPrt) {
    $prtLabel = $reportNames['prt_cleaning'] ?? $reportNames[4] ?? 'PFTA Trains';
    $categories['prt'] = ['label' => $prtLabel, 'short' => 'PFTA', 'table' => 'mcc_prt_scorecard_report', 'color' => '#ffaa2b', 'icon' => 'bi-person-workspace'];
}

if ($hasPantry) {
    $pantryLabel = $reportNames['pantry_car'] ?? $reportNames[5] ?? 'Pantry Car';
    $categories['pantry'] = ['label' => $pantryLabel, 'short' => 'Pantry Car', 'table' => 'mcc_intensive_pantry_report', 'color' => '#22e07c', 'icon' => 'bi-egg-fried'];
}

if ($hasVande) {
    $vbLabel = $reportNames['vande_bharat_modules'] ?? $reportNames[7] ?? 'Vande Bharat';
    $categories['vande'] = ['label' => $vbLabel, 'short' => 'Vande Bharat', 'table' => 'mcc_vb_scorecard_report', 'color' => '#22d3ee', 'icon' => 'bi-train-front-fill'];
}

$mccAggregate = function (string $table, string $from, string $to, ?string $filterSql = null) use ($pdo, $stationId, $scoreRe): array {
    $out = ['trains' => 0, 'rakes' => 0, 'coaches' => 0, 'score' => 0.0];
    try {
        if ($table === 'dc_mcc_report') {
            $st = $pdo->prepare("
                SELECT COUNT(DISTINCT token_id) AS rakes,
                       COUNT(DISTINCT token_id) AS trains,
                       COUNT(DISTINCT token_id) AS coaches,
                       AVG(rating) AS avg_score
                FROM dc_mcc_report
                WHERE station_id = :sid AND report_date BETWEEN :f AND :t
            ");
            $st->execute([':sid' => $stationId, ':f' => $from, ':t' => $to]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $out['trains']  = intval($r['trains']  ?? 0);
            $out['rakes']   = intval($r['rakes']   ?? 0);
            $out['coaches'] = intval($r['coaches'] ?? 0);
            $out['score']   = ($r['avg_score'] !== null)
                ? round(min(100, max(0, (floatval($r['avg_score']) / 3) * 100)), 1)
                : 0.0;
        } else {
            $extraWhere = !empty($filterSql) ? " AND ({$filterSql})" : "";
            $st = $pdo->prepare("
                SELECT COUNT(DISTINCT train_no)  AS trains,
                       COUNT(DISTINCT token_id)  AS rakes,
                       COUNT(DISTINCT CASE
                           WHEN NULLIF(TRIM(coach_no), '') IS NOT NULL
                           THEN CONCAT(report_date, '|', COALESCE(token_id, ''), '|', TRIM(coach_no))
                       END) AS coaches,
                       AVG(CASE WHEN score_value REGEXP '{$scoreRe}'
                           THEN CAST(score_value AS DECIMAL(8,2)) ELSE NULL END) AS avg_score
                FROM {$table}
                WHERE station_id = :sid AND report_date BETWEEN :f AND :t {$extraWhere}
            ");
            $st->execute([':sid' => $stationId, ':f' => $from, ':t' => $to]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $out['trains']  = intval($r['trains']  ?? 0);
            $out['rakes']   = intval($r['rakes']   ?? 0);
            $out['coaches'] = intval($r['coaches'] ?? 0);
            $out['score']   = ($r['avg_score'] !== null)
                ? round(min(100, max(0, (floatval($r['avg_score']) / 3) * 100)), 1)
                : 0.0;
        }
    } catch (Exception $e) {}
    return $out;
};

$catStats     = [];
$catStatsPrev = [];
foreach ($categories as $key => $cat) {
    $catStats[$key]     = $mccAggregate($cat['table'], $rangeStart, $rangeEnd, $cat['filter_sql'] ?? null);
    $catStatsPrev[$key] = $mccAggregate($cat['table'], $prevStartF, $prevEndF, $cat['filter_sql'] ?? null);
}

// Exterior washing without ACWP is retained as a dashboard option, but it is
// intentionally excluded from live counts and score activity.
if (isset($catStats['normal_ext'])) {
    $catStats['normal_ext'] = ['trains' => 0, 'rakes' => 0, 'coaches' => 0, 'score' => 0.0];
    $catStatsPrev['normal_ext'] = ['trains' => 0, 'rakes' => 0, 'coaches' => 0, 'score' => 0.0];
}

/* ------------------------------------------------------------------ */
/* 2. OVERALL CHEMICAL SCORE (qty_used vs target qty)                 */
/* ------------------------------------------------------------------ */
$chemicalPairs = [];
if ($hasNormalChem) {
    $chemicalPairs[] = ['mcc_chemical_report', 'mcc_chemical_target', 1];
}
if ($hasIntensiveChem) {
    $chemicalPairs[] = ['mcc_chemical_report', 'mcc_chemical_target', 2];
}
if ($hasPrtChem) {
    $chemicalPairs[] = ['mcc_chemical_report', 'mcc_chemical_target', 4];
}
if ($hasDcChem) {
    $chemicalPairs[] = ['mcc_chemical_report', 'mcc_chemical_target', 6];
}
if ($hasPantryChem) {
    $chemicalPairs[] = ['mcc_chemical_report', 'mcc_chemical_target', 3];
}
if ($hasVandeChem) {
    $chemicalPairs[] = ['mcc_chemical_report', 'mcc_chemical_target', 5];
}

$mccChem = function (string $reportTable, string $targetTable, int $chemicalTypeId, string $from, string $to) use ($pdo, $stationId): float {
    $sqls = [
        "SELECT COALESCE(SUM(r.qty_used), 0) AS used, COALESCE(SUM(t.`qty(ml)`), 0) AS tgt
           FROM {$reportTable} r
           JOIN {$targetTable} t ON t.parameter_id = r.parameter_id AND t.station_id = r.station_id
            AND t.chemical_type_id = :chemical_type_id
            AND t.effective_from <= r.report_date AND (t.effective_to IS NULL OR t.effective_to >= r.report_date)
          WHERE r.station_id = :sid AND r.chemical_type_id = :chemical_type_id_report AND r.report_date BETWEEN :f AND :t",
        "SELECT COALESCE(SUM(r.qty_used), 0) AS used, COALESCE(SUM(t.`qty(ml)`), 0) AS tgt
           FROM {$reportTable} r
           JOIN {$targetTable} t ON t.parameter_id = r.parameter_id AND t.station_id = r.station_id
            AND t.chemical_type_id = :chemical_type_id
            AND t.id IN (SELECT MAX(x.id) FROM {$targetTable} x WHERE x.station_id = r.station_id AND x.chemical_type_id = :chemical_type_id_sub GROUP BY x.parameter_id)
          WHERE r.station_id = :sid AND r.chemical_type_id = :chemical_type_id_report AND r.report_date BETWEEN :f AND :t",
    ];
    foreach ($sqls as $sql) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([
                ':sid' => $stationId,
                ':chemical_type_id' => $chemicalTypeId,
                ':chemical_type_id_sub' => $chemicalTypeId,
                ':chemical_type_id_report' => $chemicalTypeId,
                ':f' => $from,
                ':t' => $to,
            ]);
            $r   = $st->fetch(PDO::FETCH_ASSOC);
            $used = floatval($r['used'] ?? 0);
            $tgt  = floatval($r['tgt'] ?? 0);
            return ($tgt > 0) ? round(min(100.0, ($used / $tgt) * 100), 1) : 0.0;
        } catch (Exception $e) {
            continue;
        }
    }
    return 0.0;
};

$chemScores = []; $chemScoresPrev = [];
foreach ($chemicalPairs as $cp) {
    $chemScores[]     = $mccChem($cp[0], $cp[1], $cp[2], $rangeStart, $rangeEnd);
    $chemScoresPrev[] = $mccChem($cp[0], $cp[1], $cp[2], $prevStartF, $prevEndF);
}
$chemActive = array_filter($chemScores, fn($v) => $v > 0);
$chemicalScore = $chemActive ? round(array_sum($chemActive) / count($chemActive), 1) : 0.0;
$chemActivePrev = array_filter($chemScoresPrev, fn($v) => $v > 0);
$chemicalScorePrev = $chemActivePrev ? round(array_sum($chemActivePrev) / count($chemActivePrev), 1) : 0.0;

/* ------------------------------------------------------------------ */
/* 3. OVERALL MACHINE SCORE (used_status Y compliance)                */
/* ------------------------------------------------------------------ */
$machineTables = [];
if ($hasNormalMachine) {
    $machineTables[] = 'NORMAL';
}
if ($hasIntensiveMachine) {
    $machineTables[] = 'INTENSIVE';
}
if ($hasDcMachine) {
    $machineTables[] = 'DC';
}
if ($hasPrtMachine) {
    $machineTables[] = 'PRT';
}
if ($hasPantryMachine) {
    $machineTables[] = 'PANTRY';
}
if ($hasVandeMachine) {
    $machineTables[] = 'VB';
}

$mccMachine = function (string $type, string $from, string $to) use ($pdo, $stationId): float {
    require_once __DIR__ . '/../includes/MachineReports.php';
    return (new MachineReports($pdo))->summary((int)$stationId, $type, $from, $to)['score'];
};

$machScores = []; $machScoresPrev = [];
foreach ($machineTables as $mt) {
    $machScores[]     = $mccMachine($mt, $rangeStart, $rangeEnd);
    $machScoresPrev[] = $mccMachine($mt, $prevStartF, $prevEndF);
}
$machActive = array_filter($machScores, fn($v) => $v > 0);
$machineScore = $machActive ? round(array_sum($machActive) / count($machActive), 1) : 0.0;
$machActivePrev = array_filter($machScoresPrev, fn($v) => $v > 0);
$machineScorePrev = $machActivePrev ? round(array_sum($machActivePrev) / count($machActivePrev), 1) : 0.0;

/* ------------------------------------------------------------------ */
/* 4. OVERALL MANPOWER SCORE (attendance)                             */
/* ------------------------------------------------------------------ */
$manpowerScore = 0.0; $manpowerScorePrev = 0.0;
$manpowerPresent = 0; $manpowerTarget = 0;
if ($hasManpowerScore) try {
    $bioTargetStmt = $pdo->prepare("SELECT COALESCE(SUM(target_qty),0) FROM biometric_manpower_target WHERE station_id=:sid AND target_date BETWEEN :fmonth AND :tmonth");
    $bioTargetStmt->execute([':sid'=>$stationId, ':fmonth'=>date('Y-m-01',strtotime($rangeStart)), ':tmonth'=>date('Y-m-01',strtotime($rangeEnd))]);
    $monthlyTarget = (float)$bioTargetStmt->fetchColumn();
    $rangeDaysForTarget = max(1, (int)((strtotime($rangeEnd)-strtotime($rangeStart))/86400)+1);
    $manpowerTarget = $monthlyTarget * $rangeDaysForTarget;
    $bioActualStmt = $pdo->prepare("SELECT COUNT(DISTINCT a.employee_code) FROM attendance_logs a JOIN mcc_employee e ON e.employee_id=a.employee_code WHERE e.station_id=:sid AND DATE(a.punch_time) BETWEEN :f AND :t");
    $bioActualStmt->execute([':sid'=>$stationId, ':f'=>$rangeStart, ':t'=>$rangeEnd]);
    $manpowerPresent = (int)$bioActualStmt->fetchColumn();
    if ($manpowerTarget > 0) $manpowerScore = round(min(100.0, ($manpowerPresent / $manpowerTarget) * 100), 1);
} catch (Exception $e) {}

/* ------------------------------------------------------------------ */
/* 5. CLEANING SCORE TREND (per-category daily series)                */
/* ------------------------------------------------------------------ */
$trendDates = [];
for ($i = 0; $i < $rangeDays; $i++) {
    $trendDates[] = $startDt->modify("+{$i} days")->format('Y-m-d');
}
$trendSeries = [];
foreach ($categories as $key => $cat) {
    $daily = array_fill_keys($trendDates, null);
    try {
        if ($cat['table'] === 'dc_mcc_report') {
            $st = $pdo->prepare("
                SELECT report_date,
                       AVG(rating) AS avg_score
                FROM dc_mcc_report
                WHERE station_id = :sid AND report_date BETWEEN :f AND :t
                GROUP BY report_date
            ");
        } else {
            $extraWhere = !empty($cat['filter_sql']) ? " AND ({$cat['filter_sql']})" : "";
            $st = $pdo->prepare("
                SELECT report_date,
                       AVG(CASE WHEN score_value REGEXP '{$scoreRe}'
                           THEN CAST(score_value AS DECIMAL(8,2)) ELSE NULL END) AS avg_score
                FROM {$cat['table']}
                WHERE station_id = :sid AND report_date BETWEEN :f AND :t {$extraWhere}
                GROUP BY report_date
            ");
        }
        $st->execute([':sid' => $stationId, ':f' => $rangeStart, ':t' => $rangeEnd]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (array_key_exists($row['report_date'], $daily) && $row['avg_score'] !== null) {
                $daily[$row['report_date']] = round(min(100, max(0, (floatval($row['avg_score']) / 3) * 100)), 1);
            }
        }
    } catch (Exception $e) {}
    $trendSeries[$key] = $daily;
}

/* SVG geometry (viewBox 0 0 560 190, plot area x:36-548, y:14-152) */
$n = count($trendDates);
$stepX = $n > 1 ? 512 / ($n - 1) : 0;
$mccXY = function ($i, $v) use ($stepX) {
    $x = 36 + ($i * $stepX);
    $y = 152 - (floatval($v) * 1.38);
    return [round($x, 1), round($y, 1)];
};
$trendLines = []; $trendDots = [];
foreach ($trendSeries as $key => $daily) {
    $pts = []; $dots = [];
    $idx = 0;
    foreach ($daily as $v) {
        if ($v === null) { $idx++; continue; }
        [$x, $y] = $mccXY($idx, $v);
        $pts[]  = $x . ',' . $y;
        $dots[] = ['x' => $x, 'y' => $y, 'v' => $v];
        $idx++;
    }
    $trendLines[$key] = implode(' ', $pts);
    $trendDots[$key]  = $dots;
}
$labelEvery = max(1, (int) ceil($n / 8));
$trendLabels = [];
foreach ($trendDates as $i => $d) {
    if ($i % $labelEvery === 0 || $i === $n - 1) {
        $trendLabels[] = ['x' => 36 + ($i * $stepX), 'text' => (new DateTimeImmutable($d))->format('d M')];
    }
}

/* ------------------------------------------------------------------ */
/* 6. ACTIVITY WISE DISTRIBUTION (donut)                              */
/* ------------------------------------------------------------------ */
$totalCoaches = array_sum(array_column($catStats, 'coaches'));

// Exclude Depot Cleaning (dc) from Activity Wise Distribution as depot cleaning doesn't have trains/coaches
$activityCategories = array_filter($categories, fn($k) => $k !== 'dc', ARRAY_FILTER_USE_KEY);
$totalActivityCoaches = 0;
foreach ($activityCategories as $key => $cat) {
    $totalActivityCoaches += intval($catStats[$key]['coaches'] ?? 0);
}

$donutLegends = [];
$donutCum = 0;
foreach ($activityCategories as $key => $cat) {
    $count = intval($catStats[$key]['coaches'] ?? 0);
    $pct = $totalActivityCoaches > 0 ? round(($count / $totalActivityCoaches) * 100, 1) : 0.0;
    $deg = $totalActivityCoaches > 0 ? ($count / $totalActivityCoaches) * 360 : 0;
    $from = $donutCum;
    $donutCum += $deg;
    $donutLegends[] = [
        'label'   => $cat['label'],
        'color'   => $cat['color'],
        'count'   => $count,
        'pct'     => $pct,
        'gradient'=> "{$from}deg {$donutCum}deg",
    ];
}
$donutGradient = (!empty($donutLegends) && $totalActivityCoaches > 0)
    ? 'conic-gradient(' . implode(', ', array_map(fn($l) => "{$l['color']} {$l['gradient']}", $donutLegends)) . ')'
    : 'conic-gradient(rgba(20, 65, 107, 0.4) 0deg 360deg)';

/* ------------------------------------------------------------------ */
/* 7. TOP PERFORMING TRAINS                                           */
/* ------------------------------------------------------------------ */
$topTrains = [];
foreach ($categories as $key => $cat) {
    if ($cat['table'] === 'dc_mcc_report') continue;
    try {
        $extraWhere = !empty($cat['filter_sql']) ? " AND ({$cat['filter_sql']})" : "";
        $st = $pdo->prepare("
            SELECT train_no,
                   COUNT(DISTINCT coach_no) AS coaches,
                   AVG(CASE WHEN score_value REGEXP '{$scoreRe}'
                       THEN CAST(score_value AS DECIMAL(8,2)) ELSE NULL END) AS avg_score
            FROM {$cat['table']}
            WHERE station_id = :sid AND report_date BETWEEN :f AND :t {$extraWhere}
            GROUP BY train_no
            HAVING avg_score IS NOT NULL
            ORDER BY avg_score DESC
            LIMIT 5
        ");
        $st->execute([':sid' => $stationId, ':f' => $rangeStart, ':t' => $rangeEnd]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $topTrains[] = [
                'train_no' => $r['train_no'],
                'type'     => $cat['label'],
                'color'    => $cat['color'],
                'coaches'  => intval($r['coaches']),
                'score'    => round(min(100, max(0, (floatval($r['avg_score']) / 3) * 100)), 1),
            ];
        }
    } catch (Exception $e) {}
}
usort($topTrains, fn($a, $b) => $b['score'] <=> $a['score']);
$topTrains = array_slice($topTrains, 0, 5);

/* ------------------------------------------------------------------ */
/* 8. QUALITY PARAMETER SCORES (parent parameters, 0-3 scale)         */
/* ------------------------------------------------------------------ */
$qualityParameterSources = [];
if ($hasNormal) {
    $qualityParameterSources[] = ['report' => 'mcc_normal_scorecard_report', 'sub' => 'mcc_normal_scorecard_sub_param', 'param' => 'mcc_normal_scorecard_param'];
}
if ($hasIntensive) {
    if ($intensiveTable === 'mcc_intensive_scorecard_report') {
        $qualityParameterSources[] = ['report' => 'mcc_intensive_scorecard_report', 'sub' => 'mcc_intensive_scorecard_sub_param', 'param' => 'mcc_intensive_scorecard_param'];
    } else {
        $qualityParameterSources[] = ['report' => 'mcc_intensive_scorecard_2_report', 'sub' => 'mcc_intensive_scorecard_2_sub_param', 'param' => 'mcc_intensive_scorecard_2_param'];
    }
}
if ($hasPrt) {
    $qualityParameterSources[] = ['report' => 'mcc_prt_scorecard_report', 'sub' => 'mcc_prt_scorecard_sub_param', 'param' => 'mcc_prt_scorecard_param'];
}
if ($hasPantry) {
    $qualityParameterSources[] = ['report' => 'mcc_intensive_pantry_report', 'sub' => 'mcc_intensive_pantry_sub_param', 'param' => 'mcc_intensive_pantry_param'];
}
if ($hasVande) {
    $qualityParameterSources[] = ['report' => 'mcc_vb_scorecard_report', 'sub' => 'mcc_vb_scorecard_sub_param', 'param' => 'mcc_vb_scorecard_param'];
}
$qualityParameterTotals = [];
foreach ($qualityParameterSources as $src) {
    try {
        $st = $pdo->prepare("
            SELECT p.parameter_name,
                   SUM(CAST(r.score_value AS DECIMAL(8,2))) AS score_sum,
                   COUNT(*) AS score_count
            FROM {$src['report']} r
            JOIN {$src['sub']} sp ON sp.id = r.sub_parameter_id
            JOIN {$src['param']} p ON p.id = sp.parameter_id
            WHERE r.station_id = :sid AND r.report_date BETWEEN :f AND :t
              AND r.score_value REGEXP '^[0-3](\\.[0-9]+)?$'
            GROUP BY p.id, p.parameter_name
        ");
        $st->execute([':sid' => $stationId, ':f' => $rangeStart, ':t' => $rangeEnd]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim($row['parameter_name']);
            if ($name === '') continue;
            if (!isset($qualityParameterTotals[$name])) {
                $qualityParameterTotals[$name] = ['sum' => 0.0, 'count' => 0];
            }
            $qualityParameterTotals[$name]['sum']   += floatval($row['score_sum']);
            $qualityParameterTotals[$name]['count'] += intval($row['score_count']);
        }
    } catch (Exception $e) {}
}

if ($hasDc) {
    try {
        $st = $pdo->prepare("
            SELECT p.parameter_name,
                   SUM(r.rating) AS score_sum,
                   COUNT(*) AS score_count
            FROM dc_mcc_report r
            JOIN dc_mcc_param p ON p.id = r.parameter_id
            WHERE r.station_id = :sid AND r.report_date BETWEEN :f AND :t
            GROUP BY p.id, p.parameter_name
        ");
        $st->execute([':sid' => $stationId, ':f' => $rangeStart, ':t' => $rangeEnd]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim($row['parameter_name']);
            if ($name === '') continue;
            if (!isset($qualityParameterTotals[$name])) {
                $qualityParameterTotals[$name] = ['sum' => 0.0, 'count' => 0];
            }
            $qualityParameterTotals[$name]['sum']   += floatval($row['score_sum']);
            $qualityParameterTotals[$name]['count'] += intval($row['score_count']);
        }
    } catch (Exception $e) {}
}

$qualityParameters = [];
foreach ($qualityParameterTotals as $name => $t) {
    if ($t['count'] <= 0) continue;
    $pct = min(100, max(0, round(($t['sum'] / ($t['count'] * 3)) * 100, 1)));
    $qualityParameters[] = ['name' => $name, 'pct' => $pct, 'count' => $t['count']];
}
usort($qualityParameters, fn($a, $b) => $b['count'] <=> $a['count'] ?: $b['pct'] <=> $a['pct']);
$qualityParameters = array_slice($qualityParameters, 0, 6);

/* ------------------------------------------------------------------ */
/* 9. LIVE ALERTS & LOGS (latest audit activity in range)             */
/* ------------------------------------------------------------------ */
$liveAlerts = [];
foreach ($categories as $key => $cat) {
    try {
        if ($cat['table'] === 'dc_mcc_report') {
            $st = $pdo->prepare("
                SELECT token_id, MAX(created_at) AS last_ts,
                       AVG(rating) AS avg_score
                FROM dc_mcc_report
                WHERE station_id = :sid AND report_date BETWEEN :f AND :t
                GROUP BY token_id
                ORDER BY last_ts DESC
                LIMIT 4
            ");
            $st->execute([':sid' => $stationId, ':f' => $rangeStart, ':t' => $rangeEnd]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $score = ($r['avg_score'] !== null) ? round(min(100, (floatval($r['avg_score']) / 3) * 100), 1) : 0;
                $liveAlerts[] = [
                    'train_no' => 'Depot Inspection #' . ($r['token_id'] ?: '1'),
                    'type'     => $cat['label'],
                    'color'    => $cat['color'],
                    'score'    => $score,
                    'time'     => !empty($r['last_ts']) ? date('d M Y H:i', strtotime($r['last_ts'])) : date('d M Y H:i'),
                ];
            }
        } else {
            $st = $pdo->prepare("
                SELECT train_no, MAX(created_at) AS last_ts,
                       COUNT(DISTINCT coach_no) AS coaches,
                       AVG(CASE WHEN score_value REGEXP '{$scoreRe}'
                           THEN CAST(score_value AS DECIMAL(8,2)) ELSE NULL END) AS avg_score
                FROM {$cat['table']}
                WHERE station_id = :sid AND report_date BETWEEN :f AND :t
                GROUP BY token_id, train_no
                ORDER BY last_ts DESC
                LIMIT 4
            ");
            $st->execute([':sid' => $stationId, ':f' => $rangeStart, ':t' => $rangeEnd]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $score = ($r['avg_score'] !== null) ? round(min(100, (floatval($r['avg_score']) / 3) * 100), 1) : 0;
                $liveAlerts[] = [
                    'train_no' => $r['train_no'] ?: 'Train',
                    'type'     => $cat['label'],
                    'color'    => $cat['color'],
                    'score'    => $score,
                    'time'     => !empty($r['last_ts']) ? date('d M Y H:i', strtotime($r['last_ts'])) : date('d M Y H:i'),
                ];
            }
        }
    } catch (Exception $e) {}
}
usort($liveAlerts, fn($a, $b) => strcmp($b['time'], $a['time']));
$liveAlerts = array_slice($liveAlerts, 0, 5);

/* Overall KPI helpers */
$avgCleaningScore = count(array_filter(array_column($catStats, 'score'))) > 0
    ? round(array_sum(array_column($catStats, 'score')) / count(array_filter(array_column($catStats, 'score'))), 1)
    : 0.0;

$pageTitle = 'MCC Command Center';
include 'header.php';
include 'sidebar.php';
?>

<link rel="stylesheet" href="css/dashboard.css?v=<?= filemtime(__DIR__ . '/css/dashboard.css') ?>">

<main class="app-main">
  <div class="mccx-shell">
    <section class="mccx-grid">

      <!-- 0. Date Range Filter -->
      <section class="mccx-filterbar mccx-card" style="grid-area:filter">
        <form method="get" class="mccx-filter-form">
          <span class="mccx-filter-title"><i class="bi bi-calendar-range"></i></span>
          <span class="mccx-filter-label">Date Range</span>
          <label class="mccx-filter-field"><span class="mccx-filter-label">From</span>
            <input type="date" name="from" value="<?= htmlspecialchars($rangeStart) ?>">
          </label>
          <label class="mccx-filter-field"><span class="mccx-filter-label">To</span>
            <input type="date" name="to" value="<?= htmlspecialchars($rangeEnd) ?>">
          </label>
          <button type="submit" class="mccx-btn-apply"><i class="bi bi-funnel-fill"></i> Apply</button>
          <span class="mccx-filter-chips">
            <a class="mccx-chip <?= ($rangeDays === 1) ? 'on' : '' ?>" href="<?= $qsToday ?>">Today</a>
            <a class="mccx-chip <?= ($rangeDays === 7 && $rangeEnd === $today->format('Y-m-d')) ? 'on' : '' ?>" href="<?= $qs7 ?>">Last 7 Days</a>
            <a class="mccx-chip <?= ($rangeDays === 30 && $rangeEnd === $today->format('Y-m-d')) ? 'on' : '' ?>" href="<?= $qs30 ?>">Last 30 Days</a>
          </span>
        </form>
      </section>

      <!-- 1. KPI Row : Normal / Intensive / Normal Exterior / Depot / PFTA / Pantry / Vande Bharat -->
      <section class="mccx-kpi-row" style="grid-area:kpi">
        <?php foreach ($categories as $key => $cat):
            $stat = $catStats[$key];
            $coachDelta = $mccPctDelta($stat['coaches'], $catStatsPrev[$key]['coaches']);
            $deltaUp = $coachDelta >= 0;
        ?>
        <article class="mccx-kpi mccx-card" style="--ac:<?= $cat['color'] ?>">
          <div class="mccx-kpi-icon"><i class="bi <?= $cat['icon'] ?>"></i></div>
          <div class="mccx-kpi-body">
            <h3><?= $cat['label'] ?></h3>
            <small><?= htmlspecialchars($cat['unit'] ?? ($key === 'dc' || $cat['table'] === 'dc_mcc_report' ? 'Depot Cleaned' : 'Coaches Cleaned')) ?></small>
            <div class="mccx-kpi-value"><?= $stat['coaches'] ?></div>
          </div>
          <div class="mccx-kpi-delta">
            <span class="mccx-delta <?= $deltaUp ? 'up' : 'down' ?>"><i class="bi bi-caret-<?= $deltaUp ? 'up' : 'down' ?>-fill"></i> <?= abs($coachDelta) ?>%</span>
            <span class="mccx-vs">vs previous period</span>
          </div>
        </article>
        <?php endforeach; ?>
        <?php if ((int)$stationId === 1): ?>
        <article class="mccx-kpi mccx-card" style="--ac:#ec4899">
          <div class="mccx-kpi-icon"><i class="bi bi-box-seam-fill"></i></div>
          <div class="mccx-kpi-body">
            <h3>Toiletries</h3>
            <small>Total Count</small>
            <div class="mccx-kpi-value"><?= $dashboardCounts['toiletries'] ?></div>
          </div>
          <div class="mccx-kpi-delta">
            <?php $toiletriesDelta = $mccPctDelta($dashboardCounts['toiletries'], $dashboardCountsPrev['toiletries']); ?>
            <span class="mccx-delta <?= $toiletriesDelta >= 0 ? 'up' : 'down' ?>"><i class="bi bi-caret-<?= $toiletriesDelta >= 0 ? 'up' : 'down' ?>-fill"></i> <?= abs($toiletriesDelta) ?>%</span>
            <span class="mccx-vs">vs previous period</span>
          </div>
        </article>
        <article class="mccx-kpi mccx-card" style="--ac:#f59e0b">
          <div class="mccx-kpi-icon"><i class="bi bi-people-fill"></i></div>
          <div class="mccx-kpi-body">
            <h3>ACWP Manpower Count</h3>
            <small>Total Manpower</small>
            <div class="mccx-kpi-value"><?= $dashboardCounts['acwp'] ?></div>
          </div>
          <div class="mccx-kpi-delta">
            <?php $acwpDelta = $mccPctDelta($dashboardCounts['acwp'], $dashboardCountsPrev['acwp']); ?>
            <span class="mccx-delta <?= $acwpDelta >= 0 ? 'up' : 'down' ?>"><i class="bi bi-caret-<?= $acwpDelta >= 0 ? 'up' : 'down' ?>-fill"></i> <?= abs($acwpDelta) ?>%</span>
            <span class="mccx-vs">vs previous period</span>
          </div>
        </article>
        <?php endif; ?>
      </section>

      <!-- 2. Overall Score Row : Chemical / Machine / Manpower -->
      <section class="mccx-score-row" style="grid-area:score">
        <?php
        $scores = [
            $chemicalPairs ? [
                'label' => 'Overall Chemical Score',
                'value' => $chemicalScore,
                'prev'  => $chemicalScorePrev,
                'icon'  => 'bi-droplet-half',
                'bar'   => 'linear-gradient(90deg,#0fd68b,#22e07c)',
                'cls'   => 'chem',
            ] : null,
            $machineTables ? [
                'label' => 'Overall Machine Score',
                'value' => $machineScore,
                'prev'  => $machineScorePrev,
                'icon'  => 'bi-gear-wide-connected',
                'bar'   => 'linear-gradient(90deg,#845ec2,#a55eea)',
                'cls'   => 'machine',
            ] : null,
            $hasManpowerScore ? [
                'label' => 'Overall Manpower Score',
                'value' => $manpowerScore,
                'prev'  => $manpowerScorePrev,
                'detail' => 'Target: ' . rtrim(rtrim(number_format($manpowerTarget, 2), '0'), '.') . ' | Actual: ' . $manpowerPresent,
                'icon'  => 'bi-people-fill',
                'bar'   => 'linear-gradient(90deg,#ff9642,#ffaa2b)',
                'cls'   => 'man',
            ] : null,
        ];
        $scores = array_values(array_filter($scores));
        foreach ($scores as $sc):
            $d  = $mccPctDelta($sc['value'], $sc['prev']);
            $up = $d >= 0;
        ?>
        <article class="mccx-scorecard mccx-card mccx-<?= $sc['cls'] ?>">
          <div class="mccx-score-icon"><i class="bi <?= $sc['icon'] ?>"></i></div>
          <div class="mccx-score-main">
            <h3><?= $sc['label'] ?></h3>
            <div class="mccx-score-value"><?= number_format($sc['value'], 1) ?>%</div>
            <?php if (!empty($sc['detail'])): ?><small class="text-muted d-block mt-1"><?= htmlspecialchars($sc['detail']) ?></small><?php endif; ?>
            <div class="mccx-score-bar"><i style="width:<?= max(2, min(100, $sc['value'])) ?>%;background:<?= $sc['bar'] ?>"></i></div>
          </div>
          <div class="mccx-score-delta">
            <span class="mccx-delta <?= $up ? 'up' : 'down' ?>"><i class="bi bi-caret-<?= $up ? 'up' : 'down' ?>-fill"></i> <?= abs($d) ?>%</span>
            <span class="mccx-vs">vs previous period</span>
          </div>
        </article>
        <?php endforeach; ?>
      </section>

      <!-- 3. Depot Work Summary -->
      <section class="mccx-panel mccx-card" style="grid-area:depot">
        <div class="mccx-panel-head">
          <span class="mccx-panel-ico"><i class="bi bi-bar-chart-fill"></i></span>
          <h2>DEPOT WORK SUMMARY</h2>
        </div>
        <div class="mccx-table-wrap">
          <table class="mccx-depot-table">
            <thead>
              <tr>
                <th class="col-type">Operation Type</th>
                <th class="col-stat">Trains</th>
                <th class="col-stat">Rakes</th>
                <th class="col-stat">Coaches</th>
                <th class="col-perf">Performance</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($categories as $key => $cat):
                  $s = $catStats[$key];
              ?>
              <tr>
                <td class="col-type"><span class="mccx-type-dot" style="background:<?= $cat['color'] ?>"></span><?= $cat['label'] ?></td>
                <td class="col-stat"><?= $s['trains'] ?></td>
                <td class="col-stat"><?= $s['rakes'] ?></td>
                <td class="col-stat"><?= $s['coaches'] ?></td>
                <td class="col-perf mccx-perf">
                  <div class="mccx-perf-flex">
                    <span class="mccx-perf-bar"><i style="width:<?= max(2, $s['score']) ?>%;background:<?= $cat['color'] ?>"></i></span>
                    <b><?= number_format($s['score'], 1) ?>%</b>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
              <tr class="mccx-total-row">
                <?php $tt = array_sum(array_column($catStats, 'trains')); $tr = array_sum(array_column($catStats, 'rakes')); ?>
                <td class="col-type"><span class="mccx-type-dot" style="background:#2f8bff"></span>Total</td>
                <td class="col-stat"><?= $tt ?></td>
                <td class="col-stat"><?= $tr ?></td>
                <td class="col-stat"><?= $totalCoaches ?></td>
                <td class="col-perf mccx-perf">
                  <div class="mccx-perf-flex">
                    <span class="mccx-perf-bar"><i style="width:<?= max(2, $avgCleaningScore) ?>%;background:linear-gradient(90deg,#0fd68b,#22e07c)"></i></span>
                    <b><?= number_format($avgCleaningScore, 1) ?>%</b>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- 4. Cleaning Score Trend -->
      <section class="mccx-panel mccx-card" style="grid-area:trend">
        <div class="mccx-panel-head">
          <span class="mccx-panel-ico"><i class="bi bi-graph-up"></i></span>
          <h2>CLEANING SCORE TREND</h2>
          <span class="mccx-range-chip"><?= $rangeDays === 1 ? 'Today' : 'Last ' . $rangeDays . ' Days' ?> <i class="bi bi-chevron-down"></i></span>
        </div>
        <div class="mccx-trend-wrap">
          <svg viewBox="0 0 560 190" preserveAspectRatio="none" class="mccx-trend-svg">
            <defs>
              <linearGradient id="mccxArea" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#10caff" stop-opacity=".18"/>
                <stop offset="1" stop-color="#10caff" stop-opacity="0"/>
              </linearGradient>
            </defs>
            <g class="mccx-gridlines">
              <path d="M36 152 H548 M36 117.5 H548 M36 83 H548 M36 48.5 H548 M36 14 H548"/>
            </g>
            <g class="mccx-ylabels">
              <text x="30" y="155">0%</text><text x="30" y="120">25%</text><text x="30" y="86">50%</text><text x="30" y="51">75%</text><text x="27" y="17">100%</text>
            </g>
            <?php if ($trendLines['normal']): ?>
            <polygon fill="url(#mccxArea)" points="<?= htmlspecialchars($trendLines['normal']) ?> 548,152 36,152"/>
            <?php endif; ?>
            <?php foreach ($trendLines as $key => $pts): if ($pts === '') continue; ?>
            <polyline class="mccx-line" style="stroke:<?= $categories[$key]['color'] ?>" points="<?= htmlspecialchars($pts) ?>"/>
            <?php endforeach; ?>
            <?php foreach ($trendDots as $key => $dots): foreach ($dots as $dot): ?>
            <circle class="mccx-dotp" style="fill:<?= $categories[$key]['color'] ?>" cx="<?= $dot['x'] ?>" cy="<?= $dot['y'] ?>" r="3.2">
              <title><?= htmlspecialchars($categories[$key]['label']) ?>: <?= $dot['v'] ?>%</title>
            </circle>
            <?php endforeach; endforeach; ?>
            <?php foreach ($trendLabels as $lbl): ?>
            <text class="mccx-xlabel" x="<?= $lbl['x'] ?>" y="176" text-anchor="middle"><?= htmlspecialchars($lbl['text']) ?></text>
            <?php endforeach; ?>
          </svg>
          <div class="mccx-trend-legend">
            <?php foreach ($categories as $key => $cat): ?>
            <span><i style="background:<?= $cat['color'] ?>"></i><?= $cat['short'] ?></span>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

      <!-- 5. Activity Wise Distribution (Donut) -->
      <section class="mccx-panel mccx-card" style="grid-area:donut">
        <div class="mccx-panel-head">
          <span class="mccx-panel-ico"><i class="bi bi-pie-chart-fill"></i></span>
          <h2>ACTIVITY WISE DISTRIBUTION</h2>
        </div>
        <div class="mccx-donut-wrap">
          <div class="mccx-donut" style="background:<?= htmlspecialchars($donutGradient) ?>">
            <div class="mccx-donut-center">
              <strong><?= $totalActivityCoaches ?></strong>
              <span>Coaches</span>
            </div>
          </div>
          <div class="mccx-donut-legend">
            <?php foreach ($donutLegends as $lg): ?>
            <div class="mccx-legend-row">
              <i style="background:<?= $lg['color'] ?>"></i>
              <span><?= $lg['label'] ?></span>
              <em><?= $lg['count'] ?> (<?= $lg['pct'] ?>%)</em>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

      <!-- 6. Top Performing Trains -->
      <section class="mccx-panel mccx-card" style="grid-area:trains">
        <div class="mccx-panel-head">
          <span class="mccx-panel-ico"><i class="bi bi-trophy-fill"></i></span>
          <h2>TOP PERFORMING TRAINS <small>(By Cleaning Score)</small></h2>
        </div>
        <div class="mccx-table-wrap">
          <table class="mccx-mini-table">
            <thead>
              <tr><th>#</th><th>Train No.</th><th>Operation Type</th><th>Coaches</th><th>Score</th></tr>
            </thead>
            <tbody>
              <?php if (empty($topTrains)): ?>
              <tr><td colspan="5" class="mccx-empty-row">No train scores recorded for this period.</td></tr>
              <?php else: $rank = 0; foreach ($topTrains as $tr): $rank++; ?>
              <tr>
                <td><?= $rank ?></td>
                <td><strong><?= htmlspecialchars($tr['train_no']) ?></strong></td>
                <td><span class="mccx-type-dot" style="background:<?= $tr['color'] ?>"></span><?= htmlspecialchars($tr['type']) ?></td>
                <td><?= $tr['coaches'] ?></td>
                <td class="mccx-score-cell"><?= number_format($tr['score'], 1) ?>%</td>
              </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- 7. Quality Parameter Scores -->
      <section class="mccx-panel mccx-card" style="grid-area:quality">
        <div class="mccx-panel-head">
          <span class="mccx-panel-ico"><i class="bi bi-clipboard-check-fill"></i></span>
          <h2>QUALITY PARAMETER SCORES</h2>
        </div>
        <div class="mccx-quality-list">
          <?php if (empty($qualityParameters)): ?>
          <p class="mccx-empty-row">No quality parameter scores recorded for this period.</p>
          <?php else: foreach ($qualityParameters as $qp): ?>
          <div class="mccx-quality-row">
            <span class="mccx-quality-name"><?= htmlspecialchars($qp['name']) ?></span>
            <span class="mccx-quality-bar"><i style="width:<?= max(2, $qp['pct']) ?>%;background:linear-gradient(90deg,#0fd68b,#22e07c)"></i></span>
            <b class="mccx-score-cell"><?= number_format($qp['pct'], 1) ?>%</b>
          </div>
          <?php endforeach; endif; ?>
        </div>
      </section>

      <!-- 8. Live Alerts & Logs -->
      <section class="mccx-panel mccx-card" style="grid-area:alerts">
        <div class="mccx-panel-head">
          <span class="mccx-panel-ico"><i class="bi bi-bell-fill"></i></span>
          <h2>LIVE ALERTS &amp; LOGS</h2>
          <a class="mccx-viewall" href="normal-summary.php">View All</a>
        </div>
        <div class="mccx-alert-list">
          <?php if (empty($liveAlerts)): ?>
          <div class="mccx-alert-row">
            <span class="mccx-alert-dot" style="background:#2f8bff"></span>
            <p>System listening for new audit submissions</p>
            <time>Just now</time>
          </div>
          <?php else: foreach ($liveAlerts as $la): ?>
          <div class="mccx-alert-row">
            <span class="mccx-alert-dot" style="background:<?= $la['color'] ?>"></span>
            <p>Train <?= htmlspecialchars($la['train_no']) ?> – <?= htmlspecialchars($la['type']) ?><?= $la['score'] > 0 ? ' Completed (' . number_format($la['score'], 1) . '%)' : ' Logged' ?></p>
            <time><?= $la['time'] ?></time>
          </div>
          <?php endforeach; endif; ?>
        </div>
      </section>

      <!-- 9. Status Bar -->
      <footer class="mccx-statusbar" style="grid-area:status">
        <span class="mccx-status-left">Depot: <strong><?= htmlspecialchars($stationName) ?> Station</strong> <em>|</em> <?= htmlspecialchars($railwayName) ?></span>
        <span class="mccx-status-center">MCC – Mechanized Coach Cleaning | Clean Today, Better Tomorrow</span>
        <span class="mccx-status-right">
          <i class="bi bi-wifi"></i> Last Data Sync: <b id="mccxSyncTime"><?= date('d M Y h:i:s A') ?></b>
          <span class="mccx-online"><i></i> Online</span>
        </span>
      </footer>

    </section>
  </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var syncEl = document.getElementById('mccxSyncTime');
    if (syncEl) {
        setInterval(function () {
            var now = new Date();
            var pad = function (v) { return String(v).padStart(2, '0'); };
            var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            syncEl.textContent = pad(now.getDate()) + ' ' + months[now.getMonth()] + ' ' + now.getFullYear() + ' ' +
                pad(now.getHours() % 12 || 12) + ':' + pad(now.getMinutes()) + ':' + pad(now.getSeconds()) +
                ' ' + (now.getHours() >= 12 ? 'PM' : 'AM');
        }, 1000);
    }
});
</script>

<?php include 'footer.php'; ?>
