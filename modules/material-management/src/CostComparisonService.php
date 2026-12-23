<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

use PDO;

/**
 * 清单成本对比（三向对比：清单 / 测算 / 实际）。
 *
 * 只读聚合，不落对比结果表（25 号规则总纲「三向对比与经营分析」）。
 *
 * 口径（改这个服务之前先读）：
 * - 清单收入 = Σ 清单数量 × 甲方综合单价。甲方综合单价自 2026-12-23 起一律不含税，
 *   税金不进清单口径，因此可直接与 BOM 不含税成本、实际不含税发生额并列。
 * - 测算成本 = Σ 清单数量 × 组价成本单价。组价单价现算（cost_line_results.quantity × unit_price，
 *   只取不含税单价），与材料成本汇总的目标成本同一个算法，不在页面另算一套。
 *   组价存在但没有计价行、或单价为 0 时视为「未组价」，不按 0 计。
 * - 实际成本 = actual_cost_records 的项目净额（原记录 + 冲销 + 调整，直接 SUM(amount)）。
 *   项目一条实际费用都没有时返回 null（「未接入」），不用 0 冒充。
 * - 三个金额并列展示，差额只在两端都有值时给出；不计算利润率（税费/公式未定前只显示金额差）。
 * - 实际成本按材料归集。材料被多个专业的清单引用时，不按金额或数量分摊，
 *   统一进「跨专业/未挂清单」一行，避免同一笔实际被重复计入两个专业。
 */
