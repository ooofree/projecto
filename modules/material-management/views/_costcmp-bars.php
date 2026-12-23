<?php
/**
 * 横向金额对比柱状图（两个系列共用一根金额轴）——清单成本对比页第一节、第二节复用。
 *
 * 调用方在 require 之前准备好：
 * - $barsSeries：有序系列定义 [['key'=>'income','label'=>'清单合价（不含税）','swatch'=>'is-income',
 *                'bar'=>'cmp-bar-income','empty'=>'未归集'], ...]
 * - $barsRows：行 [['label'=>'装饰','values'=>['income'=>1091655.63,'measured'=>'未组价']], ...]
 *   values 里给数字就画柱，给字符串就按该文字画虚线占位（未组价 / 未测算量 / 未归集），给 null 用系列默认文案。
 * - $barsAria：图的 aria-label
 * - $barsHint：图例右侧的说明文字（纯文本）
 * - $barsNote：图下注释（HTML）
 *
 * 几何一律走 data-cmp-layout，图例开关、关掉后重排与比例尺重算由 cost-comparison.js 前台完成。
 */

$barsMax = 0.0;
foreach ($barsRows as $barsRow) {
    foreach ($barsSeries as $barsSeriesDef) {
        $barsProbe = $barsRow['values'][$barsSeriesDef['key']] ?? null;
        if (is_int($barsProbe) || is_float($barsProbe)) {
            $barsMax = max($barsMax, (float) $barsProbe);
        }
    }
}

// 单位按本图最大值定：十万以上统一用「万」（1 位小数），否则统一用「元」，
// 不让同一根轴上「元 / 万」混排（混排在 2 万左右的图上最难读）。
$barsMode = $barsMax >= 100000 ? 'wan1' : 'yuan1';
$barsMoney = static function (?float $value) use ($barsMode): string {
    if ($value === null) {
        return '—';
    }
    if ($barsMode === 'wan1') {
        return $value > 0 ? number_format($value / 10000, 1) . ' 万' : '0';
    }

    return number_format($value, 0) . ' 元';
};

$barsLabelFont = 11.0;   // 图表标签字号（.costcmp-chart .cmp-label）
$barsMeasure = static function (string $text) use ($barsLabelFont): float {
    $width = 0.0;
    foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
        $width += strlen($char) > 1 ? $barsLabelFont : $barsLabelFont * 0.56;
    }

    return $width;
};
$barsLongest = 0.0;
foreach ($barsRows as $barsRow) {
    $barsLongest = max($barsLongest, $barsMeasure((string) $barsRow['label']));
}
// 标签列按本图最长标签实测宽度收缩，剩余宽度全给柱区；总宽固定 746，和第三节同一根尺子。
// +22：右侧留 10（标签 x=labelW-10）、左侧留 12，长名不会贴到画布左边缘被切字。
$barsLabelW = min(200.0, max(88.0, ceil($barsLongest) + 22.0));
$barsPadR = 62.0;
$barsAreaW = max(320.0, 746.0 - $barsLabelW - $barsPadR);
$barsSlotCount = max(1, count($barsSeries));
// 柱厚 18（原 13）：柱体要有分量，一眼能认出是「一根柱」，不是一条线。
$barsBarH = 18.0;
$barsGap = 7.0;
$barsBarTop = 10.0;
$barsRowH = max(30.0, $barsBarTop * 2 + $barsSlotCount * $barsBarH + ($barsSlotCount - 1) * $barsGap);
$barsTopAxis = 24.0;
$barsChartW = $barsLabelW + $barsAreaW + $barsPadR;
$barsChartH = $barsTopAxis + count($barsRows) * $barsRowH + 10.0;
$barsFmt = static fn (float $value): string => rtrim(rtrim(sprintf('%.1F', $value), '0'), '.');
$barsTicks = [0.0, 0.25, 0.5, 0.75, 1.0];
$barsTrim = static function (string $name) use ($barsMeasure, $barsLabelW): string {
    $limit = $barsLabelW - 14.0;
    if ($barsMeasure($name) <= $limit) {
        return $name;
    }
    $out = '';
    foreach (mb_str_split($name, 1, 'UTF-8') as $char) {
        if ($barsMeasure($out . $char . '…') > $limit) {
            break;
        }
        $out .= $char;
    }

    return $out . '…';
};
$barsLayout = [
    'labelW' => $barsLabelW,
    'topAxis' => $barsTopAxis,
    'rowH' => $barsRowH,
    'barH' => $barsBarH,
    'gap' => $barsGap,
    'barTop' => $barsBarTop,
    'minRowH' => 30,
    'rows' => count($barsRows),
    'labelDy' => 4,
    'valueDy' => 3.7,
    'bottomPad' => 10,
    'gridTop' => 8,
    'gridBottom' => 6,
    'areaW' => $barsAreaW,
    'max' => $barsMax,
    'valueGap' => 8,
    'insideAt' => $barsAreaW - 80,
    'insideGap' => 8,
    'tickMode' => $barsMode,
];
?>
<div class="costcmp-legend" data-cmp-legend>
    <?php foreach ($barsSeries as $barsSeriesDef): ?>
        <button type="button" data-series="<?= $escape($barsSeriesDef['key']) ?>" aria-pressed="true">
            <i class="<?= $escape($barsSeriesDef['swatch']) ?>" aria-hidden="true"></i><?= $escape($barsSeriesDef['label']) ?>
        </button>
    <?php endforeach; ?>
    <?php if (($barsHint ?? '') !== ''): ?>
        <span class="is-hint"><i class="is-empty" aria-hidden="true"></i><?= $escape($barsHint) ?></span>
    <?php endif; ?>
