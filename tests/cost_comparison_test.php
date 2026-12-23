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
// 测算成本＝BOM 单价×测算量：只有 m1（80×90=7200）双端齐备；m3 有单价没测算量。
costComparisonNear(7200.0, (float) $overview['measured'], '测算成本应为 BOM 单价×测算量');
costComparisonCheck((int) $overview['measured_materials'] === 1, '只有 1 个材料同时有 BOM 与测算量');
costComparisonCheck((int) $overview['priced_items'] === 1, '已测算清单项应只有 D-01 一项');
costComparisonNear(12000.0, (float) $overview['priced_income'], '已测算合价应为 12000');
costComparisonCheck((int) $overview['unpriced_items'] === 3, '无组价计价行的应计 3 项未组价（含跨专业 2 项）');
costComparisonCheck((int) $overview['unestimated_items'] === 1, '有 BOM 但没测算量的应计 1 项未测算量');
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
// 跨专业材料 m4 的两条清单项整笔进 __cross，不摊到装饰/电气。
costComparisonNear(23000.0, (float) $byCode['decor']['income'], '装饰清单收入应为 23000（M-004 的 4000 已移出）');
costComparisonNear(4500.0, (float) $byCode['decor']['actual'], '装饰实际成本应为单专业材料 m1+m2 的净额');
costComparisonNear(7200.0, (float) $byCode['decor']['measured'], '装饰测算成本应为 m1 的 7200');
costComparisonNear(4800.0, (float) $byCode['decor']['priced_income'] - (float) $byCode['decor']['measured'], '装饰差额应为 12000−7200');
costComparisonNear(3000.0, (float) $byCode['elec']['income'], '电气清单收入应为 3000（M-004 已移出）');
costComparisonNear(1000.0, (float) $byCode['elec']['actual'], '电气实际成本应为 1000');
costComparisonNear(0.0, (float) $byCode['elec']['measured'], '电气没有测算金额');
costComparisonCheck((int) $byCode['elec']['unestimated_items'] === 1, '电气 m3 应计未测算量 1 项');
$cross = $report['cross'];
costComparisonCheck((int) $cross['items'] === 2 && (int) $cross['priced_items'] === 0, '跨专业桶应有 2 项清单、0 项已测算');
costComparisonNear(4000.0, (float) $cross['income'], '跨专业桶清单合价应为 4000');

$chart = $report['chart'];
costComparisonCheck(count($chart) === 3, '柱状图应有专业两行 + 跨专业一行');
costComparisonCheck($chart[2]['label'] === '跨专业 / 未挂清单', '最后一根柱应是跨专业/未挂清单');
costComparisonNear(700.0, (float) $chart[2]['actual'], '跨专业柱应等于 700');

$materials = [];
foreach ($report['materials'] as $row) {
    $materials[(int) $row['material_id']] = $row;
}
costComparisonNear(7200.0, (float) $materials[1]['target_cost'], 'm1 测算成本应为 BOM 80×测算量 90');
costComparisonNear(3000.0, (float) $materials[1]['actual_cost'], 'm1 实际成本应为 3000');
costComparisonNear(4200.0, (float) $materials[1]['diff'], 'm1 差额应为 7200−3000');
costComparisonNear(90.0, (float) $materials[1]['estimate_qty'], 'm1 测算量应带出 90');
costComparisonCheck($materials[2]['target_cost'] === null, 'm2 组价没有计价行，测算成本必须是 null 而不是 0');
costComparisonNear(1500.0, (float) $materials[2]['actual_cost'], 'm2 实际成本应为冲销后的 1500');
costComparisonCheck($materials[2]['status'] === 'unpriced', 'm2 状态应为未组价');
costComparisonCheck($materials[3]['target_cost'] === null, 'm3 有 BOM 但没测算量，测算成本必须是 null');
costComparisonCheck($materials[3]['status'] === 'unestimated', 'm3 状态应为未测算量');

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
$render = static function (array $report, array $project, string $discipline = '', ?array $threePrice = null): string {
    $escape = [Support::class, 'escape'];
    $threePrice ??= ['groups' => [], 'rows' => [], 'actual_connected' => false, 'linked_items' => 0, 'unlinked_items' => 0];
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
        'threePrice' => $threePrice,
        'filters' => ['discipline' => $discipline],
        'moduleAssetVersions' => ['cost-comparison.css' => '1'],
        'nav' => ['projects' => true, 'tenders' => true, 'boqProgress' => true, 'costComparison' => true],
    ];
    extract($viewData, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/modules/material-management/views/cost-comparison.php';

    return (string) ob_get_clean();
};

