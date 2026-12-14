<?php
// Included by the existing dashboard routes after their authentication bootstrap.
require_once __DIR__ . '/MachineReports.php';
if (empty($_SESSION['user_id'])) { header('Location: ../index.php'); exit; }
$machineRole = strtoupper($_SESSION['role'] ?? '');
$machineStation = (int)$_SESSION['station_id'];
$machineActor = (int)$_SESSION['user_id'];
$machineService = new MachineReports($pdo);
$machineInfo = machineTypes()[$machineType];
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
        } elseif (isset($_POST['save_machine'])) {
            if ($machineRole !== 'EDITOR') throw new RuntimeException('Only editors can edit machine reports.');
            $machineService->save($machineStation, $machineType, [
                'report_date' => (string)($_POST['report_date'] ?? ''),
                'train_no' => (string)($_POST['train_no'] ?? ''),
                'shift_id' => $_POST['shift_id'] ?? null,
                'token_id' => (string)($_POST['token_id'] ?? ''),
                'auditor_name' => (string)($_POST['auditor_name'] ?? ''),
                'values' => $_POST['values'] ?? [],
            ], $machineActor, $machineRole, false);
            $machineMessage = 'Machine report updated.';
        } else {
            throw new RuntimeException('Machine reports are read-only. Update machine usage through the app.');
        }
    }
    $machineSheets = $machineService->sheets($machineStation, $machineType, $fromDate, $toDate, $machineOwner);
    if (!empty($_GET['token_id'])) $machineSheets = array_values(array_filter($machineSheets, static fn($sheet) => $sheet['token_id'] === (string)$_GET['token_id']));
} catch (InvalidArgumentException|RuntimeException $e) {
    $machineError = $e instanceof PDOException ? 'Machine data is unavailable. Check that the machine database migration is installed.' : $e->getMessage();
    $fromDate = $fromDate ?? date('Y-m-d'); $toDate = $toDate ?? date('Y-m-d');
    $machineSheets = [];
}
$pageTitle = $machineInfo['label'] . ' Machine Reports | MCC';
include $machineDashboardDir . '/header.php';
include $machineDashboardDir . '/sidebar.php';
$mh = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<style>
    .machine-report-sheet { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; }
    .machine-report-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; border-bottom: 2px solid #e2e8f0; padding-bottom: 10px; margin-bottom: 15px; }
    .machine-report-heading h2 { margin: 0; font-size: 18px; font-weight: 700; color: #1e293b; }
    .machine-report-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 8px; min-width: 0; }
    .machine-report-token { font-family: monospace; font-size: 12px; font-weight: 700; background: #e2e8f0; color: #475569; padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 4px; overflow-wrap: anywhere; min-width: 0; }
    .machine-report-actions form { margin: 0; }
    .machine-report-sheet .btn-primary,
    .machine-report-sheet .btn-primary:hover,
    .machine-report-sheet .btn-primary:focus,
    .machine-report-sheet .btn-primary:active { color: #fff !important; }
    .machine-report-meta { display: flex; flex-wrap: wrap; gap: 8px 24px; color: #334155; font-size: 13px; line-height: 1.6; text-align: left; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; margin-bottom: 16px; }
    .machine-report-meta > span { overflow-wrap: anywhere; }
    .machine-report-sheet .machine-name { text-align: left; }
    .machine-report-sheet .report-table td, .machine-report-sheet .report-table th { padding: 10px 12px; vertical-align: middle; }
    @media (max-width: 576px) {
        .machine-report-sheet { padding: 12px; }
        .machine-report-actions { justify-content: flex-start; width: 100%; }
    }
    @media print {
        .machine-report-sheet { border-radius: 0; padding: 0; }
        .machine-report-token { font-size: 10px; }
    }
</style>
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
            <?php if ($machineRole !== 'VIEWER'): ?><a class="btn-summary" href="<?= $mh($machineInfo['target']) ?>">Targets</a><?php endif; ?>
        <?php endif; ?>
        <?php if ($machineRole !== 'VIEWER'): ?><button type="button" class="btn-print" onclick="window.print()">Print</button><?php endif; ?>
    </form>
    <?php if (!$machineSheets && !$machineError): ?><div class="alert alert-info">No machine inspections found for these dates.</div><?php endif; ?>
    <?php foreach ($machineSheets as $sheet): ?>
    <section class="report-frame machine-report-sheet mb-4">
        <div class="machine-report-heading">
            <h2><?= $mh($machineInfo['label']) ?> Machine Report</h2>
            <div class="machine-report-actions">
                <span class="machine-report-token">Token: <?= $mh($sheet['token_id']) ?></span>
                <?php if ($sheet['isApproved']): ?>
                    <span class="badge bg-success">Approved</span>
                <?php elseif ($machineRole === 'CDO' && $sheet['is_complete']): ?>
                    <form method="post" class="no-print"><input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>"><input type="hidden" name="token_id" value="<?= $mh($sheet['token_id']) ?>"><button class="btn btn-sm btn-success" name="approve_machine" value="1">Approve</button></form>
                <?php endif; ?>
            </div>
        </div>
        <div class="machine-report-meta">
            <?php if (!empty($railwayName)): ?><span><strong>Railway:</strong> <?= $mh($railwayName) ?></span><?php endif; ?>
            <?php if (!empty($divisionName)): ?><span><strong>Division:</strong> <?= $mh($divisionName) ?></span><?php endif; ?>
            <span><strong>Station:</strong> <?= $mh($stationName ?? $machineStation) ?></span>
            <span><strong>Date:</strong> <?= $mh(date('d-m-Y', strtotime($sheet['report_date']))) ?></span>
            <span><?= $machineType === 'DC' ? '<strong>Depot inspection</strong>' : '<strong>Train No:</strong> ' . $mh($sheet['train_no']) ?></span>
            <?php if ($sheet['shift_id'] !== null): ?><span><strong>Shift:</strong> <?= $mh($sheet['shift_id']) ?></span><?php endif; ?>
            <span><strong>Auditor:</strong> <?= $mh($sheet['auditor_name']) ?></span>
            <?php if (!empty($contractorName)): ?><span><strong>Contractor:</strong> <?= $mh($contractorName) ?></span><?php endif; ?>
            <span><strong>Score:</strong> <?= $sheet['is_complete'] ? $mh($sheet['score']) . '%' : 'Pending entry' ?></span>
            <span><strong>Total Penalty:</strong> <?= $sheet['is_complete'] ? 'Rs. ' . number_format($sheet['penalty'], 2) : 'Pending entry' ?></span>
            <?php if (!$sheet['isApproved']): ?><span><strong>Status:</strong> <?= $sheet['is_complete'] ? 'Pending approval' : 'Parameters incomplete' ?></span><?php endif; ?>
        </div>
        <?php $machineCanEdit = $machineRole === 'EDITOR' && !$sheet['isApproved']; ?>
        <?php if ($machineCanEdit): ?><form method="post"><input type="hidden" name="csrf" value="<?= $mh($_SESSION['machine_csrf']) ?>"><input type="hidden" name="report_date" value="<?= $mh($sheet['report_date']) ?>"><input type="hidden" name="train_no" value="<?= $mh($sheet['train_no'] ?? '') ?>"><input type="hidden" name="shift_id" value="<?= $mh($sheet['shift_id'] ?? '') ?>"><input type="hidden" name="token_id" value="<?= $mh($sheet['token_id']) ?>"><input type="hidden" name="auditor_name" value="<?= $mh($sheet['auditor_name'] ?? '') ?>"><?php endif; ?>
        <div class="table-responsive"><table class="report-table"><thead><tr><th>S.No</th><th>Machine ID</th><th>Machine Name</th><th>Required</th><th>Used Y/N</th><th>Penalty</th></tr></thead><tbody>
        <?php foreach ($sheet['rows'] as $i => $row): ?><tr>
            <td><?= $i + 1 ?></td><td><?= $mh($row['machine_no']) ?></td><td class="machine-name"><?= $mh($row['machine_name']) ?></td><td><?= $row['required'] ? 'Y' : 'N' ?></td>
            <td><?php if ($machineCanEdit): ?><input type="hidden" name="values[<?= (int)$row['machine_id'] ?>][machine_id]" value="<?= (int)$row['machine_id'] ?>"><select name="values[<?= (int)$row['machine_id'] ?>][used_status]" class="form-select"><option value="" <?= empty($row['used_status']) ? 'selected' : '' ?>>Select</option><option value="Y" <?= ($row['used_status'] ?? '') === 'Y' ? 'selected' : '' ?>>Y</option><option value="N" <?= ($row['used_status'] ?? '') === 'N' ? 'selected' : '' ?>>N</option></select><?php else: ?><?= $mh($row['used_status'] ?? 'Not entered') ?><?php endif; ?></td>
            <td><?= number_format($row['penalty'], 2) ?></td>
        </tr><?php endforeach; ?>
        </tbody></table></div><?php if ($machineCanEdit): ?><button type="submit" name="save_machine" value="1" class="btn btn-sm btn-primary no-print mt-2">Save Changes</button></form><?php endif; ?>
        <div class="signature-row">
            <div class="signature-box"><div class="signature-img-wrap"><?php if ($sheet['isApproved'] && !empty($cdoSignature) && is_file($machineDashboardDir . '/uploads/signatures/' . basename($cdoSignature))): ?><img src="uploads/signatures/<?= $mh(basename($cdoSignature)) ?>" alt="Contractor signature"><?php endif; ?></div><div class="signature-line">Contractor's Representative</div></div>
            <div class="signature-box"><div class="signature-img-wrap"><?php $signature = resolveAuditorSignature($pdo, $sheet['audit_by']); if ($signature && is_file($machineDashboardDir . '/uploads/signatures/' . basename($signature))): ?><img src="uploads/signatures/<?= $mh(basename($signature)) ?>" alt="Auditor signature"><?php endif; ?></div><div class="signature-line">Authorized Railway personnel</div></div>
        </div>
    </section>
    <?php endforeach; ?>
</div></div></main>
<?php include $machineDashboardDir . '/footer.php'; ?>
