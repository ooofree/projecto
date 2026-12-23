<?php
ob_start();
require __DIR__ . '/_nav.php';

/**
 * 清单进度驱动器
 *
 * 口径约定（改这个页面之前先读）：
 * - 完成度只属于本表 Tender_Boq_Progress，与工程消项是两套事实，页面上只用只读列并列对照。
 * - 双口径并列：金额加权（报进度/请款）+ 按项完成度（每项权重 1，施工参考）；不按数量、不按单位。
 * - 计划 vs 实际：目标% 由计划起止线性插值到今天，实际% 是人填的完成度。
 * - 库里不留快照，历史由「导出 Excel / 备份 JSON」承担。
 */

$overall = $board['overall'];
$fmt = static fn ($value, int $decimals = 2): string => number_format((float) $value, $decimals);
$pct = static fn (?float $value): string => $value === null ? '未排计划' : number_format($value, 1) . '%';
// CSS 长度不能带千分位逗号，也不能越界：宽度/刻度一律走这两个。
$barWidth = static fn ($value): string => number_format(max(0.0, min(100.0, (float) $value)), 2, '.', '');
$inputValue = static function ($value): string {
    $text = number_format((float) $value, 1, '.', '');
    return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
};
$countText = static function (array $stats): string {
    $items = (int) $stats['items'];

    return $items === 0
        ? '无条目'
        : '已完工 ' . (int) $stats['done'] . '/' . $items . ' 项';
};
$stateChip = static function (string $state, string $label) use ($escape): string {
    return '<span class="boqprog-chip boqprog-chip--' . $escape($state) . '">' . $escape($label) . '</span>';
};
$filterDiscipline = (string) ($filters['discipline'] ?? '');
$filterSearch = (string) ($filters['search'] ?? '');
$showAllGroups = $filterDiscipline !== '' || $filterSearch !== '';

// 批量排期弹窗用的分组清单（专业 + 分组 + 条目数），只喂数据，不参与服务端计算。
$groupOptions = [];
foreach ($board['disciplines'] as $discipline) {
    foreach ($discipline['groups'] as $group) {
        $groupOptions[] = [
            'discipline_code' => $discipline['code'],
            'discipline_name' => $discipline['name'],
            'group_path' => $group['path'],
            'items' => (int) $group['stats']['items'],
        ];
    }
}
?>
<section class="page-heading boqprog-heading">
    <div>
        <p class="eyebrow">项目清单 · 进度</p>
        <h1>清单进度驱动器</h1>
        <p class="muted">
            <?= $escape($currentProject['project_name']) ?> · <?= (int) $board['totalCount'] ?> 条清单项
        </p>
    </div>
</section>

