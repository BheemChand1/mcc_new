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
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($machineRole !== 'CDO') throw new RuntimeException('Only CDO users can manage targets.');
        if (!hash_equals($_SESSION['machine_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Session expired. Refresh and try again.');
        if (!isset($_POST['save_targets'])) throw new InvalidArgumentException('Invalid target action.');
        $machineService->saveTargets($machineStation, $machineType, $targetDate, null, $_POST['targets'] ?? []);
        $machineMessage = 'Targets and penalties saved.';
    }
    $machineInventory = $machineService->machines($machineStation, $machineType);
    $machineTargets = $machineService->targets($machineStation, $machineType, $targetDate, null);
} catch (InvalidArgumentException|RuntimeException $e) {
    $machineError = $e instanceof PDOException ? 'Could not load or save targets. Check that the machine database migration is installed.' : $e->getMessage();
}
$targetDate = $targetDate ?? date('Y-m-d');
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
        <button class="btn-go">Go</button><a class="btn-summary" href="<?= $mh($machineInfo['file']) ?>">Reports</a>
    </form>
    <p>These machines belong to <?= $mh($machineInfo['label']) ?> at this station. Set Required and the penalty for the selected effective date. Report scores and penalties are calculated using the targets applicable on the report date.</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>"><input type="hidden" name="effective_from" value="<?= $mh($targetDate) ?>">
        <table class="report-table"><thead><tr><th>Machine ID</th><th>Machine Name</th><th>Required</th><th>Penalty per N</th></tr></thead><tbody>
            <?php foreach ($machineInventory as $machine): $id = (int)$machine['machine_id']; $target = $machineTargets[$id] ?? []; ?><tr>
                <td><?= $mh($machine['machine_no']) ?></td><td><?= $mh($machine['machine_name']) ?></td>
                <td><select class="form-select" name="targets[<?= $id ?>][is_required]" <?= $machineRole !== 'CDO' ? 'disabled' : '' ?>><option value="0">N</option><option value="1" <?= !empty($target['is_required']) ? 'selected' : '' ?>>Y</option></select></td>
                <td><input class="form-control" type="number" step="0.01" min="0" max="9999999999.99" name="targets[<?= $id ?>][penalty_amount]" value="<?= $mh($target['penalty_amount'] ?? '0.00') ?>" required <?= $machineRole !== 'CDO' ? 'disabled' : '' ?>></td>
            </tr><?php endforeach; ?>
        </tbody></table>
        <?php if ($machineRole === 'CDO' && $machineInventory): ?><button class="btn btn-primary no-print mt-3" name="save_targets" value="1">Save Targets</button><?php endif; ?>
    </form>
</div></div></main>
<?php include $machineDashboardDir . '/footer.php'; ?>
