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

7.2 **图例可点开关（2026-12-23）**：两张图的图例从静态文字改成 `<button type="button" data-series=… aria-pressed>`，点一下把该系列划掉（文字加删除线、色块降到 25% 不透明），再点恢复；只切前端显示，不重新查数、不写库。柱与条尾金额统一包进 `<g data-series="boq|measured|actual|income">`，图表面板挂 `data-cmp-panel`、图表根挂 `data-cmp-chart`，开关状态写到图表根的 `data-off`（空格分隔 token），隐藏规则是 CSS 的 `[data-cmp-chart][data-off~="measured"] [data-series="measured"]{display:none}`，刻度轴 / 材料名 / 其他系列不受影响；「未归集（不按 0 计）」不是系列，保留为 `.is-hint` 静态说明。脚本 `public/cost-comparison.js`（事件委托，键盘回车/空格可用，`aria-pressed` 同步朗读），已登记到 `plugin.json` 的 assets 与两个视图的 `$pageScripts`。总表第三节的「未归集」虚线占位归在 actual 系列，关掉实际成本时一起隐藏。

7.3 **关掉系列后自动重排 + 自动变高（2026-12-23）**：原来关图例只是 CSS 隐藏，每行还留着那个系列的槽位，行距和整图高度都不动，图里空一大块。改法是把几何交给前台重算：每行包成 `<g class="cmp-row" transform="translate(0 行顶)">`，行内每根柱（含条尾金额）包成 `<g data-series=… transform="translate(0 槽位)">` 且 rect/text 的 y 归零，图表根或 `svg` 挂 `data-cmp-layout`（`labelW/topAxis/barH/gap/barTop/rows/labelDy/bottomPad/gridTop/gridBottom`）。`cost-comparison.js` 的 `reflow()` 按「图上还剩几个可见系列」算 `rowH = 2*barTop + n*barH + (n-1)*gap`（n≥1），重设每行位移、行内柱槽位、`viewBox` 高度与网格线 `y2`；关掉一个系列整图随之变矮，再点回来复原。服务端同步改成「有值的系列才算槽位数」（单专业页实际成本全页无值时不再给它留槽，行高 34→22.5，只画有值的柱并顶对齐），所以首屏与点击后的几何一致、不会跳。实测装饰三价页 `viewBox` 高 1120→752（关测算成本再降到 384，恢复回 752），总表第三节 304→209，`composer test` 全绿。

7.4 **柱长跟着重算比例尺 + 收缩后保底间距（2026-12-23）**：重排只解决高度，柱长还按全量最大金额缩放，关掉清单合价后测算柱只剩十几像素、看不出差别。改法是把金额带进 DOM：每根柱的分组加 `data-v`（原始金额），刻度文字加 `data-tick`（0/0.25/0.5/0.75/1），布局参数补 `areaW / max / valueGap / insideAt / insideGap / tickMode`。`cost-comparison.js` 的 `rescale()` 取「可见系列里的最大金额」当新量程，重设柱宽、条尾金额位置（超过 `insideAt` 就移到柱内右端）、并按 `tickMode` 改写刻度（总表「万 1 位 / 元」、单专业页「万 2 位 / 纯数字」）。实测装饰三价页关掉清单合价后量程 11.82 万→2.35 万，测算柱宽 27/154/61 → 135/708/308，再用一次点回来完全复原（刻度回到 2.95/5.91/8.86/11.82 万）。同时把柱距从 5.5 提到 6、行高下限从 17 提到 26（材料名 10.5px，行间净空 20px），压到最少系列时相邻两个材料仍能一眼分开，不会贴合。

7.5 **柱体改半透明填色（2026-12-23）**：按用户「参照原项目那种半透质感的柱状图」的意见，柱体从实心色块改成「半透明填充 + 1px 同色 90% 描边」：清单合价与实际净额 60%，测算成本 75%（两个色相接近，稍微压深一点便于一眼分出哪根是测算）；网格线与刻度能隐约透出柱子，观感比实心轻；行悬停时该行柱子加深到 88%，便于定位是哪个材料；深色主题（body.theme-dark）统一提到 80%，避免在深底上偏暗。规则分别落在 .costcmp-chart 的 .cmp-bar-income / .cmp-bar-actual（总表第三节）与 .costcmp-three 的 .cmp-bar-boq / .cmp-bar-measured / .cmp-bar-actual（专业三价页），只动 fill-opacity / stroke，不动 data-v、data-series、rx 等钩子，图例开关、重排与比例尺重算全部不受影响。柱内金额文字由白字改成 text-primary——半透明底上白字对比不足。实测装饰三价页全开、关测算成本两态与总表第三节均正常，composer test 28 项全绿。

