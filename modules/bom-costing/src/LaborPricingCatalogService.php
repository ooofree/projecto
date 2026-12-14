<?php
declare(strict_types=1);

namespace ProjectO\Modules\BomCosting;

use PDO;
use ProjectO\Contracts\LaborPriceCatalog;
use ProjectO\HttpException;

final class LaborPricingCatalogService implements LaborPriceCatalog
{
    public function __construct(
        private readonly PDO $db,
        private readonly ResourceCatalogService $resources,
        private readonly PriceResolver $prices
    ) {
    }

    public function laborResources(): array
    {
        return array_map(
            static fn (array $row): array => [
                'catalog_id' => (int) $row['catalog_id'],
                'name' => (string) $row['name'],
                'unit' => (string) $row['unit'],
            ],
            $this->resources->list('labor')
        );
    }

    public function resolve(int $projectId, int $catalogId, string $workDate): array
    {
        $statement = $this->db->prepare(
            "SELECT catalog_id, name, unit
             FROM resource_catalog
             WHERE catalog_id = :catalog_id AND catalog_type = 'labor'"
        );
        $statement->execute(['catalog_id' => $catalogId]);
        $resource = $statement->fetch();
        if ($resource === false) {
            throw new HttpException('所选人工资源不存在或不是人工目录项。', 422);
        }

        $price = $this->prices->forCatalog($projectId, $catalogId, $workDate);

        return [
            'status' => (string) $price['status'],
            'catalog_id' => (int) $resource['catalog_id'],
            'name' => (string) $resource['name'],
            'unit' => (string) $resource['unit'],
            'unit_price' => is_string($price['unit_price'] ?? null) ? $price['unit_price'] : null,
            'currency_code' => is_string($price['currency_code'] ?? null) ? $price['currency_code'] : null,
            'pricing_unit' => is_string($price['pricing_unit'] ?? null) ? $price['pricing_unit'] : null,
            'price_source' => match ($price['status']) {
                'cost_price' => 'project_cost_price',
                'shared_baseline' => 'shared_baseline',
                default => null,
            },
            'price_source_id' => match ($price['status']) {
                'cost_price' => isset($price['project_cost_price_id']) ? (int) $price['project_cost_price_id'] : null,
                'shared_baseline' => isset($price['shared_cost_baseline_id']) ? (int) $price['shared_cost_baseline_id'] : null,
                default => null,
            },
            'reason' => (string) $price['reason'],
        ];
    }
}
