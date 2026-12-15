<?php
ob_start();
require __DIR__ . '/_nav.php';

/**
 * 共享辅材目录（V2.2 紧凑重排）
 *
 * 条目多、维护集中在少数人身上，所以页面只做三件事：快速录入、即时筛选、
 * 就地改一条。呈现层从宽表格改成紧凑行，弹窗新增/编辑仍沿用原实现
 * （data-dialog-open、data-list-search、data-list-filter 都由 app.js / auxiliaries.js 处理）。
 */
$unitCounts = [];
foreach ($auxiliaries as $auxiliaryRow) {
    $unitName = trim((string) ($auxiliaryRow['unit'] ?? ''));
    if ($unitName !== '') {
        $unitCounts[$unitName] = ($unitCounts[$unitName] ?? 0) + 1;
    }
}
arsort($unitCounts);
// 已有单位优先出现在候选里，再补一批常用单位，输入时不用反复敲。
$unitSuggestions = array_values(array_unique(array_merge(
    array_keys($unitCounts),
    ['kg', 'm', 'm2', 'm3', '个', '套', '卷', '桶', '袋', '张', '件', 't', 'L']
)));

$reopenAfterSave = isset($_GET['new']);
$reopenUnit = $reopenAfterSave ? trim((string) ($_GET['unit'] ?? '')) : '';
$auxCount = count($auxiliaries);
?>
<section class="page-heading aux-heading">
    <div>
        <p class="eyebrow">全局共享主数据</p>
        <h1>共享辅材目录</h1>
        <p class="muted">全项目共用同一批辅材条目；名称与单位在此统一维护，各项目在成本价里单独定价。已被组价、成本价或实际费用引用的条目不能删除。</p>
    </div>
</section>

<section class="panel aux-panel">
    <div class="toolbar aux-toolbar">
        <label class="search-field">
            <input type="search" placeholder="搜索名称、单位或说明（按 / 聚焦）"
                   data-list-search="auxiliaries-table" autocomplete="off" aria-label="搜索辅材">
        </label>
        <?php if (count($unitCounts) > 1): ?>
            <select data-list-filter="unit" aria-label="按单位筛选">
                <option value="">全部单位</option>
                <?php foreach ($unitCounts as $unitName => $unitItems): ?>
                    <option value="<?= $escape($unitName) ?>"><?= $escape($unitName) ?>（<?= (int) $unitItems ?>）</option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <span class="toolbar-count" data-list-count data-unit=" 项" aria-live="polite"><?= $auxCount ?> 项</span>
        <?php if ($canEdit): ?>
            <button class="button button-secondary aux-toolbar__add" type="button" data-dialog-open="auxiliary-create-dialog">＋ 新增辅材</button>
        <?php endif; ?>
    </div>

    <?php if ($auxCount === 0): ?>
        <p class="empty-state">
            目录还没有辅材。<?php if ($canEdit): ?>点「新增辅材」录入第一条；保存后可按「保存并继续录入」连续添加。<?php endif; ?>
        </p>
    <?php else: ?>
        <ul class="aux-list" id="auxiliaries-table">
            <?php foreach ($auxiliaries as $auxiliary):
                $auxId = (int) $auxiliary['aux_id'];
                $auxName = (string) ($auxiliary['aux_name'] ?? '');
                $auxUnit = trim((string) ($auxiliary['unit'] ?? ''));
                $auxDescription = trim((string) ($auxiliary['description'] ?? ''));
                $searchText = mb_strtolower($auxName . ' ' . $auxUnit . ' ' . $auxDescription, 'UTF-8');
            ?>
            <li class="aux-row"
                data-list-item
                data-search="<?= $escape($searchText) ?>"
                data-unit="<?= $escape($auxUnit) ?>">
                <div class="aux-row__main">
                    <strong class="aux-row__name"><?= $escape($auxName) ?></strong>
                    <span class="aux-chip"><?= $escape($auxUnit !== '' ? $auxUnit : '未填单位') ?></span>
                    <span class="aux-row__note">
                        <?php if ($auxDescription === ''): ?>
                            <span class="muted">未填说明</span>
                        <?php else: ?>
                            <?= $escape(mb_strimwidth($auxDescription, 0, 80, '…')) ?>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="aux-row__actions">
                    <?php if ($canEdit): ?>
                        <button class="button button-quiet button-small" type="button"
                                data-dialog-open="auxiliary-edit-<?= $auxId ?>">编辑</button>
                        <form method="post" action="" data-confirm="确定删除「<?= $escape($auxName) ?>」？已被组价、成本价或实际费用引用的辅材无法删除。">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="material.auxiliary.delete">
                            <input type="hidden" name="aux_id" value="<?= $auxId ?>">
                            <button class="button button-quiet button-small" type="submit">删除</button>
                        </form>
                    <?php else: ?>
                        <span class="muted">只读</span>
                    <?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <p class="empty-state" data-list-empty hidden>没有符合条件的辅材。</p>
    <?php endif; ?>
