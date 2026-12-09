<?php
require_once __DIR__ . '/MachineReports.php';
if (empty($_SESSION['user_id'])) { header('Location: ../index.php'); exit; }
$machineInfo = machineTypes()[$machineType];
$machineError = ''; $machineSummary = ['days' => [], 'score' => 0, 'penalty' => 0];
try {
    $month = (string)($_GET['month'] ?? date('m')); $year = (string)($_GET['year'] ?? date('Y'));
    $first = MachineReports::date(sprintf('%04d-%02d-01', (int)$year, (int)$month));
    $last = date('Y-m-t', strtotime($first));
    $machineSummary = (new MachineReports($pdo))->summary((int)$_SESSION['station_id'], $machineType, $first, $last);
} catch (InvalidArgumentException|RuntimeException $e) { $machineError = 'Could not load the machine summary. Check the month and migration setup.'; }
$pageTitle = $machineInfo['label'] . ' Machine Summary | MCC';
include $machineDashboardDir . '/header.php'; include $machineDashboardDir . '/sidebar.php';
$mh = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-main"><div class="app-content"><div class="container-fluid">
    <h1 class="h4"><?= $mh($machineInfo['label']) ?> Monthly Machine Summary</h1>
    <form method="get" class="report-filter no-print"><label>Month <input type="number" min="1" max="12" name="month" value="<?= $mh($month ?? date('m')) ?>" required></label><label>Year <input type="number" min="2000" max="9999" name="year" value="<?= $mh($year ?? date('Y')) ?>" required></label><button class="btn-go">Go</button><a class="btn-summary" href="<?= $mh($machineInfo['file']) ?>">Reports</a><?php if (($_SESSION['role'] ?? '') !== 'VIEWER'): ?><button type="button" class="btn-print" onclick="window.print()">Print</button><?php endif; ?></form>
    <?php if ($machineError): ?><div class="alert alert-danger"><?= $mh($machineError) ?></div><?php endif; ?>
    <p>Station: <?= $mh($stationName ?? '') ?> · Score: <?= $mh($machineSummary['score']) ?>% · Total penalty: <?= number_format($machineSummary['penalty'], 2) ?></p>
    <table class="report-table"><thead><tr><th>Date</th><th>Train No.</th><th>Inspections</th><th>Required Machine Uses</th><th>Used Y</th><th>Score %</th><th>Penalty</th></tr></thead><tbody><?php foreach ($machineSummary['days'] as $day): ?><tr><td><?= $mh($day['date']) ?></td><td><?= $mh($day['train_no'] ?: '—') ?></td><td><?= $day['inspections'] ?></td><td><?= $day['required'] ?></td><td><?= $day['operated'] ?></td><td><?= $mh($day['score']) ?></td><td>Rs. <?= number_format($day['penalty'], 2) ?></td></tr><?php endforeach; ?></tbody></table>
    <p>Scores and penalties are grouped train-wise across completed inspections. Reports with unanswered machine parameters are excluded. Each required machine marked N adds its configured penalty for that train.</p>
</div></div></main>
<?php include $machineDashboardDir . '/footer.php'; ?>
