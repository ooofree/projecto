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

        // 测算成本＝BOM 单价（组价成本单价）× 测算数量，先在材料级算出来，再按材料归属落到专业。
        // 没录测算量的材料不参与测算，也不拿清单量顶替（2026-12-23 全报表统一口径）。
        $materialMeasured = [];
        foreach ($costing as $materialId => $unitCost) {
            $estimateQty = $estimated[(int) $materialId] ?? null;
            if ($estimateQty === null) {
                continue;
            }
            $materialMeasured[(int) $materialId] = $unitCost * (float) $estimateQty;
        }

        $stats = [];
        $cross = [
            'code' => '__cross',
            'name' => '跨专业 / 未挂清单',
            'order' => 9000,
            'items' => 0,
            'income' => 0.0,
            'priced_items' => 0,
            'priced_income' => 0.0,
            'unpriced_items' => 0,
            'unestimated_items' => 0,
            'unlinked_items' => 0,
            'measured' => 0.0,
            'actual' => 0.0,
            'has_actual' => false,
        ];
        $itemRows = [];
        $totals = [
            'items' => 0,
            'income' => 0.0,
            'priced_items' => 0,
            'priced_income' => 0.0,
            'unpriced_items' => 0,
            'unestimated_items' => 0,
            'unlinked_items' => 0,
        ];

        foreach ($items as $item) {
            $materialId = $item['material_id'] !== null ? (int) $item['material_id'] : null;
            $quantity = (float) $item['quantity'];
            $income = $quantity * (float) $item['unit_price'];

            $unitCost = $materialId !== null ? ($costing[$materialId] ?? null) : null;
            $estimateQty = $materialId !== null ? ($estimated[$materialId] ?? null) : null;

            if ($materialId === null) {
                $status = 'unlinked';
            } elseif ($unitCost === null) {
                $status = 'unpriced';
            } elseif ($estimateQty === null) {
                $status = 'unestimated';
            } else {
                $status = 'priced';
            }

            $code = (string) $item['discipline_code'];
            // 跨专业材料的一笔金额对不上单一专业，整笔进跨专业桶，不摊到两个专业。
            $crossMaterial = $materialId !== null && count($materialDisciplines[$materialId] ?? []) > 1;
            if ($crossMaterial) {
                $bucket = &$cross;
            } else {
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
                        'unestimated_items' => 0,
                        'unlinked_items' => 0,
                        'measured' => 0.0,
                        'actual' => 0.0,
                        'has_actual' => false,
                    ];
                }
                $bucket = &$stats[$code];
            }

            $bucket['items']++;
            $bucket['income'] += $income;
            $totals['items']++;
            $totals['income'] += $income;

            if ($status === 'priced') {
                $bucket['priced_items']++;
                $bucket['priced_income'] += $income;
                $totals['priced_items']++;
                $totals['priced_income'] += $income;
            } elseif ($status === 'unpriced') {
                $bucket['unpriced_items']++;
                $totals['unpriced_items']++;
            } elseif ($status === 'unestimated') {
                $bucket['unestimated_items']++;
                $totals['unestimated_items']++;
            } else {
                $bucket['unlinked_items']++;
                $totals['unlinked_items']++;
            }
            unset($bucket);

            $itemRows[] = [
                'boq_item_id' => (int) $item['boq_item_id'],
                'discipline_code' => $code,
                'discipline_name' => $disciplines[$code]['name'] ?? $code,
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
                'estimate_qty' => $estimateQty === null ? null : (float) $estimateQty,
                'material_measured' => $materialId !== null ? ($materialMeasured[$materialId] ?? null) : null,
                'status' => $status,
            ];
        }

        // 测算金额按材料归属：单专业材料进该专业，跨专业 / 未挂清单材料进 __cross 桶。
        foreach ($materialMeasured as $materialId => $amount) {
            $codes = array_keys($materialDisciplines[$materialId] ?? []);
            if ($discipline !== '' && $codes !== [$discipline]) {
                continue;
            }
            if (count($codes) === 1 && isset($stats[(string) $codes[0]])) {
                $stats[(string) $codes[0]]['measured'] += $amount;
                continue;
            }
            $cross['measured'] += $amount;
        }

        $measuredTotal = $cross['measured'];
        foreach ($stats as $stat) {
            $measuredTotal += $stat['measured'];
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
            $cross['actual'] += $net;
            $cross['has_actual'] = true;
            $crossMaterials++;
        }

        $disciplineRows = [];
        foreach ($stats as $stat) {
            $disciplineRows[] = $stat;
        }
        usort($disciplineRows, static fn (array $a, array $b): int => [$a['order'], $a['code']] <=> [$b['order'], $b['code']]);

        $materials = $this->materialRows($projectId, $items, $costing, $actual, $estimated, $discipline, $materialDisciplines, $disciplines);

        return [
            'overview' => [
                'items' => $totals['items'],
                'income' => $totals['income'],
                'priced_items' => $totals['priced_items'],
                'priced_income' => $totals['priced_income'],
                'unpriced_items' => $totals['unpriced_items'],
                'unestimated_items' => $totals['unestimated_items'],
                'unlinked_items' => $totals['unlinked_items'],
                'measured' => $measuredTotal,
                'measured_cross' => $cross['measured'],
                'measured_materials' => count($materialMeasured),
                'actual' => $actualConnected ? $actualTotal : null,
                'actual_records' => $actualRecordCount,
                'actual_materials' => $actualMaterials,
                'actual_cross' => $crossActual,
                'actual_cross_materials' => $crossMaterials,
            ],
            'disciplines' => $disciplineRows,
            'cross' => $cross,
            'items' => $itemRows,
            'materials' => $materials,
            'chart' => $this->chartRows($disciplineRows, $actualConnected, $crossActual),
            'actual_connected' => $actualConnected,
            'printed_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 三价对比（2026-12-23 新增）：按材料并列三个单价——清单综合单价 / 测算组价单价 / 实际单价。
     *
     * - 清单单价 = Σ(清单量×综合单价) ÷ Σ清单量，同一材料挂多个清单项时取加权平均；
     *   这是三个价格里唯一能直接对齐的单价：另外两个都是一个材料一个单价。
     * - 测算单价 = 组价成本单价（cost_line_results 合计，不含税），无组价返回 null。
     * - 实际单价 = 实际费用净额 ÷ 清单量。实际记录只记金额不记数量，
     *   分母只能用清单量，属推算值，页面必须写明，不能当成「实际采购单价」。
     * - 只有挂了材料的清单项才能拆到材料；未挂材料的清单项只计数，不进图也不进表。
     * - 材料被多个专业引用时进「跨专业 / 未挂清单」一组，不在各专业重复出现（与本页其他区块一致）。
     *
     * @return array{
     *   groups: list<array<string,mixed>>,
     *   rows: list<array<string,mixed>>,
     *   actual_connected: bool,
     *   linked_items: int,
     *   unlinked_items: int
     * }
     */
    public function threePriceReport(int $projectId): array
    {
        $disciplines = $this->disciplineMap();
        $costing = $this->costingUnitCosts($projectId);
        $actual = $this->actualByMaterial($projectId);
        $estimated = $this->estimatedByMaterial($projectId);
        $actualConnected = $this->actualRecordCount($projectId) > 0;
        $items = $this->loadItems($projectId, '');

        // 材料聚合：数量、金额，同时记录它出现在哪些专业。
        $agg = [];
        $materialDisciplines = [];
        $unlinkedItems = 0;
        foreach ($items as $item) {
            if ($item['material_id'] === null) {
                $unlinkedItems++;
                continue;
            }
            $materialId = (int) $item['material_id'];
            $code = (string) $item['discipline_code'];
            $quantity = (float) $item['quantity'];
            $agg[$materialId]['qty'] = ($agg[$materialId]['qty'] ?? 0.0) + $quantity;
            $agg[$materialId]['amount'] = ($agg[$materialId]['amount'] ?? 0.0) + $quantity * (float) $item['unit_price'];
            $agg[$materialId]['items'] = ($agg[$materialId]['items'] ?? 0) + 1;
            $materialDisciplines[$materialId][$code] = true;
        }
        if ($agg === []) {
            return [
                'groups' => [],
                'rows' => [],
                'actual_connected' => $actualConnected,
                'linked_items' => 0,
                'unlinked_items' => $unlinkedItems,
            ];
        }

        $meta = $this->materialMeta($projectId, array_keys($agg));

        // 分组：单专业 → 该专业；多专业 → 跨专业桶。桶按 Disciplines 顺序，跨专业永远垫底。
        $groups = [];
        foreach ($materialDisciplines as $materialId => $codes) {
            $materialId = (int) $materialId;
            if (count($codes) > 1) {
                $groupKey = '__cross';
                $groupName = '跨专业 / 未挂清单';
                $groupOrder = 9000;
            } else {
                $groupKey = (string) array_key_first($codes);
                $groupName = $disciplines[$groupKey]['name'] ?? $groupKey;
                $groupOrder = $disciplines[$groupKey]['order'] ?? 500;
            }
            $qty = (float) $agg[$materialId]['qty'];
            $boqAmount = (float) $agg[$materialId]['amount'];
            $boqUnitPrice = $qty > 0 ? $boqAmount / $qty : null;
            $unitCost = $costing[$materialId] ?? null;
            $estQty = $estimated[$materialId] ?? null;
            // 测算成本＝BOM 单价×测算数量（不是清单量）；没录测算量就返回 null，不拿清单量顶替。
            $measuredAmount = ($unitCost !== null && $estQty !== null) ? $unitCost * (float) $estQty : null;
            $net = $actual[$materialId] ?? null;
            $actualUnitPrice = ($net !== null && $qty > 0) ? (float) $net / $qty : null;

            $groups[$groupKey] ??= [
                'code' => $groupKey,
                'name' => $groupName,
                'order' => $groupOrder,
                'materials' => [],
            ];
            $groups[$groupKey]['materials'][] = [
                'material_id' => $materialId,
                'material_code' => $meta[$materialId]['code'] ?? '',
                'material_name' => $meta[$materialId]['name'] ?? ('材料#' . $materialId),
                'unit' => $meta[$materialId]['unit'] ?? '',
                'boq_items' => (int) $agg[$materialId]['items'],
                'boq_qty' => $qty,
                'boq_unit_price' => $boqUnitPrice,
                'boq_amount' => $boqAmount,
                'est_qty' => $estQty === null ? null : (float) $estQty,
                'measured_unit_cost' => $unitCost,
                'measured_amount' => $measuredAmount,
                'actual_amount' => $net === null ? null : (float) $net,
                'actual_unit_price' => $actualUnitPrice,
                'diff_cost' => ($boqAmount !== null && $measuredAmount !== null) ? $boqAmount - $measuredAmount : null,
                'diff_actual' => ($boqAmount !== null && $net !== null) ? $boqAmount - (float) $net : null,
                'status' => $unitCost === null ? 'unpriced' : ($estQty === null ? 'unestimated' : ($net === null ? 'uncollected' : 'collected')),
            ];
        }

        // 只有清单项的空白专业也要留一个空组，页面才能如实显示「该专业尚未挂材料」。
        foreach ($items as $item) {
            $code = (string) $item['discipline_code'];
            $groups[$code] ??= [
                'code' => $code,
                'name' => $disciplines[$code]['name'] ?? $code,
                'order' => $disciplines[$code]['order'] ?? 500,
                'materials' => [],
            ];
        }

        $groupRows = array_values($groups);
        usort($groupRows, static fn (array $a, array $b): int => [$a['order'], $a['code']] <=> [$b['order'], $b['code']]);

        $rows = [];
        foreach ($groupRows as $group) {
            $materials = $group['materials'];
            usort($materials, static fn (array $a, array $b): int => [$a['material_name']] <=> [$b['material_name']]);
            foreach ($materials as $material) {
                $rows[] = $material + ['group_code' => $group['code'], 'group_name' => $group['name']];
            }
        }

        return [
            'groups' => $groupRows,
            'rows' => $rows,
            'actual_connected' => $actualConnected,
            'linked_items' => count($items) - $unlinkedItems,
            'unlinked_items' => $unlinkedItems,
        ];
    }

    /**
     * 单个专业的三价对比（一个专业一页）：复用 threePriceReport 的聚合，
     * 只取该专业一组给柱状图与明细表，其余专业作为切换导航。
     *
     * 传空或传了不存在的专业代码时，退回第一个有材料的专业（都没有材料则退回第一组），
     * 避免导航参数被手改后页面变空白。
     *
     * @return array{group: ?array<string,mixed>, groups: array<int,array<string,mixed>>, rows: array<int,array<string,mixed>>, actual_connected: bool, linked_items: int, unlinked_items: int}
     */
    public function threePriceDiscipline(int $projectId, string $code): array
    {
        $report = $this->threePriceReport($projectId);

        $selected = null;
        foreach ($report['groups'] as $group) {
            if ((string) $group['code'] === $code) {
                $selected = $group;
                break;
            }
        }
        if ($selected === null) {
            foreach ($report['groups'] as $group) {
                if ($group['materials'] !== []) {
                    $selected = $group;
                    break;
                }
            }
        }
        $selected ??= $report['groups'][0] ?? null;

        $rows = [];
        if ($selected !== null) {
            foreach ($report['rows'] as $row) {
                if ((string) $row['group_code'] === (string) $selected['code']) {
                    $rows[] = $row;
                }
            }
        }

        return [
            'group' => $selected,
            'groups' => $report['groups'],
            'rows' => $rows,
            'actual_connected' => (bool) $report['actual_connected'],
            'linked_items' => (int) $report['linked_items'],
            'unlinked_items' => (int) $report['unlinked_items'],
        ];
    }

    /**
     * 材料基础信息（编码/名称/单位），按项目隔离。
     *
     * @param list<int> $materialIds
     * @return array<int,array{code: string, name: string, unit: string}>
     */
    private function materialMeta(int $projectId, array $materialIds): array
    {
        if ($materialIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($materialIds), '?'));
        $stmt = $this->db->prepare(
            'SELECT material_id, material_code, material_name, unit
               FROM Materials
              WHERE project_id = ? AND material_id IN (' . $placeholders . ')'
        );
        $stmt->execute(array_merge([$projectId], array_values($materialIds)));

        $meta = [];
        foreach ($stmt->fetchAll() as $row) {
            $meta[(int) $row['material_id']] = [
                'code' => (string) $row['material_code'],
                'name' => (string) $row['material_name'],
                'unit' => (string) ($row['unit'] ?? ''),
            ];
        }

        return $meta;
    }

    /**
     * 导出工作簿的四张工作表：前三张与页面区块一致（清单与测算 / 测算与实际 / 清单与实际），
     * 第四张是按材料的三价对比明细。缺数据写「未接入」/「未归集」/「未组价」，不写 0；合计行高亮。
     *
     * @return list<array{name: string, headers: array<int,string>, rows: array<int,array<int,mixed>>, options: array<string,mixed>}>
     */
    public function exportSheets(int $projectId, string $projectName, string $discipline = ''): array
    {
        $report = $this->report($projectId, $discipline);
        $overview = $report['overview'];

        $disciplineLabel = $discipline === '' ? '全部专业' : $discipline;
        $metaLine = '口径: 清单收入与组价成本均为不含税；实际成本只取费用记录净额（不含采购收货/劳务/财务实付层）；实际未接入不按 0 计；不显示利润率';
        $filterLine = '范围: ' . $disciplineLabel . ' · 清单 ' . (int) $overview['items'] . ' 项';
        $printedAt = '导出时间: ' . (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s') . '（CST）';

        $sheet1Rows = [];
        $sheet1Accents = [];
        $sheet1Bucket = static function (array $row): array {
            return [
                (string) $row['name'],
                (int) $row['items'],
                (float) $row['income'],
                (int) $row['priced_items'],
                (float) $row['priced_income'],
                (float) $row['measured'],
                (int) $row['unpriced_items'],
                (int) $row['unestimated_items'],
                (int) $row['unlinked_items'],
            ];
        };
        $buckets = $report['disciplines'];
        if ((int) ($report['cross']['items'] ?? 0) > 0 || (float) ($report['cross']['measured'] ?? 0) > 0) {
            $buckets[] = $report['cross'];
        }
        foreach ($buckets as $row) {
            $rowMeasured = (int) $row['priced_items'] > 0 && (float) $row['measured'] !== 0.0;
            $rowDiff = $rowMeasured ? (float) $row['priced_income'] - (float) $row['measured'] : null;
            $cells = $sheet1Bucket($row);
            $sheet1Rows[] = [
                $cells[0],
                $cells[1],
                $this->roundMoney($cells[2]),
                $cells[3],
                $cells[3] > 0 ? $this->roundMoney($cells[4]) : '—',
                $rowMeasured ? $this->roundMoney($cells[5]) : ($cells[3] > 0 ? '未测算量' : '未组价'),
                $rowDiff === null ? '—' : $this->roundMoney($rowDiff),
                $cells[6],
                $cells[7],
                $cells[8],
            ];
            $accent = $this->accentFor($rowDiff);
            if ($accent !== null) {
                $sheet1Accents['G' . (7 + count($sheet1Rows) - 1)] = $accent;
            }
        }
        $dataCount1 = count($sheet1Rows);
        $hasMeasured = (int) $overview['priced_items'] > 0 && (float) $overview['measured'] !== 0.0;
        $totalDiff1 = $hasMeasured ? (float) $overview['priced_income'] - (float) $overview['measured'] : null;
        $sheet1Rows[] = [
            '合计',
            (int) $overview['items'],
            $this->roundMoney($overview['income']),
            (int) $overview['priced_items'],
            (int) $overview['priced_items'] > 0 ? $this->roundMoney($overview['priced_income']) : '—',
            $hasMeasured ? $this->roundMoney($overview['measured']) : '未测算量',
            $totalDiff1 === null ? '—' : $this->roundMoney($totalDiff1),
            (int) $overview['unpriced_items'],
            (int) $overview['unestimated_items'],
            (int) $overview['unlinked_items'],
        ];
        if ($dataCount1 > 0 && ($accent = $this->accentFor($totalDiff1)) !== null) {
            $sheet1Accents['G' . (7 + $dataCount1)] = $accent;
        }
        $sheet1 = [
            'name' => '清单与测算成本',
            'headers' => ['专业', '清单项', '清单合价(不含税)', '已测算项', '已测算合价', '测算成本(BOM×测算量)', '差额(清单-测算)', '未组价项', '未测算量项', '未挂材料项'],
            'rows' => $sheet1Rows,
            'options' => [
                'title' => '清单与测算成本 · ' . $projectName,
                'meta' => [$printedAt, $filterLine, $metaLine, '测算成本＝BOM单价×测算量；没录测算量的材料写「未测算量」，不拿清单量顶替；差额只比已测算部分'],
                'fixedWidths' => [0 => 16.0, 1 => 9.0, 2 => 17.0, 3 => 10.0, 4 => 15.0, 5 => 20.0, 6 => 17.0, 7 => 10.0, 8 => 12.0, 9 => 12.0],
                'highlightRows' => $dataCount1 > 0 ? [7 + $dataCount1] : [],
                'accentCells' => $sheet1Accents,
            ],
        ];

        // 第二节按专业对比（与页面第二节柱状图同源，行＝专业 + 跨专业桶）：材料级明细在「三价对比(按材料)」。
        $sheet2Rows = [];
        $sheet2Accents = [];
        $targetTotal = 0.0;
        $actualTotal = 0.0;
        $diffTotal = 0.0;
        $hasTarget = false;
        $hasActual = false;
        foreach ($buckets as $row) {
            $rowMeasured = (float) $row['measured'] > 0;
            $rowHasActual = (bool) ($row['has_actual'] ?? false);
            // 与页面第二节同一取舍：没有测算成本也没有实际成本的专业不出行（那些专业在第一张表里已经列过）。
            if (!$rowMeasured && !$rowHasActual) {
                continue;
            }
            if ($rowMeasured) {
                $targetTotal += (float) $row['measured'];
                $hasTarget = true;
            }
            if ($rowHasActual) {
                $actualTotal += (float) $row['actual'];
                $hasActual = true;
            }
            $rowDiff2 = ($rowMeasured && $rowHasActual) ? (float) $row['measured'] - (float) $row['actual'] : null;
            if ($rowDiff2 !== null) {
                $diffTotal += $rowDiff2;
            }
            $sheet2Rows[] = [
                (string) $row['name'],
                $rowMeasured ? $this->roundMoney($row['measured']) : '未测算量',
                $rowHasActual ? $this->roundMoney($row['actual']) : ($report['actual_connected'] ? '未归集' : '未接入'),
                $rowDiff2 === null ? '—' : $this->roundMoney($rowDiff2),
                $rowMeasured ? ($rowHasActual ? '已对比' : ($report['actual_connected'] ? '未归集实际' : '未接入')) : '未测算量',
            ];
            if (($accent = $this->accentFor($rowDiff2)) !== null) {
                $sheet2Accents['D' . (7 + count($sheet2Rows) - 1)] = $accent;
            }
        }
        $dataCount2 = count($sheet2Rows);
        if ($dataCount2 > 0) {
            $totalDiff2 = ($hasTarget && $hasActual) ? $diffTotal : null;
            $sheet2Rows[] = [
                '合计',
                $hasTarget ? $this->roundMoney($targetTotal) : '未测算量',
                $hasActual ? $this->roundMoney($actualTotal) : '未接入',
                $totalDiff2 === null ? '—' : $this->roundMoney($totalDiff2),
                '',
            ];
            if (($accent = $this->accentFor($totalDiff2)) !== null) {
                $sheet2Accents['D' . (7 + $dataCount2)] = $accent;
            }
        }
        $sheet2 = [
            'name' => '测算与实际成本',
            'headers' => ['专业', '测算成本(BOM×测算量)', '实际成本(净额)', '差额(测算-实际)', '状态'],
            'rows' => $sheet2Rows,
            'options' => [
                'title' => '测算成本与实际成本 · ' . $projectName,
                'meta' => [$printedAt, $filterLine, $metaLine, '按专业一行，只列有测算成本或实际成本的专业；测算成本＝BOM单价×测算量，实际成本取该专业材料的费用净额，跨专业/未挂清单单列不摊；材料级明细见「三价对比(按材料)」'],
                'fixedWidths' => [0 => 22.0, 1 => 22.0, 2 => 20.0, 3 => 18.0, 4 => 14.0],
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

        return [$sheet1, $sheet2, $sheet3, $this->threePriceSheet($projectId, $projectName, $printedAt, $filterLine)];
    }

    /**
     * 单专业三价对比导出：一张表，列与页面「XX · 三价明细」同序同口径，只含该专业的材料。
     * 缺值写文字占位（未组价 / 未测算量 / 未接入 / 未归集），合计行高亮，差额正绿负红。
     *
     * @return list<array{name: string, headers: array<int,string>, rows: array<int,array<int,mixed>>, options: array<string,mixed>}>
     */
    public function disciplineExportSheets(int $projectId, string $projectName, string $code): array
    {
        $three = $this->threePriceDiscipline($projectId, $code);
        $group = $three['group'] ?? null;
        $groupName = (string) ($group['name'] ?? '专业');
        $actualConnected = (bool) $three['actual_connected'];
        $printedAt = '导出时间: ' . (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s') . '（CST）';

        $rows = [];
        $accents = [];
        $totalBoq = 0.0;
        $totalMeasured = 0.0;
        $totalMeasuredBoq = 0.0;
        $totalActual = 0.0;
        $measuredItems = 0;
        $collectedItems = 0;
        foreach ($three['rows'] as $row) {
            $totalBoq += (float) ($row['boq_amount'] ?? 0.0);
            if ($row['measured_amount'] !== null) {
                $measuredItems++;
                $totalMeasured += (float) $row['measured_amount'];
                $totalMeasuredBoq += (float) ($row['boq_amount'] ?? 0.0);
            }
            if ($row['status'] === 'collected') {
                $collectedItems++;
                $totalActual += (float) ($row['actual_amount'] ?? 0.0);
            }
            // 量差＝清单量−测算量，与页面表格同一算法；任一边缺就写「—」，不按 0 顶替
            $qtyDiff = ($row['boq_qty'] !== null && $row['est_qty'] !== null)
                ? $this->roundQty((float) $row['boq_qty'] - (float) $row['est_qty'])
                : '—';
            $rows[] = [
                (string) $row['material_code'],
                (string) $row['material_name'],
                (string) $row['unit'],
                $this->roundQty($row['boq_qty']),
                $row['boq_unit_price'] === null ? '未知' : $this->roundMoney($row['boq_unit_price']),
                $this->roundMoney($row['boq_amount'] ?? 0.0),
                $row['est_qty'] === null ? '未录入' : $this->roundQty($row['est_qty']),
                $qtyDiff,
                $row['measured_unit_cost'] === null ? '未组价' : $this->roundMoney($row['measured_unit_cost']),
                $row['measured_amount'] === null
                    ? ($row['measured_unit_cost'] === null ? '未组价' : '未测算量')
                    : $this->roundMoney($row['measured_amount']),
                $row['actual_amount'] === null
                    ? ($actualConnected ? '未归集' : '未接入')
                    : $this->roundMoney($row['actual_amount']),
                $row['diff_cost'] === null ? '—' : $this->roundMoney($row['diff_cost']),
                $row['diff_actual'] === null
                    ? ($actualConnected ? '未归集' : '未接入')
                    : $this->roundMoney($row['diff_actual']),
            ];
            $rowNumber = 7 + count($rows) - 1;
            // 量差也是差值，与差额同一套绿/红（H 列）。
            if (is_float($qtyDiff) && ($accent = $this->accentFor($qtyDiff)) !== null) {
                $accents['H' . $rowNumber] = $accent;
            }
            if (($accent = $this->accentFor($row['diff_cost'] ?? null)) !== null) {
                $accents['L' . $rowNumber] = $accent;
            }
            if (($accent = $this->accentFor($row['diff_actual'] ?? null)) !== null) {
                $accents['M' . $rowNumber] = $accent;
            }
        }

        $dataCount = count($rows);
        $highlightRows = [];
        if ($dataCount > 0) {
            $totalDiffCost = $measuredItems > 0 ? $this->roundMoney($totalMeasuredBoq - $totalMeasured) : '—';
            $totalDiffActual = $actualConnected && $collectedItems > 0 ? $this->roundMoney($totalBoq - $totalActual) : ($actualConnected ? '未归集' : '未接入');
            $rows[] = [
                '合计',
                (string) $dataCount . ' 个材料',
                '',
                '',
                '',
                $this->roundMoney($totalBoq),
                '',
                '',
                '',
                $measuredItems > 0 ? $this->roundMoney($totalMeasured) : '未测算',
                $actualConnected ? $this->roundMoney($totalActual) : '未接入',
                $totalDiffCost,
                $totalDiffActual,
            ];
            $totalRow = 7 + $dataCount;
            $highlightRows[] = $totalRow;
            if (is_float($totalDiffCost) && ($accent = $this->accentFor($totalDiffCost)) !== null) {
                $accents['L' . $totalRow] = $accent;
            }
            if (is_float($totalDiffActual) && ($accent = $this->accentFor($totalDiffActual)) !== null) {
                $accents['M' . $totalRow] = $accent;
            }
        }

        return [[
            'name' => $groupName . '三价对比',
            'headers' => ['材料编码', '材料', '单位', '清单量', '清单单价', '清单合价', '测算量', '量差', 'BOM单价', '测算成本', '实际净额', '清单-测算', '清单-实际'],
            'rows' => $rows,
            'options' => [
                'title' => $groupName . ' · 三价对比 · ' . $projectName,
                'meta' => [
                    $printedAt,
                    '范围: ' . $groupName . ' · ' . $dataCount . ' 个材料（只含本专业已挂材料的清单项）',
                    '口径: 清单合价＝清单量×甲方综合单价（不含税）；测算成本＝BOM单价×测算量；量差＝清单量−测算量；实际净额＝实际费用记录净额；量差与差额都按正绿负红着色，缺值写未组价/未测算量/未接入',
                ],
                'fixedWidths' => [0 => 16.0, 1 => 32.0, 2 => 8.0, 3 => 12.0, 4 => 12.0, 5 => 14.0, 6 => 10.0, 7 => 10.0, 8 => 12.0, 9 => 14.0, 10 => 14.0, 11 => 14.0, 12 => 14.0],
                'highlightRows' => $highlightRows,
                'accentCells' => $accents,
            ],
        ]];
    }

    /**
     * 第四张表：按材料的三价对比（清单单价 / 测算单价 / 实际单价），与页面第四节同源。
     *
     * @return array{name: string, headers: array<int,string>, rows: array<int,array<int,mixed>>, options: array<string,mixed>}
     */
    private function threePriceSheet(int $projectId, string $projectName, string $printedAt, string $filterLine): array
    {
        $three = $this->threePriceReport($projectId);
        $actualConnected = (bool) $three['actual_connected'];

        $rows = [];
        $accents = [];
        $statusLabels = [
            'collected' => '已归集',
            'uncollected' => '未归集实际',
            'unpriced' => '未组价',
            'unestimated' => '未测算量',
        ];
        foreach ($three['rows'] as $row) {
            // 量差＝清单量−测算量，与页面材料明细表同一算法；任一边缺就写「—」
            $qtyDiff = ($row['boq_qty'] !== null && $row['est_qty'] !== null)
                ? $this->roundQty((float) $row['boq_qty'] - (float) $row['est_qty'])
                : '—';
            $rows[] = [
                (string) $row['group_name'],
                (string) $row['material_code'],
                (string) $row['material_name'],
                (string) $row['unit'],
                (int) $row['boq_items'],
                $this->roundQty($row['boq_qty']),
                $row['boq_unit_price'] === null ? '未知' : $this->roundMoney($row['boq_unit_price']),
                $this->roundMoney($row['boq_amount'] ?? 0.0),
                $row['est_qty'] === null ? '未录入' : $this->roundQty($row['est_qty']),
                $qtyDiff,
                $row['measured_unit_cost'] === null ? '未组价' : $this->roundMoney($row['measured_unit_cost']),
                $row['measured_amount'] === null ? ($row['measured_unit_cost'] === null ? '未组价' : '未测算量') : $this->roundMoney($row['measured_amount']),
                $row['actual_amount'] === null
                    ? ($actualConnected ? '未归集' : '未接入')
                    : $this->roundMoney($row['actual_amount']),
                $row['diff_cost'] === null ? '—' : $this->roundMoney($row['diff_cost']),
                $row['diff_actual'] === null
                    ? ($actualConnected ? '未归集' : '未接入')
                    : $this->roundMoney($row['diff_actual']),
                $statusLabels[$row['status']] ?? '未知',
            ];
            $rowNumber = 7 + count($rows) - 1;
            // 量差也是差值（J 列），与差额同一套绿/红。
            if (is_float($qtyDiff) && ($accent = $this->accentFor($qtyDiff)) !== null) {
                $accents['J' . $rowNumber] = $accent;
            }
            if (($accent = $this->accentFor($row['diff_cost'] ?? null)) !== null) {
                $accents['N' . $rowNumber] = $accent;
            }
            if (($accent = $this->accentFor($row['diff_actual'] ?? null)) !== null) {
                $accents['O' . $rowNumber] = $accent;
            }
        }

        return [
            'name' => '三价对比(按材料)',
            'headers' => ['专业', '材料编码', '材料', '单位', '清单项', '清单量', '清单单价', '清单合价', '测算量', '量差', 'BOM单价', '测算成本', '实际净额', '清单-测算', '清单-实际', '状态'],
            'rows' => $rows,
            'options' => [
                'title' => '三价对比 · ' . $projectName,
                'meta' => [
                    $printedAt,
                    '范围: 全部专业 · 三价对比含全部专业的材料',
                    '口径: 清单合价＝清单量×甲方综合单价（不含税）；测算成本＝BOM单价（组价成本单价）×测算量；量差＝清单量−测算量；实际净额＝实际费用记录净额；清单-测算含「清单量 vs 测算量」的量差，量差与差额都按正绿负红着色',
                ],
                'fixedWidths' => [0 => 18.0, 1 => 16.0, 2 => 30.0, 3 => 8.0, 4 => 8.0, 5 => 12.0, 6 => 12.0, 7 => 14.0, 8 => 10.0, 9 => 10.0, 10 => 12.0, 11 => 14.0, 12 => 14.0, 13 => 14.0, 14 => 14.0, 15 => 12.0],
                'accentCells' => $accents,
            ],
        ];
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
        array $materialDisciplines,
        array $disciplineMap = []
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
        foreach (array_keys($estimated) as $materialId) {
            $ids[(int) $materialId] = true;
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
            $estimateQty = $estimated[$materialId] ?? null;
            // 目标成本＝BOM 单价×测算量；没录测算量就没有目标成本，不拿清单量顶替。
            $target = ($unitCost !== null && $estimateQty !== null) ? $unitCost * (float) $estimateQty : null;
            $net = $actual[$materialId] ?? null;
            if ($target === null && $net === null) {
                continue;
            }

            if ($unitCost === null) {
                $status = 'unpriced';
            } elseif ($estimateQty === null) {
                $status = 'unestimated';
            } elseif ($net === null) {
                $status = 'uncollected';
            } else {
                $status = 'collected';
            }

            // 材料归属：单专业材料写专业名；被多个专业引用写跨专业；没有清单项写未挂清单。
            // 明细表按专业排在前面，和上面两张按专业的图对得上。
            $codes = array_keys($materialDisciplines[$materialId] ?? []);
            if ($codes === []) {
                $disciplineName = '未挂清单';
                $disciplineOrder = 9100;
            } elseif (count($codes) > 1) {
                $disciplineName = '跨专业';
                $disciplineOrder = 9000;
            } else {
                $code = (string) $codes[0];
                $disciplineName = (string) ($disciplineMap[$code]['name'] ?? $code);
                $disciplineOrder = (int) ($disciplineMap[$code]['order'] ?? 500);
            }

            $rows[] = [
                'material_id' => $materialId,
                'material_code' => (string) $material['material_code'],
                'material_name' => (string) $material['material_name'],
                'unit' => (string) $material['unit'],
                'discipline_name' => $disciplineName,
                'discipline_order' => $disciplineOrder,
                'category_name' => (string) $material['category_name'],
                'category_sort' => (int) $material['category_sort'],
                'boq_items' => $boqItems[$materialId] ?? null,
                'boq_qty' => $qty,
                'estimate_qty' => $estimateQty === null ? null : (float) $estimateQty,
                'unit_cost' => $unitCost,
                'target_cost' => $target,
                'actual_cost' => $net,
                'diff' => ($target !== null && $net !== null) ? $target - $net : null,
                'status' => $status,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['discipline_order'], $a['category_sort'], $a['category_name'], $a['material_name']]
                <=> [$b['discipline_order'], $b['category_sort'], $b['category_name'], $b['material_name']];
        });

        return $rows;
    }
}
