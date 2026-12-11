<?php
require_once 'auth.php';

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

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $reportDate = trim($_POST['report_date'] ?? '');
    $toiletries = max(0, intval($_POST['toiletries_count'] ?? 0));
    $acwp = max(0, intval($_POST['acwp_manpower_count'] ?? 0));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportDate)) {
        $message = 'Please select a valid date.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO cdo_dashboard_counts
            (station_id, report_date, toiletries_count, acwp_manpower_count)
            VALUES (:station_id, :report_date, :toiletries, :acwp)
            ON DUPLICATE KEY UPDATE toiletries_count = VALUES(toiletries_count),
                acwp_manpower_count = VALUES(acwp_manpower_count)");
        $stmt->execute([
            ':station_id' => $stationId,
            ':report_date' => $reportDate,
            ':toiletries' => $toiletries,
            ':acwp' => $acwp
        ]);
        $message = 'Dashboard counts saved.';
    }
}

$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
$stmt = $pdo->prepare("SELECT report_date, toiletries_count, acwp_manpower_count
    FROM cdo_dashboard_counts WHERE station_id = :station_id
    AND report_date BETWEEN :from_date AND :to_date ORDER BY report_date DESC");
$stmt->execute([':station_id' => $stationId, ':from_date' => $from, ':to_date' => $to]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<?php include 'header.php'; ?>
<?php include 'sidebar.php'; ?>
<main class="app-main"><div class="app-content"><div class="container-fluid py-4">
  <h2>Toiletries &amp; ACWP Manpower Counts</h2>
  <?php if ($message): ?><div class="alert alert-info"><?= htmlspecialchars($message) ?></div><?php endif; ?>
  <div class="card mb-4"><div class="card-body">
    <form method="post" class="row g-3 align-items-end">
      <div class="col-md-3"><label class="form-label">Date</label><input type="date" name="report_date" class="form-control" value="<?= htmlspecialchars($_POST['report_date'] ?? date('Y-m-d')) ?>" required></div>
      <div class="col-md-3"><label class="form-label">Toiletries Count</label><input type="number" min="0" name="toiletries_count" class="form-control" value="<?= htmlspecialchars($_POST['toiletries_count'] ?? '0') ?>" required></div>
      <div class="col-md-3"><label class="form-label">ACWP Manpower Count</label><input type="number" min="0" name="acwp_manpower_count" class="form-control" value="<?= htmlspecialchars($_POST['acwp_manpower_count'] ?? '0') ?>" required></div>
      <div class="col-md-3"><button class="btn btn-primary" type="submit">Save Counts</button></div>
    </form>
  </div></div>
  <div class="card"><div class="card-body"><h5>Saved Counts</h5><table class="table table-bordered"><thead><tr><th>Date</th><th>Toiletries</th><th>ACWP Manpower</th></tr></thead><tbody>
  <?php foreach ($rows as $row): ?><tr><td><?= htmlspecialchars($row['report_date']) ?></td><td><?= (int)$row['toiletries_count'] ?></td><td><?= (int)$row['acwp_manpower_count'] ?></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="3">No saved counts for this range.</td></tr><?php endif; ?>
  </tbody></table></div></div>
</div></div></main>
<?php include 'footer.php'; ?>
