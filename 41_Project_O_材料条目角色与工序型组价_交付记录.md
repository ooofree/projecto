# Project O 材料条目角色与工序型组价 — 交付记录（41）

> 对应任务书：`40_Project_O_材料条目角色与工序型组价_Agent开发指南.md`
> 日期：2026-12-13
> 范围：`material-management`、`bom-costing`（只读核对 `estimates`、招标清单、实际成本）
> 数据库变更：**无新增迁移、无表结构修改**

---

## 1. 基线

| 项 | 值 |
|---|---|
| 仓库 | `/var/www/html/o`（WSL Ubuntu 24.04，工作区 `\\wsl.localhost\Ubuntu-24.04\var\www\html\o`） |
| 分支 / HEAD | `main` / `ef89e6f63622e9a3510ef18f637ed82c4bb432df`（2026-12-13 22:43 +0800，`更新进度`） |
| 工作区状态（交付当时） | 交付记录声称改动前已有 51 项未提交内容；该数字为当时快照，未保留逐项清单，不可作为本轮重复基线。审阅时实际重检为本次修改 8 个已跟踪文件，另新增角色类与交付/指南文档；原有改动未清理、未重置、未覆盖 |
| PHP / Composer | 8.3.26 / 2.7.1 |
| MySQL | 8.0.46-0ubuntu0.24.04.6（`project_o`，`ooofree`） |
| 39 号文档 | 已跟踪、未修改；其“已落地”结论按第 3 节逐项复核，不整单采信 |

## 2. 文档 / 代码 / 迁移 / 测试 差异表

| 文档描述（39 号） | 当前代码（改前核验） | 迁移与数据库 | 测试证据 |
|---|---|---|---|
| 材料页显示“组合父项 / 组成子件 / 工序型” | `views/materials.php` 按 `child_count>0 → assembly`、`parent_count>0 → child`、其余一律 `process`；**独立地砖/石材被判成工序型** | 无相关结构；`Materials` 无 `material_kind` 类字段 | 改前无测试覆盖 standalone |
| 送样候选取组成子件 | `ProjectMaterialService::sampleChoices()` 条件是 `sample_required='required' AND EXISTS(子件)`，独立实物材料与人工改回 required 的父项被隐藏 | — | 有候选/覆盖测试，但只覆盖子件与 exempt |
| 覆盖率同一口径 | `sampleCoverage()` 同样带 `EXISTS(子件)`，与候选一致但都错 | — | — |
| 服务端登记校验 | `requireSampleableMaterial()` 只判 `exempt`；**工序项（存量 required）可通过伪造 POST 登记** | — | 改前仅测 exempt 拒绝 |
| 工序型可进组价候选 | `CostingService::listAvailableMaterials()` 已按“无子件”放行独立条目，实际未区分实物/工序；无结构角色标签 | — | 有候选测试，但旧断言要求“无子件基本材料不进候选”（与 40 号规则冲突） |
| 纯子件不单独组价 | 列表层排除，但 `ensureCosting()` 只校验项目归属，直接 POST 可给子件建组价头 | 无 DB 约束阻止 | 无测试 |
| 工序项无组件行可算 | `RecalcEngine` 组件循环允许 0 行，`calc_status` 由“有价/缺价”派生，代码支持 | `cost_line_results` 唯一键含 `composition_id`，重算前 `clearResults()` | 改前无 0 组件用例 |

结论：39 号“已落地”只对了一部分——候选/覆盖率/校验三处是各自实现的，且角色展示把独立条目直接当工序；`listAvailableMaterials` 早已放开，但没有测试与文案支撑。

## 3. 分类审计闸门（TASK-01）

只读盘点 `project_o`（133 条材料 / 2 个项目）：

