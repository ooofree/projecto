<?php
declare(strict_types=1);

use ProjectO\Contracts\LaborCrewCatalog;
use ProjectO\Contracts\LaborPriceCatalog;
use ProjectO\Contracts\ProjectSpaceCatalog;
use ProjectO\HttpException;
use ProjectO\Modules\LaborActuals\LaborActualsService;

require dirname(__DIR__) . '/vendor/autoload.php';

function laborActualCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function laborActualExpectStatus(callable $operation, int $status, string $message): void
{
    try {
        $operation();
        throw new RuntimeException($message);
    } catch (HttpException $exception) {
        if ($exception->statusCode !== $status) {
            throw $exception;
        }
    }
}

final class TestLaborCrewCatalog implements LaborCrewCatalog
{
    public function activeCrews(int $projectId): array
    {
        return $projectId === 1
            ? [['crew_id' => 3, 'crew_name' => '瓦工一组', 'crew_type_name' => '泥瓦']]
            : [];
    }

    public function findCrew(int $projectId, int $crewId): ?array
    {
        if ($projectId !== 1 || $crewId !== 3) {
            return null;
        }

        return ['crew_id' => 3, 'crew_name' => '瓦工一组', 'crew_type_name' => '泥瓦', 'is_active' => true];
    }
}

final class TestLaborPriceCatalog implements LaborPriceCatalog
{
    public int $resolveCalls = 0;
    public string $unit = '人·天';

    public function laborResources(): array
    {
        return [
            ['catalog_id' => 5, 'name' => '泥瓦人工', 'unit' => $this->unit],
            ['catalog_id' => 6, 'name' => '小时人工', 'unit' => '小时'],
            ['catalog_id' => 7, 'name' => '无工价人工', 'unit' => '天'],
        ];
    }

    public function resolve(int $projectId, int $catalogId, string $workDate): array
    {
        $this->resolveCalls++;
        if ($catalogId === 6) {
            return [
                'status' => 'shared_baseline',
                'catalog_id' => 6,
                'name' => '小时人工',
                'unit' => '小时',
                'unit_price' => '20.0000',
                'currency_code' => 'CNY',
                'pricing_unit' => '小时',
                'price_source' => 'shared_baseline',
                'price_source_id' => 9,
                'reason' => '共享人工基准价',
            ];
        }
        if ($catalogId !== 5) {
            return [
                'status' => 'missing',
                'catalog_id' => $catalogId,
                'name' => 'unknown',
                'unit' => $this->unit,
                'unit_price' => null,
                'currency_code' => null,
                'pricing_unit' => null,
                'price_source' => null,
                'price_source_id' => null,
                'reason' => '未配置工价',
            ];
        }

        return [
            'status' => 'shared_baseline',
            'catalog_id' => 5,
            'name' => '泥瓦人工',
            'unit' => $this->unit,
            'unit_price' => '125.2500',
            'currency_code' => 'CNY',
            'pricing_unit' => $this->unit,
            'price_source' => 'shared_baseline',
            'price_source_id' => 8,
            'reason' => '共享人工基准价',
        ];
    }
}

final class TestLaborSpaceCatalog implements ProjectSpaceCatalog
{
    public function locationCatalog(int $projectId): array
    {
        return ['options' => [], 'labels' => []];
    }

