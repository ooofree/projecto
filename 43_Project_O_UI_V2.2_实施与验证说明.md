# Project O · UI/UX V2.2（R2）实施与验证说明

范围：严格按 `Project_O_UI_UX_V2.2-R2_定点升级与Agent实施指南.md` 做定点升级，未改表结构、未加迁移、未改既有路由与字段，材料页筛选与录入流程未动。

## 一、三项改造

| # | 改造 | 落地方式 |
| --- | --- | --- |
| 1 | 项目首页 `projects` | 在原有「组合统计 + 项目卡片」上方插入 `.home-cockpit` 驾驶舱：工程验收进度（大数字 + 申报段 + 工期应完成竖线 + 口径说明）、7 个指标、待处理事项、成本数据完整性。原有 DOM / 表单 / JS 钩子全部保留，`全部项目` 区块未改。 |
| 2 | BOM 首页 `bom-home`（新增只读） | 侧栏「BOM 与成本管理」首位 + 模块内 `_nav.php` 页签；四层成本、组价进度、招标清单关联、数据完整性、材料成本汇总摘要、业务入口。复用 `view_costings + view_projects`，无新增权限键。 |
| 3 | 材料名称 → 只读详情抽屉 | 名称由 `span` 改 `button.material-detail-trigger`；新增只读 `GET material-detail` 返回 HTML 片段，抽屉内展示基础信息 / 角色 / 组成关系 / 样品 / 供应链报价 / 测算与清单引用 / BOM 组价引用；Esc、遮罩、关闭、焦点回归，列表与筛选状态不变。 |

跨模块只读契约：新增 `ProjectHomeSummaryProvider` 接口，closeout / material / document / bom 四个模块各自实现 `projectHomeSummary()`，`PluginRegistry` 懒查询并做行形状校验，`Application::render()` 只在 `projectOverview` 且有当前项目时注入 `$projectHomeSummary`。插件启用但未迁移的库会捕获 `PDOException` 跳过并在 `error_log` 留痕，不影响首页渲染。

## 二、改动文件清单

新增 8 个：
- `src/Plugin/ProjectHomeSummaryProvider.php`
- `modules/bom-costing/src/BomHomeService.php`、`modules/bom-costing/views/bom-home.php`
- `modules/material-management/src/MaterialDetailService.php`、`views/_material-detail.php`、`public/material-drawer.js`
- `42_Project_O_UI_V2.2_现状审查与实施影响分析.md`、本说明

修改 12 个：`src/Application.php`、`src/Plugin/PluginRegistry.php`、`modules/project-foundation/views/projects.php`、`modules/bom-costing/src/BomCostingPlugin.php`、`modules/bom-costing/views/_nav.php`、`modules/bom-costing/plugin.json`、`modules/material-management/src/MaterialManagementPlugin.php`、`modules/material-management/views/materials.php`、`modules/material-management/plugin.json`、`modules/closeout-management/src/CloseoutManagementPlugin.php`、`modules/document-management/src/DocumentManagementPlugin.php`、`public/assets/app.css`

测试补丁 2 个：`tests/projects_progress_smoke_test.php`（`project_closeout_items` 补 `planned_end_date`）、`tests/layout_v21_smoke_test.php`（补 `Materials` 表 fixture）。

实施前已存在的 4 个「辅材」未提交改动原样保留、未被回滚：`modules/material-management/plugin.json`、`MaterialManagementPlugin.php`、`views/auxiliaries.php`、`public/auxiliaries.js`。

## 三、验证结果

- 语法：`find src modules -name "*.php" | xargs -n1 php -l` 全绿。
- 测试：`composer test` 22 个脚本全部通过，无失败项。
- 真实库渲染（火山引擎展厅，project 1）：首页驾驶舱「0.0% 预警 / 已消项 0/9 / 工期已过 77% / 剩 16 天」、指标 55 / 10 / 33·313 / 0·6 / 21 / 5、8 类待办、成本层级 招标收入 708,019.07 元、目标成本 67,591.49 元、施工实耗 无数据、财务实付 未接入；BOM 首页四层与组价 0/6、清单 33/313（待关联 280）正常；抽屉在 186（组合父项 2 子件 + 清单 1 项 21,300.00 元 + 草稿组价 3 行）、65（子件 + 样品 + 需送样）、150（测算 31.30 m² + 清单 10,098.17 元）、72（2 条报价）、170（清单 4 项 80,675.28 元）均正确渲染，降级文案（无样品 / 无报价 / 无 BOM / 无需送样）正常。

## 四、口径与风险

- 两处「未组价」数字不同属正常：首页指标 21 = 清单已挂父材料但无组价记录；成本注记 22 = `materialSummary.unpriced_count`（含零计价组价）。文案已分别标注为「清单已挂父材料、尚无组价」与「未组价（成本口径，含零计价）」，BOM 首页汇总摘要同步改为「未组价（成本口径）」。
- 财务实付保持「未接入」，不按 0 计入，避免虚构支付数据。
- 金额一律按原币直接合计，不做汇率折算，页面已显式声明。
- `bom-home` 与 `material-detail` 目前只做了真实数据渲染验证，未加自动化 smoke 测试（新增测试会改动测试套件范围，待确认）。
- 工作区存在大量整文件差异，`git diff -w` 确认其为行尾（CRLF）差异而非内容改动，本轮未处理。
- 数据显示：材料 72 有两条完全相同的报价记录，属数据重复，页面按原样展示。