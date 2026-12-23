<?php
/**
 * V2.2 material detail drawer fragment (read-only).
 *
 * Rendered by MaterialManagementPlugin::materialDetail() and injected by
 * material-drawer.js. Falls back to "暂无记录" / "未接入" instead of blank
 * space, so a missing module never looks like a zero.
 *
 * @var array<string, mixed> $detail
 * @var callable $escape
 * @var callable $money
 */

use ProjectO\Modules\MaterialManagement\MaterialItemRole;
use ProjectO\Modules\MaterialManagement\SampleStatusLabels;

$material = $detail['material'];
$defaultQuotationId = (int) ($material['default_quotation_id'] ?? 0);
$sampleRequired = (string) ($material['sample_required'] ?? 'required');
$roleTone = match ($material['structure_role']) {
    MaterialItemRole::ROLE_ASSEMBLY => 'blue',
    MaterialItemRole::ROLE_CHILD => 'amber',
    default => 'neutral',
};
$natureTone = match ($material['business_nature']) {
    MaterialItemRole::NATURE_MATERIAL => 'green',
    MaterialItemRole::NATURE_PROCESS => 'purple',
    default => 'neutral',
};
?>
<div class="drawer-head">
    <p class="eyebrow">材料详情 · 只读</p>
    <h2 class="drawer-title" id="material-drawer-title"><?= $escape($material['material_name']) ?></h2>
    <p class="drawer-sub">
        <?= $escape(($material['material_code'] ?? '') !== '' ? $material['material_code'] : '无编码') ?>
        <span class="drawer-dot">·</span><?= $escape($material['category_name'] ?? '未分类') ?>
        <span class="drawer-dot">·</span><?= $escape($material['unit']) ?>
    </p>
    <div class="drawer-badges">
        <span class="status-badge is-<?= $escape($roleTone) ?>"><?= $escape($material['structure_role_label']) ?></span>
        <span class="status-badge is-<?= $escape($natureTone) ?>"><?= $escape($material['business_nature_label']) ?></span>
        <span class="status-badge is-<?= $sampleRequired === 'exempt' ? 'neutral' : 'amber' ?>">
            <?= $sampleRequired === 'exempt' ? '无需送样' : '需送样' ?>
        </span>
    </div>
</div>

<section class="drawer-section">
    <h3 class="drawer-section-title">基础信息</h3>
    <dl class="drawer-facts">
        <div><dt>材料编码</dt><dd><?= $escape(($material['material_code'] ?? '') !== '' ? $material['material_code'] : '—') ?></dd></div>
        <div><dt>材料名称</dt><dd><?= $escape($material['material_name']) ?></dd></div>
        <div><dt>单位</dt><dd><?= $escape($material['unit']) ?></dd></div>
        <div><dt>分类</dt><dd>
            <?= $escape($material['category_name'] ?? '未分类') ?>
            <?php if (($material['parent_category_name'] ?? '') !== ''): ?>
                <span class="muted">（父分类：<?= $escape($material['parent_category_name']) ?>）</span>
            <?php endif; ?>
        </dd></div>
        <div><dt>规格</dt><dd><?= ($material['specifications'] ?? '') !== '' ? nl2br($escape($material['specifications'])) : '<span class="muted">未填写</span>' ?></dd></div>
        <div><dt>详细描述</dt><dd><?= ($material['material_description_detailed'] ?? '') !== '' ? nl2br($escape($material['material_description_detailed'])) : '<span class="muted">未填写</span>' ?></dd></div>
        <div><dt>更新时间</dt><dd><?= $escape((string) ($material['updated_at'] ?? '')) ?></dd></div>
    </dl>
</section>