<section class="boqprog-metrics">
    <div class="boqprog-metric boqprog-metric--dual" data-stat-scope="overall">
        <span class="boqprog-metric__label">金额加权</span>
        <div class="boqprog-dual-row">
            <b data-stat="wavg"><?= $pct($overall['wavg']) ?></b>
            <span>目标 <span data-stat="target"><?= $pct($overall['target']) ?></span></span>
        </div>
        <div class="boqprog-bar">
            <span class="boqprog-bar__fill" data-stat-bar="actual" data-empty="<?= ($overall['wavg'] ?? 0) <= 0 ? '1' : '0' ?>" style="width:<?= $barWidth($overall['wavg'] ?? 0) ?>%"></span>
            <?php if ($overall['target'] !== null): ?>
                <span class="boqprog-bar__mark" data-stat-bar="target" style="left:<?= $barWidth($overall['target']) ?>%"></span>
            <?php endif; ?>
        </div>
        <span class="boqprog-metric__sub">
            已完成产值 <span data-stat="doneAmount"><?= $fmt($overall['doneAmount']) ?></span> /
            清单合价 <span data-stat="amount"><?= $fmt($overall['amount']) ?></span> 元
        </span>
    </div>

    <div class="boqprog-metric boqprog-metric--count" data-stat-scope="overall">
        <span class="boqprog-metric__label">按项完成度</span>
        <div class="boqprog-dual-row">
            <b data-stat="countWavg"><?= $pct($overall['countWavg']) ?></b>
        </div>
        <div class="boqprog-bar">
            <span class="boqprog-bar__fill boqprog-bar__fill--alt" data-stat-bar="count" data-empty="<?= ($overall['countWavg'] ?? 0) <= 0 ? '1' : '0' ?>" style="width:<?= $barWidth($overall['countWavg'] ?? 0) ?>%"></span>
        </div>
        <span class="boqprog-metric__sub" data-stat="countText"><?= $escape($countText($overall)) ?></span>
    </div>

    <div class="boqprog-metric" data-stat-scope="overall">
        <span class="boqprog-metric__label">条目状态（<?= (int) $overall['items'] ?> 条）</span>
        <div class="boqprog-chips">
            <span class="boqprog-chip boqprog-chip--done">已完成 <span data-stat="done"><?= (int) $overall['done'] ?></span></span>
            <span class="boqprog-chip boqprog-chip--doing">进行中 <span data-stat="doing"><?= (int) $overall['doing'] ?></span></span>
            <span class="boqprog-chip boqprog-chip--lagging">滞后 <span data-stat="lagging"><?= (int) $overall['lagging'] ?></span></span>
            <span class="boqprog-chip boqprog-chip--overdue">逾期未开始 <span data-stat="overdue"><?= (int) $overall['overdue'] ?></span></span>
            <span class="boqprog-chip boqprog-chip--todo">未开始 <span data-stat="todo"><?= (int) $overall['todo'] ?></span></span>
            <span class="boqprog-chip boqprog-chip--ghost">未排计划 <span data-stat="unplanned"><?= (int) $overall['unplanned'] ?></span></span>
        </div>
    </div>

    <div class="boqprog-metric">
        <span class="boqprog-metric__label">计划窗口</span>
        <span class="boqprog-metric__value" style="font-size:15px;line-height:1.5">
            <?= $escape(($overall['planStart'] ?? '—') . ' → ' . ($overall['planEnd'] ?? '—')) ?>
        </span>
        <span class="boqprog-metric__sub">今天 <?= $escape($board['today']) ?></span>
    </div>
</section>

