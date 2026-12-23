<?php
ob_start();
require __DIR__ . '/_nav.php';

/**
 * V2.2 BOM home. Every figure comes from BomHomeService, which only re-reads the
 * services the detail pages use. The page is presentation + navigation: it never
 * recalculates a costing, never edits a price, and never shows a missing layer
 * as zero.
 *
 * @var array<string, mixed> $data
 */
$costing = $data['costing'];
$coverage = $data['coverage'];
$costs = $data['costs'];
$actuals = $data['actuals'];
$money = static fn (float $value): string => number_format($value, 2, '.', ',');
$percent = static function (int $part, int $total): float {
    return $total > 0 ? min(100.0, max(0.0, $part / $total * 100)) : 0.0;
};
$costingRate = $percent((int) $costing['confirmed'], (int) $costing['total']);
$coverageRate = $percent((int) $coverage['linked_items'], (int) $coverage['all_items']);
$hasIncome = $costs['income'] > 0;
$hasTarget = $costs['target'] > 0;
$hasActual = ($costs['actual'] + $costs['actual_child']) > 0;
$pricedComplete = (int) $costing['total'] > 0 && (int) $data['unpriced_materials'] === 0;
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">BOM 与成本估算</p>
        <h1>BOM 首页</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?> ·
            统计口径：当前项目全部清单与组价 · 更新时间 <?= $escape($generatedAt) ?>
        </p>
    </div>
    <div class="project-list-actions">
        <a class="button button-secondary" href="?page=costings">进入 BOM 组价</a>
    </div>
</section>

<section class="stats bom-layers" aria-label="成本层级">
    <article class="stat bom-layer">
        <span class="stat-label">招标收入</span>
        <span class="stat-value"><?= $hasIncome ? $escape($money($costs['income'])) . ' 元' : '<span class="muted">无数据</span>' ?></span>
        <span class="stat-foot">按清单数量 × 综合单价合计<?= $costs['income_unlinked'] > 0 ? '；未挂材料的 ' . $escape($money($costs['income_unlinked'])) . ' 元未计入' : '' ?></span>
    </article>
    <article class="stat bom-layer">
        <span class="stat-label">目标成本</span>
        <span class="stat-value"><?= $hasTarget ? $escape($money($costs['target'])) . ' 元' : '<span class="muted">无数据</span>' ?></span>
        <span class="stat-foot">成本价口径（数量×不含税单价），不含管理费/利润/税；未组价（成本口径，含零计价）<?= (int) $costs['unpriced_count'] ?> 项不计入</span>
    </article>
    <article class="stat bom-layer">
        <span class="stat-label">施工实耗</span>
        <span class="stat-value"><?= $hasActual ? $escape($money($costs['actual'] + $costs['actual_child'])) . ' 元' : '<span class="muted">无数据</span>' ?></span>
        <span class="stat-foot">手工台账净额；其中子件实耗 <?= $escape($money($costs['actual_child'])) ?> 元</span>
    </article>
    <article class="stat bom-layer is-missing">
        <span class="stat-label">财务实付</span>
        <span class="stat-value">未接入</span>
        <span class="stat-foot">平台暂无支付数据源，不按 0 计</span>
    </article>
</section>
<p class="bom-note">金额按记录原币直接合计，不折算汇率；本页只做只读汇总，成本计算仍以组价详情页为准。</p>

<div class="cockpit-grid cockpit-grid--split">
    <article class="cockpit-card">
        <header class="cockpit-card-head">
            <h3>组价进度</h3>
            <span class="status-badge <?= $costing['total'] > 0 && $costing['confirmed'] === $costing['total'] ? 'is-green' : 'is-neutral' ?>">
                <?= (int) $costing['confirmed'] ?> / <?= (int) $costing['total'] ?>
            </span>
        </header>
        <?php if ((int) $costing['total'] === 0): ?>
            <p class="cockpit-empty">尚未建立 BOM 组价。</p>
        <?php else: ?>
            <div class="cockpit-track" aria-hidden="true">
                <span class="cockpit-track-fill" style="width: <?= number_format($costingRate, 1, '.', '') ?>%"></span>
            </div>
            <dl class="bom-breakdown">
                <div><dt>已确认</dt><dd><?= (int) $costing['confirmed'] ?></dd></div>
                <div><dt>草稿</dt><dd><?= (int) $costing['draft'] ?></dd></div>
                <div><dt>存在缺项</dt><dd><?= (int) $costing['incomplete'] ?></dd></div>
            </dl>
            <p class="cockpit-caption">草稿组价不进入目标成本口径；缺项指组价内存在未定价资源行。</p>
        <?php endif; ?>
        <p class="bom-links">
            <a href="?page=costings">进入 BOM 组价 →</a>
            <?php if ($canEditCostings): ?><span class="muted tiny">可新建/确认组价</span><?php endif; ?>
        </p>
    </article>

    <article class="cockpit-card">
        <header class="cockpit-card-head">
            <h3>招标清单关联</h3>
            <span class="status-badge <?= (int) $coverage['unlinked_items'] === 0 ? 'is-green' : 'is-amber' ?>">
                <?= (int) $coverage['unlinked_items'] === 0 ? '已完整' : '待关联 ' . (int) $coverage['unlinked_items'] ?>
            </span>
        </header>
        <?php if ((int) $coverage['all_items'] === 0): ?>
            <p class="cockpit-empty">尚未导入招标清单。</p>
        <?php else: ?>
            <div class="cockpit-track" aria-hidden="true">
                <span class="cockpit-track-fill" style="width: <?= number_format($coverageRate, 1, '.', '') ?>%"></span>
            </div>
            <dl class="bom-breakdown">
                <div><dt>清单项</dt><dd><?= (int) $coverage['all_items'] ?></dd></div>
                <div><dt>已挂父材料</dt><dd><?= (int) $coverage['linked_items'] ?></dd></div>
                <div><dt>待关联</dt><dd><?= (int) $coverage['unlinked_items'] ?></dd></div>
            </dl>
            <p class="cockpit-caption">
                已挂金额 <?= $escape($money((float) $coverage['linked_amount'])) ?> / 清单合计 <?= $escape($money((float) $coverage['all_amount'])) ?> 元。
                已关联不等于已组价。
            </p>
        <?php endif; ?>
        <p class="bom-links">
            <?php if ($canViewTenders): ?><a href="?page=tender-list">进入招标清单 →</a><?php endif; ?>
            <?php if ($canViewTenders): ?><a href="?page=material-cost-summary">材料成本汇总 →</a><?php endif; ?>
        </p>
    </article>
