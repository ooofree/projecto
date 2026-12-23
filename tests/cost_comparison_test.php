<?php
declare(strict_types=1);

use ProjectO\Modules\MaterialManagement\CostComparisonService;
use ProjectO\Support;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 清单成本对比（三向对比）服务与页面测试（sqlite 内存库）。
 *
 * 覆盖：清单收入、组价单价口径（数量×不含税单价）、未组价/未挂材料判定、
 * 实际成本净额（含冲销）、实际未接入时返回 null、跨专业材料不摊专业、专业筛选、
 * 页面渲染（未接入/未归集文案与柱状图 SVG）。
 */
function costComparisonCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function costComparisonNear(float $expected, float $actual, string $message): void
{
    costComparisonCheck(abs($expected - $actual) < 0.005, $message . '（期望 ' . $expected . '，实际 ' . $actual . '）');
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY, project_name TEXT, status TEXT)');
$db->exec('CREATE TABLE Disciplines (discipline_code TEXT PRIMARY KEY, discipline_name TEXT NOT NULL, display_order INTEGER NOT NULL DEFAULT 500)');
$db->exec('CREATE TABLE Material_Categories (category_id INTEGER PRIMARY KEY, category_name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE Materials (
    project_id INTEGER NOT NULL, material_id INTEGER NOT NULL, material_code TEXT NOT NULL,
    material_name TEXT NOT NULL, unit TEXT, category_id INTEGER, PRIMARY KEY (project_id, material_id)
)');
$db->exec('CREATE TABLE Tender_Boq_Items (
    boq_item_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, discipline_code TEXT NOT NULL,
    group_path TEXT, seq_no INTEGER NOT NULL, item_code TEXT NOT NULL, item_name TEXT NOT NULL, work_desc TEXT,
    unit TEXT, quantity NUMERIC NOT NULL DEFAULT 0, unit_price NUMERIC NOT NULL DEFAULT 0, material_id INTEGER, remark TEXT
)');
$db->exec('CREATE TABLE bom_costings (
    costing_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, parent_material_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT "draft", calc_status TEXT NOT NULL DEFAULT "incomplete",
    UNIQUE (project_id, parent_material_id)
)');
$db->exec('CREATE TABLE cost_line_results (
    result_id INTEGER PRIMARY KEY AUTOINCREMENT, costing_id INTEGER NOT NULL, project_id INTEGER NOT NULL,
    composition_id INTEGER, resource_line_id INTEGER, quantity NUMERIC NOT NULL, unit_price NUMERIC NOT NULL,
    subtotal NUMERIC, comprehensive NUMERIC
)');
$db->exec('CREATE TABLE actual_cost_records (
    record_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, material_id INTEGER, aux_id INTEGER,
    catalog_id INTEGER, cost_category TEXT NOT NULL DEFAULT "material", amount NUMERIC NOT NULL,
    record_type TEXT NOT NULL DEFAULT "normal"
)');
$db->exec('CREATE TABLE Buildings (building_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, building_name TEXT)');
$db->exec('CREATE TABLE Initial_Cost_Estimate_Detail (
    detail_id INTEGER PRIMARY KEY AUTOINCREMENT, building_id INTEGER NOT NULL, material_id INTEGER NOT NULL,
    estimated_quantity NUMERIC NOT NULL DEFAULT 0
)');

