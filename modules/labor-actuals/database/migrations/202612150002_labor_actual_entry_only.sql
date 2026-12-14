-- Keep historic rate snapshots intact, but let new labor entries store work facts
-- without a rate, amount, or mandatory crew assignment.

SET @labor_actuals_drop_check = IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
   WHERE constraint_schema = DATABASE()
     AND table_name = 'labor_actual_worklogs'
     AND constraint_name = 'chk_labor_worklog_amount'
     AND constraint_type = 'CHECK') > 0,
  'ALTER TABLE `labor_actual_worklogs` DROP CHECK `chk_labor_worklog_amount`',
  'SELECT 1'
);
PREPARE labor_actuals_migration_stmt FROM @labor_actuals_drop_check;
EXECUTE labor_actuals_migration_stmt;
DEALLOCATE PREPARE labor_actuals_migration_stmt;

ALTER TABLE `labor_actual_worklogs`
  MODIFY `crew_id` int DEFAULT NULL,
  MODIFY `crew_name_snapshot` varchar(255) DEFAULT NULL,
  MODIFY `crew_type_snapshot` varchar(100) DEFAULT NULL,
  MODIFY `pricing_unit` varchar(50) DEFAULT NULL,
  MODIFY `unit_price` decimal(18,4) DEFAULT NULL,
  MODIFY `currency_code` char(3) DEFAULT NULL,
  MODIFY `amount` decimal(18,4) DEFAULT NULL,
  MODIFY `price_source` enum('project_cost_price','shared_baseline') DEFAULT NULL,
  MODIFY `price_source_id` int DEFAULT NULL;

SET @labor_actuals_add_check = IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
   WHERE constraint_schema = DATABASE()
     AND table_name = 'labor_actual_worklogs'
     AND constraint_name = 'chk_labor_worklog_amount'
     AND constraint_type = 'CHECK') = 0,
  'ALTER TABLE `labor_actual_worklogs`
     ADD CONSTRAINT `chk_labor_worklog_amount` CHECK (
       (`pricing_unit` IS NULL AND `unit_price` IS NULL AND `currency_code` IS NULL
         AND `amount` IS NULL AND `price_source` IS NULL AND `price_source_id` IS NULL)
       OR
       (`pricing_unit` IS NOT NULL AND `unit_price` IS NOT NULL AND `unit_price` > 0
         AND `currency_code` IS NOT NULL AND `amount` IS NOT NULL
         AND `amount` = `worker_count` * `unit_price`
         AND `price_source` IS NOT NULL AND `price_source_id` IS NOT NULL)
     )',
  'SELECT 1'
);
PREPARE labor_actuals_migration_stmt FROM @labor_actuals_add_check;
EXECUTE labor_actuals_migration_stmt;
DEALLOCATE PREPARE labor_actuals_migration_stmt;
