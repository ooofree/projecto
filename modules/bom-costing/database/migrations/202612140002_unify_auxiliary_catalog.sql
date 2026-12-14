-- Promote the material-management auxiliary directory to the single shared catalog.
-- Existing project-local auxiliary rows or mappings require reconciliation and must not be dropped.
-- MySQL DDL is not transactional. Take a backup and restore/reconcile before retrying after partial failure.
SET @legacy_aux_rows := (SELECT COUNT(*) FROM `Auxiliary_Materials`);
SET @legacy_mapping_rows := (SELECT COUNT(*) FROM `project_auxiliary_mappings`);
CREATE TEMPORARY TABLE `__auxiliary_catalog_migration_guard` (
  `guard_id` int NOT NULL,
  UNIQUE KEY `migration_requires_auxiliary_reconciliation` (`guard_id`)
);
INSERT INTO `__auxiliary_catalog_migration_guard` (`guard_id`) VALUES (1);
SET @sql := IF(
  @legacy_aux_rows > 0 OR @legacy_mapping_rows > 0,
  'INSERT INTO `__auxiliary_catalog_migration_guard` (`guard_id`) VALUES (1)',
  'SET @auxiliary_catalog_migration_guard_noop = 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
DROP TEMPORARY TABLE `__auxiliary_catalog_migration_guard`;

ALTER TABLE `project_cost_prices`
  DROP FOREIGN KEY `fk_cost_price_aux`;

ALTER TABLE `bom_costing_resources`
  DROP FOREIGN KEY `fk_resource_aux`;

ALTER TABLE `actual_cost_records`
  DROP FOREIGN KEY `fk_actual_aux`;

ALTER TABLE `shared_cost_baselines`
  DROP FOREIGN KEY `fk_shared_baseline_aux`,
  DROP CHECK `chk_shared_baseline_target_one`,
  DROP INDEX `uq_shared_cost_baseline_target`,
  DROP COLUMN `target_key`;

DROP TABLE `project_auxiliary_mappings`;

ALTER TABLE `Auxiliary_Materials`
  DROP FOREIGN KEY `fk_auxiliary_project_o`,
  DROP INDEX `uq_auxiliary_project_id`,
  DROP INDEX `idx_auxiliary_project_name`;

RENAME TABLE
  `Auxiliary_Materials` TO `Auxiliary_Materials_legacy`,
  `shared_auxiliary_catalog` TO `Auxiliary_Materials`;

DROP TABLE `Auxiliary_Materials_legacy`;

ALTER TABLE `Auxiliary_Materials`
  RENAME COLUMN `shared_aux_id` TO `aux_id`,
  CHANGE COLUMN `name` `aux_name` varchar(255) NOT NULL,
  DROP INDEX `uq_shared_aux_name`,
  ADD UNIQUE KEY `uq_auxiliary_name` (`aux_name`);

ALTER TABLE `shared_cost_baselines`
  RENAME COLUMN `shared_aux_id` TO `aux_id`,
  ADD COLUMN `target_key` varchar(60) GENERATED ALWAYS AS (
    COALESCE(CONCAT('a', CAST(`aux_id` AS CHAR)), CONCAT('c', CAST(`catalog_id` AS CHAR)))
  ) STORED,
  ADD UNIQUE KEY `uq_shared_cost_baseline_target` (`target_key`),
  ADD CONSTRAINT `chk_shared_baseline_target_one` CHECK (
    (`aux_id` IS NOT NULL AND `catalog_id` IS NULL)
    OR (`aux_id` IS NULL AND `catalog_id` IS NOT NULL)
  ),
  ADD CONSTRAINT `fk_shared_baseline_aux` FOREIGN KEY (`aux_id`)
    REFERENCES `Auxiliary_Materials` (`aux_id`) ON DELETE RESTRICT;

ALTER TABLE `project_cost_prices`
  ADD KEY `idx_cost_price_aux` (`aux_id`),
  ADD CONSTRAINT `fk_cost_price_aux` FOREIGN KEY (`aux_id`)
    REFERENCES `Auxiliary_Materials` (`aux_id`) ON DELETE RESTRICT;

ALTER TABLE `bom_costing_resources`
  ADD KEY `idx_resource_aux` (`aux_id`),
  ADD CONSTRAINT `fk_resource_aux` FOREIGN KEY (`aux_id`)
    REFERENCES `Auxiliary_Materials` (`aux_id`) ON DELETE RESTRICT;

ALTER TABLE `actual_cost_records`
  ADD KEY `idx_actual_aux` (`aux_id`),
  ADD CONSTRAINT `fk_actual_aux` FOREIGN KEY (`aux_id`)
    REFERENCES `Auxiliary_Materials` (`aux_id`) ON DELETE RESTRICT;