7.6 **第一、二节也改成横向柱状图（2026-12-24）**：用户要求「第一与第二也做成与第三一样的柱状图，而不是列表」。做法是把第三节那套 SVG 生成逻辑抽成可复用 partial `views/_costcmp-bars.php`（入参 `$barsSeries` 系列定义、`$barsRows` 行与值、`$barsAria/$barsHint/$barsNote`），第一节画「清单合价（不含税）vs 测算成本（BOM×测算量）」、第二节画「测算成本 vs 实际成本（净额）」，一专业/一材料一行两根柱、共用一根金额轴、条尾标金额，缺值画虚线短柱写「未组价 / 未测算量 / 未归集」（不按 0 计）。几何与第三节同一把尺子：总宽固定 746、`padR=62`、`areaW=max(320, 746-labelW-padR)`、`labelW=min(200, max(84, 最长标签宽+16))`（11px 标签）、`barH=13 / gap=6 / barTop=11 → rowH=54`。单位按每张图自身最大值锁定：≥10 万用「万」1 位（`tickMode=wan1`）、否则用「元」带千分位（`tickMode=yuan1`），一根轴上不出现「0 元 / 1.2 万」混排，`cost-comparison.js` 的 `axisText()` 相应补两个分支（原有 `yuan`/`plain` 不动，第三节与单专业页不受影响）。交互完全复用 `cost-comparison.js`：图例仍是开关，关掉后 `reflow()` 重排、`rescale()` 按可见系列重定比例尺、刻度同步换算。原表格折进默认折叠的 `<details class="costcmp-detail">`（一节 summary「按专业明细表（项数、覆盖率、未组价 / 未测算量 / 未挂材料）」、二节「材料明细表（清单量、测算量、量差、BOM 单价、状态）」），首屏只留图；一节原有的两个清单项明细 details 不动。样式上补 `.costcmp-chart .cmp-bar-measured`（紫、75% 半透、1px 同色描边，悬停 88%、深色主题 80%），与第三节观感一致。实测（火山引擎展厅）：一节 5 行，装饰 109.2 万 vs 5.0 万、电气 36.9 万 / 弱电 156.9 万 / 暖通 26.8 万 / 给排水 5.3 万，其余四个专业测算柱为「未组价」虚线；二节 4 行，测算柱 3,115 / 11,202 / 12,046 / 23,483 元、实际全为「未归集」虚线。点击探针：一节关测算成本 viewBox 304→209、二节关实际成本 250→174、第三节不受影响（304），再点恢复；`composer test` 28 项全绿。

7.7 **柱体加厚（2026-12-24）**：用户对比旧版 `/m` 的 Chart.js 图（柱体有厚度、更醒目）后提出「柱状图有一点宽度更好看、更醒目，要让人易于理解」。把三张总表图与单专业三价图的柱厚统一调粗：总表第一/二/三节 `barH 13 → 18`、两柱间距 `6 → 7`、两柱行高 `54 → 63`（`barTop` 由公式在中居中算出 = 10），关掉一个系列后的单柱行高 = 12+18+…= 38，行高下限 `26 → 30`；单专业三价页 `barH 6 → 8`、`barTop 2.5 → 3.5`、行高下限 `26 → 30`（32 个材料的图高约 1130 → 1210）。柱体宽度只影响 `barH/rowH/barTop` 三个参数，`data-v` 比例尺、`data-tick` 刻度、图例开关、`reflow()`/`rescale()` 公式都读 `data-cmp-layout`，所以交互与关图例后的重排完全不受影响（实测 viewBox：全开 349 / 286 / 349，一节关测算成本 349 → 224、二节关实际成本 286 → 186，第三节关系列同样按 63 → 38 收缩）。缺值虚线占位块（未组价 / 未测算量 / 未归集）随柱厚一起变高，仍与同系列柱等高。`composer test` 28 项全绿。

7.8 **柱体去掉圆角（2026-12-24）**：用户指「其实是不需要圆角的图」。四张图里所有柱体 `<rect>` 的 `rx`（总表三张图 `rx=3`、单专业三价页 `rx=2`）全部去掉，缺值虚线占位块同步改直角，图例色块（`.costcmp-legend i`、`.costcmp-legend .is-empty`）的 `border-radius: 3px` 也去掉——柱、缺值块、图例色块三处形状统一成直角矩形，和旧版 `/m` 的 Chart.js 默认直角柱一致。只删 `rx` 与两处 `border-radius`，几何参数、`data-series`/`data-v`/`data-tick` 钩子、图例开关与重排逻辑都没动。`composer test` 28 项全绿。

