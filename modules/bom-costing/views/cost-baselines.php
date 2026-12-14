<?php
ob_start();
require __DIR__ . '/_nav.php';

$statusLabels = ['active' => '生效', 'paused' => '暂停'];
$catalogTypeLabels = ['processing' => '加工', 'mechanical' => '机械', 'labor' => '人工'];
$auxBaselines = array_values(array_filter($baselines, static fn (array $row): bool => $row['shared_aux_id'] !== null));
$catalogBaselines = array_values(array_filter($baselines, static fn (array $row): bool => $row['catalog_id'] !== null));
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">全局共享数据</p>
        <h1>共享成本基准价</h1>
        <p class="muted">辅材、加工、机械、人工只保留一条当前基准价；项目覆盖价仍在项目成本价页维护并优先取用。</p>
    </div>
</section>

<section class="panel">
    <div class="panel-heading"><h2>共享辅材目录（<?= count($sharedAuxiliaryCatalog) ?>）</h2></div>
    <?php if ($sharedAuxiliaryCatalog === []): ?>
        <p class="empty-state">暂无共享辅材目录。</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>名称</th><th>单位</th><th>说明</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($sharedAuxiliaryCatalog as $item): ?>
                    <tr>
                        <td><strong><?= $escape($item['name']) ?></strong></td>
                        <td><?= $escape($item['unit']) ?></td>
                        <td><?= $escape($item['description'] ?? '—') ?></td>
                        <td>
                            <div class="row-actions">
                                <button class="button button-secondary" type="button" data-dialog-open="shared-aux-edit-<?= (int) $item['shared_aux_id'] ?>">编辑</button>
                                <form method="post" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="cost.shared-aux.delete">
                                    <input type="hidden" name="shared_aux_id" value="<?= (int) $item['shared_aux_id'] ?>">
                                    <button class="button button-quiet" type="submit">删除</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <details class="entry-disclosure">
        <summary>新增共享辅材</summary>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="cost.shared-aux.save">
            <label>名称<input name="name" maxlength="255" required></label>
            <label>单位<input name="unit" maxlength="50" required></label>
            <label class="field-wide">说明<textarea name="description" rows="2"></textarea></label>
            <div class="field-wide"><button class="button button-primary" type="submit">保存共享辅材</button></div>
        </form>
    </details>
</section>

<?php foreach ($sharedAuxiliaryCatalog as $item): ?>
    <dialog class="edit-dialog" id="shared-aux-edit-<?= (int) $item['shared_aux_id'] ?>" aria-labelledby="shared-aux-edit-title-<?= (int) $item['shared_aux_id'] ?>">
        <div class="dialog-heading">
            <div><p class="eyebrow">共享辅材目录</p><h2 id="shared-aux-edit-title-<?= (int) $item['shared_aux_id'] ?>">编辑共享辅材</h2></div>
            <button class="button button-quiet" type="button" data-dialog-close aria-label="关闭">关闭</button>
        </div>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="cost.shared-aux.save">
            <input type="hidden" name="shared_aux_id" value="<?= (int) $item['shared_aux_id'] ?>">
            <label>名称<input name="name" maxlength="255" value="<?= $escape($item['name']) ?>" required></label>
            <label>单位<input name="unit" maxlength="50" value="<?= $escape($item['unit']) ?>" required></label>
            <label class="field-wide">说明<textarea name="description" rows="2"><?= $escape($item['description'] ?? '') ?></textarea></label>
            <div class="field-wide dialog-actions"><button class="button button-primary" type="submit">保存更改</button></div>
        </form>
    </dialog>
<?php endforeach; ?>

