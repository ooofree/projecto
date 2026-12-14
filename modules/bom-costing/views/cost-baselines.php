<?php
ob_start();
require __DIR__ . '/_nav.php';

$statusLabels = ['active' => '生效', 'paused' => '暂停'];
$catalogTypeLabels = ['processing' => '加工', 'mechanical' => '机械', 'labor' => '人工'];
$auxBaselines = array_values(array_filter($baselines, static fn (array $row): bool => $row['aux_id'] !== null));
$catalogBaselines = array_values(array_filter($baselines, static fn (array $row): bool => $row['catalog_id'] !== null));
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">全局共享数据</p>
        <h1>共享成本基准价</h1>
        <p class="muted">辅材、加工、机械、人工只保留一条当前基准价；辅材直接引用材料管理中的共享目录，项目覆盖价仍在项目成本价页维护并优先取用。</p>
    </div>
</section>

<section class="panel">
    <div class="panel-heading"><h2>辅材基准价（<?= count($auxBaselines) ?>）</h2></div>
    <?php if ($auxBaselines !== []): ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>共享辅材</th><th>单位</th><th>单价</th><th>计价单位</th><th>币种</th><th>生效区间</th><th>状态</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($auxBaselines as $baseline): ?>
                    <tr>
                        <td><strong><?= $escape($baseline['aux_name']) ?></strong></td>
                        <td><?= $escape($baseline['aux_unit']) ?></td>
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
            <select name="aux_id" required>
                <option value="">请选择辅材</option>
                <?php foreach ($auxiliaries as $item): ?>
                    <option value="<?= (int) $item['aux_id'] ?>"><?= $escape($item['aux_name'] . ' (' . $item['unit'] . ')') ?></option>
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