</div>
<?php if ($barsMax <= 0): ?>
    <p class="empty-state">没有可画的金额：几个系列都还没有值。</p>
<?php else: ?>
    <div class="costcmp-chart-scroll">
        <svg viewBox="0 0 <?= $barsFmt($barsChartW) ?> <?= $barsFmt($barsChartH) ?>"
             role="img" aria-label="<?= $escape($barsAria) ?>"
             data-cmp-layout="<?= $escape(json_encode($barsLayout, JSON_UNESCAPED_UNICODE)) ?>">
            <?php foreach ($barsTicks as $barsTick): ?>
                <?php
                $barsTickX = $barsLabelW + $barsAreaW * $barsTick;
                $barsAnchor = $barsTick <= 0.0 ? 'start' : ($barsTick >= 1.0 ? 'end' : 'middle');
                ?>
                <line class="cmp-grid<?= $barsTick <= 0.0 ? ' cmp-grid--base' : '' ?>" x1="<?= $barsFmt($barsTickX) ?>"
                      y1="<?= $barsFmt($barsTopAxis - 8) ?>" x2="<?= $barsFmt($barsTickX) ?>" y2="<?= $barsFmt($barsChartH - 6) ?>" />
                <text class="cmp-axis" x="<?= $barsFmt($barsTickX) ?>" y="<?= $barsFmt($barsTopAxis - 12) ?>"
                      text-anchor="<?= $barsAnchor ?>"
                      data-tick="<?= $escape((string) round($barsTick, 4)) ?>"><?= $escape($barsMoney($barsMax * $barsTick)) ?></text>
            <?php endforeach; ?>

            <?php foreach ($barsRows as $barsIndex => $barsRow): ?>
                <?php
                $barsRowTop = $barsTopAxis + $barsIndex * $barsRowH;
                $barsLabelText = $barsTrim((string) $barsRow['label']);
                // 行里给了 href 就把左侧标签做成链接（专业名 → 该专业三价页）；没给就是纯文字。
                $barsHref = isset($barsRow['href']) && is_string($barsRow['href']) && $barsRow['href'] !== ''
                    ? $barsRow['href']
                    : null;
                $barsLabelY = $barsRowH / 2 + 4;
                ?>
                <g class="cmp-row" transform="translate(0 <?= $barsFmt($barsRowTop) ?>)">
                    <?php if ($barsHref !== null): ?>
                        <a class="cmp-label-link" href="<?= $escape($barsHref) ?>">
                            <title><?= $escape($barsRow['label'] . ' · 打开该专业三价对比') ?></title>
                            <?php
                            // 透明命中块只盖住文字本身（左右各放 6），不把整条标签列都变成可点区
                            $barsTextW = $barsMeasure($barsLabelText);
                            $barsHitW = $barsTextW + 12.0;
                            // 下划线用真线画：SVG <text> 在 Chrome 里不认 text-decoration，靠它标「可点」等于没标
                            ?>
                            <rect class="cmp-label-hit" x="<?= $barsFmt($barsLabelW - 16 - $barsHitW) ?>"
                                  y="<?= $barsFmt($barsLabelY - 13) ?>" width="<?= $barsFmt($barsHitW) ?>" height="26" />
                            <text class="cmp-label" x="<?= $barsFmt($barsLabelW - 10) ?>" y="<?= $barsFmt($barsLabelY) ?>"
                                  text-anchor="end"><?= $escape($barsLabelText) ?></text>
                            <line class="cmp-label-rule" x1="<?= $barsFmt($barsLabelW - 10 - $barsTextW) ?>"
                                  y1="<?= $barsFmt($barsLabelY + 3.5) ?>" x2="<?= $barsFmt($barsLabelW - 10) ?>"
                                  y2="<?= $barsFmt($barsLabelY + 3.5) ?>" />
                        </a>
                    <?php else: ?>
                        <text class="cmp-label" x="<?= $barsFmt($barsLabelW - 10) ?>" y="<?= $barsFmt($barsLabelY) ?>"
                              text-anchor="end"><?= $escape($barsLabelText) ?></text>
                    <?php endif; ?>
                    <?php foreach (array_values($barsSeries) as $barsSlot => $barsSeriesDef): ?>
                        <?php
                        $barsValue = $barsRow['values'][$barsSeriesDef['key']] ?? null;
                        $barsOffset = $barsBarTop + $barsSlot * ($barsBarH + $barsGap);
                        ?>
                        <?php if (!is_int($barsValue) && !is_float($barsValue)): ?>
                            <?php $barsEmptyText = is_string($barsValue) && $barsValue !== '' ? $barsValue : $barsSeriesDef['empty']; ?>
                            <g data-series="<?= $escape($barsSeriesDef['key']) ?>" transform="translate(0 <?= $barsFmt($barsOffset) ?>)">
                                <rect class="cmp-empty" x="<?= $barsFmt($barsLabelW) ?>" y="0" width="96"
                                      height="<?= $barsFmt($barsBarH) ?>" />
                                <text class="cmp-empty-text" x="<?= $barsFmt($barsLabelW + 8) ?>" y="<?= $barsFmt($barsBarH / 2 + 3.6) ?>"><?= $escape($barsEmptyText) ?></text>
                            </g>
                        <?php else: ?>
                            <?php
                            $barsWidth = $barsMax > 0 ? max(2.0, min($barsAreaW, (float) $barsValue / $barsMax * $barsAreaW)) : 2.0;
                            $barsInside = $barsWidth > $barsAreaW - 80;
                            ?>
                            <g data-series="<?= $escape($barsSeriesDef['key']) ?>" transform="translate(0 <?= $barsFmt($barsOffset) ?>)"
                               data-v="<?= $escape((string) round((float) $barsValue, 2)) ?>">
                                <rect class="<?= $escape($barsSeriesDef['bar']) ?>" x="<?= $barsFmt($barsLabelW) ?>" y="0"
                                      width="<?= $barsFmt($barsWidth) ?>" height="<?= $barsFmt($barsBarH) ?>" />
                                <text class="cmp-value<?= $barsInside ? ' cmp-value--in' : '' ?>"
                                      x="<?= $barsFmt($barsInside ? $barsLabelW + $barsWidth - 8 : $barsLabelW + $barsWidth + 8) ?>"
                                      y="<?= $barsFmt($barsBarH / 2 + 3.7) ?>"
                                      text-anchor="<?= $barsInside ? 'end' : 'start' ?>"><?= $escape($barsMoney((float) $barsValue)) ?></text>
                            </g>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </g>
            <?php endforeach; ?>
        </svg>
    </div>
<?php endif; ?>
<?php if (($barsNote ?? '') !== ''): ?>
    <p class="costcmp-note"><?= $barsNote ?></p>
<?php endif; ?>
