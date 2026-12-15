<?php
/**
 * 品牌详情抽屉片段（只读）。
 *
 * 由 MaterialManagementPlugin::brandDetail() 渲染，brands.js 取回后注入抽屉。
 * 没有引用时明确写「未被供应商材料引用」，不用空表冒充零。
 *
 * @var array<string, mixed> $detail
 * @var callable $escape
 * @var callable $money
 * @var bool $canEditMaterials 有 edit_supplier_materials 权限时，引用行显示「编辑」入口
 * @var string $notice 保存成功后的提示语（AJAX 回写时才有）
 */

$canEditMaterials = $canEditMaterials ?? false;
$notice = (string) ($notice ?? '');
$brand = $detail['brand'];
$materials = $detail['materials'];
$referenceCount = count($materials);
$link = trim((string) ($brand['external_link'] ?? ''));
$linkLabel = $link === '' ? '' : rtrim((string) preg_replace('#^https?://#i', '', $link), '/');
$createdAt = trim((string) ($brand['created_at'] ?? ''));
$supplierCount = 0;
$seenSuppliers = [];
foreach ($materials as $row) {
    $supplierId = (int) ($row['supplier_id'] ?? 0);
    if (!isset($seenSuppliers[$supplierId])) {
        $seenSuppliers[$supplierId] = true;
        $supplierCount++;
    }
}
?>
<?php if ($notice !== ''): ?>
    <p class="drawer-note" data-drawer-notice><?= $escape($notice) ?></p>
<?php endif; ?>
<div class="drawer-head">
    <p class="eyebrow">品牌详情 · 只读</p>
    <h2 class="drawer-title" id="brand-drawer-title"><?= $escape($brand['brand_name']) ?></h2>
    <p class="drawer-sub">
        <?= $referenceCount > 0 ? '已被 ' . $supplierCount . ' 家供应商、' . $referenceCount . ' 条材料引用' : '暂无供应商材料引用' ?>
    </p>
    <div class="drawer-badges">
        <span class="status-badge <?= $referenceCount > 0 ? 'is-blue' : 'is-neutral' ?>">
            <?= $referenceCount > 0 ? $referenceCount . ' 条引用' : '未引用' ?>
        </span>
        <span class="status-badge <?= $link === '' ? 'is-neutral' : 'is-green' ?>">
            <?= $link === '' ? '无外链' : '有外链' ?>
        </span>
    </div>
</div>

<section class="drawer-section">
    <h3 class="drawer-section-title">基础信息</h3>
    <dl class="drawer-facts">
        <div>
            <dt>品牌名称</dt>
            <dd><?= $escape($brand['brand_name']) ?></dd>
        </div>
        <div>
            <dt>外部链接</dt>
            <dd>
                <?php if ($linkLabel === ''): ?>
                    <span class="muted">未填写</span>
                <?php else: ?>
                    <a href="<?= $escape($link) ?>" target="_blank" rel="noopener"><?= $escape($linkLabel) ?></a>
                <?php endif; ?>
            </dd>
        </div>
        <div>
            <dt>建档时间</dt>
            <dd><?= $createdAt === '' ? '<span class="muted">未记录</span>' : $escape($createdAt) ?></dd>
        </div>
    </dl>
</section>

<section class="drawer-section">
    <h3 class="drawer-section-title">引用情况</h3>
    <?php if ($materials === []): ?>
        <p class="drawer-empty">暂无记录：还没有供应商材料挂到这个品牌，可在「供应商材料」里选择品牌。</p>
    <?php else: ?>
        <table class="report-table drawer-table brand-drawer__table">
            <thead>
                <tr>
                    <th>供应商材料</th>
                    <th>供应商</th>
                    <th class="is-numeric">单价合计</th>
                    <?php if ($canEditMaterials): ?><th class="brand-drawer__action">操作</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($materials as $row): ?>
                    <tr>
                        <td>
                            <?= $escape($row['supplier_material_name']) ?>
                            <span class="record-meta muted">
                                <?= $escape(($row['supplier_material_code'] ?? '') !== '' ? $row['supplier_material_code'] : '无编码') ?>
                                <?php if ($row['lead_time_days'] !== null): ?>
                                    · 交期 <?= (int) $row['lead_time_days'] ?> 天
                                <?php endif; ?>
                            </span>
                        </td>
                        <td><?= $escape($row['supplier_name']) ?></td>
                        <td class="is-numeric">
                            <?php if ($row['price_total'] === null): ?>
                                <span class="muted">未填</span>
                            <?php else: ?>
                                <?= $escape($money((float) $row['price_total'])) ?>
                                <span class="muted"><?= $escape($row['currency_code'] ?? '') ?></span>
                            <?php endif; ?>
                        </td>
                        <?php if ($canEditMaterials): ?>
                            <td class="brand-drawer__action">
                                <button type="button" class="button button-quiet button-small"
                                        data-supplier-material-edit="<?= (int) $row['supplier_material_id'] ?>">
                                    编辑
                                </button>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="drawer-hint">金额按供应商材料登记的原币显示，不做汇率折算。</p>
    <?php endif; ?>
</section>

<p class="drawer-foot">只读视图。修改品牌名称或外链请使用列表中的「编辑」；品牌被引用时不能删除。</p>