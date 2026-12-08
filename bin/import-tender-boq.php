<?php
declare(strict_types=1);

use ProjectO\Database;
use ProjectO\Environment;
use ProjectO\Modules\MaterialManagement\TenderBoqService;
use ProjectO\Modules\MaterialManagement\TenderBoqXlsxReader;

/**
 * 甲方招标清单批量导入（按专业）。
 *
 * 用法：
 *   php bin/import-tender-boq.php --spec=storage/imports/tender-boq-coding-2026-12.json --dry-run
 *   php bin/import-tender-boq.php --spec=storage/imports/tender-boq-coding-2026-12.json
 *
 * spec 结构（每个 sheet 对应一个专业，专业 code 取自 Disciplines 字典）：
 * {
 *   "project_id": 2,
 *   "file": "/path/to/清单.xlsx",
 *   "sheets": [
 *     {"sheet": "表F1.2.22 分部分项工程综合单价计算表【电气部分】", "discipline": "elec"}
 *   ]
 * }
 */

require dirname(__DIR__) . '/src/Environment.php';
Environment::load(dirname(__DIR__) . '/.env');
require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this importer from the command line.\n");
    exit(1);
}

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--')) {
        [$key, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, true);
        $options[$key] = $value;
    }
}

$specPath = (string) ($options['spec'] ?? '');
if ($specPath === '' || !is_file($specPath)) {
    fwrite(STDERR, "Missing --spec=<json path>.\n");
    exit(1);
}

$spec = json_decode((string) file_get_contents($specPath), true, 512, JSON_THROW_ON_ERROR);
$projectId = (int) ($spec['project_id'] ?? 0);
$file = (string) ($spec['file'] ?? '');
$sheets = $spec['sheets'] ?? [];
$dryRun = array_key_exists('dry-run', $options);

if ($projectId < 1 || $file === '' || !is_array($sheets) || $sheets === []) {
    fwrite(STDERR, "spec must contain project_id, file and sheets[].\n");
    exit(1);
}

$db = Database::connect();
$service = new TenderBoqService($db);
$reader = new TenderBoqXlsxReader($file);

$totalInserted = 0;
$totalUpdated = 0;
$totalSkipped = 0;
$totalAmount = 0.0;
$issues = [];

foreach ($sheets as $entry) {
    $sheet = (string) ($entry['sheet'] ?? '');
    $discipline = (string) ($entry['discipline'] ?? '');

    if (!in_array($sheet, $reader->sheetNames(), true)) {
        fwrite(STDERR, "Sheet not found: {$sheet}\n");
        exit(1);
    }
    if ($discipline === '') {
        fwrite(STDERR, "Missing discipline for sheet: {$sheet}\n");
        exit(1);
    }

    $text = $reader->toTabSeparated($sheet);
    $preview = $service->parse($text);

    $amount = 0.0;
    foreach ($preview['items'] as $item) {
        $amount += (float) $item['quantity'] * (float) $item['unit_price'];
    }
    $totalAmount += $amount;
    $totalSkipped += $preview['skipped'];

    fwrite(STDOUT, sprintf(
        "%-6s items=%4d skipped=%4d amount=%15s\n",
        $discipline,
        count($preview['items']),
        $preview['skipped'],
        number_format($amount, 2, '.', ',')
    ));

    if ($dryRun) {
        foreach ($preview['issues'] as $issue) {
            $issues[] = $discipline . ' → ' . $issue;
        }
        continue;
    }

    $result = $service->import($projectId, $discipline, $text, 'coding-20261208');
    $totalInserted += $result['inserted'];
    $totalUpdated += $result['updated'];
    foreach ($result['issues'] as $issue) {
        $issues[] = $discipline . ' → ' . $issue;
    }
}

fwrite(STDOUT, sprintf("\n合计：%s\n", number_format($totalAmount, 2, '.', ',')));

if ($dryRun) {
    fwrite(STDOUT, "DRY RUN：未写入数据库。\n");
} else {
    fwrite(STDOUT, sprintf("写入完成：新增 %d 条，更新 %d 条，跳过 %d 行。\n", $totalInserted, $totalUpdated, $totalSkipped));
}

if ($issues !== []) {
    fwrite(STDOUT, "\n需要人工确认（" . count($issues) . " 条）：\n");
    foreach ($issues as $issue) {
        fwrite(STDOUT, '  - ' . $issue . "\n");
    }
}