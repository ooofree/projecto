# 46 Project O 清单成本对比报表 交付记录

日期：2026-12-23　范围：`material.management` 模块（材料与样品跟踪）

## 一、这次交付了什么

新增一页只读报表「清单成本对比」，用一份数据回答三个问题，对应三个区块：

1. **清单与测算成本**：按专业汇总（清单项、清单合价、已组价项、已组价合价、测算成本、差额、未组价、未挂材料），下面是「已组价清单项明细」和「已挂材料但未组价清单项」两个可折叠明细，用来定位到具体清单项。
2. **测算成本与实际成本**：以材料为对比单元，列出分类、清单量、测算量、量差、组价单价、测算成本、实际成本、差额与状态。
3. **清单与实际成本对比柱状图**：按专业并列两根柱（清单收入 / 实际成本），纯 SVG，无图表库；未归集的专业画虚线「未归集」，不画 0 柱。

另外：顶部五张指标卡（清单收入、测算成本、实际成本、已组价部分收入−测算、收入−实际）、按专业筛选、Excel 三表导出、侧栏与模块内导航入口。

## 二、口径（与 25 号规则总纲、FEATURES 1.7 一致）

| 项 | 口径 |
| --- | --- |
| 清单收入 | Σ 清单数量 × 甲方综合单价；单价一律不含税，税金不进清单口径 |
| 测算成本 | Σ 清单数量 × 组价成本单价；组价单价＝Σ `cost_line_results.quantity × unit_price`（不含税），与材料成本汇总的目标成本同算法 |
| 实际成本 | `actual_cost_records` 项目净额（原记录＋冲销＋调整，直接 SUM amount），按材料归集 |
| 差额 | 只在两端都有值时给出；不显示利润率 |
| 未接入 | 项目 0 条实际费用记录时 `actual = null`，页面显示「未接入」，导出写「未接入」，不按 0 参与差额 |
| 跨专业 | 材料被多个专业清单引用时，实际成本进「跨专业 / 未挂清单」一行，不分摊到专业；专业筛选时该类材料不进表 |
| 已组价部分 | 只有已组价清单项才参与「收入−测算」，避免用全量收入减部分成本冒充利润 |
| 实际成本层级 | 只取费用记录层；采购收货、劳务工日、财务实付是 FEATURES 1.6 的另外两层，不并入、不相加 |

## 三、改动文件

| 文件 | 说明 |
| --- | --- |
| `modules/material-management/src/CostComparisonService.php` | 新增：只读聚合、口径、柱状图数据、导出三表数据（`report` / `exportSheets`） |
| `modules/material-management/views/cost-comparison.php` | 新增：报表页面（指标卡、两张表、两个明细、SVG 柱状图、口径说明） |
| `modules/material-management/public/cost-comparison.css` | 新增：本页指标卡、数字列、柱状图样式（随模块资产路由加载） |
| `modules/material-management/src/MaterialManagementPlugin.php` | 路由 `cost-comparison` / `cost_comparison.export`，`costComparisonIndex`、`exportCostComparison`，导航与侧栏入口 |
| `modules/material-management/views/_nav.php` | 模块内导航加「清单成本对比」 |
| `modules/material-management/plugin.json` | 路由、资产声明 |
| `tests/cost_comparison_test.php` | 新增测试（sqlite 内存库）：口径、净额冲销、未接入 null、跨专业不摊、筛选、导出表、页面渲染 |
| `composer.json` | `composer test` 纳入新测试 |
| `FEATURES.md` | 功能表新增一行；新增 1.7 已确认契约 |

## 四、权限与安全

- 页面与导出都要求 `view_tenders` + `view_projects`，并取服务端当前项目；不接受客户端项目 ID。
- 导出走 POST + CSRF，与材料成本汇总一致；文件名沿用 `Support::safeFileSegment`，写审计 `material.cost_comparison.export`。
- 页面无写操作，不落对比结果表。

## 五、验证

```bash
php -l modules/material-management/src/CostComparisonService.php
php -l modules/material-management/src/MaterialManagementPlugin.php
php -l modules/material-management/views/cost-comparison.php
php tests/cost_comparison_test.php      # cost_comparison_test: OK
composer test                           # 全量通过
```

真实库核对（2026-12-23）：

| 项目 | 清单项 | 清单收入（不含税） | 已组价项 | 测算成本 | 实际成本 |
| --- | --- | --- | --- | --- | --- |
| 火山引擎展厅 | 313 | 3,350,189.94 | 8 | 71,242.25 | 未接入（0 条记录） |
| Coding办公室装修 | 455 | 3,519,120.19 | 0 | 未组价 | 未接入（0 条记录） |

## 六、当前数据状态与下一步

- 两个项目的 `actual_cost_records` 均为 0 条，所以「实际成本」「收入−实际」显示未接入，柱状图实际柱全部为「未归集」；登记实际费用后自动出数，不需要改代码。
- 火山引擎展厅只有 8 个清单项完成组价（装饰专业），其余专业显示「未组价」；组价覆盖率低是数据问题，不是报表口径问题。
- 材料表里「测算量」来自材料测算明细（按空间录入的估算数量）；清单量与测算量不同量纲时只做量差展示，不据此推算成本。
