# Project O UI/UX V2.2-R2 · V22-R0 现状审查与 V22-R2 实施影响分析

- 依据：`Project_O_UI_UX_V2.2-R2_定点升级与Agent实施指南.md`、`Project_O_UI_V2.2-R2_项目首页_BOM首页_材料详情抽屉原型.html`
- 状态：只读盘点完成，**未修改任何源码**；等待确认后进入 R3–R5
- 范围：项目首页内容区重构 / 新增 BOM 首页 / 材料名称详情抽屉（其余全部冻结）

---

## 1. 仓库与运行基线

| 项 | 实测值 |
|---|---|
| 代码位置 | WSL `Ubuntu-24.04` → `/var/www/html/o`（Windows 侧 `\\wsl.localhost\Ubuntu-24.04\var\www\html\o`） |
| 分支 / HEAD | `main` / `1b80818 完成劳务批量录入` |
| 运行方式 | Apache（`systemctl is-active apache2` = active），入口 `http://localhost/o/public/` 实测返回 **302**（跳登录） |
| PHP | 8.3.26 CLI（可用 `php -l`、`php tests/*.php`） |
| 前端资产 | 全站 `public/assets/app.css`（169KB）+ `app.js`（128KB）；插件资产按 `plugin.json>assets` 通过 `?page=module-asset` 按页加载（`views/layout.php` 的 `$pageStyles/$pageScripts`） |
| 测试 | `php tests/<name>_test.php` 逐脚本执行；`composer test` 为汇总列表（含 `projects_page_smoke_test.php`、`projects_progress_smoke_test.php`、`material_management_test.php`、`bom_costing_web_smoke_test.php` 等） |

**未提交改动（与本轮无关，必须原样保留、不提交、不修改）：**

- `modules/material-management/plugin.json`
- `modules/material-management/src/MaterialManagementPlugin.php`
- `modules/material-management/views/auxiliaries.php`
- `modules/material-management/public/auxiliaries.js`（新增，未跟踪）

> 这意味着材料模块当前工作区已被“辅材”改造占用。R5 只能做最小增量（名称点击 + 抽屉 + 一条只读详情路由），不得触碰上述 4 个文件的辅材逻辑；冲突时先停下报告。

---

## 2. 现状盘点

### 2.1 项目首页（`page=projects`）

- 视图：`modules/project-foundation/views/projects.php`（20KB）
- 控制器：`ProjectFoundationPlugin::index()` → 传入 `projects / currentProject / archivedView / canCreate / canDeleteProjects / canView*`
- 页面结构现状：`page-heading`（标题＋归档入口＋新建项目）→ `dialog#create-project-dialog` → `section.stats.portfolio-stats`（项目总数＋4 个状态计数）→ `section.portfolio-section`（状态 tab 筛选、搜索、`article.project-card` 卡片网格、归档链接）→ `p.footer-note`
- 卡片内含：首字母标记、状态 pill、项目名、起止日期、**消项进度条**（`project_progress_card_meta()`，工程量加权口径，含“计划应完成位置”竖线与预警色）、当前项目标记、删除/归档
- 进度数据链：`views/layout.php` 无需改；`Application::render()` 在 `projectOverview === true` 时调用 `PluginRegistry::projectProgress()` 聚合 `CloseoutManagementPlugin::projectProgress()`（读 `project_closeout_plans / items / locations`，排除 `cancelled`，口径：已验收工程量 ÷ 有效基线工程量）
- 计划口径：**系统没有计划节点/里程碑表**。现有“应完成点”由 `Projects.start_date/end_date` 线性推算，属“按工期推算”，不是计划节点
- 项目字段：`Projects` 仅 `project_id / project_name / start_date / end_date / status`，**无项目编号字段**
- 首页现状缺口（对照指南 3.2）：没有项目级驾驶舱；没有跨模块关键指标；没有待处理事项；没有 BOM/成本状态；项目卡片承担了“列表 + 进度”两件事

### 2.2 材料管理（`page=materials`）

- 视图：`modules/material-management/views/materials.php`（45KB）
- 页面主体：`details` 快速录入区（`#material-entry-form[data-material-add]`，连续录入、编码建议、分类跟随、单位沿用、回车提交）→ `#material-workspace`（左侧 `aside.material-rail` 分类导航 + `section.panel` 清单）→ 工具栏（搜索 `#material-search`、分类 `#material-category`、角色 `#material-kind`、导出表单）→ `table#materials-table` → 分类管理 details → 移动端快捷条
- 材料名称单元格：`td.material-cell-main > span.material-primary`（**纯文本，无链接、无点击事件；行也没有整体点击行为**）
- 已有交互：编辑弹窗 `dialog#material-edit-{id}`（含组成子件表）、`data-focus-composition`、删除表单；筛选与检索全部在前端按 `data-search/data-category/data-kind/data-nature` 过滤
- 详情能力：**当前没有材料详情页，也没有详情读取接口**。详情字段只存在于服务端渲染的编辑弹窗里，且是“编辑态”
- 可复用服务：`MaterialCatalogService::materialData($projectId)`、`compositionsForParent()`、`quotationData()`、`supplierData/supplierMaterialData`，`ProjectMaterialService`（样品）、`TenderBoqService::itemDetail()`、`CostingService::listCostings()`

