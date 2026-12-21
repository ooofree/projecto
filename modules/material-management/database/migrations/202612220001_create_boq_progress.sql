-- 45 清单完成进度驱动器：清单完成度独立成表，与工程消项彻底分离。
-- 一清单项一行，进度事实只存当前值，历史通过导出 xlsx / json 承担。
-- 生成路径四处：清单导入、手工新增、本迁移回填、页面打开自愈。全部依赖唯一键幂等。
-- 契约：本表不参与工程消项的任何计算，工程消项也不得读取本表改写自身进度。

CREATE TABLE IF NOT EXISTS `Tender_Boq_Progress` (
  `progress_id`        int NOT NULL AUTO_INCREMENT,
  `project_id`         int NOT NULL,
  `boq_item_id`        int NOT NULL,
  `percent`            decimal(5,2) NOT NULL DEFAULT '0.00' COMMENT '清单完成度 0-100',
  `planned_start_date` date DEFAULT NULL COMMENT '清单级计划开始',
  `planned_end_date`   date DEFAULT NULL COMMENT '清单级计划完成',
  `note`               varchar(255) DEFAULT NULL COMMENT '进度备注',
  `updated_by`         int DEFAULT NULL,
  `created_at`         timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`progress_id`),
  UNIQUE KEY `uk_boq_progress_item` (`boq_item_id`),
  KEY `idx_boq_progress_project` (`project_id`),
  CONSTRAINT `fk_boq_progress_item` FOREIGN KEY (`boq_item_id`)
    REFERENCES `Tender_Boq_Items` (`boq_item_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_boq_progress_project` FOREIGN KEY (`project_id`)
    REFERENCES `Projects` (`project_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_boq_progress_user` FOREIGN KEY (`updated_by`)
    REFERENCES `Users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 存量回填：已有清单项各补一条 0% 的行，不写任何推测值。
INSERT IGNORE INTO `Tender_Boq_Progress` (`project_id`, `boq_item_id`)
SELECT `project_id`, `boq_item_id` FROM `Tender_Boq_Items`;
