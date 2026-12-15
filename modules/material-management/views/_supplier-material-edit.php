<?php
/**
 * 供应商材料编辑表单（抽屉内二级视图）。
 *
 * 由 MaterialManagementPlugin::supplierMaterialEdit() 渲染，brands.js 在品牌抽屉里
 * 点「编辑」后取回并替换抽屉内容；保存仍走 material.supplier_material.save，
 * 提交被 JS 拦下用 fetch 发出，成功后服务端回写刷新后的品牌详情，页面不跳转。
 *
 * @var array<string, mixed> $item
 * @var list<array<string, mixed>> $suppliers
 * @var list<array<string, mixed>> $brands
 * @var array<string, string> $currencies
 * @var string $csrfToken
 * @var int $brandId 从哪个品牌进入，保存后回写该品牌的详情
 * @var string $error 校验失败的提示语
 * @var callable $escape
 */

$value = static function (string $key) use ($item): string {
    $raw = $item[$key] ?? '';

    return $raw === null ? '' : (string) $raw;
};
$selectedBrand = (string) ($item['brand_id'] ?? '');
$selectedSupplier = (string) ($item['supplier_id'] ?? '');
$selectedCurrency = (string) ($item['currency_code'] ?? '');
?>
<div class="drawer-head">
    <p class="eyebrow">供应商材料 · 编辑</p>
    <h2 class="drawer-title" id="brand-drawer-title"><?= $escape($value('supplier_material_name')) ?></h2>
    <p class="drawer-sub">编码 <?= $escape($value('supplier_material_code') !== '' ? $value('supplier_material_code') : '未填') ?></p>
</div>

<?php if ($error !== ''): ?>
    <p class="drawer-note is-error" data-drawer-notice><?= $escape($error) ?></p>
<?php endif; ?>

<form method="post" class="drawer-form" data-supplier-material-form>
    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
    <input type="hidden" name="action" value="material.supplier_material.save">
    <input type="hidden" name="supplier_material_id" value="<?= (int) $item['supplier_material_id'] ?>">
    <input type="hidden" name="brand_context" value="<?= $brandId ?>">

    <label>供应商
        <select name="supplier_id" required>
            <?php foreach ($suppliers as $supplier): ?>
                <option value="<?= (int) $supplier['supplier_id'] ?>"
                    <?= (string) $supplier['supplier_id'] === $selectedSupplier ? 'selected' : '' ?>>
                    <?= $escape($supplier['supplier_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>品牌
        <select name="brand_id">
            <option value="">无</option>
            <?php foreach ($brands as $brand): ?>
                <option value="<?= (int) $brand['brand_id'] ?>"
                    <?= (string) $brand['brand_id'] === $selectedBrand ? 'selected' : '' ?>>
                    <?= $escape($brand['brand_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>材料名称
        <input name="supplier_material_name" maxlength="255" required
               value="<?= $escape($value('supplier_material_name')) ?>">
    </label>

    <label>材料编号
        <input name="supplier_material_code" maxlength="100" required
               value="<?= $escape($value('supplier_material_code')) ?>">
    </label>

    <label>交期（天）
        <input type="number" name="lead_time_days" min="0" max="36500"
               value="<?= $escape($value('lead_time_days')) ?>">
    </label>

    <label>单价合计
        <input type="number" name="price_total" min="0" step="0.0001"
               value="<?= $escape($value('price_total')) ?>">
    </label>

    <label>币种
        <select name="currency_code">
            <option value="">未指定</option>
            <?php foreach ($currencies as $code => $name): ?>
                <option value="<?= $escape($code) ?>" <?= $code === $selectedCurrency ? 'selected' : '' ?>>
                    <?= $escape($name) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>覆盖数量
        <input type="number" name="coverage_quantity" min="0" step="0.0001"
               value="<?= $escape($value('coverage_quantity')) ?>">
    </label>

    <label>覆盖单位
        <input name="coverage_unit" maxlength="50" value="<?= $escape($value('coverage_unit')) ?>">
    </label>

    <label class="drawer-form__wide">规格
        <textarea name="specification" rows="3" maxlength="20000"><?= $escape($value('specification')) ?></textarea>
    </label>

    <label class="drawer-form__wide">详情
        <textarea name="material_details" rows="3" maxlength="20000"><?= $escape($value('material_details')) ?></textarea>
    </label>

    <div class="drawer-form__actions">
        <button class="button button-primary" type="submit">保存</button>
        <button class="button button-quiet" type="button" data-supplier-material-cancel>返回品牌详情</button>
    </div>
</form>

<p class="drawer-foot">保存后抽屉回到品牌详情，引用关系立即刷新。</p>