7.9 **删掉第一节的按专业筛选、第二节也按专业分组（2026-12-24）**：用户指「第一节的按专业 / 筛选不需要」「第二节也按专业来分」。① 第一节 panel 内那个 `GET` 表单（`?page=cost-comparison&discipline=…`）整块删除——表和图本来就是全部专业一行一个，筛选只是把同一件事做两遍；服务端仍接受 `discipline` 参数（`report()`/`exportSheets()` 不动，历史链接与单专业页不受影响），只是页面不再给入口，导出里那行 `筛选: …` 文案同时改成 `范围: 全部专业 · 清单 N 项`。② 第二节从「一个材料一行」改成「一个专业一行」，行直接取第一节那份 `$tableBuckets`（专业 + 跨专业桶），系列仍是「测算成本 vs 实际成本」，`measured`/`actual`/`has_actual` 直接来自服务端已算好的专业桶（`CostComparisonService::report()` 里给 `$cross` 补了 `actual`/`has_actual` 两个字段，跨专业实际不再只留在 `overview.actual_cross`）；只列有测算成本或实际成本的专业（火山引擎展厅现在只有装饰一行），没有数据的专业在第一节已经占过行，不再摆一排虚线占高度；没有可画的专业就给空态提示。③ 第二节折叠明细表加「专业」列（`materialRows()` 补 `discipline_name` / `discipline_order`，单专业取专业名、多专业写「跨专业」、无清单项写「未挂清单」），排序改成专业在前、分类在后，和上面两张按专业的图对得上；该表 `tfoot` 的 `colspan` 8 → 9。④ Excel 第二张表同步改成按专业：列头 `专业 / 测算成本(BOM×测算量) / 实际成本(净额) / 差额(测算-实际) / 状态`，与页面第二节同取舍（只列有数据的专业），差额沿用 `accentCells` 第 4 列绿红；材料级的清单量、测算量、BOM 单价、实际净额仍完整落在第四张「三价对比(按材料)」，不丢数据。⑤ 测试同步：新增「第一节不该再有筛选表单 / 筛选按钮」「第二节行标签是专业名」「材料行带专业名、跨专业标跨专业」「导出第二表按专业」等断言，`tests/cost_comparison_test.php` 与 `composer test` 全绿（24 个测试脚本）。

7.10 **第二节材料明细表列宽改成跟随面板（2026-12-24）**：用户指「第二节明细表宽度有问题」。根因有两条：① 全局 `public/assets/app.css` 的 `.data-table { min-width: 760px }` 把这张 13 列的表顶成 760px 固定宽，面板比它窄时出横向滚动、右侧「状态」徽章被切；② 老写法写死 `min-width:1016px` + 固定 px 列宽。改法：`.costcmp-table--materials` 覆盖 `min-width: 0` + `width: 100%` + `table-layout: fixed`，13 列全改百分比（专业 5.2 / 分类 7.4 / 编码 8.8 / 材料 13.5 / 单位 3.8 / 清单量 6.4 / 测算量 6.4 / 量差 5.6 / BOM 单价 8.0 / 测算成本 9.4 / 实际成本 7.0 / 差额 6.5 / 状态 12.0，合计 100），`th,td` 加 `box-sizing: border-box` 让 padding 含在百分比内；数字列（1、2、5–13 列）`white-space: nowrap` 不拆行，只留「材料编码 / 材料」允许换行；`@media (max-width:1180px)` 字号降到 `.68rem`、padding 降到 `6px`，并把宽绰的列让给文字列（分类 8.4 / 编码 9.2 / 材料 12.1）。DOM 实测：1440 下 `table 1049 = 面板 1049`、1024 下 `668 = 668`，`scrollWidth` 无溢出，状态徽章 64×21 单行完整落在 63→83px 的单元格内。`composer test` 仍全绿。

