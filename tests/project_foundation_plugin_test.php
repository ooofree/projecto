<?php
declare(strict_types=1);

use ProjectO\HttpException;
use ProjectO\Modules\ProjectFoundation\ProjectFoundationPlugin;
use ProjectO\Plugin\PluginContext;
use ProjectO\Support;

require dirname(__DIR__) . '/vendor/autoload.php';

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY AUTOINCREMENT, project_name TEXT, start_date TEXT, end_date TEXT, status TEXT, client_name TEXT, contractor_name TEXT, supervisor_name TEXT, designer_name TEXT, site_address TEXT)');
$db->exec('CREATE TABLE project_foundation_archive_records (archive_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER, project_id INTEGER, archived_by INTEGER, archived_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (entity_type, entity_id))');
$db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, is_active INTEGER, timezone TEXT)');
$db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
$db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY, permission_name TEXT)');
$db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, details TEXT, ip_address TEXT, user_agent TEXT)');
$db->exec('INSERT INTO Users (user_id, is_active) VALUES (1, 1)');
$db->exec('INSERT INTO Roles (role_id) VALUES (1)');
$db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES (1, 1)');
$db->exec("INSERT INTO Permissions (permission_id, permission_name) VALUES (1, 'view_projects'), (2, 'create_projects'), (3, 'delete_projects')");
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, 1), (1, 2), (1, 3)');

$_SESSION = ['user_id' => 1, 'username' => 'admin'];
$_SERVER = [];
$moduleDirectory = dirname(__DIR__) . '/modules/project-foundation';
$plugin = new ProjectFoundationPlugin(new PluginContext($db, $moduleDirectory));
$response = $plugin->dispatch('create', [
    'project_name' => 'Project O Site',
    'start_date' => '2026-03-01',
    'end_date' => '2026-11-30',
    'status' => 'planning',
]);

if ($response->type !== 'redirect' || $response->location !== '?page=projects') {
    throw new RuntimeException('Project creation should return to the project list.');
}
if ((int) $_SESSION['active_project_id'] !== 1) {
    throw new RuntimeException('Newly created project should become the active project.');
}
if ((int) $db->query('SELECT COUNT(*) FROM Projects')->fetchColumn() !== 1) {
    throw new RuntimeException('Project plugin should persist the created project.');
}
if ((int) $db->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn() !== 2) {
    throw new RuntimeException('Project creation and selection should both be audited.');
}

$pageResponse = $plugin->dispatch('index', []);
if ($pageResponse->type !== 'view' || !is_file((string) $pageResponse->viewPath)) {
    throw new RuntimeException('Project plugin should resolve its own page template.');
}
$renderSpacesPage = static function (bool $archivedView): string {
    $escape = [Support::class, 'escape'];
    $currentProject = ['project_name' => 'Project O Site'];
    $buildings = [];
    $canManage = false;
    $csrfToken = 'test-token';
    $title = '项目空间';
    $theme = 'light';
    $username = '';
    $canManagePlatform = false;
    $flash = null;
    ob_start();
    require dirname(__DIR__) . '/modules/project-foundation/views/spaces.php';
    return (string) ob_get_clean();
};
$currentSpacesPage = $renderSpacesPage(false);
$archivedSpacesPage = $renderSpacesPage(true);
if (
    !str_contains($currentSpacesPage, 'href="?page=projects">项目首页</a>')
    || str_contains($currentSpacesPage, 'href="?page=spaces&amp;archived=1" aria-current="page"')
    || !str_contains($currentSpacesPage, 'href="?page=spaces" aria-current="page"')
    || !str_contains($archivedSpacesPage, 'href="?page=projects">项目首页</a>')
    || !str_contains($archivedSpacesPage, 'href="?page=spaces&amp;archived=1" aria-current="page"')
    || !str_contains($archivedSpacesPage, 'href="?page=spaces">当前空间</a>')
) {
    throw new RuntimeException('Project-space pages should expose project-home and in-module navigation.');
}

try {
    $plugin->dispatch('select', ['project_id' => ['1']]);
    throw new RuntimeException('Malformed project IDs should be rejected.');
} catch (HttpException $exception) {
    if ($exception->statusCode !== 422) {
        throw $exception;
    }
}

