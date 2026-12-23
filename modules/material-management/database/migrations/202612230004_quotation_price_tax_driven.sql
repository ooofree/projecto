-- ============================================================================
-- 报价税口径收敛：去掉「报价口径」开关，价格口径只由税率决定。
--
-- 定稿规则（2026-12-23 修订）：
--   ① 不填税率 → 录入价就是**不含税价**；
--   ② 填了税率 → 录入价是**含税价**，保存时折算不含税价，并留底含税价。
--   → 因此 Material_Quotations.purchase_unit_price 统一为「不含税单价」（成本链唯一取价来源），
--     新增 price_inc_tax 保存「含税单价」（仅在有税率时有值），
--     上一版的 price_basis（含税/不含税开关）与 price_ex_tax（冗余的不含税列）一并删除。
--
-- 存量转换：price_ex_tax 已按含税假设折算过，故 purchase_unit_price 取其值；
--   原 purchase_unit_price（含税原值）搬进 price_inc_tax；税率为 0 的行两者相同，含税价留空。
-- 可重复安全：加列/删列均先判存在；转换只在 price_ex_tax 列仍存在时执行一次。
-- ============================================================================

-- 1) 含税单价列 ----------------------------------------------------------------
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_inc_tax'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `Material_Quotations`
     ADD COLUMN `price_inc_tax` decimal(18,4) DEFAULT NULL
       COMMENT ''含税单价（填了税率时由不含税单价×1+税率回算/留底；无税率为 NULL）''
       AFTER `purchase_unit_price`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 存量转换：把不含税价落到 purchase_unit_price，把含税原值搬进 price_inc_tax ------
--    MySQL 单表 UPDATE 的 SET 自左向右求值，先写 price_inc_tax 再覆盖 purchase_unit_price。
SET @has_ex := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_ex_tax'
);
SET @sql := IF(@has_ex > 0,
  'UPDATE `Material_Quotations`
      SET `price_inc_tax` = IF(`confirmed_tax_rate` > 0, ROUND(`purchase_unit_price`, 4), NULL),
          `purchase_unit_price` = COALESCE(`price_ex_tax`, ROUND(`purchase_unit_price` / (1 + `confirmed_tax_rate`), 4))
    WHERE `price_ex_tax` IS NOT NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) 删除上一版冗余列 ----------------------------------------------------------
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_basis'
);
SET @sql := IF(@col_exists > 0,
  'ALTER TABLE `Material_Quotations` DROP COLUMN `price_basis`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_ex_tax'
);
SET @sql := IF(@col_exists > 0,
  'ALTER TABLE `Material_Quotations` DROP COLUMN `price_ex_tax`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4) 单价列语义固定为不含税 ----------------------------------------------------
ALTER TABLE `Material_Quotations`
  MODIFY COLUMN `purchase_unit_price` decimal(18,4) NOT NULL
    COMMENT '不含税单价（统一口径；有税率时由录入的含税价折算，成本链唯一取价来源）';