7.11 **图左侧专业名可点进该专业三价页（2026-12-24）**：用户指「在每一节的柱状图左侧专业上加入链接，用于导航的单个专业的报表页面」。① 视图 `views/cost-comparison.php` 在 `$tableBuckets` 之后加一个 `$disciplineHref` 闭包：拿桶上的 `code`，为空或 `__cross` 返回 `null`（跨专业桶没有独立页，给链接就是 404），否则返回 `?page=cost-comparison-discipline&discipline=<rawurlencode(code)>`；第一节 `$disciplineChartRows` 与第二节 `$actualChartRows` 各补一项 `href`。② 复用组件 `views/_costcmp-bars.php` 行渲染分两支：有 `href` 就把标签包成 `<a class="cmp-label-link">`，内含 `<title>`（原文 +「· 打开该专业三价对比」）、透明命中块 `<rect class="cmp-label-hit">`（只盖文字本身，宽=实测文字宽+12，不是整条标签列）、`<text class="cmp-label">` 和真线画的下划线 `<line class="cmp-label-rule">`；无 `href` 仍是裸 `<text>`。③ **坑**：Chrome 对 SVG `<text>` 不渲染 CSS `text-decoration`，underscore 用 dotted/solid 试两轮，2x 截图证明一条线都没有（之前看着像虚线的其实是网格线），必须改成真实 `<line>` 元素；线用品牌色 0.55 不透明度，11px 灰线在报表里基本看不见、等于没标。④ `public/cost-comparison.css` 加 `.cmp-label-link`（cursor:pointer、去 text-decoration）、`.cmp-label-hit`（fill:transparent + pointer-events:all）、`.cmp-label-rule`（brand 1px），hover / focus-visible 时标签文字变品牌色、下划线满不透明，键盘可聚焦（outline 2px 品牌色）。⑤ `public/cost-comparison.js` 的 reflow 循环里同步命中块与下划线的 y（行高变化后不错位）。⑥ 两节 panel-heading 说明补「点左侧专业名进该专业三价页」。⑦ 测试 `tests/cost_comparison_test.php` 加三条断言：`?page=cost-comparison-discipline&discipline=decor` 链接存在、`cmp-label-hit` 存在、`cmp-label-link` 至少出现 2 次（两节各一行装饰）。实测渲染出 6 个链接（一节 decor/elec/elv/hvac/plumb + 二节 decor），跨专业桶无链接；`composer test` 24 个脚本全绿。

7.12 **单专业三价明细表加「量差」列（2026-12-24）**：用户指「装饰 · 三价明细列表中，还要加入一个量差列。显示方式与其它比价相同」。① 口径照抄总表材料明细表的 `量差`：**清单量 − 测算量**（正数＝测算量小于清单量），两位小数、右对齐、不正常着色，任一边为空写灰色「—」、不按 0 顶（总表 `cost-comparison.php` 里的 `$qtyDiff` 就是这么算的，视图层复算，service 不加字段）。② 位置也照总表：插在「测算量」之后、「BOM单价」之前，成为第 8 列（视图 `cost-comparison-discipline.php` 加 `<th class="costcmp-num" title="清单量 − 测算量">量差</th>` 与对应 `<td>`；合计行 colspan 仍 5，匿名占位由 2 个补成 3 个，仍覆盖 13 列）。③ 页面底部口径说明补一条「量差＝清单量−测算量，与总表材料明细表同一算法；两边缺一个就写「—」，不按 0 顶替」。④ 导出同步：`CostComparisonService::disciplineExportSheets()` 列头加「量差」、行值同算法，差额着色列从 K/L 顺移到 **L/M**（`highlightRows`、`fixedWidths` 同步补一格）；总表第四张「三价对比(按材料)」也补「量差」（列头 16 列，着色列 M/N → **N/O**，`fixedWidths` 插 10.0），避免页面有、导出没有。⑤ **顺带修的列宽问题**：这张表原来 `width/min-width: 1150px` 写死，而面板只有约 1040px，最右的「清单−实际」一直在横向滚动条外，加一列后更挤；改成 `width:100%` + `min-width:900px` + 百分比列宽（编码 6.8 / 材料 24.4 / 单位 3.6 / 清单量 5.8 / 清单单价 5.8 / 清单合价 8.2 / 测算量 5.8 / 量差 5.6 / BOM 单价 5.8 / 测算成本 8.2 / 实际净额 6.8 / 清单−测算 6.8 / 清单−实际 6.4）并给 `th,td` 加 `box-sizing: border-box`，另加 `@media (max-width:1320px)` 提前一档缩字号（`.7rem`）与 padding（6px）。实测 1440、1280 下 13 列全部落在面板内、无横向滚动、末列「清单−实际」完整可见。⑥ 测试：`tests/cost_comparison_test.php` 加「页面有量差表头」「单专业表头第 8 列是量差」「M-001 量差＝100−90＝10」「没录测算量的 M-002 写「—」」「合计行列数与列头一致」等断言，并把两处列头索引断言从 10/13 改到 11/13、14。`composer test` 24 个脚本全绿。