<section class="drawer-section">
    <h3 class="drawer-section-title">组成关系</h3>
    <?php if ($detail['children'] !== []): ?>
        <p class="drawer-hint">本材料为组合父项，下列子件按「净含量 ×(1+损耗率)」随父项组价。</p>
        <table class="report-table drawer-table">
            <thead><tr><th>子件</th><th>编码</th><th class="is-numeric">净含量</th><th class="is-numeric">损耗率</th><th class="is-numeric">实际用量</th><th>单位</th></tr></thead>
            <tbody>
            <?php foreach ($detail['children'] as $child): ?>
                <?php
                $childLossRate = (float) ($child['loss_rate'] ?? 0);
                $childLossPercent = rtrim(rtrim(number_format($childLossRate * 100, 2, '.', ''), '0'), '.');
                $childEffective = (float) $child['quantity'] * (1 + $childLossRate);
                ?>
                <tr>
                    <td class="material-primary"><?= $escape($child['material_name']) ?></td>
                    <td><?= $escape(($child['material_code'] ?? '') !== '' ? $child['material_code'] : '—') ?></td>
                    <td class="is-numeric"><?= $escape(number_format((float) $child['quantity'], 2, '.', '')) ?></td>
                    <td class="is-numeric"><?= $escape(($childLossPercent === '' ? '0' : $childLossPercent) . '%') ?></td>
                    <td class="is-numeric"><?= $escape(rtrim(rtrim(number_format($childEffective, 4, '.', ''), '0'), '.')) ?></td>
                    <td><?= $escape($child['unit']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php elseif ($detail['parents'] !== []): ?>
        <p class="drawer-hint">本材料为组成子件，随下列父项一起组价。</p>
        <ul class="drawer-list">
            <?php foreach ($detail['parents'] as $parent): ?>
                <?php
                $parentLossRate = (float) ($parent['loss_rate'] ?? 0);
                $parentLossPercent = rtrim(rtrim(number_format($parentLossRate * 100, 2, '.', ''), '0'), '.');
                $parentEffective = (float) $parent['quantity'] * (1 + $parentLossRate);
                ?>
                <li>
                    <span class="material-primary"><?= $escape($parent['material_name']) ?></span>
                    <span class="muted">每 1 <?= $escape($parent['unit']) ?> 需净 <?= $escape(number_format((float) $parent['quantity'], 2, '.', '')) ?> <?= $escape($material['unit']) ?>，损耗 <?= $escape(($parentLossPercent === '' ? '0' : $parentLossPercent) . '%') ?>，实际 <?= $escape(rtrim(rtrim(number_format($parentEffective, 4, '.', ''), '0'), '.')) ?> <?= $escape($material['unit']) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="drawer-empty">暂无记录：本材料为独立条目，没有父子组成关系。</p>
    <?php endif; ?>
</section>

<section class="drawer-section">
    <h3 class="drawer-section-title">样品</h3>
    <?php if ($detail['samples'] !== []): ?>
        <table class="report-table drawer-table">
            <thead><tr><th>数量</th><th>颜色</th><th>资料</th><th>送样</th><th>业主审批</th><th>供应商</th></tr></thead>
            <tbody>
            <?php foreach ($detail['samples'] as $sample): ?>
                <tr>
                    <td class="is-numeric"><?= (int) $sample['sample_quantity'] ?></td>
                    <td><?= $escape($sample['color'] ?? '—') ?></td>
                    <td><span class="status-badge is-<?= $escape(SampleStatusLabels::documentTone((string) $sample['document_status'])) ?>"><?= $escape(SampleStatusLabels::document((string) $sample['document_status'])) ?></span></td>
                    <td><span class="status-badge is-<?= $escape(SampleStatusLabels::sentTone((string) $sample['sent_status'])) ?>"><?= $escape(SampleStatusLabels::sent((string) $sample['sent_status'])) ?></span></td>
                    <td><span class="status-badge is-<?= $escape(SampleStatusLabels::approvalTone((string) $sample['owner_approval_status'])) ?>"><?= $escape(SampleStatusLabels::approval((string) $sample['owner_approval_status'])) ?></span></td>
                    <td><?= $escape($sample['supplier_name'] ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="drawer-hint">位置与图片在「样品跟踪」页维护。</p>
    <?php elseif ($sampleRequired === 'exempt'): ?>
        <p class="drawer-empty">无需送样：本材料按送样要求已豁免。</p>
    <?php else: ?>
        <p class="drawer-empty">暂无记录：尚未登记样品。</p>
    <?php endif; ?>
</section>

<section class="drawer-section">
    <h3 class="drawer-section-title">供应链报价</h3>
    <?php if ($detail['quotations'] !== []): ?>
        <table class="report-table drawer-table">
            <thead><tr><th>供应商</th><th>品牌</th><th>供应商材料</th><th class="is-numeric">不含税单价</th><th class="is-numeric">税率</th><th class="is-numeric">含税单价</th><th>币种</th><th>报价日期</th></tr></thead>
            <tbody>
            <?php foreach ($detail['quotations'] as $quotation):
                $hasTax = (float) $quotation['confirmed_tax_rate'] > 0;
                // 含税价 = 不含税单价 × (1+税率)，现算不落库。
                $priceIncTax = $hasTax
                    ? (float) $quotation['purchase_unit_price'] * (1 + (float) $quotation['confirmed_tax_rate'])
                    : null;
            ?>
                <tr<?= (int) $quotation['quotation_id'] === $defaultQuotationId ? ' class="is-default-quotation"' : '' ?>>
                    <td><?= $escape($quotation['supplier_name']) ?></td>
                    <td><?= $escape($quotation['brand_name'] ?? '—') ?></td>
                    <td><?= $escape($quotation['supplier_material_name']) ?></td>
                    <td class="is-numeric"><?= $escape(number_format((float) $quotation['purchase_unit_price'], 2, '.', '')) ?></td>
                    <td class="is-numeric"><?= $hasTax ? $escape(number_format((float) $quotation['confirmed_tax_rate'] * 100, 2, '.', '')) . '%' : '<span class="muted">—</span>' ?></td>
                    <td class="is-numeric"><?= $priceIncTax === null ? '<span class="muted">—</span>' : $escape(number_format($priceIncTax, 2, '.', '')) ?></td>
                    <td><?= $escape($quotation['currency_code']) ?></td>
                    <td><?= $escape((string) $quotation['quotation_date']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($defaultQuotationId > 0): ?>
            <p class="drawer-hint">带浅色底的一行为当前默认报价。</p>
        <?php endif; ?>
    <?php else: ?>
        <p class="drawer-empty">暂无记录：尚未登记供应商材料或报价。</p>
    <?php endif; ?>
</section>

<section class="drawer-section">
    <h3 class="drawer-section-title">测算与清单引用</h3>
    <dl class="drawer-facts">
        <div>
            <dt>材料测算</dt>
            <dd><?= $detail['estimates']['rows'] > 0
                ? (int) $detail['estimates']['rows'] . ' 行 · 合计 ' . $escape(number_format($detail['estimates']['quantity'], 2, '.', '')) . ' ' . $escape($material['unit'])
                : '<span class="muted">暂无记录</span>' ?></dd>
        </div>
        <div>
            <dt>招标清单</dt>
            <dd><?= $detail['tender']['items'] > 0
                ? (int) $detail['tender']['items'] . ' 项 · 数量合计 ' . $escape(number_format($detail['tender']['quantity'], 2, '.', '')) . ' · 金额合计 ' . $money($detail['tender']['amount']) . ' 元（按清单不含税单价直接合计，不折算汇率）'
                : '<span class="muted">暂无记录：清单未挂接本材料</span>' ?></dd>
        </div>
    </dl>
</section>

<section class="drawer-section">
    <h3 class="drawer-section-title">BOM 组价引用</h3>
    <?php if ($detail['bom']['costing_id'] > 0): ?>
        <dl class="drawer-facts">
            <div><dt>组价状态</dt><dd>
                <span class="status-badge is-<?= $detail['bom']['status'] === 'confirmed' ? 'green' : 'amber' ?>">
                    <?= $detail['bom']['status'] === 'confirmed' ? '已确认' : '草稿' ?>
                </span>
            </dd></div>
            <div><dt>结果行</dt><dd><?= (int) $detail['bom']['lines'] ?> 行</dd></div>
            <div><dt>参考小计</dt><dd><?php
                if ($detail['bom']['totals'] === []) {
                    echo '<span class="muted">无计价行</span>';
                } else {
                    $parts = [];
                    foreach ($detail['bom']['totals'] as $total) {
                        $parts[] = $money($total['amount']) . ' ' . $total['code'];
                    }
                    echo $escape(implode('；', $parts));
                }
            ?></dd></div>
        </dl>
        <p class="drawer-hint"><a href="?page=costing-detail&amp;costing_id=<?= (int) $detail['bom']['costing_id'] ?>">打开组价详情</a>（退出抽屉后跳转，不改变材料列表状态）。</p>
    <?php else: ?>
        <p class="drawer-empty">暂无记录：本材料尚未建立 BOM 组价。</p>
    <?php endif; ?>
</section>

<p class="drawer-foot">只读视图。修改材料、组成或默认报价请使用列表中的「编辑」。</p>