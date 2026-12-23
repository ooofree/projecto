<?php
ob_start();
require __DIR__ . '/_nav.php';

/** 专业下拉选项（共享字典，避免手输专业名）。保存/编辑表单用 discipline_code，筛选表单用 discipline。 */
$renderDisciplineSelect = static function (array $disciplines, ?string $selected, bool $blank = false, string $name = 'discipline_code') use ($escape): string {
    $html = '<select name="' . $escape($name) . '"' . ($blank ? '' : ' required') . '>';
    if ($blank) {
        $html .= '<option value="">全部专业</option>';
    }
    foreach ($disciplines as $discipline) {
        $html .= '<option value="' . $escape($discipline['discipline_code']) . '"'
            . ($selected === $discipline['discipline_code'] ? ' selected' : '')
            . '>' . $escape($discipline['discipline_name']) . '</option>';
    }
    return $html . '</select>';
};

$filterDiscipline = (string) ($filters['discipline'] ?? '');

// 专业 → 分组 → 清单项。分组顺序跟随甲方原表的序号顺序，不另行排序。
$byDiscipline = [];
foreach ($items as $item) {
    $byDiscipline[$item['discipline_code']][$item['group_path'] ?? ''][] = $item;
}

$linkedItems = (int) ($coverage['linked_items'] ?? 0);
$allItems = (int) ($coverage['all_items'] ?? 0);
$linkedAmount = (float) ($coverage['linked_amount'] ?? 0);
$allAmount = (float) ($coverage['all_amount'] ?? 0);
$amountPercent = $allAmount > 0 ? ($linkedAmount / $allAmount * 100) : 0;
?>
<datalist id="boq-material-options">
    <?php foreach ($materials as $material): ?>
        <option value="<?= $escape($material['material_code']) ?>"><?= $escape($material['material_name'] . ' · ' . $material['unit'] . ($material['has_costing'] ? '' : '（未组价）')) ?></option>
    <?php endforeach; ?>
</datalist>

<section class="page-heading">
    <div>
        <p class="eyebrow">项目清单 · 甲方招标清单</p>
        <h1>招标清单</h1>
        <p class="muted">
            项目：<?= $escape($currentProject['project_name']) ?>。
            清单按「专业 → 分组」显示，分组即甲方原表的分部/系统名，序号保持原文，便于与原表逐行核对。
        </p>
        <p class="muted">
            每个清单项对应一个<b>父材料</b>：清单数量就是父材料数量，做法与损耗在该材料的 BOM 里，不做换算。
            材料单位必须与清单单位一致，否则不予关联。
        </p>
        <p class="muted">
            形象进度请到<a href="?page=boq-progress">清单进度驱动器</a>：按同一套分组看双口径完成度与计划对比，与工程消项分开记。
        </p>
    </div>
</section>

<section class="boq-top-cards">
    <div class="stat boq-info-card">
        <span class="stat-label">父材料关联进度</span>
        <span class="stat-value">已关联 <?= $linkedItems ?> / <?= $allItems ?> 项</span>
        <span class="stat-foot">
            金额覆盖 <?= number_format($amountPercent, 1) ?>% · 关联 <?= $escape(number_format($linkedAmount, 2)) ?> / 合计 <?= $escape(number_format($allAmount, 2)) ?> 元
            · <a href="?page=material-cost-summary">材料成本汇总 →</a>
        </span>
    </div>
    <div class="stat boq-info-card">
        <span class="stat-label">清单导入</span>
        <?php if (!$canEdit): ?>
            <span class="stat-foot">你没有招标清单的编辑权限。</span>
        <?php else: ?>
            <form method="post" enctype="multipart/form-data" class="boq-card-form">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="material.tender.boq.import">
                <label class="boq-card-file">清单文件（.xlsx）
                    <input type="file" name="boq_file" accept=".xlsx" required>
                </label>
                <div class="boq-card-actions">
                    <button class="button button-primary" type="submit">导入清单</button>
                    <button class="button button-secondary" type="submit" form="boq-template-form">下载导入模板</button>
                </div>
            </form>
            <form method="post" id="boq-template-form">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="material.tender.boq.template">
            </form>
            <span class="stat-foot">按工作表名识别专业；重复导入按编码幂等更新，导入后需在清单挂接父材料。</span>
        <?php endif; ?>
    </div>
