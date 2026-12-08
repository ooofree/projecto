-- 专业字典 + 甲方招标清单（BOQ）录入结构。
-- 定位：甲方清单是只读收入基线，只用于与 BOM 组价、实际成本对比；不参与成本计算。
-- 不跨库引用旧系统 x.Disciplines；本表 code 与旧系统保持一致，便于后续按 code 对齐。
-- 防重跑依赖 ProjectO_Migrations 台账（bin/install.php）。

-- ① Disciplines：全局专业字典（项目无关）。discipline_code 沿用旧系统小写简写，
--    补充 elv（弱电）；旧系统 6 条无弱电，而本项目弱电占限价 19%。
CREATE TABLE IF NOT EXISTS `Disciplines` (
  `discipline_code` varchar(20) NOT NULL,
  `discipline_name` varchar(50) NOT NULL,
  `display_order` int NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`discipline_code`),
  UNIQUE KEY `uq_discipline_name` (`discipline_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `Disciplines` (`discipline_code`, `discipline_name`, `display_order`) VALUES
  ('archi', '建筑', 1),
  ('struc', '结构', 2),
  ('elec', '电气', 3),
  ('elv', '弱电', 4),
  ('hvac', '暖通', 5),
  ('plumb', '给排水', 6),
  ('decor', '装饰', 7);

-- ② Tender_Unit_Projects：单位工程。甲方限价、措施费、税金均按单位工程计算，
--    所以对比口径必须落在这层，不能只到专业。discipline_code 为核算主专业。
CREATE TABLE IF NOT EXISTS `Tender_Unit_Projects` (
  `unit_project_id` int NOT NULL AUTO_INCREMENT,
  `project_id` int NOT NULL,
  `single_project_name` varchar(100) NOT NULL,
  `unit_project_name` varchar(150) NOT NULL,
  `discipline_code` varchar(20) NOT NULL,
  `sort_order` int NOT NULL DEFAULT 0,
  `fee_total` decimal(18,2) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`unit_project_id`),
  UNIQUE KEY `uq_unit_project_project_id` (`project_id`, `unit_project_id`),
  UNIQUE KEY `uq_unit_project_name` (`project_id`, `unit_project_name`),
  KEY `idx_unit_project_discipline` (`project_id`, `discipline_code`),
  CONSTRAINT `fk_unit_project_project` FOREIGN KEY (`project_id`)
    REFERENCES `Projects` (`project_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_unit_project_discipline` FOREIGN KEY (`discipline_code`)
    REFERENCES `Disciplines` (`discipline_code`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ③ Tender_Boq_Items：清单项（父项）。只存甲方口径：序号/编码/名称/工作内容描述/
--    单位/数量/综合单价/备注。合价不落库，由数量×单价现算，避免改量后总价失配。
--    定额子行折叠进 work_desc，不建子表：金额权威只在父项（实测 455 条合计与费用表一致）。
CREATE TABLE IF NOT EXISTS `Tender_Boq_Items` (
  `boq_item_id` int NOT NULL AUTO_INCREMENT,
  `project_id` int NOT NULL,
  `unit_project_id` int NOT NULL,
  `discipline_code` varchar(20) DEFAULT NULL COMMENT '为空即继承单位工程主专业，仅跨专业分部显式覆盖',
  `group_path` varchar(255) DEFAULT NULL COMMENT '分部/楼层/空间分组路径，导入时按标题行继承',
  `seq_no` int NOT NULL COMMENT '甲方清单序号，仅在单位工程内唯一',
  `item_code` varchar(64) NOT NULL COMMENT '甲方原始编码，含 Z 前缀与 B 类补充项',
  `code_norm` varchar(64) NOT NULL COMMENT '去空格大写后的归一化编码，用于匹配与去重',
  `item_name` varchar(255) NOT NULL,
  `work_desc` text COMMENT '工作内容描述：定额子行折叠文本，每行 定额编号|名称|数量|单价',
  `unit` varchar(50) NOT NULL,
  `quantity` decimal(18,4) NOT NULL,
  `unit_price` decimal(18,4) NOT NULL,
  `remark` varchar(500) DEFAULT NULL,
  `source_row` int DEFAULT NULL COMMENT '原文件行号，用于回溯',
  `import_batch` varchar(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`boq_item_id`),
  UNIQUE KEY `uq_boq_item_project_id` (`project_id`, `boq_item_id`),
  UNIQUE KEY `uq_boq_item_code` (`project_id`, `item_code`),
  KEY `idx_boq_item_unit_project_seq` (`project_id`, `unit_project_id`, `seq_no`),
  KEY `idx_boq_item_code_norm` (`project_id`, `code_norm`),
  CONSTRAINT `fk_boq_item_project` FOREIGN KEY (`project_id`)
    REFERENCES `Projects` (`project_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_boq_item_unit_project` FOREIGN KEY (`project_id`, `unit_project_id`)
    REFERENCES `Tender_Unit_Projects` (`project_id`, `unit_project_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_boq_item_discipline` FOREIGN KEY (`discipline_code`)
    REFERENCES `Disciplines` (`discipline_code`) ON DELETE RESTRICT,
  CONSTRAINT `chk_boq_item_quantity` CHECK (`quantity` >= 0),
  CONSTRAINT `chk_boq_item_price` CHECK (`unit_price` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ④ Tender_Boq_Mapping：清单项 ↔ 项目材料。对比的唯一通道。
--    content_coefficient = 每 1 单位清单量所需材料量（含损耗）。
CREATE TABLE IF NOT EXISTS `Tender_Boq_Mapping` (
  `mapping_id` int NOT NULL AUTO_INCREMENT,
  `project_id` int NOT NULL,
  `boq_item_id` int NOT NULL,
  `material_id` int NOT NULL,
  `content_coefficient` decimal(18,6) NOT NULL,
  `remark` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`mapping_id`),
  UNIQUE KEY `uq_boq_mapping_pair` (`boq_item_id`, `material_id`),
  KEY `idx_boq_mapping_material` (`project_id`, `material_id`),
  CONSTRAINT `fk_boq_mapping_project` FOREIGN KEY (`project_id`)
    REFERENCES `Projects` (`project_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_boq_mapping_item` FOREIGN KEY (`project_id`, `boq_item_id`)
    REFERENCES `Tender_Boq_Items` (`project_id`, `boq_item_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_boq_mapping_material` FOREIGN KEY (`project_id`, `material_id`)
    REFERENCES `Materials` (`project_id`, `material_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_boq_mapping_coefficient` CHECK (`content_coefficient` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;