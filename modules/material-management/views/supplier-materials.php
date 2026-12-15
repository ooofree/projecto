<?php
/**
 * 供应商材料目录（V2.2 重设计）
 *
 * 只重组呈现层：表单动作名、字段名、权限判断与后端 handler 全部沿用原实现。
 * 搜索与供应商筛选在本地完成；新增与行内编辑共用页面里的唯一一份表单模板，
 * 由 supplier-materials.js 按行数据复制，避免每条记录都重复整套下拉选项。
 */
ob_start();
require __DIR__ . '/_nav.php';

$total = count($supplierMaterials);
$withBrand = 0;
$missingPrice = 0;
foreach ($supplierMaterials as $row) {
    if (!empty($row['brand_id'])) {
        $withBrand++;
    }
    if ($row['price_total'] === null || $row['price_total'] === '') {
        $missingPrice++;
    }
}
$defaultCurrency = 'CNY';
$unitOptions = ['m^2', 'm^3', 'm', '个', '套', '张', '组', '樘'];
$supplierName = [];
foreach ($suppliers as $supplier) {
    $supplierName[(int) $supplier['supplier_id']] = (string) $supplier['supplier_name'];
}

/** 表单字段：只在页面里渲染一次（模板），新增与编辑都从这里复制。 */
$renderFields = static function () use ($suppliers, $brands, $currencies, $escape): void {
    ?>
    <label class="sm-field">供应商
        <select name="supplier_id" required>
            <?php foreach ($suppliers as $supplier): ?>
                <option value="<?= (int) $supplier['supplier_id'] ?>"><?= $escape($supplier['supplier_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="sm-field">品牌
        <select name="brand_id">
            <option value="">无品牌</option>
            <?php foreach ($brands as $brand): ?>
                <option value="<?= (int) $brand['brand_id'] ?>"><?= $escape($brand['brand_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="sm-field">材料名称
        <input name="supplier_material_name" maxlength="255" required autocomplete="off"
               placeholder="供应商怎么称呼这条材料">
    </label>
    <label class="sm-field">材料编号
        <input name="supplier_material_code" maxlength="100" required autocomplete="off"
               placeholder="供应商侧编号">
    </label>
    <label class="sm-field">交期（天）
        <input type="number" name="lead_time_days" min="0" max="36500" inputmode="numeric">
    </label>
    <label class="sm-field">单价合计
        <input type="number" name="price_total" min="0" step="0.0001" inputmode="decimal" placeholder="0.00">
    </label>
    <label class="sm-field">币种
        <select name="currency_code">
            <option value="">未指定</option>
            <?php foreach ($currencies as $code => $name): ?>
                <option value="<?= $escape($code) ?>"><?= $escape($name) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="sm-field">覆盖数量
        <input type="number" name="coverage_quantity" min="0" step="0.0001" inputmode="decimal">
    </label>
    <label class="sm-field">覆盖单位
        <input name="coverage_unit" maxlength="50" list="sm-unit-options">
    </label>
    <label class="sm-field sm-field--wide">规格
        <input name="specification" maxlength="20000" placeholder="如 230*60*7，可留空">
    </label>
    <label class="sm-field sm-field--wide">详情
        <textarea name="material_details" rows="2" maxlength="20000"></textarea>
    </label>
    <?php
};
?>
<datalist id="sm-unit-options">
    <?php foreach ($unitOptions as $unit): ?>
        <option value="<?= $escape($unit) ?>"></option>
    <?php endforeach; ?>
</datalist>

<section class="page-heading sm-heading">
    <div>
        <p class="eyebrow">供应链主数据 · 全局目录</p>
        <h1>供应商材料</h1>
        <p class="muted">供应商侧的原始材料条目；报价与内部材料通过报价映射关联。</p>
    </div>
</section>

<section class="panel sm-panel" data-sm-default-currency="<?= $escape($defaultCurrency) ?>">
    <template id="sm-form-template" data-sm-form-template>
        <?php $renderFields(); ?>
    </template>

    <?php if ($canEdit): ?>
        <template data-sm-form-meta>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.supplier_material.save">
        </template>
    <?php endif; ?>

    <div class="toolbar sm-toolbar">
        <label class="search-field">
            <input type="search" data-sm-search autocomplete="off"
                   placeholder="搜索材料 / 编号 / 供应商 / 品牌 / 规格" aria-label="搜索供应商材料">
        </label>
        <select data-sm-supplier aria-label="按供应商筛选">
            <option value="">全部供应商</option>
            <?php foreach ($suppliers as $supplier): ?>
                <option value="<?= (int) $supplier['supplier_id'] ?>"><?= $escape($supplier['supplier_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <span class="sm-summary" data-sm-summary>
            <?= $total ?> 条 · <?= $withBrand ?> 条已有品牌<?= $missingPrice > 0 ? ' · ' . $missingPrice . ' 条缺单价' : '' ?>
        </span>
        <?php if ($canEdit): ?>
            <button type="button" class="button button-secondary sm-toolbar__add" data-sm-create>＋ 新增供应商材料</button>
        <?php endif; ?>
    </div>

    <?php if ($canEdit): ?>
        <div class="sm-create-slot" data-sm-create-slot hidden></div>
    <?php endif; ?>

    <?php if ($supplierMaterials === []): ?>
        <p class="empty-state">暂无供应商材料。<?= $canEdit ? '点击「新增供应商材料」建立第一条记录。' : '' ?></p>
    <?php else: ?>
        <div class="sm-table">
            <div class="sm-head" aria-hidden="true">
                <span>材料</span>
                <span>供应商</span>
                <span>品牌</span>
                <span class="is-numeric">交期</span>
                <span class="is-numeric">单价合计</span>
                <span></span>
            </div>
            <ul class="sm-list">
                <?php foreach ($supplierMaterials as $item):
                    $id = (int) $item['supplier_material_id'];
                    $name = (string) ($item['supplier_material_name'] ?? '');
                    $code = trim((string) ($item['supplier_material_code'] ?? ''));
                    $spec = trim((string) ($item['specification'] ?? ''));
                    $supplierId = (int) ($item['supplier_id'] ?? 0);
                    $brandName = trim((string) ($item['brand_name'] ?? ''));
                    $currency = trim((string) ($item['currency_code'] ?? ''));
                    $price = $item['price_total'] === null || $item['price_total'] === '' ? null : (float) $item['price_total'];
                    $leadTime = $item['lead_time_days'] === null || $item['lead_time_days'] === '' ? null : (int) $item['lead_time_days'];
                    $coverage = $item['coverage_quantity'] === null || $item['coverage_quantity'] === '' ? '' : (string) $item['coverage_quantity'];
                    $searchKey = mb_strtolower(implode(' ', [
                        $name,
                        $code,
                        $spec,
                        (string) ($item['supplier_name'] ?? ''),
                        $brandName,
                        (string) ($item['material_details'] ?? ''),
                    ]));
                    // 行内编辑表单的取值来源：字段名 => 原值，JS 按这个回填模板。
                    $formValues = [
                        'supplier_material_id' => $id,
                        'supplier_id' => $supplierId,
                        'brand_id' => (string) ($item['brand_id'] ?? ''),
                        'supplier_material_name' => $name,
                        'supplier_material_code' => $code,
                        'lead_time_days' => (string) ($item['lead_time_days'] ?? ''),
                        'price_total' => $item['price_total'] === null ? '' : (string) $item['price_total'],
                        'currency_code' => $currency,
                        'coverage_quantity' => (string) ($item['coverage_quantity'] ?? ''),
                        'coverage_unit' => (string) ($item['coverage_unit'] ?? ''),
                        'specification' => (string) ($item['specification'] ?? ''),
                        'material_details' => (string) ($item['material_details'] ?? ''),
                    ];
                ?>
                <li class="sm-row"
                    data-sm-row
                    data-supplier-id="<?= $supplierId ?>"
                    data-search="<?= $escape($searchKey) ?>"
                    data-sm-item="<?= $escape(json_encode($formValues, JSON_UNESCAPED_UNICODE) ?: '{}') ?>">
                    <div class="sm-row__main">
                        <div class="sm-row__name">
                            <strong><?= $escape($name) ?></strong>
                            <span class="sm-row__meta muted">
                                <?= $escape($code !== '' ? $code : '无编号') ?>
                                <?php if ($spec !== ''): ?> · <?= $escape($spec) ?><?php endif; ?>
                                <?php if ($coverage !== ''): ?> · 覆盖 <?= $escape($coverage) ?> <?= $escape((string) ($item['coverage_unit'] ?? '')) ?><?php endif; ?>
                            </span>
                        </div>
                        <span class="sm-row__supplier"><?= $escape($supplierName[$supplierId] ?? (string) ($item['supplier_name'] ?? '—')) ?></span>
                        <span class="sm-row__brand">
                            <?php if ($brandName === ''): ?>
                                <span class="muted">无品牌</span>
                            <?php else: ?>
                                <span class="sm-chip"><?= $escape($brandName) ?></span>
                            <?php endif; ?>
                        </span>
                        <span class="sm-row__lead is-numeric">
                            <?= $leadTime === null ? '<span class="muted">—</span>' : $leadTime . ' 天' ?>
                        </span>
                        <span class="sm-row__price is-numeric">
                            <?php if ($price === null): ?>
                                <span class="muted">未填</span>
                            <?php else: ?>
                                <?= $escape(number_format($price, 2, '.', ',')) ?>
                                <span class="muted"><?= $escape($currency !== '' ? $currency : '—') ?></span>
                            <?php endif; ?>
                        </span>
                        <span class="sm-row__action">
                            <?php if ($canEdit): ?>
                                <details class="sm-edit">
                                    <summary class="button button-quiet">编辑</summary>
                                </details>
                            <?php else: ?>
                                <span class="muted">只读</span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php if ($canEdit): ?>
                        <div class="sm-edit-slot" data-sm-edit-slot hidden></div>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <p class="empty-state" data-sm-empty hidden>没有匹配的供应商材料，换个关键词或清空筛选。</p>
    <?php endif; ?>
</section>
<?php
$content = ob_get_clean();
require dirname(__DIR__, 3) . '/views/layout.php';