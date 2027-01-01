<?php
declare(strict_types=1);

// Web 入口冒烟：经真实 Application 路由渲染 BOM 组价/目录/实际费用三个 GET 页面。
// 内存 SQLite 底座镜像关键表结构；不连生产库。
use ProjectO\Application;
use ProjectO\Plugin\PluginRegistry;

require dirname(__DIR__) . '/vendor/autoload.php';

ob_start();

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');

$db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY, project_name TEXT, start_date TEXT, end_date TEXT, status TEXT)');
$db->exec('CREATE TABLE project_foundation_archive_records (archive_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER, project_id INTEGER)');
$db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT, country_code TEXT, is_active INTEGER, timezone TEXT, theme TEXT)');
$db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY, role_name TEXT)');
$db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, permission_name TEXT UNIQUE, display_name TEXT, description TEXT, module TEXT)');
$db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
$db->exec('CREATE TABLE Plugin_States (plugin_id TEXT PRIMARY KEY, is_enabled INTEGER)');
$db->exec('CREATE TABLE ProjectO_Migrations (migration TEXT PRIMARY KEY, applied_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO ProjectO_Migrations (migration) VALUES ('bom.costing/202612140002_unify_auxiliary_catalog.sql')");
$db->exec('CREATE TABLE System_Settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, updated_by INTEGER, updated_at TEXT)');
$db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, project_id INTEGER, entity_type TEXT, entity_id INTEGER, action TEXT, details TEXT)');
$db->exec('CREATE TABLE Buildings (building_id INTEGER PRIMARY KEY, project_id INTEGER, building_number TEXT, building_name TEXT)');
// 组价详情要对照甲方清单特征：清单项直接持有父材料（material_id），不设映射表。
$db->exec('CREATE TABLE Disciplines (discipline_code TEXT PRIMARY KEY, discipline_name TEXT NOT NULL, display_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE Tender_Boq_Items (boq_item_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, unit_project_id INTEGER, discipline_code TEXT, group_path TEXT, seq_no INTEGER NOT NULL, item_code TEXT NOT NULL, code_norm TEXT NOT NULL, item_name TEXT NOT NULL, work_desc TEXT, unit TEXT NOT NULL, quantity NUMERIC NOT NULL, unit_price NUMERIC NOT NULL, remark TEXT, source_row INTEGER, import_batch TEXT, material_id INTEGER, building_id INTEGER, floor_id INTEGER, room_id INTEGER)');
$db->exec('CREATE TABLE Material_Categories (category_id INTEGER PRIMARY KEY AUTOINCREMENT, category_name TEXT NOT NULL, parent_category_id INTEGER, sort_order INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE Materials (material_id INTEGER PRIMARY KEY, project_id INTEGER, material_code TEXT, material_name TEXT NOT NULL, unit TEXT NOT NULL, category_id INTEGER, default_quotation_id INTEGER, UNIQUE(project_id, material_code))');
$db->exec('CREATE TABLE Material_Compositions (composition_id INTEGER PRIMARY KEY, project_id INTEGER, parent_material_id INTEGER, child_material_id INTEGER, quantity NUMERIC NOT NULL, loss_rate NUMERIC NOT NULL DEFAULT 0, UNIQUE(project_id, parent_material_id, child_material_id), UNIQUE(project_id, composition_id))');
$db->exec('CREATE TABLE Auxiliary_Materials (aux_id INTEGER PRIMARY KEY, aux_name TEXT NOT NULL, unit TEXT NOT NULL, description TEXT, created_by INTEGER, updated_by INTEGER, UNIQUE(aux_name))');
$db->exec('CREATE TABLE Material_Quotations (quotation_id INTEGER PRIMARY KEY, project_id INTEGER, supplier_material_id INTEGER, material_id INTEGER, purchase_unit_price NUMERIC NOT NULL, quotation_date TEXT, currency_code TEXT, confirmed_tax_rate NUMERIC NOT NULL DEFAULT 0, version INTEGER NOT NULL DEFAULT 1, valid_from TEXT, valid_to TEXT, status TEXT, tax_status TEXT, pricing_unit TEXT, UNIQUE(project_id, quotation_id))');
$db->exec('CREATE TABLE resource_catalog (catalog_id INTEGER PRIMARY KEY, catalog_type TEXT, name TEXT NOT NULL, unit TEXT NOT NULL, description TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT, UNIQUE(catalog_type, name))');
$db->exec('CREATE TABLE shared_cost_baselines (baseline_id INTEGER PRIMARY KEY, aux_id INTEGER, catalog_id INTEGER, target_key TEXT UNIQUE, unit_price NUMERIC NOT NULL, currency_code TEXT, pricing_unit TEXT, valid_from TEXT, valid_to TEXT, status TEXT, created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT, CHECK((aux_id IS NOT NULL AND catalog_id IS NULL) OR (aux_id IS NULL AND catalog_id IS NOT NULL)))');
$db->exec('CREATE TABLE project_cost_prices (price_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, aux_id INTEGER, catalog_id INTEGER, unit_price NUMERIC NOT NULL, currency_code TEXT, pricing_unit TEXT, valid_from TEXT, valid_to TEXT, status TEXT, created_by INTEGER, UNIQUE(project_id, price_id))');
$db->exec('CREATE TABLE bom_costings (costing_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, parent_material_id INTEGER NOT NULL, status TEXT, calc_status TEXT, version BIGINT NOT NULL DEFAULT 0, confirmed_by INTEGER, confirmed_at TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT, UNIQUE(project_id, parent_material_id), UNIQUE(project_id, costing_id))');
$db->exec('CREATE TABLE bom_costing_resources (resource_line_id INTEGER PRIMARY KEY, costing_id INTEGER, project_id INTEGER, resource_type TEXT, aux_id INTEGER, catalog_id INTEGER, material_id INTEGER, resource_key TEXT, quantity NUMERIC NOT NULL, UNIQUE(project_id, resource_line_id))');
$db->exec('CREATE TABLE cost_line_results (result_id INTEGER PRIMARY KEY, costing_id INTEGER, project_id INTEGER, composition_id INTEGER, resource_line_id INTEGER, quantity NUMERIC NOT NULL, unit_price NUMERIC NOT NULL, currency_code TEXT, pricing_unit TEXT, quotation_id INTEGER, project_cost_price_id INTEGER, shared_cost_baseline_id INTEGER, manual_price NUMERIC, manual_confirmed_by INTEGER, source_tax_status TEXT, mgmt_rate NUMERIC, profit_rate NUMERIC, tax_rate NUMERIC, trans_rate NUMERIC, ins_rate NUMERIC, subtotal NUMERIC, mgmt_amount NUMERIC, profit_amount NUMERIC, tax_amount NUMERIC, comprehensive NUMERIC, formula_version TEXT, rounding_spec_version TEXT, calculated_at TEXT, calculated_by INTEGER, UNIQUE(project_id, result_id), UNIQUE(costing_id, composition_id), UNIQUE(costing_id, resource_line_id))');
$db->exec('CREATE TABLE cost_settings (setting_id INTEGER PRIMARY KEY, project_id INTEGER, scope_type TEXT, building_id INTEGER, building_key TEXT, mgmt_rate NUMERIC DEFAULT 0, profit_rate NUMERIC DEFAULT 0, tax_rate NUMERIC DEFAULT 0, trans_rate NUMERIC DEFAULT 0, ins_rate NUMERIC DEFAULT 0, UNIQUE(project_id, building_key))');
$db->exec('CREATE TABLE actual_cost_records (record_id INTEGER PRIMARY KEY, project_id INTEGER, building_id INTEGER, cost_category TEXT, material_id INTEGER, aux_id INTEGER, catalog_id INTEGER, cost_object_key TEXT, description TEXT, quantity NUMERIC, unit TEXT, unit_price NUMERIC, amount NUMERIC NOT NULL, record_type TEXT, reversal_of_record_id INTEGER, adjustment_of_record_id INTEGER, currency_code TEXT, tax_status TEXT, occurred_at TEXT, recorded_by INTEGER, UNIQUE(project_id, record_id))');
$db->exec('CREATE TABLE actual_cost_allocations (allocation_id INTEGER PRIMARY KEY, project_id INTEGER, record_id INTEGER, costing_id INTEGER, allocated_amount NUMERIC NOT NULL, allocated_by INTEGER, UNIQUE(record_id, costing_id))');

