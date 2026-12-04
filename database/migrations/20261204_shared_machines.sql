-- One machine master, scoped by station and report type; no mapping table.
CREATE TABLE IF NOT EXISTS mcc_machine (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    station_id INT NOT NULL,
    report_type ENUM('NORMAL','INTENSIVE','PANTRY','PRT','VB','DC') NOT NULL,
    machine_no VARCHAR(100) NOT NULL,
    machine_name VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_machine_station_number (station_id, report_type, machine_no),
    UNIQUE KEY uq_machine_station_reference (id, station_id),
    KEY idx_machine_station_active (station_id, report_type, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcc_machine_target (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    station_id INT NOT NULL,
    report_type ENUM('NORMAL','INTENSIVE','PANTRY','PRT','VB','DC') NOT NULL,
    machine_id BIGINT UNSIGNED NOT NULL,
    shift_id TINYINT UNSIGNED NULL,
    is_required TINYINT(1) NOT NULL DEFAULT 1,
    penalty_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_machine_target_lookup (station_id, report_type, machine_id, effective_from, effective_to),
    CONSTRAINT fk_shared_target_machine FOREIGN KEY (machine_id, station_id) REFERENCES mcc_machine(id, station_id),
    CONSTRAINT chk_target_shift CHECK (shift_id IS NULL OR shift_id BETWEEN 1 AND 3),
    CONSTRAINT chk_target_penalty CHECK (penalty_amount >= 0),
    CONSTRAINT chk_target_dates CHECK (effective_to IS NULL OR effective_to >= effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcc_machine_report (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    station_id INT NOT NULL,
    report_type ENUM('NORMAL','INTENSIVE','PANTRY','PRT','VB','DC') NOT NULL,
    token_id VARCHAR(100) NOT NULL,
    train_no VARCHAR(30) NULL,
    machine_id BIGINT UNSIGNED NOT NULL,
    used_status ENUM('Y','N') NOT NULL,
    shift_id TINYINT UNSIGNED NULL,
    report_date DATE NOT NULL,
    audit_by INT NULL,
    auditor_name VARCHAR(255) NULL,
    isApproved TINYINT(1) NOT NULL DEFAULT 0,
    target_id BIGINT UNSIGNED NULL,
    is_required TINYINT(1) NOT NULL DEFAULT 0,
    penalty_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_machine_inspection (station_id, report_type, token_id, machine_id),
    KEY idx_machine_report_dates (station_id, report_type, report_date),
    KEY idx_machine_report_auditor (station_id, audit_by, report_date),
    CONSTRAINT fk_shared_report_machine FOREIGN KEY (machine_id, station_id) REFERENCES mcc_machine(id, station_id),
    CONSTRAINT fk_shared_report_target FOREIGN KEY (target_id) REFERENCES mcc_machine_target(id),
    CONSTRAINT chk_report_shift CHECK (shift_id IS NULL OR shift_id BETWEEN 1 AND 3),
    CONSTRAINT chk_report_train CHECK ((report_type = 'DC' AND train_no IS NULL) OR (report_type <> 'DC' AND train_no IS NOT NULL AND CHAR_LENGTH(TRIM(train_no)) > 0)),
    CONSTRAINT chk_report_penalty CHECK (penalty_amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Copy and validate ALL old machine masters before deleting any old tables.
-- The procedure also upgrades an earlier mcc_machine table without report_type.
-- Old report/target data is not imported. Existing new-system data is retained.
DELIMITER $$
DROP PROCEDURE IF EXISTS mcc_migrate_machine_inventory$$
CREATE PROCEDURE mcc_migrate_machine_inventory()
BEGIN
    DECLARE v_done BOOLEAN DEFAULT FALSE;
    DECLARE v_table VARCHAR(100);
    DECLARE v_type VARCHAR(20);
    DECLARE v_count INT DEFAULT 0;
    DECLARE inventory_cursor CURSOR FOR
        SELECT 'mcc_normal_machine_param', 'NORMAL' UNION ALL
        SELECT 'mcc_intensive_machine_param', 'INTENSIVE' UNION ALL
        SELECT 'mcc_intensive_pantry_machine_param', 'PANTRY' UNION ALL
        SELECT 'mcc_prt_machine_param', 'PRT' UNION ALL
        SELECT 'mcc_vb_machine_param', 'VB' UNION ALL
        SELECT 'dc_mcc_machine_param', 'DC';
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    SELECT COUNT(*) INTO v_count FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'mcc_machine' AND column_name = 'report_type';
    IF v_count = 0 THEN
        ALTER TABLE mcc_machine ADD COLUMN report_type ENUM('NORMAL','INTENSIVE','PANTRY','PRT','VB','DC') NULL AFTER station_id;
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'mcc_machine' AND index_name = 'uq_machine_station_number' AND column_name = 'report_type';
    IF v_count = 0 THEN
        SELECT COUNT(*) INTO v_count FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'mcc_machine' AND index_name = 'uq_machine_station_number';
        IF v_count > 0 THEN
            ALTER TABLE mcc_machine DROP INDEX uq_machine_station_number;
        END IF;
        ALTER TABLE mcc_machine ADD UNIQUE KEY uq_machine_station_number (station_id, report_type, machine_no);
    END IF;

    START TRANSACTION;
    OPEN inventory_cursor;
    copy_inventory: LOOP
        FETCH inventory_cursor INTO v_table, v_type;
        IF v_done THEN LEAVE copy_inventory; END IF;
        SELECT COUNT(*) INTO v_count FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = v_table;
        IF v_count > 0 THEN
            SET @mcc_machine_sql = CONCAT('SELECT COUNT(*) INTO @mcc_machine_invalid FROM `', v_table,
                '` WHERE station_id IS NULL OR station_id <= 0 OR machine_no IS NULL OR TRIM(machine_no) = '''' OR machine_name IS NULL OR TRIM(machine_name) = ''''');
            PREPARE machine_statement FROM @mcc_machine_sql;
            EXECUTE machine_statement;
            DEALLOCATE PREPARE machine_statement;
            IF @mcc_machine_invalid > 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid old machine station/number/name. Old tables were not removed.';
            END IF;
            SET @mcc_machine_sql = CONCAT('SELECT COUNT(*) INTO @mcc_machine_conflicts FROM (SELECT station_id, TRIM(machine_no) FROM `', v_table,
                '` GROUP BY station_id, TRIM(machine_no) HAVING COUNT(DISTINCT TRIM(machine_name)) > 1) AS conflicting_machines');
            PREPARE machine_statement FROM @mcc_machine_sql;
            EXECUTE machine_statement;
            DEALLOCATE PREPARE machine_statement;
            IF @mcc_machine_conflicts > 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Conflicting old machine names for a station/type/number. Old tables were not removed.';
            END IF;
            SET @mcc_machine_sql = CONCAT('SELECT COUNT(*) INTO @mcc_machine_conflicts FROM `', v_table,
                '` old_machine JOIN mcc_machine new_machine ON new_machine.station_id = old_machine.station_id AND new_machine.report_type = ', QUOTE(v_type),
                ' AND new_machine.machine_no = TRIM(old_machine.machine_no) WHERE new_machine.machine_name <> TRIM(old_machine.machine_name)');
            PREPARE machine_statement FROM @mcc_machine_sql;
            EXECUTE machine_statement;
            DEALLOCATE PREPARE machine_statement;
            IF @mcc_machine_conflicts > 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Old and new machine names conflict. Old tables were not removed.';
            END IF;
            SET @mcc_machine_sql = CONCAT('INSERT INTO mcc_machine (station_id, report_type, machine_no, machine_name) SELECT DISTINCT station_id, ',
                QUOTE(v_type), ', TRIM(machine_no), TRIM(machine_name) FROM `', v_table, '` ORDER BY station_id, TRIM(machine_no) ON DUPLICATE KEY UPDATE id = mcc_machine.id');
            PREPARE machine_statement FROM @mcc_machine_sql;
            EXECUTE machine_statement;
            DEALLOCATE PREPARE machine_statement;
        END IF;
    END LOOP;
    CLOSE inventory_cursor;

    -- Preserve any new reports/targets already using an earlier untyped master.
    INSERT INTO mcc_machine (station_id, report_type, machine_no, machine_name, is_active)
        SELECT DISTINCT m.station_id, refs.report_type, m.machine_no, m.machine_name, m.is_active
        FROM mcc_machine m JOIN (
            SELECT machine_id, report_type FROM mcc_machine_report
            UNION SELECT machine_id, report_type FROM mcc_machine_target
        ) refs ON refs.machine_id = m.id
        WHERE m.report_type IS NULL
        ON DUPLICATE KEY UPDATE id = mcc_machine.id;
    SELECT COUNT(*) INTO v_count FROM mcc_machine old_machine
        JOIN mcc_machine new_machine ON new_machine.station_id = old_machine.station_id
            AND new_machine.machine_no = old_machine.machine_no AND new_machine.report_type IS NOT NULL
        WHERE old_machine.report_type IS NULL AND old_machine.machine_name <> new_machine.machine_name;
    IF v_count > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An untyped machine has conflicting names. Assign its report type before retrying.';
    END IF;
    UPDATE mcc_machine_report r JOIN mcc_machine old_machine ON old_machine.id = r.machine_id AND old_machine.report_type IS NULL
        JOIN mcc_machine new_machine ON new_machine.station_id = r.station_id AND new_machine.report_type = r.report_type AND new_machine.machine_no = old_machine.machine_no
        SET r.machine_id = new_machine.id;
    UPDATE mcc_machine_target t JOIN mcc_machine old_machine ON old_machine.id = t.machine_id AND old_machine.report_type IS NULL
        JOIN mcc_machine new_machine ON new_machine.station_id = t.station_id AND new_machine.report_type = t.report_type AND new_machine.machine_no = old_machine.machine_no
        SET t.machine_id = new_machine.id;
    SELECT COUNT(*) INTO v_count FROM mcc_machine old_machine
        WHERE old_machine.report_type IS NULL AND NOT EXISTS (
            SELECT 1 FROM mcc_machine new_machine WHERE new_machine.report_type IS NOT NULL
                AND new_machine.station_id = old_machine.station_id AND new_machine.machine_no = old_machine.machine_no
        );
    IF v_count > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Some machines have no identifiable type. Assign report_type or restore old machine masters before retrying.';
    END IF;
    DELETE FROM mcc_machine WHERE report_type IS NULL;
    COMMIT;
    ALTER TABLE mcc_machine MODIFY report_type ENUM('NORMAL','INTENSIVE','PANTRY','PRT','VB','DC') NOT NULL;

-- Master inventory is now preserved. Only old reports/targets/shifts are discarded.
-- Foreign-key checks stay ON. The three new tables are never dropped.
DROP TABLE IF EXISTS mcc_normal_machine_report;
DROP TABLE IF EXISTS mcc_intensive_machine_report;
DROP TABLE IF EXISTS mcc_intensive_pantry_machine_report;
DROP TABLE IF EXISTS mcc_prt_machine_report;
DROP TABLE IF EXISTS mcc_vb_machine_report;
DROP TABLE IF EXISTS dc_mcc_machine_report;

DROP TABLE IF EXISTS mcc_normal_machine_target;
DROP TABLE IF EXISTS mcc_intensive_machine_target;
DROP TABLE IF EXISTS mcc_intensive_pantry_machine_target;
DROP TABLE IF EXISTS mcc_prt_machine_target;
DROP TABLE IF EXISTS mcc_vb_machine_target;
DROP TABLE IF EXISTS dc_mcc_machine_target;

DROP TABLE IF EXISTS mcc_normal_machine_param;
DROP TABLE IF EXISTS mcc_intensive_machine_param;
DROP TABLE IF EXISTS mcc_intensive_pantry_machine_param;
DROP TABLE IF EXISTS mcc_prt_machine_param;
DROP TABLE IF EXISTS mcc_vb_machine_param;
DROP TABLE IF EXISTS dc_mcc_machine_param;

DROP TABLE IF EXISTS mcc_normal_machine_shifts;
DROP TABLE IF EXISTS mcc_intensive_machine_shifts;
DROP TABLE IF EXISTS mcc_intensive_pantry_machine_shifts;
DROP TABLE IF EXISTS mcc_prt_machine_shifts;
DROP TABLE IF EXISTS mcc_vb_machine_shifts;
DROP TABLE IF EXISTS dc_mcc_machine_shifts;
END$$
CALL mcc_migrate_machine_inventory()$$
DROP PROCEDURE mcc_migrate_machine_inventory$$
DELIMITER ;
