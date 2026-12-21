# Project O · 材料成本汇总 · 搜索与 Excel 导出交付记录

范围：`?page=material-cost-summary`（材料维度成本汇总）新增「材料搜索」与「导出 Excel」两项能力。未改表结构、未加迁移、未新增权限键，沿用 `view_tenders + view_projects`。

## 一、两项改造

| # | 能力 | 落地方式 |
| --- | --- | --- |
| 1 | 搜索 | 搜索框直接放在「材料维度成本汇总」面板内的工具条里（GET 提交，与专业筛选并排，可单独或组合使用），不再单开筛选区块。匹配字段为**材料编码 / 名称 / 分类 / 单位**，服务端做小写包含匹配，命中行才进入 `rows`、合计与「未组价 / 未归集实际」计数，页面数字与导出口径永远一致。无命中时给出「没有匹配的材料」空状态并保留清除筛选入口。 |
| 2 | 导出 Excel | 汇总面板右上角「导出 Excel」（POST `material.cost_summary.export`），隐藏域带上当前 `discipline + search`，导出的就是页面上看到的那批行。列与页面一一对应（分类 / 材料编码 / 父材料 / 单位 / 清单项 / 清单量 / 清单收入 / 组价单价 / 目标成本 / 实际（本材料）/ 子件已发生 / 状态），末行「合计」高亮并写 SUM 公式；缺数据显示「未知」，不按 0 计。文件名 `搜索词_材料成本汇总_项目名_日期_当天序号.xlsx`，每天序号递增，并写 `material.cost_summary.export` 审计。 |

口径说明：`未挂材料的清单` 与 `未被清单引用的材料` 仍是项目全量统计，页面已显式标注「不随筛选变化」，避免被误读成筛选后的数字。

## 二、改动文件

- `modules/material-management/src/TenderBoqService.php`：`materialSummary()` 增 `$search` 参数，新增私有 `materialSummaryMatches()`（编码 / 名称 / 分类 / 单位包含匹配）。
- `modules/material-management/src/MaterialManagementPlugin.php`：`materialCostSummaryIndex()` 改为读 `$input`（原来只读 `$_GET`）并透传 `search`；新增 `exportCostSummary()`；`dispatch()` 挂 `cost_summary.export`。
- `modules/material-management/plugin.json`：新增路由 `POST material.cost_summary.export`。
- `modules/material-management/views/material-cost-summary.php`：删除独立「筛选」面板，专业下拉与搜索框内联到汇总面板工具条（`.toolbar`）、导出按钮放面板头部；合计行标注「当前筛选」，区分空数据与无命中两种空状态；页头删除与面板重复的口径说明。
- `tests/material_management_test.php`：新增搜索（编码命中 / 无命中）、页面元素与布局（筛选在面板内、无独立筛选区块）、导出文件（命名、表头、SUM、审计）与清单路由断言。

## 三、验证结果

- `composer test` 22 个脚本全部通过，含新增断言。
- 导出文件校验：`sharedStrings` 含页面列名与「合计」；工作表含 `<f>SUM(G…)</f>` 合计公式；搜索无命中时导出不含任何材料行。

## 四、已知边界

- 搜索为服务端匹配，需点「筛选」或回车生效，不提供前端即时过滤；这是为保证合计与导出同步（前端隐藏行会让表尾合计与实际可见行不一致）。
- 搜索只作用于材料维度汇总行；清单侧未挂材料的项仍按项目全量提示。