</section>

<?php if ($canEdit): ?>
    <datalist id="auxiliary-unit-options">
        <?php foreach ($unitSuggestions as $unitName): ?>
            <option value="<?= $escape($unitName) ?>"></option>
        <?php endforeach; ?>
    </datalist>

    <dialog class="edit-dialog" id="auxiliary-create-dialog" aria-labelledby="auxiliary-create-title"<?= $reopenAfterSave ? ' data-auto-open' : '' ?>>
        <div class="dialog-heading">
            <div>
                <p class="eyebrow">共享辅材</p>
                <h2 id="auxiliary-create-title">新增辅材</h2>
            </div>
            <button class="button button-quiet" type="button" data-dialog-close aria-label="关闭">关闭</button>
        </div>
        <form method="post" action="" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.auxiliary.save">
            <label>辅材名称
                <input name="aux_name" maxlength="255" required autofocus autocomplete="off">
            </label>
            <label>计量单位
                <input name="unit" maxlength="50" list="auxiliary-unit-options" value="<?= $escape($reopenUnit) ?>" required autocomplete="off">
            </label>
            <label class="field-wide">说明（可选）
                <textarea name="description" rows="2" maxlength="20000"></textarea>
            </label>
            <div class="field-wide dialog-actions">
                <button class="button button-primary" type="submit">保存</button>
                <button class="button button-secondary" type="submit" name="continue" value="1">保存并继续录入</button>
            </div>
        </form>
        <p class="muted">保存后可在 BOM 组价与实际费用中直接引用。回车＝保存；要连续登记同类辅材时点「保存并继续录入」，窗口会重新打开并沿用上一个单位。</p>
    </dialog>

    <?php foreach ($auxiliaries as $auxiliary): ?>
        <?php $auxId = (int) $auxiliary['aux_id']; ?>
        <dialog class="edit-dialog" id="auxiliary-edit-<?= $auxId ?>" aria-labelledby="auxiliary-edit-title-<?= $auxId ?>">
            <div class="dialog-heading">
                <div>
                    <p class="eyebrow">共享辅材</p>
                    <h2 id="auxiliary-edit-title-<?= $auxId ?>">编辑辅材</h2>
                </div>
                <button class="button button-quiet" type="button" data-dialog-close aria-label="关闭">关闭</button>
            </div>
            <form method="post" action="" class="form-grid">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="material.auxiliary.save">
                <input type="hidden" name="aux_id" value="<?= $auxId ?>">
                <label>辅材名称
                    <input name="aux_name" maxlength="255" value="<?= $escape((string) ($auxiliary['aux_name'] ?? '')) ?>" required autocomplete="off">
                </label>
                <label>计量单位
                    <input name="unit" maxlength="50" list="auxiliary-unit-options" value="<?= $escape((string) ($auxiliary['unit'] ?? '')) ?>" required autocomplete="off">
                </label>
                <label class="field-wide">说明（可选）
                    <textarea name="description" rows="2" maxlength="20000"><?= $escape((string) ($auxiliary['description'] ?? '')) ?></textarea>
                </label>
                <div class="field-wide dialog-actions"><button class="button button-primary" type="submit">保存更改</button></div>
            </form>
        </dialog>
    <?php endforeach; ?>
<?php endif; ?>
<?php
$content = ob_get_clean();
$pageScripts = [['module' => 'material.management', 'file' => 'auxiliaries.js', 'version' => $moduleAssetVersions['auxiliaries.js'] ?? '0']];
require dirname(__DIR__, 3) . '/views/layout.php';