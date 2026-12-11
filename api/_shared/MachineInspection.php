<?php

date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../../includes/MachineReports.php';
require_once __DIR__ . '/../datetime_logic/railway_date.php';

/** Train/depot machine API workflow. Request handlers live in each report folder. */
final class MachineInspection
{
    public function __construct(private PDO $db) {}

    public static function reportDate(array $data): string
    {
        $date = $data['report_date'] ?? $data['date'] ?? null;
        return $date === null || $date === '' ? getRailwayOperatingDate() : MachineReports::date((string)$date);
    }

    private static function train(string $type, $train): ?string
    {
        if ($type === 'DC') return null;
        if (!is_string($train) && !is_int($train)) throw new InvalidArgumentException('train_no is required.');
        $train = trim((string)$train);
        if ($train === '' || strlen($train) > 30) throw new InvalidArgumentException('train_no is required and must not exceed 30 characters.');
        return $train;
    }

    private static function token($token): string
    {
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $token)) throw new InvalidArgumentException('A valid token_id is required.');
        return $token;
    }

    private static function writer(string $role): void
    {
        if (!in_array($role, ['AUDITOR', 'EDITOR', 'CDO'], true)) throw new RuntimeException('This account cannot create or update machine reports.');
    }

    private function lockInventory(int $station, string $type): void
    {
        $q = $this->db->prepare('SELECT id FROM mcc_machine WHERE station_id = ? AND report_type = ? ORDER BY id FOR UPDATE');
        $q->execute([$station, $type]); $q->fetchAll();
    }

    public function create(int $station, string $type, array $data, int $actor, string $role, string $name): array
    {
        MachineReports::type($type); self::writer($role);
        $train = self::train($type, $data['train_no'] ?? null);
        $date = self::reportDate($data);
        $shift = MachineReports::shift($data['shift_id'] ?? null);
        $token = !empty($data['token_id']) ? self::token($data['token_id']) : 'MCH-' . $type . '-' . bin2hex(random_bytes(16));
        $this->db->beginTransaction();
        try {
            $this->lockInventory($station, $type);
            $q = $this->db->prepare('SELECT * FROM mcc_machine_report WHERE station_id = ? AND report_type = ? AND token_id = ? ORDER BY id FOR UPDATE');
            $q->execute([$station, $type, $token]); $existing = $q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($existing as $row) {
                if ($role === 'AUDITOR' && (int)$row['audit_by'] !== $actor) throw new RuntimeException('This report belongs to another auditor.');
                if ($row['train_no'] !== $train || $row['report_date'] !== $date || ($row['shift_id'] === null ? null : (int)$row['shift_id']) !== $shift) throw new DomainException('The token is already used for a different train, date or shift.');
            }
            if ($existing) {
                $count = count($existing);
            } else {
                $machines = (new MachineReports($this->db))->machines($station, $type);
                if (!$machines) throw new InvalidArgumentException('No active machines are configured for this station and report type.');
                $q = $this->db->prepare('INSERT INTO mcc_machine_report (station_id, report_type, token_id, train_no, machine_id, used_status, shift_id, report_date, audit_by, auditor_name) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)');
                foreach ($machines as $machine) $q->execute([$station, $type, $token, $train, $machine['machine_id'], $shift, $date, $actor, $name]);
                $count = count($machines);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return ['train_no' => $train, 'token_id' => $token, 'report_date' => $date, 'shift_id' => $shift, 'machine_count' => $count, 'created' => !$existing];
    }

    /** Completion means every recorded machine has an explicit Y/N answer. */
    public function trains(int $station, string $type, string $date, int $actor, string $role): array
    {
        MachineReports::type($type); MachineReports::date($date);
        $sql = "SELECT train_no, token_id, MIN(CASE WHEN used_status IN ('Y', 'N') THEN 1 ELSE 0 END) AS train_status FROM mcc_machine_report WHERE station_id = ? AND report_type = ? AND report_date = ?";
        $args = [$station, $type, $date];
        if ($role === 'AUDITOR') { $sql .= ' AND audit_by = ?'; $args[] = $actor; }
        $q = $this->db->prepare($sql . ' GROUP BY train_no, token_id ORDER BY MAX(id) DESC');
        $q->execute($args);
        $trains = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($trains as &$train) $train['train_status'] = (int)$train['train_status'];
        unset($train);
        return $trains;
    }

    private function rows(int $station, string $type, $train, $token, int $actor, string $role, bool $lock = false): array
    {
        MachineReports::type($type); $train = self::train($type, $train); $token = self::token($token);
        $sql = 'SELECT r.*, m.machine_no, m.machine_name FROM mcc_machine_report r JOIN mcc_machine m ON m.id = r.machine_id AND m.station_id = r.station_id AND m.report_type = r.report_type WHERE r.station_id = ? AND r.report_type = ? AND r.token_id = ? AND r.train_no <=> ?';
        $args = [$station, $type, $token, $train];
        if ($role === 'AUDITOR') { $sql .= ' AND r.audit_by = ?'; $args[] = $actor; }
        $q = $this->db->prepare($sql . ' ORDER BY r.machine_id' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute($args); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) throw new OutOfBoundsException('No machine report found for this train_no and token_id.');
        return $rows;
    }

    public function parameters(int $station, string $type, array $data, int $actor, string $role): array
    {
        $rows = $this->rows($station, $type, $data['train_no'] ?? null, $data['token_id'] ?? null, $actor, $role);
        $parameters = [];
        foreach ($rows as $row) $parameters[] = ['machine_id' => (int)$row['machine_id'], 'machine_no' => $row['machine_no'], 'machine_name' => $row['machine_name'], 'used_status' => $row['used_status']];
        return ['train_no' => $rows[0]['train_no'], 'token_id' => $rows[0]['token_id'], 'parameters' => $parameters];
    }

    /** Update supplied parameters only. Untouched parameters remain NULL. Never inserts. */
    public function update(int $station, string $type, array $data, int $actor, string $role): array
    {
        MachineReports::type($type); self::writer($role);
        $parameters = $data['parameters'] ?? null;
        if (!is_array($parameters) || !$parameters) throw new InvalidArgumentException('parameters must be a nonempty array.');
        $values = [];
        foreach ($parameters as $parameter) {
            if (!is_array($parameter)) throw new InvalidArgumentException('Invalid parameter.');
            $id = filter_var($parameter['machine_id'] ?? null, FILTER_VALIDATE_INT);
            $status = $parameter['used_status'] ?? null;
            if (!$id || $id < 1 || !is_string($status) || !in_array(strtoupper(trim($status)), ['Y', 'N'], true) || isset($values[$id])) throw new InvalidArgumentException('Each parameter needs a unique machine_id and used_status Y or N.');
            $values[$id] = strtoupper(trim($status));
        }
        $this->db->beginTransaction();
        try {
            $this->lockInventory($station, $type);
            $rows = $this->rows($station, $type, $data['train_no'] ?? null, $data['token_id'] ?? null, $actor, $role, true);
            $byId = array_column($rows, null, 'machine_id');
            foreach ($rows as $row) if ((int)$row['isApproved'] === 1) throw new DomainException('Approved machine reports cannot be updated.');
            foreach ($values as $id => $status) if (!isset($byId[$id])) throw new InvalidArgumentException('Machine does not belong to this train report.');
            $q = $this->db->prepare('UPDATE mcc_machine_report SET used_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND station_id = ? AND report_type = ? AND token_id = ?');
            foreach ($values as $id => $status) $q->execute([$status, $byId[$id]['id'], $station, $type, $rows[0]['token_id']]);
            $complete = true;
            foreach ($rows as $row) if (!in_array($values[$row['machine_id']] ?? $row['used_status'], ['Y', 'N'], true)) $complete = false;
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return ['train_no' => $rows[0]['train_no'], 'token_id' => $rows[0]['token_id'], 'parameters_updated' => count($values), 'is_complete' => $complete];
    }
}
