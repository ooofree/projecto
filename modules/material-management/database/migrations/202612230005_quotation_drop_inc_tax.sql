-- ============================================================================
-- 报价税口径最终收敛：录入即不含税，含税价改为动态计算、不落库。
--
-- 定稿规则（2026-12-23 再修订）：
--   ① 报价单价一律按**不含税单价**填报，原样入库，保存时不做任何折税运算；
--   ② 含税价 = 不含税单价 × (1 + 税率)，只在页面/报表上现算，不写数据库；
--   ③ 税率 confirmed_tax_rate 保留，仅作计算参数与记录，缺省 0 表示未标注。
--
-- 因此删除上一版的 price_inc_tax 列（含税价留底已无必要）。
-- 可重复安全：删列前先判存在。
-- ============================================================================

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Material_Quotations' AND COLUMN_NAME = 'price_inc_tax'
);
SET @sql := IF(@col_exists > 0,
  'ALTER TABLE `Material_Quotations` DROP COLUMN `price_inc_tax`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 单价列语义：不含税，录入值即最终值 --------------------------------------------
ALTER TABLE `Material_Quotations`
  MODIFY COLUMN `purchase_unit_price` decimal(18,4) NOT NULL
    COMMENT '不含税单价（录入值即最终值；含税价＝本值×(1+税率)，动态计算不落库）';
