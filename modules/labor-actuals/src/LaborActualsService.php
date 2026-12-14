<?php
declare(strict_types=1);

namespace ProjectO\Modules\LaborActuals;

use PDO;
use ProjectO\Contracts\LaborCrewCatalog;
use ProjectO\Contracts\LaborPriceCatalog;
use ProjectO\Contracts\ProjectSpaceCatalog;
use ProjectO\HttpException;
use Throwable;

final class LaborActualsService
{
    private const MAX_BATCH_ROWS = 100;

    public function __construct(
        private readonly PDO $db,
        private readonly LaborCrewCatalog $crews,
        private readonly LaborPriceCatalog $prices,
        private readonly ProjectSpaceCatalog $spaces
    ) {
    }

    /** @param array<string, mixed> $data */
    public function create(int $projectId, array $data, int $userId): int
    {
        $values = $this->validatedValues($projectId, $data, null);
        $requestToken = $this->requiredRequestToken($data['request_token'] ?? null);
        $duplicate = $this->db->prepare(
            'SELECT worklog_id FROM labor_actual_worklogs WHERE request_token = :request_token'
        );
        $duplicate->execute(['request_token' => $requestToken]);
        if ($duplicate->fetchColumn() !== false) {
            throw new HttpException('这次登记已提交过，请刷新列表后核对记录。', 409);
        }
        $statement = $this->db->prepare(
            'INSERT INTO labor_actual_worklogs
                (project_id, building_id, building_name_snapshot, crew_id, crew_name_snapshot,
                 crew_type_snapshot, catalog_id, resource_name_snapshot, work_date, worker_count,
                 pricing_unit, unit_price, currency_code, amount, price_source, price_source_id,
                 request_token, description, recorded_by, updated_by)
             VALUES
                (:project_id, :building_id, :building_name, :crew_id, :crew_name,
                 :crew_type, :catalog_id, :resource_name, :work_date, :worker_count,
                 :pricing_unit, :unit_price, :currency, :amount, :price_source, :price_source_id,
                 :request_token, :description, :user_id, :user_id_updated)'
        );
        try {
            $statement->execute($values + [
                'project_id' => $projectId,
                'request_token' => $requestToken,
                'user_id' => $userId,
                'user_id_updated' => $userId,
            ]);
        } catch (\PDOException $exception) {
            $duplicate->execute(['request_token' => $requestToken]);
            if ($duplicate->fetchColumn() !== false) {
                throw new HttpException('这次登记已提交过，请刷新列表后核对记录。', 409);
            }
            throw $exception;
        }

        return (int) $this->db->lastInsertId();
    }