$db->exec("INSERT INTO Projects (project_id, project_name, status) VALUES (1, '测试项目', 'ongoing'), (2, '空项目', 'ongoing')");
$db->exec("INSERT INTO Disciplines (discipline_code, discipline_name, display_order) VALUES ('decor', '装饰', 10), ('elec', '电气', 40)");
$db->exec("INSERT INTO Material_Categories (category_id, category_name, sort_order) VALUES (1, '板材', 10)");
$db->exec("INSERT INTO Materials (project_id, material_id, material_code, material_name, unit, category_id) VALUES
    (1, 1, 'M-001', '石膏板吊顶', 'm2', 1),
    (1, 2, 'M-002', '地砖', 'm2', 1),
    (1, 3, 'M-003', '灯具', '套', 1),
    (1, 4, 'M-004', '通用面板', 'm2', 1)");
$db->exec("INSERT INTO Tender_Boq_Items (project_id, discipline_code, seq_no, item_code, item_name, unit, quantity, unit_price, material_id) VALUES
    (1, 'decor', 1, 'D-01', '吊顶', 'm2', 100, 120, 1),
    (1, 'decor', 2, 'D-02', '地面砖', 'm2', 50, 200, 2),
    (1, 'decor', 3, 'D-03', '通用面板', 'm2', 5, 400, 4),
    (1, 'decor', 4, 'D-04', '杂项', '项', 20, 50, NULL),
    (1, 'elec', 1, 'E-01', '灯具安装', '套', 10, 300, 3),
    (1, 'elec', 2, 'E-02', '面板接线', 'm2', 5, 400, 4)");
// 父材料 1：成本单价 80；父材料 3：两条结果行 2×40 + 1×130 = 210；父材料 2 有组价但没有计价行。
$db->exec("INSERT INTO bom_costings (costing_id, project_id, parent_material_id) VALUES (1, 1, 1), (2, 1, 2), (3, 1, 3)");
$db->exec("INSERT INTO cost_line_results (costing_id, project_id, quantity, unit_price) VALUES
    (1, 1, 1, 80),
    (3, 1, 2, 40),
    (3, 1, 1, 130)");
// 实际：m1 3000；m2 2000 + 冲销 -500 = 1500；m3 1000；m4（跨专业）700。
$db->exec("INSERT INTO actual_cost_records (project_id, material_id, amount) VALUES
    (1, 1, 3000), (1, 2, 2000), (1, 2, -500), (1, 3, 1000), (1, 4, 700)");
$db->exec("INSERT INTO Buildings (building_id, project_id, building_name) VALUES (1, 1, '主楼')");
$db->exec("INSERT INTO Initial_Cost_Estimate_Detail (building_id, material_id, estimated_quantity) VALUES (1, 1, 90)");

$service = new CostComparisonService($db);
$report = $service->report(1, '');
$overview = $report['overview'];

// 清单收入 = Σ 数量 × 单价 = 12000 + 10000 + 2000 + 1000 + 3000 + 2000
costComparisonNear(30000.0, (float) $overview['income'], '清单收入应为全部清单合价');
costComparisonCheck((int) $overview['items'] === 6, '清单项应为 6 项');
// 测算成本只算已组价：100×80 + 10×210
costComparisonNear(10100.0, (float) $overview['measured'], '测算成本应为已组价项的组价单价×清单量');
costComparisonCheck((int) $overview['priced_items'] === 2, '已组价项应为 2 项');
costComparisonNear(15000.0, (float) $overview['priced_income'], '已组价合价应为 15000');
costComparisonCheck((int) $overview['unpriced_items'] === 3, '挂了材料但组价无计价行的应计 3 项未组价');
costComparisonCheck((int) $overview['unlinked_items'] === 1, '未挂材料应计 1 项');
// 实际净额：3000 + (2000-500) + 1000 + 700
costComparisonNear(6200.0, (float) $overview['actual'], '实际成本应为费用净额');
costComparisonCheck((int) $overview['actual_records'] === 5, '实际记录应为 5 条');
// 跨专业材料 m4 的 700 不进任何专业
costComparisonNear(700.0, (float) $overview['actual_cross'], '跨专业实际成本应单列 700');

$byCode = [];
foreach ($report['disciplines'] as $row) {
    $byCode[$row['code']] = $row;
}
costComparisonNear(25000.0, (float) $byCode['decor']['income'], '装饰清单收入应为 25000');
costComparisonNear(4500.0, (float) $byCode['decor']['actual'], '装饰实际成本应为单专业材料 m1+m2 的净额');
costComparisonNear(5000.0, (float) $byCode['elec']['income'], '电气清单收入应为 5000');
costComparisonNear(1000.0, (float) $byCode['elec']['actual'], '电气实际成本应为 1000');

$chart = $report['chart'];
costComparisonCheck(count($chart) === 3, '柱状图应有专业两行 + 跨专业一行');
costComparisonCheck($chart[2]['label'] === '跨专业 / 未挂清单', '最后一根柱应是跨专业/未挂清单');
costComparisonNear(700.0, (float) $chart[2]['actual'], '跨专业柱应等于 700');

$materials = [];
foreach ($report['materials'] as $row) {
    $materials[(int) $row['material_id']] = $row;
}
costComparisonNear(8000.0, (float) $materials[1]['target_cost'], 'm1 测算成本应为 8000');
costComparisonNear(3000.0, (float) $materials[1]['actual_cost'], 'm1 实际成本应为 3000');
costComparisonNear(5000.0, (float) $materials[1]['diff'], 'm1 差额应为 5000');
costComparisonNear(90.0, (float) $materials[1]['estimate_qty'], 'm1 测算量应带出 90');
costComparisonCheck($materials[2]['target_cost'] === null, 'm2 组价没有计价行，测算成本必须是 null 而不是 0');
costComparisonNear(1500.0, (float) $materials[2]['actual_cost'], 'm2 实际成本应为冲销后的 1500');
costComparisonCheck($materials[2]['status'] === 'unpriced', 'm2 状态应为未组价');
costComparisonNear(2100.0, (float) $materials[3]['target_cost'], 'm3 测算成本应为 2100');

// 专业筛选：电气实际只算电气的单专业材料，跨专业面板不进表也不进合计。
$filtered = $service->report(1, 'elec');
costComparisonNear(5000.0, (float) $filtered['overview']['income'], '筛选电气后清单收入应为 5000');
costComparisonNear(1000.0, (float) $filtered['overview']['actual'], '筛选电气后实际成本应为 1000');
costComparisonCheck(count($filtered['disciplines']) === 1, '筛选后专业汇总只应剩一行');
$filteredMaterials = array_map(static fn (array $row): int => (int) $row['material_id'], $filtered['materials']);
costComparisonCheck(!in_array(4, $filteredMaterials, true), '筛选专业时跨专业材料不应出现在材料表');

// 项目 2 没有任何数据：实际成本必须是 null（未接入），不能是 0。
$empty = $service->report(2, '');
costComparisonCheck($empty['overview']['actual'] === null, '没有实际记录时实际成本应为 null');
costComparisonCheck($empty['actual_connected'] === false, '没有实际记录时 actual_connected 应为 false');
costComparisonCheck($empty['overview']['income'] === 0.0 || $empty['overview']['income'] === 0, '空项目清单收入为 0');
costComparisonCheck($empty['chart'] === [], '空项目没有柱');

// 页面渲染：未接入时给出「未接入」，实际柱画「未归集」，并输出 SVG。
$render = static function (array $report, array $project, string $discipline = ''): string {
    $escape = [Support::class, 'escape'];
    $csrfToken = 'cost-comparison-test-token';
    $username = 'admin';
    $canManagePlatform = false;
    $theme = 'light';
    $flash = null;
    $sidebarItems = [];
    $projectDirectory = [];
    $viewData = [
        'title' => '清单成本对比',
        'currentProject' => $project,
        'report' => $report,
        'filters' => ['discipline' => $discipline],
        'moduleAssetVersions' => ['cost-comparison.css' => '1'],
        'nav' => ['projects' => true, 'tenders' => true, 'boqProgress' => true, 'costComparison' => true],
    ];
    extract($viewData, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/modules/material-management/views/cost-comparison.php';

    return (string) ob_get_clean();
};

$html = $render($report, ['project_id' => 1, 'project_name' => '测试项目']);
costComparisonCheck(str_contains($html, '清单成本对比'), '页面应渲染标题');
costComparisonCheck(str_contains($html, '测算成本与实际成本'), '页面应有测算与实际分区');
costComparisonCheck(str_contains($html, '<svg'), '页面应输出柱状图 SVG');
costComparisonCheck(str_contains($html, '未归集'), '页面应标出未归集');
costComparisonCheck(str_contains($html, '跨专业 / 未挂清单'), '柱状图应含跨专业柱');
// 差额着色：装饰 15000 收入 − 10100 测算 = 4900，为正应给绿字 class。
costComparisonCheck(str_contains($html, 'is-pos'), '差额为正时应输出 is-pos（绿）');
$negative = $report;
$negative['disciplines'][0]['priced_income'] = 1000.0;
$negativeHtml = $render($negative, ['project_id' => 1, 'project_name' => '测试项目']);
costComparisonCheck(str_contains($negativeHtml, 'is-neg'), '差额为负时应输出 is-neg（红）');

$emptyHtml = $render($empty, ['project_id' => 2, 'project_name' => '空项目']);
costComparisonCheck(str_contains($emptyHtml, '未接入'), '没有实际记录时页面应显示未接入');
costComparisonCheck(str_contains($emptyHtml, '还没有招标清单'), '空项目页面应提示先导入清单');

// 导出工作簿：三张表、列头与页面区块一致，合计行在最后一行。
$sheets = $service->exportSheets(1, '测试项目');
costComparisonCheck(count($sheets) === 3, '导出应有三张工作表');
costComparisonCheck($sheets[0]['name'] === '清单与测算成本', '第一张表应是清单与测算成本');
costComparisonCheck($sheets[1]['name'] === '测算与实际成本', '第二张表应是测算与实际成本');
costComparisonCheck($sheets[2]['name'] === '清单与实际成本', '第三张表应是清单与实际成本');
costComparisonCheck($sheets[0]['headers'][6] === '差额(清单-测算)', '清单与测算表应有差额列');
costComparisonCheck(count($sheets[0]['rows']) === 3, '两个专业 + 合计应为 3 行');
costComparisonCheck($sheets[0]['rows'][2][0] === '合计', '最后一行应是合计');
$m2Row = null;
foreach ($sheets[1]['rows'] as $sheetRow) {
    if ($sheetRow[1] === 'M-002') {
        $m2Row = $sheetRow;
    }
}
costComparisonCheck($m2Row !== null, '材料表应包含 M-002');
costComparisonCheck($m2Row[8] === '未组价' && $m2Row[9] === 1500.0, '没有组价计价行的材料：测算写未组价，实际照实写净额');
$emptySheets = $service->exportSheets(2, '空项目');
costComparisonCheck($emptySheets[1]['rows'] === [], '空项目材料表应为空');
costComparisonCheck($emptySheets[2]['rows'] === [], '空项目柱状图数据应为空');

// 差额着色：导出侧只给差额列加绿/红字，合计行沿用底色但字色跟着方向走。
costComparisonCheck(($sheets[0]['options']['accentCells']['G7'] ?? null) === 'up', '清单与测算表：装饰差额为正应标绿');
costComparisonCheck(($sheets[2]['headers'][3] ?? '') === '差额(清单-实际)', '清单与实际表应带差额列');
$accentCells = $sheets[1]['options']['accentCells'] ?? [];
costComparisonCheck(in_array('up', $accentCells, true), '材料表应有标绿的正差额');
costComparisonCheck(!in_array('down', $accentCells, true), '测试数据没有超支，不应出现红字');
$plainXlsx = tempnam(sys_get_temp_dir(), 'costcmp-xlsx-');
file_put_contents($plainXlsx, \ProjectO\Export\XlsxWorkbook::build('着色', ['差额'], [[12.5], [-9.0]], [
    'accentCells' => ['A2' => 'up', 'A3' => 'down'],
]));
$zip = new ZipArchive();
$zip->open($plainXlsx);
$sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
$stylesXml = (string) $zip->getFromName('xl/styles.xml');
$zip->close();
@unlink($plainXlsx);
costComparisonCheck(str_contains($sheetXml, 'r="A2" s="7"') && str_contains($sheetXml, 'r="A3" s="8"'), 'xlsx 正差额走绿字样式、负差额走红字样式');
costComparisonCheck(str_contains($stylesXml, 'FF0B7A3B') && str_contains($stylesXml, 'FFC00000'), 'xlsx 样式表应有绿/红字体定义');

echo "cost_comparison_test: OK\n";
