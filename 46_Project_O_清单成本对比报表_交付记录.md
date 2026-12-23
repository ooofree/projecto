# 46 Project O 清单成本对比报表 交付记录

日期：2026-12-23　范围：`material.management` 模块（材料与样品跟踪）

## 一、这次交付了什么

新增一页只读报表「清单成本对比」，用一份数据回答几个问题，对应四个区块：

1. **清单与测算成本**：按专业汇总（清单项、清单合价、已测算项、已测算合价、测算成本〔BOM×测算量〕、差额、未组价、未测算量、未挂材料；跨专业或没挂清单的材料单列一行），下面是「已测算清单项明细」和「已挂材料但未组价 / 未录测算量的清单项」两个可折叠明细，用来定位到具体清单项与父材料。
2. **测算成本与实际成本**：以材料为对比单元，列出分类、材料编码、材料、单位、清单量、测算量、量差、BOM 单价、测算成本（BOM 单价×测算量）、实际成本、差额与状态（含「未测算量」）。
3. **清单与实际成本对比（横向柱状图）**：一个专业一行，清单收入 / 实际成本两根横向条共用一根比例尺（比例尺＝各行 income 与实际的最大值），顶部画 0 / 25% / 50% / 75% / 100% 金额刻度并用竖向网格线对齐、条尾标金额（宽条金额压在条内白字，避免压刻度），纯 SVG 无图表库；未归集的专业画虚线「未归集」占位，不画 0 柱；`svg` 最小宽 760px 放在 `.costcmp-chart-scroll` 里，窄窗口横向滚动而不是把柱子和刻度一起缩扁。
4. **三价对比（按材料、按金额，一专业一页）**：总表第四节只放专业导航卡（装饰 / 电气 / 弱电 / 暖通 / 给排水，带材料数、清单项数、清单合价、测算成本；跨专业桶有材料时追加一张），点进去是独立页面 `?page=cost-comparison-discipline&discipline=<code>`：页内顶部专业切换 tab（当前专业高亮）、四张概览小卡（清单合价 / 测算成本〔BOM×测算量〕/ 实际净额 / 清单−测算）、每个材料三根横向柱（清单合价 / 测算成本 / 实际净额，都是金额）、图下接该专业的连续明细表（13 列 + 合计行，差额正绿负红）。缺值写「未组价 / 未测算量 / 未接入 / 未归集」文字占位不画 0 柱；专业代码无效时退回第一个有材料的专业，不出现空白页。

另外：顶部五张指标卡（清单收入、测算成本〔BOM×测算量〕、实际成本、已测算部分收入−测算、收入−实际）、按专业筛选、Excel 四表导出（第四表「三价对比(按材料)」）、侧栏与模块内导航入口。

## 二、口径（与 25 号规则总纲、FEATURES 1.7 一致）

| 项 | 口径 |
| --- | --- |
| 清单收入 | Σ 清单数量 × 甲方综合单价；单价一律不含税，税金不进清单口径 |
| 测算成本 | Σ BOM 单价 × 测算数量；BOM 单价＝Σ `cost_line_results.quantity × unit_price`（不含税，与材料成本汇总的目标成本同算法），测算数量取 `Initial_Cost_Estimate_Detail.estimated_quantity`；两者缺一写「未组价 / 未测算量」，不按 0 计 |
| 实际成本 | `actual_cost_records` 项目净额（原记录＋冲销＋调整，直接 SUM amount），按材料归集 |
| 差额 | 只在两端都有值时给出；不显示利润率 |
| 差额着色 | 差额为正（清单价高于成本／有节余）绿字，为负（成本超出清单价）红字，0 与缺值不着色；页面与 Excel 同一套绿/红 |
| 未接入 | 项目 0 条实际费用记录时 `actual = null`，页面显示「未接入」，导出写「未接入」，不按 0 参与差额 |
| 跨专业 | 材料被多个专业清单引用时，实际成本进「跨专业 / 未挂清单」一行，不分摊到专业；专业筛选时该类材料不进表 |
| 已测算部分 | 只有 BOM 与测算量齐备的材料所挂清单项参与「收入−测算」，避免用全量收入减部分成本冒充利润 |
| 实际成本层级 | 只取费用记录层；采购收货、劳务工日、财务实付是 FEATURES 1.6 的另外两层，不并入、不相加 |
| 三价金额（2026-12-23 改定） | 清单合价＝Σ(清单量×甲方综合单价，不含税)；**测算成本＝BOM 单价（组价成本单价，不含税）× 测算数量**，没录测算量写「未测算量」不拿清单量顶替；实际净额＝该材料费用记录净额。单价列（清单单价、实际单价＝净额÷清单量）保留作参照，柱与差额一律走金额 |
| 统一测算基数（2026-12-23 改定） | 全报表只有一套：**测算成本＝BOM 单价×测算量**。指标卡、表一、表二、三价对比、专业页、Excel 四表同一数字，不含量差之外的二次换算；差额因此含量差（清单量与测算量不同） |

## 三、改动文件

