<?php
declare(strict_types=1);

/**
 * Core contract `ProjectO\Contracts\ProjectDirectoryCatalog`:
 *  - active and archived projects are both listed, archived ones with a
 *    「（已归档）」 label suffix so historical records keep a readable name;
 *  - `labels` covers every project (archived included), `options` are safe for
 *    a selection control and carry `archived`/`status`;
 *  - `requireProject()` resolves active and archived projects, rejects invalid
 *    ids (422) and unknown projects (404);
 *  - the catalogue is read-only: listing does not create archive records;
 *  - archiving a project referenced by a reimbursement record keeps the project
 *    row (archive, not delete) and the project stays visible in the catalogue.
 */

use ProjectO\Contracts\ProjectDirectoryCatalog;
use ProjectO\HttpException;
use ProjectO\Modules\ProjectFoundation\ProjectDirectoryCatalogService;
use ProjectO\Modules\ProjectFoundation\ProjectFoundationPlugin;
use ProjectO\Modules\ProjectFoundation\ProjectService;
use ProjectO\Plugin\PluginContext;

require dirname(__DIR__) . '/vendor/autoload.php';

function catalogCheck(bool $condition, string $message): void
{
    $GLOBALS['catalogAssertions'] = ($GLOBALS['catalogAssertions'] ?? 0) + 1;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function catalogExpectHttp(callable $operation, int $status, string $message): void
{
    try {
        $operation();
    } catch (HttpException $exception) {
        if ($exception->statusCode === $status) {
            $GLOBALS['catalogAssertions'] = ($GLOBALS['catalogAssertions'] ?? 0) + 1;
            return;
        }
        throw new RuntimeException($message . '（实际 HTTP ' . $exception->statusCode . '：' . $exception->getMessage() . '）');
    }
    throw new RuntimeException($message . '（未抛出 HttpException）');
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY, project_name TEXT, start_date TEXT, end_date TEXT, status TEXT)');
$db->exec('CREATE TABLE project_foundation_archive_records (
    archive_id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type TEXT,
    entity_id INTEGER,
    project_id INTEGER,
    archived_by INTEGER,
    archived_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (entity_type, entity_id)
)');
// Minimal mirror of the reimbursement record table: only the project_id column
// is needed so ProjectArchiveService::hasReferences() can see the reference.
$db->exec('CREATE TABLE reimbursement_records (
    record_id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NULL
)');

$db->exec("INSERT INTO Projects (project_id, project_name, status) VALUES
    (1, 'Alpha', 'ongoing'),
    (2, 'Beta', 'completed'),
    (3, 'Gamma', 'planning'),
    (4, 'Delta', 'on-hold')");
$db->exec("INSERT INTO project_foundation_archive_records (entity_type, entity_id, project_id, archived_by)
    VALUES ('project', 2, 2, 1), ('project', 4, 4, 1)");

$catalog = new ProjectDirectoryCatalogService($db);
catalogCheck($catalog instanceof ProjectDirectoryCatalog, 'ProjectDirectoryCatalogService 必须实现 ProjectDirectoryCatalog。');

// 1. Active + archived options and full labels.
$directory = $catalog->projectCatalog();
catalogCheck(isset($directory['options'], $directory['labels']), 'projectCatalog() 必须返回 options 与 labels。');
$options = $directory['options'];
$labels = $directory['labels'];
catalogCheck(count($options) === 4, 'options 必须覆盖全部 4 个项目（含归档），实际 ' . count($options) . ' 个。');
$optionIds = array_map(static fn (array $option): int => (int) $option['value'], $options);
sort($optionIds);
catalogCheck($optionIds === [1, 2, 3, 4], 'options 必须包含活动与归档项目的全部 ID。');
$byId = [];
foreach ($options as $option) {
    $byId[(int) $option['value']] = $option;
}
catalogCheck(
    $byId[1]['label'] === 'Alpha'
        && $byId[1]['archived'] === false
        && $byId[1]['status'] === 'ongoing',
    '活动项目选项应带原名、archived=false 与原状态。'
);
catalogCheck(
    $byId[3]['label'] === 'Gamma'
        && $byId[3]['archived'] === false
        && $byId[3]['status'] === 'planning',
    '第二个活动项目选项应正确反映项目状态。'
);
catalogCheck(
    $byId[2]['label'] === 'Beta（已归档）'
        && $byId[2]['archived'] === true
        && $byId[2]['status'] === 'completed',
    '归档项目选项标签必须带「（已归档）」后缀并标记 archived=true。'
);
catalogCheck(
    $byId[4]['label'] === 'Delta（已归档）'
        && $byId[4]['archived'] === true
        && $byId[4]['status'] === 'on-hold',
    '归档项目选项必须保留原状态与归档标记。'
);
$expectedLabels = [1 => 'Alpha', 2 => 'Beta（已归档）', 3 => 'Gamma', 4 => 'Delta（已归档）'];
ksort($expectedLabels);
$actualLabels = $labels;
ksort($actualLabels);
catalogCheck(
    $actualLabels === $expectedLabels,
    'labels 必须覆盖全部项目（归档项目带「（已归档）」），实际：' . json_encode($labels, JSON_UNESCAPED_UNICODE)
);
foreach ($options as $option) {
    catalogCheck(is_int($option['value']), 'option.value 必须是 int。');
    catalogCheck(is_string($option['label']) && $option['label'] !== '', 'option.label 必须是非空字符串。');
    catalogCheck(is_string($option['status']), 'option.status 必须是字符串。');
    catalogCheck(is_bool($option['archived']), 'option.archived 必须是 bool。');
}
// Options must not mutate the store or leak archive rows from other entity types.
$archiveRowsBefore = (int) $db->query("SELECT COUNT(*) FROM project_foundation_archive_records")->fetchColumn();
catalogCheck($archiveRowsBefore === 2, '目录读取前归档记录应为 2 条。');
echo "PASS  projectCatalog(): 活动/归档项目选项、归档标签与 labels 覆盖完整\n";

// 2. requireProject(): active + archived resolution.
$alpha = $catalog->requireProject(1);
catalogCheck(
    $alpha === ['project_id' => 1, 'project_name' => 'Alpha', 'status' => 'ongoing', 'archived' => false],
    'requireProject(1) 应返回活动项目的 ID、名称、状态、归档标记。'
);
$beta = $catalog->requireProject(2);
catalogCheck(
    $beta === ['project_id' => 2, 'project_name' => 'Beta', 'status' => 'completed', 'archived' => true],
    'requireProject(2) 应返回归档项目并标记 archived=true。'
);
echo "PASS  requireProject(): 活动与归档项目均可解析\n";

// 3. Invalid ids (422) and unknown projects (404) never leak or resolve.
catalogExpectHttp(static fn () => $catalog->requireProject(0), 422, '项目 ID 0 必须按 422 拒绝。');
catalogExpectHttp(static fn () => $catalog->requireProject(-5), 422, '负数项目 ID 必须按 422 拒绝。');
catalogExpectHttp(static fn () => $catalog->requireProject(999), 404, '不存在的项目必须按 404 拒绝。');
echo "PASS  requireProject(): 非法 ID 422、不存在项目 404\n";

// 4. Read-only: catalog reads never write archive rows.
$archiveRowsAfter = (int) $db->query("SELECT COUNT(*) FROM project_foundation_archive_records")->fetchColumn();
catalogCheck($archiveRowsAfter === $archiveRowsBefore, '目录读取不得写入归档记录。');
catalogCheck((int) $db->query("SELECT COUNT(*) FROM Projects")->fetchColumn() === 4, '目录读取不得改动项目表。');
echo "PASS  目录读取为纯只读（不写归档/项目表）\n";

// 5. project.foundation publishes the contract (manifest + plugin wiring).
$manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/modules/project-foundation/plugin.json'), true);
catalogCheck(
    is_array($manifest['provides'] ?? null) && in_array(ProjectDirectoryCatalog::class, $manifest['provides'], true),
    'project.foundation/plugin.json 必须在 provides 中声明 ProjectDirectoryCatalog。'
);
$plugin = new ProjectFoundationPlugin(new PluginContext($db, dirname(__DIR__) . '/modules/project-foundation'));
$published = $plugin->publishedService(ProjectDirectoryCatalog::class);
catalogCheck($published instanceof ProjectDirectoryCatalog, 'project.foundation 必须发布 ProjectDirectoryCatalog 实现。');
catalogCheck(
    $published->projectCatalog()['labels'][2] === 'Beta（已归档）',
    '发布出的目录实现应返回与直接构造一致的归档标签。'
);
echo "PASS  project.foundation 声明并发布 ProjectDirectoryCatalog\n";

// 6. Archived projects are retained: archiving a project referenced by a
// reimbursement record keeps the row (never hard-deletes it), and the project
// remains selectable/labeled in the catalogue.
$db->exec('INSERT INTO reimbursement_records (record_id, project_id) VALUES (1, 3)');
$projectService = new ProjectService($db);
$outcome = $projectService->deleteOrArchive(3, 1);
catalogCheck($outcome === 'archived', '被报销记录引用的项目删除时必须归档而不是硬删除，实际：' . $outcome);
catalogCheck(
    (int) $db->query('SELECT COUNT(*) FROM Projects WHERE project_id = 3')->fetchColumn() === 1,
    '归档后项目行必须保留。'
);
catalogCheck(
    (int) $db->query('SELECT COUNT(*) FROM reimbursement_records WHERE record_id = 1 AND project_id = 3')->fetchColumn() === 1,
    '归档项目时不得删除或改写引用它的报销记录。'
);
$afterArchive = $catalog->projectCatalog();
catalogCheck(
    $afterArchive['labels'][3] === 'Gamma（已归档）',
    '归档后的项目仍应出现在 labels 中并带「（已归档）」。'
);
$archivedOption = null;
foreach ($afterArchive['options'] as $option) {
    if ((int) $option['value'] === 3) {
        $archivedOption = $option;
    }
}
catalogCheck(
    $archivedOption !== null
        && $archivedOption['label'] === 'Gamma（已归档）'
        && $archivedOption['archived'] === true
        && $archivedOption['status'] === 'planning',
    '归档后的项目必须作为归档选项保留（archived=true，保留原状态）。'
);
catalogCheck(
    $catalog->requireProject(3)['archived'] === true,
    '归档后 requireProject() 应返回 archived=true，历史记录仍可校验引用。'
);
echo "PASS  被报销记录引用的项目归档时保留（归档而非删除，目录中仍可见）\n";

// 7. Unreferenced projects are still hard-deleted and disappear from the
// catalogue; archiving is driven by references, not by this module.
$deleted = $projectService->deleteOrArchive(1, 1);
catalogCheck($deleted === 'deleted', '无引用项目应被硬删除，实际：' . $deleted);
$afterDelete = $catalog->projectCatalog();
catalogCheck(
    !isset($afterDelete['labels'][1]),
    '硬删除后的项目不得再出现在 labels 中。'
);
catalogExpectHttp(static fn () => $catalog->requireProject(1), 404, '硬删除后的项目必须按 404 拒绝。');
echo "PASS  仅归档被引用的项目，无引用项目仍可删除并退出目录\n";

echo 'Project directory catalog tests passed (' . (int) ($GLOBALS['catalogAssertions'] ?? 0) . " assertions).\n";
