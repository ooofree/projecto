-- 供应商主营业务：档案页展示与检索用，纯描述字段，可空，不参与任何成本/组价计算。
-- 与既有 varchar 描述字段保持一致的长度上限（255）。
ALTER TABLE `Suppliers`
  ADD COLUMN `main_business` varchar(255) DEFAULT NULL AFTER `supplier_name`;