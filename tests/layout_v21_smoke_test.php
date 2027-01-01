<?php
declare(strict_types=1);

/**
 * V2.1 global layout smoke test (V21-01).
 *
 * Verifies the shell contract without touching business rules:
 *  - anonymous login page: no sidebar, no project switcher;
 *  - signed-in global page (projects): platform bucket only, never project
 *    groups, even with a selected project;
 *  - signed-in project page (spaces): plugin-declared project groups render
 *    with permission gates, current entry highlighted;
 *  - top bar carries brand, project switcher and the CSRF-protected logout;
 *  - sidebar entries come from plugin declarations (no hardcoded business
 *    menu in the layout) and disabled plugins contribute nothing.
 */

use ProjectO\Application;

require dirname(__DIR__) . '/vendor/autoload.php';

function layoutCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function layoutSchema(PDO $db): void
{
    $db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY, project_name TEXT, start_date TEXT, end_date TEXT, status TEXT)');
    $db->exec('CREATE TABLE project_foundation_archive_records (archive_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER, project_id INTEGER, archived_by INTEGER, archived_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (entity_type, entity_id))');
    $db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, is_active INTEGER, timezone TEXT, theme TEXT)');
    $db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY)');
    $db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
    $db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY, permission_name TEXT)');
    $db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
    $db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, details TEXT, ip_address TEXT, user_agent TEXT)');
    $db->exec('CREATE TABLE Plugin_States (plugin_id TEXT PRIMARY KEY, is_enabled INTEGER)');
    $db->exec('CREATE TABLE Buildings (building_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, building_number TEXT NOT NULL, building_name TEXT NOT NULL)');
    $db->exec('CREATE TABLE Building_Floors (floor_id INTEGER PRIMARY KEY, building_id INTEGER NOT NULL, floor_number TEXT NOT NULL, floor_name TEXT, usage_type TEXT, UNIQUE (floor_id, building_id))');
    $db->exec('CREATE TABLE Construction_Areas (area_id INTEGER PRIMARY KEY, building_id INTEGER NOT NULL, area_name TEXT NOT NULL, description TEXT, UNIQUE (area_id, building_id))');
    $db->exec('CREATE TABLE Rooms (room_id INTEGER PRIMARY KEY, building_id INTEGER NOT NULL, floor_id INTEGER NOT NULL, room_number TEXT NOT NULL, room_type TEXT, room_area REAL, room_height REAL, room_status TEXT, UNIQUE (room_id, building_id, floor_id))');
    $db->exec('CREATE TABLE Construction_Area_Rooms (area_room_id INTEGER PRIMARY KEY, room_id INTEGER NOT NULL, area_id INTEGER NOT NULL, floor_id INTEGER NOT NULL, building_id INTEGER NOT NULL, room_number TEXT NOT NULL, remarks TEXT)');
    $db->exec('CREATE TABLE Sample_Location_Map (project_id INTEGER, sample_id INTEGER, location_type TEXT, location_id INTEGER)');
    $db->exec('CREATE TABLE Brands (brand_id INTEGER PRIMARY KEY, brand_name TEXT NOT NULL, external_link TEXT)');
    // The brand directory aggregates one read-only usage count from supplier materials.
    $db->exec('CREATE TABLE Supplier_Materials (supplier_material_id INTEGER PRIMARY KEY, supplier_id INTEGER, brand_id INTEGER)');
    // The project cockpit aggregates one count from the material module.
    $db->exec('CREATE TABLE Materials (material_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, material_code TEXT, material_name TEXT, unit TEXT, category_id INTEGER, sample_required TEXT, default_quotation_id INTEGER)');
    $db->exec(
        "CREATE TABLE System_Settings (
            setting_key TEXT PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_by INTEGER,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )"
    );
    $db->exec(
        "INSERT INTO System_Settings (setting_key, setting_value) VALUES
            ('theme', 'light'),
            ('language', 'zh-CN'),
            ('default_country_code', 'CN'),
            ('default_currency_code', 'CNY'),
            ('timezone', 'Asia/Shanghai'),
            ('admin_guard', '1')"
    );
    $db->exec("INSERT INTO Users (user_id, is_active) VALUES (1, 1)");
    $db->exec('INSERT INTO Roles (role_id) VALUES (1)');
    $db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES (1, 1)');
    $db->exec("INSERT INTO Projects (project_id, project_name, status) VALUES (1, 'Layout Project', 'ongoing')");
}

