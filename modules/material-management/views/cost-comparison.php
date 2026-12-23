<?php
ob_start();
require __DIR__ . '/_nav.php';

/**
 * 清单成本对比（三向对比报表）
 *
 * 口径约定（改这个页面之前先读 CostComparisonService 顶部注释）：
 * - 清单收入、测算成本、实际成本三个金额并列展示；实际成本未接入时显示「未接入」，不按 0 计。
 * - 差额只在两端都有值时给出；不显示利润率（税费/公式未定前只显示金额差）。
 * - 实际成本按材料归集，多专业材料进「跨专业」一行，不分摊到清单项或专业。
 * - 柱状图用纯 SVG，不引图表库；未归集的专业画虚线占位，不画 0 柱。
 */

$overview = $report['overview'];
$disciplineRows = $report['disciplines'];
$materials = $report['materials'];
$chartRows = $report['chart'];
$actualConnected = (bool) $report['actual_connected'];
$filterDiscipline = (string) ($filters['discipline'] ?? '');

// 金额格式化与差额着色与单专业三价页共用一套，避免两处判断漂移。
require __DIR__ . '/_costcmp-format.php';
$percent = static function (float $part, float $whole): string {
    return $whole > 0 ? number_format($part / $whole * 100, 1) . '%' : '—';
};
// 图表轴标签：一万以上折万元，一万以下直接给元，避免「0.0 万」这种看不出量级的写法。
$axisMoney = static function (?float $value): string {
    if ($value === null) {
        return '未归集';
    }
    if (abs($value) >= 10000) {
        return number_format($value / 10000, 1) . ' 万';
    }

    return number_format($value, 0) . ' 元';
};

$pricedDiff = (float) $overview['priced_income'] - (float) $overview['measured'];
// 有没有测算金额：口径是 BOM 单价×测算量，材料没录测算量就不算「已测算」。
$hasMeasured = (float) $overview['measured'] > 0;
$actualDiff = $overview['actual'] === null ? null : $overview['income'] - $overview['actual'];
$coverage = $overview['items'] > 0 ? $overview['priced_items'] / $overview['items'] * 100 : 0.0;

$pricedItems = [];
$blockedItems = [];
foreach ($report['items'] as $item) {
    if ($item['status'] === 'priced') {
        $pricedItems[] = $item;
    } elseif ($item['status'] === 'unpriced' || $item['status'] === 'unestimated') {
        $blockedItems[] = $item;
    }
}

// 表一行：按专业 + 跨专业桶（有数据时才追加）
$tableBuckets = $disciplineRows;
$crossRow = $report['cross'] ?? null;
if ($crossRow !== null && ((int) $crossRow['items'] > 0 || (float) $crossRow['measured'] > 0)) {
    $tableBuckets[] = $crossRow;
}
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">项目清单 · 成本对比</p>
        <h1>清单成本对比</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?>。
            同一张表并列三层事实：<b>清单</b>（甲方综合单价×招标量）、<b>测算</b>（BOM 组价成本单价×测算量）、
            <b>实际</b>（已登记的实际费用净额），全部按不含税口径。
        </p>
        <p class="muted">
            材料维度的收口口径见<a href="?page=material-cost-summary">材料成本汇总</a>，
            清单挂接与明细核对见<a href="?page=tender-list">招标清单</a>。
        </p>
    </div>
    <form method="post" action="" class="inline-form toolbar-export">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.cost_comparison.export">
        <input type="hidden" name="discipline" value="<?= $escape($filterDiscipline) ?>">
        <button class="button button-secondary" type="submit">导出 Excel</button>
    </form>
</section>

