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
    <div class="panel-heading"><h2><?= $edit ? '更正劳务数据' : '批量录入劳务数据' ?></h2></div>
    <?php if ($edit): ?>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="labor.actual.update">
            <input type="hidden" name="worklog_id" value="<?= (int) $editRecord['worklog_id'] ?>">
            <label>工作日期
                <input type="date" name="work_date" value="<?= $escape($editRecord['work_date']) ?>" required>
            </label>
            <label>楼栋（可选）
                <select name="building_id">
                    <option value="">项目级记录</option>
                    <?php if ($selectedBuildingId > 0 && !array_filter($buildingOptions, static fn (array $option): bool => (int) $option['id'] === $selectedBuildingId)): ?>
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
                    <?php if ($selectedCrewId > 0 && !array_filter($crews, static fn (array $crew): bool => (int) $crew['crew_id'] === $selectedCrewId)): ?>
                        <option value="<?= $selectedCrewId ?>" selected><?= $escape($editRecord['crew_name_snapshot']) ?>（历史班组）</option>
                    <?php endif; ?>
                    <?php foreach ($crews as $crew): ?>
                        <option value="<?= (int) $crew['crew_id'] ?>" <?= $selectedCrewId === (int) $crew['crew_id'] ? 'selected' : '' ?>><?= $escape($crew['crew_type_name'] . ' · ' . $crew['crew_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>人工工种
                <select name="catalog_id" required>
                    <?php if (!array_filter($laborResources, static fn (array $resource): bool => (int) $resource['catalog_id'] === $selectedCatalogId)): ?>
                        <option value="<?= $selectedCatalogId ?>" selected><?= $escape($editRecord['resource_name_snapshot']) ?>（历史工种）</option>
                    <?php endif; ?>
                    <?php foreach ($laborResources as $resource): ?>
                        <option value="<?= (int) $resource['catalog_id'] ?>" <?= $selectedCatalogId === (int) $resource['catalog_id'] ? 'selected' : '' ?>><?= $escape($resource['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>实际投入人数
                <input type="number" name="worker_count" min="1" step="1" value="<?= $escape($editRecord['worker_count']) ?>" required>
            </label>
            <label class="field-wide">备注（可选）
                <textarea name="description" rows="2" maxlength="1000"><?= $escape($editRecord['description'] ?? '') ?></textarea>
            </label>
            <p class="field-wide muted">本页只保存人数、工种、日期和备注等劳务数据，不读取单价、不计算实耗金额。</p>
            <div class="field-wide">
                <button class="button button-primary" type="submit">保存更正</button>
                <a class="button button-secondary" href="?page=labor-actuals">取消更正</a>
            </div>
        </form>
    <?php elseif ($laborResources === []): ?>
        <p class="empty-state">请先在资源目录中维护人工工种；此处不要求配置工价。</p>
    <?php else: ?>
    <form method="post" data-labor-batch-form>
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="labor.actual.batch_save">
        <label for="labor-actuals-paste">从 Excel 粘贴（TSV 列顺序：日期、人工工种、人数、楼栋、班组、备注）</label>
        <textarea id="labor-actuals-paste" rows="4" data-labor-paste-input placeholder="2026-12-15&#9;泥瓦人工&#9;3&#9;A楼&#9;泥瓦 · 瓦工一组&#9;正常施工"></textarea>
        <div class="panel-actions">
            <button class="button button-secondary" type="button" data-labor-paste>填入表格</button>
            <span class="muted">楼栋和班组可留空；名称需与下拉选项匹配。最多 100 行。</span>
        </div>
        <p class="muted" role="status" aria-live="polite" data-labor-paste-status></p>
        <div class="table-wrap">
            <table>
                <thead><tr><th>日期</th><th>人工工种</th><th>人数</th><th>楼栋（可选）</th><th>班组（可选）</th><th>备注</th><th>操作</th></tr></thead>
                <tbody data-labor-entries>
                <?php for ($rowIndex = 0; $rowIndex < 5; $rowIndex++): ?>
                    <tr data-labor-entry-row>
                        <td>
                            <input type="hidden" name="entries[<?= $rowIndex ?>][request_token]" value="<?= $escape(bin2hex(random_bytes(16))) ?>">
                            <input type="date" name="entries[<?= $rowIndex ?>][work_date]" value="<?= $escape(\ProjectO\Support::nowLocal('Y-m-d')) ?>" aria-label="第 <?= $rowIndex + 1 ?> 行工作日期">
                        </td>
                        <td><select name="entries[<?= $rowIndex ?>][catalog_id]" aria-label="第 <?= $rowIndex + 1 ?> 行人工工种"><option value="">选择工种</option><?php foreach ($laborResources as $resource): ?><option value="<?= (int) $resource['catalog_id'] ?>" data-match="<?= $escape($resource['name']) ?>"><?= $escape($resource['name']) ?></option><?php endforeach; ?></select></td>
                        <td><input type="number" name="entries[<?= $rowIndex ?>][worker_count]" min="1" step="1" aria-label="第 <?= $rowIndex + 1 ?> 行实际投入人数"></td>
                        <td><select name="entries[<?= $rowIndex ?>][building_id]" aria-label="第 <?= $rowIndex + 1 ?> 行楼栋"><option value="">项目级记录</option><?php foreach ($buildingOptions as $building): ?><?php $buildingLabel = implode(' › ', $building['path']); ?><option value="<?= (int) $building['id'] ?>" data-match="<?= $escape((string) end($building['path'])) ?>"><?= $escape($buildingLabel) ?></option><?php endforeach; ?></select></td>
                        <td><select name="entries[<?= $rowIndex ?>][crew_id]" aria-label="第 <?= $rowIndex + 1 ?> 行施工班组"><option value="">不指定班组</option><?php foreach ($crews as $crew): ?><option value="<?= (int) $crew['crew_id'] ?>" data-match="<?= $escape($crew['crew_name']) ?>"><?= $escape($crew['crew_type_name'] . ' · ' . $crew['crew_name']) ?></option><?php endforeach; ?></select></td>
                        <td><input type="text" name="entries[<?= $rowIndex ?>][description]" maxlength="1000" aria-label="第 <?= $rowIndex + 1 ?> 行备注"></td>
                        <td><button class="button button-secondary" type="button" data-labor-remove-row aria-label="删除第 <?= $rowIndex + 1 ?> 行">删除</button></td>
                    </tr>
                <?php endfor; ?>
                </tbody>
            </table>
        </div>
        <template data-labor-entry-template>
            <tr data-labor-entry-row>
                <td>
                    <input type="hidden" name="entries[__INDEX__][request_token]" value="">
                    <input type="date" name="entries[__INDEX__][work_date]" aria-label="工作日期">
                </td>
                <td><select name="entries[__INDEX__][catalog_id]" aria-label="人工工种"><option value="">选择工种</option><?php foreach ($laborResources as $resource): ?><option value="<?= (int) $resource['catalog_id'] ?>" data-match="<?= $escape($resource['name']) ?>"><?= $escape($resource['name']) ?></option><?php endforeach; ?></select></td>
                <td><input type="number" name="entries[__INDEX__][worker_count]" min="1" step="1" aria-label="实际投入人数"></td>
                <td><select name="entries[__INDEX__][building_id]" aria-label="楼栋"><option value="">项目级记录</option><?php foreach ($buildingOptions as $building): ?><?php $buildingLabel = implode(' › ', $building['path']); ?><option value="<?= (int) $building['id'] ?>" data-match="<?= $escape((string) end($building['path'])) ?>"><?= $escape($buildingLabel) ?></option><?php endforeach; ?></select></td>
                <td><select name="entries[__INDEX__][crew_id]" aria-label="施工班组"><option value="">不指定班组</option><?php foreach ($crews as $crew): ?><option value="<?= (int) $crew['crew_id'] ?>" data-match="<?= $escape($crew['crew_name']) ?>"><?= $escape($crew['crew_type_name'] . ' · ' . $crew['crew_name']) ?></option><?php endforeach; ?></select></td>
                <td><input type="text" name="entries[__INDEX__][description]" maxlength="1000" aria-label="备注"></td>
                <td><button class="button button-secondary" type="button" data-labor-remove-row aria-label="删除行">删除</button></td>
            </tr>
        </template>
        <div class="panel-actions">
            <button class="button button-secondary" type="button" data-labor-add-row>新增一行</button>
            <button class="button button-primary" type="submit">全部校验并保存</button>
        </div>
        <p class="muted">任一行校验失败时整批不会保存；空白行会忽略。本页只保存劳务数据，不读取单价、不计算实耗金额。</p>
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