$html = $render($report, ['project_id' => 1, 'project_name' => '测试项目'], '', $service->threePriceReport(1));
costComparisonCheck(str_contains($html, '清单成本对比'), '页面应渲染标题');
costComparisonCheck(str_contains($html, '测算成本与实际成本'), '页面应有测算与实际分区');
costComparisonCheck(str_contains($html, '<svg'), '页面应输出柱状图 SVG');
costComparisonCheck(str_contains($html, '未归集'), '页面应标出未归集');
costComparisonCheck(str_contains($html, '跨专业 / 未挂清单'), '柱状图应含跨专业柱');
// 第一节不再提供「按专业」筛选控件；两张图都按专业一行，第二节行标签应是专业名而不是材料名。
costComparisonCheck(!str_contains($html, 'aria-label="筛选清单成本对比"'), '第一节不应再有按专业筛选表单');
costComparisonCheck(!str_contains($html, '>筛选</button>'), '第一节不应再有筛选按钮');
$chartLabels = [];
$secondChartHtml = $html;
$sectionTwoPos = strpos($html, '二、测算成本与实际成本');
if ($sectionTwoPos !== false) {
    $secondChartHtml = substr($html, $sectionTwoPos);
}
costComparisonCheck(substr_count($secondChartHtml, 'cmp-bar-actual') > 0, '第二节应画实际成本柱');
costComparisonCheck(str_contains($secondChartHtml, '装饰') && str_contains($secondChartHtml, '电气'), '第二节柱状图行标签应是专业名');
// 差额着色：装饰 15000 收入 − 10100 测算 = 4900，为正应给绿字 class。
costComparisonCheck(str_contains($html, 'is-pos'), '差额为正时应输出 is-pos（绿）');
// 量差也是差值：总表材料明细表的量差同样正绿负红（M-001 清单量100 − 测算量90 = 10）。
costComparisonCheck(str_contains($html, 'is-pos">10.00</span>'), '总表材料明细表的量差为正也应标绿');
$negative = $report;
$negative['disciplines'][0]['priced_income'] = 1000.0;
$negativeHtml = $render($negative, ['project_id' => 1, 'project_name' => '测试项目']);
costComparisonCheck(str_contains($negativeHtml, 'is-neg'), '差额为负时应输出 is-neg（红）');

$emptyHtml = $render($empty, ['project_id' => 2, 'project_name' => '空项目'], '', $service->threePriceReport(2));
costComparisonCheck(str_contains($emptyHtml, '未接入'), '没有实际记录时页面应显示未接入');
costComparisonCheck(str_contains($emptyHtml, '还没有招标清单'), '空项目页面应提示先导入清单');