<section class="costcmp-metrics">
    <div class="costcmp-metric">
        <span class="costcmp-metric__label">清单收入（不含税）</span>
        <span class="costcmp-metric__value"><?= $escape(number_format((float) $overview['income'], 2)) ?></span>
        <span class="costcmp-metric__sub">
            <?= (int) $overview['items'] ?> 项 · 已挂父材料 <?= (int) $overview['items'] - (int) $overview['unlinked_items'] ?> 项
        </span>
    </div>
    <div class="costcmp-metric">
        <span class="costcmp-metric__label">测算成本（BOM×测算量）</span>
        <?php if ($hasMeasured): ?>
            <span class="costcmp-metric__value"><?= $escape(number_format((float) $overview['measured'], 2)) ?></span>
        <?php else: ?>
            <span class="costcmp-metric__value is-unknown">未测算</span>
        <?php endif; ?>
        <span class="costcmp-metric__sub">
            已测算 <?= (int) $overview['priced_items'] ?> / <?= (int) $overview['items'] ?> 项（<?= $percent((float) $overview['priced_items'], (float) $overview['items']) ?>）
            · <?= (int) ($overview['measured_materials'] ?? 0) ?> 个材料有 BOM 与测算量
            · 覆盖清单合价 <?= $percent((float) $overview['priced_income'], (float) $overview['income']) ?>
        </span>
    </div>
    <div class="costcmp-metric">
        <span class="costcmp-metric__label">实际成本（净额）</span>
        <?php if ($actualConnected): ?>
            <span class="costcmp-metric__value"><?= $escape(number_format((float) $overview['actual'], 2)) ?></span>
            <span class="costcmp-metric__sub">
                <?= (int) $overview['actual_records'] ?> 笔费用记录 · <?= (int) $overview['actual_materials'] ?> 个材料
                <?php if ((int) $overview['actual_cross_materials'] > 0): ?>
                    · 其中跨专业/未挂清单 <?= $escape(number_format((float) $overview['actual_cross'], 2)) ?> 元
                <?php endif; ?>
            </span>
        <?php else: ?>
            <span class="costcmp-metric__value is-unknown">未接入</span>
            <span class="costcmp-metric__sub">本项目还没有实际费用记录；未接入不按 0 参与差额。</span>
        <?php endif; ?>
    </div>
    <div class="costcmp-metric">
        <span class="costcmp-metric__label">已测算部分：收入 − 测算</span>
        <?php if ($hasMeasured): ?>
            <span class="costcmp-metric__value<?= $signClass($pricedDiff) ?>"><?= $escape(number_format($pricedDiff, 2)) ?></span>
            <span class="costcmp-metric__sub">
                只比已测算的 <?= (int) $overview['priced_items'] ?> 项（清单 <?= $escape(number_format((float) $overview['priced_income'], 2)) ?>
                − 测算 <?= $escape(number_format((float) $overview['measured'], 2)) ?>），含量差；未测算量部分不参与。
            </span>
        <?php else: ?>
            <span class="costcmp-metric__value is-unknown">—</span>
            <span class="costcmp-metric__sub">还没有材料同时有 BOM 单价和测算量，收入与测算没有可比的两端。</span>
        <?php endif; ?>
    </div>
    <div class="costcmp-metric">
        <span class="costcmp-metric__label">收入 − 实际（阶段性）</span>
        <?php if ($actualDiff === null): ?>
            <span class="costcmp-metric__value is-unknown">未接入</span>
            <span class="costcmp-metric__sub">实际费用归集后才能算经营结果。</span>
        <?php else: ?>
            <span class="costcmp-metric__value<?= $signClass($actualDiff) ?>"><?= $escape(number_format($actualDiff, 2)) ?></span>
            <span class="costcmp-metric__sub">阶段性经营分析，不等同最终利润；实际是累计发生额，范围可能与清单量不一致。</span>
        <?php endif; ?>
    </div>
</section>

