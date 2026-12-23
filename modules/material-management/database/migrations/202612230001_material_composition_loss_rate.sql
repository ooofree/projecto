-- 组成边新增损耗率（2026-12-23 业务确认）。
-- 语义：quantity 改为「净含量」——每 1 父项单位所需子材料的净数量（单位换算已含在内），
-- 不含损耗；有效用量系数 = quantity × (1 + loss_rate)。
-- 存量数据一律视为净含量、损耗率 0，因此迁移前后算量结果完全一致，损耗由人逐个补录
-- （不猜：宁可标「未设损耗」，也不把换算系数当损耗）。
-- 损耗只能是加量，所以 loss_rate >= 0；上限 9.9999（999.99%）足够覆盖任何破损率。
-- 防重跑依赖 ProjectO_Migrations 台账（bin/install.php）。

ALTER TABLE `Material_Compositions`
  ADD COLUMN `loss_rate` decimal(7,4) NOT NULL DEFAULT 0.0000
    COMMENT '损耗率（0.0300 = 3%）：有效系数 = quantity × (1 + loss_rate)' AFTER `quantity`;

ALTER TABLE `Material_Compositions`
  ADD CONSTRAINT `chk_composition_loss_rate_nonneg` CHECK (`loss_rate` >= 0);
