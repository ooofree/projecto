<?php
/**
 * 材料报价（V2.2 重设计 · 按材料比价）
 *
 * 保留原项目的比价口径：同一材料一条分组，组内按供应商列报价，横向直接比价；
 * 差异只在于录入与修改——新增可带入当前材料，编辑在该行下方原地展开。
 * 动作名、字段名、权限判断与后端 handler 全部沿用原实现。
 */
ob_start();
require __DIR__ . '/_nav.php';

$today = \ProjectO\Support::nowLocal('Y-m-d');
$quotations = $data['quotations'];
$materials = $data['materials'];

$defaultByMaterial = [];
$materialUnits = [];
foreach ($materials as $material) {
    $materialId = (int) $material['material_id'];
    $materialUnits[$materialId] = (string) ($material['unit'] ?? '');
    if ($material['default_quotation_id'] !== null) {
        $defaultByMaterial[$materialId] = (int) $material['default_quotation_id'];
    }
}

// 按材料分组，组内按日期从新到旧（服务端已排好序，这里只做归集）。
$groups = [];
foreach ($quotations as $quote) {
    $groups[(int) $quote['material_id']][] = $quote;
}
$defaultCount = 0;
foreach ($groups as $materialId => $groupQuotes) {
    foreach ($groupQuotes as $quote) {
        if (($defaultByMaterial[$materialId] ?? 0) === (int) $quote['quotation_id']) {
            $defaultCount++;
            break;
        }
    }
}
$quoteCount = count($quotations);
?>
<section class="page-heading quote-heading">
    <div>
        <p class="eyebrow">项目供应商报价</p>
        <h1>材料报价</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?>。同一种材料的各家报价排在同一组里横向比价，按币种分别比较，不做汇率、税费折算；默认报价由人工指定。
        </p>
    </div>
</section>

