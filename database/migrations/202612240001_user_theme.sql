-- 页面主题由平台统一设置改为用户个人设置：每位用户自行选择浅色/深色。
-- 为空表示跟随平台默认主题（System_Settings.theme）；登录页等未登录页面始终使用平台默认主题。
ALTER TABLE `Users` ADD COLUMN `theme` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `timezone`;