7.13 **删掉页面上的口径说明，只留标题与操作提示（2026-12-24）**：用户指「把不需要的注释删除，保持页面清爽」。两页只留「是什么」和「怎么用」，不再把「口径是什么」写在页面上。① 主报表页 `views/cost-comparison.php`：页头两段 muted 合并成一行（项目名 · 清单/测算/实际三层并列全部不含税 · 材料成本汇总 · 招标清单）；四节 subtitle 各缩到一句（「按专业一行两柱，同一金额轴；点专业名进该专业三价页」／「只列有测算成本或实际成本的专业」／「一个专业一行，收入与实际同轴」／四节只留标题）；删掉一节、二节的 `$barsNote` 长注释（含「测算柱短不等于成本低」那段）与三节图下的 `costcmp-note`（未接入说明 + 差额阶段性参考）；四节计数行只留 `N 个专业 · N 个材料 · 已挂材料的清单项 N 项`；删掉页尾那个结构本身就不合法的 `<section class="panel">`（孤立 muted「与 25 号《BOM 与成本_规则总纲》三向对比规则一致」+ 8 条口径 bullet + 多出来的 `</div></div>`）。② 单专业页 `views/cost-comparison-discipline.php`：页头改为 `项目：X · 回到清单成本对比`；图表下方那段「长柱按图上可见系列的最大金额缩放…」整段删除；明细表 subtitle 缩成 `N 个材料 · 差额正绿负红`；底部 5 条 bullet 口径说明（清单合价 / 测算成本 / 量差 / 实际净额 / 差额着色）整块删除。③ 复用组件 `views/_costcmp-bars.php` 顺势去掉已经没人用的 `$barsNote` 渲染分支与文件头注释里的该参数说明。④ 保留的只有功能性提示与操作入口：图例右侧「虚线是缺值占位…点图例可暂时划掉该系列」、`details` 汇总行里的列名清单、以及折叠在 `details` 内部的那条「测算成本挂在材料上，同一材料多条清单项重复显示同一个数」——前两条是操作说明、最后一条是唯一会读错数的反直觉点，且都在默认折叠区里、不占首屏。⑤ 口径本身没有丢：全部留在本文件 7.x 与 `FEATURES.md` 第 23 / 133 行、`README.md` 最近一轮改动。验证：`php -l` 三个视图通过、`<section>` 与 `</section>` 各 6 / 6 与 3 / 3 配对、`composer test` 24 个脚本全绿，1440 截图两页首屏只剩标题 + 图 + 折叠明细。

7.14 **全站差值统一「正绿负红」（2026-12-24）**：用户指「将所有页面中的差值，负数为红，正数为绿」。原先只有清单成本对比的「差额」列和两张指标卡着色，量差、清单进度页的偏差都是黑字。改法从「各页各写一套」改成「一套全局规则」：① `public/assets/app.css` 加两个 token `--diff-pos-text: #0b7a3b` / `--diff-neg-text: #c00000`（`body.theme-dark` 里 #4ade80 / #f87171），并加通用类 `.is-pos` / `.is-neg`——任何页面只要给数值套上这两个类就得到正确颜色，不需要再引入模块 CSS。② 视图层不再各写判断：`views/_costcmp-format.php` 新增 `$signedNumber($value, $decimals)`（纯数值差用，与 `$signedMoney` 共用 `$signClass` 的 ±0.0049 阈值，0 与缺值不着色），总表材料明细表的「量差」与单专业三价明细的「量差」都换成它。③ 清单进度页 `views/boq-progress.php` 的「偏差 +x% / −x%」按同一阈值（±0.049，因为值已四舍五入到 1 位）套 `.is-pos` / `.is-neg`；`public/boq-progress.js` 里滑块拖动后重算 `data-delta` 的那段同步改成 `innerHTML` 输出带类的 span，保证不刷新页面也立刻变色。④ 导出对齐：`CostComparisonService::disciplineExportSheets()` 的量差（H 列）与 `threePriceSheet()` 的量差（J 列）加入 `accentCells`，用同一个 `accentFor()`，页面与 Excel 一套语义；两张表的「口径」note 补「量差与差额都按正绿负红着色」。⑤ 单专业页明细表副标题的「差额正绿负红」改成「差值正绿负红」（现在管的不只差额）。⑥ 测试：`tests/cost_comparison_test.php` 加「总表量差为正标绿」「专业页量差为正标绿」「单专业导出 H 列有 up」「三价表 J 列有 up」；`tests/boq_progress_web_smoke_test.php` 加「进度偏差为负输出 `is-neg`（筒灯 30% 对目标 50%＝−20）」。实测真实数据：装饰页量差 10.62 绿 / −2.72 红 / 缺值灰色「—」，进度页同一屏里 +77.8 绿、−90.9 红，`composer test` 全绿（30 个 PASS 输出）。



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
