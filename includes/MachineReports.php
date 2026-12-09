<?php
require_once __DIR__ . '/machine_config.php';

/** Shared machine inventory and train/depot inspections. Never creates tables on requests. */
final class MachineReports
{
    private PDO $db;

    public function __construct(PDO $db) { $this->db = $db; }

    public static function type(string $type): string
    {
        $type = strtoupper(trim($type));
        if (!isset(machineTypes()[$type])) throw new InvalidArgumentException('Invalid report type.');
        return $type;
    }

    public static function date(string $date): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Invalid report date.');
        return $date;
    }

    public static function shift($shift): ?int
    {
        if ($shift === null || $shift === '') return null;
        if (!in_array((string)$shift, ['1', '2', '3'], true)) throw new InvalidArgumentException('Shift must be 1, 2, 3 or empty.');
        return (int)$shift;
    }

    public function machines(int $station, string $type): array
    {
        self::type($type);
        $q = $this->db->prepare('SELECT id AS machine_id, machine_no, machine_name, report_type FROM mcc_machine WHERE station_id = ? AND report_type = ? AND is_active = 1 ORDER BY machine_no, id');
        $q->execute([$station, $type]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function targets(int $station, string $type, string $date, ?int $shift): array
    {
        self::type($type); self::date($date); self::shift($shift);
        $q = $this->db->prepare('SELECT * FROM mcc_machine_target WHERE station_id = ? AND report_type = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) AND (shift_id IS NULL OR shift_id = ?) ORDER BY (shift_id IS NOT NULL), effective_from, id');
        $q->execute([$station, $type, $date, $date, $shift]);
        $map = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $map[$row['machine_id']] = $row;
        return $map;
    }

    /** Persist inspection values; requirements and penalties are calculated from targets. */
    public function save(int $station, string $type, array $data, ?int $actor, string $role, bool $allowCreate = true): string
    {
        self::type($type);
        if (!in_array($role, ['CDO', 'EDITOR', 'AUDITOR'], true)) throw new RuntimeException('You cannot submit machine reports.');
        $date = self::date((string)($data['report_date'] ?? ''));
        $shift = self::shift($data['shift_id'] ?? null);
        $train = trim((string)($data['train_no'] ?? ''));
        if ($type === 'DC') $train = null;
        elseif ($train === '' || strlen($train) > 30) throw new InvalidArgumentException('Train number is required.');
        $token = trim((string)($data['token_id'] ?? ''));
        if ($token === '') $token = 'MCH-' . $type . '-' . bin2hex(random_bytes(16));
        if (strlen($token) > 100 || !preg_match('/^[A-Za-z0-9_-]+$/D', $token)) throw new InvalidArgumentException('Invalid inspection token.');
        $values = $data['values'] ?? $data['parameters'] ?? [];
        if (!is_array($values) || !$values) throw new InvalidArgumentException('Machine values are required.');
        $valid = array_column($this->machines($station, $type), null, 'machine_id');
        $statuses = [];
        foreach ($values as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Invalid machine value.');
            $id = filter_var($item['machine_id'] ?? $item['parameter_id'] ?? null, FILTER_VALIDATE_INT);
            $status = strtoupper(trim((string)($item['used_status'] ?? $item['operated'] ?? $item['value'] ?? '')));
            if (!$id || !isset($valid[$id]) || !in_array($status, ['Y', 'N'], true) || isset($statuses[$id])) throw new InvalidArgumentException('Each machine must belong to this station and report type and have one Y/N value.');
            $statuses[$id] = $status;
        }
        $this->db->beginTransaction();
        try {
            // Lock the station inventory to serialize concurrent creation of the same token.
            $lock = $this->db->prepare('SELECT id FROM mcc_machine WHERE station_id = ? ORDER BY id FOR UPDATE');
            $lock->execute([$station]); $lock->fetchAll();
            $q = $this->db->prepare('SELECT * FROM mcc_machine_report WHERE station_id = ? AND report_type = ? AND token_id = ? FOR UPDATE');
            $q->execute([$station, $type, $token]);
            $existing = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$existing && !$allowCreate) throw new RuntimeException('New machine reports cannot be created from the dashboard.');
            foreach ($existing as $row) {
                if ($role === 'AUDITOR' && (int)$row['audit_by'] !== $actor) throw new RuntimeException('You can only edit your own inspections.');
                if ((int)$row['isApproved'] === 1) throw new RuntimeException('Approved inspections cannot be edited.');
                if ($row['report_date'] !== $date || $row['train_no'] !== $train || ($row['shift_id'] === null ? null : (int)$row['shift_id']) !== $shift) throw new InvalidArgumentException('A token cannot be reused for a different date, train or shift.');
            }
            $targets = $this->targets($station, $type, $date, $shift);
            $original = array_column($existing, null, 'machine_id');
            if (!$original) foreach ($targets as $id => $target) {
                if ((int)$target['is_required'] === 1 && !isset($statuses[$id])) throw new InvalidArgumentException('Enter Y or N for every required machine.');
            }
            foreach ($original as $id => $row) if (!isset($statuses[$id])) throw new InvalidArgumentException('Include all machines already recorded in this inspection.');
            if ($original && array_diff_key($statuses, $original)) throw new InvalidArgumentException('The machine list of an existing inspection cannot be changed. Create a new inspection instead.');
            $q = $this->db->prepare('INSERT INTO mcc_machine_report (station_id, report_type, token_id, train_no, machine_id, used_status, shift_id, report_date, audit_by, auditor_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE used_status = VALUES(used_status), updated_at = CURRENT_TIMESTAMP');
            foreach ($statuses as $id => $status) {
                $q->execute([$station, $type, $token, $train, $id, $status, $shift, $date, $actor, $data['auditor_name'] ?? null]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return $token;
    }

    public function sheets(int $station, string $type, string $from, string $to, ?int $auditor = null): array
    {
        self::type($type); self::date($from); self::date($to);
        $sql = 'SELECT r.*, m.machine_no, m.machine_name FROM mcc_machine_report r JOIN mcc_machine m ON m.id = r.machine_id AND m.station_id = r.station_id AND m.report_type = r.report_type WHERE r.station_id = ? AND r.report_type = ? AND r.report_date BETWEEN ? AND ?';
        $args = [$station, $type, $from, $to];
        if ($auditor !== null) { $sql .= ' AND r.audit_by = ?'; $args[] = $auditor; }
        $q = $this->db->prepare($sql . ' ORDER BY r.report_date DESC, r.token_id, m.machine_no, r.id');
        $q->execute($args);
        $sheets = []; $targetCache = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $shift = $row['shift_id'] === null ? null : (int)$row['shift_id'];
            $targetKey = $row['report_date'] . ':' . ($shift ?? 0);
            if (!array_key_exists($targetKey, $targetCache)) $targetCache[$targetKey] = $this->targets($station, $type, $row['report_date'], $shift);
            $target = $targetCache[$targetKey][$row['machine_id']] ?? [];
            // These are computed display values, never columns in the report table.
            unset($row['target_id'], $row['is_required'], $row['penalty_amount']);
            $row['required'] = !empty($target['is_required']);
            $row['penalty_rate'] = (float)($target['penalty_amount'] ?? 0);
            $row['penalty'] = $row['required'] && $row['used_status'] === 'N' ? $row['penalty_rate'] : 0.0;
            $key = $row['token_id'];
            if (!isset($sheets[$key])) $sheets[$key] = ['token_id' => $key, 'train_no' => $row['train_no'], 'report_date' => $row['report_date'], 'shift_id' => $row['shift_id'], 'auditor_name' => $row['auditor_name'], 'audit_by' => $row['audit_by'], 'isApproved' => true, 'is_complete' => true, 'required' => 0, 'operated' => 0, 'penalty' => 0.0, 'rows' => []];
            $sheets[$key]['rows'][] = $row;
            $sheets[$key]['is_complete'] = $sheets[$key]['is_complete'] && in_array($row['used_status'], ['Y', 'N'], true);
            $sheets[$key]['isApproved'] = $sheets[$key]['isApproved'] && (bool)$row['isApproved'];
            if ($row['required']) {
                $sheets[$key]['required']++;
                if ($row['used_status'] === 'Y') $sheets[$key]['operated']++;
                else $sheets[$key]['penalty'] += $row['penalty'];
            }
        }
        foreach ($sheets as &$sheet) $sheet['score'] = $sheet['required'] > 0 ? round(100 * $sheet['operated'] / $sheet['required'], 2) : 100.0;
        unset($sheet);
        return array_values($sheets);
    }

    public function summary(int $station, string $type, string $from, string $to): array
    {
        $days = []; $required = 0; $operated = 0; $penalty = 0.0;
        foreach ($this->sheets($station, $type, $from, $to) as $sheet) {
            if (!$sheet['is_complete']) continue;
            $date = $sheet['report_date'];
            $trainNo = (string)($sheet['train_no'] ?? '');
            if (!isset($days[$date])) {
                $days[$date] = ['date' => $date, 'train_numbers' => [], 'required' => 0, 'operated' => 0, 'penalty' => 0.0];
            }
            if ($trainNo !== '' && !in_array($trainNo, $days[$date]['train_numbers'], true)) $days[$date]['train_numbers'][] = $trainNo;
            foreach (['required', 'operated', 'penalty'] as $key) $days[$date][$key] += $sheet[$key];
            $required += $sheet['required']; $operated += $sheet['operated']; $penalty += $sheet['penalty'];
        }
        foreach ($days as &$day) {
            $day['train_no'] = implode(', ', $day['train_numbers']);
            unset($day['train_numbers']);
            $day['score'] = $day['required'] > 0 ? round(100 * $day['operated'] / $day['required'], 2) : 100.0;
            unset($day['required'], $day['operated']);
        }
        unset($day);
        ksort($days);
        return ['score' => $required > 0 ? round(100 * $operated / $required, 2) : ($days ? 100.0 : 0.0), 'penalty' => $penalty, 'days' => array_values($days)];
    }


    public function approve(int $station, string $type, string $token): void
    {
        self::type($type);
        if ($token === '') throw new InvalidArgumentException('Inspection token is required.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT used_status FROM mcc_machine_report WHERE station_id = ? AND report_type = ? AND token_id = ? ORDER BY id FOR UPDATE');
            $q->execute([$station, $type, $token]); $statuses = $q->fetchAll(PDO::FETCH_COLUMN);
            if (!$statuses) throw new InvalidArgumentException('Inspection not found.');
            foreach ($statuses as $status) if (!in_array($status, ['Y', 'N'], true)) throw new InvalidArgumentException('Complete all machine parameters before approval.');
            $q = $this->db->prepare('UPDATE mcc_machine_report SET isApproved = 1 WHERE station_id = ? AND report_type = ? AND token_id = ?');
            $q->execute([$station, $type, $token]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Insert a nonoverlapping target version; shift overrides an all-shift default. */
    public function saveTargets(int $station, string $type, string $from, ?int $shift, array $values): void
    {
        self::type($type); self::date($from); self::shift($shift);
        $machines = array_column($this->machines($station, $type), null, 'machine_id');
        if (!$values) throw new InvalidArgumentException('No target values submitted.');
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM mcc_machine WHERE station_id = ? ORDER BY id FOR UPDATE');
            $lock->execute([$station]); $lock->fetchAll();
            foreach ($values as $id => $value) {
                $required = (string)($value['is_required'] ?? '');
                $penalty = filter_var($value['penalty_amount'] ?? null, FILTER_VALIDATE_FLOAT);
                if (!isset($machines[$id]) || !in_array($required, ['0', '1'], true) || $penalty === false || !is_finite($penalty) || $penalty < 0 || $penalty > 9999999999.99) throw new InvalidArgumentException('Invalid machine target or penalty.');
                $q = $this->db->prepare('SELECT * FROM mcc_machine_target WHERE station_id = ? AND report_type = ? AND machine_id = ? AND shift_id <=> ? ORDER BY effective_from FOR UPDATE');
                $q->execute([$station, $type, $id, $shift]);
                $rows = $q->fetchAll(PDO::FETCH_ASSOC); $end = null; $same = null;
                foreach ($rows as $row) {
                    if ($row['effective_from'] === $from) $same = $row;
                    elseif ($row['effective_from'] > $from && $end === null) $end = date('Y-m-d', strtotime($row['effective_from'] . ' -1 day'));
                    elseif ($row['effective_from'] < $from && ($row['effective_to'] === null || $row['effective_to'] >= $from)) {
                        $close = $this->db->prepare('UPDATE mcc_machine_target SET effective_to = ? WHERE id = ?');
                        $close->execute([date('Y-m-d', strtotime($from . ' -1 day')), $row['id']]);
                    }
                }
                if ($same) {
                    $q = $this->db->prepare('UPDATE mcc_machine_target SET is_required = ?, penalty_amount = ? WHERE id = ?');
                    $q->execute([(int)$required, $penalty, $same['id']]);
                } else {
                    $q = $this->db->prepare('INSERT INTO mcc_machine_target (station_id, report_type, machine_id, shift_id, is_required, penalty_amount, effective_from, effective_to) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $q->execute([$station, $type, $id, $shift, (int)$required, $penalty, $from, $end]);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