| 项目 | 分类 | 材料数 | 判定 |
|---|---|---|---|
| 1 | 装修材料 | 43 | 实物材料（含 21 条 `CP-*` “安装完成”父项，见下） |
| 1 | 机电材料 | 1 | 实物材料 |
| 1 | **非材料类** | **9** | **工序/措施项**：砖砌体拆除、金属门窗拆除、栏杆栏板拆除、消防栓移位、天棚龙骨饰面拆除、平面块料拆除、轻钢龙骨隔墙×2、砌块墙 |
| 2 | 装修材料 / 灯具 / 成品定制 / 整体产品 / 设备 | 80 | 实物材料或成品 |

校验结论：

1. `非材料类` 9 条**全部**无父子组成关系（`process_with_composition = 0`），与实物材料无交集；分类名与条目语义一致。
2. 该分类之外**没有**任何材料挂在 `非材料类`（`category_id=10` 的跨分类脏数据为 0）。
3. 误判方向已控制为“宁可漏判工序，不把实物判成工序”：分类未命中白名单时按实物材料处理，不因“没有子件”判工序。
4. 21 条 `CP-*`（“安装完成/铺贴/施工”）在结构上是组合父项、送样全部 `exempt`。它们是“安装工序”与“成品父项”的混合语义，本轮**不重新归类**（重分类需业务确认），只保证其结构角色与送样/组价行为不变。

映射实现：`MaterialItemRole::PROCESS_CATEGORY_NAMES = ['非材料类']`，同时匹配父分类（支持以后把工序分类做成二级）。白名单是唯一业务性质入口，新增分类必须复查存量并补测试。若后续需要更细粒度（例如区分“安装工序父项”），应按 40 号指南 5.3 单独提审批，不自行加字段。

## 4. 改动清单

| 文件 | 改动原因 |
|---|---|
| `modules/material-management/src/MaterialItemRole.php`（新增） | 结构角色（assembly/child/standalone）与业务性质（process/material/unknown）的唯一派生入口 |
| `modules/material-management/src/MaterialCatalogService.php` | 材料行统一走 `materialRows()`：补父分类名、结构计数强转、派生角色字段；顺带删除 `catalog()` 中 `return` 之后的死代码 |
| `modules/material-management/views/materials.php` | 徽章改为「组合父项 / 组成子件 / 独立条目」+ 工序/措施项业务性质徽章；筛选增加“独立条目”和“工序/措施项”；列头改「角色 / 送样」；补角色说明 |
| `public/assets/app.js` | 角色筛选同时支持结构角色与业务性质（`data-nature`） |
| `modules/material-management/src/ProjectMaterialService.php` | 新增 `sampleableCondition()`；候选、覆盖率、登记校验共用；登记校验增加工序项拒绝 |
| `modules/bom-costing/src/CostingService.php` | 候选注释按 40 号规则重写；`ensureCosting()` 拒绝纯组成子件（与候选同一口径） |
| `modules/bom-costing/views/costings.php` | 修正“基本材料不参与组价”的旧文案，说明工序项可直接用资源行组价 |
| `tests/material_management_test.php` | 更新两处角色文案断言；新增结构角色/业务性质/候选/覆盖率/登记同口径用例 |
| `tests/bom_costing_test.php` | 更新候选断言（独立实物材料进候选）；新增工序项无组件行组价全链路用例 |

迁移文件：**无新增**。未改 `Material_Compositions`、成本核心表、`Tender_Boq_Items`、`actual_cost_records`、权限与路由。

## 5. 送样规则（TASK-03）

统一条件（候选 / 覆盖率 / 服务端登记同一段 SQL）：

```
m.sample_required = 'required'
AND (本分类名 IS NULL OR 本分类名 NOT IN 白名单)
AND (父分类名 IS NULL OR 父分类名 NOT IN 白名单)
```

