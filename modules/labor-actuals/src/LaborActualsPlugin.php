<?php
declare(strict_types=1);

namespace ProjectO\Modules\LaborActuals;

use ProjectO\Contracts\LaborCrewCatalog;
use ProjectO\Contracts\LaborPriceCatalog;
use ProjectO\Contracts\ProjectSpaceCatalog;
use ProjectO\HttpException;
use ProjectO\Plugin\PluginContext;
use ProjectO\Plugin\PluginInterface;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Plugin\SidebarNavigationProvider;
use ProjectO\Support;

final class LaborActualsPlugin implements PluginInterface, SidebarNavigationProvider
{
    private const MIGRATION = 'labor.actuals/202612150001_labor_actual_worklogs.sql';

    private LaborActualsService $actuals;
    private LaborCrewCatalog $crews;
    private LaborPriceCatalog $prices;
    private ProjectSpaceCatalog $spaces;

    public function __construct(private readonly PluginContext $context)
    {
        $this->crews = $context->service(LaborCrewCatalog::class);
        $this->prices = $context->service(LaborPriceCatalog::class);
        $this->spaces = $context->service(ProjectSpaceCatalog::class);
        $this->actuals = new LaborActualsService($context->db, $this->crews, $this->prices, $this->spaces);
    }

    public function dispatch(string $handler, array $input): PluginResponse
    {
        return match ($handler) {
            'index' => $this->index($input),
            'save' => $this->save($input),
            'update' => $this->update($input),
            default => throw new HttpException('未找到对应操作。', 404),
        };
    }

    private function index(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'view_labor_actuals');
        $this->requireMigration();
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $offset = $this->optionalOffset($input['offset'] ?? null);
        $data = $this->actuals->pageData($projectId, $offset);
        $editId = $this->optionalId($input['edit'] ?? null);
        $editRecord = $editId === null ? null : $this->actuals->find($projectId, $editId);
        if ($editId !== null && $editRecord === null) {
            throw new HttpException('每日劳务记录不存在或不属于当前项目。', 404);
        }

        $buildingOptions = [];
        foreach ($this->spaces->locationCatalog($projectId)['options'] as $option) {
            if ($option['type'] === 'building') {
                $buildingOptions[] = $option;
            }
        }
        $laborResources = array_values(array_filter(
            $this->prices->laborResources(),
            static fn (array $resource): bool => $resource['unit'] === '人·天'
        ));

        return $this->context->view('labor-actuals.php', [
            'title' => '每日劳务实耗',
            'currentProject' => $project,
            'records' => $data['records'],
            'summaries' => $data['summaries'],
            'total' => $data['total'],
            'offset' => $data['offset'],
            'buildingOptions' => $buildingOptions,
            'crews' => $this->crews->activeCrews($projectId),
            'laborResources' => $laborResources,
            'editRecord' => $editRecord,
            'canEdit' => Support::hasPermission($this->context->db, 'manage_labor_actuals'),
            'submissionToken' => bin2hex(random_bytes(16)),
        ]);
    }

    private function save(array $input): PluginResponse
    {
        $projectId = $this->currentProjectIdForWrite();
        $id = $this->actuals->create($projectId, $input, $this->userId());
        Support::audit($this->context->db, 'labor.actual.create', 'Daily labor worklog ' . $id . ' recorded.');
        Support::flash('每日劳务实耗已登记。');

        return PluginResponse::redirect('?page=labor-actuals');
    }

    private function update(array $input): PluginResponse
    {
        $projectId = $this->currentProjectIdForWrite();
        $id = $this->requiredId($input['worklog_id'] ?? null);
        $changed = $this->actuals->update($projectId, $id, $input, $this->userId());
        if ($changed) {
            Support::audit($this->context->db, 'labor.actual.update', 'Daily labor worklog ' . $id . ' corrected.');
            Support::flash('每日劳务实耗已更正，前后值已留存审计。');
        } else {
            Support::flash('记录没有变化，未新增更正审计。');
        }

        return PluginResponse::redirect('?page=labor-actuals');
    }

    private function currentProjectIdForWrite(): int
    {
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'view_labor_actuals');
        Support::requirePermission($this->context->db, 'manage_labor_actuals');
        $this->requireMigration();

        return (int) $this->context->requireCurrentProject()['project_id'];
    }

    private function requireMigration(): void
    {
        $driver = (string) $this->context->db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $tableExists = (int) $this->context->db->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'ProjectO_Migrations'"
            )->fetchColumn() > 0;
        } elseif ($driver === 'sqlite') {
            $statement = $this->context->db->prepare(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ProjectO_Migrations'"
            );
            $statement->execute();
            $tableExists = $statement->fetchColumn() !== false;
        } else {
            throw new HttpException('当前数据库驱动不支持每日劳务迁移状态检查。', 503);
        }

        if (!$tableExists) {
            throw $this->migrationRequired();
        }

        $statement = $this->context->db->prepare(
            'SELECT 1 FROM ProjectO_Migrations WHERE migration = :migration'
        );
        $statement->execute(['migration' => self::MIGRATION]);
        if ($statement->fetchColumn() === false) {
            throw $this->migrationRequired();
        }
    }

    private function migrationRequired(): HttpException
    {
        return new HttpException(
            '每日劳务实耗数据库迁移尚未应用。请先运行 labor.actuals 插件迁移，再重试。',
            503
        );
    }

    private function userId(): int
    {
        return (int) ($_SESSION['user_id'] ?? 0);
    }

    private function requiredId(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException('记录编号无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException('记录编号无效。', 422);
        }

        return $id;
    }

    private function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_string($value) && !is_int($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : $id;
    }

    private function optionalOffset(mixed $value): int
    {
        $offset = $this->optionalId($value);

        return $offset === null ? 0 : min(10000000, $offset);
    }

    public function sidebarItems(): array
    {
        if (!Support::hasPermission($this->context->db, 'view_projects')
            || !Support::hasPermission($this->context->db, 'view_labor_actuals')) {
            return [];
        }

        return [[
            'group' => 'actuals',
            'page' => 'labor-actuals',
            'label' => '每日劳务实耗',
            'icon' => '♧',
            'order' => 20,
        ]];
    }
}
