<?php
// Included by the existing dashboard routes after their authentication bootstrap.
require_once __DIR__ . '/MachineReports.php';
if (empty($_SESSION['user_id'])) { header('Location: ../index.php'); exit; }
$machineRole = strtoupper($_SESSION['role'] ?? '');
$machineStation = (int)$_SESSION['station_id'];
$machineActor = (int)$_SESSION['user_id'];
$machineService = new MachineReports($pdo);
$machineInfo = machineTypes()[$machineType];
$canMachineEdit = in_array($machineRole, ['CDO', 'EDITOR', 'AUDITOR'], true);
$machineOwner = $machineRole === 'AUDITOR' ? $machineActor : null;
if (empty($_SESSION['machine_csrf'])) $_SESSION['machine_csrf'] = bin2hex(random_bytes(32));
$machineError = ''; $machineMessage = '';
try {
    $fromDate = MachineReports::date($_GET['from_date'] ?? date('Y-m-d', strtotime('-6 days')));
    $toDate = MachineReports::date($_GET['to_date'] ?? date('Y-m-d'));
    if ($fromDate > $toDate) throw new InvalidArgumentException('From date must not be after To date.');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['machine_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Session expired. Refresh and try again.');
        if (isset($_POST['approve_machine'])) {
            if ($machineRole !== 'CDO') throw new RuntimeException('Only CDO users can approve reports.');
            $machineService->approve($machineStation, $machineType, (string)($_POST['token_id'] ?? ''));
            $machineMessage = 'Inspection approved.';
        } else {
            $values = [];
            foreach (($_POST['used_status'] ?? []) as $id => $status) if ($status !== '') $values[] = ['machine_id' => $id, 'used_status' => $status];
            $payload = $_POST;
            $payload['values'] = $values;
            $payload['auditor_name'] = $_SESSION['user_name'] ?? $_SESSION['username'] ?? '';
            $savedToken = $machineService->save($machineStation, $machineType, $payload, $machineActor, $machineRole);
            $machineMessage = 'Inspection saved: ' . $savedToken;
            $fromDate = min($fromDate, $payload['report_date']); $toDate = max($toDate, $payload['report_date']);
        }
    }
    $machineSheets = $machineService->sheets($machineStation, $machineType, $fromDate, $toDate, $machineOwner);
    if (!empty($_GET['token_id'])) $machineSheets = array_values(array_filter($machineSheets, static fn($sheet) => $sheet['token_id'] === (string)$_GET['token_id']));
    $machineInventory = $machineService->machines($machineStation, $machineType);
} catch (InvalidArgumentException|RuntimeException $e) {
    $machineError = $e instanceof PDOException ? 'Machine data is unavailable. Apply the shared-machine migration before enabling it.' : $e->getMessage();
    $fromDate = $fromDate ?? date('Y-m-d'); $toDate = $toDate ?? date('Y-m-d');
    $machineSheets = []; $machineInventory = [];
}
$pageTitle = $machineInfo['label'] . ' Machine Reports | MCC';
include $machineDashboardDir . '/header.php';
include $machineDashboardDir . '/sidebar.php';
$mh = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<main class="app-main"><div class="app-content"><div class="container-fluid">
    <h1 class="h4"><?= $mh($machineInfo['label']) ?> Machine Reports</h1>
    <?php if ($machineError): ?><div class="alert alert-danger"><?= $mh($machineError) ?></div><?php endif; ?>
    <?php if ($machineMessage): ?><div class="alert alert-success"><?= $mh($machineMessage) ?></div><?php endif; ?>
    <form method="get" class="report-filter no-print">
        <label>From <input type="date" name="from_date" value="<?= $mh($fromDate) ?>" required></label>
        <label>To <input type="date" name="to_date" value="<?= $mh($toDate) ?>" required></label>
        <button class="btn-go">Go</button>
        <?php if (basename($machineDashboardDir) === 'cdo-dashboard'): ?>
            <a class="btn-summary" href="<?= $mh($machineInfo['summary']) ?>">Summary</a>
            <?php if ($machineRole !== 'VIEWER'): ?><a class="btn-summary" href="<?= $mh($machineInfo['target']) ?>">Targets &amp; Machines</a><?php endif; ?>
        <?php endif; ?>
        <?php if ($machineRole !== 'VIEWER'): ?><button type="button" class="btn-print" onclick="window.print()">Print</button><?php endif; ?>
    </form>
    <?php if ($canMachineEdit && $machineInventory): ?>
    <details class="no-print mb-4"><summary class="btn btn-primary">New <?= $machineType === 'DC' ? 'depot' : 'train' ?> inspection</summary>
        <form method="post" class="card card-body mt-2">
            <input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>">
            <div class="d-flex flex-wrap gap-3 mb-3">
                <label>Date <input class="form-control" type="date" name="report_date" value="<?= date('Y-m-d') ?>" required></label>
                <?php if ($machineType !== 'DC'): ?><label>Train No <input class="form-control" name="train_no" maxlength="30" required></label><?php endif; ?>
                <label>Shift (optional)<select class="form-select" name="shift_id"><option value="">No shift</option><option>1</option><option>2</option><option>3</option></select></label>
                <label>Inspection token (optional)<input class="form-control" name="token_id" maxlength="100" pattern="[A-Za-z0-9_-]+"><small>Leave empty to create a new inspection.</small></label>
            </div>
            <table class="report-table"><thead><tr><th>Machine ID</th><th>Machine Name</th><th>Used Y/N</th></tr></thead><tbody>
                <?php foreach ($machineInventory as $machine): ?><tr><td><?= $mh($machine['machine_no']) ?></td><td><?= $mh($machine['machine_name']) ?></td><td><select class="form-select" name="used_status[<?= (int)$machine['machine_id'] ?>]"><option value="">Not entered</option><option>Y</option><option>N</option></select></td></tr><?php endforeach; ?>
            </tbody></table>
            <p class="mt-2">Enter Y or N for every required machine. Unanswered optional machines are not saved.</p>
            <button class="btn btn-primary mt-2" name="save_machine" value="1">Save Inspection</button>
        </form>
    </details>
    <?php endif; ?>
    <?php if (!$machineSheets && !$machineError): ?><div class="alert alert-info">No machine inspections found for these dates.</div><?php endif; ?>
    <?php foreach ($machineSheets as $sheet): ?>
    <section class="report-frame mb-4">
        <h2 class="h5"><?= $mh($machineInfo['label']) ?> Machine Report</h2>
        <div class="report-meta-section">
            <div class="meta-row"><div class="meta-item">Date: <?= $mh($sheet['report_date']) ?></div><div class="meta-item">Station: <?= $mh($stationName ?? $machineStation) ?></div><div class="meta-item"><?= $machineType === 'DC' ? 'Depot inspection' : 'Train: ' . $mh($sheet['train_no']) ?></div></div>
            <div class="meta-row"><div class="meta-item">Token: <?= $mh($sheet['token_id']) ?></div><div class="meta-item">Shift: <?= $mh($sheet['shift_id'] ?? '—') ?></div><div class="meta-item">Auditor: <?= $mh($sheet['auditor_name']) ?></div></div>
            <div class="meta-row"><div class="meta-item">Score: <?= $mh($sheet['score']) ?>%</div><div class="meta-item">Penalty: <?= number_format($sheet['penalty'], 2) ?></div><div class="meta-item"><?= $sheet['isApproved'] ? 'Approved' : 'Pending approval' ?></div></div>
        </div>
        <?php $editable = $canMachineEdit && !$sheet['isApproved']; ?>
        <?php if ($editable): ?><form method="post">
            <input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>">
            <?php foreach (['token_id','train_no','shift_id','report_date'] as $key): ?><input type="hidden" name="<?= $key ?>" value="<?= $mh($sheet[$key]) ?>"><?php endforeach; ?>
        <?php endif; ?>
        <div class="table-responsive"><table class="report-table"><thead><tr><th>S.No</th><th>Machine ID</th><th>Machine Name</th><th>Required</th><th>Used Y/N</th><th>Penalty</th></tr></thead><tbody>
        <?php foreach ($sheet['rows'] as $i => $row): ?><tr>
            <td><?= $i + 1 ?></td><td><?= $mh($row['machine_no']) ?></td><td><?= $mh($row['machine_name']) ?></td><td><?= $row['is_required'] ? 'Y' : 'N' ?></td>
            <td><?php if ($editable): ?><select class="form-select no-print" name="used_status[<?= (int)$row['machine_id'] ?>]"><option value="Y" <?= $row['used_status'] === 'Y' ? 'selected' : '' ?>>Y</option><option value="N" <?= $row['used_status'] === 'N' ? 'selected' : '' ?>>N</option></select><span class="d-none d-print-inline"><?= $mh($row['used_status']) ?></span><?php else: ?><?= $mh($row['used_status']) ?><?php endif; ?></td>
            <td><?= number_format($row['is_required'] && $row['used_status'] === 'N' ? (float)$row['penalty_amount'] : 0, 2) ?></td>
        </tr><?php endforeach; ?>
        </tbody></table></div>
        <?php if ($editable): ?><button class="btn btn-primary no-print mt-2" name="save_machine" value="1">Save Changes</button></form><?php endif; ?>
        <?php if ($machineRole === 'CDO' && !$sheet['isApproved']): ?><form method="post" class="no-print mt-2"><input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>"><input type="hidden" name="token_id" value="<?= $mh($sheet['token_id']) ?>"><button class="btn btn-success" name="approve_machine" value="1">Approve This Inspection</button></form><?php endif; ?>
        <div class="signature-row">
            <div class="signature-box"><div class="signature-img-wrap"><?php if ($sheet['isApproved'] && !empty($cdoSignature) && is_file($machineDashboardDir . '/uploads/signatures/' . basename($cdoSignature))): ?><img src="uploads/signatures/<?= $mh(basename($cdoSignature)) ?>" alt="Contractor signature"><?php endif; ?></div><div class="signature-line">Contractor's Representative</div></div>
            <div class="signature-box"><div class="signature-img-wrap"><?php $signature = resolveAuditorSignature($pdo, $sheet['audit_by']); if ($signature && is_file($machineDashboardDir . '/uploads/signatures/' . basename($signature))): ?><img src="uploads/signatures/<?= $mh(basename($signature)) ?>" alt="Auditor signature"><?php endif; ?></div><div class="signature-line">Authorized Railway personnel</div></div>
        </div>
    </section>
    <?php endforeach; ?>
</div></div></main>
<?php include $machineDashboardDir . '/footer.php'; ?>