    public function requireLocation(int $projectId, string $type, int $id): array
    {
        if ($projectId !== 1 || $type !== 'building' || $id !== 10) {
            throw new HttpException('楼栋不属于当前项目。', 422);
        }

        return [
            'type' => 'building',
            'id' => 10,
            'label' => 'A楼',
            'building_id' => 10,
            'floor_id' => null,
            'area_id' => null,
            'room_id' => null,
        ];
    }
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE labor_actual_worklogs (
    worklog_id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    building_id INTEGER,
    building_name_snapshot TEXT,
    crew_id INTEGER,
    crew_name_snapshot TEXT,
    crew_type_snapshot TEXT,
    catalog_id INTEGER NOT NULL,
    resource_name_snapshot TEXT NOT NULL,
    work_date TEXT NOT NULL,
    worker_count INTEGER NOT NULL,
    pricing_unit TEXT,
    unit_price TEXT,
    currency_code TEXT,
    amount TEXT,
    price_source TEXT,
    price_source_id INTEGER,
    request_token TEXT NOT NULL UNIQUE,
    description TEXT,
    recorded_by INTEGER NOT NULL,
    updated_by INTEGER NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec('CREATE TABLE labor_actual_worklog_audit (
    change_id INTEGER PRIMARY KEY AUTOINCREMENT,
    worklog_id INTEGER NOT NULL,
    project_id INTEGER NOT NULL,
    changed_by INTEGER NOT NULL,
    changed_at TEXT DEFAULT CURRENT_TIMESTAMP,
    before_values TEXT NOT NULL,
    after_values TEXT NOT NULL
)');
$crewCatalog = new TestLaborCrewCatalog();
$priceCatalog = new TestLaborPriceCatalog();
$service = new LaborActualsService($db, $crewCatalog, $priceCatalog, new TestLaborSpaceCatalog());
$input = [
    'building_id' => '10',
    'crew_id' => '3',
    'catalog_id' => '5',
    'work_date' => '2026-12-15',
    'worker_count' => '3',
    'request_token' => str_repeat('a', 32),
    'description' => '正常施工',
];

$worklogId = $service->create(1, $input, 7);
$record = $service->find(1, $worklogId);
laborActualCheck($record !== null && $record['amount'] === null && $record['unit_price'] === null, 'New labor entries must not calculate or snapshot a price.');
laborActualCheck($record['building_name_snapshot'] === 'A楼', 'Building labels must be snapshotted from the verified project space.');

$priceCatalog->unit = '小时';
$changed = $service->update(1, $worklogId, array_merge($input, ['worker_count' => '4']), 9);
$updated = $service->find(1, $worklogId);
laborActualCheck($changed && $updated !== null && $updated['amount'] === null, 'Corrections must keep labor records independent from price calculation.');
laborActualCheck($priceCatalog->resolveCalls === 0, 'Labor entry must never resolve or require a current rate.');
$audit = $db->query('SELECT before_values, after_values, changed_by FROM labor_actual_worklog_audit')->fetch();
$afterValues = json_decode((string) $audit['after_values'], true, flags: JSON_THROW_ON_ERROR);
laborActualCheck((int) $audit['changed_by'] === 9 && $afterValues['worker_count'] === 4, 'Correction audit must retain before/after values and the editor.');

$auditCountBeforeNoop = (int) $db->query('SELECT COUNT(*) FROM labor_actual_worklog_audit')->fetchColumn();
$unchanged = $service->update(1, $worklogId, array_merge($input, ['worker_count' => '4']), 10);
$auditCountAfterNoop = (int) $db->query('SELECT COUNT(*) FROM labor_actual_worklog_audit')->fetchColumn();
laborActualCheck(
    !$unchanged && $auditCountAfterNoop === $auditCountBeforeNoop,
    'Submitting an unchanged correction must not create another audit entry.'
);

$otherUnitInput = $input;
$otherUnitInput['catalog_id'] = '6';
$otherUnitInput['request_token'] = str_repeat('c', 32);
$otherUnitId = $service->create(1, $otherUnitInput, 7);
$otherUnitRecord = $service->find(1, $otherUnitId);
laborActualCheck($otherUnitRecord !== null && $otherUnitRecord['resource_name_snapshot'] === '小时人工', 'Labor resource selection must not be hidden or rejected by its price unit.');

$priceCatalog->unit = '人·天';
$duplicateInput = $input;
laborActualExpectStatus(
    static fn () => $service->create(1, $duplicateInput, 7),
    409,
    'A repeated form submission must not create a duplicate record.'
);

$noPriceInput = $input;
$noPriceInput['catalog_id'] = '7';
$noPriceInput['request_token'] = str_repeat('b', 32);
$noPriceId = $service->create(1, $noPriceInput, 7);
$noPriceRecord = $service->find(1, $noPriceId);
laborActualCheck($noPriceRecord !== null && $noPriceRecord['unit_price'] === null, 'Labor data must save even when the labor type has no price.');

$noCrewInput = array_merge($input, [
    'building_id' => '',
    'crew_id' => '',
    'catalog_id' => '7',
    'request_token' => str_repeat('d', 32),
]);
$noCrewId = $service->create(1, $noCrewInput, 7);
$noCrewRecord = $service->find(1, $noCrewId);
laborActualCheck($noCrewRecord !== null && $noCrewRecord['crew_id'] === null, 'A labor entry must not require a crew or building assignment.');

$wrongCrewInput = $input;
$wrongCrewInput['crew_id'] = '99';
laborActualExpectStatus(
    static fn () => $service->create(1, $wrongCrewInput, 7),
    422,
    'A crew outside the current project must be rejected.'
);

$wrongBuildingInput = $input;
$wrongBuildingInput['building_id'] = '99';
laborActualExpectStatus(
    static fn () => $service->create(1, $wrongBuildingInput, 7),
    422,
    'A building outside the current project must be rejected.'
);

$badDateInput = $input;
$badDateInput['work_date'] = '2026-02-30';
laborActualExpectStatus(
    static fn () => $service->create(1, $badDateInput, 7),
    422,
    'Invalid calendar dates must be rejected.'
);

$batchFirst = array_merge($input, [
    'building_id' => '',
    'crew_id' => '',
    'request_token' => str_repeat('e', 32),
]);
$batchSecond = array_merge($input, [
    'building_id' => '',
    'crew_id' => '',
    'catalog_id' => '7',
    'request_token' => str_repeat('f', 32),
]);
$batchIds = $service->createBatch(1, [$batchFirst, [], $batchSecond], 7);
laborActualCheck(count($batchIds) === 2, 'Batch save must persist valid rows and ignore fully blank rows.');
$batchCountAfterSuccess = (int) $db->query('SELECT COUNT(*) FROM labor_actual_worklogs')->fetchColumn();
laborActualExpectStatus(
    static fn () => $service->createBatch(1, [$batchFirst, [], $batchSecond], 7),
    409,
    'Resubmitting a successful batch must be rejected by its per-row request tokens.'
);
laborActualCheck(
    (int) $db->query('SELECT COUNT(*) FROM labor_actual_worklogs')->fetchColumn() === $batchCountAfterSuccess,
    'A repeated batch submission must not create additional worklogs.'
);
$batchCountBeforeFailure = (int) $db->query('SELECT COUNT(*) FROM labor_actual_worklogs')->fetchColumn();
$invalidBatchSecond = array_merge($batchSecond, [
    'catalog_id' => '999',
    'request_token' => str_repeat('9', 32),
]);
try {
    $service->createBatch(1, [
        array_merge($batchFirst, ['request_token' => str_repeat('8', 32)]),
        $invalidBatchSecond,
    ], 7);
    throw new RuntimeException('An invalid batch row must reject the entire batch.');
} catch (HttpException $exception) {
    laborActualCheck(
        $exception->statusCode === 422 && str_contains($exception->getMessage(), '第2行'),
        'Batch validation errors must identify the failing row.'
    );
}
$batchCountAfterFailure = (int) $db->query('SELECT COUNT(*) FROM labor_actual_worklogs')->fetchColumn();
laborActualCheck(
    $batchCountAfterFailure === $batchCountBeforeFailure,
    'A failed batch must roll back all earlier rows in the same submission.'
);

echo "Labor actuals tests passed.\n";