$db->exec("INSERT INTO Projects (project_id, project_name, status) VALUES (1, '测试项目', 'planning')");
$db->exec("INSERT INTO Users (user_id, username, password_hash, country_code, is_active) VALUES (1, 'admin', 'hash', 'CN', 1)");
$db->exec("INSERT INTO Roles (role_id, role_name) VALUES (1, 'administrator')");
$db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES (1, 1)');
$db->exec("INSERT INTO System_Settings (setting_key, setting_value) VALUES ('theme','light'),('language','zh-CN'),('default_country_code','CN'),('default_currency_code','CNY'),('timezone','Asia/Shanghai')");

// 注册全部插件权限并授予角色 1（含 core 的 view_projects）。
$registry = new PluginRegistry($db, dirname(__DIR__) . '/modules');
if (!isset($registry->migrations()['labor.actuals/202612150002_labor_actual_entry_only.sql'])) {
    throw new RuntimeException('劳务录入迁移必须由插件清单发现并进入安装器待执行列表。');
}
$permIns = $db->prepare('INSERT INTO Permissions (permission_name, display_name, description, module) VALUES (:n, :d, :desc, :m)');
$roleIns = $db->prepare('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, :pid)');
$granted = [];
foreach ($registry->permissions() as $p) {
    $permIns->execute(['n' => $p['name'], 'd' => $p['display_name'], 'desc' => $p['description'] ?? '', 'm' => $p['module'] ?? '']);
    $roleIns->execute(['pid' => (int) $db->lastInsertId()]);
    $granted[] = $p['name'];
}
if (!in_array('view_projects', $granted, true)) {
    $permIns->execute(['n' => 'view_projects', 'd' => '查看项目', 'desc' => '', 'm' => 'project.foundation']);
    $roleIns->execute(['pid' => (int) $db->lastInsertId()]);
}

