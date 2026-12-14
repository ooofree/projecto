# Project O 材料条目角色、送样义务与工序型组价 —— 建模开发文档

> 状态：**规则与部分代码已落地**；送样标记方式与登记侧强制策略两项待拍板（见 §7）。
> 日期：2026-12-13。
> 适用范围：`modules/material-management/`（材料目录、样品登记、覆盖率）、`modules/bom-costing/`（BOM 组价）。
> 原则：角色由 BOM 组成边**结构派生**，不做手选类型字段；最小化改造，不跨库，可回退。
> 后续决策说明（DR-4，2026-12-14）：本文当时记录的“辅材显式映射”已被用户确认的全局目录方案取代。当前唯一辅材身份为材料管理 `Auxiliary_Materials.aux_id`，BOM、项目成本价和实际费用直接引用；迁移 `202612140002` 已在测试库 `project_o_test` 和生产库 `project_o`（MySQL 8.0.46）验证并登记。

## 0. 结论摘要

| # | 主题 | 定稿口径 | 落地状态 |
|---|---|---|---|
| R1 | 条目角色判定 | 由组成边派生：有子件=定制项；是子件=子材料；两者皆无=工序型。**不新增手选类型字段** | 已落地（视图派生徽章 + 角色筛选） |
| R2 | 工序型定义 | 父材料不挂子材料，且自身不是任何父项的子件，即默认工序型（拆除、基层、垃圾外运、人工工序等） | 已落地（派生规则） |
| R3 | 送样基本要素 | **子材料**才是送样基本要素；成品父项、工序型不送样 | 候选/覆盖率过滤已落地；登记侧强制待定 |
| R4 | 面层与机电成品 | 面层材料（含灯具、面板开关等机电面层终端）需送样；机电非面层成品免送样 | 标记方式待拍板（§7-D1） |
| R5 | 工序型组价 | 工序型本期要能进入 BOM 组价，挂人工/机械/加工资源行，不依赖组成子件 | 组价候选放开已落地 |
| R6 | 表结构 | 本轮**无新增数据库迁移**；回退了上一版手选 `material_kind` 字段方案 | 已完成 |

## 1. 背景与问题

现场录入的清单条目分两类业务形态：

1. **实物材料/成品**：有明确物料、可送样，如饰面砖、石材、板材、灯具、洁具。
2. **人工/工序项**：拆除、基层处理、垃圾外运等，本质是人工与机械作业，**不需要也不应送样**，但本期需要计入成本组价。

早期模型把所有条目统一按「材料」管理，样品记录强绑定材料 + 供应商；工序型条目默认「需送样」，会在覆盖率里误报缺样。本轮需要把「条目角色」和「送样义务」从结构上厘清，同时让工序型条目能进入 BOM 组价。

## 2. 条目角色派生规则

### 2.1 四类条目

| 业务条目 | 结构特征 | 送样义务 | 组价方式 |
|---|---|---|---|
| 定制项（整合成品父项） | 有 ≥1 组成子件 | 免送样 | 按子件 + 辅助材料 + 资源行组价 |
| 工序型项（拆除/基层/外运/人工） | 无子件、且非子件 | 免送样 | 挂 `labor / processing / mechanical` 资源行组价 |
| 子材料（面层/饰面） | 是某父项的子件 | **需送样**（面层） | 作为父项组成件计入 |
| 子材料（机电非面层成品） | 是某父项的子件 | 免送样 | 作为父项组成件计入 |

### 2.2 派生判定（无字段、读组成边）

材料目录列表已返回两条计数，角色在视图侧派生：

- `child_count`：以本材料为父项的组成边数量。
- `parent_count`：以本材料为子件的组成边数量。

派生规则：

```
child_count > 0                → 定制项（成品父项）
parent_count > 0 且 child_count = 0 → 子材料
child_count = 0 且 parent_count = 0 → 工序型
```

> 单层约束（既有规则）：已有自己子件的材料不能再当子件；因此「既是父项又是子件」的组合在当前模型下不会出现。

### 2.3 数据来源

| 事实 | 位置 |
|---|---|
| 组成关系表 `Material_Compositions`：`parent_material_id`、`child_material_id`、`quantity` | `modules/material-management/database/migrations/` |
| 列表计数 `child_count` / `parent_count` 子查询 | `MaterialCatalogService::catalog()` / `materialData()` |
| 角色徽章与角色筛选下拉 | `modules/material-management/views/materials.php` |
| 角色筛选前端过滤（`data-kind`） | `public/assets/app.js`（`kindSelect` → `applyFilter()`） |

