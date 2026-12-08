<?php
ob_start();
require __DIR__ . '/_nav.php';

/** 专业下拉选项（共享字典，避免手输专业名）。 */
$renderDisciplineSelect = static function (array $disciplines, ?string $selected, bool $blank = false) use ($escape): string {
    $html = '<select name="discipline_code"' . ($blank ? '' : ' required') . '>';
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
    </div>
</section>

<section class="panel">
    <div class="panel-heading">
        <h2>父材料关联进度</h2>
        <span class="muted">已关联 <?= $linkedItems ?> / <?= $allItems ?> 项 · 金额覆盖 <?= number_format($amountPercent, 1) ?>%</span>
    </div>
    <p class="muted" style="margin:0">
        已关联 <?= $escape(number_format($linkedAmount, 2)) ?> 元，清单合计 <?= $escape(number_format($allAmount, 2)) ?> 元。
        拆除、垃圾外运这类项目也要在材料表里建成「工序型父材料」（BOM 只放人工与机械），
        这样它的实际消耗才能录进来并参与对比。
    </p>
</section>

<?php
// 材料维度汇总：对比单元是材料。缺数据一律显示「未知」，不按 0 计。
$summaryRows = $summary['rows'] ?? [];
$summaryTotals = $summary['totals'] ?? [];
$statusLabels = [
    'unpriced' => ['未组价', 'badge-warning'],
    'uncollected' => ['未归集实际', 'badge-muted'],
    'collected' => ['已归集', 'badge-success'],
];
$renderMoney = static function ($value) use ($escape): string {
    return $value === null ? '<span class="muted">未知</span>' : $escape(number_format((float) $value, 2));
};
$renderNumber = static function ($value, int $decimals = 2) use ($escape): string {
    return $value === null ? '<span class="muted">未知</span>' : $escape(number_format((float) $value, $decimals));
};
?>
<section class="panel">
    <div class="panel-heading">
        <h2>材料维度成本汇总</h2>
        <span class="muted">
            <?= count($summaryRows) ?> 条材料 · 未组价 <?= (int) ($summary['unpriced_count'] ?? 0) ?>
            · 未归集实际 <?= (int) ($summary['uncollected_count'] ?? 0) ?>
        </span>
    </div>
    <p class="muted" style="margin:0 0 12px">
        对比单元是<b>材料</b>：清单只用来按父材料归档收入，不在空间、清单项上再做分摊。
        目标成本为组价的<b>成本价口径</b>（Σ 数量×单价，不含管理费、利润、税），与实际成本同口径；
        清单收入是甲方综合单价，两者并列展示、不直接相减。
    </p>
    <?php if ($summaryRows === []): ?>
        <p class="empty-state">还没有可汇总的材料：先在清单里关联父材料。</p>
    <?php else: ?>
        <div class="table-scroll">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>分类</th>
                        <th>材料编码</th>
                        <th>父材料</th>
                        <th>单位</th>
                        <th class="numeric">清单项</th>
                        <th class="numeric">清单量</th>
                        <th class="numeric">清单收入</th>
                        <th class="numeric">组价单价</th>
                        <th class="numeric">目标成本</th>
                        <th class="numeric">实际（本材料）</th>
                        <th class="numeric">子件已发生</th>
                        <th>状态</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($summaryRows as $row): ?>
                        <?php [$label, $badge] = $statusLabels[$row['status']] ?? ['未知', 'badge-muted']; ?>
                        <tr>
                            <td><span class="muted"><?= $escape($row['category_name']) ?></span></td>
                            <td><?= $escape($row['material_code']) ?></td>
                            <td><?= $escape($row['material_name']) ?></td>
                            <td><?= $escape($row['unit']) ?></td>
                            <td class="numeric"><?= $row['boq_items'] === null ? '<span class="muted">—</span>' : (int) $row['boq_items'] ?></td>
                            <td class="numeric"><?= $renderNumber($row['boq_qty'], 2) ?></td>
                            <td class="numeric"><?= $renderMoney($row['income']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['unit_cost']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['target_cost']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['actual_cost']) ?></td>
                            <td class="numeric"><?= $renderMoney($row['child_actual']) ?></td>
                            <td><span class="badge <?= $badge ?>"><?= $escape($label) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="6">合计</th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['income'] ?? null) ?></th>
                        <th class="numeric muted">—</th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['target'] ?? null) ?></th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['actual'] ?? null) ?></th>
                        <th class="numeric"><?= $renderMoney($summaryTotals['child_actual'] ?? null) ?></th>
                        <th></th>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
    <p class="muted" style="margin:12px 0 0">
        未挂材料的清单：<?= (int) ($summary['unlinked']['items'] ?? 0) ?> 项 ·
        <?= $escape(number_format((float) ($summary['unlinked']['income'] ?? 0), 2)) ?> 元（不计入任何材料）。
        未被清单引用的材料：<?= (int) ($summary['unreferenced_materials'] ?? 0) ?> 条。
        子件已发生是子材料的实际成本合计，单列展示、不折算进父材料，避免用批次金额反推单价造成失真。
    </p>