$_SESSION = ['user_id' => 1, 'username' => 'admin', 'active_project_id' => 1, 'csrf_token' => 'web-smoke-token'];

function renderPage(PDO $db, string $page, array $params = []): string
{
    $_GET = ['page' => $page] + $params;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    (new Application($db))->run();
    return (string) ob_get_clean();
}

function submitAction(PDO $db, string $page, array $input): string
{
    $_GET = ['page' => $page];
    $_POST = ['csrf_token' => $_SESSION['csrf_token']] + $input;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    (new Application($db))->run();
    return (string) ob_get_clean();
}

$pages = [
    'costings' => 'BOM 组价',
    'cost-prices' => '项目成本价',
    'cost-baselines' => '共享成本基准价',
    'cost-catalog' => '资源目录',
    'actual-costs' => '实际费用',
    'auxiliary-materials' => '共享辅材目录',
];
foreach ($pages as $page => $heading) {
    $html = renderPage($db, $page);
    if (str_contains($html, '没有访问权限') || str_contains($html, '页面不存在')) {
        throw new RuntimeException("页面 $page 被权限/不存在拦截，未正常渲染。");
    }
    if (!str_contains($html, $heading)) {
        throw new RuntimeException("页面 {$page} 缺少标题「{$heading}」。");
    }
    // 布局外壳必须存在：顶栏/侧边栏由 layout.php 输出；裸片段不视为正常页面。
    if (!str_contains($html, 'app-sidebar') || !str_contains($html, '<html')) {
        throw new RuntimeException("页面 $page 未套全局布局（缺侧边栏/HTML 外壳）。");
    }
    echo 'PASS  GET ' . $page . ' 渲染正常（' . $heading . "，布局完整）\n";
}

