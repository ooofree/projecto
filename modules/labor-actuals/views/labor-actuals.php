<?php
$escape = [\ProjectO\Support::class, 'escape'];
$edit = is_array($editRecord);
$selectedBuildingId = $edit ? (int) ($editRecord['building_id'] ?? 0) : 0;
$selectedCrewId = $edit ? (int) $editRecord['crew_id'] : 0;
$selectedCatalogId = $edit ? (int) $editRecord['catalog_id'] : 0;
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">施工实耗 · 劳务</p>
        <h1>每日劳务实耗</h1>
        <p class="muted">项目：<?= $escape($currentProject['project_name']) ?>。人数按人·天计，实耗金额＝人数×工作日期有效工价；加班包含在当日工价内。工资实付属于独立财务层，不在此重复计入。</p>
    </div>
</section>

<section class="panel">
    <div class="panel-heading"><h2>劳务施工实耗汇总</h2></div>
    <?php if ($summaries === []): ?>
        <p class="empty-state">暂无每日劳务记录。</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>币种</th><th>人·天</th><th>记录数</th><th>施工实耗</th></tr></thead>
                <tbody>
                <?php foreach ($summaries as $summary): ?>
                    <tr>
                        <td><?= $escape($summary['currency_code']) ?></td>
                        <td><?= $escape($summary['worker_days']) ?></td>
                        <td><?= $escape($summary['record_count']) ?></td>
                        <td><?= $escape($summary['total_amount']) ?> <?= $escape($summary['currency_code']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php if ($canEdit): ?>
<section class="panel" id="labor-worklog-form">
    <div class="panel-heading"><h2><?= $edit ? '更正每日劳务记录' : '登记每日劳务' ?></h2></div>
    <?php if ($laborResources === [] && !$edit): ?>
        <p class="empty-state">请先在共享人工资源目录中维护单位为“人·天”的人工资源，并为项目设置有效工价。</p>
    <?php elseif ($crews === [] && !$edit): ?>
        <p class="empty-state">请先在当前项目登记施工班组。</p>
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
        <label>施工班组
            <select name="crew_id" required>
                <?php if ($edit && !array_filter($crews, static fn (array $crew): bool => (int) $crew['crew_id'] === $selectedCrewId)): ?>
                    <option value="<?= $selectedCrewId ?>" selected><?= $escape($editRecord['crew_name_snapshot']) ?>（历史班组）</option>
                <?php endif; ?>
                <?php foreach ($crews as $crew): ?>
                    <option value="<?= (int) $crew['crew_id'] ?>" <?= $selectedCrewId === (int) $crew['crew_id'] ? 'selected' : '' ?>><?= $escape($crew['crew_type_name'] . ' · ' . $crew['crew_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>共享人工资源（人·天）
            <select name="catalog_id" required>
                <?php if ($edit && !array_filter($laborResources, static fn (array $resource): bool => (int) $resource['catalog_id'] === $selectedCatalogId)): ?>
                    <option value="<?= $selectedCatalogId ?>" selected><?= $escape($editRecord['resource_name_snapshot']) ?>（历史工价快照）</option>
                <?php endif; ?>
                <?php foreach ($laborResources as $resource): ?>
                    <option value="<?= (int) $resource['catalog_id'] ?>" <?= $selectedCatalogId === (int) $resource['catalog_id'] ? 'selected' : '' ?>><?= $escape($resource['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>人数（人·天）
            <input type="number" name="worker_count" min="1" step="1" value="<?= $escape($edit ? $editRecord['worker_count'] : '') ?>" required>
        </label>
        <label class="field-wide">说明（可选）
            <textarea name="description" rows="2" maxlength="1000"><?= $escape($edit ? ($editRecord['description'] ?? '') : '') ?></textarea>
        </label>
        <p class="field-wide muted">保存时按工作日期解析项目有效工价（项目覆盖价优先，其次共享基准价），并固定工价快照。工价单位必须与人·天一致；不进行币种或单位换算。</p>
        <div class="field-wide">
            <button class="button button-primary" type="submit"><?= $edit ? '保存更正' : '登记实耗' ?></button>
            <?php if ($edit): ?>
                <a class="button button-secondary" href="?page=labor-actuals">取消更正</a>
            <?php endif; ?>
        </div>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="panel">
    <div class="panel-heading"><h2>每日劳务记录</h2><span class="muted">共 <?= (int) $total ?> 条，当前显示最多 100 条</span></div>
    <?php if ($records === []): ?>
        <p class="empty-state">暂无每日劳务记录。</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>日期</th><th>楼栋</th><th>班组</th><th>人工资源</th><th>人数</th><th>工价</th><th>施工实耗</th><th>说明</th><?php if ($canEdit): ?><th>操作</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($records as $record): ?>
                    <tr>
                        <td><?= $escape($record['work_date']) ?></td>
                        <td><?= $escape($record['building_name_snapshot'] ?? '项目级') ?></td>
                        <td><?= $escape($record['crew_type_snapshot'] . ' · ' . $record['crew_name_snapshot']) ?></td>
                        <td><?= $escape($record['resource_name_snapshot']) ?></td>
                        <td><?= $escape($record['worker_count']) ?> 人·天</td>
                        <td><?= $escape($record['unit_price']) ?> <?= $escape($record['currency_code']) ?>/人·天</td>
                        <td><?= $escape($record['amount']) ?> <?= $escape($record['currency_code']) ?></td>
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
