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

$money = static function ($value) use ($escape): string {
    return $value === null
        ? '<span class="muted">—</span>'
        : $escape(number_format((float) $value, 2));
};
$moneyOr = static function ($value, string $empty) use ($escape): string {
    return $value === null
        ? '<span class="muted">' . $escape($empty) . '</span>'
        : $escape(number_format((float) $value, 2));
};
$number = static function ($value, int $decimals = 2) use ($escape): string {
    return $value === null
        ? '<span class="muted">—</span>'
        : $escape(number_format((float) $value, $decimals));
};
$percent = static function (float $part, float $whole): string {
    return $whole > 0 ? number_format($part / $whole * 100, 1) . '%' : '—';
};
// 差额着色（2026-12-23）：正数＝有节余/利润，绿；负数＝超出清单价/超支，红；零与否不给色。
$signClass = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }
    $diff = (float) $value;

    return $diff > 0.0049 ? ' is-pos' : ($diff < -0.0049 ? ' is-neg' : '');
};
$signedMoney = static function ($value, string $empty = '—') use ($moneyOr, $signClass): string {
    if ($value === null) {
        return $moneyOr(null, $empty);
    }
    $class = trim($signClass($value));
    $text = $moneyOr($value, $empty);

    return $class === '' ? $text : '<span class="' . $class . '">' . $text . '</span>';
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

$pricedDiff = $overview['priced_income'] - $overview['measured'];
$hasMeasured = (int) $overview['priced_items'] > 0;
$actualDiff = $overview['actual'] === null ? null : $overview['income'] - $overview['actual'];
$coverage = $overview['items'] > 0 ? $overview['priced_items'] / $overview['items'] * 100 : 0.0;

$pricedItems = [];
$unpricedItems = [];
foreach ($report['items'] as $item) {
    if ($item['status'] === 'priced') {
        $pricedItems[] = $item;
    } elseif ($item['status'] === 'unpriced') {
        $unpricedItems[] = $item;
    }
}
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">项目清单 · 成本对比</p>
        <h1>清单成本对比</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?>。
            同一张表并列三层事实：<b>清单</b>（甲方综合单价×招标量）、<b>测算</b>（BOM 组价成本单价×招标量）、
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
        <span class="costcmp-metric__label">测算成本（组价，不含税）</span>
        <?php if ($hasMeasured): ?>
            <span class="costcmp-metric__value"><?= $escape(number_format((float) $overview['measured'], 2)) ?></span>
        <?php else: ?>
            <span class="costcmp-metric__value is-unknown">未组价</span>
        <?php endif; ?>
        <span class="costcmp-metric__sub">
            已组价 <?= (int) $overview['priced_items'] ?> / <?= (int) $overview['items'] ?> 项（<?= $percent((float) $overview['priced_items'], (float) $overview['items']) ?>）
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
        <span class="costcmp-metric__label">已组价部分：收入 − 测算</span>
        <?php if ($hasMeasured): ?>
            <span class="costcmp-metric__value<?= $signClass($pricedDiff) ?>"><?= $escape(number_format($pricedDiff, 2)) ?></span>
            <span class="costcmp-metric__sub">
                只比已组价的 <?= (int) $overview['priced_items'] ?> 项（清单 <?= $escape(number_format((float) $overview['priced_income'], 2)) ?>
                − 测算 <?= $escape(number_format((float) $overview['measured'], 2)) ?>）；未组价部分不参与。
            </span>
        <?php else: ?>
            <span class="costcmp-metric__value is-unknown">—</span>
            <span class="costcmp-metric__sub">还没有已组价的清单项，收入与测算没有可比的两端。</span>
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

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2>一、清单与测算成本</h2>
            <span class="muted">按专业汇总；差额＝已组价清单合价 − 测算成本，只覆盖已组价部分</span>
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
        <div class="table-scroll">
            <table class="data-table costcmp-table">
                <thead>
                    <tr>
                        <th>专业</th>
                        <th class="costcmp-num">清单项</th>
                        <th class="costcmp-num">清单合价（不含税）</th>
                        <th class="costcmp-num">已组价项</th>
                        <th class="costcmp-num">已组价合价</th>
                        <th class="costcmp-num">测算成本</th>
                        <th class="costcmp-num">差额（清单−测算）</th>
                        <th class="costcmp-num">未组价</th>
                        <th class="costcmp-num">未挂材料</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($disciplineRows as $row): ?>
                        <?php
                        $rowPriced = (int) $row['priced_items'] > 0;
                        $diff = (float) $row['priced_income'] - (float) $row['measured'];
                        ?>
                        <tr>
                            <td><strong><?= $escape($row['name']) ?></strong></td>
                            <td class="costcmp-num"><?= (int) $row['items'] ?></td>
                            <td class="costcmp-num"><?= $money($row['income']) ?></td>
                            <td class="costcmp-num"><?= (int) $row['priced_items'] ?></td>
                            <td class="costcmp-num"><?= $moneyOr($row['priced_income'], '—') ?></td>
                            <td class="costcmp-num"><?= $moneyOr($rowPriced ? $row['measured'] : null, '未组价') ?></td>
                            <td class="costcmp-num"><?= $signedMoney($rowPriced ? $diff : null) ?></td>
                            <td class="costcmp-num"><?= (int) $row['unpriced_items'] ?></td>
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
                        <th class="costcmp-num"><?= $moneyOr($hasMeasured ? $overview['measured'] : null, '未组价') ?></th>
                        <th class="costcmp-num"><?= $signedMoney($hasMeasured ? $pricedDiff : null) ?></th>
                        <th class="costcmp-num"><?= (int) $overview['unpriced_items'] ?></th>
                        <th class="costcmp-num"><?= (int) $overview['unlinked_items'] ?></th>
                    </tr>
                </tfoot>
            </table>
        </div>

        <details class="costcmp-detail">
            <summary>已组价清单项明细（<?= count($pricedItems) ?> 项）</summary>
            <?php if ($pricedItems === []): ?>
                <p class="empty-state">还没有已组价的清单项：到 BOM 与成本管理里给父材料做组价。</p>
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
                                <th class="costcmp-num">组价单价</th>
                                <th class="costcmp-num">测算成本</th>
                                <th class="costcmp-num">差额</th>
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
                                    <td class="costcmp-num"><?= $money($item['unit_cost']) ?></td>
                                    <td class="costcmp-num"><?= $money($item['measured']) ?></td>
                                    <td class="costcmp-num"><?= $signedMoney($item['diff']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </details>

        <details class="costcmp-detail">
            <summary>已挂材料但未组价的清单项（<?= count($unpricedItems) ?> 项，最多列 30 条）</summary>
            <?php if ($unpricedItems === []): ?>
                <p class="empty-state">没有未组价项：挂了父材料的清单项都已组价。</p>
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
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($unpricedItems, 0, 30) as $item): ?>
                                <tr>
                                    <td class="muted"><?= $escape($item['discipline_name']) ?></td>
                                    <td class="costcmp-num"><?= (int) $item['seq_no'] ?></td>
                                    <td><code><?= $escape($item['item_code']) ?></code></td>
                                    <td><?= $escape($item['item_name']) ?></td>
                                    <td><?= $escape($item['unit']) ?></td>
                                    <td class="costcmp-num"><?= $escape(number_format((float) $item['quantity'], 4)) ?></td>
                                    <td class="costcmp-num"><?= $money($item['income']) ?></td>
                                    <td class="muted"><?= $escape((string) $item['material_code']) ?> <?= $escape((string) $item['material_name']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </details>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2>二、测算成本与实际成本</h2>
            <span class="muted">对比单元是材料；测算成本＝组价单价×清单量，实际成本＝该材料的费用净额</span>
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
        <div class="table-scroll">
            <table class="data-table costcmp-table">
                <thead>
                    <tr>
                        <th>分类</th>
                        <th>材料编码</th>
                        <th>材料</th>
                        <th>单位</th>
                        <th class="costcmp-num">清单量</th>
                        <th class="costcmp-num">测算量</th>
                        <th class="costcmp-num">量差（清单−测算）</th>
                        <th class="costcmp-num">组价单价</th>
                        <th class="costcmp-num">测算成本</th>
                        <th class="costcmp-num">实际成本</th>
                        <th class="costcmp-num">差额（测算−实际）</th>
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
                            default => ['未组价', 'badge-warning'],
                        };
                        ?>
                        <tr>
                            <td class="muted"><?= $escape($row['category_name']) ?></td>
                            <td><code><?= $escape($row['material_code']) ?></code></td>
                            <td><?= $escape($row['material_name']) ?></td>
                            <td><?= $escape($row['unit']) ?></td>
                            <td class="costcmp-num"><?= $number($row['boq_qty'], 2) ?></td>
                            <td class="costcmp-num"><?= $number($row['estimate_qty'], 2) ?></td>
                            <td class="costcmp-num"><?= $number($qtyDiff, 2) ?></td>
                            <td class="costcmp-num"><?= $money($row['unit_cost']) ?></td>
                            <td class="costcmp-num"><?= $money($row['target_cost']) ?></td>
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
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2>三、清单与实际成本对比（柱状图）</h2>
            <span class="muted">按专业并列：清单收入 vs 实际成本；单位万元（不足一万显示元）</span>
        </div>
    </div>
    <div class="costcmp-chart">
        <?php
        $chartMax = 0.0;
        foreach ($chartRows as $row) {
            $chartMax = max($chartMax, (float) $row['income'], (float) ($row['actual'] ?? 0.0));
        }
        ?>
        <div class="costcmp-legend">
            <span><i class="is-income" aria-hidden="true"></i>清单收入（不含税）</span>
            <span><i class="is-actual" aria-hidden="true"></i>实际成本（净额）</span>
        </div>
        <?php if ($chartRows === [] || $chartMax <= 0): ?>
            <p class="empty-state">没有可画的金额：清单收入与实际成本都为空。</p>
        <?php else: ?>
            <?php
            $labelW = 104.0;
            $areaW = 430.0;
            $valueW = 108.0;
            $rowH = 42.0;
            $barH = 11.0;
            $gap = 4.0;
            $chartW = $labelW + $areaW + $valueW;
            $chartH = count($chartRows) * $rowH + 8.0;
            $scale = static fn (?float $value): float => $value === null ? 0.0 : max(0.0, min($areaW, $value / $chartMax * $areaW));
            ?>
            <svg viewBox="0 0 <?= rtrim(rtrim(sprintf('%.1F', $chartW), '0'), '.') ?> <?= rtrim(rtrim(sprintf('%.1F', $chartH), '0'), '.') ?>"
                 role="img" aria-label="各专业清单收入与实际成本对比柱状图">
                <?php foreach ($chartRows as $index => $row): ?>
                    <?php
                    $y = 4.0 + $index * $rowH;
                    $incomeW = $scale((float) $row['income']);
                    $actualW = $scale($row['actual'] === null ? null : (float) $row['actual']);
                    ?>
                    <text class="cmp-label" x="0" y="<?= sprintf('%.1F', $y + 20) ?>"><?= $escape($row['label']) ?></text>

                    <?php if ($incomeW > 0.0): ?>
                        <rect class="cmp-bar-income" x="<?= sprintf('%.1F', $labelW) ?>" y="<?= sprintf('%.1F', $y + 6) ?>"
                              width="<?= sprintf('%.1F', $incomeW) ?>" height="<?= sprintf('%.1F', $barH) ?>" rx="3" />
                    <?php endif; ?>
                    <text class="cmp-axis" x="<?= sprintf('%.1F', $chartW - 4) ?>" y="<?= sprintf('%.1F', $y + 15) ?>" text-anchor="end"><?= $escape($axisMoney((float) $row['income'])) ?></text>

                    <?php if ($row['actual'] === null): ?>
                        <rect class="cmp-empty" x="<?= sprintf('%.1F', $labelW) ?>" y="<?= sprintf('%.1F', $y + 6 + $barH + $gap) ?>"
                              width="120" height="<?= sprintf('%.1F', $barH) ?>" rx="3" />
                        <text class="cmp-empty-text" x="<?= sprintf('%.1F', $labelW + 7) ?>" y="<?= sprintf('%.1F', $y + 6 + $barH + $gap + 8.6) ?>">未归集</text>
                    <?php else: ?>
                        <rect class="cmp-bar-actual" x="<?= sprintf('%.1F', $labelW) ?>" y="<?= sprintf('%.1F', $y + 6 + $barH + $gap) ?>"
                              width="<?= sprintf('%.1F', max(0.0, $actualW)) ?>" height="<?= sprintf('%.1F', $barH) ?>" rx="3" />
                    <?php endif; ?>
                    <text class="cmp-axis" x="<?= sprintf('%.1F', $chartW - 4) ?>" y="<?= sprintf('%.1F', $y + 6 + $barH + $gap + 9) ?>" text-anchor="end"><?= $escape($axisMoney($row['actual'] === null ? null : (float) $row['actual'])) ?></text>
                <?php endforeach; ?>
            </svg>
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

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2>口径说明</h2>
            <span class="muted">与 25 号《BOM 与成本_规则总纲》三向对比规则一致</span>
        </div>
    </div>
    <p class="costcmp-note costcmp-note--inset">
        · <b>清单收入</b>＝Σ 清单数量 × 甲方综合单价（不含税）；税金不进清单口径。<br>
        · <b>测算成本</b>＝Σ 清单数量 × 组价成本单价（Σ 结果行数量×不含税单价），不含管理费、利润、税；
        组价没有计价行时按「未组价」处理，不按 0 计。<br>
        · <b>实际成本</b>＝实际费用记录的项目净额（原记录＋冲销＋调整），按材料归集；
        只取费用记录这一层，不含采购收货、劳务工日与财务实付，三层不可相加（见 FEATURES 1.6）。<br>
        · 差额只在两端都有值时给出；<b>不显示利润率</b>，金额差也不等同于最终利润，标注为阶段性经营分析。<br>
        · 差额着色：<span class="is-pos">正数（有节余 / 利润）绿字</span>，<span class="is-neg">负数（超出清单价 / 超支）红字</span>，0 与缺值不着色；导出的 Excel 同一套绿/红字。<br>
        · 金额按记录原币直接汇总，本币为人民币；外币记录未做汇率换算。<br>
        · 导出口径与页面一致：三张工作表分别对应上述三个区块。
    </p>
</section>
<?php
$content = ob_get_clean();
$pageStyles = [['module' => 'material.management', 'file' => 'cost-comparison.css', 'version' => $moduleAssetVersions['cost-comparison.css'] ?? '0']];
require dirname(__DIR__, 3) . '/views/layout.php';