<section class="panel" data-cmp-panel>
    <div class="panel-heading">
        <div>
            <h2>一、清单与测算成本</h2>
            <span class="muted">按专业一行两根柱，清单合价与测算成本共用一根金额轴；测算成本＝BOM 单价×测算量，差额只覆盖已测算部分</span>
        </div>
    </div>
    <form method="get" class="toolbar" role="search" aria-label="筛选清单成本对比">
        <input type="hidden" name="page" value="cost-comparison">
        <label>按专业
            <select name="discipline">
                <option value="">全部专业</option>
                <?php foreach ($disciplineRows as $discipline): ?>
                    <option value="<?= $escape($discipline['code']) ?>"<?= $filterDiscipline === $discipline['code'] ? ' selected' : '' ?>>
                        <?= $escape($discipline['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="button button-secondary" type="submit">筛选</button>
        <?php if ($filterDiscipline !== ''): ?>
            <a class="button button-quiet" href="?page=cost-comparison">清除筛选</a>
        <?php endif; ?>
    </form>

    <?php if ($disciplineRows === []): ?>
        <p class="empty-state">当前项目还没有招标清单，先到<a href="?page=tender-list">招标清单</a>导入或录入。</p>
    <?php else: ?>
        <?php
        // 第一节的图：一个专业一行，清单合价与测算成本两根柱；没组价 / 没录测算量的专业画虚线占位，不按 0 计。
        $disciplineChartRows = [];
        foreach ($tableBuckets as $row) {
            $rowItems = (int) $row['items'];
            $rowPriced = (int) $row['priced_items'];
            $rowMeasured = $rowPriced > 0 && (float) $row['measured'] > 0;
            if ($rowMeasured) {
                $measuredCell = (float) $row['measured'];
            } else {
                $measuredCell = $rowItems === 0 ? '无清单项' : ($rowPriced === 0 ? '未组价' : '未测算量');
            }
            $disciplineChartRows[] = [
                'label' => (string) $row['name'],
                'values' => [
                    'income' => (float) $row['income'],
                    'measured' => $measuredCell,
                ],
            ];
        }
        $barsSeries = [
            ['key' => 'income', 'label' => '清单合价（不含税）', 'swatch' => 'is-income', 'bar' => 'cmp-bar-income', 'empty' => '无清单'],
            ['key' => 'measured', 'label' => '测算成本（BOM×测算量）', 'swatch' => 'is-measured', 'bar' => 'cmp-bar-measured', 'empty' => '未测算量'],
        ];
        $barsRows = $disciplineChartRows;
        $barsAria = '各专业清单合价与测算成本横向对比柱状图';
        $barsHint = '虚线是缺值占位（未组价 / 未测算量），不按 0 计 · 点图例可暂时划掉该系列';
        $barsNote = '两根柱都是金额（不含税）：清单合价是全量清单，测算成本只覆盖已组价且录了测算量的那几项，'
            . '所以测算柱短不等于成本低，覆盖率看下方明细表；差额（已测算清单合价 − 测算成本）只比已测算部分，含量差。';
        ?>
        <div class="costcmp-chart" data-cmp-chart>
            <?php require __DIR__ . '/_costcmp-bars.php'; ?>
        </div>

        <details class="costcmp-detail">
            <summary>按专业明细表（项数、覆盖率、未组价 / 未测算量 / 未挂材料）</summary>
        <div class="table-scroll">
            <table class="data-table costcmp-table">
                <thead>
                    <tr>
                        <th>专业</th>
                        <th class="costcmp-num">清单项</th>
                        <th class="costcmp-num">清单合价（不含税）</th>
                        <th class="costcmp-num">已测算项</th>
                        <th class="costcmp-num">已测算合价</th>
                        <th class="costcmp-num">测算成本（BOM×测算量）</th>
                        <th class="costcmp-num">差额（清单−测算）</th>
                        <th class="costcmp-num">未组价</th>
                        <th class="costcmp-num">未测算量</th>
                        <th class="costcmp-num">未挂材料</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tableBuckets as $row): ?>
                        <?php
                        $rowItems = (int) $row['priced_items'];
                        $rowMeasured = $rowItems > 0 && (float) $row['measured'] > 0;
                        $diff = (float) $row['priced_income'] - (float) $row['measured'];
                        ?>
                        <tr>
                            <td><strong><?= $escape($row['name']) ?></strong></td>
                            <td class="costcmp-num"><?= (int) $row['items'] ?></td>
                            <td class="costcmp-num"><?= $money($row['income']) ?></td>
                            <td class="costcmp-num"><?= $rowItems ?></td>
                            <td class="costcmp-num"><?= $moneyOr($row['priced_income'], '—') ?></td>
                            <td class="costcmp-num"><?= $rowMeasured ? $money($row['measured']) : ($rowItems > 0 ? '<span class="muted">未测算量</span>' : '<span class="muted">未组价</span>') ?></td>
                            <td class="costcmp-num"><?= $signedMoney($rowMeasured ? $diff : null) ?></td>
                            <td class="costcmp-num"><?= (int) $row['unpriced_items'] ?></td>
                            <td class="costcmp-num"><?= (int) $row['unestimated_items'] ?></td>
                            <td class="costcmp-num"><?= (int) $row['unlinked_items'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th>合计<?= $filterDiscipline !== '' ? '（当前筛选）' : '' ?></th>
                        <th class="costcmp-num"><?= (int) $overview['items'] ?></th>
                        <th class="costcmp-num"><?= $money($overview['income']) ?></th>
                        <th class="costcmp-num"><?= (int) $overview['priced_items'] ?></th>
                        <th class="costcmp-num"><?= $moneyOr($overview['priced_income'], '—') ?></th>
                        <th class="costcmp-num"><?= $moneyOr($hasMeasured ? $overview['measured'] : null, '未测算量') ?></th>
                        <th class="costcmp-num"><?= $signedMoney($hasMeasured ? $pricedDiff : null) ?></th>
                        <th class="costcmp-num"><?= (int) $overview['unpriced_items'] ?></th>
                        <th class="costcmp-num"><?= (int) $overview['unestimated_items'] ?></th>
                        <th class="costcmp-num"><?= (int) $overview['unlinked_items'] ?></th>
                    </tr>
                </tfoot>
            </table>
        </div>
        </details>

        <details class="costcmp-detail">
            <summary>已测算清单项明细（<?= count($pricedItems) ?> 项）</summary>
            <?php if ($pricedItems === []): ?>
                <p class="empty-state">还没有已测算的清单项：到 BOM 与成本管理里给父材料组价，再到测算表录入测算数量。</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table class="data-table costcmp-table">
                        <thead>
                            <tr>
                                <th>专业</th>
                                <th class="costcmp-num">序号</th>
                                <th>项目编码</th>
                                <th>项目名称</th>
                                <th>单位</th>
                                <th class="costcmp-num">数量</th>
                                <th class="costcmp-num">清单单价</th>
                                <th class="costcmp-num">清单合价</th>
                                <th>父材料</th>
                                <th class="costcmp-num">BOM 单价</th>
                                <th class="costcmp-num">测算量</th>
                                <th class="costcmp-num">材料测算成本</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pricedItems as $item): ?>
                                <tr>
                                    <td class="muted"><?= $escape($item['discipline_name']) ?></td>
                                    <td class="costcmp-num"><?= (int) $item['seq_no'] ?></td>
                                    <td><code><?= $escape($item['item_code']) ?></code></td>
                                    <td><?= $escape($item['item_name']) ?></td>
                                    <td><?= $escape($item['unit']) ?></td>
                                    <td class="costcmp-num"><?= $escape(number_format((float) $item['quantity'], 4)) ?></td>
                                    <td class="costcmp-num"><?= $money($item['unit_price']) ?></td>
                                    <td class="costcmp-num"><?= $money($item['income']) ?></td>
                                    <td class="muted"><?= $escape((string) $item['material_code']) ?> <?= $escape((string) $item['material_name']) ?></td>
                                    <td class="costcmp-num"><?= $money($item['unit_cost']) ?></td>
                                    <td class="costcmp-num"><?= $number($item['estimate_qty'], 2) ?></td>
                                    <td class="costcmp-num"><?= $money($item['material_measured']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="costcmp-note costcmp-note--inset">
                    测算成本挂在材料上（BOM 单价×测算量），同一材料的多条清单项这里重复显示同一个数，不按项分摊。
                </p>
            <?php endif; ?>
        </details>

        <details class="costcmp-detail">
            <summary>已挂材料但未组价 / 未录测算量的清单项（<?= count($blockedItems) ?> 项，最多列 30 条）</summary>
            <?php if ($blockedItems === []): ?>
                <p class="empty-state">没有拦住的清单项：挂了父材料的清单项都有 BOM 单价和测算量。</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table class="data-table costcmp-table">
                        <thead>
                            <tr>
                                <th>专业</th>
                                <th class="costcmp-num">序号</th>
                                <th>项目编码</th>
                                <th>项目名称</th>
                                <th>单位</th>
                                <th class="costcmp-num">数量</th>
                                <th class="costcmp-num">清单合价</th>
                                <th>父材料</th>
                                <th>状态</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($blockedItems, 0, 30) as $item): ?>
                                <tr>
                                    <td class="muted"><?= $escape($item['discipline_name']) ?></td>
                                    <td class="costcmp-num"><?= (int) $item['seq_no'] ?></td>
                                    <td><code><?= $escape($item['item_code']) ?></code></td>
                                    <td><?= $escape($item['item_name']) ?></td>
                                    <td><?= $escape($item['unit']) ?></td>
                                    <td class="costcmp-num"><?= $escape(number_format((float) $item['quantity'], 4)) ?></td>
                                    <td class="costcmp-num"><?= $money($item['income']) ?></td>
                                    <td class="muted"><?= $escape((string) $item['material_code']) ?> <?= $escape((string) $item['material_name']) ?></td>
                                    <td>
                                        <span class="badge <?= $item['status'] === 'unestimated' ? 'badge-warning' : 'badge-muted' ?>">
                                            <?= $item['status'] === 'unestimated' ? '未测算量' : '未组价' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </details>
    <?php endif; ?>
</section>

<section class="panel" data-cmp-panel>
    <div class="panel-heading">
        <div>
            <h2>二、测算成本与实际成本</h2>
            <span class="muted">作为对比单元的是材料，一个材料一行两根柱；测算成本＝BOM 单价×测算量，实际成本＝该材料的费用净额</span>
        </div>
    </div>
    <?php
    $materialTotals = ['target' => 0.0, 'actual' => 0.0, 'has_target' => false, 'has_actual' => false, 'diff' => 0.0];
    foreach ($materials as $row) {
        if ($row['target_cost'] !== null) {
            $materialTotals['target'] += (float) $row['target_cost'];
            $materialTotals['has_target'] = true;
        }
        if ($row['actual_cost'] !== null) {
            $materialTotals['actual'] += (float) $row['actual_cost'];
            $materialTotals['has_actual'] = true;
        }
        if ($row['diff'] !== null) {
            $materialTotals['diff'] += (float) $row['diff'];
        }
    }
    ?>
    <?php if ($materials === []): ?>
        <p class="empty-state">还没有可对比的材料：先给清单项挂父材料并完成组价，或登记实际费用。</p>
    <?php else: ?>
        <?php
        // 第二节的图：一个材料一行，测算成本与实际净额两根柱；实际未接入时全部画虚线占位。
        $materialChartRows = [];
        foreach ($materials as $row) {
            if ($row['target_cost'] !== null) {
                $targetCell = (float) $row['target_cost'];
            } else {
                $targetCell = $row['unit_cost'] === null ? '未组价' : '未测算量';
            }
            $materialChartRows[] = [
                'label' => (string) $row['material_name'],
                'values' => [
                    'measured' => $targetCell,
                    'actual' => $row['actual_cost'] !== null ? (float) $row['actual_cost'] : '未归集',
                ],
            ];
        }
        $barsSeries = [
            ['key' => 'measured', 'label' => '测算成本（BOM×测算量）', 'swatch' => 'is-measured', 'bar' => 'cmp-bar-measured', 'empty' => '未测算量'],
            ['key' => 'actual', 'label' => '实际成本（净额）', 'swatch' => 'is-actual', 'bar' => 'cmp-bar-actual', 'empty' => '未归集'],
        ];
        $barsRows = $materialChartRows;
        $barsAria = '各材料测算成本与实际成本横向对比柱状图';
        $barsHint = '未归集 / 未测算量画虚线占位，不按 0 计 · 点图例可暂时划掉该系列';
        $barsNote = $actualConnected
            ? '两根柱都是金额：测算成本按 BOM 单价×测算量，实际成本取该材料的费用记录净额；量差与 BOM 单价见下方明细表。'
            : '本项目还没有实际费用记录，实际成本全部是「未归集」虚线占位；等实际费用登记后，这里自动变成真实柱子（不按 0 计）。';
        ?>
        <div class="costcmp-chart" data-cmp-chart>
            <?php require __DIR__ . '/_costcmp-bars.php'; ?>
        </div>

        <details class="costcmp-detail">
            <summary>材料明细表（清单量、测算量、量差、BOM 单价、状态）</summary>
        <div class="table-scroll">
            <table class="data-table costcmp-table costcmp-table--materials">
                <thead>
                    <tr>
                        <th>分类</th>
                        <th>材料编码</th>
                        <th>材料</th>
                        <th>单位</th>
                        <th class="costcmp-num">清单量</th>
                        <th class="costcmp-num">测算量</th>
                        <th class="costcmp-num" title="清单量 − 测算量">量差</th>
                        <th class="costcmp-num">BOM 单价</th>
                        <th class="costcmp-num" title="BOM 单价 × 测算量">测算成本</th>
                        <th class="costcmp-num">实际成本</th>
                        <th class="costcmp-num" title="测算成本 − 实际成本">差额</th>
                        <th>状态</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($materials as $row): ?>
                        <?php
                        $qtyDiff = ($row['boq_qty'] !== null && $row['estimate_qty'] !== null)
                            ? (float) $row['boq_qty'] - (float) $row['estimate_qty']
                            : null;
                        $status = match ($row['status']) {
                            'collected' => ['已归集', 'badge-success'],
                            'uncollected' => ['未归集实际', 'badge-muted'],
                            'unestimated' => ['未测算量', 'badge-warning'],
                            default => ['未组价', 'badge-warning'],
                        };
                        ?>
                        <tr>
                            <td class="muted"><?= $escape($row['category_name']) ?></td>
                            <td><code><?= $escape($row['material_code']) ?></code></td>
                            <td><?= $escape($row['material_name']) ?></td>
                            <td><?= $escape($unitLabel($row['unit'])) ?></td>
                            <td class="costcmp-num"><?= $number($row['boq_qty'], 2) ?></td>
                            <td class="costcmp-num"><?= $number($row['estimate_qty'], 2) ?></td>
                            <td class="costcmp-num"><?= $number($qtyDiff, 2) ?></td>
                            <td class="costcmp-num"><?= $money($row['unit_cost']) ?></td>
                            <td class="costcmp-num"><?= $moneyOr($row['target_cost'], $row['unit_cost'] === null ? '未组价' : '未测算量') ?></td>
                            <td class="costcmp-num"><?= $moneyOr($row['actual_cost'], '未归集') ?></td>
                            <td class="costcmp-num"><?= $row['actual_cost'] === null ? '<span class="muted">未归集</span>' : $signedMoney($row['diff'], '未组价') ?></td>
                            <td><span class="badge <?= $status[1] ?>"><?= $escape($status[0]) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="8">合计<?= $filterDiscipline !== '' ? '（当前筛选）' : '' ?></th>
                        <th class="costcmp-num"><?= $materialTotals['has_target'] ? $escape(number_format($materialTotals['target'], 2)) : '<span class="muted">—</span>' ?></th>
                        <th class="costcmp-num"><?= $materialTotals['has_actual'] ? $escape(number_format($materialTotals['actual'], 2)) : '<span class="muted">未接入</span>' ?></th>
                        <th class="costcmp-num"><?= ($materialTotals['has_target'] && $materialTotals['has_actual']) ? $signedMoney($materialTotals['diff']) : '<span class="muted">—</span>' ?></th>
                        <th></th>
                    </tr>
                </tfoot>
            </table>
        </div>
        </details>
    <?php endif; ?>
</section>

<section class="panel" data-cmp-panel>
    <div class="panel-heading">
        <div>
            <h2>三、清单与实际成本对比（横向柱状图）</h2>
            <span class="muted">一个专业一行，清单收入与实际成本共用一根比例尺；顶部刻度是金额轴（万元，不足一万显示元），条尾标金额</span>
        </div>
    </div>
    <div class="costcmp-chart" data-cmp-chart>
        <?php
        $chartMax = 0.0;
        foreach ($chartRows as $row) {
            $chartMax = max($chartMax, (float) $row['income'], (float) ($row['actual'] ?? 0.0));
        }
        ?>
        <div class="costcmp-legend" data-cmp-legend>
            <button type="button" data-series="income" aria-pressed="true"><i class="is-income" aria-hidden="true"></i>清单收入（不含税）</button>
            <button type="button" data-series="actual" aria-pressed="true"><i class="is-actual" aria-hidden="true"></i>实际成本（净额）</button>
            <span class="is-hint"><i class="is-empty" aria-hidden="true"></i>未归集（不按 0 计）· 点图例可暂时划掉该系列</span>
        </div>
        <?php if ($chartRows === [] || $chartMax <= 0): ?>
            <p class="empty-state">没有可画的金额：清单收入与实际成本都为空。</p>
        <?php else: ?>
            <?php
            $fmt = static fn (float $value): string => rtrim(rtrim(sprintf('%.1F', $value), '0'), '.');
            $labelW = 124.0;   // 左侧专业名
            $areaW = 560.0;    // 绘图区宽度，等于 100% 刻度
            $padR = 62.0;      // 右侧留白，放条尾金额
            $topAxis = 24.0;   // 顶部刻度区
            $rowH = 54.0;      // 一行（两根条）的高度
            $barH = 13.0;
            $barGap = 6.0;
            $barTop = ($rowH - ($barH * 2 + $barGap)) / 2;   // 两根条在行内垂直居中
            $chartW = $labelW + $areaW + $padR;
            $chartH = $topAxis + count($chartRows) * $rowH + 10.0;
            $scale = static fn (?float $value): float => $value === null ? 0.0 : max(0.0, min($areaW, $value / $chartMax * $areaW));
            $ticks = [0.0, 0.25, 0.5, 0.75, 1.0];
            // 同专业页：关掉一个系列后由前台按可见系列数重算行高与图高，不留空档。
            $layout = [
                'labelW' => $labelW,
                'topAxis' => $topAxis,
                'rowH' => $rowH,
                'barH' => $barH,
                'gap' => $barGap,
                'barTop' => $barTop,
                'minRowH' => 26,
                'rows' => count($chartRows),
                'labelDy' => 4,
                'valueDy' => 3.7,
                'bottomPad' => 10,
                'gridTop' => 8,
                'gridBottom' => 6,
                'areaW' => $areaW,
                'max' => $chartMax,
                'valueGap' => 8,
                'insideAt' => $areaW - 80,
                'insideGap' => 8,
                'tickMode' => 'yuan',
            ];
            ?>
            <div class="costcmp-chart-scroll">
                <svg viewBox="0 0 <?= $fmt($chartW) ?> <?= $fmt($chartH) ?>"
                     role="img" aria-label="各专业清单收入与实际成本横向对比柱状图"
                     data-cmp-layout="<?= $escape(json_encode($layout, JSON_UNESCAPED_UNICODE)) ?>">
                    <?php foreach ($ticks as $tick): ?>
                        <?php
                        $tickX = $labelW + $areaW * $tick;
                        $anchor = $tick <= 0.0 ? 'start' : ($tick >= 1.0 ? 'end' : 'middle');
                        ?>
                        <line class="cmp-grid<?= $tick <= 0.0 ? ' cmp-grid--base' : '' ?>" x1="<?= $fmt($tickX) ?>" y1="<?= $fmt($topAxis - 8) ?>"
                              x2="<?= $fmt($tickX) ?>" y2="<?= $fmt($chartH - 6) ?>" />
                        <text class="cmp-axis" x="<?= $fmt($tickX) ?>" y="<?= $fmt($topAxis - 12) ?>" text-anchor="<?= $anchor ?>"
                              data-tick="<?= $escape((string) round($tick, 4)) ?>"><?= $escape($axisMoney($chartMax * $tick)) ?></text>
                    <?php endforeach; ?>

                    <?php foreach ($chartRows as $index => $row): ?>
                        <?php
                        $rowTop = $topAxis + $index * $rowH;
                        $incomeW = $scale((float) $row['income']);
                        ?>
                        <g class="cmp-row" transform="translate(0 <?= $fmt($rowTop) ?>)">
                            <text class="cmp-label" x="<?= $fmt($labelW - 10) ?>" y="<?= $fmt($rowH / 2 + 4) ?>"
                                  text-anchor="end"><?= $escape($row['label']) ?></text>

                            <?php if ($incomeW > 0.0): ?>
                                <g data-series="income" transform="translate(0 <?= $fmt($barTop) ?>)"
                                   data-v="<?= $escape((string) round((float) $row['income'], 2)) ?>">
                                    <rect class="cmp-bar-income" x="<?= $fmt($labelW) ?>" y="0"
                                          width="<?= $fmt($incomeW) ?>" height="<?= $fmt($barH) ?>" rx="3" />
                                    <?php $incomeIn = $incomeW > $areaW - 80; ?>
                                    <text class="cmp-value<?= $incomeIn ? ' cmp-value--in' : '' ?>"
                                          x="<?= $fmt($incomeIn ? $labelW + $incomeW - 8 : $labelW + $incomeW + 8) ?>"
                                          y="<?= $fmt($barH / 2 + 3.7) ?>"
                                          text-anchor="<?= $incomeIn ? 'end' : 'start' ?>"><?= $escape($axisMoney((float) $row['income'])) ?></text>
                                </g>
                            <?php endif; ?>

                            <?php $actualY = $barTop + $barH + $barGap; ?>
                            <?php if ($row['actual'] === null): ?>
                                <g data-series="actual" transform="translate(0 <?= $fmt($actualY) ?>)">
                                    <rect class="cmp-empty" x="<?= $fmt($labelW) ?>" y="0"
                                          width="96" height="<?= $fmt($barH) ?>" rx="3" />
                                    <text class="cmp-empty-text" x="<?= $fmt($labelW + 8) ?>" y="<?= $fmt($barH / 2 + 3.6) ?>">未归集</text>
                                </g>
                            <?php else: ?>
                                <?php $actualW = $scale((float) $row['actual']); ?>
                                <g data-series="actual" transform="translate(0 <?= $fmt($actualY) ?>)"
                                   data-v="<?= $escape((string) round((float) $row['actual'], 2)) ?>">
                                    <rect class="cmp-bar-actual" x="<?= $fmt($labelW) ?>" y="0"
                                          width="<?= $fmt(max(0.0, $actualW)) ?>" height="<?= $fmt($barH) ?>" rx="3" />
                                    <?php $actualIn = $actualW > $areaW - 80; ?>
                                    <text class="cmp-value<?= $actualIn ? ' cmp-value--in' : '' ?>"
                                          x="<?= $fmt($actualIn ? $labelW + $actualW - 8 : $labelW + $actualW + 8) ?>"
                                          y="<?= $fmt($barH / 2 + 3.7) ?>"
                                          text-anchor="<?= $actualIn ? 'end' : 'start' ?>"><?= $escape($axisMoney((float) $row['actual'])) ?></text>
                                </g>
                            <?php endif; ?>
                        </g>
                    <?php endforeach; ?>
                </svg>
            </div>
        <?php endif; ?>
        <p class="costcmp-note">
            <?php if (!$actualConnected): ?>
                本项目还没有实际费用记录，实际成本一列全部是「未归集」；等实际费用登记后，这里自动变成真实柱子。
            <?php else: ?>
                未归集的专业画虚线占位，不按 0 计；「跨专业 / 未挂清单」是同一批材料被多个专业引用或没有清单引用时的实际成本，不摊到专业。
            <?php endif; ?>
            清单收入不含税，实际成本取费用记录净额（含冲销/调整）；差额为正表示收入高于已归集实际（绿），为负表示实际已超出清单价（红），只看已归集部分的阶段性参考。
        </p>
    </div>
</section>

<section class="panel" id="three-price">
    <?php
    $tpGroups = $threePrice['groups'] ?? [];
    $tpActualConnected = (bool) ($threePrice['actual_connected'] ?? false);
    $tpLinkedItems = (int) ($threePrice['linked_items'] ?? 0);
    $tpUnlinkedItems = (int) ($threePrice['unlinked_items'] ?? 0);
    $tpMaterialCount = 0;
    $tpItemCount = [];
    foreach ($tpGroups as $group) {
        $tpMaterialCount += count($group['materials']);
        $tpItemCount[$group['code']] = 0;
    }
    foreach (($threePrice['rows'] ?? []) as $tpRow) {
        $tpItemCount[$tpRow['group_code']] = ($tpItemCount[$tpRow['group_code']] ?? 0) + (int) $tpRow['boq_items'];
    }
    ?>
    <div class="panel-heading">
        <div>
            <h2>四、三价对比（按材料）</h2>
            <span class="muted">
                每个专业一张独立的对比页：同一材料并列清单单价 / 测算单价 / 实际单价，图下接该专业的连续明细表
            </span>
        </div>
    </div>

    <?php if ($tpGroups === []): ?>
        <p class="empty-state">当前项目还没有挂材料的清单项，无法按材料拆三价；先到<a href="?page=tender-list">招标清单</a>挂材料。</p>
    <?php else: ?>
        <p class="costcmp-note costcmp-note--inset">
            <?= count($tpGroups) ?> 个专业 · <?= $tpMaterialCount ?> 个材料 · 已挂材料的清单项 <?= $tpLinkedItems ?> 项<?php if ($tpUnlinkedItems > 0): ?>，另有 <?= $tpUnlinkedItems ?> 项清单未挂材料，不参与按材料对比<?php endif; ?>。
            本节与上方专业筛选无关，全部专业都列出来，点进去是独立页面。
        </p>
        <nav class="costcmp-dir" aria-label="按专业进入三价对比页">
            <?php foreach ($tpGroups as $group): ?>
                <?php
                $groupMaterials = count($group['materials']);
                $groupItems = (int) ($tpItemCount[$group['code']] ?? 0);
                $groupBoqAmount = 0.0;
                $groupMeasuredAmount = 0.0;
                $groupMeasuredCount = 0;
                foreach ($group['materials'] as $groupMaterial) {
                    $groupBoqAmount += (float) ($groupMaterial['boq_amount'] ?? 0.0);
                    if ($groupMaterial['measured_amount'] !== null) {
                        $groupMeasuredAmount += (float) $groupMaterial['measured_amount'];
                        $groupMeasuredCount++;
                    }
                }
                ?>
                <a class="costcmp-dir__item<?= $groupMaterials === 0 ? ' is-empty' : '' ?>"
                   href="?page=cost-comparison-discipline&amp;discipline=<?= $escape(rawurlencode($group['code'])) ?>">
                    <span class="costcmp-dir__name"><?= $escape($group['name']) ?></span>
                    <span class="costcmp-dir__meta">
                        <?php if ($groupMaterials === 0): ?>
                            0 个材料 · 该专业清单项还没挂材料
                        <?php else: ?>
                            <?= $groupMaterials ?> 个材料 · <?= $groupItems ?> 项清单<br>
                            清单合价 <?= $escape(number_format($groupBoqAmount, 2)) ?><br>
                            <?= $groupMeasuredCount === 0
                                ? '测算成本 未测算'
                                : '测算成本 ' . $escape(number_format($groupMeasuredAmount, 2)) . '（' . $groupMeasuredCount . ' 个材料）' ?>
                        <?php endif; ?>
                    </span>
                    <span class="costcmp-dir__go">查看三价对比 →</span>
                </a>
            <?php endforeach; ?>
        </nav>
        <p class="costcmp-note">
            专业页里柱状图在上、该专业的连续明细表在下；三根柱都是金额，测算成本＝BOM单价×测算量，没录测算量的材料在图上标「未测算量」。
        </p>
    <?php endif; ?>
</section>

<section class="panel">
            <span class="muted">与 25 号《BOM 与成本_规则总纲》三向对比规则一致</span>
        </div>
    </div>
    <p class="costcmp-note costcmp-note--inset">
        · <b>清单收入</b>＝Σ 清单数量 × 甲方综合单价（不含税）；税金不进清单口径。<br>
        · <b>测算成本</b>＝BOM 单价（组价成本单价，Σ 结果行数量×不含税单价）× <b>测算量</b>，不含管理费、利润、税；
        全报表统一这一套基数——没有 BOM 单价按「未组价」、有单价没录测算量按「未测算量」，都不按 0 计。<br>
        · <b>实际成本</b>＝实际费用记录的项目净额（原记录＋冲销＋调整），按材料归集；
        只取费用记录这一层，不含采购收货、劳务工日与财务实付，三层不可相加（见 FEATURES 1.6）。<br>
        · 差额只在两端都有值时给出；<b>不显示利润率</b>，金额差也不等同于最终利润，标注为阶段性经营分析。<br>
        · 差额<b>含量差</b>（清单量与测算量不同）；跨专业 / 未挂清单材料单列一行，不摊到专业。<br>
        · 差额着色：<span class="is-pos">正数（有节余 / 利润）绿字</span>，<span class="is-neg">负数（超出清单价 / 超支）红字</span>，0 与缺值不着色；导出的 Excel 同一套绿/红字。<br>
        · 金额按记录原币直接汇总，本币为人民币；外币记录未做汇率换算。<br>
        · 导出口径与页面一致：三张工作表分别对应上述三个区块。
    </p>
</section>
<?php
$content = ob_get_clean();
$pageStyles = [['module' => 'material.management', 'file' => 'cost-comparison.css', 'version' => $moduleAssetVersions['cost-comparison.css'] ?? '0']];
$pageScripts = [['module' => 'material.management', 'file' => 'cost-comparison.js', 'version' => $moduleAssetVersions['cost-comparison.js'] ?? '0']];
require dirname(__DIR__, 3) . '/views/layout.php';