<section class="panel quote-panel"
         data-quote-currency="<?= $escape($defaultCurrency) ?>"
         data-quote-date="<?= $escape($today) ?>">
    <template data-sm-form-meta>
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.quotation.save">
    </template>

    <template id="quote-form-template" data-quote-form-template>
        <label class="quote-field quote-field--wide">内部材料
            <select name="material_id" required>
                <?php foreach ($materials as $material): ?>
                    <option value="<?= (int) $material['material_id'] ?>">
                        <?= $escape(($material['material_code'] !== '' ? $material['material_code'] . ' · ' : '') . $material['material_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="quote-field quote-field--wide">供应商材料
            <select name="supplier_material_id" required>
                <?php foreach ($data['supplierMaterials'] as $item): ?>
                    <option value="<?= (int) $item['supplier_material_id'] ?>">
                        <?= $escape($item['supplier_name'] . ' · ' . $item['supplier_material_name'] . ' [' . $item['supplier_material_code'] . ']') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="quote-field">报价口径
            <select name="price_basis">
                <option value="tax_included">含税价</option>
                <option value="tax_excluded">不含税价</option>
            </select>
        </label>
        <label class="quote-field">报价单价
            <input type="number" name="purchase_unit_price" min="0" step="0.0001" inputmode="decimal" required placeholder="0.00">
        </label>
        <label class="quote-field">币种
            <select name="currency_code" required>
                <?php foreach ($currencies as $code => $name): ?>
                    <option value="<?= $escape($code) ?>" <?= $code === $defaultCurrency ? 'selected' : '' ?>>
                        <?= $escape($name) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="quote-field">报价日期
            <input type="date" name="quotation_date" value="<?= $escape($today) ?>" required>
        </label>
        <label class="quote-field">最小起订量
            <input type="number" name="min_order_quantity" min="0" step="0.0001" inputmode="decimal">
        </label>
        <label class="quote-field">确认税率
            <input type="number" name="confirmed_tax_rate" min="0" max="100" step="0.01" inputmode="decimal" value="0">
            <span class="muted">%，只用于把含税价折成不含税价</span>
        </label>
    </template>

    <div class="toolbar quote-toolbar">
        <label class="search-field">
            <input type="search" data-quote-search autocomplete="off"
                   placeholder="搜索材料 / 供应商 / 报价日期" aria-label="搜索报价">
        </label>
        <span class="quote-summary" data-quote-summary>
            <?= $quoteCount ?> 条报价 · <?= count($groups) ?> 个材料<?= $defaultCount > 0 ? ' · ' . $defaultCount . ' 个已定默认' : ' · 尚未指定默认' ?>
        </span>
        <?php if ($canEdit && $materials !== [] && $data['supplierMaterials'] !== []): ?>
            <button type="button" class="button button-secondary quote-toolbar__add" data-quote-create>＋ 新增报价</button>
        <?php endif; ?>
    </div>

    <p class="muted quote-basis-hint">
        报价按供应商口径录入（含税价或不含税价），系统按税率自动折出「不含税单价」；
        BOM 成本、招标清单比价、实际消耗比价一律按不含税口径，不再叠加任何税。
    </p>

    <?php if (!$canEdit): ?>
        <p class="empty-state">当前账号仅有查看权限。</p>
    <?php elseif ($materials === [] || $data['supplierMaterials'] === []): ?>
        <p class="empty-state">请先在「材料管理」和「供应商材料」里建立记录，再录入报价。</p>
    <?php endif; ?>

    <?php if ($canEdit): ?>
        <div class="quote-create-slot" data-quote-create-slot hidden></div>
    <?php endif; ?>

    <?php if ($quotations === []): ?>
        <p class="empty-state">
            该项目还没有报价。<?= $canEdit ? '点击「新增报价」开始录入。' : '' ?>
        </p>
    <?php else: ?>
        <div class="quote-groups" data-quote-groups>
            <?php foreach ($groups as $materialId => $groupQuotes):
                $firstQuote = $groupQuotes[0];
                $unit = $materialUnits[$materialId] ?? '';
                $defaultQuotationId = $defaultByMaterial[$materialId] ?? 0;
                $groupSearch = mb_strtolower(implode(' ', [
                    (string) ($firstQuote['material_name'] ?? ''),
                    (string) ($firstQuote['material_code'] ?? ''),
                ]));
                $groupIndex = ($groupIndex ?? 0) + 1;
                // 同组同币种时才给价差区间，避免跨币种混算；一律比不含税价，
                // 否则含税价与不含税价混在一起比价会失真。
                $rangeLabel = '';
                $currencies = array_values(array_unique(array_map(
                    static fn (array $row): string => (string) ($row['currency_code'] ?? ''),
                    $groupQuotes
                )));
                if (count($groupQuotes) > 1 && count($currencies) === 1) {
                    $prices = array_map(
                        static fn (array $row): float => (float) ($row['price_ex_tax'] ?? $row['purchase_unit_price']),
                        $groupQuotes
                    );
                    $minPrice = min($prices);
                    $maxPrice = max($prices);
                    if ($maxPrice > $minPrice) {
                        $rangeLabel = number_format($minPrice, 2) . ' – ' . number_format($maxPrice, 2) . ' ' . $currencies[0];
                    }
                }
            ?>
            <article class="quote-group"
                     data-quote-group
                     data-search="<?= $escape($groupSearch) ?>">
                <header class="quote-group__head">
                    <span class="quote-group__index" aria-hidden="true"><?= $groupIndex ?></span>
                    <div class="quote-group__id">
                        <p class="eyebrow"><?= $escape(($firstQuote['material_code'] ?? '') !== '' ? $firstQuote['material_code'] : '无编码') ?></p>
                        <h3><?= $escape($firstQuote['material_name']) ?></h3>
                    </div>
                    <?php if ($unit !== ''): ?><span class="aux-chip"><?= $escape($unit) ?></span><?php endif; ?>
                    <span class="status-badge is-neutral"><?= count($groupQuotes) ?> 家报价</span>
                    <?php if ($rangeLabel !== ''): ?>
                        <span class="aux-chip quote-group__range">不含税价差 <?= $escape($rangeLabel) ?></span>
                    <?php endif; ?>
                    <?php if ($defaultQuotationId === 0): ?>
                        <span class="status-badge is-warning">未定默认</span>
                    <?php else: ?>
                        <span class="status-badge is-blue">已定默认</span>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <button type="button" class="button button-quiet button-small quote-group__add"
                                data-quote-add-for="<?= $materialId ?>"
                                aria-label="为该材料新增一条报价">＋<span class="quote-group__add-label"> 为该材料加报价</span></button>
                    <?php endif; ?>
                </header>

                <div class="table-wrap">
                    <table class="quote-table">
                        <thead>
                        <tr>
                            <th scope="col">供应商</th>
                            <th scope="col">供应商材料</th>
                            <th scope="col" class="quote-col--soft">报价日期</th>
                            <th scope="col" class="is-numeric">报价单价</th>
                            <th scope="col" class="is-numeric quote-col--soft">MOQ</th>
                            <th scope="col" class="is-numeric quote-col--optional">税率</th>
                            <th scope="col" class="is-numeric">不含税单价</th>
                            <th scope="col" class="is-numeric quote-col--optional">版本</th>
                            <th scope="col">默认</th>
                            <th scope="col" class="actions quote-col--action">操作</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($groupQuotes as $quote):
                            $quoteId = (int) $quote['quotation_id'];
                            $isDefault = $defaultQuotationId === $quoteId;
                            $currency = (string) ($quote['currency_code'] ?? '');
                            $moq = $quote['min_order_quantity'] === null || $quote['min_order_quantity'] === '' ? null : (string) $quote['min_order_quantity'];
                            $taxPercent = number_format((float) $quote['confirmed_tax_rate'] * 100, 2, '.', '');
                            $basis = (string) ($quote['price_basis'] ?? 'tax_included');
                            $basisLabel = $basis === 'tax_excluded' ? '不含税' : '含税';
                            $priceExTax = $quote['price_ex_tax'] ?? null;
                            if ($priceExTax === null || $priceExTax === '') {
                                $priceExTax = (float) $quote['purchase_unit_price'] / (1 + (float) $quote['confirmed_tax_rate']);
                            }
                            $rowSearch = mb_strtolower(implode(' ', [
                                (string) ($quote['supplier_name'] ?? ''),
                                (string) ($quote['supplier_material_name'] ?? ''),
                                (string) ($quote['supplier_material_code'] ?? ''),
                                (string) ($quote['quotation_date'] ?? ''),
                            ]));
                            $formValues = [
                                'quotation_id' => $quoteId,
                                'version' => (int) $quote['version'],
                                'material_id' => (int) $quote['material_id'],
                                'supplier_material_id' => (int) $quote['supplier_material_id'],
                                'purchase_unit_price' => (string) $quote['purchase_unit_price'],
                                'price_basis' => $basis,
                                'currency_code' => $currency,
                                'quotation_date' => (string) $quote['quotation_date'],
                                'min_order_quantity' => (string) ($quote['min_order_quantity'] ?? ''),
                                'confirmed_tax_rate' => $taxPercent,
                            ];
                        ?>
                        <tr class="quote-row"
                            data-quote-row
                            data-search="<?= $escape($rowSearch) ?>"
                            data-quote-item="<?= $escape(json_encode($formValues, JSON_UNESCAPED_UNICODE) ?: '{}') ?>">
                            <td class="quote-row__supplier" data-label="供应商">
                                <?= $escape($quote['supplier_name']) ?>
                                <?php if ($isDefault): ?><span class="quote-row__flag">当前默认</span><?php endif; ?>
                            </td>
                            <td class="quote-row__material" data-label="供应商材料">
                                <?= $escape($quote['supplier_material_name']) ?>
                                <?php if (($quote['supplier_material_code'] ?? '') !== ''): ?>
                                    <span class="muted">[<?= $escape($quote['supplier_material_code']) ?>]</span>
                                <?php endif; ?>
                            </td>
                            <td class="quote-row__date quote-col--soft" data-label="报价日期"><?= $escape($quote['quotation_date']) ?></td>
                            <td class="is-numeric quote-row__price" data-label="报价单价">
                                <?= $escape(number_format((float) $quote['purchase_unit_price'], 2, '.', ',')) ?>
                                <span class="muted"><?= $escape($currency) ?></span>
                                <span class="muted">（<?= $escape($basisLabel) ?>）</span>
                            </td>
                            <td class="is-numeric quote-col--soft" data-label="MOQ"><?= $moq === null ? '<span class="muted">—</span>' : $escape($moq) ?></td>
                            <td class="is-numeric quote-col--optional" data-label="税率"><?= $escape($taxPercent) ?>%</td>
                            <td class="is-numeric quote-row__price-extax" data-label="不含税单价">
                                <?= $escape(number_format((float) $priceExTax, 2, '.', ',')) ?>
                            </td>
                            <td class="is-numeric quote-col--optional" data-label="版本">v<?= (int) $quote['version'] ?></td>
                            <td data-label="默认">
                                <?php if ($isDefault): ?>
                                    <span class="status-badge is-blue">默认</span>
                                <?php elseif ($canEdit): ?>
                                    <form method="post" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                        <input type="hidden" name="action" value="material.quotation.default">
                                        <input type="hidden" name="material_id" value="<?= $materialId ?>">
                                        <input type="hidden" name="quotation_id" value="<?= $quoteId ?>">
                                        <button class="button button-quiet button-small" type="submit">设为默认</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="actions quote-row__action quote-col--action" data-label="">
                                <?php if ($canEdit): ?>
                                    <details class="quote-edit">
                                        <summary class="button button-quiet button-small">编辑</summary>
                                    </details>
                                <?php else: ?>
                                    <span class="muted">只读</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($canEdit): ?>
                    <div class="quote-edit-slot" data-quote-edit-slot hidden></div>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
        <p class="empty-state" data-quote-empty hidden>没有匹配的报价，换个关键词试试。</p>
    <?php endif; ?>
</section>
<?php
$content = ob_get_clean();
$pageScripts = [['module' => 'material.management', 'file' => 'quotations.js', 'version' => '1']];
require dirname(__DIR__, 3) . '/views/layout.php';