// 三价对比：按材料并列清单单价 / 测算单价 / 实际单价，专业导航 + 连续明细表。
$three = $service->threePriceReport(1);
$groupCodes = array_map(static fn (array $g): string => $g['code'], $three['groups']);
costComparisonCheck($groupCodes === ['decor', 'elec', '__cross'], '三价分组应靠专业顺序排列，跨专业垫底');
$threeByMaterial = [];
foreach ($three['rows'] as $threeRow) {
    $threeByMaterial[(int) $threeRow['material_id']] = $threeRow;
}
costComparisonNear(120.0, (float) $threeByMaterial[1]['boq_unit_price'], 'm1 清单单价应为 12000÷100');
costComparisonNear(80.0, (float) $threeByMaterial[1]['measured_unit_cost'], 'm1 测算单价应为组价 80');
costComparisonNear(30.0, (float) $threeByMaterial[1]['actual_unit_price'], 'm1 实际单价应为净额 3000÷100');
// 三价按金额：测算成本＝BOM 单价×测算量（不是清单量）。m1 测算量 90、BOM 80 → 7200，清单合价 12000。
costComparisonNear(12000.0, (float) $threeByMaterial[1]['boq_amount'], 'm1 清单合价应为 12000');
costComparisonNear(90.0, (float) $threeByMaterial[1]['est_qty'], 'm1 测算量应带出 90');
costComparisonNear(7200.0, (float) $threeByMaterial[1]['measured_amount'], 'm1 测算成本应为 80×90');
costComparisonNear(4800.0, (float) $threeByMaterial[1]['diff_cost'], 'm1 清单−测算金额应为 12000−7200');
costComparisonNear(9000.0, (float) $threeByMaterial[1]['diff_actual'], 'm1 清单−实际金额应为 12000−3000');
costComparisonCheck($threeByMaterial[3]['measured_unit_cost'] === null || $threeByMaterial[3]['est_qty'] === null, 'm3 没有测算量，测算成本必须是 null');
costComparisonCheck($threeByMaterial[3]['measured_amount'] === null, 'm3 没有测算量，测算金额应为 null 而不是按清单量算');
costComparisonCheck($threeByMaterial[3]['status'] === 'unestimated', 'm3 已组价但没录测算量，状态应为未测算量');
costComparisonCheck($threeByMaterial[2]['measured_unit_cost'] === null, 'm2 无组价，测算单价必须是 null');
costComparisonNear(200.0, (float) $threeByMaterial[2]['boq_unit_price'], 'm2 清单单价应为 200');
costComparisonCheck($threeByMaterial[4]['group_code'] === '__cross', 'm4 被两个专业引用，应进跨专业组');
costComparisonCheck($three['unlinked_items'] === 1, '未挂材料清单项应计数 1');
// 主页面只做导航：每个专业一张入口卡，指向独立的三价页（不再同页展开所有专业的柱）。
costComparisonCheck(str_contains($html, '?page=cost-comparison-discipline&amp;discipline=decor'), '主页面应有装饰专业三价页入口');
costComparisonCheck(str_contains($html, '?page=cost-comparison-discipline&amp;discipline=elec'), '主页面应有电气专业三价页入口');
costComparisonCheck(!str_contains($html, 'id="tp-decor"'), '主页面不再内联三价柱状图');
costComparisonCheck(str_contains($html, '三价对比'), '页面应渲染三价对比分区');
// 图例开关（2026-12-23）：图例是可点按钮，柱按系列分组，面板与图表根挂上钩子，脚本随页面加载。
costComparisonCheck(str_contains($html, 'data-cmp-panel'), '主页面图表所在面板应挂 data-cmp-panel');
costComparisonCheck(str_contains($html, 'data-cmp-legend') && str_contains($html, 'data-series="income"') && str_contains($html, 'data-series="actual"'), '主页面图例应是带 data-series 的按钮');
costComparisonCheck(str_contains($html, '<g data-series="income" transform='), '主页面清单收入柱应包在 data-series 分组里并按槽位平移');
costComparisonCheck(str_contains($html, 'class="cmp-row" transform='), '主页面每行应包成可重排的 cmp-row 分组');
// 图左侧专业名当入口（2026-12-24）：点了进该专业的三价页；标签带一块透明命中区，整条标签带可点。
costComparisonCheck(
    str_contains($html, '<a class="cmp-label-link" href="?page=cost-comparison-discipline&amp;discipline=decor">'),
    '柱状图左侧专业名应链到该专业三价页'
);
costComparisonCheck(str_contains($html, 'class="cmp-label-hit"'), '标签链接应带透明命中区');
costComparisonCheck(substr_count($html, 'cmp-label-link') >= 2, '第一节每行专业名都应是链接');
costComparisonCheck(str_contains($html, 'data-cmp-layout='), '主页面图表应输出重排用的几何参数');
costComparisonCheck(str_contains($html, 'data-v="') && str_contains($html, 'data-tick="1"'), '主页面收入柱应带原始金额、刻度带比例，供前台按可见系列重定比例尺');
costComparisonCheck(str_contains($html, 'data-cmp-chart'), '主页面图表根应挂 data-cmp-chart');
costComparisonCheck(str_contains($html, 'cost-comparison.js'), '两个报表页都应加载 cost-comparison.js');