| 条目 | 结果 |
|---|---|
| 工序/措施项 | 不进入候选与覆盖率；`saveSample` 返回 422「该条目属于工序/措施项（非实物分类）」 |
| 独立实物材料 required | 进入候选与覆盖率（本轮新增能力） |
| 组成子件 required | 进入候选与覆盖率（保持） |
| 组合父项 | 默认 `exempt`（首条组成自动翻转，未改）；人工显式改回 `required` 时进入候选（不再被 `EXISTS(子件)` 无条件隐藏） |
| 任意 exempt | 不进入；登记拒绝（原 422 文案保留） |
| 未分类条目 | 业务性质 `unknown`，按 `sample_required` 处理，不猜成工序 |
| 历史样品绑定工序项 | 材料不变的编辑仍放行（既有“历史样品可维护”契约），改绑到工序项被拒 |

跨项目材料 ID 仍由 `requireProjectMaterial()` 先行 404，不泄露他项目对象。

## 6. 工序型组价全链路证据（TASK-04）

`CostingService::listAvailableMaterials()` 不再按“是否有子件”区分实物/工序，只排除：已有组价、已被挂为子件。`ensureCosting()` 对纯子件返回 422，避免页面隐藏但接口放行。

自动化证据（`tests/bom_costing_test.php` 新增段）：为无组成的材料建组价头 → `compositionsForParent() === []` → 保存 `labor` 资源行 → 重算提交 → `cost_line_results` 恰好 1 行且 `resource_line_id` 命中、数量=2 → `calc_status='complete'` → 重复重算后资源行/结果行各 1 条 → 机械类型引用人工目录 422 → 组价可确认。

未改动税率、利润、管理费、损耗、汇率、舍入与取价优先级；`cost_line_results` 的金额列仍留空（既有“公式未定稿”行为）。`resource_catalog` 现状：仅 3 条 `labor`，无 `mechanical`/`processing` 记录——本轮不伪造目录数据；工序项当前可用人工行组价，机械/加工目录需业务通过目录页维护（见第 9 节）。

## 7. 测试与验证

```
php -l modules/material-management/src/MaterialItemRole.php            OK
php -l modules/material-management/src/MaterialCatalogService.php      OK
php -l modules/material-management/src/ProjectMaterialService.php      OK
php -l modules/bom-costing/src/CostingService.php                      OK
php -l modules/material-management/views/materials.php                 OK
php -l modules/bom-costing/views/costings.php                          OK
node --check public/assets/app.js                                      OK
php tests/material_management_test.php                                 Material management tests passed.
php tests/bom_costing_test.php                                         BOM costing all tests passed.
php tests/bom_costing_web_smoke_test.php                               BOM costing web smoke passed.
php tests/layout_v21_smoke_test.php                                    Layout V2.1 smoke test passed.
composer test                                                          20 个测试脚本全部通过
```

真实 MySQL 8.0.46 只读验证（调用改后服务，未写库）：

```
P1 materials=53 roles={assembly:21, child:21, standalone:11, process:9, unknown:0}
   choices=23 coverage=23 process_in_choices=0 process_in_coverage=0 choice_vs_coverage_diff=0
   costing_candidates=30 includes_process=9
P2 materials=80 roles={assembly:20, child:18, standalone:42, process:0, unknown:0}
   choices=60 coverage=60 process_in_choices=0 process_in_coverage=0 choice_vs_coverage_diff=0
   costing_candidates=49 includes_process=0
```

即：两个项目的候选与覆盖率逐条一致；项目 1 的 9 条工序项（存量 `sample_required='required'`）不再出现在候选/覆盖率中，但可进入组价候选；项目 2 无工序分类，行为等价于“required 且非子件不排除”，未出现误判。

未在 MySQL 上执行写操作，未在生产库灌测试数据；组价写链路证据来自 SQLite 测试库（与生产 DDL 镜像）与代码路径核对。

## 8. 三条路径边界（未扩大）

