-- 按业务确认：取消“单位工程”这一层，清单项直接挂专业（discipline_code）。
-- 原表 5 张分部分项表与 5 个专业一一对应，单位工程只是多余的中间层，
-- 且其名称（房屋建筑与装饰工程）容易被误当作分类使用。
--
-- 迁移顺序：先回填专业 → 再拆清单项对单位工程的依赖 → 最后删表。
-- 已导入的清单项数据保留，只换归属字段。

-- ① 回填：把原单位工程的专业写回清单项（清单项自身已有显式专业的保持不变）。
UPDATE `Tender_Boq_Items` i
  JOIN `Tender_Unit_Projects` u
    ON u.`project_id` = i.`project_id` AND u.`unit_project_id` = i.`unit_project_id`
   SET i.`discipline_code` = COALESCE(i.`discipline_code`, u.`discipline_code`);

-- ② 清单项：去掉单位工程归属，专业改为必填；补专业内序号唯一约束。
ALTER TABLE `Tender_Boq_Items`
  DROP FOREIGN KEY `fk_boq_item_unit_project`;

ALTER TABLE `Tender_Boq_Items`
  DROP INDEX `idx_boq_item_unit_project_seq`;

ALTER TABLE `Tender_Boq_Items`
  DROP COLUMN `unit_project_id`,
  MODIFY COLUMN `discipline_code` varchar(20) NOT NULL COMMENT '专业：直接作为清单分类与汇总口径',
  ADD UNIQUE KEY `uq_boq_item_discipline_seq` (`project_id`, `discipline_code`, `seq_no`);

-- ③ 删除单位工程表（先解除它对 Disciplines 的外键）。
ALTER TABLE `Tender_Unit_Projects` DROP FOREIGN KEY `fk_unit_project_discipline`;
ALTER TABLE `Tender_Unit_Projects` DROP FOREIGN KEY `fk_unit_project_project`;
DROP TABLE `Tender_Unit_Projects`;