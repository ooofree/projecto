-- ============================================================================
-- 报价税口径显性化：Material_Quotations 增加 price_basis（报价口径）与 price_ex_tax（折算不含税单价）。
--
-- 口径定稿：BOM 层不含任何税（无税率表、无快照、无税额分摊），BOM 只按
--   「不含税单价 × 计算数量」。税率只存在于对供应商的报价层：报价显性标注
--   含税/不含税，并落一列折算后的不含税单价，供 BOM、招标清单、实际消耗统一比价。
--   confirmed_tax_rate 保留，仅作折算参数与展示，不再向上游成本传递。
--
-- 折算：price_basis = tax_included  → price_ex_tax = purchase_unit_price / (1 + confirmed_tax_rate)
--       price_basis = tax_excluded  → price_ex_tax = purchase_unit_price
--
-- 可重复安全：列存在性判断后再加（MySQL 无 ADD COLUMN IF NOT EXISTS）；回填只补空值。
-- ============================================================================

-- 1) 报价口径列 ----------------------------------------------------------------
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_basis'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `Material_Quotations`
     ADD COLUMN `price_basis` enum(''tax_included'',''tax_excluded'') NOT NULL DEFAULT ''tax_included''
       COMMENT ''报价口径：tax_included 供应商报含税价 / tax_excluded 供应商报不含税价'' AFTER `purchase_unit_price`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 不含税单价列（BOM 取价的唯一来源） ----------------------------------------
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_ex_tax'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `Material_Quotations`
     ADD COLUMN `price_ex_tax` decimal(18,4) DEFAULT NULL
       COMMENT ''折算不含税单价 = 含税价/(1+税率)；不含税报价等于原价'' AFTER `price_basis`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) 存量回填：历史报价默认视为含税（confirmed_tax_rate 为 0 时等价于原价） ------
UPDATE `Material_Quotations`
   SET `price_ex_tax` = ROUND(`purchase_unit_price` / (1 + `confirmed_tax_rate`), 4)
 WHERE `price_ex_tax` IS NULL
   AND `confirmed_tax_rate` >= 0;
