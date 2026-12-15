<?php
/**
 * 供应商目录（V2.2 重设计）
 *
 * 只重新组织呈现层：表单动作名、字段名、权限判断与后端 handler 全部沿用原实现，
 * 搜索与国家筛选完全在前端本地完成，不改变服务端查询与路由。
 */
ob_start();
require __DIR__ . '/_nav.php';

$materialCounts = [];
$brandIdsBySupplier = [];
foreach ($supplierMaterials as $row) {
    $supplierId = (int) ($row['supplier_id'] ?? 0);
    $materialCounts[$supplierId] = ($materialCounts[$supplierId] ?? 0) + 1;
    if (!empty($row['brand_id'])) {
        $brandIdsBySupplier[$supplierId][(int) $row['brand_id']] = true;
    }
}
$brandCounts = [];
foreach ($brandIdsBySupplier as $supplierId => $brands) {
    $brandCounts[$supplierId] = count($brands);
}

// 未登记国家的存量供应商按默认中国呈现；保存时会写入具体代码。
$countryOptions = \ProjectO\CountryCatalog::options();
$defaultCountry = \ProjectO\CountryCatalog::DEFAULT_CODE;

$countries = [];
foreach ($suppliers as $supplier) {
    $code = strtoupper(trim((string) ($supplier['country_code'] ?? '')));
    $countries[$code !== '' ? $code : $defaultCountry] = true;
}
ksort($countries);

$totalMaterials = count($supplierMaterials);
$withContact = 0;
$completeCount = 0;
foreach ($suppliers as $supplier) {
    $hasContact = trim((string) ($supplier['contact_person'] ?? '')) !== ''
        || trim((string) ($supplier['phone_number'] ?? '')) !== '';
    if ($hasContact) {
        $withContact++;
    }
    if ($hasContact && trim((string) ($supplier['address'] ?? '')) !== '') {
        $completeCount++;
    }
}
$initial = static function (string $name): string {
    $name = trim($name);
    return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
};
?>
<section class="page-heading supplier-heading">
    <div>
        <p class="eyebrow">供应链主数据 · 全局目录</p>
        <h1>供应商</h1>
        <p class="muted">跨项目共享的供应商档案；供应商材料与报价在各自页面维护。</p>
    </div>
</section>

<section class="supplier-stats" aria-label="供应商概览">
    <article class="supplier-stat">
        <p class="supplier-stat__label">供应商</p>
        <p class="supplier-stat__value"><?= count($suppliers) ?><span>家</span></p>
        <p class="supplier-stat__foot"><?= $withContact ?> 家已登记联系方式</p>
    </article>
    <article class="supplier-stat">
        <p class="supplier-stat__label">档案完整度</p>
        <p class="supplier-stat__value"><?= count($suppliers) === 0 ? 0 : (int) round($completeCount / count($suppliers) * 100) ?><span>%</span></p>
        <p class="supplier-stat__foot"><?= $completeCount ?> 家联系人与地址齐全</p>
    </article>
    <article class="supplier-stat">
        <p class="supplier-stat__label">供应商材料</p>
        <p class="supplier-stat__value"><?= $totalMaterials ?><span>条</span></p>
        <p class="supplier-stat__foot"><a href="?page=supplier-materials">进入供应商材料 →</a></p>
    </article>
    <article class="supplier-stat">
        <p class="supplier-stat__label">品牌</p>
        <p class="supplier-stat__value"><?= count($brands) ?><span>个</span></p>
        <p class="supplier-stat__foot"><a href="?page=brands">进入品牌管理 →</a></p>
    </article>
</section>