final class CostComparisonService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @return array{
     *   overview: array<string,mixed>,
     *   disciplines: list<array<string,mixed>>,
     *   items: list<array<string,mixed>>,
     *   materials: list<array<string,mixed>>,
     *   chart: list<array<string,mixed>>,
     *   actual_connected: bool,
     *   printed_at: string
     * }
     */
    public function report(int $projectId, string $discipline = ''): array
    {
        $disciplines = $this->disciplineMap();
        $costing = $this->costingUnitCosts($projectId);
        $actual = $this->actualByMaterial($projectId);
        $estimated = $this->estimatedByMaterial($projectId);
        $actualRecordCount = $this->actualRecordCount($projectId);
        $actualConnected = $actualRecordCount > 0;

        $allItems = $this->loadItems($projectId, '');
        $items = $discipline === '' ? $allItems : $this->loadItems($projectId, $discipline);

        // 材料 → 被哪些专业引用（按项目全量判断，避免筛选时把跨专业材料误判成单专业）。
        $materialDisciplines = [];
        foreach ($allItems as $item) {
            if ($item['material_id'] === null) {
                continue;
            }
            $materialDisciplines[(int) $item['material_id']][(string) $item['discipline_code']] = true;
        }

        $stats = [];
        $itemRows = [];
        $totals = [
            'items' => 0,
            'income' => 0.0,
            'priced_items' => 0,
            'priced_income' => 0.0,
            'unpriced_items' => 0,
            'unlinked_items' => 0,
            'measured' => 0.0,
        ];

        foreach ($items as $item) {
            $materialId = $item['material_id'] !== null ? (int) $item['material_id'] : null;
            $quantity = (float) $item['quantity'];
            $income = $quantity * (float) $item['unit_price'];

            $unitCost = $materialId !== null ? ($costing[$materialId] ?? null) : null;
            $measured = $unitCost !== null ? $quantity * $unitCost : null;

            if ($materialId === null) {
                $status = 'unlinked';
            } elseif ($measured === null) {
                $status = 'unpriced';
            } else {
                $status = 'priced';
            }

            $code = (string) $item['discipline_code'];
            if (!isset($stats[$code])) {
                $stats[$code] = [
                    'code' => $code,
                    'name' => $disciplines[$code]['name'] ?? $code,
                    'order' => $disciplines[$code]['order'] ?? 500,
                    'items' => 0,
                    'income' => 0.0,
                    'priced_items' => 0,
                    'priced_income' => 0.0,
                    'unpriced_items' => 0,
                    'unlinked_items' => 0,
                    'measured' => 0.0,
                    'actual' => 0.0,
                    'has_actual' => false,
                ];
            }
            $stats[$code]['items']++;
            $stats[$code]['income'] += $income;
            $totals['items']++;
            $totals['income'] += $income;

            if ($status === 'priced') {
                $stats[$code]['priced_items']++;
                $stats[$code]['priced_income'] += $income;
                $stats[$code]['measured'] += $measured;
                $totals['priced_items']++;
                $totals['priced_income'] += $income;
                $totals['measured'] += $measured;
            } elseif ($status === 'unpriced') {
                $stats[$code]['unpriced_items']++;
                $totals['unpriced_items']++;
            } else {
                $stats[$code]['unlinked_items']++;
                $totals['unlinked_items']++;
            }

            $itemRows[] = [
                'boq_item_id' => (int) $item['boq_item_id'],
                'discipline_code' => $code,
                'discipline_name' => $stats[$code]['name'],
                'group_path' => (string) ($item['group_path'] ?? ''),
                'seq_no' => (int) $item['seq_no'],
                'item_code' => (string) $item['item_code'],
                'item_name' => (string) $item['item_name'],
                'unit' => (string) ($item['unit'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => (float) $item['unit_price'],
                'income' => $income,
                'material_code' => $item['material_code'] !== null ? (string) $item['material_code'] : null,
                'material_name' => $item['material_name'] !== null ? (string) $item['material_name'] : null,
                'unit_cost' => $unitCost,
                'measured' => $measured,
                'diff' => $measured === null ? null : $income - $measured,
                'status' => $status,
            ];
        }

        // 实际成本按材料落到专业：单专业材料直接计；多专业或未挂清单的材料进「跨专业」桶，不做分摊。
        $crossActual = 0.0;
        $crossMaterials = 0;
        $actualTotal = 0.0;
        $actualMaterials = 0;
        foreach ($actual as $materialId => $net) {
            if ($discipline !== '') {
                $codes = array_keys($materialDisciplines[$materialId] ?? []);
                if ($codes !== [$discipline]) {
                    continue;
                }
            }
            $actualTotal += $net;
            $actualMaterials++;

            $codes = array_keys($materialDisciplines[$materialId] ?? []);
            if (count($codes) === 1 && isset($stats[(string) $codes[0]])) {
                $code = (string) $codes[0];
                $stats[$code]['actual'] += $net;
                $stats[$code]['has_actual'] = true;
                continue;
            }
            $crossActual += $net;
            $crossMaterials++;
        }

        $disciplineRows = [];
        foreach ($stats as $stat) {
            $disciplineRows[] = $stat;
        }
        usort($disciplineRows, static fn (array $a, array $b): int => [$a['order'], $a['code']] <=> [$b['order'], $b['code']]);

        $materials = $this->materialRows($projectId, $items, $costing, $actual, $estimated, $discipline, $materialDisciplines);

        return [
            'overview' => [
                'items' => $totals['items'],
                'income' => $totals['income'],
                'priced_items' => $totals['priced_items'],
                'priced_income' => $totals['priced_income'],
                'unpriced_items' => $totals['unpriced_items'],
                'unlinked_items' => $totals['unlinked_items'],
                'measured' => $totals['measured'],
                'actual' => $actualConnected ? $actualTotal : null,
                'actual_records' => $actualRecordCount,
                'actual_materials' => $actualMaterials,
                'actual_cross' => $crossActual,
                'actual_cross_materials' => $crossMaterials,
            ],
            'disciplines' => $disciplineRows,
            'items' => $itemRows,
            'materials' => $materials,
            'chart' => $this->chartRows($disciplineRows, $actualConnected, $crossActual),
            'actual_connected' => $actualConnected,
            'printed_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 导出工作簿的三张工作表：顺序与页面区块一致（清单与测算 / 测算与实际 / 清单与实际）。
     * 缺数据写「未接入」/「未归集」/「未组价」，不写 0；合计行高亮。
     *
     * @return list<array{name: string, headers: array<int,string>, rows: array<int,array<int,mixed>>, options: array<string,mixed>}>
     */
    public function exportSheets(int $projectId, string $projectName, string $discipline = ''): array
    {
        $report = $this->report($projectId, $discipline);
        $overview = $report['overview'];

        $disciplineLabel = $discipline === '' ? '全部专业' : $discipline;
        $metaLine = '口径: 清单收入与组价成本均为不含税；实际成本只取费用记录净额（不含采购收货/劳务/财务实付层）；实际未接入不按 0 计；不显示利润率';
        $filterLine = '筛选: ' . $disciplineLabel . ' · 清单 ' . (int) $overview['items'] . ' 项';
        $printedAt = '导出时间: ' . (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s') . '（CST）';

        $sheet1Rows = [];
        $sheet1Accents = [];
        foreach ($report['disciplines'] as $row) {
            $rowPriced = (int) $row['priced_items'] > 0;
            $rowDiff = $rowPriced ? (float) $row['priced_income'] - (float) $row['measured'] : null;
            $sheet1Rows[] = [
                (string) $row['name'],
                (int) $row['items'],
                $this->roundMoney($row['income']),
                (int) $row['priced_items'],
                $rowPriced ? $this->roundMoney($row['priced_income']) : '—',
                $rowPriced ? $this->roundMoney($row['measured']) : '未组价',
                $rowDiff === null ? '—' : $this->roundMoney($rowDiff),
                (int) $row['unpriced_items'],
                (int) $row['unlinked_items'],
            ];
            $accent = $this->accentFor($rowDiff);
            if ($accent !== null) {
                $sheet1Accents['G' . (7 + count($sheet1Rows) - 1)] = $accent;
            }
        }
        $dataCount1 = count($sheet1Rows);
        $hasMeasured = (int) $overview['priced_items'] > 0;
        $totalDiff1 = $hasMeasured ? (float) $overview['priced_income'] - (float) $overview['measured'] : null;
        $sheet1Rows[] = [
            '合计',
            (int) $overview['items'],
            $this->roundMoney($overview['income']),
            (int) $overview['priced_items'],
            $hasMeasured ? $this->roundMoney($overview['priced_income']) : '—',
            $hasMeasured ? $this->roundMoney($overview['measured']) : '未组价',
            $totalDiff1 === null ? '—' : $this->roundMoney($totalDiff1),
            (int) $overview['unpriced_items'],
            (int) $overview['unlinked_items'],
        ];
        if ($dataCount1 > 0 && ($accent = $this->accentFor($totalDiff1)) !== null) {
            $sheet1Accents['G' . (7 + $dataCount1)] = $accent;
        }
        $sheet1 = [
            'name' => '清单与测算成本',
            'headers' => ['专业', '清单项', '清单合价(不含税)', '已组价项', '已组价合价', '测算成本', '差额(清单-测算)', '未组价项', '未挂材料项'],
            'rows' => $sheet1Rows,
            'options' => [
                'title' => '清单与测算成本 · ' . $projectName,
                'meta' => [$printedAt, $filterLine, $metaLine],
                'fixedWidths' => [0 => 16.0, 1 => 9.0, 2 => 17.0, 3 => 10.0, 4 => 15.0, 5 => 15.0, 6 => 17.0, 7 => 10.0, 8 => 12.0],
                'highlightRows' => $dataCount1 > 0 ? [7 + $dataCount1] : [],
                'accentCells' => $sheet1Accents,
            ],
        ];

        $statusLabels = ['collected' => '已归集', 'uncollected' => '未归集实际', 'unpriced' => '未组价'];
        $moneyOr = static fn ($value, string $empty): string|float => $value === null ? $empty : (float) $value;
        $sheet2Rows = [];
        $sheet2Accents = [];
        $targetTotal = 0.0;
        $actualTotal = 0.0;
        $diffTotal = 0.0;
        $hasTarget = false;
        $hasActual = false;
        foreach ($report['materials'] as $row) {
            if ($row['target_cost'] !== null) {
                $targetTotal += (float) $row['target_cost'];
                $hasTarget = true;
            }
            if ($row['actual_cost'] !== null) {
                $actualTotal += (float) $row['actual_cost'];
                $hasActual = true;
            }
            if ($row['diff'] !== null) {
                $diffTotal += (float) $row['diff'];
            }
            $qtyDiff = ($row['boq_qty'] !== null && $row['estimate_qty'] !== null)
                ? (float) $row['boq_qty'] - (float) $row['estimate_qty']
                : null;
            $sheet2Rows[] = [
                (string) $row['category_name'],
                (string) $row['material_code'],
                (string) $row['material_name'],
                (string) $row['unit'],
                $moneyOr($row['boq_qty'] === null ? null : $this->roundQty($row['boq_qty']), '未知'),
                $moneyOr($row['estimate_qty'] === null ? null : $this->roundQty($row['estimate_qty']), '未知'),
                $moneyOr($qtyDiff === null ? null : $this->roundQty($qtyDiff), '未知'),
                $moneyOr($row['unit_cost'] === null ? null : $this->roundMoney($row['unit_cost']), '未组价'),
                $moneyOr($row['target_cost'] === null ? null : $this->roundMoney($row['target_cost']), '未组价'),
                $moneyOr($row['actual_cost'] === null ? null : $this->roundMoney($row['actual_cost']), '未归集'),
                $moneyOr($row['diff'] === null ? null : $this->roundMoney($row['diff']), '—'),
                $statusLabels[$row['status']] ?? '未知',
            ];
            $accent = $this->accentFor($row['diff']);
            if ($accent !== null) {
                $sheet2Accents['K' . (7 + count($sheet2Rows) - 1)] = $accent;
            }
        }
        $dataCount2 = count($sheet2Rows);
        if ($dataCount2 > 0) {
            $totalDiff2 = ($hasTarget && $hasActual) ? $diffTotal : null;
            $sheet2Rows[] = [
                '合计',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                $hasTarget ? $this->roundMoney($targetTotal) : '未组价',
                $hasActual ? $this->roundMoney($actualTotal) : '未接入',
                $totalDiff2 === null ? '—' : $this->roundMoney($totalDiff2),
                '',
            ];
            if (($accent = $this->accentFor($totalDiff2)) !== null) {
                $sheet2Accents['K' . (7 + $dataCount2)] = $accent;
            }
        }
        $sheet2 = [
            'name' => '测算与实际成本',
            'headers' => ['分类', '材料编码', '材料', '单位', '清单量', '测算量', '量差(清单-测算)', '组价单价', '测算成本', '实际成本', '差额(测算-实际)', '状态'],
            'rows' => $sheet2Rows,
            'options' => [
                'title' => '测算成本与实际成本 · ' . $projectName,
                'meta' => [$printedAt, $filterLine, $metaLine],
                'fixedWidths' => [0 => 14.0, 1 => 16.0, 2 => 30.0, 3 => 8.0, 4 => 11.0, 5 => 11.0, 6 => 15.0, 7 => 12.0, 8 => 14.0, 9 => 14.0, 10 => 16.0, 11 => 12.0],
                'highlightRows' => $dataCount2 > 0 ? [7 + $dataCount2] : [],
                'accentCells' => $sheet2Accents,
            ],
        ];

        $sheet3Rows = [];
        $sheet3Accents = [];
        foreach ($report['chart'] as $row) {
            $rowActual = $row['actual'] === null ? null : (float) $row['actual'];
            $rowDiff3 = $rowActual === null ? null : (float) $row['income'] - $rowActual;
            $sheet3Rows[] = [
                (string) $row['label'],
                $this->roundMoney($row['income']),
                $rowActual === null ? ($report['actual_connected'] ? '未归集' : '未接入') : $this->roundMoney($rowActual),
                $rowDiff3 === null ? ($report['actual_connected'] ? '未归集' : '未接入') : $this->roundMoney($rowDiff3),
            ];
            $accent = $this->accentFor($rowDiff3);
            if ($accent !== null) {
                $sheet3Accents['D' . (7 + count($sheet3Rows) - 1)] = $accent;
            }
        }
        $sheet3 = [
            'name' => '清单与实际成本',
            'headers' => ['专业', '清单收入(不含税)', '实际成本(净额)', '差额(清单-实际)'],
            'rows' => $sheet3Rows,
            'options' => [
                'title' => '清单与实际成本对比 · ' . $projectName,
                'meta' => [
                    $printedAt,
                    $filterLine,
                    '口径: 柱状图数据表；未归集专业不按 0 计；跨专业/未挂清单的实际成本单列，不摊到专业；差额为正（绿）表示收入高于实际，为负（红）表示实际超出收入',
                ],
                'fixedWidths' => [0 => 20.0, 1 => 18.0, 2 => 18.0, 3 => 18.0],
                'accentCells' => $sheet3Accents,
            ],
        ];

        return [$sheet1, $sheet2, $sheet3];
    }

    /**
     * 金额一律两位小数再落盘：聚合值是浮点累加，直接写 xlsx 会出现
     * 1091655.6328000003 这类长尾，Excel 常规格式就露出来。
     */
    private function roundMoney(mixed $value): float
    {
        return round((float) $value, 2);
    }

    private function roundQty(mixed $value): float
    {
        return round((float) $value, 4);
    }

    /**
     * 差额着色方向：正数（有节余/利润）绿、负数（超支）红，±0.005 以内视为零不着色。
     *
     * @return 'up'|'down'|null
     */
    private function accentFor(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $diff = (float) $value;
        if ($diff > 0.0049) {
            return 'up';
        }
        if ($diff < -0.0049) {
            return 'down';
        }

        return null;
    }

    /**
     * 柱状图数据：专业维度的清单收入 vs 实际成本。
     * 实际成本未接入（项目没有任何实际费用记录）或该专业尚未归集时 actual 为 null，
     * 页面画「未归集」标注，不画 0 柱。
     *
     * @param list<array<string,mixed>> $disciplineRows
     * @return list<array<string,mixed>>
     */
    private function chartRows(array $disciplineRows, bool $actualConnected, float $crossActual): array
    {
        $rows = [];
        foreach ($disciplineRows as $row) {
            $rows[] = [
                'label' => (string) $row['name'],
                'income' => (float) $row['income'],
                'actual' => $actualConnected && $row['has_actual'] ? (float) $row['actual'] : null,
            ];
        }
        if ($crossActual != 0.0) {
            $rows[] = [
                'label' => '跨专业 / 未挂清单',
                'income' => 0.0,
                'actual' => $crossActual,
            ];
        }

        return $rows;
    }

    /** @return array<string,array{name:string,order:int}> */
    private function disciplineMap(): array
    {
        $map = [];
        $stmt = $this->db->query('SELECT discipline_code, discipline_name, display_order FROM Disciplines');
        foreach ($stmt->fetchAll() as $row) {
            $map[(string) $row['discipline_code']] = [
                'name' => (string) $row['discipline_name'],
                'order' => (int) $row['display_order'],
            ];
        }

        return $map;
    }

    /** @return list<array<string,mixed>> */
    private function loadItems(int $projectId, string $discipline): array
    {
        $sql = 'SELECT i.boq_item_id, i.discipline_code, i.group_path, i.seq_no, i.item_code, i.item_name,
                       i.unit, i.quantity, i.unit_price, i.material_id,
                       m.material_code, m.material_name
                  FROM Tender_Boq_Items i
                  LEFT JOIN Materials m ON m.material_id = i.material_id AND m.project_id = i.project_id
                 WHERE i.project_id = :project_id';
        $params = ['project_id' => $projectId];
        if ($discipline !== '') {
            $sql .= ' AND i.discipline_code = :discipline';
            $params['discipline'] = $discipline;
        }
        $sql .= ' ORDER BY i.discipline_code, i.seq_no, i.boq_item_id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * 组价成本单价（每父材料一行）：Σ 结果行数量 × 不含税单价。
     * 没有计价行、或单价合计为 0 的组价不出现在返回里，调用方按「未组价」处理。
     *
     * @return array<int,float>
     */
    private function costingUnitCosts(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT c.parent_material_id, COUNT(l.result_id) AS lines_cnt,
                    COALESCE(SUM(l.quantity * l.unit_price), 0) AS unit_cost
               FROM bom_costings c
               LEFT JOIN cost_line_results l
                      ON l.costing_id = c.costing_id AND l.project_id = c.project_id
              WHERE c.project_id = :project_id
              GROUP BY c.parent_material_id'
        );
        $stmt->execute(['project_id' => $projectId]);

        $costs = [];
        foreach ($stmt->fetchAll() as $row) {
            $unitCost = (float) $row['unit_cost'];
            if ((int) $row['lines_cnt'] < 1 || $unitCost <= 0.0) {
                continue;
            }
            $costs[(int) $row['parent_material_id']] = $unitCost;
        }

        return $costs;
    }

    /**
     * 材料实际成本净额（原记录 + 冲销 + 调整，直接 SUM amount）。
     *
     * @return array<int,float>
     */
    private function actualByMaterial(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT material_id, COALESCE(SUM(amount), 0) AS net
               FROM actual_cost_records
              WHERE project_id = :project_id AND material_id IS NOT NULL
              GROUP BY material_id'
        );
        $stmt->execute(['project_id' => $projectId]);

        $actual = [];
        foreach ($stmt->fetchAll() as $row) {
            $actual[(int) $row['material_id']] = (float) $row['net'];
        }

        return $actual;
    }

    private function actualRecordCount(int $projectId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(1) FROM actual_cost_records WHERE project_id = :project_id');
        $stmt->execute(['project_id' => $projectId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * 材料测算量（按空间录入的估算数量，父材料口径）。
     *
     * @return array<int,float>
     */
    private function estimatedByMaterial(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT e.material_id, COALESCE(SUM(e.estimated_quantity), 0) AS qty
               FROM Initial_Cost_Estimate_Detail e
               JOIN Buildings b ON b.building_id = e.building_id
              WHERE b.project_id = :project_id
              GROUP BY e.material_id'
        );
        $stmt->execute(['project_id' => $projectId]);

        $estimated = [];
        foreach ($stmt->fetchAll() as $row) {
            $estimated[(int) $row['material_id']] = (float) $row['qty'];
        }

        return $estimated;
    }

    /**
     * 测算成本与实际成本的对比单元是材料：有组价或有实际成本的材料才进表。
     * 清单量只用来出「目标成本」，所以筛选专业时按该专业引用的材料收敛，不跨专业借量。
     *
     * @param list<array<string,mixed>> $items
     * @param array<int,float> $costing
     * @param array<int,float> $actual
     * @param array<int,float> $estimated
     * @param array<int,array<string,bool>> $materialDisciplines
     * @return list<array<string,mixed>>
     */
    private function materialRows(
        int $projectId,
        array $items,
        array $costing,
        array $actual,
        array $estimated,
        string $discipline,
        array $materialDisciplines
    ): array {
        $boqQty = [];
        $boqItems = [];
        $referenced = [];
        foreach ($items as $item) {
            if ($item['material_id'] === null) {
                continue;
            }
            $materialId = (int) $item['material_id'];
            $referenced[$materialId] = true;
            $boqQty[$materialId] = ($boqQty[$materialId] ?? 0.0) + (float) $item['quantity'];
            $boqItems[$materialId] = ($boqItems[$materialId] ?? 0) + 1;
        }

        $ids = [];
        foreach (array_keys($costing) as $materialId) {
            $ids[(int) $materialId] = true;
        }
        foreach (array_keys($actual) as $materialId) {
            $ids[(int) $materialId] = true;
        }
        if ($discipline === '') {
            foreach (array_keys($estimated) as $materialId) {
                $ids[(int) $materialId] = true;
            }
        }
        if ($discipline !== '') {
            $ids = array_intersect_key($ids, $referenced);
        }
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_values(array_keys($ids));
        $stmt = $this->db->prepare(
            'SELECT m.material_id, m.material_code, m.material_name, m.unit,
                    COALESCE(cat.category_name, \'未分类\') AS category_name,
                    COALESCE(cat.sort_order, 0) AS category_sort
               FROM Materials m
               LEFT JOIN Material_Categories cat ON cat.category_id = m.category_id
              WHERE m.project_id = ? AND m.material_id IN (' . $placeholders . ')'
        );
        $stmt->execute(array_merge([$projectId], $params));

        $rows = [];
        foreach ($stmt->fetchAll() as $material) {
            $materialId = (int) $material['material_id'];
            // 筛选专业时，跨专业材料不参与：它一笔实际对不上单一专业，硬摊会让两个专业都失真。
            if ($discipline !== '' && count($materialDisciplines[$materialId] ?? []) > 1) {
                continue;
            }
            $unitCost = $costing[$materialId] ?? null;
            $qty = $boqQty[$materialId] ?? null;
            $target = ($unitCost !== null && $qty !== null) ? $unitCost * $qty : null;
            $net = $actual[$materialId] ?? null;
            if ($target === null && $net === null) {
                continue;
            }

            if ($target === null) {
                $status = 'unpriced';
            } elseif ($net === null) {
                $status = 'uncollected';
            } else {
                $status = 'collected';
            }

            $rows[] = [
                'material_id' => $materialId,
                'material_code' => (string) $material['material_code'],
                'material_name' => (string) $material['material_name'],
                'unit' => (string) $material['unit'],
                'category_name' => (string) $material['category_name'],
                'category_sort' => (int) $material['category_sort'],
                'boq_items' => $boqItems[$materialId] ?? null,
                'boq_qty' => $qty,
                'estimate_qty' => $estimated[$materialId] ?? null,
                'unit_cost' => $unitCost,
                'target_cost' => $target,
                'actual_cost' => $net,
                'diff' => ($target !== null && $net !== null) ? $target - $net : null,
                'status' => $status,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['category_sort'], $a['category_name'], $a['material_name']]
                <=> [$b['category_sort'], $b['category_name'], $b['material_name']];
        });

        return $rows;
    }
}