<section class="panel">
    <div class="panel-heading"><h2>辅材基准价（<?= count($auxBaselines) ?>）</h2></div>
    <?php if ($auxBaselines !== []): ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>共享辅材</th><th>单位</th><th>单价</th><th>计价单位</th><th>币种</th><th>生效区间</th><th>状态</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($auxBaselines as $baseline): ?>
                    <tr>
                        <td><strong><?= $escape($baseline['shared_aux_name']) ?></strong></td>
                        <td><?= $escape($baseline['shared_aux_unit']) ?></td>
                        <td><?= $escape((string) $baseline['unit_price']) ?></td>
                        <td><?= $escape($baseline['pricing_unit']) ?></td>
                        <td><?= $escape($baseline['currency_code']) ?></td>
                        <td><?= $escape(($baseline['valid_from'] ?? '—') . ' ~ ' . ($baseline['valid_to'] ?? '—')) ?></td>
                        <td><span class="badge"><?= $escape($statusLabels[$baseline['status']] ?? $baseline['status']) ?></span></td>
                        <td>
                            <form method="post" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                <input type="hidden" name="action" value="cost.baseline.delete">
                                <input type="hidden" name="baseline_id" value="<?= (int) $baseline['baseline_id'] ?>">
                                <button class="button button-quiet" type="submit">删除</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="empty-state">暂无辅材基准价。</p>
    <?php endif; ?>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="cost.baseline.save">
        <label>共享辅材
            <select name="shared_aux_id" required>
                <option value="">请选择共享辅材</option>
                <?php foreach ($sharedAuxiliaryCatalog as $item): ?>
                    <option value="<?= (int) $item['shared_aux_id'] ?>"><?= $escape($item['name'] . ' (' . $item['unit'] . ')') ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>单价<input type="number" name="unit_price" min="0.0001" step="0.0001" required></label>
        <label>计价单位<input name="pricing_unit" maxlength="50" required></label>
        <label>币种<select name="currency_code"><?php foreach ($currencies as $code => $name): ?><option value="<?= $escape($code) ?>"<?= $code === $defaultCurrency ? ' selected' : '' ?>><?= $escape($code) ?></option><?php endforeach; ?></select></label>
        <label>状态<select name="status"><option value="active">生效</option><option value="paused">暂停</option></select></label>
        <label>生效日期<input type="date" name="valid_from"></label>
        <label>失效日期<input type="date" name="valid_to"></label>
        <div class="field-wide"><button class="button button-primary" type="submit">保存辅材基准价</button></div>
    </form>
</section>

<section class="panel">
    <div class="panel-heading"><h2>资源目录基准价（<?= count($catalogBaselines) ?>）</h2></div>
    <?php if ($catalogBaselines !== []): ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>类型</th><th>目录项</th><th>单位</th><th>单价</th><th>计价单位</th><th>币种</th><th>生效区间</th><th>状态</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($catalogBaselines as $baseline): ?>
                    <tr>
                        <td><?= $escape($catalogTypeLabels[$baseline['catalog_type']] ?? $baseline['catalog_type']) ?></td>
                        <td><strong><?= $escape($baseline['catalog_name']) ?></strong></td>
                        <td><?= $escape($baseline['catalog_unit']) ?></td>
                        <td><?= $escape((string) $baseline['unit_price']) ?></td>
                        <td><?= $escape($baseline['pricing_unit']) ?></td>
                        <td><?= $escape($baseline['currency_code']) ?></td>
                        <td><?= $escape(($baseline['valid_from'] ?? '—') . ' ~ ' . ($baseline['valid_to'] ?? '—')) ?></td>
                        <td><span class="badge"><?= $escape($statusLabels[$baseline['status']] ?? $baseline['status']) ?></span></td>
                        <td>
                            <form method="post" class="inline-form">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                <input type="hidden" name="action" value="cost.baseline.delete">
                                <input type="hidden" name="baseline_id" value="<?= (int) $baseline['baseline_id'] ?>">
                                <button class="button button-quiet" type="submit">删除</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="empty-state">暂无资源目录基准价。</p>
    <?php endif; ?>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="cost.baseline.save">
        <label>资源目录项
            <select name="catalog_id" required>
                <option value="">请选择目录项</option>
                <?php foreach ($catalogOptions as $type => $items): ?>
                    <optgroup label="<?= $escape($catalogTypeLabels[$type] ?? $type) ?>">
                        <?php foreach ($items as $item): ?>
                            <option value="<?= (int) $item['catalog_id'] ?>"><?= $escape($item['name'] . ' (' . $item['unit'] . ')') ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </label>
        <label>单价<input type="number" name="unit_price" min="0.0001" step="0.0001" required></label>
        <label>计价单位<input name="pricing_unit" maxlength="50" required></label>
        <label>币种<select name="currency_code"><?php foreach ($currencies as $code => $name): ?><option value="<?= $escape($code) ?>"<?= $code === $defaultCurrency ? ' selected' : '' ?>><?= $escape($code) ?></option><?php endforeach; ?></select></label>
        <label>状态<select name="status"><option value="active">生效</option><option value="paused">暂停</option></select></label>
        <label>生效日期<input type="date" name="valid_from"></label>
        <label>失效日期<input type="date" name="valid_to"></label>
        <div class="field-wide"><button class="button button-primary" type="submit">保存目录项基准价</button></div>
    </form>
</section>
<?php $content = ob_get_clean(); require dirname(__DIR__, 3) . '/views/layout.php'; ?>
