-- 专业排序：按业务确认，装饰（decor）排在最前，其余专业顺延。
-- display_order 是下拉、分组清单与汇总排序的唯一来源；按 code 定位更新，缺失专业跳过不报错。
UPDATE `Disciplines` SET `display_order` = 1 WHERE `discipline_code` = 'decor';
UPDATE `Disciplines` SET `display_order` = 2 WHERE `discipline_code` = 'archi';
UPDATE `Disciplines` SET `display_order` = 3 WHERE `discipline_code` = 'struc';
UPDATE `Disciplines` SET `display_order` = 4 WHERE `discipline_code` = 'elec';
UPDATE `Disciplines` SET `display_order` = 5 WHERE `discipline_code` = 'elv';
UPDATE `Disciplines` SET `display_order` = 6 WHERE `discipline_code` = 'hvac';
UPDATE `Disciplines` SET `display_order` = 7 WHERE `discipline_code` = 'plumb';