// 单专业三价页：只出这一专业的柱与明细，其余专业只作切换导航。
$decorPage = $service->threePriceDiscipline(1, 'decor');
costComparisonCheck($decorPage['group']['code'] === 'decor', '指定专业应返回该专业组');
costComparisonCheck(count($decorPage['rows']) === 2, '装饰页只应有 m1、m2 两个材料');
costComparisonCheck(count($decorPage['groups']) === 3, '切换导航仍应列出全部专业组');
$crossPage = $service->threePriceDiscipline(1, '__cross');
costComparisonCheck($crossPage['group']['code'] === '__cross', '跨专业桶也要能单独成一页');
costComparisonCheck(count($crossPage['rows']) === 1 && (int) $crossPage['rows'][0]['material_id'] === 4, '跨专业页应只有 m4');
$fallbackPage = $service->threePriceDiscipline(1, 'not-a-discipline');
costComparisonCheck($fallbackPage['group']['code'] === 'decor', '专业代码无效时应退回第一个有材料的专业');
$elecPage = $service->threePriceDiscipline(1, 'elec');
costComparisonCheck(count($elecPage['rows']) === 1 && (int) $elecPage['rows'][0]['material_id'] === 3, '电气页应只有灯具一个材料');

$renderDiscipline = static function (array $threePrice, array $project): string {
    $escape = [Support::class, 'escape'];
    $csrfToken = 'cost-comparison-test-token';
    $username = 'admin';
    $canManagePlatform = false;
    $theme = 'light';
    $flash = null;
    $sidebarItems = [];
    $projectDirectory = [];
    $viewData = [
        'title' => '三价对比',
        'currentProject' => $project,
        'threePrice' => $threePrice,
        'discipline' => (string) ($threePrice['group']['code'] ?? ''),
        'moduleAssetVersions' => ['cost-comparison.css' => '1'],
        'nav' => ['projects' => true, 'tenders' => true, 'boqProgress' => true, 'costComparison' => true],
    ];
    extract($viewData, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/modules/material-management/views/cost-comparison-discipline.php';

    return (string) ob_get_clean();
};

$decorHtml = $renderDiscipline($decorPage, ['project_id' => 1, 'project_name' => '测试项目']);
costComparisonCheck(str_contains($decorHtml, '装饰 · 三价对比'), '专业页标题应带专业名');
costComparisonCheck(str_contains($decorHtml, 'cmp-bar-boq') && str_contains($decorHtml, 'cmp-bar-measured'), '专业页应画三种柱');
costComparisonCheck(str_contains($decorHtml, '石膏板吊顶'), '专业页明细应含该专业的材料');
costComparisonCheck(!str_contains($decorHtml, '灯具'), '专业页不应混入别的专业材料');
costComparisonCheck(str_contains($decorHtml, 'is-active'), '当前专业 tab 应高亮');
costComparisonCheck(str_contains($decorHtml, '?page=cost-comparison-discipline&amp;discipline=elec'), '专业页应能切到别的专业');
costComparisonCheck(str_contains($decorHtml, 'material.cost_comparison.discipline.export'), '专业页应有导出 Excel 按钮（提交给单专业导出动作）');
costComparisonCheck(str_contains($decorHtml, 'viewBox="0 0 970 '), '专业页图总宽应固定 970，标签列自适应只挪内部宽度');
costComparisonCheck(str_contains($decorHtml, 'data-series="boq"') && str_contains($decorHtml, 'data-series="measured"') && str_contains($decorHtml, 'data-series="actual"'), '专业页三根柱都要能按系列单独隐藏');
costComparisonCheck(substr_count($decorHtml, 'aria-pressed="true"') === 3, '专业页三个图例初始都应是开启状态');
costComparisonCheck(str_contains($decorHtml, '<g data-series="boq" transform='), '专业页柱与条尾金额应同组并按槽位平移，关掉时一起消失');
costComparisonCheck(str_contains($decorHtml, 'class="cmp-row" transform='), '专业页每行应包成可重排的 cmp-row 分组');
costComparisonCheck(str_contains($decorHtml, 'data-cmp-layout='), '专业页图表应输出重排用的几何参数');
costComparisonCheck(str_contains($decorHtml, 'data-v="') && str_contains($decorHtml, 'data-tick="0.25"'), '专业页柱应带原始金额、刻度带比例，供前台按可见系列重定比例尺');
costComparisonCheck(str_contains($decorHtml, 'title="清单量 − 测算量">量差</th>'), '专业页明细表应在测算量后带量差列（与总表材料明细表同列）');
costComparisonCheck(str_contains($decorHtml, 'is-pos">10.00</span>'), '专业页量差为正应着色为绿（与差额同一套正绿负红）');
$elecHtml = $renderDiscipline($elecPage, ['project_id' => 1, 'project_name' => '测试项目']);
costComparisonCheck(str_contains($elecHtml, '灯具'), '电气页应含灯具');
costComparisonCheck(str_contains($elecHtml, '未测算量'), '电气页 m3 没录测算量，图上应标未测算量');
costComparisonCheck(!str_contains($elecHtml, '石膏板吊顶'), '电气页不应混入装饰材料');

// 导出工作簿：四张表（三个区块 + 三价明细），列头与页面区块一致，合计行在最后一行。
$sheets = $service->exportSheets(1, '测试项目');
costComparisonCheck(count($sheets) === 4, '导出应有四张工作表');
costComparisonCheck($sheets[0]['name'] === '清单与测算成本', '第一张表应是清单与测算成本');
costComparisonCheck($sheets[1]['name'] === '测算与实际成本', '第二张表应是测算与实际成本');
costComparisonCheck($sheets[2]['name'] === '清单与实际成本', '第三张表应是清单与实际成本');
costComparisonCheck($sheets[3]['name'] === '三价对比(按材料)', '第四张表应是三价对比(按材料)');
costComparisonCheck($sheets[3]['headers'][6] === '清单单价' && $sheets[3]['headers'][7] === '清单合价', '三价表应含清单单价与清单合价');
costComparisonCheck($sheets[3]['headers'][8] === '测算量' && $sheets[3]['headers'][9] === '量差' && $sheets[3]['headers'][11] === '测算成本', '三价表测算侧应是测算量、量差、BOM单价×测算量');
costComparisonCheck($sheets[3]['headers'][13] === '清单-测算' && $sheets[3]['headers'][14] === '清单-实际', '三价表最后两条差额应为清单-测算、清单-实际');
costComparisonCheck(count($sheets[3]['rows']) === count($three['rows']), '三价表行数应与三价明细一致');
costComparisonCheck($sheets[0]['headers'][6] === '差额(清单-测算)', '清单与测算表应有差额列');
costComparisonCheck($sheets[0]['headers'][5] === '测算成本(BOM×测算量)', '清单与测算表测算列应标明 BOM×测算量');
costComparisonCheck($sheets[0]['headers'][8] === '未测算量项', '清单与测算表应有未测算量列');
costComparisonCheck(count($sheets[0]['rows']) === 4, '两个专业 + 跨专业 + 合计应为 4 行');
costComparisonCheck($sheets[0]['rows'][2][0] === '跨专业 / 未挂清单', '第三行应是跨专业桶');
costComparisonCheck($sheets[0]['rows'][3][0] === '合计', '最后一行应是合计');
costComparisonNear(7200.0, (float) $sheets[0]['rows'][3][5], '导出合计测算成本应为 7200');
costComparisonCheck($sheets[1]['headers'][0] === '专业', '测算与实际成本表第一列应是专业（与页面第二节同口径）');
costComparisonCheck($sheets[1]['headers'][1] === '测算成本(BOM×测算量)' && $sheets[1]['headers'][2] === '实际成本(净额)', '测算与实际表两列应是测算成本与实际成本');
costComparisonCheck(count($sheets[1]['rows']) === 4, '测算与实际表：两个专业 + 跨专业 + 合计应为 4 行');
$decorRow2 = null;
foreach ($sheets[1]['rows'] as $sheetRow) {
    if ($sheetRow[0] === '装饰') {
        $decorRow2 = $sheetRow;
    }
}
costComparisonCheck($decorRow2 !== null, '测算与实际表应包含装饰专业');
costComparisonNear(7200.0, (float) $decorRow2[1], '装饰行测算成本应是该专业材料的 BOM×测算量合计 7200');
costComparisonNear(4500.0, (float) $decorRow2[2], '装饰行实际成本应是 m1 3000 + m2 1500');
costComparisonNear(2700.0, (float) $decorRow2[3], '装饰行差额应是 7200−4500');
costComparisonCheck($decorRow2[4] === '已对比', '两端都有值的专业状态应是已对比');
$emptySheets = $service->exportSheets(2, '空项目');
costComparisonCheck($emptySheets[1]['rows'] === [], '空项目测算与实际表应为空');
costComparisonCheck($emptySheets[2]['rows'] === [], '空项目柱状图数据应为空');

// 材料明细表带专业列，且按专业顺序排（专业在前、分类在后），和上面两张按专业的图对得上。
$materialDisciplineNames = array_column($service->report(1)['materials'], 'discipline_name');
costComparisonCheck($materialDisciplineNames !== [] && !in_array('', $materialDisciplineNames, true), '材料行应带上专业名');
costComparisonCheck(in_array('装饰', $materialDisciplineNames, true), '单专业材料应落到自己的专业');
costComparisonCheck(in_array('跨专业', $materialDisciplineNames, true), '被两个专业引用的材料应标跨专业');

// 单专业导出：只有一张表、只含本专业材料，列与页面明细表同序，合计行在最后。
$disciplineSheets = $service->disciplineExportSheets(1, '测试项目', 'decor');
costComparisonCheck(count($disciplineSheets) === 1, '单专业导出应只有一张工作表');
costComparisonCheck($disciplineSheets[0]['name'] === '装饰三价对比', '单专业表名应带专业名');
costComparisonCheck($disciplineSheets[0]['headers'][1] === '材料' && $disciplineSheets[0]['headers'][7] === '量差' && $disciplineSheets[0]['headers'][11] === '清单-测算', '单专业表列头应与页面明细表一致（测算量后就该是量差）');
$disciplineCodes = array_column($disciplineSheets[0]['rows'], 0);
costComparisonCheck(in_array('M-001', $disciplineCodes, true), '单专业表应含本专业材料');
costComparisonCheck(!in_array('M-003', $disciplineCodes, true), '单专业表不应混入别的专业材料');
$disciplineByCode = array_column($disciplineSheets[0]['rows'], null, 0);
costComparisonNear(10.0, (float) $disciplineByCode['M-001'][7], '单专业表量差＝清单量100−测算量90');
costComparisonCheck($disciplineByCode['M-002'][7] === '—', '单专业表没录测算量的材料量差写「—」，不按 0 顶');
$disciplineTotal = $disciplineSheets[0]['rows'][count($disciplineSheets[0]['rows']) - 1];
costComparisonCheck($disciplineTotal[0] === '合计', '单专业表最后一行应是合计');
costComparisonCheck(count($disciplineTotal) === count($disciplineSheets[0]['headers']), '单专业表合计行列数应与列头一致');
costComparisonCheck(($disciplineSheets[0]['options']['highlightRows'] ?? []) === [7 + count($disciplineCodes) - 1], '单专业表应高亮合计行');

// 差额着色：导出侧只给差额列加绿/红字，合计行沿用底色但字色跟着方向走。
costComparisonCheck(($sheets[0]['options']['accentCells']['G7'] ?? null) === 'up', '清单与测算表：装饰差额为正应标绿');
costComparisonCheck(($sheets[2]['headers'][3] ?? '') === '差额(清单-实际)', '清单与实际表应带差额列');
$accentCells = $sheets[1]['options']['accentCells'] ?? [];
costComparisonCheck(in_array('up', $accentCells, true), '材料表应有标绿的正差额');
costComparisonCheck(!in_array('down', $accentCells, true), '测试数据没有超支，不应出现红字');
// 量差也是差值：导出侧同样正绿负红（单专业表 H 列、三价表 J 列）。
$qtyDiffAccents = array_filter(
    ($disciplineSheets[0]['options']['accentCells'] ?? []),
    static fn ($tone, $cell) => $tone === 'up' && str_starts_with((string) $cell, 'H'),
    ARRAY_FILTER_USE_BOTH
);
costComparisonCheck($qtyDiffAccents !== [], '单专业表量差为正应标绿（H 列）');
$threeQtyAccents = array_filter(
    ($sheets[3]['options']['accentCells'] ?? []),
    static fn ($tone, $cell) => $tone === 'up' && str_starts_with((string) $cell, 'J'),
    ARRAY_FILTER_USE_BOTH
);
costComparisonCheck($threeQtyAccents !== [], '三价对比表量差为正应标绿（J 列）');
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
