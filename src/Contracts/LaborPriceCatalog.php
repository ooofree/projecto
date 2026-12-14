<?php
declare(strict_types=1);

namespace ProjectO\Contracts;

interface LaborPriceCatalog
{
    /**
     * @return list<array{catalog_id: int, name: string, unit: string}>
     */
    public function laborResources(): array;

    /**
     * Resolve a labor item's project price or shared baseline for a work date.
     *
     * @return array{
     *     status: string,
     *     catalog_id: int,
     *     name: string,
     *     unit: string,
     *     unit_price: string|null,
     *     currency_code: string|null,
     *     pricing_unit: string|null,
     *     price_source: string|null,
     *     price_source_id: int|null,
     *     reason: string
     * }
     */
    public function resolve(int $projectId, int $catalogId, string $workDate): array;
}
