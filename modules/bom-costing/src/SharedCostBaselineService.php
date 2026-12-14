<?php
declare(strict_types=1);

namespace ProjectO\Modules\BomCosting;

use PDO;
use ProjectO\HttpException;

/**
 * Shared current-price baseline for auxiliary, processing, mechanical and labor resources.
 * Each target has one row; updates replace the current value and retain no historical versions.
 */
final class SharedCostBaselineService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $stmt = $this->db->prepare(
            'SELECT b.baseline_id, b.aux_id, b.catalog_id, b.unit_price,
                    b.currency_code, b.pricing_unit, b.valid_from, b.valid_to, b.status,
                    b.created_at, b.updated_at,
                    a.aux_name, a.unit AS aux_unit,
                    c.name AS catalog_name, c.unit AS catalog_unit, c.catalog_type
             FROM shared_cost_baselines b
             LEFT JOIN Auxiliary_Materials a ON a.aux_id = b.aux_id
             LEFT JOIN resource_catalog c ON c.catalog_id = b.catalog_id
             ORDER BY COALESCE(c.catalog_type, \'auxiliary\'), COALESCE(a.aux_name, c.name), b.baseline_id'
        );
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /** @param array<string, mixed> $data */
    public function save(array $data, int $userId): int
    {
        $auxId = $this->optionalId($data['aux_id'] ?? null);
        $catalogId = $this->optionalId($data['catalog_id'] ?? null);
        if (($auxId === null) === ($catalogId === null)) {
            throw new HttpException('必须且只能选择一个辅材或资源目录项作为基准价对象。', 422);
        }

        $unitPrice = $this->positiveDecimal($data['unit_price'] ?? null, '基准单价');
        $pricingUnit = $this->requiredText($data, 'pricing_unit', 50, '计价单位');
        $currency = strtoupper(trim((string) ($data['currency_code'] ?? 'CNY')));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new HttpException('币种代码无效。', 422);
        }
        $status = (string) ($data['status'] ?? 'active');
        if (!in_array($status, ['active', 'paused'], true)) {
            throw new HttpException('基准价状态无效。', 422);
        }
        $validFrom = $this->optionalDate($data['valid_from'] ?? null);
        $validTo = $this->optionalDate($data['valid_to'] ?? null);
        if ($validFrom !== null && $validTo !== null && $validTo < $validFrom) {
            throw new HttpException('失效日期不能早于生效日期。', 422);
        }

        if ($auxId !== null) {
            $targetUnit = $this->requireAuxiliary($auxId);
        } else {
            $targetUnit = $this->requireCatalog((int) $catalogId);
        }
        if ($pricingUnit !== $targetUnit) {
            throw new HttpException('基准价计价单位必须与资源单位一致；当前不支持单位换算。', 422);
        }

        $existing = $this->findTargetRow($auxId, $catalogId);
        if ($existing !== null) {
            $stmt = $this->db->prepare(
                'UPDATE shared_cost_baselines
                 SET unit_price = :unit_price, currency_code = :currency, pricing_unit = :pricing_unit,
                     valid_from = :valid_from, valid_to = :valid_to, status = :status,
                     updated_by = :user_id
                 WHERE baseline_id = :baseline_id'
            );
            $stmt->execute([
                'unit_price' => $unitPrice,
                'currency' => $currency,
                'pricing_unit' => $pricingUnit,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'status' => $status,
                'user_id' => $userId,
                'baseline_id' => $existing,
            ]);

            return $existing;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO shared_cost_baselines
                (aux_id, catalog_id, unit_price, currency_code, pricing_unit,
                 valid_from, valid_to, status, created_by, updated_by)
             VALUES
                (:aux_id, :catalog_id, :unit_price, :currency, :pricing_unit,
                 :valid_from, :valid_to, :status, :created_by, :updated_by)'
        );
        $stmt->execute([
            'aux_id' => $auxId,
            'catalog_id' => $catalogId,
            'unit_price' => $unitPrice,
            'currency' => $currency,
            'pricing_unit' => $pricingUnit,
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
            'status' => $status,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function delete(int $baselineId): void
    {
        $stmt = $this->db->prepare('DELETE FROM shared_cost_baselines WHERE baseline_id = :id');
        try {
            $stmt->execute(['id' => $baselineId]);
        } catch (\PDOException $exception) {
            if (!$this->isForeignKeyRestriction($exception)) {
                throw $exception;
            }
            throw new HttpException('该基准价已被组价明细引用，不能删除；可先暂停后调整。', 422);
        }
        if ($stmt->rowCount() !== 1) {
            throw new HttpException('共享基准价不存在。', 404);
        }
    }

    private function findTargetRow(?int $auxId, ?int $catalogId): ?int
    {
        $sql = 'SELECT baseline_id FROM shared_cost_baselines';
        $params = [];
        if ($auxId !== null) {
            $sql .= ' WHERE aux_id = :id';
            $params['id'] = $auxId;
        } else {
            $sql .= ' WHERE catalog_id = :id';
            $params['id'] = $catalogId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function requireAuxiliary(int $auxId): string
    {
        $stmt = $this->db->prepare('SELECT unit FROM Auxiliary_Materials WHERE aux_id = :id');
        $stmt->execute(['id' => $auxId]);
        $unit = $stmt->fetchColumn();
        if ($unit === false) {
            throw new HttpException('辅材不存在。', 404);
        }

        return (string) $unit;
    }

    private function requireCatalog(int $catalogId): string
    {
        $stmt = $this->db->prepare('SELECT catalog_type, unit FROM resource_catalog WHERE catalog_id = :id');
        $stmt->execute(['id' => $catalogId]);
        $catalog = $stmt->fetch();
        if ($catalog === false) {
            throw new HttpException('资源目录项不存在。', 404);
        }
        if (!in_array($catalog['catalog_type'], ['processing', 'mechanical', 'labor'], true)) {
            throw new HttpException('只有加工、机械或人工目录项可以维护共享基准价。', 422);
        }

        return (string) $catalog['unit'];
    }

    private function requiredText(array $data, string $key, int $maxLength, string $label): string
    {
        $value = trim((string) ($data[$key] ?? ''));
        if ($value === '' || mb_strlen($value) > $maxLength) {
            throw new HttpException($label . '不能为空且不超过 ' . $maxLength . ' 字。', 422);
        }

        return $value;
    }

    private function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException('编号无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException('编号无效。', 422);
        }

        return $id;
    }

    private function optionalDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new HttpException('日期格式无效。', 422);
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new HttpException('日期格式无效。', 422);
        }

        return $value;
    }

    private function positiveDecimal(mixed $value, string $label): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new HttpException($label . '格式无效。', 422);
        }
        $value = trim((string) $value);
        if (!preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,4})?$/', $value)) {
            throw new HttpException($label . '精度或格式无效。', 422);
        }
        if ((float) $value <= 0.0) {
            throw new HttpException($label . '必须大于零。', 422);
        }

        return $value;
    }

    private function isForeignKeyRestriction(\PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ($driverCode === 1451) {
            return true;
        }

        $driverMessage = strtolower((string) ($exception->errorInfo[2] ?? $exception->getMessage()));
        return str_contains($driverMessage, 'foreign key constraint failed');
    }
}