<section class="panel supplier-panel" data-country-catalog="<?= $escape(json_encode($countryOptions, JSON_UNESCAPED_UNICODE) ?: '{}') ?>">
    <div class="toolbar supplier-toolbar">
        <label class="search-field">
            <input type="search" data-supplier-search placeholder="搜索供应商 / 主营业务 / 联系人 / 电话" autocomplete="off" aria-label="搜索供应商">
        </label>
        <select data-supplier-country aria-label="按国家筛选">
            <option value="">全部国家 / 地区</option>
            <?php foreach (array_keys($countries) as $code): ?>
                <option value="<?= $escape($code) ?>"><?= $escape(\ProjectO\CountryCatalog::label($code)) ?></option>
            <?php endforeach; ?>
        </select>
        <span class="toolbar-count" data-supplier-count><?= count($suppliers) ?> 家</span>
        <?php if ($canEdit): ?>
            <button type="button" class="button button-secondary supplier-toolbar__add" data-supplier-create>＋ 新增供应商</button>
        <?php endif; ?>
    </div>

    <?php if ($canEdit): ?>
        <form method="post" class="supplier-create" data-supplier-create-form hidden>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.supplier.save">
            <p class="supplier-create__title">新增供应商</p>
            <div class="supplier-form-grid">
                <label>供应商名称<input name="supplier_name" maxlength="255" required></label>
                <label>主营业务<input name="main_business" maxlength="255" placeholder="如：石材 · 板材 · 木饰面"></label>
                <label>联系人<input name="contact_person" maxlength="255"></label>
                <label>电话<input name="phone_number" maxlength="100"></label>
                <label>国家 / 地区
                    <select name="country_code">
                        <?php foreach ($countryOptions as $code => $countryName): ?>
                            <option value="<?= $escape($code) ?>"<?= $code === $defaultCountry ? ' selected' : '' ?>><?= $escape($countryName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field-wide">网站<input type="url" name="website_url" maxlength="2048" placeholder="https://"></label>
                <label class="field-wide">地址<textarea name="address" rows="2" maxlength="20000"></textarea></label>
            </div>
            <div class="supplier-create__actions">
                <button class="button button-primary" type="submit">保存供应商</button>
                <button class="button button-quiet" type="button" data-supplier-create-cancel>取消</button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($suppliers === []): ?>
        <p class="empty-state">暂无供应商。<?= $canEdit ? '点击「新增供应商」建立第一条档案。' : '' ?></p>
    <?php else: ?>
        <div class="supplier-grid" data-supplier-grid>
            <?php foreach ($suppliers as $index => $supplier):
                $supplierId = (int) $supplier['supplier_id'];
                $name = (string) ($supplier['supplier_name'] ?? '');
                $mainBusiness = trim((string) ($supplier['main_business'] ?? ''));
                $country = strtoupper(trim((string) ($supplier['country_code'] ?? '')));
                if ($country === '') {
                    $country = $defaultCountry;
                }
                $countryLabel = \ProjectO\CountryCatalog::label($country);
                $contact = trim((string) ($supplier['contact_person'] ?? ''));
                $phone = trim((string) ($supplier['phone_number'] ?? ''));
                $website = trim((string) ($supplier['website_url'] ?? ''));
                $address = trim((string) ($supplier['address'] ?? ''));
                $materialCount = $materialCounts[$supplierId] ?? 0;
                $brandCount = $brandCounts[$supplierId] ?? 0;
                $searchKey = mb_strtolower($name . ' ' . $mainBusiness . ' ' . $contact . ' ' . $phone . ' ' . $address . ' ' . $country . ' ' . $countryLabel . ' ' . $website);
            ?>
            <article class="supplier-card"
                     data-supplier-card
                     data-country="<?= $escape($country) ?>"
                     data-search="<?= $escape($searchKey) ?>"
                     data-tone="<?= ($index % 5) + 1 ?>">
                <header class="supplier-card__head">
                    <span class="supplier-avatar" aria-hidden="true"><?= $escape($initial($name)) ?></span>
                    <div class="supplier-card__id">
                        <h3><?= $escape($name) ?></h3>
                        <p class="supplier-card__sub">
                            <?php if ($countryLabel !== ''): ?><span class="supplier-tag" title="<?= $escape($country) ?>"><?= $escape($countryLabel) ?></span><?php endif; ?>
                            <?php if ($contact !== ''): ?><span><?= $escape($contact) ?></span><?php endif; ?>
                            <?php if ($countryLabel === '' && $contact === ''): ?><span class="muted">未填写联系人</span><?php endif; ?>
                        </p>
                    </div>
                    <span class="status-badge is-neutral"><?= $materialCount ?> 条材料</span>
                </header>

                <dl class="supplier-card__meta">
                    <div class="supplier-card__meta-wide">
                        <dt>主营业务</dt>
                        <dd><?= $mainBusiness === '' ? '<span class="muted">未填写</span>' : nl2br($escape($mainBusiness)) ?></dd>
                    </div>
                    <div>
                        <dt>电话</dt>
                        <dd><?= $phone === '' ? '<span class="muted">未填写</span>' : '<a href="tel:' . $escape($phone) . '">' . $escape($phone) . '</a>' ?></dd>
                    </div>
                    <div>
                        <dt>网站</dt>
                        <dd><?php if ($website === ''): ?><span class="muted">未填写</span><?php else: ?><a href="<?= $escape($website) ?>" target="_blank" rel="noopener"><?= $escape((string) preg_replace('#^https?://#i', '', $website)) ?></a><?php endif; ?></dd>
                    </div>
                    <div>
                        <dt>品牌</dt>
                        <dd><?= $brandCount === 0 ? '<span class="muted">无关联品牌</span>' : $brandCount . ' 个' ?></dd>
                    </div>
                    <div class="supplier-card__meta-wide">
                        <dt>地址</dt>
                        <dd><?= $address === '' ? '<span class="muted">未填写</span>' : nl2br($escape($address)) ?></dd>
                    </div>
                </dl>

                <footer class="supplier-card__actions">
                    <?php if ($canEdit): ?>
                        <details class="supplier-edit">
                            <summary class="button button-quiet">编辑档案</summary>
                            <form method="post" class="supplier-form-grid supplier-edit__form">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                <input type="hidden" name="action" value="material.supplier.save">
                                <input type="hidden" name="supplier_id" value="<?= $supplierId ?>">
                                <label>供应商名称<input name="supplier_name" maxlength="255" value="<?= $escape($name) ?>" required></label>
                                <label>主营业务<input name="main_business" maxlength="255" value="<?= $escape($mainBusiness) ?>" placeholder="如：石材 · 板材 · 木饰面"></label>
                                <label>联系人<input name="contact_person" maxlength="255" value="<?= $escape($contact) ?>"></label>
                                <label>电话<input name="phone_number" maxlength="100" value="<?= $escape($phone) ?>"></label>
                                <label>国家 / 地区
                                    <select name="country_code" data-country-select data-selected="<?= $escape($country) ?>">
                                        <option value="<?= $escape($country) ?>" selected><?= $escape($countryLabel) ?></option>
                                    </select>
                                </label>
                                <label class="field-wide">网站<input type="url" name="website_url" maxlength="2048" value="<?= $escape($website) ?>"></label>
                                <label class="field-wide">地址<textarea name="address" rows="2" maxlength="20000"><?= $escape($address) ?></textarea></label>
                                <div class="field-wide supplier-edit__actions">
                                    <button class="button button-primary" type="submit">保存供应商</button>
                                </div>
                            </form>
                        </details>
                    <?php else: ?>
                        <span class="muted">只读</span>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <form method="post" class="inline-form supplier-card__delete">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="material.supplier.delete">
                            <input type="hidden" name="supplier_id" value="<?= $supplierId ?>">
                            <button class="button button-quiet" type="submit">删除无关联供应商</button>
                        </form>
                    <?php endif; ?>
                </footer>
            </article>
            <?php endforeach; ?>
        </div>
        <p class="empty-state" data-supplier-empty hidden>没有匹配的供应商，换个关键词或清空筛选。</p>
    <?php endif; ?>
</section>
<?php
$content = ob_get_clean();
require dirname(__DIR__, 3) . '/views/layout.php';