-- 按业务确认：清单项直接持有父材料，不设映射表；同时把 group_path 的
-- 楼层段接引到空间字典（Buildings / Building_Floors / Rooms）。
--
-- 口径：
-- 1. 一个清单项 = 一项施工内容 = 一个父材料（Materials）；该材料下的做法与损耗
--    由该材料的 BOM（bom_costing_resources）承载，清单项不做任何数量换算。
-- 2. 父材料单位必须等于清单单位，由服务层校验；清单项自己的 unit 是甲方原值，
--    只读展示，不作为换算依据。
-- 3. group_path 仍是甲方原文（如「二层 / 拆除工程」），仅供回溯；结构化位置
--    另存 building_id / floor_id / room_id。楼层段可自动匹配，房间由人工指定。
-- 4. 拆除、垃圾外运这类也要建父材料（工序型），所以不设“无需材料”标记。

-- ① 删除映射表：清单项与材料的关系改由清单项自己的字段承载。
ALTER TABLE `Tender_Boq_Mapping` DROP FOREIGN KEY `fk_boq_mapping_material`;
ALTER TABLE `Tender_Boq_Mapping` DROP FOREIGN KEY `fk_boq_mapping_item`;
ALTER TABLE `Tender_Boq_Mapping` DROP FOREIGN KEY `fk_boq_mapping_project`;
DROP TABLE `Tender_Boq_Mapping`;

-- ② 清单项挂父材料 + 结构化位置。
ALTER TABLE `Tender_Boq_Items`
  ADD COLUMN `material_id` int DEFAULT NULL COMMENT '父材料（面层/成品/工序型父项）；做法与损耗在其 BOM 中',
  ADD COLUMN `building_id` int DEFAULT NULL COMMENT '栋',
  ADD COLUMN `floor_id` int DEFAULT NULL COMMENT '楼层',
  ADD COLUMN `room_id` int DEFAULT NULL COMMENT '房间（可空；甲方清单常一楼多项）',
  ADD KEY `idx_boq_item_material` (`project_id`, `material_id`),
  ADD KEY `idx_boq_item_floor` (`floor_id`),
  ADD CONSTRAINT `fk_boq_item_material` FOREIGN KEY (`project_id`, `material_id`)
    REFERENCES `Materials` (`project_id`, `material_id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_boq_item_building` FOREIGN KEY (`building_id`)
    REFERENCES `Buildings` (`building_id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_boq_item_floor` FOREIGN KEY (`floor_id`)
    REFERENCES `Building_Floors` (`floor_id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_boq_item_room` FOREIGN KEY (`room_id`)
    REFERENCES `Rooms` (`room_id`) ON DELETE RESTRICT;

-- ③ 回填楼层：group_path 的第一段与楼层名称相同才认，认不出就留空，不猜。
UPDATE `Tender_Boq_Items` i
  JOIN `Buildings` b ON b.`project_id` = i.`project_id`
  JOIN `Building_Floors` f ON f.`building_id` = b.`building_id`
   SET i.`building_id` = b.`building_id`,
       i.`floor_id` = f.`floor_id`
 WHERE i.`group_path` IS NOT NULL
   AND TRIM(SUBSTRING_INDEX(i.`group_path`, '/', 1)) = f.`floor_name`;