### 2.3 BOM 与成本模块（`page=costings` 等）

- 路由（`modules/bom-costing/plugin.json`）：`costings / costing-detail / cost-catalog / cost-prices / cost-baselines / actual-costs` + 22 条 POST
- 侧栏（`BomCostingPlugin::sidebarItems()`，group=`bom`）：BOM 组价(order 10) / 成本价(40) / 资源目录(60) / 共享基准价(70)；`actuals` 组另有“实际费用”
- 权限：`view_costings / edit_costings / view_cost_catalog / edit_cost_catalog / manage_cost_baselines / view_actual_costs / edit_actual_costs`；全部页面另需 `view_projects`
- 组价状态：`bom_costings.status ∈ {draft, confirmed}`、`calc_status` 由结果行派生（缺项＝存在 missing 行或无结果行）；`CostingService::listCostings()` 已返回 `reference_total / reference_currency / currency_count / missing_count`
- 成本层级现状：
  - 招标收入：`TenderBoqService::materialCoverage()`（条数＋金额）、`materialSummary()` 的 `Σ(数量×综合单价)`
  - 目标成本：`materialSummary()` 按父材料 `Σ(quantity×unit_price)` 现算，**成本价口径，不含管理费/利润/税**
  - 施工实耗：`ActualCostService::statistics()`（`actual_cost_records` 净额 + `actual_cost_allocations` 分摊）
  - 财务实付：**无任何数据源，必须显示“未接入”，不得显示 0**

---

## 3. 可用数据源与口径（首页 / BOM 首页共用）

| 指标 | 来源（已验证） | 口径要点 | 可算 |
|---|---|---|---|
| 工程验收进度 | `CloseoutService::projectProgress()` → `projectProgress` | 已验收工程量 ÷ 有效基线工程量（排除 cancelled）；申报量单独作浅色段 | ✅ |
| 工期应完成点 | `Projects.start_date/end_date` 线性推算（现有卡片逻辑） | 标注“按工期推算，非计划节点” | ✅（无计划表） |
| 消项待验收 | `CloseoutService::statistics()` → `counts.pending_accept` | 条数口径 | ✅ |
| 消项超期 | 同上 → `overdue`（`planned_end_date < today` 且未关闭） | 条数 | ✅ |
| 材料主档 | `Materials` where project_id | 条数（是否含未分类/工序项需在页面注明“全部材料条目”） | ✅ |
| 样品待处理 | `Material_Samples`（`document_status / sent_status / owner_approval_status`，`archived_at IS NULL`） | 现有样品状态枚举，需在实现时确认“待处理”具体状态集合 | ✅（口径待你确认） |
| 招标清单关联完整性 | `TenderBoqService::materialCoverage()` | `linked_items / all_items` + 金额覆盖；**已关联 ≠ 已组价** | ✅ |
| BOM 组价进度 | `CostingService::listCostings()` 按 status 计数；清单已关联材料去重数作分母参考 | 已确认=`confirmed`，草稿=`draft`；缺项看 `missing_count` | ✅ |
| 问题 / RFI 待处理 | `DocumentService::ISSUE_STATUSES = open,in_review,resolved,closed`；`RFI_STATUSES = draft,submitted,under_review,responded,closed`；`DocumentManagementPlugin` 已有 issueCounts / 待办 / 超期聚合（当前为私有实现） | 待处理=非 closed；超期按 due date | ✅（需暴露只读摘要） |
| 招标收入 | `TenderBoqService::materialSummary()['totals']` | 清单金额合计，按币种 | ✅ |
| 目标成本 | 同上（成本价口径） | 不含管理费/利润/税，页面必须写明 | ✅ |
| 施工实耗 | `ActualCostService::statistics()` | 手工台账净额，可能仅部分记录 → 标注“部分记录” | ✅ |
| 财务实付 | 无 | 显示“未接入” | ❌ |
| 最近动态 | 无统一活动表（仅有 audit 日志性质记录） | **本区不展示**（指南 3.2F：无真实数据源则不伪造） | ❌ |

---

## 4. 实施影响分析（逐文件）

### 4.1 项目首页