// V2.1 card/switcher entry: selecting a project lands inside the project on a
// whitelisted page the viewer may open; unknown targets fall back to the list.
$db->exec("INSERT INTO Permissions (permission_id, permission_name) VALUES (4, 'view_materials')");
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, 4)');
$selectInside = $plugin->dispatch('select', ['project_id' => 1, 'return' => 'materials']);
if ($selectInside->type !== 'redirect' || $selectInside->location !== '?page=materials') {
    throw new RuntimeException('Selecting with an authorized return target should enter that module.');
}
$selectFallback = $plugin->dispatch('select', ['project_id' => 1, 'return' => 'spaces']);
if ($selectFallback->type !== 'redirect' || $selectFallback->location !== '?page=projects') {
    throw new RuntimeException('A return target without its permission must fall back to the project list.');
}
$selectEvil = $plugin->dispatch('select', ['project_id' => 1, 'return' => 'admin']);
if ($selectEvil->type !== 'redirect' || $selectEvil->location !== '?page=projects') {
    throw new RuntimeException('Non-whitelisted return targets must fall back to the project list.');
}

// The project-home progress bar enters the closeout workspace: same guarded
// POST, but only for viewers who may open closeout.
$db->exec("INSERT INTO Permissions (permission_id, permission_name) VALUES (5, 'view_closeouts')");
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, 5)');
$selectCloseouts = $plugin->dispatch('select', ['project_id' => 1, 'return' => 'closeouts']);
if ($selectCloseouts->type !== 'redirect' || $selectCloseouts->location !== '?page=closeouts') {
    throw new RuntimeException('An authorized closeout return target should open the closeout workspace.');
}
$db->exec('DELETE FROM Role_Permissions WHERE permission_id = 5');
$selectCloseoutsDenied = $plugin->dispatch('select', ['project_id' => 1, 'return' => 'closeouts']);
if ($selectCloseoutsDenied->type !== 'redirect' || $selectCloseoutsDenied->location !== '?page=projects') {
    throw new RuntimeException('A closeout return target without its permission must fall back to the project list.');
}
// 项目设置：基础信息 + 参建单位 + 施工地址，一次写完；非法输入被拒。
$settingsResponse = $plugin->dispatch('project.settings', [
    'project_id' => 1,
    'project_name' => 'Project O Site',
    'start_date' => '2026-03-01',
    'end_date' => '2026-11-30',
    'status' => 'ongoing',
    'client_name' => '  建设单位甲  ',
    'contractor_name' => '施工单位乙',
    'supervisor_name' => '监理单位丙',
    'designer_name' => '设计单位丁',
    'site_address' => '某路 1 号 2 层',
]);
if ($settingsResponse->type !== 'redirect' || $settingsResponse->location !== '?page=projects') {
    throw new RuntimeException('Saving project settings should return to the project list.');
}
$saved = $db->query('SELECT * FROM Projects WHERE project_id = 1')->fetch();
if (
    $saved['client_name'] !== '建设单位甲'
    || $saved['contractor_name'] !== '施工单位乙'
    || $saved['supervisor_name'] !== '监理单位丙'
    || $saved['designer_name'] !== '设计单位丁'
    || $saved['site_address'] !== '某路 1 号 2 层'
    || $saved['status'] !== 'ongoing'
    || $saved['start_date'] !== '2026-03-01'
) {
    throw new RuntimeException('Project settings should persist trimmed party fields and base info.');
}
if ((int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'project.settings'")->fetchColumn() !== 1) {
    throw new RuntimeException('Saving project settings should be audited.');
}
// 清空即置空，不写空串；日期倒挂与超长单位名被拒。
$plugin->dispatch('project.settings', [
    'project_id' => 1,
    'project_name' => 'Project O Site',
    'status' => 'ongoing',
    'client_name' => '',
    'site_address' => '',
]);
$cleared = $db->query('SELECT client_name, site_address FROM Projects WHERE project_id = 1')->fetch();
if ($cleared['client_name'] !== null || $cleared['site_address'] !== null) {
    throw new RuntimeException('Blank profile fields should be stored as NULL.');
}
foreach ([
    ['project_name' => 'X', 'status' => 'bogus'],
    ['project_name' => 'X', 'status' => 'ongoing', 'start_date' => '2026-12-01', 'end_date' => '2026-01-01'],
    ['project_name' => 'X', 'status' => 'ongoing', 'client_name' => str_repeat('甲', 256)],
    ['project_name' => '', 'status' => 'ongoing'],
] as $badSettings) {
    try {
        $plugin->dispatch('project.settings', $badSettings + ['project_id' => 1]);
        throw new RuntimeException('Invalid project settings should be rejected: ' . json_encode($badSettings, JSON_UNESCAPED_UNICODE));
    } catch (HttpException $exception) {
        if ($exception->statusCode !== 422) {
            throw $exception;
        }
    }
}

$deleteResponse = $plugin->dispatch('project.delete', ['project_id' => 1]);
if (
    $deleteResponse->type !== 'redirect'
    || (int) $db->query('SELECT COUNT(*) FROM Projects')->fetchColumn() !== 0
    || isset($_SESSION['active_project_id'])
) {
    throw new RuntimeException('An empty project should be deleted and removed from the current project context.');
}

echo "Project foundation plugin tests passed.\n";
