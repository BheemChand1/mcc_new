<?php
require_once __DIR__ . '/MachineReports.php';
if (empty($_SESSION['user_id'])) { header('Location: ../index.php'); exit; }
$machineRole = strtoupper($_SESSION['role'] ?? '');
$machineStation = (int)$_SESSION['station_id'];
$machineService = new MachineReports($pdo);
$machineInfo = machineTypes()[$machineType];
if (empty($_SESSION['machine_csrf'])) $_SESSION['machine_csrf'] = bin2hex(random_bytes(32));
$machineError = ''; $machineMessage = ''; $machineInventory = []; $machineTargets = [];
try {
    $targetDate = MachineReports::date($_GET['effective_from'] ?? $_POST['effective_from'] ?? date('Y-m-d'));
    $targetShift = MachineReports::shift($_GET['shift_id'] ?? $_POST['shift_id'] ?? null);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($machineRole !== 'CDO') throw new RuntimeException('Only CDO users can manage machines and targets.');
        if (!hash_equals($_SESSION['machine_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Session expired. Refresh and try again.');
        if (isset($_POST['add_machine'])) {
            $number = trim((string)($_POST['machine_no'] ?? '')); $name = trim((string)($_POST['machine_name'] ?? ''));
            if ($number === '' || $name === '' || strlen($number) > 100 || strlen($name) > 255) throw new InvalidArgumentException('Enter a machine number and name within the allowed lengths.');
            $q = $pdo->prepare('INSERT INTO mcc_machine (station_id, report_type, machine_no, machine_name) VALUES (?, ?, ?, ?)');
            $q->execute([$machineStation, $machineType, $number, $name]);
            $machineMessage = 'Machine added for ' . $machineInfo['label'] . ' at this station.';
        } else {
            $machineService->saveTargets($machineStation, $machineType, $targetDate, $targetShift, $_POST['targets'] ?? []);
            $machineMessage = 'Targets and penalties saved.';
        }
    }
    $machineInventory = $machineService->machines($machineStation, $machineType);
    $machineTargets = $machineService->targets($machineStation, $machineType, $targetDate, $targetShift);
} catch (InvalidArgumentException|RuntimeException $e) {
    $machineError = $e instanceof PDOException ? 'Could not load or save machines. Check that the migration is installed and the machine number is unique for this station and report type.' : $e->getMessage();
}
$targetDate = $targetDate ?? date('Y-m-d'); $targetShift = $targetShift ?? null;
$pageTitle = $machineInfo['label'] . ' Machine Targets | MCC';
include $machineDashboardDir . '/header.php'; include $machineDashboardDir . '/sidebar.php';
$mh = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-main"><div class="app-content"><div class="container-fluid">
    <h1 class="h4"><?= $mh($machineInfo['label']) ?> Machine Targets &amp; Penalties</h1>
    <?php if ($machineError): ?><div class="alert alert-danger"><?= $mh($machineError) ?></div><?php endif; ?>
    <?php if ($machineMessage): ?><div class="alert alert-success"><?= $mh($machineMessage) ?></div><?php endif; ?>
    <form method="get" class="report-filter no-print">
        <label>Effective date <input type="date" name="effective_from" value="<?= $mh($targetDate) ?>" required></label>
        <label>Shift <select name="shift_id"><option value="">All / no shift</option><?php foreach ([1,2,3] as $shift): ?><option value="<?= $shift ?>" <?= $targetShift === $shift ? 'selected' : '' ?>><?= $shift ?></option><?php endforeach; ?></select></label>
        <button class="btn-go">Go</button><a class="btn-summary" href="<?= $mh($machineInfo['file']) ?>">Reports</a>
    </form>
    <p>These machines belong to <?= $mh($machineInfo['label']) ?> at this station. Set Required and the penalty here. A shift-specific target overrides the general target. Saved inspection penalties retain the rates recorded at submission.</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>"><input type="hidden" name="effective_from" value="<?= $mh($targetDate) ?>"><input type="hidden" name="shift_id" value="<?= $mh($targetShift) ?>">
        <table class="report-table"><thead><tr><th>Machine ID</th><th>Machine Name</th><th>Required</th><th>Penalty per N</th></tr></thead><tbody>
            <?php foreach ($machineInventory as $machine): $id = (int)$machine['machine_id']; $target = $machineTargets[$id] ?? []; ?><tr>
                <td><?= $mh($machine['machine_no']) ?></td><td><?= $mh($machine['machine_name']) ?></td>
                <td><select class="form-select" name="targets[<?= $id ?>][is_required]" <?= $machineRole !== 'CDO' ? 'disabled' : '' ?>><option value="0">N</option><option value="1" <?= !empty($target['is_required']) ? 'selected' : '' ?>>Y</option></select></td>
                <td><input class="form-control" type="number" step="0.01" min="0" max="9999999999.99" name="targets[<?= $id ?>][penalty_amount]" value="<?= $mh($target['penalty_amount'] ?? '0.00') ?>" required <?= $machineRole !== 'CDO' ? 'disabled' : '' ?>></td>
            </tr><?php endforeach; ?>
        </tbody></table>
        <?php if ($machineRole === 'CDO' && $machineInventory): ?><button class="btn btn-primary no-print mt-3" name="save_targets" value="1">Save Targets</button><?php endif; ?>
    </form>
    <?php if ($machineRole === 'CDO'): ?><details class="no-print my-4"><summary>Add Station Machine</summary><form method="post" class="card card-body"><input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>"><label>Machine ID<input class="form-control" name="machine_no" maxlength="100" required></label><label>Machine Name<input class="form-control" name="machine_name" maxlength="255" required></label><button class="btn btn-primary mt-3" name="add_machine" value="1">Add Machine</button></form></details><?php endif; ?>
</div></div></main>
<?php include $machineDashboardDir . '/footer.php'; ?>
