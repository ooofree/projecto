<?php
ob_start();
$escape = [\ProjectO\Support::class, 'escape'];
$edit = is_array($editRecord);
$selectedBuildingId = $edit ? (int) ($editRecord['building_id'] ?? 0) : 0;
$selectedCrewId = $edit ? (int) $editRecord['crew_id'] : 0;
$selectedCatalogId = $edit ? (int) $editRecord['catalog_id'] : 0;
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">施工管理 · 劳务</p>
        <h1>工人录入</h1>
        <p class="muted">项目：<?= $escape($currentProject['project_name']) ?>。按日期、人工工种和人数登记劳务数据；当前不要求工价，也不计算费用，后续再汇总价格。</p>
    </div>
</section>

<?php if ($canEdit): ?>
<section class="panel" id="labor-worklog-form">
    <div class="panel-heading"><h2><?= $edit ? '更正劳务数据' : '录入劳务数据' ?></h2></div>
    <?php if ($laborResources === [] && !$edit): ?>
        <p class="empty-state">请先在资源目录中维护人工工种；此处不要求配置工价。</p>
    <?php else: ?>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="<?= $edit ? 'labor.actual.update' : 'labor.actual.save' ?>">
        <?php if ($edit): ?>
            <input type="hidden" name="worklog_id" value="<?= (int) $editRecord['worklog_id'] ?>">
        <?php else: ?>
            <input type="hidden" name="request_token" value="<?= $escape($submissionToken) ?>">
        <?php endif; ?>
        <label>工作日期
            <input type="date" name="work_date" value="<?= $escape($edit ? $editRecord['work_date'] : \ProjectO\Support::nowLocal('Y-m-d')) ?>" required>
        </label>
        <label>楼栋（可选）
            <select name="building_id">
                <option value="">项目级记录</option>
                <?php if ($edit && $selectedBuildingId > 0 && !array_filter($buildingOptions, static fn (array $option): bool => (int) $option['id'] === $selectedBuildingId)): ?>
                    <option value="<?= $selectedBuildingId ?>" selected><?= $escape($editRecord['building_name_snapshot'] ?? '已归档楼栋') ?></option>
                <?php endif; ?>
                <?php foreach ($buildingOptions as $building): ?>
                    <option value="<?= (int) $building['id'] ?>" <?= $selectedBuildingId === (int) $building['id'] ? 'selected' : '' ?>><?= $escape(implode(' › ', $building['path'])) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>施工班组（可选）
            <select name="crew_id">
                <option value="">不指定班组</option>
                <?php if ($edit && $selectedCrewId > 0 && !array_filter($crews, static fn (array $crew): bool => (int) $crew['crew_id'] === $selectedCrewId)): ?>
                    <option value="<?= $selectedCrewId ?>" selected><?= $escape($editRecord['crew_name_snapshot']) ?>（历史班组）</option>
                <?php endif; ?>
                <?php foreach ($crews as $crew): ?>
                    <option value="<?= (int) $crew['crew_id'] ?>" <?= $selectedCrewId === (int) $crew['crew_id'] ? 'selected' : '' ?>><?= $escape($crew['crew_type_name'] . ' · ' . $crew['crew_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>人工工种
            <select name="catalog_id" required>
                <?php if ($edit && !array_filter($laborResources, static fn (array $resource): bool => (int) $resource['catalog_id'] === $selectedCatalogId)): ?>
                    <option value="<?= $selectedCatalogId ?>" selected><?= $escape($editRecord['resource_name_snapshot']) ?>（历史工种）</option>
                <?php endif; ?>
                <?php foreach ($laborResources as $resource): ?>
                    <option value="<?= (int) $resource['catalog_id'] ?>" <?= $selectedCatalogId === (int) $resource['catalog_id'] ? 'selected' : '' ?>><?= $escape($resource['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>实际投入人数
            <input type="number" name="worker_count" min="1" step="1" value="<?= $escape($edit ? $editRecord['worker_count'] : '') ?>" required>
        </label>
        <label class="field-wide">备注（可选）
            <textarea name="description" rows="2" maxlength="1000"><?= $escape($edit ? ($editRecord['description'] ?? '') : '') ?></textarea>
        </label>
        <p class="field-wide muted">本页只保存人数、工种、日期和备注等劳务数据，不读取单价、不计算实耗金额。</p>
        <div class="field-wide">
            <button class="button button-primary" type="submit"><?= $edit ? '保存更正' : '保存劳务数据' ?></button>
            <?php if ($edit): ?>
                <a class="button button-secondary" href="?page=labor-actuals">取消更正</a>
            <?php endif; ?>
        </div>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel">
    <div class="panel-heading"><h2>已录入劳务数据</h2><span class="muted">共 <?= (int) $total ?> 条，当前显示最多 100 条</span></div>
    <?php if ($records === []): ?>
        <p class="empty-state">暂无每日劳务记录。</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>日期</th><th>楼栋</th><th>人工工种</th><th>班组</th><th>人数</th><th>备注</th><?php if ($canEdit): ?><th>操作</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($records as $record): ?>
                    <tr>
                        <td><?= $escape($record['work_date']) ?></td>
                        <td><?= $escape($record['building_name_snapshot'] ?? '项目级') ?></td>
                        <td><?= $escape($record['resource_name_snapshot']) ?></td>
                        <td><?= $escape($record['crew_name_snapshot'] !== null ? $record['crew_type_snapshot'] . ' · ' . $record['crew_name_snapshot'] : '—') ?></td>
                        <td><?= $escape($record['worker_count']) ?> 人</td>
                        <td><?= $escape($record['description'] ?? '—') ?></td>
                        <?php if ($canEdit): ?>
                            <td><a href="?page=labor-actuals&amp;edit=<?= (int) $record['worklog_id'] ?>">更正</a></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($total > 100): ?>
            <div class="panel-actions">
                <?php if ($offset > 0): ?>
                    <a class="button button-secondary" href="?page=labor-actuals&amp;offset=<?= max(0, $offset - 100) ?>">上一页</a>
                <?php endif; ?>
                <?php if ($offset + 100 < $total): ?>
                    <a class="button button-secondary" href="?page=labor-actuals&amp;offset=<?= $offset + 100 ?>">下一页</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php $content = ob_get_clean(); require dirname(__DIR__, 3) . '/views/layout.php'; ?>
