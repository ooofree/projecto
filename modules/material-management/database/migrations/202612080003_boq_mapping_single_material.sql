-- 按业务确认：一个清单项只对应一个「主要面层材料」。
--
-- 原设计允许一个清单项挂多个材料（uq 为 boq_item_id + material_id），
-- 但这样做会让清单与材料表变成两张互不相干的表：定额子行（做法）被当成
-- 与清单并列的第二种“材料”，既无法回溯，也无法和组价对齐。
--
-- 实际业务口径是：清单项 = 一项施工内容 = 一个面层/成品材料；
-- 该材料下的「做法」（龙骨、基层、辅材、人工、机械...）属于该材料的 BOM，
-- 由 bom-costing 的 bom_costing_resources 承载，不在本表展开。
--
-- 因此把唯一键收敛为「一个清单项一份映射」，映射行只记录
-- 清单项 → 材料 + 含量系数（1 清单单位需要多少材料），
-- 对比口径 = 清单综合单价 vs 该材料的组价参考单价 × 系数。

ALTER TABLE `Tender_Boq_Mapping`
  DROP INDEX `uq_boq_mapping_pair`,
  ADD UNIQUE KEY `uq_boq_mapping_item` (`project_id`, `boq_item_id`),
  MODIFY COLUMN `content_coefficient` decimal(18,6) NOT NULL
    COMMENT '含量系数：每 1 清单单位所需的材料数量（含损耗）',
  MODIFY COLUMN `remark` varchar(500) DEFAULT NULL
    COMMENT '映射备注，例如“面层选型待定”“含铝方通吊顶”';
