<?php
ob_start();
require __DIR__ . '/_nav.php';

/**
 * 单专业三价对比（按材料、按金额）：从「清单成本对比」第四节的导航进入，一个专业一页。
 *
 * 口径由 CostComparisonService::threePriceDiscipline() 统一给出，页面不另算：
 * - 清单合价＝清单量×甲方综合单价（不含税），同一材料多条清单项按量加总；
 * - 测算成本＝BOM 单价（组价成本单价）× 测算数量，不是清单量；没录测算量的材料写「未测算量」；
 * - 实际净额＝实际费用记录净额；实际单价＝净额÷清单量（记录只存金额，属推算值）。
 * - 缺值写文字占位，不画 0 柱；差额只在一端都有值时给，正绿负红。
 */

$group = $threePrice['group'] ?? null;
$groups = $threePrice['groups'] ?? [];
$rows = $threePrice['rows'] ?? [];
$actualConnected = (bool) ($threePrice['actual_connected'] ?? false);

require __DIR__ . '/_costcmp-format.php';

$currentCode = (string) ($group['code'] ?? '');
$groupName = (string) ($group['name'] ?? '专业');
$materialCount = count($rows);
$itemCount = 0;
$pricedCount = 0;
$measuredCount = 0;
$collectedCount = 0;
$boqTotal = 0.0;
$measuredBoqTotal = 0.0;
$measuredTotal = 0.0;
$actualTotal = 0.0;
$maxAmount = 0.0;
foreach ($rows as $row) {
    $itemCount += (int) $row['boq_items'];
    if ($row['measured_unit_cost'] !== null) {
        $pricedCount++;
    }
    if ($row['measured_amount'] !== null) {
        $measuredCount++;
        $measuredTotal += (float) $row['measured_amount'];
        $measuredBoqTotal += (float) $row['boq_amount'];
    }
    if ($row['status'] === 'collected') {
        $collectedCount++;
    }
    $boqTotal += (float) $row['boq_amount'];
    if ($row['actual_amount'] !== null) {
        $actualTotal += (float) $row['actual_amount'];
    }
    foreach (['boq_amount', 'measured_amount', 'actual_amount'] as $key) {
        if ($row[$key] !== null) {
            $maxAmount = max($maxAmount, (float) $row[$key]);
        }
    }
}
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">项目清单 · 三价对比 · 按材料</p>
        <h1><?= $escape($groupName) ?> · 三价对比</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?>。
            每个材料并列三笔金额：清单合价 / 测算成本 / 实际净额。回到
            <a href="?page=cost-comparison">清单成本对比</a>。
        </p>
    </div>
    <form method="post" action="" class="inline-form toolbar-export">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.cost_comparison.discipline.export">
        <input type="hidden" name="discipline" value="<?= $escape($currentCode) ?>">
        <button class="button button-secondary" type="submit">导出 Excel</button>
    </form>
</section>

