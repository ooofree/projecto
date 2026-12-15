<?php
/**
 * 品牌目录（V2.2 重设计）
 *
 * 只重组呈现层：表单动作名、字段名、权限判断与后端 handler 全部沿用原实现；
 * 搜索、计数与展开编辑均为本页前端行为，不新增请求。
 */
ob_start();
require __DIR__ . '/_nav.php';

$usage = $brandUsage;
$usedBrands = 0;
$totalUsage = 0;
foreach ($brands as $brand) {
    $count = $usage[(int) $brand['brand_id']] ?? 0;
    if ($count > 0) {
        $usedBrands++;
        $totalUsage += $count;
    }
}
$initial = static function (string $name): string {
    $name = trim($name);
    return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
};
?>
<section class="page-heading brand-heading">
    <div>
        <p class="eyebrow">材料主数据 · 全局目录</p>
        <h1>品牌</h1>
        <p class="muted">全局品牌目录；供应商材料引用这里的品牌，删除前需先解除引用。</p>
    </div>
</section>

<section class="panel brand-panel">
    <div class="toolbar brand-toolbar">
        <label class="search-field">
            <input type="search" data-brand-search placeholder="搜索品牌名称或链接" autocomplete="off" aria-label="搜索品牌">
        </label>
        <span class="brand-summary" data-brand-summary>
            <?= count($brands) ?> 个品牌 · <?= $usedBrands ?> 个已被引用 · <?= $totalUsage ?> 条供应商材料
        </span>
        <?php if ($canEdit): ?>
            <button type="button" class="button button-secondary brand-toolbar__add" data-brand-create>＋ 新增品牌</button>
        <?php endif; ?>
    </div>

    <?php if ($canEdit): ?>
        <form method="post" class="brand-create" data-brand-create-form hidden>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.brand.save">
            <p class="brand-create__title">新增品牌</p>
            <div class="brand-form-grid">
                <label>品牌名称<input name="brand_name" maxlength="255" required autocomplete="off"></label>
                <label>外部链接<input type="url" name="external_link" maxlength="2048" placeholder="https://"></label>
            </div>
            <div class="brand-create__actions">
                <button class="button button-primary" type="submit">保存品牌</button>
                <button class="button button-quiet" type="button" data-brand-create-cancel>取消</button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($brands === []): ?>
        <p class="empty-state">暂无品牌。<?= $canEdit ? '点击「新增品牌」建立第一条记录。' : '' ?></p>
    <?php else: ?>
        <ul class="brand-list" data-brand-list>
            <?php foreach ($brands as $index => $brand):
                $brandId = (int) $brand['brand_id'];
                $brandName = (string) ($brand['brand_name'] ?? '');
                $link = trim((string) ($brand['external_link'] ?? ''));
                $linkLabel = $link === '' ? '' : rtrim((string) preg_replace('#^https?://#i', '', $link), '/');
                $refCount = $usage[$brandId] ?? 0;
                $searchKey = mb_strtolower($brandName . ' ' . $link);
            ?>
            <li class="brand-row"
                data-brand-row
                data-search="<?= $escape($searchKey) ?>"
                data-tone="<?= ($index % 5) + 1 ?>">
                <div class="brand-row__main">
                    <span class="brand-mark" aria-hidden="true"><?= $escape($initial($brandName)) ?></span>
                    <div class="brand-row__id">
                        <h3>
                            <button type="button" class="brand-name-btn"
                                    data-brand-detail="<?= $brandId ?>"
                                    aria-haspopup="dialog"
                                    title="查看品牌详情"><?= $escape($brandName) ?></button>
                        </h3>
                        <?php if ($linkLabel === ''): ?>
                            <p class="brand-row__link muted">未填外链</p>
                        <?php else: ?>
                            <p class="brand-row__link">
                                <a href="<?= $escape($link) ?>" target="_blank" rel="noopener"><?= $escape($linkLabel) ?></a>
                            </p>
                        <?php endif; ?>
                    </div>
                    <span class="status-badge <?= $refCount > 0 ? 'is-blue' : 'is-neutral' ?>">
                        <?= $refCount > 0 ? $refCount . ' 条引用' : '未引用' ?>
                    </span>
                </div>

                <?php if ($canEdit || $canDelete): ?>
                    <div class="brand-row__actions">
                        <?php if ($canEdit): ?>
                            <details class="brand-edit">
                                <summary class="button button-quiet">编辑</summary>
                                <form method="post" class="brand-form-grid brand-edit__form">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="material.brand.save">
                                    <input type="hidden" name="brand_id" value="<?= $brandId ?>">
                                    <label>品牌名称<input name="brand_name" maxlength="255" value="<?= $escape($brandName) ?>" required></label>
                                    <label>外部链接<input type="url" name="external_link" maxlength="2048" value="<?= $escape($link) ?>" placeholder="https://"></label>
                                    <div class="brand-edit__actions">
                                        <button class="button button-primary" type="submit">保存</button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>
                        <?php if ($canDelete): ?>
                            <form method="post" class="inline-form brand-row__delete">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                <input type="hidden" name="action" value="material.brand.delete">
                                <input type="hidden" name="brand_id" value="<?= $brandId ?>">
                                <button class="button button-quiet" type="submit"<?= $refCount > 0 ? ' disabled title="该品牌已被供应商材料引用，解除引用后才能删除"' : '' ?>>删除未引用品牌</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <p class="empty-state" data-brand-empty hidden>没有匹配的品牌，换个关键词试试。</p>
    <?php endif; ?>
</section>

<!-- 品牌详情抽屉：外壳沿用材料抽屉的通用 .material-drawer 结构，内容由 brands.js 注入。 -->
<div class="material-drawer brand-drawer" id="brand-drawer" hidden>
    <div class="material-drawer__backdrop" data-brand-drawer-close></div>
    <aside class="material-drawer__panel" role="dialog" aria-modal="true"
           aria-label="品牌详情" tabindex="-1">
        <div class="material-drawer__toolbar">
            <span class="material-drawer__eyebrow">品牌详情</span>
            <button type="button" class="material-drawer__close" data-brand-drawer-close>关闭 ✕</button>
        </div>
        <div class="material-drawer__body" data-brand-drawer-body>
            <p class="drawer-empty">加载中…</p>
        </div>
    </aside>
</div>
<?php
$content = ob_get_clean();
require dirname(__DIR__, 3) . '/views/layout.php';