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
    private const PERSON_DAY = '人·天';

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
                     work_date = :work_date, worker_count = :worker_count, pricing_unit = :pricing_unit,
                     unit_price = :unit_price, currency_code = :currency, amount = :amount,
                     price_source = :price_source, price_source_id = :price_source_id,
                     description = :description, updated_by = :updated_by
                 WHERE project_id = :project_id AND worklog_id = :worklog_id'
            );
            $update->execute($values + [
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

    /** @return array{records: list<array<string, mixed>>, total: int, offset: int, summaries: list<array<string, mixed>>} */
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
                    pricing_unit, unit_price, currency_code, amount, price_source, price_source_id,
                    description, created_at, updated_at
             FROM labor_actual_worklogs
             WHERE project_id = :project_id
             ORDER BY work_date DESC, worklog_id DESC
             LIMIT 100 OFFSET :offset'
        );
        $records->bindValue(':project_id', $projectId, PDO::PARAM_INT);
        $records->bindValue(':offset', $offset, PDO::PARAM_INT);
        $records->execute();

        $summaries = $this->db->prepare(
            'SELECT currency_code, SUM(worker_count) AS worker_days, SUM(amount) AS total_amount, COUNT(*) AS record_count
             FROM labor_actual_worklogs
             WHERE project_id = :project_id
             GROUP BY currency_code
             ORDER BY currency_code'
        );
        $summaries->execute(['project_id' => $projectId]);

        return [
            'records' => $records->fetchAll(),
            'total' => $total,
            'offset' => $offset,
            'summaries' => $summaries->fetchAll(),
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
        $crewId = $this->requiredId($data['crew_id'] ?? null, '班组');
        $crew = $this->crews->findCrew($projectId, $crewId);
        if ($crew === null || (!$crew['is_active'] && (int) ($existing['crew_id'] ?? 0) !== $crewId)) {
            throw new HttpException('请选择当前项目中在用的施工班组。', 422);
        }

        $catalogId = $this->requiredId($data['catalog_id'] ?? null, '人工资源');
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

        $samePriceBasis = $existing !== null
            && (int) $existing['catalog_id'] === $catalogId
            && (string) $existing['work_date'] === $workDate;
        if ($samePriceBasis) {
            $price = [
                'status' => (string) $existing['price_source'],
                'catalog_id' => $catalogId,
                'name' => (string) $existing['resource_name_snapshot'],
                'unit' => (string) $existing['pricing_unit'],
                'unit_price' => (string) $existing['unit_price'],
                'currency_code' => (string) $existing['currency_code'],
                'pricing_unit' => (string) $existing['pricing_unit'],
                'price_source' => (string) $existing['price_source'],
                'price_source_id' => (int) $existing['price_source_id'],
                'reason' => '',
            ];
        } else {
            $price = $this->prices->resolve($projectId, $catalogId, $workDate);
        }

        if ($price['status'] === 'missing' || $price['unit_price'] === null || $price['currency_code'] === null) {
            throw new HttpException('该人工资源在用工日期没有有效工价：' . $price['reason'], 422);
        }
        if ($price['unit'] !== self::PERSON_DAY || $price['pricing_unit'] !== self::PERSON_DAY) {
            throw new HttpException('每日用工只接受单位为“人·天”的人工资源和有效工价。', 422);
        }
        if (!in_array($price['price_source'], ['project_cost_price', 'shared_baseline'], true)
            || !is_int($price['price_source_id']) || $price['price_source_id'] < 1) {
            throw new HttpException('人工工价来源信息无效，未保存用工记录。', 422);
        }

        return [
            'building_id' => $buildingId,
            'building_name' => $buildingName,
            'crew_id' => $crewId,
            'crew_name' => $crew['crew_name'],
            'crew_type' => $crew['crew_type_name'],
            'catalog_id' => $catalogId,
            'resource_name' => $price['name'],
            'work_date' => $workDate,
            'worker_count' => $workerCount,
            'pricing_unit' => self::PERSON_DAY,
            'unit_price' => $price['unit_price'],
            'currency' => $price['currency_code'],
            'amount' => $this->multiplyDecimal($workerCount, $price['unit_price']),
            'price_source' => $price['price_source'],
            'price_source_id' => $price['price_source_id'],
            'description' => $description === '' ? null : $description,
        ];
    }

    private function multiplyDecimal(int $quantity, string $unitPrice): string
    {
        if (preg_match('/^(\d{1,14})(?:\.(\d{1,4}))?$/', $unitPrice, $matches) !== 1) {
            throw new HttpException('人工单价精度或数值无效。', 422);
        }
        $fraction = str_pad($matches[2] ?? '', 4, '0');
        $digits = ltrim($matches[1] . $fraction, '0');
        $digits = $digits === '' ? '0' : $digits;
        $carry = 0;
        $result = '';
        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            $product = ((int) $digits[$index] * $quantity) + $carry;
            $result = (string) ($product % 10) . $result;
            $carry = intdiv($product, 10);
        }
        while ($carry > 0) {
            $result = (string) ($carry % 10) . $result;
            $carry = intdiv($carry, 10);
        }
        $result = str_pad($result, 5, '0', STR_PAD_LEFT);
        $whole = ltrim(substr($result, 0, -4), '0');
        $whole = $whole === '' ? '0' : $whole;
        if (strlen($whole) > 14) {
            throw new HttpException('用工人数与工价乘积超出金额范围。', 422);
        }

        return $whole . '.' . substr($result, -4);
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
