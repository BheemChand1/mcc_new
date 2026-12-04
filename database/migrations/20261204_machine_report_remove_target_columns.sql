-- Upgrade existing report tables. Only the three redundant report columns and
-- their dependent constraints are removed. Report rows and target settings remain.
DELIMITER $$
DROP PROCEDURE IF EXISTS mcc_remove_machine_report_target_columns$$
CREATE PROCEDURE mcc_remove_machine_report_target_columns()
BEGIN
    DECLARE v_done BOOLEAN DEFAULT FALSE;
    DECLARE v_constraint VARCHAR(64);
    DECLARE v_kind VARCHAR(64);
    DECLARE v_count INT DEFAULT 0;
    DECLARE constraints_cursor CURSOR FOR
        SELECT DISTINCT tc.constraint_name, tc.constraint_type
        FROM information_schema.table_constraints tc
        LEFT JOIN information_schema.key_column_usage k
            ON k.constraint_schema = tc.constraint_schema AND k.constraint_name = tc.constraint_name AND k.table_name = tc.table_name
        LEFT JOIN information_schema.check_constraints c
            ON c.constraint_schema = tc.constraint_schema AND c.constraint_name = tc.constraint_name
        WHERE tc.table_schema = DATABASE() AND tc.table_name = 'mcc_machine_report'
          AND ((tc.constraint_type = 'FOREIGN KEY' AND k.column_name IN ('target_id', 'is_required', 'penalty_amount'))
            OR (tc.constraint_type = 'CHECK' AND (c.check_clause LIKE '%penalty_amount%' OR c.check_clause LIKE '%is_required%' OR c.check_clause LIKE '%target_id%')));
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = TRUE;

    SELECT COUNT(*) INTO v_count FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'mcc_machine_report';
    IF v_count = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mcc_machine_report does not exist. Run the machine setup migration first.';
    END IF;
    OPEN constraints_cursor;
    remove_constraints: LOOP
        FETCH constraints_cursor INTO v_constraint, v_kind;
        IF v_done THEN LEAVE remove_constraints; END IF;
        IF v_kind = 'FOREIGN KEY' THEN
            SET @mcc_machine_alter = CONCAT('ALTER TABLE mcc_machine_report DROP FOREIGN KEY `', REPLACE(v_constraint, '`', '``'), '`');
        ELSEIF VERSION() LIKE '%MariaDB%' THEN
            SET @mcc_machine_alter = CONCAT('ALTER TABLE mcc_machine_report DROP CONSTRAINT `', REPLACE(v_constraint, '`', '``'), '`');
        ELSE
            SET @mcc_machine_alter = CONCAT('ALTER TABLE mcc_machine_report DROP CHECK `', REPLACE(v_constraint, '`', '``'), '`');
        END IF;
        PREPARE machine_alter FROM @mcc_machine_alter;
        EXECUTE machine_alter;
        DEALLOCATE PREPARE machine_alter;
    END LOOP;
    CLOSE constraints_cursor;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'mcc_machine_report' AND column_name = 'target_id';
    IF v_count > 0 THEN ALTER TABLE mcc_machine_report DROP COLUMN target_id; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'mcc_machine_report' AND column_name = 'is_required';
    IF v_count > 0 THEN ALTER TABLE mcc_machine_report DROP COLUMN is_required; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'mcc_machine_report' AND column_name = 'penalty_amount';
    IF v_count > 0 THEN ALTER TABLE mcc_machine_report DROP COLUMN penalty_amount; END IF;
END$$
CALL mcc_remove_machine_report_target_columns()$$
DROP PROCEDURE mcc_remove_machine_report_target_columns$$
DELIMITER ;