- BOM 组价：仅单位工程量目标成本；工序项工程量仍可由招标清单父材料数量提供，本轮不新增换算。
- `estimates`：未改动，仍要求组成子件；未为工序项伪造子件。
- 招标清单：`Tender_Boq_Items.material_id` 单父材料、单位一致校验、数量基准均未改；`listAvailableMaterials` 不参与清单逻辑，回归通过（`material_management_test.php` 内清单用例全绿）。
- 实际成本：未扩展费用表，也未声称清单项级归集；父子材料共享组价时的粒度限制不变。

## 9. 未完成 / 待确认

1. **桌面截图未产出**：当前环境只能通过 WSL 启动站点，且生产库管理员登录需交互凭证；为避免使用伪造数据或改动账号，本轮以自动化渲染断言（材料页 `data-kind`/`data-nature`、角色徽章、筛选选项）替代截图。需要在有登录会话的机器上按以下路径补图：材料列表（父项/子件/独立/工序各一）→ 样品页候选与覆盖率 → 组价详情（工序项 0 组件 + 资源行）→ 招标清单挂接。
2. **资源目录缺机械/加工数据**：现仅 3 条人工目录。建议由业务在“成本目录”页新增机械、加工目录并维护项目成本价，再补一条机械行重算用例；不在本次混入数据初始化。
3. **`CP-*` 安装完成件的归类**：结构为父项、送样全 exempt，语义介于“成品”和“安装工序”之间。本轮不动；若业务要求把它们显式标为安装工序，需要新增业务性质来源（字段或专门分类），按 5.3 单独审批。
4. 白名单目前只含“非材料类”。新项目若使用别的工序分类名，该分类下的工序项会按实物材料处理（漏判方向，不会误伤实物）；需在新增分类时同步白名单并补测试。
5. **反向挂接约束已修复**：组价头已存在时，普通组成挂接及“一键建父项”挂接均拒绝以该材料为组成子件；组价创建端在材料行锁内复核组成关系，覆盖“先建组价、后挂接”与并发交错场景。修复已由 `bom_costing_test.php` 的反向挂接用例覆盖。
6. **工序措施送样显示已修复**：存量工序项即使数据库仍保留 `sample_required='required'`，材料目录派生值也统一显示“无需送样”；新建或编辑工序分类时强制持久化为 `exempt`。候选、覆盖率和登记校验继续按分类排除工序项。

## 10. 回滚

代码集中在 9 个文件，可按文件回退；无迁移、无数据回填，回滚不需要任何 SQL 修复：

```
git checkout -- modules/material-management/src/MaterialCatalogService.php \
  modules/material-management/src/ProjectMaterialService.php \
  modules/material-management/views/materials.php \
  modules/bom-costing/src/CostingService.php \
  modules/bom-costing/views/costings.php \
  public/assets/app.js tests/material_management_test.php tests/bom_costing_test.php
rm modules/material-management/src/MaterialItemRole.php
```

注意：仓库里改前就存在的 51 项未提交改动（多为行尾差异与 39/40 号文档）不属于本次范围，回滚时不要把 `git checkout .` 用在整仓上。

## 11. 审核与协作交付安排

| 角色 | 职责 | 状态 |
|---|---|---|
| 交付审查 | 核对 39/40/README/ARCHITECTURE/FEATURES、代码、迁移、测试与交付记录 | 已完成 |
| 材料主数据 | 维护分类/角色、送样候选、覆盖率、登记校验与反向挂接规则 | 待开发；送样标记沿用现有开关，登记侧继续强制拒绝工序项 |
| BOM 成本 | 复核组价候选、纯子件约束、资源行重算、重复重算与项目隔离 | 反向挂接修复已完成并通过模块测试 |
| QA / 回归 | 运行最小模块测试、完整 `composer test`、补反向挂接及并发边界用例 | 完整基线与网页烟测已通过；反向挂接用例已覆盖 |
| 业务确认 | 确认面层/机电成品送样标记与工序登记口径；审批数据回填、目录初始化及资源分类 | D1/D2 已确认；反向挂接约束已落地 |