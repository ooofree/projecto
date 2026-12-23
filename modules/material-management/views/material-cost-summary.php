<?php
ob_start();
require __DIR__ . '/_nav.php';

$filterDiscipline = (string) ($filters['discipline'] ?? '');
$filterSearch = trim((string) ($filters['search'] ?? ''));
$hasFilters = $filterDiscipline !== '' || $filterSearch !== '';

// 专业下拉选项（共享字典，避免手输专业名）。
$renderDisciplineSelect = static function (array $disciplines, ?string $selected, bool $blank = false) use ($escape): string {
    $html = '<select name="discipline"' . ($blank ? '' : ' required') . '>';
    if ($blank) {
        $html .= '<option value="">全部专业</option>';
    }
    foreach ($disciplines as $discipline) {
        $html .= '<option value="' . $escape($discipline['discipline_code']) . '"'
            . ($selected === $discipline['discipline_code'] ? ' selected' : '')
            . '>' . $escape($discipline['discipline_name']) . '</option>';
    }
    return $html . '</select>';
};

// 材料维度汇总：对比单元是材料。缺数据一律显示「未知」，不按 0 计。
$summaryRows = $summary['rows'] ?? [];
$summaryTotals = $summary['totals'] ?? [];
$statusLabels = [
    'unpriced' => ['未组价', 'badge-warning'],
    'uncollected' => ['未归集实际', 'badge-muted'],
    'collected' => ['已归集', 'badge-success'],
];
$renderMoney = static function ($value) use ($escape): string {
    return $value === null ? '<span class="muted">未知</span>' : $escape(number_format((float) $value, 2));
};
$renderNumber = static function ($value, int $decimals = 2) use ($escape): string {
    return $value === null ? '<span class="muted">未知</span>' : $escape(number_format((float) $value, $decimals));
};
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">项目清单 · 成本汇总</p>
        <h1>材料成本汇总</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?>。
            本页按<b>材料</b>归集清单收入、目标成本与实际成本，用于材料维度的成本对比；清单挂接与明细核对请到
            <a href="?page=tender-list">招标清单</a>。
        </p>
    </div>
</section>

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2>材料维度成本汇总</h2>
            <span class="muted">
                <?= count($summaryRows) ?> 条材料 · 未组价 <?= (int) ($summary['unpriced_count'] ?? 0) ?>
                · 未归集实际 <?= (int) ($summary['uncollected_count'] ?? 0) ?><?= $hasFilters ? '（当前筛选结果）' : '' ?>
            </span>
        </div>
        <form method="post" action="" class="inline-form toolbar-export">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.cost_summary.export">
            <input type="hidden" name="discipline" value="<?= $escape($filterDiscipline) ?>">
            <input type="hidden" name="search" value="<?= $escape($filterSearch) ?>">
            <button class="button button-secondary" type="submit">导出 Excel</button>
        </form>
    </div>
    <form method="get" class="toolbar" role="search" aria-label="筛选材料成本汇总">
        <input type="hidden" name="page" value="material-cost-summary">
        <label>按专业<?= $renderDisciplineSelect($disciplines, $filterDiscipline !== '' ? $filterDiscipline : null, true) ?></label>
        <label class="search-field">
            <span class="sr-only">搜索材料</span>
            <input type="search" name="search" value="<?= $escape($filterSearch) ?>" placeholder="搜索材料编码 / 名称 / 分类 / 单位" autocomplete="off">
        </label>
        <button class="button button-secondary" type="submit">筛选</button>
        <?php if ($hasFilters): ?>
            <a class="button button-quiet" href="?page=material-cost-summary">清除筛选</a>
        <?php endif; ?>
    </form>
    <p class="muted" style="margin:12px 14px">
        对比单元是<b>材料</b>：清单只用来按父材料归档收入，不在空间、清单项上再做分摊。
        目标成本为组价的<b>成本价口径</b>（Σ 数量×不含税单价，不含管理费、利润、税），与实际成本同口径；
        清单收入是甲方综合单价（同样不含税），两者并列展示、不直接相减。
        搜索命中行才计入合计与未组价、未归集计数，导出与页面口径一致。
    </p>
    <?php if ($summaryRows === []): ?>
        <?php if ($hasFilters): ?>
            <p class="empty-state">没有匹配的材料：换一个关键词，或 <a href="?page=material-cost-summary">清除筛选</a> 看全部。</p>
        <?php else: ?>
            <p class="empty-state">还没有可汇总的材料：先在招标清单里关联父材料。</p>
        <?php endif; ?>
    <?php else: ?>
        <div class="table-scroll">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>分类</th>
                        <th>材料编码</th>
                        <th>父材料</th>
                        <th>单位</th>
                        <th class="numeric">清单项</th>
                        <th class="numeric">清单量</th>
                        <th class="numeric">清单收入</th>
                        <th class="numeric">组价单价</th>
                        <th class="numeric">目标成本</th>
                        <th class="numeric">实际（本材料）</th>
                        <th class="numeric">子件已发生</th>
                        <th>状态</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($summaryRows as $row): ?>
                        <?php [$label, $badge] = $statusLabels[$row['status']] ?? ['未知', 'badge-muted']; ?>
                        <tr>
                            <td><span class="muted"><?= $escape($row['category_name']) ?></span></td>
                            <td><?= $escape($row['material_code']) ?></td>
                            <td><?= $escape($row['material_name']) ?></td>
                            <td><?= $escape($row['unit']) ?></td>
                            <td class="numeric"><?= $row['boq_items'] === null ? '<span class="muted">—</span>' : (int) $row['boq_items'] ?></td>
                            <td class="numeric"><?= $renderNumber($row['boq_qty'], 2) ?></td>
                            <td class="numeric"><?= $renderMoney($row['income']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['unit_cost']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['target_cost']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['actual_cost']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['child_actual']) ?></td>
                            <td><span class="badge <?= $badge ?>"><?= $escape($label) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="6">合计<?= $hasFilters ? '（当前筛选）' : '' ?></th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['income'] ?? null) ?></th>
                        <th class="numeric muted">—</th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['target'] ?? null) ?></th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['actual'] ?? null) ?></th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['child_actual'] ?? null) ?></th>
                        <th></th>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
    <p class="muted" style="margin:12px 0 0">
        未挂材料的清单：<?= (int) ($summary['unlinked']['items'] ?? 0) ?> 项 ·
        <?= $escape(number_format((float) ($summary['unlinked']['income'] ?? 0), 2)) ?> 元（不计入任何材料；按项目全量统计，不随筛选变化）。
        未被清单引用的材料：<?= (int) ($summary['unreferenced_materials'] ?? 0) ?> 条。
        子件已发生是子材料的实际成本合计，单列展示、不折算进父材料，避免用批次金额反推单价造成失真。
    </p>
</section>
<?php $content = ob_get_clean(); require dirname(__DIR__, 3) . '/views/layout.php'; ?>