| 文件 | 说明 |
| --- | --- |
| `modules/material-management/src/CostComparisonService.php` | 新增：只读聚合、口径、柱状图数据、三价按材料聚合（`threePriceReport`）、单专业三价（`threePriceDiscipline`，含专业代码兜底）、导出四表数据（`report` / `threePriceReport` / `exportSheets`） |
| `modules/material-management/views/cost-comparison.php` | 新增：总表页面（指标卡、两张表、两个明细、SVG 柱状图、四节专业导航卡、口径说明） |
| `modules/material-management/views/cost-comparison-discipline.php` | 新增：单专业三价页（专业切换 tab、四张概览卡、三柱横向图、该专业连续明细表、口径说明） |
| `modules/material-management/views/_costcmp-format.php` | 新增：两页共用的金额格式化与差额绿/红判断，避免两处口径漂移 |
| `modules/material-management/public/cost-comparison.css` | 新增：本页指标卡、数字列、柱状图、专业导航卡、tab 高亮与三价柱样式（随模块资产路由加载，mtime 变更自动换版本） |
| `src/Export/XlsxWorkbook.php` | 新增 `accentCells`（差值绿/红字体与样式）与合计行变体；`number()` 精度改 `%.6F` |
| `modules/material-management/src/MaterialManagementPlugin.php` | 路由 `cost-comparison` / `cost-comparison-discipline` / `cost_comparison.export`，`costComparisonIndex`、`costComparisonDisciplineIndex`、`exportCostComparison`，导航与侧栏入口 |
| `modules/material-management/views/_nav.php` | 模块内导航加「清单成本对比」；单专业页高亮回父入口 |
| `modules/material-management/plugin.json` | 路由（含 `GET cost-comparison-discipline`）、资产声明 |
| `tests/cost_comparison_test.php` | 新增测试（sqlite 内存库）：口径、净额冲销、未接入 null、跨专业不摊、筛选、导出表、总表导航卡、单专业页渲染与兜底 |
| `tests/plugin_route_handler_test.php` | 新增测试：plugin.json 每条路由的 handler 必须在本插件 `dispatch()` 里存在，防「路由写错 → 页面 404」 |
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
php -l src/Export/XlsxWorkbook.php
php tests/cost_comparison_test.php      # cost_comparison_test: OK
composer test                           # 全量通过
```

- 差额着色测试：页面断言 `is-pos` / `is-neg` 两种 class；导出断言差额列 `accentCells` 方向，并直接解包 xlsx 检查 `s="7"`（绿字）、`s="8"`（红字）与 styles.xml 中的 `FF0B7A3B` / `FFC00000`。
- 三价对比测试：分组顺序断言 `['decor','elec','__cross']`、单材料三价与差额、缺测算为 null、跨专业材料落 `__cross`、未挂材料计数；总表断言五个专业入口链接（`?page=cost-comparison-discipline&discipline=...`）且不再内联柱状图；`threePriceDiscipline` 断言取组、跨专业单独成页、无效代码兜底到第一个有材料的专业；单专业页断言标题带专业名、三色柱、只含本专业材料、当前 tab 高亮、可切换到别的专业；导出断言四张工作表（第四表「三价对比(按材料)」）。
- 数值长尾修复：`XlsxWorkbook::number()` 由 `sprintf('%.10F')` 改为 `sprintf('%.6F')`，消除 `1091655.6299999999` 这类写入（PHP 8.3 在该精度下会把二进制近似展开）。

真实库核对（2026-12-23）：

| 项目 | 清单项 | 清单收入（不含税） | 已测算项 | 测算成本（BOM×测算量） | 已测算部分差额 | 实际成本 | 三价表材料数 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 火山引擎展厅 | 313 | 3,350,189.94 | 5 | 49,845.62 | +33,534.86（绿） | 未接入（0 条记录） | 32（全在装饰） |
| Coding办公室装修 | 455 | 3,519,120.19 | 0 | 16,834.55（1 个材料没挂清单，表一末行单列） | —（无已测算清单项） | 未接入（0 条记录） | 1（装饰） |

统一口径后与三价页逐项对齐：装饰页清单合价 741,176.22、测算成本 49,845.62（4 个材料有测算量、挂了 5 个清单项）、清单−测算 +33,534.86；逐材料 2mm银色波纹板 +43,452.46 绿、U型窗玻璃砖 −10,153.25 红、山水艺术装置 −2,183.25 红、幂级玻璃地砖（CP-GL-01）未测算量。

#6. **横向柱状图几何（2026-12-23）**：`cost-comparison.php` 第三节参数 `labelW=124 / areaW=560 / padR=62 / topAxis=24 / rowH=54 / barH=13 / barGap=6`，`chartW=746`；刻度用 `$axisMoney`（≥1 万折万、不足一万给元）；`.cmp-grid` 画刻度线（0 线用 `--border-strong`），`.cmp-value` 标条尾金额、`.cmp-value--in` 为条内白字。

7. **专业页三价图收紧（2026-12-23）**：单专业三价图改成紧凑横向图——`padR=98`（`chartW=970`，一屏放得下、不再横向滚），`topAxis=22 / rowH=34 / barH=6 / gapY=5.5`；材料名右对齐贴住基线（`x=labelW-10`、`text-anchor=end`），原先压在柱位上的「单位 · 清单量 / 测算量」子行去掉（信息在下方明细表逐列可查）；顶部补 0 / 25% / 50% / 75% / 100% 金额刻度 + 网格线，条尾金额过万折「万」；缺值不画柱也不写小字（41 行逐行写「未组价 / 未接入」会糊成一片），语义写进图下注释、逐条状态看明细表；`svg` 加 `.costcmp-three__scroll`（min-width 970），窄窗口横向滚动。32 个材料的图高从 2050 压到约 1130。总表第三节的专业名同样右对齐贴基线。

7.1 **标签列自适应 + 单专业导出（2026-12-23）**：`labelW` 不再写死，按本页最长材料名实测宽度算（10.5px 字：中文 1 字宽、西文 0.56 字宽），`labelW = min(210, max(84, ceil(最长名宽)+14))`，`areaW = 970 − labelW − padR`，总宽仍 970 所以 CSS 的 `max-width/min-width` 不用动；装饰页实测最长名 149.5 → `labelW=164 / areaW=708`（原 232/640），省出的 68px 全部给柱区。截断改按宽度判定（`$trimLabel`），不再一律 20 字。单专业页新增页头「导出 Excel」按钮 → `POST material.cost_comparison.discipline.export` → `CostComparisonService::disciplineExportSheets()`：单表、12 列与页面明细同序、只含本专业材料、合计行高亮、差额沿用 `accentCells` 7/8 绿红；文件名 `三价对比_<项目>_<专业>_<Ymd>_<序号>.xlsx`，序号键 `material.cost_comparison.discipline_export_sequence`，审计 `material.cost_comparison.discipline.export`。实测导出装饰页 A1:L39（32 材料 + 合计），色阶 7/8 命中 5 处。

## 5.1 路由修复（2026-12-23 用户反馈「点开页面 → 页面不存在 / 未找到对应操作」）

- 现象：点「三价对比」里的专业卡进入 `?page=cost-comparison-discipline&discipline=decor` 时 404，页面正文是「未找到对应操作。」；错误页自带的「返回项目」按钮指向 `?page=projects`，所以地址栏看起来像是项目页出错。
- 根因：`modules/material-management/plugin.json` 把 `GET cost-comparison-discipline` 的 handler 写成 `cost_comparison_discipline`（下划线），而 `MaterialManagementPlugin::dispatch()` 的分支是 `'cost-comparison-discipline'`（连字符）。路由命中了插件，插件里找不到分支，直接抛 `HttpException('未找到对应操作。', 404)`。原测试全程直接调 service 与 view，绕过了路由表，所以没拦住。
- 修复：manifest handler 改为 `cost-comparison-discipline`，与 dispatch 分支一致。
- 防回归：新增 `tests/plugin_route_handler_test.php`——扫描全部 `modules/*/plugin.json` 的每条路由，要求 handler 在本插件 `dispatch()` 的 match 分支里存在（当前 7 个插件 / 170 条路由），并已纳入 `composer test`。全库静态扫描当时只有这一条不一致。
- 验证：`?page=cost-comparison`（62,609 字节）与 `?page=cost-comparison-discipline&discipline=decor`（66,123 字节）在带 `user_id=1` + `active_project_id=1` 的会话下均正常渲染，专业页含「装饰 · 三价对比」与三色柱；`?page=projects` 也正常（35,712 字节）。浏览器端需硬刷新（Ctrl+Shift+R）拿到新的 manifest。

## 六、当前数据状态与下一步

- 两个项目的 `actual_cost_records` 均为 0 条，所以「实际成本」「收入−实际」显示未接入，柱状图实际柱全部为「未归集」；登记实际费用后自动出数，不需要改代码。
- **三价对比的材料覆盖缺口**：火山引擎展厅 313 个清单项里只有装饰 32 项挂了材料，电气 80 / 弱电 71 / 暖通 55 / 给排水 23 项全部未挂材料；Coding办公室装修 193 项装饰里仅 1 项挂材料。所以现在只有「装饰」那一页有柱（32 个材料），其余四个专业页是空态提示，总表导航卡上也标着「0 个材料 · 该专业清单项还没挂材料」。要看到全五专业的三价柱，得先把清单项挂到材料（`Tender_Boq_Items.material_id`），这是数据问题不是报表问题。
- 火山引擎展厅只有 5 个清单项同时具备 BOM 与测算量（都在装饰），另有 3 个材料只完成了组价、没录测算量，显示「未测算量」；其余专业显示「未组价 / 未挂材料」。覆盖率低是数据问题，不是报表口径问题。
- 材料表里「测算量」来自材料测算明细（按空间录入的估算数量）；清单量与测算量不同量纲时只做量差展示，不据此推算成本。