</section>

<?php if ($canEdit): ?>
    <details class="panel boq-manual-add">
        <summary class="boq-manual-summary">
            <strong>手工新增清单项</strong>
            <span class="muted">单条补录；批量导入请用上方模板</span>
        </summary>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.tender.boq.save">
            <label>专业<?= $renderDisciplineSelect($disciplines, $filterDiscipline !== '' ? $filterDiscipline : null) ?></label>
            <label>清单序号<input type="number" name="seq_no" min="1" step="1" required></label>
            <label>项目编码<input type="text" name="item_code" maxlength="64" required placeholder="如 Z011601001001"></label>
            <label>项目名称<input type="text" name="item_name" maxlength="255" required></label>
            <label>计量单位<input type="text" name="unit" maxlength="50" required placeholder="如 m2 / 台 / 项"></label>
            <label>数量<input type="number" name="quantity" min="0" step="0.0001" required></label>
            <label>综合单价（不含税）<input type="number" name="unit_price" min="0" step="0.0001" required></label>
            <label>楼层
                <select name="floor_id">
                    <option value="">不分楼层</option>
                    <?php foreach ($floors as $floor): ?>
                        <option value="<?= (int) $floor['floor_id'] ?>"><?= $escape($floor['building_name'] . ' / ' . ($floor['floor_name'] ?: $floor['floor_number'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>父材料编码
                <input type="text" name="material_code" list="boq-material-options" maxlength="50" placeholder="输入编码搜索，如 WD-01">
            </label>
            <label>分组<input type="text" name="group_path" maxlength="255" placeholder="如 二层 / 拆除工程"></label>
            <label class="field-wide">工作内容描述
                <textarea name="work_desc" rows="4" placeholder="每行一条定额子行：定额编号｜名称｜数量单位｜单价"></textarea>
            </label>
            <label class="field-wide">备注<input type="text" name="remark" maxlength="500"></label>
            <div class="field-wide"><button class="button button-primary" type="submit">保存清单项</button></div>
        </form>
    </details>
<?php endif; ?>

<section class="panel" data-boq-autosave data-csrf="<?= $escape($csrfToken) ?>">
    <div class="panel-heading">
        <h2>当前项目清单</h2>
        <span class="muted"><?= count($items) ?> 项 · 合价 <?= $escape(number_format((float) $totals['total'], 2)) ?> 元</span>
    </div>

    <div class="toolbar boq-filter-bar" role="search" aria-label="搜索与筛选清单">
        <label class="search-field">
            <span class="sr-only">搜索清单项或材料</span>
            <input type="search" data-boq-filter placeholder="搜索编码 / 名称 / 父材料 / 分组 / 备注" autocomplete="off" spellcheck="false">
        </label>
        <form method="get">
            <input type="hidden" name="page" value="tender-list">
            <label>按专业筛选<?= $renderDisciplineSelect($disciplines, $filterDiscipline !== '' ? $filterDiscipline : null, true, 'discipline') ?></label>
            <button class="button button-secondary" type="submit">筛选</button>
        </form>
        <button class="button button-quiet" type="button" data-boq-filter-clear hidden>清除</button>
        <span class="toolbar-count" data-boq-filter-count></span>
    </div>

    <p class="muted" style="margin:10px 14px">
        清单单价按甲方清单原值录入，一律是<b>不含税综合单价</b>（导入同时识别「综合单价」「除税综合单价」）；
        税金不进清单口径，因此合价可直接与 BOM 不含税成本、实际不含税发生额对比。
    </p>

    <?php if ($items === []): ?>
        <p class="empty-state">当前项目尚无招标清单。可上传甲方导出的 xlsx，或手工录入。</p>
    <?php endif; ?>
    <p class="empty-state" data-boq-empty hidden>没有匹配的清单项：换一个关键词，或点「清除」看全部。</p>

    <?php foreach ($totals['rows'] as $row): ?>
        <?php
        if ((int) $row['item_count'] === 0) {
            continue;
        }
        $code = $row['discipline_code'];
        $groups = $byDiscipline[$code] ?? [];
        $saveForm = 'boq-save-' . $code;
        $deleteForm = 'boq-del-' . $code;
        ?>
        <details class="record-card" <?= $filterDiscipline !== '' ? 'open' : '' ?>>
            <summary>
                <strong><?= $escape($row['discipline_name']) ?></strong>
                <span class="muted"><?= (int) $row['item_count'] ?> 项 · 合价 <?= $escape(number_format((float) $row['amount'], 2)) ?> 元</span>
            </summary>

            <?php if ($canEdit): ?>
                <form id="<?= $escape($deleteForm) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="material.tender.boq.delete">
                </form>
            <?php endif; ?>

            <div class="table-scroll">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>序号</th>
                            <th>项目编码</th>
                            <th>项目名称</th>
                            <th>工作内容描述</th>
                            <th>单位</th>
                            <th class="num">数量</th>
                            <th class="num">综合单价（不含税）</th>
                            <th class="num">合价（不含税）</th>
                            <th>父材料</th>
                            <th>楼层</th>
                            <th>备注</th>
                            <?php if ($canEdit): ?><th>操作</th><?php endif; ?>
                        </tr>
                    </thead>
                    <?php foreach ($groups as $groupPath => $groupItems): ?>
                        <?php
                        $groupAmount = 0.0;
                        foreach ($groupItems as $groupItem) {
                            $groupAmount += (float) $groupItem['quantity'] * (float) $groupItem['unit_price'];
                        }
                        ?>
                        <tbody>
                            <tr class="group-row" data-boq-group="<?= $escape($groupPath === '' ? '未分组' : $groupPath) ?>">
                                <th colspan="<?= $canEdit ? 12 : 11 ?>">
                                    <?= $escape($groupPath === '' ? '未分组' : $groupPath) ?>
                                    <span class="muted" data-boq-group-meta><?= count($groupItems) ?> 项 · 小计 <?= $escape(number_format($groupAmount, 2)) ?></span>
                                </th>
                            </tr>
                            <?php foreach ($groupItems as $item): ?>
                                <?php $lineAmount = (float) $item['quantity'] * (float) $item['unit_price']; ?>
                                <tr data-boq-row="<?= (int) $item['boq_item_id'] ?>"
                                    data-boq-amount="<?= sprintf('%.4F', $lineAmount) ?>"
                                    data-boq-material="<?= $item['material_id'] !== null ? $escape($item['material_code'] . ' ' . $item['material_name'] . ' ' . $item['material_unit']) : '' ?>">
                                    <td><?= (int) $item['seq_no'] ?></td>
                                    <td><code><?= $escape($item['item_code']) ?></code></td>
                                    <td><strong><?= $escape($item['item_name']) ?></strong></td>
                                    <td class="desc-cell"><?= $item['work_desc'] === null ? '<span class="muted">—</span>' : nl2br($escape($item['work_desc'])) ?></td>
                                    <td><?= $escape($item['unit']) ?></td>
                                    <td class="num"><?= $escape($item['quantity']) ?></td>
                                    <td class="num"><?= $escape($item['unit_price']) ?></td>
                                    <td class="num"><?= $escape(number_format((float) $item['quantity'] * (float) $item['unit_price'], 2)) ?></td>
                                    <td class="material-cell<?= $item['material_id'] !== null ? ' is-linked' : '' ?>" data-boq-cell="<?= (int) $item['boq_item_id'] ?>" data-boq-unit="<?= $escape($item['unit']) ?>" data-boq-name="<?= $escape($item['item_name']) ?>" data-boq-code="<?= $escape($item['item_code']) ?>"><div class="linked-material<?= $item['material_id'] !== null ? ' is-linked' : '' ?>" data-boq-linked><?php if ($item['material_id'] !== null): ?><span class="boq-linked-badge">✓ 已关联</span><code><?= $escape($item['material_code']) ?></code> <?= $escape($item['material_name']) ?><?php else: ?><span class="muted">未关联</span><?php endif; ?></div>
                                        <?php if ($item['material_id'] !== null && $item['material_unit'] !== $item['unit']): ?>
                                            <div class="muted" data-boq-unit-warning><b>单位不一致</b>：材料 <?= $escape($item['material_unit']) ?> / 清单 <?= $escape($item['unit']) ?></div>
                                        <?php endif; ?>
                                        <?php if ($canEdit): ?><button class="button boq-pick" type="button" data-boq-pick="<?= (int) $item['boq_item_id'] ?>"><?= $item['material_id'] !== null ? '换材料' : '选择材料' ?></button><span class="boq-save-state" data-boq-state aria-live="polite"></span><?php endif; ?></td>
                                    <td class="muted"><?= $escape(($item['floor_name'] ?? null) !== null && $item['floor_name'] !== '' ? $item['floor_name'] : (($item['floor_number'] ?? null) ?: '—')) ?></td>
                                    <td class="muted"><?= $escape($item['remark'] ?? '—') ?></td>
                                    <?php if ($canEdit): ?><td><button class="button button-quiet" type="button" data-boq-edit="<?= (int) $item['boq_item_id'] ?>">编辑</button><button form="<?= $escape($deleteForm) ?>" class="button button-quiet" type="submit" name="delete_item" value="<?= (int) $item['boq_item_id'] ?>">删除</button><?php if ($item['material_id'] !== null): ?><button class="button button-quiet" type="button" data-boq-clear="<?= (int) $item['boq_item_id'] ?>">解除</button><?php endif; ?></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    <?php endforeach; ?>
                </table>
            </div>

            <?php if ($canEdit): ?>
                <div class="boq-save-bar">
                    <span class="muted">点「选择材料」打开检索框，选中即自动保存；清空选择或点「解除」即取消关联。</span>
                </div>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
</section>

<?php if ($canEdit): ?>
<div class="boq-picker" data-boq-picker hidden>
    <div class="boq-picker-backdrop" data-boq-picker-close></div>
    <div class="boq-picker-dialog" role="dialog" aria-modal="true" aria-labelledby="boq-picker-title">
        <header class="boq-picker-head">
            <div>
                <h3 id="boq-picker-title">选择父材料</h3>
                <p class="muted" data-boq-context></p>
            </div>
            <button class="button button-quiet" type="button" data-boq-picker-close>关闭</button>
        </header>
        <input type="search" class="boq-picker-search" data-boq-search placeholder="输入编码 / 名称 / 分类检索，回车选中第一项" autocomplete="off">
        <div class="boq-picker-list" data-boq-list role="listbox" aria-label="父材料列表"></div>
        <footer class="boq-picker-foot">
            <span class="muted" data-boq-count></span>
            <div>
                <button class="button button-quiet" type="button" data-boq-unlink hidden>解除关联</button>
                <button class="button button-secondary" type="button" data-boq-create>没有？新建父材料并关联</button>
            </div>
        </footer>
        <form class="boq-picker-create" data-boq-create-form hidden>
            <p class="muted">名称取清单项、单位固定为清单单位，编码可留空自动生成。</p>
            <div class="boq-create-grid">
                <label>编码<input type="text" name="material_code" maxlength="50" placeholder="留空自动生成"></label>
                <label>名称<input type="text" name="material_name" maxlength="255" required></label>
                <label>单位<input type="text" name="unit" readonly></label>
            </div>
            <div class="boq-create-children">
                <span class="boq-create-label">子材料组成（选填；只有带了子材料的父材料才会出现在检索列表里）</span>
                <input type="search" data-boq-child-search placeholder="搜索子材料：编码 / 名称，点选加入" autocomplete="off">
                <div class="boq-child-options" data-boq-child-options hidden></div>
                <ul class="boq-child-list" data-boq-child-list></ul>
            </div>
            <div class="boq-create-actions">
                <button class="button button-primary" type="submit">创建并关联</button>
                <button class="button button-quiet" type="button" data-boq-create-cancel>返回列表</button>
            </div>
        </form>
    </div>
</div>
<script type="application/json" id="boq-material-data"><?php
// 挂接只认「有子材料的父材料」；子材料候选只给没有下级的叶子材料（组成限单层）。
$parentMaterials = [];
$leafMaterials = [];
foreach ($materials as $material) {
    if ((int) ($material['child_count'] ?? 0) > 0) {
        $parentMaterials[] = $material;
    } else {
        $leafMaterials[] = $material;
    }
}
$compactMaterial = static fn (array $m): array => [
    (int) $m['material_id'],
    (string) $m['material_code'],
    (string) $m['material_name'],
    (string) $m['unit'],
    (string) $m['category_name'],
    (int) $m['has_costing'],
    (int) ($m['child_count'] ?? 0),
];
echo json_encode([
    'parents' => array_map($compactMaterial, $parentMaterials),
    'leaves' => array_map($compactMaterial, $leafMaterials),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?></script>

<dialog class="edit-dialog" data-boq-edit-dialog>
    <form method="post" class="form-grid" data-boq-edit-form>
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.tender.boq.save">
        <input type="hidden" name="async" value="1">
        <input type="hidden" name="boq_item_id" value="">
        <input type="hidden" name="material_id" value="">
        <div class="field-wide">
            <h3 style="margin:0 0 4px">编辑清单项</h3>
            <p class="muted" style="margin:0">改专业或分组会改变它在清单里的归属，保存后页面会重新整理分组。</p>
        </div>
        <p class="notice notice-error field-wide" data-boq-edit-error hidden></p>
        <label>专业<?= $renderDisciplineSelect($disciplines, null) ?></label>
        <label>清单序号<input type="number" name="seq_no" min="1" step="1" required></label>
        <label>项目编码<input type="text" name="item_code" maxlength="64" required></label>
        <label>项目名称<input type="text" name="item_name" maxlength="255" required></label>
        <label>计量单位<input type="text" name="unit" maxlength="50" required></label>
        <label>数量<input type="number" name="quantity" min="0" step="0.0001" required></label>
        <label>综合单价（不含税）<input type="number" name="unit_price" min="0" step="0.0001" required></label>
        <label>楼层
            <select name="floor_id">
                <option value="">不分楼层</option>
                <?php foreach ($floors as $floor): ?>
                    <option value="<?= (int) $floor['floor_id'] ?>"><?= $escape($floor['building_name'] . ' / ' . ($floor['floor_name'] ?: $floor['floor_number'])) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field-wide">分组<input type="text" name="group_path" maxlength="255" placeholder="如 二层 / 拆除工程"></label>
        <label class="field-wide">工作内容描述
            <textarea name="work_desc" rows="4" placeholder="每行一条定额子行：定额编号｜名称｜数量单位｜单价"></textarea>
        </label>
        <label class="field-wide">备注<input type="text" name="remark" maxlength="500"></label>
        <div class="field-wide dialog-actions">
            <button class="button button-quiet" type="button" data-boq-edit-close>取消</button>
            <button class="button button-primary" type="submit">保存修改</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php $content = ob_get_clean(); require dirname(__DIR__, 3) . '/views/layout.php'; ?>