</div>

<div class="cockpit-grid cockpit-grid--split">
    <article class="cockpit-card">
        <header class="cockpit-card-head">
            <h3>数据完整性</h3>
            <span class="muted tiny">逐层可用性</span>
        </header>
        <ul class="bom-checks">
            <li>
                <span class="status-badge <?= (int) $coverage['all_items'] > 0 ? 'is-green' : 'is-neutral' ?>"><?= (int) $coverage['all_items'] > 0 ? '可用' : '缺失' ?></span>
                招标清单已导入（<?= (int) $coverage['all_items'] ?> 项）
            </li>
            <li>
                <span class="status-badge <?= (int) $coverage['unlinked_items'] === 0 && (int) $coverage['all_items'] > 0 ? 'is-green' : 'is-amber' ?>">
                    <?= (int) $coverage['all_items'] === 0 ? '待导入' : ((int) $coverage['unlinked_items'] === 0 ? '完整' : '不完整') ?>
                </span>
                清单项已挂父材料（<?= (int) $coverage['linked_items'] ?>/<?= (int) $coverage['all_items'] ?>）
            </li>
            <li>
                <span class="status-badge <?= $pricedComplete ? 'is-green' : 'is-amber' ?>">
                    <?= (int) $data['unpriced_materials'] === 0 ? '完整' : '缺口 ' . (int) $data['unpriced_materials'] ?>
                </span>
                清单材料已组价（未组价 <?= (int) $data['unpriced_materials'] ?> 项）
            </li>
            <li>
                <span class="status-badge <?= $hasActual ? 'is-green' : 'is-neutral' ?>"><?= $hasActual ? '部分记录' : '无记录' ?></span>
                施工实耗已归集（净额 <?= $escape($money($actuals['net'])) ?> 元，未分摊 <?= $escape($money($actuals['unallocated'])) ?> 元）
            </li>
            <li>
                <span class="status-badge is-neutral">未接入</span>
                财务实付（无支付数据源）
            </li>
        </ul>
    </article>

    <article class="cockpit-card">
        <header class="cockpit-card-head">
            <h3>材料成本汇总摘要</h3>
            <span class="muted tiny">材料口径</span>
        </header>
        <dl class="bom-breakdown bom-breakdown--rows">
            <div><dt>未组价（成本口径）</dt><dd><?= (int) $costs['unpriced_count'] ?> 项</dd></div>
            <div><dt>已组价未归集实际</dt><dd><?= (int) $costs['uncollected_count'] ?> 项</dd></div>
            <div><dt>未被清单引用的材料</dt><dd><?= (int) $costs['unreferenced_materials'] ?> 项</dd></div>
            <div><dt>项目材料总数</dt><dd><?= (int) $data['material_total'] ?> 项</dd></div>
        </dl>
        <p class="cockpit-caption">汇总以材料为单元；缺数据一律显示为缺口，不按 0 计。</p>
        <p class="bom-links"><a href="?page=material-cost-summary">查看材料成本汇总 →</a></p>
    </article>
</div>

<section class="panel bom-exits">
    <div class="panel-heading">
        <h2>业务入口</h2>
        <p class="muted">数据维护在各业务页面完成，本页只汇总。</p>
    </div>
    <div class="panel-body bom-exit-grid">
        <a class="bom-exit" href="?page=costings"><strong>BOM 组价</strong><span>维护资源行、核对成本、确认组价</span></a>
        <?php if ($canViewEstimates): ?>
            <a class="bom-exit" href="?page=estimates"><strong>材料测算</strong><span>按空间维护材料数量</span></a>
        <?php endif; ?>
        <?php if ($canViewTenders): ?>
            <a class="bom-exit" href="?page=material-cost-summary"><strong>材料成本汇总</strong><span>招标收入 / 目标成本 / 实际成本对比</span></a>
        <?php endif; ?>
        <?php if ($canViewActuals): ?>
            <a class="bom-exit" href="?page=actual-costs"><strong>实际费用</strong><span>登记实耗、冲销调整与分摊</span></a>
        <?php endif; ?>
        <?php if ($canViewTenders): ?>
            <a class="bom-exit" href="?page=tender-list"><strong>招标清单</strong><span>清单项与父材料挂接（只读收入基线）</span></a>
        <?php endif; ?>
    </div>
</section>

<?php $content = ob_get_clean(); require dirname(__DIR__, 3) . '/views/layout.php'; ?>