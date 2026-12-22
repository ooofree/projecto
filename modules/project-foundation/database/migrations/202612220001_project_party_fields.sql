-- 项目档案：参建单位与施工地址
-- 用于「项目设置」录入，并作为形象进度确认单等对外文件的固定抬头，
-- 避免把单位名写死在代码或全局配置里（多个项目不会串）。
ALTER TABLE `Projects`
  ADD COLUMN `client_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '建设单位' AFTER `status`,
  ADD COLUMN `supervisor_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '监理单位' AFTER `client_name`,
  ADD COLUMN `contractor_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '施工单位' AFTER `supervisor_name`,
  ADD COLUMN `designer_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '设计、多媒体单位' AFTER `contractor_name`,
  ADD COLUMN `site_address` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '施工地址' AFTER `designer_name`;