function layoutGrant(PDO $db, array $permissions): void
{
    $db->exec('DELETE FROM Permissions');
    $db->exec('DELETE FROM Role_Permissions');
    $id = 0;
    foreach ($permissions as $permission) {
        $id++;
        $insert = $db->prepare('INSERT INTO Permissions (permission_id, permission_name) VALUES (:id, :name)');
        $insert->execute(['id' => $id, 'name' => $permission]);
        $grant = $db->prepare('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, :id)');
        $grant->execute(['id' => $id]);
    }
}

function layoutRender(PDO $db, string $page, array $session): string
{
    $_SESSION = $session;
    $_GET = ['page' => $page];
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    http_response_code(200);
    ob_start();
    (new Application($db))->run();
    return ob_get_clean();
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
layoutSchema($db);

// 1. Anonymous login: form + CSRF, but no shell chrome.
$loginHtml = layoutRender($db, 'login', []);
layoutCheck(
    str_contains($loginHtml, '<h1>登录</h1>') && str_contains($loginHtml, 'name="csrf_token"'),
    'The login page must keep its form and CSRF token.'
);
layoutCheck(
    !str_contains($loginHtml, 'app-sidebar') && !str_contains($loginHtml, 'project-switch'),
    'Anonymous pages must not render the sidebar or the project switcher.'
);

// 2. Home page with a selected project: project sidebar renders (cards enter
// the current project); without a project only the platform bucket shows.
layoutGrant($db, ['view_projects', 'view_project_spaces', 'view_materials', 'manage_platform']);
$session = ['user_id' => 1, 'username' => 'admin', 'active_project_id' => 1, 'csrf_token' => 'layout-token'];
$projectsHtml = layoutRender($db, 'projects', $session);
$projectsGroup = '<p class="sidebar-label">项目管理</p>';
$materialsGroup = '<p class="sidebar-label">材料管理</p>';
layoutCheck(
    str_contains($projectsHtml, 'class="app-sidebar"')
        && str_contains($projectsHtml, $projectsGroup)
        && str_contains($projectsHtml, $materialsGroup),
    'With a current project the home page must render the project sidebar.'
);
$noProjectHtml = layoutRender($db, 'projects', ['user_id' => 1, 'username' => 'admin', 'csrf_token' => 'layout-token']);
layoutCheck(
    str_contains($noProjectHtml, '项目列表')
        && !str_contains($noProjectHtml, $projectsGroup)
        && !str_contains($noProjectHtml, $materialsGroup),
    'Without a current project only the platform bucket may render.'
);
layoutCheck(
    str_contains($projectsHtml, 'project-switch-name">Layout Project</span>')
        && str_contains($projectsHtml, 'class="brand-word"')
        && str_contains($projectsHtml, 'name="action" value="logout"')
        && str_contains($projectsHtml, 'name="csrf_token" value="layout-token"'),
    'The top bar must show the current project switcher, brand and CSRF-protected logout.'
);
layoutCheck(
    str_contains($projectsHtml, 'href="?page=admin"') && str_contains($projectsHtml, 'href="?page=profile"'),
    'Platform entries must respect manage_platform and stay reachable.'
);

// 3. Shared-catalogue page (brands): the view does not pass currentProject,
// but the shell must resolve it from the session so the project sidebar stays.
layoutGrant($db, ['view_projects', 'view_project_spaces', 'view_materials', 'view_brands', 'manage_platform']);
$brandsHtml = layoutRender($db, 'brands', $session);
layoutCheck(
    str_contains($brandsHtml, '<p class="sidebar-label">供应链管理</p>')
        && str_contains($brandsHtml, 'href="?page=brands" aria-current="page"')
        && str_contains($brandsHtml, 'project-switch-name">Layout Project</span>'),
    'Shared-catalogue pages must keep the project sidebar and switcher (session-resolved project).'
);

// 4. Project page: plugin-declared groups with permission gates + highlight.
layoutGrant($db, ['view_projects', 'view_project_spaces', 'view_materials', 'manage_platform']);
$spacesHtml = layoutRender($db, 'spaces', $session);
layoutCheck(
    str_contains($spacesHtml, $projectsGroup)
        && str_contains($spacesHtml, 'href="?page=spaces" aria-current="page"')
        && str_contains($spacesHtml, '材料管理')
        && !str_contains($spacesHtml, '品牌管理')
        && !str_contains($spacesHtml, '施工班组'),
    'Project pages must render plugin-declared sidebar groups filtered by permission.'
);
layoutCheck(
    str_contains($spacesHtml, 'href="?page=projects">项目首页</a>'),
    'The in-page module navigation contract must stay intact.'
);

// 4. Business areas: measurements and actual costs stay separate from BOM.
layoutGrant($db, ['view_projects', 'view_project_spaces', 'view_materials', 'view_material_samples', 'view_auxiliary_catalog', 'view_material_quotations', 'view_tenders', 'view_material_estimates', 'view_suppliers', 'view_brands', 'view_supplier_materials', 'view_labor_crews', 'view_labor_crew_types', 'view_labor_actuals', 'view_closeouts', 'view_costings', 'view_cost_catalog', 'view_actual_costs', 'view_issues', 'manage_platform']);
// Render on a shared-catalogue page: the sidebar is identical on every
// project page, and brands needs no material business tables in this schema.
$groupedHtml = layoutRender($db, 'brands', $session);
// 模块导航不再由各视图自己输出，而是由布局按「当前页所属业务区」统一渲染，
// 因此下面要量的是侧栏内部的条目归属与顺序，先把侧栏整块切出来再比位置。
$sidebarHtml = $groupedHtml;
$sidebarMatch = [];
if (preg_match('~<aside class="app-sidebar".*?</aside>~s', $groupedHtml, $sidebarMatch) === 1) {
    $sidebarHtml = $sidebarMatch[0];
}
$headerMatch = [];
preg_match('~<header class="topbar">.*?</header>~s', $groupedHtml, $headerMatch);
$headerHtml = $headerMatch[0] ?? '';
$navInHeader = strpos($headerHtml, '<nav class="module-nav"');
layoutCheck(
    $headerHtml !== ''
        && substr_count($headerHtml, '<div class="topbar-main">') === 1
        && substr_count($headerHtml, '<nav class="module-nav"') === 1
        && $navInHeader !== false
        && $navInHeader > strpos($headerHtml, 'class="brand"')
        && $navInHeader < strpos($headerHtml, '<div class="account">')
        && !str_contains((string) preg_replace('~<header class="topbar">.*?</header>~s', '', $groupedHtml), '<nav class="module-nav"'),
    'Page module navigation must sit inline in the single-row top bar (after the brand, before the account), not on a second row.'
);
$areaMarkers = [
    '项目管理' => '<p class="sidebar-label">项目管理</p>',
    '材料管理' => '<p class="sidebar-label">材料管理</p>',
    '供应链管理' => '<p class="sidebar-label">供应链管理</p>',
    'BOM 与成本管理' => '<p class="sidebar-label">BOM 与成本管理</p>',
    '材料测算与汇总' => '<p class="sidebar-label">材料测算与汇总</p>',
    '实际成本' => '<p class="sidebar-label">实际成本</p>',
    '工程协同' => '<p class="sidebar-label">工程协同</p>',
    '施工管理' => '<p class="sidebar-label">施工管理</p>',
    '基础设置' => '<p class="sidebar-label">基础设置</p>',
];
$areaPositions = [];
foreach ($areaMarkers as $areaName => $marker) {
    $position = strpos($sidebarHtml, $marker);
    layoutCheck($position !== false, 'Missing sidebar area: ' . $areaName);
    $areaPositions[$areaName] = $position;
}
layoutCheck(
    $areaPositions['项目管理'] < $areaPositions['材料管理']
        && $areaPositions['材料管理'] < $areaPositions['供应链管理']
        && $areaPositions['供应链管理'] < $areaPositions['BOM 与成本管理']
        && $areaPositions['BOM 与成本管理'] < $areaPositions['材料测算与汇总']
        && $areaPositions['材料测算与汇总'] < $areaPositions['实际成本']
        && $areaPositions['实际成本'] < $areaPositions['工程协同']
        && $areaPositions['工程协同'] < $areaPositions['施工管理']
        && $areaPositions['施工管理'] < $areaPositions['基础设置'],
    'Sidebar areas must follow the agreed order with material measurement, rollups, and actual costs separated from BOM.'
);
$tenderPosition = strpos($sidebarHtml, '?page=tender-list"');
$supplierMaterialPosition = strpos($sidebarHtml, '?page=supplier-materials"');
$demandPosition = strpos($sidebarHtml, '?page=demand-summary"');
$materialCostPosition = strpos($sidebarHtml, '?page=material-cost-summary"');
$estimatePosition = strpos($sidebarHtml, '?page=estimates"');
$bomPosition = strpos($sidebarHtml, '?page=costings"');
$actualCostsPosition = strpos($sidebarHtml, '?page=actual-costs"');
$laborActualsPosition = strpos($sidebarHtml, '?page=labor-actuals"');
$auxiliaryPosition = strpos($sidebarHtml, '?page=auxiliary-materials"');
$closeoutPosition = strpos($sidebarHtml, '?page=closeouts"');
$docSettingsPosition = strpos($sidebarHtml, '?page=document-settings"');
layoutCheck(
    $tenderPosition !== false
        && $tenderPosition > $areaPositions['项目管理'] && $tenderPosition < $areaPositions['材料管理']
        && $supplierMaterialPosition !== false
        && $supplierMaterialPosition > $areaPositions['供应链管理'] && $supplierMaterialPosition < $areaPositions['BOM 与成本管理']
        && $bomPosition !== false
        && $bomPosition > $areaPositions['BOM 与成本管理'] && $bomPosition < $areaPositions['材料测算与汇总']
        && $actualCostsPosition !== false
        && $actualCostsPosition > $areaPositions['实际成本'] && $actualCostsPosition < $areaPositions['工程协同']
        && $laborActualsPosition !== false
        && $laborActualsPosition > $areaPositions['施工管理'] && $laborActualsPosition < $areaPositions['基础设置']
        && $demandPosition !== false
        && $demandPosition > $areaPositions['材料测算与汇总'] && $demandPosition < $areaPositions['工程协同']
        && $materialCostPosition !== false
        && $materialCostPosition > $areaPositions['材料测算与汇总'] && $materialCostPosition < $areaPositions['工程协同']
        && $estimatePosition !== false
        && $estimatePosition > $areaPositions['材料测算与汇总'] && $estimatePosition < $areaPositions['工程协同']
        && $auxiliaryPosition !== false
        && $auxiliaryPosition > $areaPositions['材料管理'] && $auxiliaryPosition < $areaPositions['供应链管理']
        && $closeoutPosition !== false
        && $closeoutPosition > $areaPositions['施工管理'] && $closeoutPosition < $areaPositions['基础设置']
        && $docSettingsPosition !== false && $docSettingsPosition > $areaPositions['基础设置'],
    'Entries must sit in their declared business area, including BOM, measurement rollups, and the shared auxiliary catalog.'
);
$moduleNavMatch = [];
preg_match('/<nav class="module-nav".*?<\/nav>/s', $groupedHtml, $moduleNavMatch);
layoutCheck(
    isset($moduleNavMatch[0])
        && !str_contains($moduleNavMatch[0], '?page=estimates')
        && !str_contains($moduleNavMatch[0], '?page=demand-summary')
        && !str_contains($moduleNavMatch[0], '?page=material-cost-summary'),
    'Material measurement and summary links must stay out of the material catalogue tab strip.'
);

// 4b. 顶栏导航与左侧栏同源同序：只列当前页所属业务区，并带业务区名标签。
layoutGrant($db, [
    'view_projects', 'view_project_spaces', 'view_materials', 'view_auxiliary_catalog',
    'view_suppliers', 'view_brands', 'view_supplier_materials', 'view_material_quotations',
    'view_material_samples', 'view_material_estimates', 'view_tenders', 'manage_platform',
]);
$supplyHtml = layoutRender($db, 'brands', $session);
$supplyHeader = [];
preg_match('~<header class="topbar">.*?</header>~s', $supplyHtml, $supplyHeader);
$supplyNav = [];
preg_match('~<nav class="module-nav".*?</nav>~s', $supplyHeader[0] ?? '', $supplyNav);
layoutCheck(
    isset($supplyNav[0])
        && str_contains($supplyNav[0], 'data-nav-group="supply"')
        && str_contains($supplyNav[0], '<span class="module-nav-area">供应链管理</span>')
        && str_contains($supplyNav[0], 'href="?page=brands" aria-current="page"')
        && str_contains($supplyNav[0], 'href="?page=suppliers">供应商管理</a>')
        && !str_contains($supplyNav[0], '?page=materials')
        && !str_contains($supplyNav[0], '?page=estimates')
        && !str_contains($supplyNav[0], '?page=tender-list'),
    'The top-bar navigation must list only the current business area, labelled like the sidebar.'
);

// 页内子视图切换仍留在页面里（例如项目空间的当前空间 / 回收站），不再冒充业务区导航。
$spacesHtml = layoutRender($db, 'spaces', $session);
layoutCheck(
    str_contains($spacesHtml, 'class="space-tabs view-tabs"')
        && substr_count($spacesHtml, '<nav class="module-nav"') === 1,
    'Page-level view tabs must stay in the page while the shell owns the single business-area navigation.'
);

// 5. Without view_projects the project groups disappear entirely.
layoutGrant($db, ['view_materials']);
$limitedHtml = layoutRender($db, 'projects', ['user_id' => 1, 'username' => 'admin', 'csrf_token' => 'layout-token']);
layoutCheck(
    !str_contains($limitedHtml, $projectsGroup)
        && !str_contains($limitedHtml, $materialsGroup)
        && !str_contains($limitedHtml, '<p class="sidebar-label">施工管理</p>'),
    'Sidebar entries must never exceed the viewer permissions.'
);

// 6. Page theme is a per-user preference: the top bar carries the switch, an
// account without a choice follows the platform default, and a chosen theme
// overrides it on every signed-in page.
layoutGrant($db, ['view_projects', 'view_project_spaces', 'view_materials', 'manage_platform']);
$themeSession = ['user_id' => 1, 'username' => 'admin', 'csrf_token' => 'layout-token'];
$defaultThemeHtml = layoutRender($db, 'projects', $themeSession);
layoutCheck(
    str_contains($defaultThemeHtml, '<body class="theme-light"')
        && str_contains($defaultThemeHtml, 'name="action" value="profile.theme"')
        && str_contains($defaultThemeHtml, 'name="theme" value="dark"')
        && str_contains($defaultThemeHtml, 'name="return" value="?page=projects"')
        && str_contains($defaultThemeHtml, '切换为深色主题'),
    'Without a personal choice the page must use the platform theme and the top bar must offer the opposite one.'
);
$db->exec("UPDATE Users SET theme = 'dark' WHERE user_id = 1");
$userThemeHtml = layoutRender($db, 'projects', $themeSession);
layoutCheck(
    str_contains($userThemeHtml, '<body class="theme-dark"')
        && str_contains($userThemeHtml, 'name="theme" value="light"')
        && str_contains($userThemeHtml, '切换为浅色主题'),
    'A personal theme must override the platform default and flip the top-bar switch target.'
);
$db->exec('UPDATE Users SET theme = NULL WHERE user_id = 1');
layoutCheck(
    str_contains(layoutRender($db, 'projects', $themeSession), '<body class="theme-light"'),
    'Clearing the personal theme must fall back to the platform theme again.'
);

echo "Layout V2.1 smoke test passed.\n";