    /**
     * Save a batch atomically so a partially valid submission cannot silently omit rows.
     * @param array<mixed> $entries
     * @return list<int>
     */
    public function createBatch(int $projectId, array $entries, int $userId): array
    {
        if (count($entries) > self::MAX_BATCH_ROWS) {
            throw new HttpException('一次最多录入 100 行劳务数据。', 422);
        }

        $entries = array_values($entries);
        $rows = [];
        foreach ($entries as $index => $entry) {
            if (is_array($entry) && $this->isEmptyEntry($entry)) {
                continue;
            }
            $rows[] = [$index + 1, $entry];
        }
        if ($rows === []) {
            throw new HttpException('请至少填写一条劳务数据。', 422);
        }

        $this->db->beginTransaction();
        try {
            $worklogIds = [];
            foreach ($rows as [$rowNumber, $entry]) {
                if (!is_array($entry)) {
                    throw new HttpException('第' . $rowNumber . '行数据格式无效。', 422);
                }
                try {
                    $worklogIds[] = $this->create($projectId, $entry, $userId);
                } catch (HttpException $exception) {
                    throw new HttpException(
                        '第' . $rowNumber . '行：' . $exception->getMessage(),
                        $exception->statusCode
                    );
                }
            }
            $this->db->commit();

            return $worklogIds;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function update(int $projectId, int $worklogId, array $data, int $userId): bool
    {
        $lockClause = (string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare(
                'SELECT * FROM labor_actual_worklogs
                 WHERE project_id = :project_id AND worklog_id = :worklog_id' . $lockClause
            );
            $select->execute(['project_id' => $projectId, 'worklog_id' => $worklogId]);
            $before = $select->fetch();
            if ($before === false) {
                throw new HttpException('每日劳务记录不存在或不属于当前项目。', 404);
            }

            $values = $this->validatedValues($projectId, $data, $before);
            $update = $this->db->prepare(
                'UPDATE labor_actual_worklogs
                 SET building_id = :building_id, building_name_snapshot = :building_name,
                     crew_id = :crew_id, crew_name_snapshot = :crew_name, crew_type_snapshot = :crew_type,
                     catalog_id = :catalog_id, resource_name_snapshot = :resource_name,
                     work_date = :work_date, worker_count = :worker_count,
                     description = :description, updated_by = :updated_by
                 WHERE project_id = :project_id AND worklog_id = :worklog_id'
            );
            $update->execute([
                'building_id' => $values['building_id'],
                'building_name' => $values['building_name'],
                'crew_id' => $values['crew_id'],
                'crew_name' => $values['crew_name'],
                'crew_type' => $values['crew_type'],
                'catalog_id' => $values['catalog_id'],
                'resource_name' => $values['resource_name'],
                'work_date' => $values['work_date'],
                'worker_count' => $values['worker_count'],
                'description' => $values['description'],
                'updated_by' => $userId,
                'project_id' => $projectId,
                'worklog_id' => $worklogId,
            ]);

            $after = $this->find($projectId, $worklogId);
            if ($after === null) {
                throw new HttpException('更新后的每日劳务记录无法读取。', 500);
            }
            $beforeValues = $this->auditValues($before);
            $afterValues = $this->auditValues($after);
            if ($beforeValues === $afterValues) {
                $this->db->commit();

                return false;
            }
            $audit = $this->db->prepare(
                'INSERT INTO labor_actual_worklog_audit
                    (worklog_id, project_id, changed_by, before_values, after_values)
                 VALUES (:worklog_id, :project_id, :changed_by, :before_values, :after_values)'
            );
            $audit->execute([
                'worklog_id' => $worklogId,
                'project_id' => $projectId,
                'changed_by' => $userId,
                'before_values' => $beforeValues,
                'after_values' => $afterValues,
            ]);
            $this->db->commit();

            return true;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array{records: list<array<string, mixed>>, total: int, offset: int} */
    public function pageData(int $projectId, int $offset): array
    {
        $offset = max(0, $offset);
        $count = $this->db->prepare(
            'SELECT COUNT(*) FROM labor_actual_worklogs WHERE project_id = :project_id'
        );
        $count->execute(['project_id' => $projectId]);
        $total = (int) $count->fetchColumn();

        $records = $this->db->prepare(
            'SELECT worklog_id, building_id, building_name_snapshot, crew_id, crew_name_snapshot,
                    crew_type_snapshot, catalog_id, resource_name_snapshot, work_date, worker_count,
                    description, created_at, updated_at
             FROM labor_actual_worklogs
             WHERE project_id = :project_id
             ORDER BY work_date DESC, worklog_id DESC
             LIMIT 100 OFFSET :offset'
        );
        $records->bindValue(':project_id', $projectId, PDO::PARAM_INT);
        $records->bindValue(':offset', $offset, PDO::PARAM_INT);
        $records->execute();

        return [
            'records' => $records->fetchAll(),
            'total' => $total,
            'offset' => $offset,
        ];
    }

    public function find(int $projectId, int $worklogId): ?array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM labor_actual_worklogs
             WHERE project_id = :project_id AND worklog_id = :worklog_id'
        );
        $statement->execute(['project_id' => $projectId, 'worklog_id' => $worklogId]);
        $record = $statement->fetch();

        return $record === false ? null : $record;
    }

    /**
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function validatedValues(int $projectId, array $data, ?array $existing): array
    {
        $crewId = $this->optionalId($data['crew_id'] ?? null);
        $crew = $crewId === null ? null : $this->crews->findCrew($projectId, $crewId);
        if ($crewId !== null
            && ($crew === null || (!$crew['is_active'] && (int) ($existing['crew_id'] ?? 0) !== $crewId))) {
            throw new HttpException('请选择当前项目中在用的施工班组。', 422);
        }

        $catalogId = $this->requiredId($data['catalog_id'] ?? null, '人工资源');
        $resource = null;
        foreach ($this->prices->laborResources() as $laborResource) {
            if ((int) $laborResource['catalog_id'] === $catalogId) {
                $resource = $laborResource;
                break;
            }
        }
        if ($resource === null) {
            throw new HttpException('请选择有效的人工工种。', 422);
        }
        $workDate = $this->requiredDate($data['work_date'] ?? null);
        $workerCount = $this->requiredId($data['worker_count'] ?? null, '人数');
        $buildingId = $this->optionalId($data['building_id'] ?? null);
        if ($buildingId === null) {
            $buildingName = null;
        } elseif ((int) ($existing['building_id'] ?? 0) === $buildingId) {
            $buildingName = $existing['building_name_snapshot'] ?? null;
        } else {
            $building = $this->spaces->requireLocation($projectId, 'building', $buildingId);
            $buildingName = $building['label'];
        }

        $description = is_string($data['description'] ?? null) ? trim($data['description']) : '';
        if (mb_strlen($description) > 1000) {
            throw new HttpException('说明不能超过 1000 个字符。', 422);
        }

        return [
            'building_id' => $buildingId,
            'building_name' => $buildingName,
            'crew_id' => $crewId,
            'crew_name' => $crew['crew_name'] ?? null,
            'crew_type' => $crew['crew_type_name'] ?? null,
            'catalog_id' => $catalogId,
            'resource_name' => $resource['name'],
            'work_date' => $workDate,
            'worker_count' => $workerCount,
            'pricing_unit' => null,
            'unit_price' => null,
            'currency' => null,
            'amount' => null,
            'price_source' => null,
            'price_source_id' => null,
            'description' => $description === '' ? null : $description,
        ];
    }

    private function requiredId(mixed $value, string $label): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException($label . '无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException($label . '必须为正整数。', 422);
        }

        return $id;
    }

    private function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->requiredId($value, '楼栋');
    }

    private function requiredDate(mixed $value): string
    {
        if (!is_string($value)) {
            throw new HttpException('工作日期无效。', 422);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value) {
            throw new HttpException('工作日期无效。', 422);
        }

        return $value;
    }

    private function requiredRequestToken(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[a-f0-9]{32}$/', $value) !== 1) {
            throw new HttpException('登记请求标识无效，请刷新页面后重试。', 422);
        }

        return $value;
    }

    /** @param array<string, mixed> $entry */
    private function isEmptyEntry(array $entry): bool
    {
        foreach (['catalog_id', 'worker_count', 'building_id', 'crew_id', 'description'] as $key) {
            $value = $entry[$key] ?? null;
            if ($value !== null && $value !== '' && (!is_string($value) || trim($value) !== '')) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $record */
    private function auditValues(array $record): string
    {
        $keys = [
            'building_id', 'building_name_snapshot', 'crew_id', 'crew_name_snapshot',
            'crew_type_snapshot', 'catalog_id', 'resource_name_snapshot', 'work_date',
            'worker_count', 'pricing_unit', 'unit_price', 'currency_code', 'amount',
            'price_source', 'price_source_id', 'description',
        ];
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $record[$key] ?? null;
        }

        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