## 3. 送样义务口径

### 3.1 候选与覆盖率过滤（已落地）

送样候选与覆盖率统计仅纳入「挂在父项下的子材料」：

- 过滤条件：`sample_required = 'required'` **且** `EXISTS (组成边，本材料为子件)`。
- 成品父项、工序型因不满足「是子件」而自然排除。

| 环节 | 位置 |
|---|---|
| 样品登记候选材料 | `ProjectMaterialService::sampleChoices()` |
| 覆盖率统计行 | `ProjectMaterialService::sampleCoverage()` |
| 登记侧材料可送样校验 | `ProjectMaterialService::requireSampleableMaterial()`（当前仅校验 `exempt`，见 §7-D2） |

### 3.2 送样标记现状

- 现有开关 `Materials.sample_required`：`required / exempt`；`sample_requirement_explicit` 标记是否人工显式决定（显式后组成增删不再自动覆盖）。
- 既有机制：父项加入首条子件时自动翻为 `exempt`；人工改回后不再被覆盖。
- 子材料中「面层 vs 机电非面层成品」目前仍靠人工标 `exempt`，是否需要结构化标记见 §7-D1。

### 3.3 不纳入送样流程的条目

- 工序型（拆除、基层、外运等）：不产生样品记录，不进入样品登记候选与覆盖率缺口统计。
- 成品父项：样品以其子材料为单位登记；父项 readiness 由子件最新有效样品记录聚合（既有 `compositionReadiness()` 逻辑不变）。

## 4. 工序型组价落点

### 4.1 复用既有 BOM 组价表，不新建结构

工序型条目在 `bom-costing` 模块走既有组价链路：

| 表 | 用途 |
|---|---|
| `resource_catalog` | 人工/机械/加工要素目录，`catalog_type` ∈ `processing / mechanical / labor` |
| `bom_costings` | 一父材料一份组价头，`UNIQUE(project_id, parent_material_id)` |
| `bom_costing_resources` | 资源行，`resource_type` ∈ `auxiliary / processing / mechanical / labor / parent_self` |
| `cost_line_results` | 组价结果行 |
| `project_cost_prices` | 项目资源覆盖价；共享基准价由 `shared_cost_baselines` 每项一条当前记录、更新留审计；辅材直接引用全局 `Auxiliary_Materials.aux_id`（DR-4）；迁移已在测试库和生产库（MySQL 8.0.46）验证并登记 |

### 4.2 组价候选放开（已落地）

`CostingService::listAvailableMaterials()` 候选条件调整为：

- 尚未建立组价；
- **不是**任何父项的子件（排除纯子材料）；
- 成品父项（有子件）与工序型（无子件、非子件）均纳入。

放开后工序型可直接进入新建组价，挂 `labor / processing / mechanical` 资源行；`ensureCosting()` 本身不要求有组成子件，无需额外放行。

### 4.3 两条成本路径（未合并，需区分）

| 路径 | 用途 | 对象要求 | 现状 |
|---|---|---|---|
| BOM 组价（`bom-costing`） | 父项/工序型逐项组价，含人工、机械、加工、辅助 | 排除纯子件 | 本轮已放开工序型 |
| 材料测算（`estimates`） | 父项记数量、子件按系数拆需求量 | 必须有组成子件 | 未放开无子件拦截（见 §8） |

## 5. 本轮改动清单

### 5.1 已落地代码

| 文件 | 改动点 |
|---|---|
| `modules/material-management/src/ProjectMaterialService.php` | `sampleChoices()`、`sampleCoverage()` 增加「是子件」的 `EXISTS` 组成边过滤 |
| `modules/bom-costing/src/CostingService.php` | `listAvailableMaterials()` 由「必须有子件」改为「排除纯子件」，纳入工序型；注释同步更新 |
| `modules/material-management/views/materials.php` | 列表按 `child_count/parent_count` 派生角色徽章；工具栏筛选改为角色（工序型/定制项/子材料）；回退手选类型下拉与联动 |
| `public/assets/app.js` | 回退编辑弹窗「类型↔送样」联动；保留角色筛选绑定与过滤 |
| `modules/material-management/src/MaterialCatalogService.php` | 回退手选 `material_kind` 的解析、写入与列表返回；保留既有 `child_count/parent_count` |