<div class="boqprog-toolbar">
    <form method="get" class="boqprog-toolbar__filter">
        <input type="hidden" name="page" value="boq-progress">
        <select name="discipline" aria-label="按专业筛选" onchange="this.form.submit()">
            <option value="">全部专业</option>
            <?php foreach ($disciplines as $discipline): ?>
                <option value="<?= $escape($discipline['discipline_code']) ?>"<?= $filterDiscipline === $discipline['discipline_code'] ? ' selected' : '' ?>>
                    <?= $escape($discipline['discipline_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <input type="search" name="search" value="<?= $escape($filterSearch) ?>" placeholder="搜索编码 / 名称 / 分组 / 备注" autocomplete="off">
        <button class="button button-secondary" type="submit">筛选</button>
        <?php if ($showAllGroups): ?>
            <a class="button button-quiet" href="?page=boq-progress">清除筛选</a>
            <span class="muted">显示 <?= (int) $board['visibleCount'] ?> / <?= (int) $board['totalCount'] ?> 条</span>
        <?php endif; ?>
    </form>

    <span class="boqprog-toolbar__spacer"></span>

    <?php if ($board['disciplines'] !== []): ?>
        <button class="button button-quiet" type="button" data-groups-expand>展开全部</button>
        <button class="button button-quiet" type="button" data-groups-collapse>收起全部</button>
        <button class="button button-quiet" type="button" data-desc-toggle aria-pressed="false">描述全文</button>
    <?php endif; ?>

    <?php if ($canEdit): ?>
        <span class="boqprog-save-state" data-save-state aria-live="polite"></span>
        <button class="button button-secondary" type="button" data-save-all hidden>立即保存</button>
        <button class="button button-secondary" type="button" data-plan-open>按分组排期</button>
    <?php endif; ?>

    <button class="button button-secondary" type="button" data-image-export-open>导出形象进度单</button>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.tender.boq.progress.export">
        <input type="hidden" name="discipline_code" value="<?= $escape($filterDiscipline) ?>">
        <button class="button button-secondary" type="submit">导出 Excel</button>
    </form>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.tender.boq.progress.backup">
        <button class="button button-secondary" type="submit">备份 JSON</button>
    </form>

    <?php if ($canEdit): ?>
        <form method="post" enctype="multipart/form-data" data-restore-form>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.tender.boq.progress.restore">
            <label class="button button-quiet" style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                恢复备份
                <input type="file" name="progress_file" accept=".json,application/json" data-restore-input hidden>
            </label>
        </form>
        <form method="post" data-reset-form>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="material.tender.boq.progress.reset">
            <button class="button button-quiet" type="submit" data-reset-button>清空本项目进度</button>
        </form>
    <?php endif; ?>
</div>

<?php if ($board['disciplines'] === []): ?>
    <section class="panel boqprog-empty">
        当前项目还没有清单项，或筛选条件下没有匹配项。请先在<a href="?page=tender-list">招标清单</a>导入清单。
    </section>
<?php endif; ?>

<?php foreach ($board['disciplines'] as $discipline): ?>
    <?php $dStats = $discipline['stats']; ?>
    <section class="boqprog-discipline" data-stat-scope="disc:<?= $escape($discipline['code']) ?>">
        <div class="boqprog-discipline__head">
            <div class="boqprog-discipline__title">
                <span class="boqprog-discipline__name"><?= $escape($discipline['name']) ?></span>
                <span class="boqprog-discipline__meta"><?= (int) $dStats['items'] ?> 条 · 合价 <?= $fmt($dStats['amount']) ?> 元</span>
            </div>
            <div class="boqprog-discipline__bars">
                <div class="boqprog-bar">
                    <span class="boqprog-bar__fill" data-stat-bar="actual" data-empty="<?= ($dStats['wavg'] ?? 0) <= 0 ? '1' : '0' ?>" style="width:<?= $barWidth($dStats['wavg'] ?? 0) ?>%"></span>
                    <?php if ($dStats['target'] !== null): ?>
                        <span class="boqprog-bar__mark" data-stat-bar="target" style="left:<?= $barWidth($dStats['target']) ?>%"></span>
                    <?php endif; ?>
                </div>
                <div class="boqprog-bar boqprog-bar--thin">
                    <span class="boqprog-bar__fill boqprog-bar__fill--alt" data-stat-bar="count" data-empty="<?= ($dStats['countWavg'] ?? 0) <= 0 ? '1' : '0' ?>" style="width:<?= $barWidth($dStats['countWavg'] ?? 0) ?>%"></span>
                </div>
            </div>
            <div class="boqprog-discipline__numbers">
                <span>金额加权 <b data-stat="wavg"><?= $pct($dStats['wavg']) ?></b></span>
                <span>目标 <span data-stat="target"><?= $pct($dStats['target']) ?></span></span>
                <span>按项 <span data-stat="countWavg"><?= $pct($dStats['countWavg']) ?></span></span>
                <span data-stat="countText"><?= $escape($countText($dStats)) ?></span>
            </div>
        </div>

        <?php foreach ($discipline['groups'] as $group): ?>
            <?php
            $stats = $group['stats'];
            $scope = 'group:' . $discipline['code'] . '|' . $group['path'];
            // 默认统一收起（不再按「有没有进行中」各开一半）；筛选时统一展开看结果。
            // 用户手动开合的记忆由前端按项目存在浏览器里，刷新后原样恢复。
            $open = $showAllGroups;
            ?>
            <div class="boqprog-group" data-group-card
                 data-scope="<?= $escape($scope) ?>"
                 data-group="<?= $escape($group['path']) ?>"
                 data-discipline="<?= $escape($discipline['code']) ?>"
                 data-open="<?= $open ? 1 : 0 ?>">
                <div class="boqprog-group__head" data-group-toggle tabindex="0" role="button" aria-expanded="<?= $open ? 'true' : 'false' ?>">
                    <div class="boqprog-group__title">
                        <span class="boqprog-group__chevron" aria-hidden="true">▶</span>
                        <span class="boqprog-group__path" title="<?= $escape($group['path']) ?>">
                            <?php if ($group['segments']['family'] !== ''): ?>
                                <span class="boqprog-group__family"><?= $escape($group['segments']['family']) ?> /</span>
                            <?php endif; ?>
                            <?= $escape($group['segments']['leaf']) ?>
                        </span>
                        <span class="boqprog-chip boqprog-chip--ghost"><?= (int) $stats['items'] ?> 条</span>
                    </div>
                    <div class="boqprog-group__bars">
                        <div class="boqprog-bar">
                            <span class="boqprog-bar__fill" data-stat-bar="actual" data-empty="<?= ($stats['wavg'] ?? 0) <= 0 ? '1' : '0' ?>" style="width:<?= $barWidth($stats['wavg'] ?? 0) ?>%"></span>
                            <?php if ($stats['target'] !== null): ?>
                                <span class="boqprog-bar__mark" data-stat-bar="target" style="left:<?= $barWidth($stats['target']) ?>%"></span>
                            <?php endif; ?>
                        </div>
                        <div class="boqprog-group__numbers">
                            <span>金额加权 <b data-stat="wavg"><?= $pct($stats['wavg']) ?></b></span>
                            <span>目标 <b data-stat="target"><?= $pct($stats['target']) ?></b></span>
                            <span>按项 <b data-stat="countWavg"><?= $pct($stats['countWavg']) ?></b></span>
                            <span>产值 <b data-stat="doneAmount"><?= $fmt($stats['doneAmount']) ?></b> / <?= $fmt($stats['amount']) ?></span>
                            <span data-stat="countText"><?= $escape($countText($stats)) ?></span>
                            <?php if ($group['closeout']['total'] > 0): ?>
                                <span>消项 <?= (int) $group['closeout']['done'] ?>/<?= (int) $group['closeout']['total'] ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="boqprog-group__side">
                        <?php
                        $groupChip = 'todo';
                        $groupChipText = '未启动';
                        if ($stats['items'] > 0 && $stats['done'] === $stats['items']) {
                            $groupChip = 'done';
                            $groupChipText = '全部完成';
                        } elseif ($stats['done'] + $stats['doing'] > 0) {
                            $groupChip = 'doing';
                            $groupChipText = '在推进';
                        }
                        ?>
                        <?= $stateChip($groupChip, $groupChipText) ?>
                        <?php if ($canEdit): ?>
                            <button class="button button-quiet" type="button" data-plan-group="<?= $escape($group['path']) ?>" data-plan-discipline="<?= $escape($discipline['code']) ?>" style="padding:3px 8px;font-size:12px">排期</button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="boqprog-group__body">
                    <?php foreach ($group['rows'] as $row): ?>
                        <?php
                        $deviation = $row['target'] === null ? null : round((float) $row['percent'] - (float) $row['target'], 1);
                        // 偏差按「正绿负红」着色，0 与未排计划不着色（与全局 .is-pos / .is-neg 同一套）。
                        $devClass = $deviation === null ? '' : ($deviation > 0.049 ? 'is-pos' : ($deviation < -0.049 ? 'is-neg' : ''));
                        $closeoutText = '';
                        ?>
                        <div class="boqprog-row"
                             data-row
                             data-item="<?= (int) $row['boq_item_id'] ?>"
                             data-percent="<?= $barWidth($row['percent']) ?>"
                             data-plan-start="<?= $escape($row['planned_start_date'] ?? '') ?>"
                             data-plan-end="<?= $escape($row['planned_end_date'] ?? '') ?>"
                             data-note="<?= $escape((string) ($row['note'] ?? '')) ?>"
                             data-dirty="0">
                            <div class="boqprog-row__main">
                                <span class="boqprog-row__seq"><?= (int) $row['seq_no'] ?></span>
                                <div style="min-width:0">
                                    <div class="boqprog-row__name" title="<?= $escape($row['item_name']) ?>"><?= $escape($row['item_name']) ?></div>
                                    <div class="boqprog-row__meta">
                                        <?= $escape($row['item_code']) ?> · <?= $escape($row['unit']) ?>
                                        · <?= $fmt($row['quantity'], 2) ?> × <?= $fmt($row['unit_price'], 2) ?>
                                        = <?= $fmt($row['amount']) ?> 元
                                        <?php if ($row['updated_by_name'] !== null): ?>
                                            · <?= $escape((string) $row['updated_by_name']) ?> <?= $escape(substr((string) $row['updated_at'], 5, 11)) ?>
                                        <?php endif; ?>
                                    </div>
                                    <?php
                                    // 清单项特征描述（work_desc）：与参考页一致地展示出来。
                                    // 默认收成两行，点一下展开全文；空描述不占位。
                                    $desc = trim((string) ($row['work_desc'] ?? ''));
                                    ?>
                                    <?php if ($desc !== ''): ?>
                                        <div class="boqprog-row__desc" data-row-desc data-open="0" title="<?= $escape($desc) ?>"><span class="boqprog-row__desc-tag">特征：</span><?= $escape($desc) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="boqprog-row__control">
                                <?php if ($canEdit): ?>
                                    <div class="boqprog-slider" data-slider style="--p:<?= $inputValue($row['percent']) ?>">
                                        <span class="boqprog-slider__track">
                                            <span class="boqprog-slider__fill" data-row-bar data-empty="<?= (float) $row['percent'] <= 0 ? '1' : '0' ?>"></span>
                                        </span>
                                        <span class="boqprog-slider__thumb" aria-hidden="true"></span>
                                        <input type="range" min="0" max="100" step="1" value="<?= $inputValue($row['percent']) ?>"
                                               data-percent-range aria-label="完成度滑块">
                                    </div>
                                    <input type="number" min="0" max="100" step="1" value="<?= $inputValue($row['percent']) ?>"
                                           data-percent-number aria-label="完成度百分比">
                                    <span class="boqprog-quick">
                                        <?php foreach ([0, 25, 50, 75, 100] as $quick): ?>
                                            <button type="button" data-quick="<?= $quick ?>"><?= $quick ?></button>
                                        <?php endforeach; ?>
                                    </span>
                                <?php else: ?>
                                    <div class="boqprog-bar" style="flex:1">
                                        <span class="boqprog-bar__fill" data-empty="<?= (float) $row['percent'] <= 0 ? '1' : '0' ?>" style="width:<?= $barWidth($row['percent']) ?>%"></span>
                                    </div>
                                    <b style="font-variant-numeric:tabular-nums"><?= $pct((float) $row['percent']) ?></b>
                                <?php endif; ?>
                            </div>

                            <div class="boqprog-row__plan">
                                <?php if ($canEdit): ?>
                                    <input type="date" value="<?= $escape($row['planned_start_date'] ?? '') ?>" data-plan-start-input aria-label="计划开始">
                                    <span>→</span>
                                    <input type="date" value="<?= $escape($row['planned_end_date'] ?? '') ?>" data-plan-end-input aria-label="计划完成">
                                <?php else: ?>
                                    <span><?= $escape(($row['planned_start_date'] ?? '') !== '' ? $row['planned_start_date'] : '未排') ?></span>
                                    <span>→</span>
                                    <span><?= $escape(($row['planned_end_date'] ?? '') !== '' ? $row['planned_end_date'] : '未排') ?></span>
                                <?php endif; ?>
                            </div>

                            <div class="boqprog-row__state">
                                <span data-state><?= $stateChip($row['state'], $row['stateLabel']) ?></span>
                                <span class="boqprog-delta" data-delta>
                                    <?= $row['target'] === null ? '未排计划' : '目标 ' . $fmt($row['target'], 1) . '%' . ($deviation === null ? '' : ' · 偏差 <span class="' . $devClass . '">' . ($deviation > 0 ? '+' : '') . $fmt($deviation, 1) . '</span>') ?>
                                </span>
                            </div>

                            <div class="boqprog-row__note">
                                <?php if ($canEdit): ?>
                                    <input type="text" maxlength="255" value="<?= $escape((string) ($row['note'] ?? '')) ?>" placeholder="备注" data-note-input aria-label="备注">
                                <?php else: ?>
                                    <span class="muted"><?= $escape((string) ($row['note'] ?? '')) ?></span>
                                <?php endif; ?>
                            </div>

                            <div class="boqprog-row__actions">
                                <?php if ($canEdit): ?>
                                    <span class="boqprog-row__flag" data-row-flag aria-live="polite"></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>

<dialog class="edit-dialog" data-image-export-dialog>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.tender.boq.progress.image_export">
        <div style="padding:var(--space-4);display:grid;gap:var(--space-3);min-width:min(340px,84vw)">
            <h3 style="margin:0">导出形象进度确认单</h3>
            <label>起始日期<input type="date" name="from" value="<?= $escape(substr((string) $board['today'], 0, 7) . '-01') ?>"></label>
            <label>截止日期<input type="date" name="to" value="<?= $escape((string) $board['today']) ?>"></label>
            <div class="dialog-actions">
                <button class="button button-quiet" type="button" data-image-export-close>取消</button>
                <button class="button button-primary" type="submit">导出</button>
            </div>
        </div>
    </form>
</dialog>

<?php if ($canEdit): ?>
<dialog class="edit-dialog" data-plan-dialog>
    <form method="post" data-plan-form>
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="material.tender.boq.progress.plan">
        <div style="padding:var(--space-4);display:grid;gap:var(--space-3);min-width:min(380px,84vw)">
            <div>
                <h3 style="margin:0 0 4px">按分组排期</h3>
                <p class="muted" style="margin:0">一次给整组下发计划起止，只改计划日期，不动完成度和备注。</p>
            </div>
            <label>专业
                <select name="discipline_code" data-plan-discipline-select>
                    <option value="">跨全部专业</option>
                    <?php foreach ($disciplines as $discipline): ?>
                        <option value="<?= $escape($discipline['discipline_code']) ?>"><?= $escape($discipline['discipline_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>分组
                <select name="group_path" data-plan-group-select required></select>
            </label>
            <label>计划开始<input type="date" name="planned_start_date" data-plan-start-field></label>
            <label>计划完成<input type="date" name="planned_end_date" data-plan-end-field></label>
            <p class="muted" data-plan-hint style="margin:0"></p>
            <div class="dialog-actions">
                <button class="button button-quiet" type="button" data-plan-close>取消</button>
                <button class="button button-quiet" type="submit" name="clear_plan" value="1">清除此组排期</button>
                <button class="button button-primary" type="submit">保存排期</button>
            </div>
        </div>
    </form>
</dialog>

<script type="application/json" id="boq-progress-config"><?= json_encode([
    'action' => 'material.tender.boq.progress',
    'csrf' => $csrfToken,
    'groups' => $groupOptions,
    // 折叠状态的记忆按项目分键；筛选视图由服务端统一展开，前端不再套用记忆。
    'projectId' => (int) ($currentProject['project_id'] ?? 0),
    'filterActive' => $showAllGroups,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>

<?php
$content = ob_get_clean();
$pageStyles = [['module' => 'material.management', 'file' => 'boq-progress.css', 'version' => $moduleAssetVersions['boq-progress.css'] ?? '0']];
$pageScripts = [['module' => 'material.management', 'file' => 'boq-progress.js', 'version' => $moduleAssetVersions['boq-progress.js'] ?? '0']];
require dirname(__DIR__, 3) . '/views/layout.php';
?>
