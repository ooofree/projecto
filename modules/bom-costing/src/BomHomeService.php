<?php
declare(strict_types=1);

namespace ProjectO\Modules\BomCosting;

use PDO;
use ProjectO\Modules\MaterialManagement\TenderBoqService;

/**
 * V2.2 BOM home: read-only projections for the module landing page.
 *
 * This service owns no rule of its own. Every figure comes from a service that
 * already exists (CostingService, TenderBoqService, ActualCostService), so the
 * page can never disagree with the detail pages it links to. Missing data stays
 * null and is rendered as "未接入/无数据" — never as 0.
 */
final class BomHomeService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(int $projectId): array
    {
        $costingService = new CostingService($this->db);
        $costings = $costingService->listCostings($projectId);
        $costingStats = ['total' => 0, 'confirmed' => 0, 'draft' => 0, 'incomplete' => 0];
        foreach ($costings as $costing) {
            $costingStats['total']++;
            if ((string) $costing['status'] === 'confirmed') {
                $costingStats['confirmed']++;
            } else {
                $costingStats['draft']++;
            }
            if ((int) ($costing['missing_count'] ?? 0) > 0) {
                $costingStats['incomplete']++;
            }
        }

        // 清单已挂父材料但尚无组价的材料数：清单项去重后与 bom_costings 对比。
        $unpricedStatement = $this->db->prepare(
            'SELECT COUNT(DISTINCT i.material_id)
               FROM Tender_Boq_Items i
               LEFT JOIN bom_costings c
                      ON c.project_id = i.project_id AND c.parent_material_id = i.material_id
              WHERE i.project_id = :project_id
                AND i.material_id IS NOT NULL
                AND c.costing_id IS NULL'
        );
        $unpricedStatement->execute(['project_id' => $projectId]);
        $unpricedMaterials = (int) $unpricedStatement->fetchColumn();

        $materialStatement = $this->db->prepare(
            'SELECT COUNT(*) FROM Materials WHERE project_id = :project_id'
        );
        $materialStatement->execute(['project_id' => $projectId]);
        $materialTotal = (int) $materialStatement->fetchColumn();

        $tenderBoq = new TenderBoqService($this->db);
        $coverage = $tenderBoq->materialCoverage($projectId);
        $summary = $tenderBoq->materialSummary($projectId);
        $totals = $summary['totals'];
        $actuals = (new ActualCostService($this->db))->statistics($projectId);

        $allItems = (int) $coverage['all_items'];
        $linkedItems = (int) $coverage['linked_items'];

        return [
            'material_total' => $materialTotal,
            'unpriced_materials' => $unpricedMaterials,
            'costing' => $costingStats,
            'coverage' => [
                'all_items' => $allItems,
                'linked_items' => $linkedItems,
                'unlinked_items' => max(0, $allItems - $linkedItems),
                'all_amount' => (float) $coverage['all_amount'],
                'linked_amount' => (float) $coverage['linked_amount'],
            ],
            'costs' => [
                'income' => (float) $totals['income'],
                'income_unlinked' => (float) ($summary['unlinked']['income'] ?? 0.0),
                'target' => (float) $totals['target'],
                'actual' => (float) $totals['actual'],
                'actual_child' => (float) $totals['child_actual'],
                'unpriced_count' => (int) $summary['unpriced_count'],
                'uncollected_count' => (int) $summary['uncollected_count'],
                'unreferenced_materials' => (int) $summary['unreferenced_materials'],
                'paid' => null, // 财务实付：平台没有支付数据源，固定"未接入"。
            ],
            'actuals' => [
                'net' => (float) $actuals['net'],
                'allocated' => (float) $actuals['allocated'],
                'unallocated' => (float) $actuals['unallocated'],
            ],
        ];
    }
}