</section>

<section class="panel">
    <div class="panel-heading">
        <h2>导出原表导入</h2>
        <span class="muted">支持 .xlsx；一个工作表对应一个专业</span>
    </div>
    <?php if (!$canEdit): ?>
        <p class="empty-state">你没有招标清单的编辑权限。</p>
    <?php else: ?>
        <form method="post" enctype="multipart/form-data" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.tender.boq.import">
            <label class="field-wide">清单文件（.xlsx）
                <input type="file" name="boq_file" accept=".xlsx" required>
            </label>
            <div class="field-wide">
                <p class="muted" style="margin:0">
                    按工作表名自动识别专业（装饰/电气/给排水/弱电/暖通），表名需同时含「分部分项」与专业词。
                    未识别的工作表会被跳过并提示，不写入数据。重复导入按项目编码幂等更新，不会产生重复行。
                    导入后材料为空，需要在下方按专业挂接父材料。
                </p>
            </div>
            <div class="field-wide boq-import-actions">
                <button class="button button-primary" type="submit">导入清单</button>
                <button class="button button-secondary" type="submit" form="boq-template-form">下载导入模板</button>
            </div>
        </form>
        <form method="post" id="boq-template-form">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.tender.boq.template">
        </form>
    <?php endif; ?>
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
            <label>综合单价<input type="number" name="unit_price" min="0" step="0.0001" required></label>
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

    <form method="get" class="inline-form" style="margin-bottom:12px">
        <input type="hidden" name="page" value="tender-list">
        <label>按专业筛选<?= $renderDisciplineSelect($disciplines, $filterDiscipline !== '' ? $filterDiscipline : null, true) ?></label>
        <button class="button button-secondary" type="submit">筛选</button>
    </form>

    <?php if ($items === []): ?>
        <p class="empty-state">当前项目尚无招标清单。可上传甲方导出的 xlsx，或手工录入。</p>
    <?php endif; ?>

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
                            <th class="num">综合单价</th>
                            <th class="num">合价</th>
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
                            <tr class="group-row">
                                <th colspan="<?= $canEdit ? 12 : 11 ?>">
                                    <?= $escape($groupPath === '' ? '未分组' : $groupPath) ?>
                                    <span class="muted"><?= count($groupItems) ?> 项 · 小计 <?= $escape(number_format($groupAmount, 2)) ?></span>
                                </th>
                            </tr>
                            <?php foreach ($groupItems as $item): ?>
                                <tr>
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
                                    <?php if ($canEdit): ?><td><button form="<?= $escape($deleteForm) ?>" class="button button-quiet" type="submit" name="delete_item" value="<?= (int) $item['boq_item_id'] ?>">删除</button><?php if ($item['material_id'] !== null): ?><button class="button button-quiet" type="button" data-boq-clear="<?= (int) $item['boq_item_id'] ?>">解除</button><?php endif; ?></td><?php endif; ?>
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
<?php endif; ?>

<?php $content = ob_get_clean(); require dirname(__DIR__, 3) . '/views/layout.php'; ?>
