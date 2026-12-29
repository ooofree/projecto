-- 个人报销台账（49 号设计与交付记录，2026-12-29 新增）。
-- 仅新增两张跨项目个人数据表，不改动项目、成本、材料、文档或用户等既有结构。
-- 报销是本人垫付台账，不写入 actual_cost_records，不参与任何项目成本/利润口径。
-- 防重复执行依赖 ProjectO_Migrations 台账（bin/install.php）。
-- 安装器按分号拆分语句执行，本文件不使用分号字符串或触发器。

CREATE TABLE IF NOT EXISTS `reimbursement_records` (
  `record_id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `project_id` int DEFAULT NULL,
  `expense_date` date NOT NULL,
  `category` enum('transport','meal','accommodation','materials','tools','communication','office','other') NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `currency_code` char(3) NOT NULL DEFAULT 'CNY',
  `purpose` varchar(200) NOT NULL,
  `merchant` varchar(120) DEFAULT NULL,
  `note` varchar(1000) DEFAULT NULL,
  `status` enum('pending','reimbursed') NOT NULL DEFAULT 'pending',
  `reimbursed_date` date DEFAULT NULL,
  `reimbursement_ref` varchar(100) DEFAULT NULL,
  `request_token` char(32) NOT NULL,
  `created_at` timestamp NOT NULL,
  `updated_at` timestamp NOT NULL,
  PRIMARY KEY (`record_id`),
  UNIQUE KEY `uq_reimbursement_request` (`user_id`, `request_token`),
  KEY `idx_reimbursement_user_date` (`user_id`, `expense_date`),
  KEY `idx_reimbursement_user_status` (`user_id`, `status`),
  KEY `idx_reimbursement_project` (`project_id`),
  CONSTRAINT `fk_reimbursement_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_reimbursement_project` FOREIGN KEY (`project_id`) REFERENCES `Projects` (`project_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_reimbursement_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_reimbursement_status` CHECK ((`status` = 'reimbursed' AND `reimbursed_date` IS NOT NULL) OR (`status` = 'pending' AND `reimbursed_date` IS NULL AND `reimbursement_ref` IS NULL)),
  CONSTRAINT `chk_reimbursement_dates` CHECK (`reimbursed_date` IS NULL OR `reimbursed_date` >= `expense_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reimbursement_receipts` (
  `receipt_id` int NOT NULL AUTO_INCREMENT,
  `record_id` int NOT NULL,
  `object_key` varchar(255) NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `content_type` varchar(50) NOT NULL,
  `file_size` int NOT NULL,
  `uploaded_by` int NOT NULL,
  `created_at` timestamp NOT NULL,
  PRIMARY KEY (`receipt_id`),
  UNIQUE KEY `uq_reimbursement_receipt_object` (`object_key`),
  KEY `idx_reimbursement_receipt_record` (`record_id`),
  CONSTRAINT `fk_reimbursement_receipt_record` FOREIGN KEY (`record_id`) REFERENCES `reimbursement_records` (`record_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_reimbursement_receipt_user` FOREIGN KEY (`uploaded_by`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
