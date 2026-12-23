<?php
declare(strict_types=1);

// Web 冒烟：经真实 Application 路由渲染「清单进度驱动器」并走一遍保存 / 排期 / 导出 / 备份。
// 内存 SQLite 镜像关键表结构，不连生产库。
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
$db->exec('CREATE TABLE project_foundation_archive_records (archive_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER, project_id INTEGER, archived_by INTEGER, archived_at TEXT, UNIQUE(entity_type, entity_id))');
$db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT, display_name TEXT, country_code TEXT, is_active INTEGER, timezone TEXT, theme TEXT)');
$db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY, role_name TEXT)');
$db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, permission_name TEXT UNIQUE, display_name TEXT, description TEXT, module TEXT)');
$db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
$db->exec('CREATE TABLE Plugin_States (plugin_id TEXT PRIMARY KEY, is_enabled INTEGER)');
$db->exec('CREATE TABLE ProjectO_Migrations (migration TEXT PRIMARY KEY, applied_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE System_Settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, updated_by INTEGER, updated_at TEXT)');
$db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, project_id INTEGER, entity_type TEXT, entity_id INTEGER, action TEXT, details TEXT, ip_address TEXT, user_agent TEXT)');
$db->exec('CREATE TABLE Buildings (building_id INTEGER PRIMARY KEY, project_id INTEGER, building_number TEXT, building_name TEXT)');
$db->exec('CREATE TABLE Floors (floor_id INTEGER PRIMARY KEY, building_id INTEGER, project_id INTEGER, floor_number TEXT, floor_name TEXT)');
$db->exec('CREATE TABLE Building_Floors (floor_id INTEGER PRIMARY KEY, building_id INTEGER, floor_number TEXT, floor_name TEXT)');
$db->exec('CREATE TABLE Rooms (room_id INTEGER PRIMARY KEY, floor_id INTEGER, room_number TEXT)');
$db->exec('CREATE TABLE Material_Categories (category_id INTEGER PRIMARY KEY AUTOINCREMENT, category_name TEXT NOT NULL, parent_category_id INTEGER, sort_order INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE Materials (material_id INTEGER PRIMARY KEY, project_id INTEGER, material_code TEXT, material_name TEXT NOT NULL, unit TEXT NOT NULL, category_id INTEGER, default_quotation_id INTEGER, UNIQUE(project_id, material_code))');
$db->exec('CREATE TABLE Material_Compositions (composition_id INTEGER PRIMARY KEY, project_id INTEGER, parent_material_id INTEGER, child_material_id INTEGER, quantity NUMERIC NOT NULL, loss_rate NUMERIC NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE Disciplines (discipline_code TEXT PRIMARY KEY, discipline_name TEXT NOT NULL, display_order INTEGER NOT NULL DEFAULT 500, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE Tender_Boq_Items (
    boq_item_id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    discipline_code TEXT NOT NULL,
    group_path TEXT,
    seq_no INTEGER NOT NULL,
    item_code TEXT NOT NULL,
    item_name TEXT NOT NULL,
    work_desc TEXT,
    unit TEXT,
    quantity REAL NOT NULL DEFAULT 0,
    unit_price REAL NOT NULL DEFAULT 0,
    material_id INTEGER,
    remark TEXT,
    source_row INTEGER,
    batch TEXT,
    code_norm TEXT,
    building_id INTEGER,
    floor_id INTEGER,
    room_id INTEGER
)');
$db->exec('CREATE TABLE Tender_Boq_Progress (
    progress_id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    boq_item_id INTEGER NOT NULL UNIQUE,
    percent REAL NOT NULL DEFAULT 0,
    planned_start_date TEXT,
    planned_end_date TEXT,
    note TEXT,
    updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec('CREATE TABLE project_closeout_items (item_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, material_id INTEGER, status TEXT)');

$db->exec("INSERT INTO Projects (project_id, project_name, start_date, end_date, status) VALUES (1, '冒烟项目', '2026-01-01', '2026-12-31', 'ongoing')");
$db->exec("INSERT INTO Users (user_id, username, password_hash, display_name, country_code, is_active) VALUES (1, 'admin', 'hash', '管理员', 'CN', 1)");
$db->exec("INSERT INTO Roles (role_id, role_name) VALUES (1, 'administrator')");
$db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES (1, 1)');
$db->exec("INSERT INTO System_Settings (setting_key, setting_value) VALUES ('theme','light'),('language','zh-CN'),('default_country_code','CN'),('default_currency_code','CNY'),('timezone','Asia/Shanghai')");

$registry = new PluginRegistry($db, dirname(__DIR__) . '/modules');
$permIns = $db->prepare('INSERT INTO Permissions (permission_name, display_name, description, module) VALUES (:n, :d, :desc, :m)');
$roleIns = $db->prepare('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, :pid)');
$granted = [];
foreach ($registry->permissions() as $permission) {
    $permIns->execute([
        'n' => $permission['name'],
        'd' => $permission['display_name'],
        'desc' => $permission['description'] ?? '',
        'm' => $permission['module'] ?? '',
    ]);
    $roleIns->execute(['pid' => (int) $db->lastInsertId()]);
    $granted[] = $permission['name'];
}
if (!in_array('view_projects', $granted, true)) {
    $permIns->execute(['n' => 'view_projects', 'd' => '查看项目', 'desc' => '', 'm' => 'project.foundation']);
    $roleIns->execute(['pid' => (int) $db->lastInsertId()]);
}

$db->exec("INSERT INTO Disciplines (discipline_code, discipline_name, display_order) VALUES
    ('decor', '装饰', 1), ('elec', '电气', 4)");
$today = date('Y-m-d');
$start = date('Y-m-d', strtotime('-10 days'));
$end = date('Y-m-d', strtotime('+10 days'));
$db->exec("INSERT INTO Tender_Boq_Items (project_id, discipline_code, group_path, seq_no, item_code, item_name, unit, quantity, unit_price, material_id) VALUES
    (1, 'decor', '墙面工程', 1, 'A-01', '墙面腻子', 'm2', 100, 100, NULL),
    (1, 'decor', '墙面工程', 2, 'A-02', '墙面乳胶漆', 'm2', 100, 300, NULL),
    (1, 'decor', NULL, 3, 'A-03', '踢脚线', 'm', 50, 20, NULL),
    (1, 'elec', '电气系统-照明', 4, 'B-01', '筒灯', '个', 10, 50, 88)");
$db->exec("INSERT INTO Tender_Boq_Progress (project_id, boq_item_id, percent, planned_start_date, planned_end_date) VALUES
    (1, 1, 100, NULL, NULL),
    (1, 2, 50, NULL, NULL),
    (1, 4, 30, '{$start}', '{$end}')");
$db->exec("INSERT INTO project_closeout_items (project_id, material_id, status) VALUES (1, 88, 'closed')");

$_SESSION = ['user_id' => 1, 'username' => 'admin', 'active_project_id' => 1, 'csrf_token' => 'boq-progress-token'];

function boqSmokeRender(PDO $db, string $page, array $params = []): string
{
    $_GET = ['page' => $page] + $params;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    http_response_code(200);
    ob_start();
    (new Application($db))->run();

    return (string) ob_get_clean();
}

function boqSmokeSubmit(PDO $db, string $page, array $input, array $files = []): string
{
    $_GET = ['page' => $page];
    $_POST = ['csrf_token' => $_SESSION['csrf_token']] + $input;
    $_FILES = $files;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    http_response_code(200);
    ob_start();
    (new Application($db))->run();

    return (string) ob_get_clean();
}

function boqSmokeCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// ---- GET：页面正常渲染，双口径与分组卡片都在 ----
$html = boqSmokeRender($db, 'boq-progress');
boqSmokeCheck(!str_contains($html, '没有访问权限') && !str_contains($html, '页面不存在'), '清单进度页被权限或路由拦截。');
foreach (['清单进度驱动器', '金额加权', '按项完成度', 'boqprog-group', '墙面工程', '未分组', '消项'] as $needle) {
    boqSmokeCheck(str_contains($html, $needle), '页面缺少「' . $needle . '」。');
}
boqSmokeCheck(str_contains($html, 'app-sidebar') && str_contains($html, '<html'), '页面未套全局布局。');
boqSmokeCheck(str_contains($html, '?page=boq-progress'), '页内导航应包含清单进度入口。');
// 偏差是差值：落后计划为负数必须标红、按正绿负红同一套（筒灯 30% 对目标 50%＝−20）。
boqSmokeCheck(str_contains($html, '偏差 <span class="is-neg">-20.0</span>'), '进度偏差为负应输出 is-neg 红字。');
echo "PASS  GET boq-progress 渲染正常（双口径 + 分组卡 + 布局）\n";

// ---- 入口：招标清单页的互链（招清单页依赖 BOM 全量 schema，这里只校验视图里的入口） ----
$tenderView = (string) file_get_contents(dirname(__DIR__) . '/modules/material-management/views/tender-boq.php');
boqSmokeCheck(str_contains($tenderView, '?page=boq-progress'), '招标清单视图应保留清单进度入口。');
echo "PASS  招标清单页保留清单进度入口\n";

// ---- POST：单条保存（async JSON） ----
$json = boqSmokeSubmit($db, 'boq-progress', [
    'action' => 'material.tender.boq.progress',
    'async' => '1',
    'boq_item_id' => 2,
    'percent' => 80,
    'planned_start_date' => $start,
    'planned_end_date' => $end,
    'note' => '冒烟保存',
]);
$payload = json_decode($json, true);
boqSmokeCheck(is_array($payload) && ($payload['ok'] ?? false) === true, '单条保存应返回 ok=true 的 JSON，实际：' . mb_substr($json, 0, 200));
boqSmokeCheck((float) $payload['item']['percent'] === 80.0, '保存后完成度应为 80。');
boqSmokeCheck(($payload['item']['note'] ?? '') === '冒烟保存', '备注应写入。');
boqSmokeCheck(isset($payload['stats']['overall']['wavg'], $payload['stats']['groups']), '应回传重算好的双口径统计。');
$row = $db->query('SELECT percent, note FROM Tender_Boq_Progress WHERE boq_item_id = 2')->fetch();
boqSmokeCheck((float) $row['percent'] === 80.0, '完成度应落库。');
echo "PASS  POST 单条保存（async）落库并回传统计\n";

// ---- POST：越权校验（缺 edit_tender_list 时拒绝写入） ----
$permLookup = $db->prepare('SELECT permission_id FROM Permissions WHERE permission_name = :name');
$permLookup->execute(['name' => 'edit_tender_list']);
$editPermissionId = (int) $permLookup->fetchColumn();
$db->prepare('DELETE FROM Role_Permissions WHERE role_id = 1 AND permission_id = :id')->execute(['id' => $editPermissionId]);
$denied = boqSmokeSubmit($db, 'boq-progress', [
    'action' => 'material.tender.boq.progress',
    'async' => '1',
    'boq_item_id' => 2,
    'percent' => 15,
]);
boqSmokeCheck(http_response_code() === 403 || str_contains($denied, '权限'), '缺少 edit_tender_list 时必须拒绝写入。');
$db->prepare('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, :id)')->execute(['id' => $editPermissionId]);
echo "PASS  POST 保存由 edit_tender_list 服务端授权\n";

// 注意：组级排期 / 清空 / 恢复都是「写完 303 跳转」的动作，Application 在 redirect 里 exit，
// 同一进程无法继续断言，这几条由 boq_progress_test.php 在服务层覆盖。这里只走不中断的下载与 JSON。

// ---- POST：导出 xlsx ----
$export = boqSmokeSubmit($db, 'boq-progress', [
    'action' => 'material.tender.boq.progress.export',
    'discipline_code' => '',
]);
boqSmokeCheck(str_starts_with($export, "PK"), '导出应为 xlsx（zip 头 PK），实际：' . mb_substr($export, 0, 20));
echo "PASS  POST 导出 xlsx（分组 + 明细）\n";

// ---- POST：导出形象进度确认单（金额加权口径，版式对齐施工日志里的确认单） ----
$imageExport = boqSmokeSubmit($db, 'boq-progress', [
    'action' => 'material.tender.boq.progress.image_export',
    'from' => '2026-10-27',
    'to' => '2026-11-25',
]);
boqSmokeCheck(str_starts_with($imageExport, "PK"), '形象进度单应为 xlsx（zip 头 PK），实际：' . mb_substr($imageExport, 0, 20));
$tmpImage = tempnam(sys_get_temp_dir(), 'image-progress-');
file_put_contents($tmpImage, $imageExport);
$zip = new ZipArchive();
boqSmokeCheck($zip->open($tmpImage) === true, '形象进度单应是可解包的 zip。');
$sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
$zip->close();
@unlink($tmpImage);
foreach ([
    '2026年10月27日—2026年11月25日形象进度确认单',
    '工程名称：冒烟项目',
    '序号',
    '形象进度',
    '备注',
    '完成85%', // 墙面工程：10000×100% + 30000×80% = 85%
    '监理单位：',
    '审核意见：',
    '签字/盖章：',
    '日期：2026年11月25日',
] as $needle) {
    boqSmokeCheck(str_contains($sheetXml, $needle), '形象进度单应包含「' . $needle . '」。');
}
boqSmokeCheck(str_contains($sheetXml, '<mergeCell ref="A1:E1"/>'), '标题应合并 A1:E1。');
echo "PASS  POST 导出形象进度确认单（金额加权 + 五列表 + 监理签字区）\n";

// ---- POST：备份 JSON ----
$backup = boqSmokeSubmit($db, 'boq-progress', ['action' => 'material.tender.boq.progress.backup']);
$backupPayload = json_decode($backup, true);
// 页面打开时已自愈补齐全部清单项的进度行，所以备份覆盖 4 条（含尚未填完成度的条目）。
boqSmokeCheck(is_array($backupPayload) && ($backupPayload['count'] ?? 0) === 4, '备份 JSON 应覆盖全部 4 条清单项，实际：' . mb_substr((string) $backup, 0, 120));
boqSmokeCheck(($backupPayload['project_name'] ?? '') === '冒烟项目', '备份应自包含项目名。');
boqSmokeCheck(isset($backupPayload['items'][1]['planned_start_date']), '备份应包含计划起止，便于离线核对。');
echo "PASS  POST 备份 JSON 自包含项目名与计划\n";

echo "Boq progress web smoke tests passed.\n";
