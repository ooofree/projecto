-- ============================================================================
-- Shared current cost baselines and explicit project auxiliary mappings.
--
-- Existing project_cost_prices rows remain project-scoped overrides, and this migration
-- does not backfill or mutate them. Shared baselines have one row per target and
-- are updated in place. Auxiliary_Materials remains project-scoped, and local records
-- must be explicitly mapped to the shared canonical catalog.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `shared_auxiliary_catalog` (
  `shared_aux_id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `unit` varchar(50) NOT NULL,
  `description` text,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`shared_aux_id`),
  UNIQUE KEY `uq_shared_aux_name` (`name`),
  CONSTRAINT `fk_shared_aux_created_by` FOREIGN KEY (`created_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_shared_aux_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_auxiliary_mappings` (
  `mapping_id` int NOT NULL AUTO_INCREMENT,
  `project_id` int NOT NULL,
  `aux_id` int NOT NULL,
  `shared_aux_id` int NOT NULL,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`mapping_id`),
  UNIQUE KEY `uq_project_aux_mapping` (`project_id`, `aux_id`),
  KEY `idx_project_aux_mapping_shared` (`shared_aux_id`),
  CONSTRAINT `fk_project_aux_mapping_project` FOREIGN KEY (`project_id`) REFERENCES `Projects` (`project_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_project_aux_mapping_aux` FOREIGN KEY (`project_id`, `aux_id`)
    REFERENCES `Auxiliary_Materials` (`project_id`, `aux_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_project_aux_mapping_shared` FOREIGN KEY (`shared_aux_id`)
    REFERENCES `shared_auxiliary_catalog` (`shared_aux_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_project_aux_mapping_created_by` FOREIGN KEY (`created_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_project_aux_mapping_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shared_cost_baselines` (
  `baseline_id` int NOT NULL AUTO_INCREMENT,
  `shared_aux_id` int DEFAULT NULL,
  `catalog_id` int DEFAULT NULL,
  `target_key` varchar(60) GENERATED ALWAYS AS (
    COALESCE(CONCAT('a', CAST(`shared_aux_id` AS CHAR)), CONCAT('c', CAST(`catalog_id` AS CHAR)))
  ) STORED,
  `unit_price` decimal(18,4) NOT NULL,
  `currency_code` char(3) NOT NULL DEFAULT 'CNY',
  `pricing_unit` varchar(50) NOT NULL,
  `valid_from` date DEFAULT NULL,
  `valid_to` date DEFAULT NULL,
  `status` enum('active','paused','expired') NOT NULL DEFAULT 'active',
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`baseline_id`),
  UNIQUE KEY `uq_shared_cost_baseline_target` (`target_key`),
  CONSTRAINT `chk_shared_baseline_target_one` CHECK (
    (`shared_aux_id` IS NOT NULL AND `catalog_id` IS NULL)
    OR (`shared_aux_id` IS NULL AND `catalog_id` IS NOT NULL)
  ),
  CONSTRAINT `chk_shared_baseline_unit_positive` CHECK (`unit_price` > 0),
  CONSTRAINT `fk_shared_baseline_aux` FOREIGN KEY (`shared_aux_id`)
    REFERENCES `shared_auxiliary_catalog` (`shared_aux_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_shared_baseline_catalog` FOREIGN KEY (`catalog_id`)
    REFERENCES `resource_catalog` (`catalog_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_shared_baseline_created_by` FOREIGN KEY (`created_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_shared_baseline_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cost_line_results stores the selected source. Add a shared baseline source without
-- changing existing project override / quotation / manual-price source semantics.
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cost_line_results'
    AND COLUMN_NAME = 'shared_cost_baseline_id'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `cost_line_results`
     ADD COLUMN `shared_cost_baseline_id` int DEFAULT NULL AFTER `project_cost_price_id`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cost_line_results'
    AND INDEX_NAME = 'idx_result_shared_baseline'
);
SET @sql := IF(@idx_exists = 0,
  'ALTER TABLE `cost_line_results`
     ADD KEY `idx_result_shared_baseline` (`shared_cost_baseline_id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk_exists := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'cost_line_results'
    AND CONSTRAINT_NAME = 'fk_result_shared_baseline' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql := IF(@fk_exists = 0,
  'ALTER TABLE `cost_line_results`
     ADD CONSTRAINT `fk_result_shared_baseline`
     FOREIGN KEY (`shared_cost_baseline_id`) REFERENCES `shared_cost_baselines` (`baseline_id`) ON DELETE RESTRICT',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @check_exists := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'cost_line_results'
    AND CONSTRAINT_NAME = 'chk_result_source_one' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql := IF(@check_exists > 0,
  'ALTER TABLE `cost_line_results` DROP CONSTRAINT `chk_result_source_one`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE `cost_line_results`
  ADD CONSTRAINT `chk_result_source_one` CHECK (
    (`quotation_id` IS NOT NULL AND `project_cost_price_id` IS NULL
      AND `shared_cost_baseline_id` IS NULL AND `manual_price` IS NULL)
    OR (`quotation_id` IS NULL AND `project_cost_price_id` IS NOT NULL
      AND `shared_cost_baseline_id` IS NULL AND `manual_price` IS NULL)
    OR (`quotation_id` IS NULL AND `project_cost_price_id` IS NULL
      AND `shared_cost_baseline_id` IS NOT NULL AND `manual_price` IS NULL)
    OR (`quotation_id` IS NULL AND `project_cost_price_id` IS NULL
      AND `shared_cost_baseline_id` IS NULL AND `manual_price` IS NOT NULL)
  );