### 5.2 已回退内容（上一版方案，方向被否定）

| 项 | 处置 |
|---|---|
| 迁移 `202612130002_material_kind.sql` | 已删除；本轮无新增迁移 |
| 服务层 `optionalMaterialKind()` 及 `material_kind` 读写 | 已移除 |
| 视图类型下拉、`data-edit-kind/data-edit-sample` 联动 | 已移除 |
| 测试建表 `material_kind` 列 | 已移除 |

### 5.3 未改动

- 成本计算口径、成本汇总独立页（`material-cost-summary`）。
- 招标清单进度/导入卡片、专业排序（装饰优先）。
- 报价、供应商材料、样品图片、归档/审批等既有链路。

## 6. 测试现状

| 测试 | 结果 | 说明 |
|---|---|---|
| `tests/layout_v21_smoke_test.php` | 通过 | 布局与路由未受影响 |
| `tests/material_management_test.php` | **覆盖率段失败** | 旧断言把孤立材料/父材料列入覆盖率，与 §3.1 新口径（仅子材料）冲突；需随 §7 决策后重写覆盖率段 |

回归命令（WSL 内）：

```bash
php tests/material_management_test.php
php tests/layout_v21_smoke_test.php
```

改动 PHP 文件后先做语法检查：

```bash
php -l <file>.php
```

## 7. 待拍板决策

### D1：子材料送样标记方式

| 选项 | 做法 | 影响 |
|---|---|---|
| A. 沿用现有开关 | 面层/机电面层终端人工标 `required`，机电非面层成品标 `exempt` | 不改表结构；依赖录入判断，存在漏标风险 |
| B. 新增结构化类型 | 材料增加「面层 / 成品」角色字段，由类型自动决定 `required`/`exempt` | 需迁移与表单联动；判定口径更硬，但增加录入项 |

> 已知范围：面层材料、灯具、面板开关等机电面层终端需送样；机电非面层成品免送样。

### D2：登记侧是否强制「仅子材料可登记样品」

| 选项 | 做法 | 影响 |
|---|---|---|
| A. 服务层强制 | 父项/工序型提交样品登记直接返回 422 | 规则闭合，防止误录；需同步更新测试 |
| B. 仅候选隐藏 | 下拉/覆盖率排除，登记侧保留现有 `exempt` 校验放行兜底 | 改动小；存在绕过 UI 误录的可能 |

## 8. 边界与风险

1. **测算路径未放开**：`estimates` 仍要求材料有组成子件；工序型若后续要进入测算（记人工量），需单独评估拦截口径，本轮未动。
2. **共享子件**：同一子件可被多个父项共用；角色派生只看是否存在组成边，不区分归属父项。
3. **覆盖率测试待重写**：在 §7 决策落地前，材料套件覆盖率断言保持失败状态；不要据此判断样品主流程异常。
4. **存量数据**：现有工序型条目 `sample_required` 默认 `required`，候选/覆盖率靠组成边排除；若 §7-D2 选强制方案，需评估存量条目是否批量翻 `exempt`。
5. **成本归集未合并**：工序型人工成本与招标清单成本归集的映射关系，本期未扩展，沿用既有 `actual_cost_records` 类型化挂载。

## 9. 相关索引

| 模块 | 关键方法 / 文件 |
|---|---|
| 材料目录 | `MaterialCatalogService::catalog()` / `materialData()` / `saveMaterial()` / `saveComposition()` |
| 样品与覆盖率 | `ProjectMaterialService::sampleChoices()` / `sampleCoverage()` / `saveSample()` / `requireSampleableMaterial()` / `compositionReadiness()` |
| BOM 组价 | `CostingService::listAvailableMaterials()` / `ensureCosting()` / `requireCosting()` / `saveResource()` |
| 招标清单成本 | `TenderBoqService::materialSummary()` / `materialCoverage()` |
| 表结构 | `bom-costing/database/migrations/202611200001_bom_costing_core.sql` |
| 前序设计 | `36_Project_O_材料_父子录入与编码族_设计补充.md`、`29_Project_O_材料测算_共享子件与材料需求量设计.md` |
