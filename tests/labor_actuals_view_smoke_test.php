<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$_SESSION = [];
$_GET = ['page' => 'labor-actuals'];
$title = '每日劳务实耗';
$platformName = 'Project O';
$brandMark = 'P';
$theme = 'light';
$username = 'smoke-user';
$displayName = '';
$csrfToken = 'labor-view-smoke-token';
$canManagePlatform = false;
$currentProject = ['project_id' => 1, 'project_name' => '测试项目', 'status' => 'ongoing'];
$sidebarItems = [[
    'group' => 'construction',
    'page' => 'labor-actuals',
    'label' => '工人录入',
]];
$projectDirectory = [];
$pageStyles = [];
$pageScripts = [];
$records = [];
$total = 0;
$offset = 0;
$buildingOptions = [];
$crews = [];
$laborResources = [['catalog_id' => 1, 'name' => '泥瓦人工', 'unit' => '天']];
$editRecord = null;
$canEdit = true;

ob_start();
require dirname(__DIR__) . '/modules/labor-actuals/views/labor-actuals.php';
$html = (string) ob_get_clean();

foreach ([
    '<link rel="stylesheet" href="assets/app.css?v=',
    '<header class="topbar">',
    '<aside class="app-sidebar"',
    'href="?page=labor-actuals"',
    '<main class="container">',
    '<h1>工人录入</h1>',
    'name="entries[0][worker_count]"',
    'name="entries[0][catalog_id]"',
    'data-labor-batch-form',
    'data-labor-paste',
    '全部校验并保存',
    '不指定班组',
    '本页只保存劳务数据，不读取单价',
] as $expected) {
    if (!str_contains($html, $expected)) {
        throw new RuntimeException('Labor actuals view is missing shared layout markup: ' . $expected);
    }
}
foreach (['name="unit_price"', '施工实耗', '工价快照', 'name="currency_code"'] as $forbidden) {
    if (str_contains($html, $forbidden)) {
        throw new RuntimeException('Labor entry view must not expose price aggregation fields: ' . $forbidden);
    }
}

echo "Labor actuals view smoke test passed.\n";
