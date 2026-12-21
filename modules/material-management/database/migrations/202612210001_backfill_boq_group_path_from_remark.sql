-- 火山引擎展厅清单：旧导入流程把「分部 / 系统」分组写进了备注列，group_path 全空。
-- 按业务确认把分组回填到 group_path，备注只保留真实备注文字。
-- 拆分口径：备注按「｜」分段，第一段是分组路径，其余部分保留为备注。
-- 只处理项目「火山引擎展厅」，其他项目已有 group_path 的不动。

UPDATE `Tender_Boq_Items`
   SET `group_path` = TRIM(SUBSTRING_INDEX(`remark`, '｜', 1))
 WHERE `project_id` IN (SELECT `project_id` FROM `Projects` WHERE `project_name` = '火山引擎展厅')
   AND (`group_path` IS NULL OR `group_path` = '')
   AND `remark` IS NOT NULL
   AND TRIM(`remark`) <> '';

UPDATE `Tender_Boq_Items`
   SET `remark` = NULLIF(TRIM(SUBSTRING_INDEX(`remark`, '｜', -1)), '')
 WHERE `project_id` IN (SELECT `project_id` FROM `Projects` WHERE `project_name` = '火山引擎展厅')
   AND `remark` LIKE '%｜%';

-- 备注与分组完全同值的，说明备注只是分组副本，清空避免同一信息两处显示；
-- 备注里另有真实说明的（如「原表单价缺失，按合价÷数量反算」）保留。
UPDATE `Tender_Boq_Items`
   SET `remark` = NULL
 WHERE `project_id` IN (SELECT `project_id` FROM `Projects` WHERE `project_name` = '火山引擎展厅')
   AND `group_path` IS NOT NULL
   AND `remark` = `group_path`;
