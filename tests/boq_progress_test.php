<?php
declare(strict_types=1);

use ProjectO\HttpException;
use ProjectO\Modules\MaterialManagement\BoqProgressService;
use ProjectO\Modules\MaterialManagement\TenderBoqService;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Support;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 清单进度驱动器服务测试（sqlite 内存库）。
 *
 * 覆盖：双口径算法（金额加权 / 按项完成度，每项权重 1）、计划目标插值、状态判定、
 * 分组建树与排序、单条保存的字段校验、组级排期与清除、导出列数、备份载荷、页面渲染。
 * 与工程消项的关系只验证“不参与计算”，不做任何联动断言——联动本身就是错的。
 */
function boqProgressCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function boqProgressExpectStatus(callable $operation, int $status, string $message): void
{
    try {
        $operation();
    } catch (HttpException $exception) {
        boqProgressCheck($exception->statusCode === $status, $message . '（实际状态码 ' . $exception->statusCode . '）');
        return;
    }
    throw new RuntimeException($message . '（没有抛出异常）');
}

function boqProgressRenderView(PluginResponse $response): string
{
    boqProgressCheck($response->type === 'view' && $response->viewPath !== null, '期望渲染视图响应。');

    $escape = [Support::class, 'escape'];
    $csrfToken = 'boq-progress-test-token';
    $username = 'admin';
    $canManagePlatform = false;
    $theme = 'light';
    $flash = null;
    $viewData = $response->data;
    extract($viewData, EXTR_SKIP);
    ob_start();
    require $response->viewPath;

    return (string) ob_get_clean();
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$db->exec('CREATE TABLE Projects (
    project_id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_name TEXT NOT NULL,
    status TEXT,
    start_date TEXT,
    end_date TEXT
)');
$db->exec('CREATE TABLE Users (
    user_id INTEGER PRIMARY KEY,
    username TEXT,
    display_name TEXT,
    is_active INTEGER NOT NULL DEFAULT 1
)');
$db->exec('CREATE TABLE Disciplines (
    discipline_code TEXT PRIMARY KEY,
    discipline_name TEXT NOT NULL,
    display_order INTEGER NOT NULL DEFAULT 500
)');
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
    remark TEXT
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
$db->exec('CREATE TABLE project_closeout_items (
    item_id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    material_id INTEGER,
    status TEXT
)');

$db->exec("INSERT INTO Projects (project_id, project_name, status) VALUES (1, '测试项目', 'ongoing')");
$db->exec("INSERT INTO Users (user_id, username, display_name) VALUES (7, 'pm', '项目经理')");
$db->exec("INSERT INTO Disciplines (discipline_code, discipline_name, display_order) VALUES
    ('decor', '装饰', 1), ('elec', '电气', 4)");

$today = date('Y-m-d');
$start10 = date('Y-m-d', strtotime('-10 days'));
$end10 = date('Y-m-d', strtotime('+10 days'));
$yesterday = date('Y-m-d', strtotime('-1 day'));

$insertItem = $db->prepare(
    'INSERT INTO Tender_Boq_Items
        (boq_item_id, project_id, discipline_code, group_path, seq_no, item_code, item_name, work_desc, unit, quantity, unit_price, material_id)
     VALUES (:id, 1, :discipline, :group_path, :seq, :code, :name, :work_desc, :unit, :qty, :price, :material_id)'
);
foreach ([
    // id, disc,      group,        seq, code,       name,          unit, qty,  price, material, desc
    [1, 'decor', '墙面工程', 1, 'A-01', '墙面腻子', 'm2', 100, 100, null, '1、基层清理；2、满刮腻子两遍；3、砂纸打磨。'],
    [2, 'decor', '墙面工程', 2, 'A-02', '墙面乳胶漆', 'm2', 100, 300, null, null],
    [3, 'decor', null, 3, 'A-03', '踢脚线', 'm', 50, 20, null, null],
    [4, 'elec', '电气系统-照明', 4, 'B-01', '筒灯', '个', 10, 50, 88, null],
] as [$id, $disc, $group, $seq, $code, $name, $unit, $qty, $price, $material, $desc]) {
    $insertItem->execute([
        'id' => $id,
        'discipline' => $disc,
        'group_path' => $group,
        'seq' => $seq,
        'code' => $code,
        'name' => $name,
        'work_desc' => $desc,
        'unit' => $unit,
        'qty' => $qty,
        'price' => $price,
        'material_id' => $material,
    ]);
}

$insertProgress = $db->prepare(
    'INSERT INTO Tender_Boq_Progress (project_id, boq_item_id, percent, planned_start_date, planned_end_date)
     VALUES (1, :id, :percent, :start, :end)'
);
// 1 已完成；2 做到一半且未排计划；3 计划已过期仍为 0（逾期未开始）；4 计划进行中但落后（滞后）。
$insertProgress->execute(['id' => 1, 'percent' => 100, 'start' => null, 'end' => null]);
$insertProgress->execute(['id' => 2, 'percent' => 50, 'start' => null, 'end' => null]);
$insertProgress->execute(['id' => 3, 'percent' => 0, 'start' => $yesterday, 'end' => $yesterday]);
$insertProgress->execute(['id' => 4, 'percent' => 30, 'start' => $start10, 'end' => $end10]);

// 消项数据只为验证“只读对照列”，不参与任何完成度计算。
$db->exec("INSERT INTO project_closeout_items (project_id, material_id, status) VALUES (1, 88, 'closed'), (1, 88, 'pending')");

$service = new BoqProgressService($db, new TenderBoqService($db));

// ---- 双口径与状态 ----
$overall = $service->overall(1);
boqProgressCheck($overall['items'] === 4, '条目数应为 4。');
boqProgressCheck(abs($overall['amount'] - 41500.0) < 0.01, '清单合价应为 41500。');
boqProgressCheck($overall['wavg'] === 60.6, '金额加权应为 60.6%，实际 ' . var_export($overall['wavg'], true));
boqProgressCheck(abs($overall['doneAmount'] - 10000.0) < 0.01, '已完成产值应只算 state=done 的行。');
boqProgressCheck($overall['unplanned'] === 2, '未排计划应为 2 条（1、2）。');
boqProgressCheck($overall['overdue'] === 1, '逾期未开始应为 1 条。');
boqProgressCheck($overall['lagging'] === 1, '滞后应为 1 条。');

// 按项口径：每项权重恒为 1 → (100 + 50 + 0 + 30) / 4 = 45.0，与金额口径 60.6 必须不同。
boqProgressCheck($overall['countWavg'] === 45.0, '按项完成度应为 45.0%，实际 ' . var_export($overall['countWavg'], true));
boqProgressCheck($overall['countWavg'] === $overall['avg'], '按项完成度应与条目平均同值（同一算式，不再重复展示）。');
boqProgressCheck(!array_key_exists('units', $overall), '不应再按单位/数量分桶加权。');

// ---- 建树与排序 ----
$board = $service->board(1);
boqProgressCheck(count($board['disciplines']) === 2, '应有两个专业分组。');
boqProgressCheck($board['disciplines'][0]['code'] === 'decor', '专业应按 display_order 排序，装饰在前。');
$decorGroups = array_column($board['disciplines'][0]['groups'], 'path');
boqProgressCheck($decorGroups === ['墙面工程', '未分组'], '分组顺序应按组内最小序号，空分组显示为「未分组」。实际：' . implode(',', $decorGroups));
$wallStats = $board['disciplines'][0]['groups'][0]['stats'];
boqProgressCheck($wallStats['wavg'] === 62.5, '墙面工程金额加权应为 62.5%。');
boqProgressCheck($wallStats['items'] === 2, '墙面工程应为 2 条。');
$lightGroup = $board['disciplines'][1]['groups'][0];
boqProgressCheck($lightGroup['segments']['family'] === '电气系统', '带「-」的分组应拆出族名，便于折叠阅读。');
boqProgressCheck($lightGroup['segments']['leaf'] === '照明', '分组叶名应为「照明」。');
boqProgressCheck($board['disciplines'][1]['groups'][0]['closeout'] === ['done' => 1, 'total' => 2], '消项摘要只做只读统计。');
boqProgressCheck($lightGroup['rows'][0]['target'] === 50.0, '计划过半时目标应为 50.0%。');

// ---- 筛选不改总数 ----
$filtered = $service->board(1, 'elec', '');
boqProgressCheck($filtered['totalCount'] === 4 && $filtered['visibleCount'] === 1, '筛选只改可见集合，不改项目总数。');
$searched = $service->board(1, '', '乳胶漆');
boqProgressCheck($searched['visibleCount'] === 1, '搜索应按名称命中 1 条。');

// ---- 单条保存：只写进度，不动清单字段 ----
$saved = $service->saveItem(1, 2, ['percent' => 65, 'planned_start_date' => $start10, 'planned_end_date' => $end10], 7);
boqProgressCheck((float) $saved['percent'] === 65.0, '保存后完成度应为 65。');
boqProgressCheck($saved['state'] === 'doing', '65% 高于目标 50%，应回到进行中。实际：' . $saved['state']);
boqProgressCheck($saved['updated_by_name'] === '项目经理', '应带出更新人显示名。');

$itemAfter = $db->query('SELECT item_name, quantity, unit_price FROM Tender_Boq_Items WHERE boq_item_id = 2')->fetch();
boqProgressCheck($itemAfter['item_name'] === '墙面乳胶漆' && (float) $itemAfter['quantity'] === 100.0, '保存进度不得改动清单字段。');

// 只提交百分比时保留原计划日期。
$service->saveItem(1, 2, ['percent' => 70], 7);
$kept = $db->query('SELECT planned_start_date, planned_end_date FROM Tender_Boq_Progress WHERE boq_item_id = 2')->fetch();
boqProgressCheck($kept['planned_start_date'] === $start10 && $kept['planned_end_date'] === $end10, '只改完成度不应清掉原有排期。');

boqProgressExpectStatus(
    fn () => $service->saveItem(1, 2, ['percent' => 120], 7),
    422,
    '超过 100% 的完成度应被拒绝。'
);
boqProgressExpectStatus(
    fn () => $service->saveItem(1, 2, ['percent' => 10, 'planned_start_date' => $end10, 'planned_end_date' => $start10], 7),
    422,
    '计划开始晚于完成应被拒绝。'
);
boqProgressExpectStatus(
    fn () => $service->saveItem(1, 999, ['percent' => 10], 7),
    404,
    '不属于当前项目的清单项应返回 404。'
);

// ---- 组级排期 ----
$planned = $service->planGroup(1, '墙面工程', 'decor', $start10, $end10, 7);
boqProgressCheck($planned === 2, '组级排期应命中 2 条，实际 ' . $planned . '。');
$plannedCount = (int) $db->query("SELECT COUNT(*) FROM Tender_Boq_Progress WHERE planned_start_date = '{$start10}' AND boq_item_id IN (1, 2)")->fetchColumn();
boqProgressCheck($plannedCount === 2, '两条墙面清单项都应写入同一计划。');

$cleared = $service->clearGroupPlan(1, '墙面工程', 'decor', 7);
boqProgressCheck($cleared === 2, '清除排期应命中 2 条，实际 ' . $cleared . '。');
$percentKept = (float) $db->query('SELECT percent FROM Tender_Boq_Progress WHERE boq_item_id = 2')->fetchColumn();
boqProgressCheck($percentKept === 70.0, '清除排期不得动完成度。');

// ---- 导出列 ----
$groupRows = $service->groupExportRows(1);
boqProgressCheck(count($groupRows) === 3, '分组导出行数应等于分组数 3。');
foreach ($groupRows as $row) {
    boqProgressCheck(count($row) === 16, '分组导出应为 16 列。');
}
$detailRows = $service->detailExportRows(1);
boqProgressCheck(count($detailRows) === 4, '明细导出应 4 行。');
foreach ($detailRows as $row) {
    boqProgressCheck(count($row) === 19, '明细导出应为 19 列。');
}
$elecRows = $service->detailExportRows(1, 'elec');
boqProgressCheck(count($elecRows) === 1, '按专业导出应只留该专业的行。');

// ---- 形象进度确认单：只取金额加权，一行一个分组 ----
$imageRows = $service->imageProgressRows(1);
boqProgressCheck(count($imageRows) === count($groupRows), '形象进度行数应与分组数一致。');
foreach ($imageRows as $row) {
    boqProgressCheck(($row['unit'] ?? '') === '项', '形象进度单位恒为「项」。');
    boqProgressCheck((bool) preg_match('/^完成\d+(\.\d)?%$/u', (string) $row['progress']), '形象进度应形如「完成85%」，实际：' . $row['progress']);
    boqProgressCheck(($row['note'] ?? '') !== '', '备注不应为空。');
}
$imagePercent = [];
foreach ($imageRows as $row) {
    $imagePercent[(string) $row['name']] = (float) $row['percent'];
}
foreach ($service->groupExportRows(1) as $groupRow) {
    $path = (string) $groupRow[1];
    if (!array_key_exists($path, $imagePercent)) {
        continue; // 未分组兜底桶导出有行，确认单只写真实分组。
    }
    boqProgressCheck(
        abs((float) $groupRow[10] - $imagePercent[$path]) < 0.11,
        '确认单百分比应等于同一分组的金额加权百分比（' . $path . '）。'
    );
}

// ---- 备份 / 恢复 ----
$payload = $service->backup(1, '测试项目');
boqProgressCheck($payload['format'] === 'project_o.boq_progress.backup', '备份应带固定 format 标识。');
boqProgressCheck($payload['project_name'] === '测试项目' && $payload['count'] === 4, '备份应自包含项目名与条目数。');
boqProgressCheck(isset($payload['items'][0]['unit_price'], $payload['items'][0]['amount']), '备份条目应带单价与合价，便于离线核对。');

$db->exec('UPDATE Tender_Boq_Progress SET percent = 0, planned_start_date = NULL, planned_end_date = NULL');
$restore = $service->restore(1, $payload, 7);
boqProgressCheck($restore['matched'] === 4 && $restore['missing'] === 0, '恢复应匹配全部 4 条。');
$restoredPercent = (float) $db->query('SELECT percent FROM Tender_Boq_Progress WHERE boq_item_id = 2')->fetchColumn();
boqProgressCheck($restoredPercent === 70.0, '恢复后完成度应回到备份值 70。');

boqProgressExpectStatus(
    fn () => $service->restore(1, ['format' => 'x', 'items' => 'nope'], 7),
    422,
    'items 不是数组应被拒绝。'
);
boqProgressExpectStatus(
    fn () => $service->restore(1, ['project_id' => 2, 'items' => []], 7),
    422,
    '跨项目的备份应被拒绝。'
);

// ---- 清空 ----
$resetCount = $service->resetProject(1, 7);
boqProgressCheck($resetCount === 4, '清空应覆盖本项目 4 条。');
boqProgressCheck($service->overall(1)['wavg'] === 0.0, '清空后金额加权应为 0。');

// ---- 页面渲染 ----
$pluginResponse = PluginResponse::view(__DIR__ . '/../modules/material-management/views/boq-progress.php', [
    'title' => '清单进度驱动器',
    'currentProject' => ['project_id' => 1, 'project_name' => '测试项目'],
    'disciplines' => [['discipline_code' => 'decor', 'discipline_name' => '装饰']],
    'board' => $service->board(1),
    'filters' => ['discipline' => '', 'search' => ''],
    'canEdit' => true,
    'moduleAssetVersions' => ['boq-progress.js' => '1', 'boq-progress.css' => '1'],
    'nav' => ['projects' => true, 'tenders' => true, 'boqProgress' => true],
]);
$html = boqProgressRenderView($pluginResponse);
foreach ([
    '清单进度驱动器',
    '金额加权',
    '按项完成度',
    'boqprog-group',
    'data-row',
    'data-row-flag',
    'data-slider',
    'boqprog-slider__thumb',
    'data-row-desc',
    '满刮腻子两遍',
    'data-save-all',
    'boq-progress.js',
    'boq-progress.css',
    '消项',
] as $needle) {
    boqProgressCheck(str_contains($html, $needle), '页面应包含「' . $needle . '」。');
}
boqProgressCheck(!str_contains($html, '由 beginTransaction'), '页面不应出现脚本拼接痕迹。');
// 端点渲染：0% 时填充块必须隐藏且宽度精确到两位小数（不能带千分位逗号，否则样式失效变满格）。
boqProgressCheck(str_contains($html, 'data-empty="1"'), '0% 的进度条应带空标记。');
boqProgressCheck(str_contains($html, 'style="width:0.00%"'), '进度条宽度应输出无逗号的精确百分比。');
// 行内滑块：填充与手柄同源（都读 --p），行内不再写死 width，避免两套数据源各自为政。
boqProgressCheck(str_contains($html, 'class="boqprog-slider" data-slider style="--p:'), '行内滑块应以 --p 输出初始百分比。');
boqProgressCheck(!preg_match('/data-row-bar[^>]*style="width/', $html), '行内滑块填充不应再写死 width。');
// 专业层必须有自己的一对条（金额加权 + 按项），专业汇总不能借用第一个分组的条。
boqProgressCheck(str_contains($html, 'boqprog-discipline__bars'), '专业行应输出自己的双口径条。');
$css = (string) file_get_contents(dirname(__DIR__) . '/modules/material-management/public/boq-progress.css');
boqProgressCheck(str_contains($css, 'width: calc(var(--p, 0) * 1%)'), '行内填充宽度应由 --p 驱动。');
boqProgressCheck(str_contains($css, '(100% - 22px) * var(--p, 0) / 100'), '手柄行程应扣掉左右内缩与手柄自身宽度，两端不越界。');
$js = (string) file_get_contents(dirname(__DIR__) . '/modules/material-management/public/boq-progress.js');
boqProgressCheck(str_contains($js, "closest('[data-stat-scope], [data-scope]') === node"), '统计刷新必须只改归自己管的节点，不能刷到内层分组。');
// 折叠：默认必须全体一致（不再按「有没有进行中」各开一半），开合记忆存在浏览器里。
boqProgressCheck(
    preg_match_all('/data-group-card[^>]*data-open="1"/', $html) === 0,
    '无筛选时所有分组应统一收起，不应有分组默认展开。'
);
boqProgressCheck(str_contains($js, 'boq-progress:fold:v1:'), '折叠状态应按项目存 localStorage，刷新后恢复。');
boqProgressCheck(str_contains($js, 'config.filterActive'), '筛选视图由服务端统一展开，前端不应再套用记忆。');
boqProgressCheck(str_contains($js, 'setGroupOpen(card, remembered === 1, false)'), '加载时应按记忆回填且不回写。');
// 筛选视图：命中分组统一展开，并把 filterActive 交给前端（此时不套记忆）。
$filteredResponse = PluginResponse::view(__DIR__ . '/../modules/material-management/views/boq-progress.php', [
    'title' => '清单进度驱动器',
    'currentProject' => ['project_id' => 1, 'project_name' => '测试项目'],
    'disciplines' => [['discipline_code' => 'decor', 'discipline_name' => '装饰']],
    'board' => $service->board(1, 'decor'),
    'filters' => ['discipline' => 'decor', 'search' => ''],
    'canEdit' => true,
    'moduleAssetVersions' => ['boq-progress.js' => '1', 'boq-progress.css' => '1'],
    'nav' => ['projects' => true, 'tenders' => true, 'boqProgress' => true],
]);
$filteredHtml = boqProgressRenderView($filteredResponse);
boqProgressCheck(
    preg_match_all('/data-group-card[^>]*data-open="0"/', $filteredHtml) === 0,
    '筛选时所有命中分组应统一展开。'
);
boqProgressCheck(preg_match_all('/data-group-card[^>]*data-open="1"/', $filteredHtml) >= 1, '筛选时分组应以展开状态渲染。');
boqProgressCheck(str_contains($filteredHtml, '"filterActive":true'), '筛选时应把 filterActive 传给前端。');
boqProgressCheck(str_contains($html, '"projectId":1'), '折叠记忆的键要带项目号，切项目不串。');

echo "Boq progress tests passed.\n";