| 文件 | 动作 | 内容与边界 |
|---|---|---|
| `modules/project-foundation/views/projects.php` | 重构内容区 | 上半部分改为“当前项目驾驶舱”（上下文头部／进度与计划对比／关键指标／待处理事项），下半部分保留现有 `portfolio-section`（项目卡片、tab 筛选、搜索、新建、归档）不改行为；`project_progress_card_meta()` 保持原样复用 |
| `modules/project-foundation/src/ProjectFoundationPlugin.php` | 增加视图数据 | `index()` 增加 `homeCockpit` 只读数组（当前项目、进度、指标、待办），权限标志沿用现有 `canView*`；不新增权限键 |
| `modules/project-foundation/src/ProjectHomeService.php` | 新增（只读） | 组装驾驶舱数据：项目上下文 + 消项进度（既有 provider）+ 各模块只读摘要（见 4.2）；无写入、无事务、无新表 |
| `public/assets/app.css` | 追加样式块 | 只新增 `.home-*` 段落，**不修改任何既有选择器**（含 `.portfolio-stats/.project-card/.project-progress`） |

### 4.2 跨模块只读摘要（关键决策）

首页需要 4 个模块的数字。可选两种做法：

- **A（推荐）**：仿照既有 `ProjectO\Plugin\ProjectProgressProvider` 模式，新增一个只读契约（如 `ProjectHomeSummaryProvider`，`src/Plugin/` 下 1 个接口 + `PluginRegistry` 增加一次收集与懒查询），由 4 个插件各自实现并各自做权限门控：
  - `closeout-management`：待验收、超期（`statistics()`）
  - `material-management`：材料条目数、样品待处理、清单关联（`MaterialCatalogService` / `TenderBoqService`）
  - `document-management`：问题/RFI 待处理与超期（`DocumentService` 状态枚举）
  - `bom-costing`：组价状态计数、招标收入/目标成本/实耗/未接入
  - 影响：`src/Plugin/` 新增 1 个接口、`PluginRegistry` 增加约 20 行收集逻辑、4 个插件各加 1 个方法（**仅新增，不改既有方法**）
- **B（最保守）**：首页只显示项目基础信息 + 消项进度（现有 provider），其余指标位显示“未接入”
  - 影响：只改 `projects.php`，但首页价值明显降低，多数指标位是空的

### 4.3 新增 BOM 首页

| 文件 | 动作 | 内容与边界 |
|---|---|---|
| `modules/bom-costing/views/bom-home.php` | 新增 | 页面头部（项目上下文＋快捷入口＋统计范围/更新时间）、四项成本指标（招标收入/目标成本/施工实耗/财务实付-未接入）、组价进度、清单关联、材料成本汇总摘要、数据完整性、待处理事项、业务入口区 |
| `modules/bom-costing/src/BomCostingPlugin.php` | 增加 handler + 侧栏项 | `bomHome()` 组装数据；`sidebarItems()` 增加 `['group'=>'bom','page'=>'bom-home','label'=>'BOM 首页','icon'=>'▦','order'=>5]`；权限复用 `view_costings` + `view_projects`（不新增权限键、不改既有条目顺序以外的内容） |
| `modules/bom-costing/plugin.json` | 增加 1 条路由 | `"GET bom-home": "bomHome"`；不改既有路由 |
| `modules/bom-costing/src/BomHomeService.php` | 新增（只读） | 复用 `CostingService::listCostings()`、`TenderBoqService::materialCoverage()/materialSummary()`、`ActualCostService::statistics()`；**只读聚合，不新增表、不改计算** |

### 4.4 材料详情抽屉

| 文件 | 动作 | 内容与边界 |
|---|---|---|
| `modules/material-management/views/materials.php` | 最小增量 | `span.material-primary` → `<button type="button" class="material-primary material-detail-trigger" data-material-detail="{id}">`；页面尾部追加抽屉容器（空壳）；其余 DOM/表单/列/工具栏**一行不动** |
| `modules/material-management/public/material-drawer.js` | 新增 | 点击 `[data-material-detail]` → `fetch('?page=material-detail&id=…')` → 填充抽屉；Esc/遮罩/关闭按钮；焦点回到原按钮；**不触碰筛选、滚动、分页、录入状态**（抽屉为 `position:fixed` 覆盖层，不改变文档流） |
| `modules/material-management/plugin.json` | 增加 1 条路由 + 1 个 asset | `"GET material-detail": "material.detail"`、`assets` 增加 `material-drawer.js` |
| `modules/material-management/src/MaterialManagementPlugin.php` | 增加 1 个 handler | `materialDetail()`：`view_materials` + `view_projects` + 当前项目 + `material_id ∈ 当前项目` 校验；返回 JSON 视图（新 `views/_material-detail.php` 或内联数组） |
| `modules/material-management/src/MaterialDetailService.php` | 新增（只读） | 组装：基础信息／角色（`MaterialItemRole` 派生）／组成父项与子件及系数／样品记录与状态／供应商材料与报价／测算数量／招标清单引用／BOM 组价引用；**全部只读，缺数据返回 null 并明确“暂无记录/未接入”** |
| `modules/material-management/views/_material-detail.php` | 新增 | 抽屉内容模板（分组字段 + “暂无记录/无权限/未接入”降级文案） |
| `public/assets/app.css` | 追加样式块 | `.material-drawer*` 段落，含 `@media (max-width:720px)` 近全屏；不改既有 `.material-*` 规则 |