$actualCostsHtml = renderPage($db, 'actual-costs');
$actualCostsNav = [];
preg_match('/<nav class="module-nav".*?<\/nav>/s', $actualCostsHtml, $actualCostsNav);
if (
    !isset($actualCostsNav[0])
    || !str_contains($actualCostsNav[0], '?page=actual-costs" aria-current="page"')
    || str_contains($actualCostsNav[0], '?page=costings')
    || str_contains($actualCostsNav[0], '?page=cost-prices')
) {
    throw new RuntimeException('实际费用必须独立成一个业务区：顶栏只列实际费用，不得混入 BOM 组价入口。');
}
echo "PASS  实际费用独立于 BOM 顶栏导航\n";

$costPricesHtml = renderPage($db, 'cost-prices');
if (!str_contains($costPricesHtml, '无需逐项目映射') || str_contains($costPricesHtml, '辅材共享映射')) {
    throw new RuntimeException('项目成本价页未体现辅材直接引用共享目录。');
}
if (str_contains($costPricesHtml, 'name="pricing_unit"') || str_contains($costPricesHtml, '计价单位')) {
    throw new RuntimeException('项目成本价页不得允许手工输入或重复显示目录单位。');
}
if (!str_contains($costPricesHtml, '单位自动引用所选辅材的目录单位')) {
    throw new RuntimeException('项目成本价页应说明辅材单位自动继承规则。');
}
$baselineHtml = renderPage($db, 'cost-baselines');
foreach (['辅材直接引用材料管理中的共享目录', '辅材基准价', '资源目录基准价'] as $needle) {
    if (!str_contains($baselineHtml, $needle)) {
        throw new RuntimeException("共享基准价页缺少「{$needle}」。");
    }
}
if (str_contains($baselineHtml, 'name="pricing_unit"') || str_contains($baselineHtml, '计价单位')) {
    throw new RuntimeException('共享基准价页不得允许手工输入或重复显示目录单位。');
}
foreach (['单位自动引用所选辅材的目录单位', '单位自动引用所选资源目录项的单位'] as $needle) {
    if (!str_contains($baselineHtml, $needle)) {
        throw new RuntimeException("共享基准价页缺少单位继承说明「{$needle}」。");
    }
}
echo "PASS  共享基准价与辅材直接引用 UI 渲染正常\n";

$permissionLookup = $db->prepare('SELECT permission_id FROM Permissions WHERE permission_name = :name');
$permissionLookup->execute(['name' => 'view_auxiliary_catalog']);
$viewAuxiliaryPermissionId = (int) $permissionLookup->fetchColumn();
$rolePermissionDelete = $db->prepare('DELETE FROM Role_Permissions WHERE role_id = 1 AND permission_id = :id');
$rolePermissionInsert = $db->prepare('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, :id)');
$rolePermissionDelete->execute(['id' => $viewAuxiliaryPermissionId]);
http_response_code(200);
$deniedAuxiliaryPage = renderPage($db, 'auxiliary-materials');
if (http_response_code() !== 403 || !str_contains($deniedAuxiliaryPage, '您没有权限')) {
    throw new RuntimeException('共享辅材目录必须由 view_auxiliary_catalog 服务端授权。');
}
$rolePermissionInsert->execute(['id' => $viewAuxiliaryPermissionId]);

$permissionLookup->execute(['name' => 'manage_auxiliary_catalog']);
$manageAuxiliaryPermissionId = (int) $permissionLookup->fetchColumn();
$rolePermissionDelete->execute(['id' => $manageAuxiliaryPermissionId]);
http_response_code(200);
$readOnlyAuxiliaryPage = renderPage($db, 'auxiliary-materials');
if (str_contains($readOnlyAuxiliaryPage, 'material.auxiliary.save')) {
    throw new RuntimeException('缺少 manage_auxiliary_catalog 时不得渲染辅材写入表单。');
}
http_response_code(200);
$deniedAuxiliaryWrite = submitAction($db, 'auxiliary-materials', [
    'action' => 'material.auxiliary.save',
    'aux_name' => '未授权辅材',
    'unit' => 'm',
]);
if (http_response_code() !== 403 || !str_contains($deniedAuxiliaryWrite, '您没有权限')) {
    throw new RuntimeException('辅材目录写入必须由 manage_auxiliary_catalog 服务端授权。');
}
$rolePermissionInsert->execute(['id' => $manageAuxiliaryPermissionId]);
echo "PASS  共享辅材目录读写权限由服务端分别校验\n";