<section class="panel" data-cmp-panel>
    <nav class="costcmp-tabs" aria-label="切换专业">
        <?php foreach ($groups as $tab): ?>
            <a class="costcmp-tab<?= $tab['code'] === $currentCode ? ' is-active' : '' ?>"
               href="?page=cost-comparison-discipline&amp;discipline=<?= $escape(rawurlencode($tab['code'])) ?>">
                <?= $escape($tab['name']) ?><i class="costcmp-tab__count"><?= count($tab['materials']) ?></i>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="costcmp-metrics costcmp-metrics--compact">
        <div class="costcmp-metric">
            <span class="costcmp-metric__label">清单合价</span>
            <span class="costcmp-metric__value"><?= $escape(number_format($boqTotal, 2)) ?></span>
            <span class="costcmp-metric__sub"><?= $materialCount ?> 个材料 · <?= $itemCount ?> 项清单（不含税）</span>
        </div>
        <div class="costcmp-metric">
            <span class="costcmp-metric__label">测算成本（BOM×测算量）</span>
            <span class="costcmp-metric__value<?= $measuredCount === 0 ? ' is-unknown' : '' ?>"><?= $measuredCount === 0 ? '未测算' : $escape(number_format($measuredTotal, 2)) ?></span>
            <span class="costcmp-metric__sub"><?= $measuredCount ?>/<?= $materialCount ?> 个材料有测算量，已组价 <?= $pricedCount ?> 个</span>
        </div>
        <div class="costcmp-metric">
            <span class="costcmp-metric__label">实际净额</span>
            <?php if ($actualConnected): ?>
                <span class="costcmp-metric__value"><?= $escape(number_format($actualTotal, 2)) ?></span>
                <span class="costcmp-metric__sub"><?= $collectedCount ?>/<?= $materialCount ?> 个材料已归集</span>
            <?php else: ?>
                <span class="costcmp-metric__value is-unknown">未接入</span>
                <span class="costcmp-metric__sub">本项目还没有实际费用记录</span>
            <?php endif; ?>
        </div>
        <div class="costcmp-metric">
            <span class="costcmp-metric__label">清单 − 测算</span>
            <?php if ($measuredCount === 0): ?>
                <span class="costcmp-metric__value is-unknown">未测算</span>
                <span class="costcmp-metric__sub">没有测算成本可比</span>
            <?php else: ?>
                <span class="costcmp-metric__value<?= $signClass($measuredBoqTotal - $measuredTotal) ?>"><?= $escape(number_format($measuredBoqTotal - $measuredTotal, 2)) ?></span>
                <span class="costcmp-metric__sub">只比已测算的 <?= $measuredCount ?> 个材料：清单 <?= $escape(number_format($measuredBoqTotal, 2)) ?> − 测算</span>
            <?php endif; ?>
        </div>
    </div>

    <div class="costcmp-legend" data-cmp-legend>
        <button type="button" data-series="boq" aria-pressed="true"><i class="is-boq" aria-hidden="true"></i>清单合价（清单量×综合单价）</button>
        <button type="button" data-series="measured" aria-pressed="true"><i class="is-measured" aria-hidden="true"></i>测算成本（BOM单价×测算量）</button>
        <button type="button" data-series="actual" aria-pressed="true"><i class="is-actual" aria-hidden="true"></i>实际净额</button>
        <span class="is-hint">点图例可暂时划掉该系列，再点恢复</span>
    </div>

    <?php if ($rows === []): ?>
        <p class="empty-state">
            该专业的清单项都还没挂材料，单价拆不到材料上；先到<a href="?page=tender-list">招标清单</a>把清单项挂到材料，这一页会自动出柱。
        </p>
    <?php else: ?>
        <?php
        // 一行一个材料：左侧单行材料名，右侧三根金额条（清单合价 / 测算成本 / 实际净额）共用一根比例尺；
        // 顶部画金额刻度 + 网格线，条尾标金额，行高压到 30，41 个材料也只是一屏半。
        // 标签列按本页最长材料名实测宽度收缩（10.5px 粗体：中文按 1 字宽、西文按 0.56 字宽估），
        // 省下来的宽度全部补给柱区；总宽仍是 970，窄窗口的兜底横向滚动不变。
        $labelFont = 10.5;
        $measureText = static function (string $text) use ($labelFont): float {
            $width = 0.0;
            $length = mb_strlen($text, 'UTF-8');
            for ($i = 0; $i < $length; $i++) {
                $char = mb_substr($text, $i, 1, 'UTF-8');
                $width += strlen($char) > 1 ? $labelFont : $labelFont * 0.56;
            }

            return $width;
        };
        $longestLabelW = 0.0;
        foreach ($rows as $row) {
            $longestLabelW = max($longestLabelW, $measureText((string) $row['material_name']));
        }
        $labelW = min(210.0, max(84.0, ceil($longestLabelW) + 14.0));
        $padR = 98.0;   // 右侧只留条尾金额
        $areaW = 970.0 - $labelW - $padR;
        // 只有超过标签列宽度才截断，截断点按实测宽度定（右侧留 14 贴基线）。
        $trimLabel = static function (string $name) use ($measureText, $labelW): string {
            $limit = $labelW - 14.0;
            if ($measureText($name) <= $limit) {
                return $name;
            }
            $out = '';
            foreach (mb_str_split($name, 1, 'UTF-8') as $char) {
                if ($measureText($out . $char . '…') > $limit) {
                    break;
                }
                $out .= $char;
            }

            return $out . '…';
        };
        $topAxis = 22.0;
        $barH = 8.0;
        $gapY = 6.0;
        $barTop = 3.5;
        // 行高按「整页真正有数的系列数」算：某个系列全页都没值（比如未接入的实际成本）就不给槽位，
        // 否则每行下半截永远是空白，行高与柱距看着不配。前台关图例时用同一套公式重算。
        $seriesDefs = [
            'boq' => ['key' => 'boq_amount', 'class' => 'cmp-bar-boq'],
            'measured' => ['key' => 'measured_amount', 'class' => 'cmp-bar-measured'],
            'actual' => ['key' => 'actual_amount', 'class' => 'cmp-bar-actual'],
        ];
        $presentSeries = [];
        foreach ($seriesDefs as $seriesKey => $seriesDef) {
            foreach ($rows as $seriesRow) {
                if ($seriesRow[$seriesDef['key']] !== null) {
                    $presentSeries[] = $seriesKey;
                    break;
                }
            }
        }
        $slotCount = max(1, count($presentSeries));
        // 行高下限：材料名 10.5px，行与行之间要留出能分辨的空档，别让相邻两个材料贴在一起。
        $minRowH = 30.0;
        $rowH = max($minRowH, $barTop * 2 + $slotCount * $barH + ($slotCount - 1) * $gapY);
        $chartW = $labelW + $areaW + $padR;
        $chartH = $topAxis + $materialCount * $rowH + 10.0;
        $fmt = static fn (float $value): string => rtrim(rtrim(sprintf('%.1F', $value), '0'), '.');
        $barWidth = static function ($value) use ($maxAmount, $areaW): float {
            if ($value === null || $maxAmount <= 0.0) {
                return 0.0;
            }

            return max(2.0, min($areaW, (float) $value / $maxAmount * $areaW));
        };
        // 条尾金额：一万以上折万元，避免 90,699.71 这种长数字把图撑宽。
        $compactAmount = static function (?float $value): string {
            if ($value === null) {
                return '—';
            }
            if (abs($value) >= 10000) {
                return number_format($value / 10000, 2) . ' 万';
            }

            return number_format($value, 0);
        };
        $ticks = [0.0, 0.25, 0.5, 0.75, 1.0];
        // 布局参数交给前台：图例关掉某系列后由 cost-comparison.js 按「还剩几个可见系列」重算行高与图高，
        // 只隐藏不重排会在每一行留下整块空白。
        $layout = [
            'labelW' => $labelW,
            'topAxis' => $topAxis,
            'rowH' => $rowH,
            'barH' => $barH,
            'gap' => $gapY,
            'barTop' => $barTop,
            'minRowH' => $minRowH,
            'rows' => $materialCount,
            'labelDy' => 3.6,
            'valueDy' => 3.1,
            'bottomPad' => 10,
            'gridTop' => 6,
            'gridBottom' => 4,
            'areaW' => $areaW,
            'max' => $maxAmount,
            'valueGap' => 6,
            'insideAt' => null,
            'insideGap' => 0,
            'tickMode' => 'plain',
        ];
        ?>
        <div class="costcmp-three costcmp-three--single" data-cmp-chart
             data-cmp-layout="<?= $escape(json_encode($layout, JSON_UNESCAPED_UNICODE)) ?>">
            <div class="costcmp-three__scroll">
                <svg viewBox="0 0 <?= $fmt($chartW) ?> <?= $fmt($chartH) ?>"
                     role="img" aria-label="<?= $escape($groupName . ' 每个材料的清单合价、测算成本与实际净额横向对比图') ?>">
                    <?php foreach ($ticks as $tick): ?>
                        <?php
                        $tickX = $labelW + $areaW * $tick;
                        $anchor = $tick <= 0.0 ? 'start' : ($tick >= 1.0 ? 'end' : 'middle');
                        ?>
                        <line class="cmp-grid<?= $tick <= 0.0 ? ' cmp-grid--base' : '' ?>" x1="<?= $fmt($tickX) ?>" y1="<?= $fmt($topAxis - 6) ?>"
                              x2="<?= $fmt($tickX) ?>" y2="<?= $fmt($chartH - 4) ?>" />
                        <text class="cmp-axis" x="<?= $fmt($tickX) ?>" y="<?= $fmt($topAxis - 10) ?>" text-anchor="<?= $anchor ?>"
                              data-tick="<?= $escape((string) round($tick, 4)) ?>"><?= $escape($compactAmount($maxAmount * $tick)) ?></text>
                    <?php endforeach; ?>

                    <?php foreach ($rows as $index => $row): ?>
                        <?php
                        $rowTop = $topAxis + $index * $rowH;
                        $name = (string) $row['material_name'];
                        $label = $trimLabel($name);
                        // 每行只画有值的柱，按顺序紧排后整叠在行内居中：缺值不占槽位（逐条状态看下方明细表）。
                        $rowBars = [];
                        foreach ($presentSeries as $seriesKey) {
                            $seriesDef = $seriesDefs[$seriesKey];
                            if ($row[$seriesDef['key']] === null) {
                                continue;
                            }
                            $rowBars[] = ['key' => $seriesDef['key'], 'class' => $seriesDef['class'], 'series' => $seriesKey];
                        }
                        // 从行顶第一个槽位往下排，缺值的行不让柱上下错位（同一系列始终贴同一条水平线）。
                        $stackTop = $barTop;
                        ?>
                        <g class="cmp-row" transform="translate(0 <?= $fmt($rowTop) ?>)">
                            <text class="cmp-label" x="<?= $fmt($labelW - 10) ?>" y="<?= $fmt($rowH / 2 + 3.6) ?>"
                                  text-anchor="end"><?= $escape($label) ?></text>
                            <?php foreach ($rowBars as $barIndex => $bar): ?>
                                <?php
                                $barY = $stackTop + $barIndex * ($barH + $gapY);
                                $value = $row[$bar['key']];
                                $width = $barWidth($value);
                                ?>
                                <g data-series="<?= $escape($bar['series']) ?>" transform="translate(0 <?= $fmt($barY) ?>)"
                                   data-v="<?= $escape((string) round((float) $value, 2)) ?>">
                                    <rect class="<?= $escape($bar['class']) ?>" x="<?= $fmt($labelW) ?>" y="0"
                                          width="<?= $fmt($width) ?>" height="<?= $fmt($barH) ?>" />
                                    <text class="cmp-value"
                                          x="<?= $fmt($labelW + $width + 6) ?>"
                                          y="<?= $fmt($barH / 2 + 3.1) ?>"
                                          text-anchor="start"><?= $escape($compactAmount((float) $value)) ?></text>
                                </g>
                            <?php endforeach; ?>
                        </g>
                    <?php endforeach; ?>
                </svg>
            </div>
            <p class="costcmp-note">
                柱长按图上可见系列的最大金额缩放（顶部刻度同步换算）；三根柱都是金额（元），不做单价换算。只画有值的柱——测算缺值＝未组价 / 未测算量，实际缺值＝<?= $actualConnected ? '未归集' : '未接入' ?>，逐条状态在下方明细表里。
            </p>
        </div>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2><?= $escape($groupName) ?> · 三价明细</h2>
            <span class="muted">
                <?= $materialCount ?> 个材料，按材料名连续排列（不分段、不再拆清单项）；差额正绿负红
            </span>
        </div>
    </div>
    <?php if ($rows === []): ?>
        <p class="empty-state">没有可对比的材料。</p>
    <?php else: ?>
        <div class="table-scroll">
            <table class="costcmp-table costcmp-table--wide">
                <thead>
                <tr>
                    <th>材料编码</th>
                    <th>材料</th>
                    <th>单位</th>
                    <th class="costcmp-num">清单量</th>
                    <th class="costcmp-num">清单单价</th>
                    <th class="costcmp-num">清单合价</th>
                    <th class="costcmp-num">测算量</th>
                    <th class="costcmp-num" title="清单量 − 测算量">量差</th>
                    <th class="costcmp-num">BOM单价</th>
                    <th class="costcmp-num">测算成本</th>
                    <th class="costcmp-num">实际净额</th>
                    <th class="costcmp-num">清单−测算</th>
                    <th class="costcmp-num">清单−实际</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="costcmp-code"><?= $escape($row['material_code']) ?></td>
                        <td><?= $escape($row['material_name']) ?></td>
                        <td><?= $escape($unitLabel($row['unit'])) ?></td>
                        <td class="costcmp-num"><?= $number($row['boq_qty'], 2) ?></td>
                        <td class="costcmp-num"><?= $moneyOr($row['boq_unit_price'], '未知') ?></td>
                        <td class="costcmp-num"><?= $money($row['boq_amount']) ?></td>
                        <td class="costcmp-num"><?= $row['est_qty'] === null ? '<span class="muted">未录入</span>' : $number($row['est_qty'], 2) ?></td>
                        <td class="costcmp-num"><?= $number(($row['boq_qty'] !== null && $row['est_qty'] !== null) ? (float) $row['boq_qty'] - (float) $row['est_qty'] : null, 2) ?></td>
                        <td class="costcmp-num"><?= $moneyOr($row['measured_unit_cost'], '未组价') ?></td>
                        <td class="costcmp-num"><?= $moneyOr($row['measured_amount'], $row['measured_unit_cost'] === null ? '未组价' : '未测算量') ?></td>
                        <td class="costcmp-num"><?= $moneyOr($row['actual_amount'], $actualConnected ? '未归集' : '未接入') ?></td>
                        <td class="costcmp-num"><?= $signedMoney($row['diff_cost'], $row['measured_unit_cost'] === null ? '未组价' : '未测算量') ?></td>
                        <td class="costcmp-num"><?= $signedMoney($row['diff_actual'], $actualConnected ? '未归集' : '未接入') ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="costcmp-total">
                    <td colspan="5">合计（<?= $materialCount ?> 个材料）</td>
                    <td class="costcmp-num"><?= $money($boqTotal) ?></td>
                    <td class="costcmp-num">—</td>
                    <td class="costcmp-num">—</td>
                    <td class="costcmp-num">—</td>
                    <td class="costcmp-num"><?= $measuredCount === 0 ? '<span class="muted">未测算</span>' : $money($measuredTotal) ?></td>
                    <td class="costcmp-num"><?= $actualConnected ? $money($actualTotal) : '<span class="muted">未接入</span>' ?></td>
                    <td class="costcmp-num"><?= $measuredCount === 0 ? '<span class="muted">—</span>' : $signedMoney($measuredBoqTotal - $measuredTotal) ?></td>
                    <td class="costcmp-num"><?= $actualConnected ? $signedMoney($boqTotal - $actualTotal) : '<span class="muted">未接入</span>' ?></td>
                </tr>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="costcmp-note costcmp-note--inset">
        · <b>清单合价</b>＝Σ(清单量×甲方综合单价)，不含税；同一材料多条清单项直接加总。<br>
        · <b>测算成本</b>＝BOM 单价（组价结果行 Σ 数量×不含税单价）×<b>测算数量</b>；没录测算量写「未测算量」，不拿清单量顶替。<br>
        · <b>量差</b>＝清单量−测算量，与总表材料明细表同一算法（正数＝测算量小于清单量）；两边缺一个就写「—」，不按 0 顶替。<br>
        · <b>实际净额</b>＝实际费用记录净额（原记录＋冲销＋调整）；实际单价＝净额÷清单量是推算值，仅供参考。<br>
        · 差额＝清单合价−测算成本，<b>含量差</b>（清单量与测算量不同），只在已测算的材料上给；合计行的「清单−测算」也只汇总这批材料，
        免得把没测算量的清单价算成节余。正数（清单价高于成本）绿字、负数红字，0 与缺值不着色。
    </p>
</section>
<?php
$content = ob_get_clean();
$pageStyles = [['module' => 'material.management', 'file' => 'cost-comparison.css', 'version' => $moduleAssetVersions['cost-comparison.css'] ?? '0']];
$pageScripts = [['module' => 'material.management', 'file' => 'cost-comparison.js', 'version' => $moduleAssetVersions['cost-comparison.js'] ?? '0']];
require dirname(__DIR__, 3) . '/views/layout.php';