---

## 5. 不可触碰清单（本轮冻结）

- 任何数据库结构、迁移文件、`database/` 目录
- 既有 GET/POST 路由签名、`action` 字段名、CSRF、表单字段 `name`、HTTP method、导出字段
- 既有权限键定义与权限判定逻辑
- 材料页面：分类栏、工具栏、筛选、表格列顺序、录入表单、连续录入、编辑弹窗、按钮位置
- 现有 BOM 组价 / 成本价 / 资源目录 / 共享基准价 / 材料测算 / 子材料汇总 / 材料成本汇总 / 实际费用页面
- 招标清单、供应链、工程协同、施工管理、基础设置页面
- 全站 `layout.php` 顶栏/侧栏结构、`src/Application.php` 渲染流程（除 4.2 方案 A 中 `PluginRegistry` 的只读收集）
- 4 个未提交的辅材改造文件

---

## 6. 风险与待确认决策

1. **D1 首页定位**：推荐“当前项目驾驶舱（有 currentProject 时）+ 下方保留项目卡片列表（含归档/新建/筛选）”。若当前无项目上下文，只显示项目列表 + 选择提示。
2. **D2 计划进度口径**：系统无计划节点表。推荐沿用“按 `start_date/end_date` 线性推算 + 偏差 ±pp”，并在页面固定标注“按工期推算，非计划节点”。另一选项是仅显示“尚未配置计划”。
3. **D3 跨模块指标**：A 方案（新增只读 provider 契约）会触碰 4 个插件类各 1 个方法 + core 1 个接口 + `PluginRegistry` 约 20 行；B 方案不碰 core，但首页大半指标为“未接入”。**建议 A**，需你批准。
4. **D4 材料详情读取**：需新增 1 条 GET 只读路由 `material-detail`（JSON）。替代方案（把全部详情预渲染进页面）会让材料页 HTML 膨胀且暴露无关数据，不推荐。需你批准新增路由。
5. **D5 BOM 首页权限与位置**：复用 `view_costings`（无权限者不显示入口），菜单 order 5 置于“BOM 组价”之前；现有条目名称/路由/顺序不变。
6. **D6 财务实付**：显示“未接入（当前无支付数据源）”，不建表、不以 0 代替。
7. **D7 抽屉内容范围**：建议固定 6 组（基础信息/角色、组成关系、样品、供应链、测算与清单引用、BOM 引用），每组缺失时降级文案；不新增字段、不做编辑。
8. **D8 样品“待处理”口径**：需指定状态集合（如 `document_status='pending_submission'` 或 `owner_approval_status='pending'`）。默认按“未归档且 `owner_approval_status='pending'` 或 `sent_status='not_sent'`”统计，实现时在页面标注口径。

---

## 7. 实施顺序、验证与回滚

1. **R3 首页**：`ProjectHomeService` + `projects.php` 内容区 + CSS 段落 → 跑 `php tests/projects_page_smoke_test.php`、`php tests/projects_progress_smoke_test.php`、`php tests/layout_v21_smoke_test.php`
2. **R4 BOM 首页**：service + 视图 + 路由 + 侧栏项 → `php tests/bom_costing_web_smoke_test.php`、`php tests/bom_costing_test.php`
3. **R5 材料抽屉**：路由 + service + 抽屉视图 + JS + 名称按钮 → `php tests/material_management_test.php`；手工回归：新增材料、连续录入（回车）、编码建议、分类跟随、筛选/搜索、编辑弹窗、分页滚动位置、抽屉开关与 Esc
4. **R6 验收**：同视口改造前后截图（首页、BOM 首页＋新入口、材料页对照）、抽屉状态保留录屏/步骤记录、`php -l` 全量语法检查、口径说明表
5. **回滚**：全部为视图/样式/只读服务改动，无迁移。回滚 = `git restore` 上述改动文件 + 删除新增文件；数据库零变更，无需数据回滚

---

## 8. 下一步

请确认第 6 节的 D1–D8（尤其 **D3、D4** 是否批准新增只读契约与只读路由）。确认后按 R3 → R4 → R5 → R6 顺序实施，每步提交对应测试结果与截图。