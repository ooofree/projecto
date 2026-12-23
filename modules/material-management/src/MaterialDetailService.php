<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

use PDO;

/**
 * Read-only assembly for the V2.2 material detail drawer.
 *
 * This service never writes and never computes a business rule: it collects the
 * records the existing pages already show (catalogue, compositions, samples,
 * supplier quotations, estimates, tender BOQ, BOM costings) for one material of
 * the current project. Missing sections come back as empty lists so the drawer
 * can say "暂无记录" instead of hiding the group.
 */
final class MaterialDetailService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @return array<string, mixed>|null null when the material is not in this project
     */
    public function detail(int $projectId, int $materialId): ?array
    {
        $statement = $this->db->prepare(
            'SELECT m.material_id, m.material_code, m.material_name, m.unit,
                    m.specifications, m.material_description_detailed, m.category_id,
                    m.default_quotation_id, m.sample_required, m.updated_at,
                    c.category_name, pc.category_name AS parent_category_name,
                    (SELECT COUNT(*) FROM Material_Compositions cc
                      WHERE cc.project_id = m.project_id AND cc.parent_material_id = m.material_id) AS child_count,
                    (SELECT COUNT(*) FROM Material_Compositions cp
                      WHERE cp.project_id = m.project_id AND cp.child_material_id = m.material_id) AS parent_count
               FROM Materials m
               LEFT JOIN Material_Categories c
                 ON c.category_id = m.category_id AND c.project_id = m.project_id
               LEFT JOIN Material_Categories pc
                 ON pc.category_id = c.parent_category_id AND pc.project_id = c.project_id
              WHERE m.project_id = :project_id AND m.material_id = :material_id'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);
        $material = $statement->fetch();
        if ($material === false) {
            return null;
        }

        $material = MaterialItemRole::decorate($material);

        return [
            'material' => $material,
            'children' => $this->children($projectId, $materialId),
            'parents' => $this->parents($projectId, $materialId),
            'samples' => $this->samples($projectId, $materialId),
            'quotations' => $this->quotations($projectId, $materialId),
            'estimates' => $this->estimates($projectId, $materialId),
            'tender' => $this->tender($projectId, $materialId),
            'bom' => $this->bom($projectId, $materialId),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function children(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT mc.quantity, mc.loss_rate, mc.child_material_id AS material_id,
                    m.material_code, m.material_name, m.unit
               FROM Material_Compositions mc
               JOIN Materials m
                 ON m.material_id = mc.child_material_id AND m.project_id = mc.project_id
              WHERE mc.project_id = :project_id AND mc.parent_material_id = :material_id
              ORDER BY m.material_name, m.material_id'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private function parents(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT mc.quantity, mc.loss_rate, mc.parent_material_id AS material_id,
                    m.material_code, m.material_name, m.unit
               FROM Material_Compositions mc
               JOIN Materials m
                 ON m.material_id = mc.parent_material_id AND m.project_id = mc.project_id
              WHERE mc.project_id = :project_id AND mc.child_material_id = :material_id
              ORDER BY m.material_name, m.material_id'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private function samples(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT s.sample_id, s.sample_quantity, s.color, s.document_status, s.sent_status,
                    s.sent_date, s.owner_approval_status, s.owner_approval_date, s.remarks,
                    s.created_at, sup.supplier_name
               FROM Material_Samples s
               LEFT JOIN Suppliers sup ON sup.supplier_id = s.supplier_id
              WHERE s.project_id = :project_id AND s.material_id = :material_id
                AND s.archived_at IS NULL
              ORDER BY s.created_at DESC, s.sample_id DESC'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);

        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private function quotations(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT q.quotation_id, q.purchase_unit_price, q.price_basis, q.price_ex_tax,
                    q.quotation_date, q.currency_code,
                    q.min_order_quantity, q.confirmed_tax_rate,
                    sm.supplier_material_code, sm.supplier_material_name, sm.lead_time_days,
                    sup.supplier_name, b.brand_name
               FROM Material_Quotations q
               JOIN Supplier_Materials sm ON sm.supplier_material_id = q.supplier_material_id
               JOIN Suppliers sup ON sup.supplier_id = sm.supplier_id
               LEFT JOIN Brands b ON b.brand_id = sm.brand_id
              WHERE q.project_id = :project_id AND q.material_id = :material_id
              ORDER BY q.quotation_date DESC, q.quotation_id DESC'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);

        return $statement->fetchAll();
    }

    /**
     * Estimate quantities are recorded per space; the building carries the
     * project, so the join is the project boundary.
     *
     * @return array{rows: int, quantity: float}
     */
    private function estimates(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) AS rows_count, COALESCE(SUM(d.estimated_quantity), 0) AS quantity
               FROM Initial_Cost_Estimate_Detail d
               JOIN Buildings b ON b.building_id = d.building_id AND b.project_id = :project_id
              WHERE d.material_id = :material_id'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);
        $row = $statement->fetch() ?: ['rows_count' => 0, 'quantity' => 0];

        return ['rows' => (int) $row['rows_count'], 'quantity' => (float) $row['quantity']];
    }

    /** @return array{items: int, quantity: float, amount: float} */
    private function tender(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) AS items, COALESCE(SUM(quantity), 0) AS quantity,
                    COALESCE(SUM(quantity * unit_price), 0) AS amount
               FROM Tender_Boq_Items
              WHERE project_id = :project_id AND material_id = :material_id'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);
        $row = $statement->fetch() ?: ['items' => 0, 'quantity' => 0, 'amount' => 0];

        return [
            'items' => (int) $row['items'],
            'quantity' => (float) $row['quantity'],
            'amount' => (float) $row['amount'],
        ];
    }

    /**
     * @return array{status: string, costing_id: int, lines: int, totals: list<array{code: string, amount: float}>}
     */
    private function bom(int $projectId, int $materialId): array
    {
        $statement = $this->db->prepare(
            'SELECT costing_id, status FROM bom_costings
              WHERE project_id = :project_id AND parent_material_id = :material_id
              ORDER BY costing_id DESC LIMIT 1'
        );
        $statement->execute(['project_id' => $projectId, 'material_id' => $materialId]);
        $costing = $statement->fetch();
        if ($costing === false) {
            return ['status' => '', 'costing_id' => 0, 'lines' => 0, 'totals' => []];
        }

        $lineStatement = $this->db->prepare(
            'SELECT COUNT(*) FROM cost_line_results
              WHERE project_id = :project_id AND costing_id = :costing_id'
        );
        $lineStatement->execute(['project_id' => $projectId, 'costing_id' => (int) $costing['costing_id']]);
        $lines = (int) $lineStatement->fetchColumn();

        $totalStatement = $this->db->prepare(
            'SELECT currency_code, SUM(quantity * unit_price) AS amount
               FROM cost_line_results
              WHERE project_id = :project_id AND costing_id = :costing_id
              GROUP BY currency_code
              ORDER BY amount DESC'
        );
        $totalStatement->execute(['project_id' => $projectId, 'costing_id' => (int) $costing['costing_id']]);
        $totals = [];
        foreach ($totalStatement->fetchAll() as $row) {
            $totals[] = ['code' => (string) $row['currency_code'], 'amount' => (float) $row['amount']];
        }

        return [
            'status' => (string) $costing['status'],
            'costing_id' => (int) $costing['costing_id'],
            'lines' => $lines,
            'totals' => $totals,
        ];
    }
}