// 资源目录编辑：每行带「编辑」按钮与预填对话框，提交 catalog_id 复用 cost.catalog.save 更新。
$db->exec("INSERT INTO resource_catalog (catalog_id, catalog_type, name, unit, description) VALUES (301, 'labor', '木工台班', '台班', '模板支设')");
$catalogHtml = renderPage($db, 'cost-catalog');
foreach ([
    'data-dialog-open="catalog-edit-301"',
    'id="catalog-edit-301"',
    'name="catalog_id" value="301"',
    'value="木工台班"',
    'value="台班"',
    '<option value="labor" selected>人工</option>',
    '>保存更改<',
] as $needle) {
    if (!str_contains($catalogHtml, $needle)) {
        throw new RuntimeException("资源目录行编辑缺少「{$needle}」。");
    }
}
echo "PASS  GET cost-catalog 行内编辑按钮与预填对话框渲染正常\n";

// 右栏成本预览冒烟：造一份“材料组成”组价，验证选中后真的渲染出环形占比图、
// 成本汇总（含占比）与成本明细，而不是只有空状态。
$db->exec("INSERT INTO Material_Categories (category_id, category_name, sort_order) VALUES (1, '灯具', 10)");
$db->exec("INSERT INTO Materials (material_id, project_id, material_code, material_name, unit, category_id) VALUES
    (1, 1, 'DG-001', '筒灯', '套', 1), (2, 1, 'PZ-001', '灯珠', '个', 1)");
// 4 是已维护组成的定制项（可组价），5 是它的基本材料子件（不进父材料候选）。
$db->exec("INSERT INTO Materials (material_id, project_id, material_code, material_name, unit, category_id) VALUES
    (4, 1, 'DG-002', '灯箱', '个', 1), (5, 1, 'DG-003', '灯布', '个', 1)");
$db->exec('INSERT INTO Material_Compositions (composition_id, project_id, parent_material_id, child_material_id, quantity) VALUES (1, 1, 1, 2, 3), (2, 1, 4, 5, 1)');
$db->exec("INSERT INTO bom_costings (costing_id, project_id, parent_material_id, status, calc_status, version) VALUES (1, 1, 1, 'draft', 'complete', 1)");
// 父材料 1（筒灯）在甲方清单里挂一条清单项，供组价详情页展示项目特征描述。
$db->exec("INSERT INTO Disciplines (discipline_code, discipline_name, display_order) VALUES ('elec', '电气', 1)");
$db->exec("INSERT INTO Tender_Boq_Items (boq_item_id, project_id, discipline_code, group_path, seq_no, item_code, code_norm, item_name, work_desc, unit, quantity, unit_price, material_id)
    VALUES (1, 1, 'elec', '一层/灯具', 12, '030412001001', '030412001001', '普通灯具', '1.名称：嵌入式筒灯' || char(10) || '2.规格：Φ75 9W 4000K', '套', 24, 88.5, 1)");
$db->exec("INSERT INTO cost_line_results (result_id, costing_id, project_id, composition_id, resource_line_id, quantity, unit_price, currency_code, pricing_unit, manual_price, source_tax_status)
    VALUES (1, 1, 1, 1, NULL, 3, 12.5, 'CNY', '个', 12.5, 'taxable')");

$previewHtml = renderPage($db, 'costings', ['costing_id' => 1]);
foreach (['cost-donut', '材料组成', '37.50', '100.00%', '成本明细'] as $needle) {
    if (!str_contains($previewHtml, $needle)) {
        throw new RuntimeException("组价列表右栏成本预览缺少「{$needle}」。");
    }
}
echo "PASS  GET costings?costing_id=1 右栏成本预览（环形图 + 汇总 + 明细）渲染正常\n";

// 新建组价的父材料必须挂共享搜索选择器：data-combo 外壳 + 文本搜索输入，
// 原生 select 仍以 name="material_id" 提交。旧实现只有裸 select。
foreach (['data-combo', 'data-combo-input', 'name="material_id"'] as $needle) {
    if (!str_contains($previewHtml, $needle)) {
        throw new RuntimeException("新建组价的父材料缺少搜索选择器「{$needle}」。");
    }
}
// 父材料候选只含定制项：灯箱（有组成）在，基本材料灯布（无子件）不在。
if (!str_contains($previewHtml, '灯箱')) {
    throw new RuntimeException('已维护组成的定制项应出现在新建组价候选。');
}
if (str_contains($previewHtml, '灯布')) {
    throw new RuntimeException('没有组成子件的基本材料不应出现在父材料候选。');
}
echo "PASS  新建组价的父材料选择带搜索组件\n";

// 追加一个尚未进入组成的材料，使「添加子材料」对话框渲染出候选下拉。
$db->exec("INSERT INTO Materials (material_id, project_id, material_code, material_name, unit, category_id) VALUES (3, 1, 'PZ-002', '灯罩', '个', 1)");

$detailHtml = renderPage($db, 'costing-detail', ['costing_id' => 1]);
if (!str_contains($detailHtml, '成本预览') || !str_contains($detailHtml, '成本项小计占比')) {
    throw new RuntimeException('组价详情页缺少成本预览区块。');
}
// 甲方清单特征要能看到：父材料挂接的清单项与项目特征描述（对照组价的依据）。
foreach (['关联清单特征', '普通灯具', '030412001001', '嵌入式筒灯', 'Φ75 9W 4000K'] as $needle) {
    if (!str_contains($detailHtml, $needle)) {
        throw new RuntimeException("组价详情页缺少关联清单特征「{$needle}」。");
    }
}
// 材料名走页内吸顶（.page-heading），不再塞进全局顶栏。
if (str_contains($detailHtml, 'topbar-context')) {
    throw new RuntimeException('材料名不应再挂到全局顶栏上。');
}
if (!preg_match('/<section class="page-heading">.*?<h1>/s', $detailHtml)) {
    throw new RuntimeException('组价详情页缺少页内标题（材料名吸顶靠它）。');
}
foreach (['data-combo', 'data-combo-input', 'name="child_material_id"'] as $needle) {
    if (!str_contains($detailHtml, $needle)) {
        throw new RuntimeException("添加子材料对话框缺少搜索选择器「{$needle}」。");
    }
}
// 损耗率必须在组价页就能改（2026-12-23）：行内输入挂到批量保存表单，另有只读实际用量列。
foreach (['name="comp_loss[', 'data-cost-loss', 'data-cost-effective', 'name="loss_rate"'] as $needle) {
    if (!str_contains($detailHtml, $needle)) {
        throw new RuntimeException("组价详情页缺少损耗率可编辑控件「{$needle}」。");
    }
}
echo "PASS  GET costing-detail 详情页带成本预览区块\n";
echo "PASS  添加子材料对话框带搜索组件\n";
echo "PASS  组成行内可编辑损耗率并展示实际用量\n";

$db->exec("DELETE FROM ProjectO_Migrations WHERE migration = 'bom.costing/202612140002_unify_auxiliary_catalog.sql'");
http_response_code(200);
$unmigratedPricesHtml = renderPage($db, 'cost-prices');
if (
    http_response_code() !== 503
    || !str_contains($unmigratedPricesHtml, '辅材目录与共享基准价数据库升级尚未应用')
    || str_contains($unmigratedPricesHtml, '系统发生错误')
) {
    throw new RuntimeException('未应用迁移时成本价页应显示明确升级指引，而非泛化 SQL 错误。');
}
echo "PASS  未应用辅材目录迁移时返回明确升级提示\n";

http_response_code(200);
$unmigratedLaborHtml = renderPage($db, 'labor-actuals');
if (
    http_response_code() !== 503
    || !str_contains($unmigratedLaborHtml, '每日劳务录入数据库迁移尚未应用')
    || str_contains($unmigratedLaborHtml, '系统发生错误')
) {
    throw new RuntimeException('未应用劳务实耗迁移时应显示明确升级指引，而非泛化数据库错误。');
}
echo "PASS  未应用每日劳务迁移时返回明确升级提示\n";

echo "BOM costing web smoke passed.\n";
ob_end_flush();
