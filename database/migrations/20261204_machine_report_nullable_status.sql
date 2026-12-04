-- Preserve existing Y/N answers and allow newly created train/depot rows to be unanswered.
ALTER TABLE mcc_machine_report MODIFY used_status ENUM('Y','N') NULL DEFAULT NULL;
