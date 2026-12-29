<?php
/**
 * 我的报销 — 详情、修改、状态操作与收据凭证。
 *
 * 数据契约：49_Project_O_个人报销台账_设计与交付记录.md §8.3。
 * 本视图不查询数据库；金额按“分”整数换算与格式化。
 */
ob_start();
$escape = [\ProjectO\Support::class, 'escape'];

$title = '我的报销';

/* --------------------------------------------------------------------------
 * 视图数据兜底与归一化（只使用插件传入的契约变量）
 * ----------------------------------------------------------------------- */
$defaultCategoryLabels = [
    'transport' => '交通出行',
    'meal' => '餐饮',
    'accommodation' => '住宿',
    'materials' => '材料采购',
    'tools' => '工具耗材',
    'communication' => '通讯',
    'office' => '办公',
    'other' => '其他',
];
$defaultStatusLabels = ['pending' => '待报销', 'reimbursed' => '已报销'];

$categoryLabels = (is_array($categoryLabels ?? null) && $categoryLabels !== [])
    ? $categoryLabels
    : $defaultCategoryLabels;
$statusLabels = (is_array($statusLabels ?? null) && $statusLabels !== [])
    ? $statusLabels
    : $defaultStatusLabels;
$canEdit = (bool) ($canEdit ?? false);
$csrfToken = is_string($csrfToken ?? null) ? $csrfToken : '';
$today = (is_string($today ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) === 1)
    ? $today
    : \ProjectO\Support::nowLocal('Y-m-d');

// 项目选项：无 view_projects 权限时为空；项目名不经由本视图查询。
$projectOptionsIn = is_array($projectOptions ?? null) ? $projectOptions : [];
$projectOptions = [];
foreach ($projectOptionsIn as $option) {
    if (!is_array($option)) {
        continue;
    }
    $optionValue = (int) ($option['value'] ?? 0);
    if ($optionValue <= 0) {
        continue;
    }
    $optionLabel = trim((string) ($option['label'] ?? ''));
    if ($optionLabel === '') {
        $optionLabel = '项目 #' . $optionValue;
    }
    $optionArchived = !empty($option['archived']);
    if ($optionArchived && mb_strpos($optionLabel, '已归档') === false) {
        $optionLabel .= '（已归档）';
    }
    $projectOptions[] = [
        'value' => $optionValue,
        'label' => $optionLabel,
        'status' => (string) ($option['status'] ?? ''),
        'archived' => $optionArchived,
    ];
}
$projectLabelsIn = is_array($projectLabels ?? null) ? $projectLabels : [];
$projectLabels = [];
foreach ($projectLabelsIn as $projectId => $projectLabel) {
    $projectId = (int) $projectId;
    if ($projectId > 0 && is_scalar($projectLabel)) {
        $projectLabels[$projectId] = (string) $projectLabel;
    }
}

// 币种：code => 标签；默认币种必须存在于可用币种中。
$currenciesIn = is_array($currencies ?? null) ? $currencies : [];
$currencies = [];
foreach ($currenciesIn as $code => $label) {
    $code = strtoupper(trim((string) $code));
    if ($code === '') {
        continue;
    }
    $label = is_scalar($label) ? trim((string) $label) : '';
    $currencies[$code] = $label !== '' ? $label : $code;
}
if ($currencies === []) {
    $currencies = ['CNY' => '人民币（CNY）'];
}
$defaultCurrency = strtoupper(trim((string) ($defaultCurrency ?? 'CNY')));
if ($defaultCurrency === '' || !isset($currencies[$defaultCurrency])) {
    $defaultCurrency = isset($currencies['CNY']) ? 'CNY' : (string) array_key_first($currencies);
}

// 记录与收据。
$record = is_array($record ?? null) ? $record : [];
$recordId = (int) ($record['record_id'] ?? 0);
$hasRecord = $recordId > 0;
$receiptsIn = is_array($receipts ?? null) ? $receipts : [];
$receipts = [];
foreach ($receiptsIn as $receipt) {
    if (is_array($receipt)) {
        $receipts[] = $receipt;
    }
}
$imageStorageReady = (bool) ($imageStorageReady ?? false);
$maxReceipts = max(1, (int) ($maxReceipts ?? 10));
$receiptCount = max(0, (int) ($receiptCount ?? count($receipts)));
$hasReceiptCapacity = $receiptCount < $maxReceipts;
$receiptsRemaining = max(0, $maxReceipts - $receiptCount);

$recordStatus = (string) ($record['status'] ?? '');
$isPending = $recordStatus === 'pending';
$isReimbursed = $recordStatus === 'reimbursed';
$statusLabel = (string) ($statusLabels[$recordStatus] ?? $recordStatus);
$statusBadgeClass = $isPending
    ? 'is-amber'
    : ($isReimbursed ? 'is-green' : 'is-neutral');

$expenseDate = (string) ($record['expense_date'] ?? '');
$categoryKey = (string) ($record['category'] ?? '');
$categoryLabel = (string) ($categoryLabels[$categoryKey] ?? $categoryKey);
$purpose = (string) ($record['purpose'] ?? '');
$merchant = trim((string) ($record['merchant'] ?? ''));
$note = (string) ($record['note'] ?? '');
$projectId = (int) ($record['project_id'] ?? 0);
$projectLabel = $projectId > 0
    ? ($projectLabels[$projectId] ?? ('项目 #' . $projectId))
    : '';
$currencyCode = strtoupper(trim((string) ($record['currency_code'] ?? '')));
$currencyLabel = $currencyCode !== '' ? ($currencies[$currencyCode] ?? $currencyCode) : '';
$reimbursedDate = is_string($record['reimbursed_date'] ?? null) ? trim($record['reimbursed_date']) : '';
$reimbursementRef = is_string($record['reimbursement_ref'] ?? null) ? trim($record['reimbursement_ref']) : '';
$createdDisplay = is_string($record['created_at'] ?? null) && $record['created_at'] !== ''
    ? \ProjectO\Support::formatDateTime($record['created_at'])
    : '';
$updatedDisplay = is_string($record['updated_at'] ?? null) && $record['updated_at'] !== ''
    ? \ProjectO\Support::formatDateTime($record['updated_at'])
    : '';

/* --------------------------------------------------------------------------
 * 金额与展示辅助
 * ----------------------------------------------------------------------- */
$formatCents = static function (int $cents): string {
    $negative = $cents < 0;
    $absolute = $negative ? -$cents : $cents;

    return ($negative ? '-' : '')
        . number_format(intdiv($absolute, 100))
        . '.'
        . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
};

$formatCentsPlain = static function (int $cents): string {
    $negative = $cents < 0;
    $absolute = $negative ? -$cents : $cents;

    return ($negative ? '-' : '')
        . intdiv($absolute, 100)
        . '.'
        . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
};

// 记录金额是 DECIMAL 字符串；先按字符串精确换算为“分”，再格式化显示/回填。
$amountToCents = static function (mixed $amount): ?int {
    if (is_int($amount)) {
        $text = $amount . '.00';
    } elseif (is_float($amount)) {
        $text = number_format($amount, 2, '.', '');
    } elseif (is_string($amount)) {
        $text = trim($amount);
    } else {
        return null;
    }
    if (preg_match('/^(-)?(\d{1,15})(?:\.(\d{1,2}))?$/', $text, $matches) !== 1) {
        return null;
    }
    $cents = ((int) $matches[2]) * 100 + (int) str_pad($matches[3] ?? '', 2, '0', STR_PAD_RIGHT);

    return $matches[1] === '-' ? -$cents : $cents;
};

$formatFileSize = static function (int $bytes): string {
    if ($bytes <= 0) {
        return '0 KB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    return number_format($bytes / 1024, 1) . ' KB';
};

$amountCents = $amountToCents($record['amount'] ?? null);
$amountDisplay = $amountCents !== null ? $formatCents($amountCents) : (string) ($record['amount'] ?? '');
$amountInput = $amountCents !== null ? $formatCentsPlain($amountCents) : '';

$amountHtml = $amountDisplay !== ''
    ? '<span class="reimb-amount">' . $escape($amountDisplay) . '</span>'
        . ($currencyCode !== ''
            ? ' <span class="reimb-currency" title="' . $escape($currencyLabel) . '">' . $escape($currencyCode) . '</span>'
            : '')
    : '<span class="muted">—</span>';
$expenseDateHtml = $expenseDate !== ''
    ? '<time datetime="' . $escape($expenseDate) . '">' . $escape($expenseDate) . '</time>'
    : '<span class="muted">—</span>';
$reimbursedDateHtml = $reimbursedDate !== ''
    ? '<time datetime="' . $escape($reimbursedDate) . '">' . $escape($reimbursedDate) . '</time>'
    : '<span class="muted">—</span>';

// 编辑表单下拉项的兜底：历史记录的类别/币种/项目若不在当前选项中，仍应原样保留并可回填。
$editCategoryOptions = $categoryLabels;
if ($categoryKey !== '' && !isset($editCategoryOptions[$categoryKey])) {
    $editCategoryOptions[$categoryKey] = $categoryKey;
}
$editCurrency = $currencyCode !== '' ? $currencyCode : $defaultCurrency;
$editCurrencyOptions = $currencies;
if ($editCurrency !== '' && !isset($editCurrencyOptions[$editCurrency])) {
    $editCurrencyOptions = [$editCurrency => $editCurrency] + $editCurrencyOptions;
}
$recordProjectInOptions = false;
if ($projectId > 0) {
    foreach ($projectOptions as $option) {
        if ($option['value'] === $projectId) {
            $recordProjectInOptions = true;
            break;
        }
    }
}

$detailSubtitle = $hasRecord
    ? '记录 #' . $recordId . ' · 仅本人可见；已报销仅表示本人确认收到报销款，不代表公司财务审批/入账；已报销记录锁定，如需更正请先恢复为待报销。'
    : '仅本人可见；记录垫付与报销进度。';
?>
<section class="page-heading reimb-heading">
    <div>
        <p class="eyebrow">个人事务 · 费用报销</p>
        <h1>报销详情</h1>
        <p class="muted"><?= $escape($detailSubtitle) ?></p>
    </div>
    <div class="reimb-heading-actions">
        <a class="button button-secondary" href="?page=reimbursements">← 返回我的报销</a>
    </div>
</section>

<?php if (!$hasRecord): ?>
    <div class="notice notice-error reimb-not-found">未找到该报销记录，或该记录已不存在。请返回列表重新选择。</div>
<?php else: ?>
    <section class="panel reimb-detail-panel" aria-labelledby="reimb-detail-title">
        <div class="panel-body">
            <div class="reimb-detail-head">
                <div class="reimb-detail-headline">
                    <p class="eyebrow">报销记录 #<?= (int) $recordId ?></p>
                    <h2 class="reimb-detail-title" id="reimb-detail-title"><?= $escape($purpose !== '' ? $purpose : '（无事由）') ?></h2>
                    <div class="reimb-detail-badges">
                        <span class="status-badge <?= $statusBadgeClass ?>"><?= $escape($statusLabel !== '' ? $statusLabel : '未知') ?></span>
                        <span class="reimb-category"><?= $escape($categoryLabel !== '' ? $categoryLabel : '未分类') ?></span>
                    </div>
                </div>
                <div class="reimb-detail-total">
                    <span class="reimb-detail-amount"><?= $escape($amountDisplay !== '' ? $amountDisplay : '—') ?></span>
                    <?php if ($currencyCode !== ''): ?>
                        <span class="reimb-currency" title="<?= $escape($currencyLabel) ?>"><?= $escape($currencyCode) ?></span>
                    <?php endif; ?>
                    <span class="reimb-detail-date">发生日期 <?= $expenseDateHtml ?></span>
                </div>
            </div>

            <dl class="reimb-info">
                <div class="reimb-info-item">
                    <dt>发生日期</dt>
                    <dd><?= $expenseDateHtml ?></dd>
                </div>
                <div class="reimb-info-item">
                    <dt>类别</dt>
                    <dd><span class="reimb-category"><?= $escape($categoryLabel !== '' ? $categoryLabel : '未分类') ?></span></dd>
                </div>
                <div class="reimb-info-item">
                    <dt>金额</dt>
                    <dd><?= $amountHtml ?></dd>
                </div>
                <div class="reimb-info-item">
                    <dt>项目</dt>
                    <dd><?= $projectId > 0 ? $escape($projectLabel) : '<span class="muted">未关联项目</span>' ?></dd>
                </div>
                <div class="reimb-info-item">
                    <dt>商户</dt>
                    <dd><?= $merchant !== '' ? $escape($merchant) : '<span class="muted">—</span>' ?></dd>
                </div>
                <div class="reimb-info-item">
                    <dt>记录时间</dt>
                    <dd><?= $createdDisplay !== '' ? $escape($createdDisplay) : '<span class="muted">—</span>' ?></dd>
                </div>
                <div class="reimb-info-item">
                    <dt>最近更新</dt>
                    <dd><?= $updatedDisplay !== '' ? $escape($updatedDisplay) : '<span class="muted">—</span>' ?></dd>
                </div>
                <?php if ($isReimbursed): ?>
                    <div class="reimb-info-item">
                        <dt>报销日期</dt>
                        <dd><?= $reimbursedDateHtml ?></dd>
                    </div>
                    <div class="reimb-info-item">
                        <dt>报销单号 / 收款说明</dt>
                        <dd><?= $reimbursementRef !== '' ? $escape($reimbursementRef) : '<span class="muted">—</span>' ?></dd>
                    </div>
                <?php endif; ?>
                <div class="reimb-info-item reimb-info-full">
                    <dt>事由</dt>
                    <dd class="reimb-info-long"><?= $purpose !== '' ? $escape($purpose) : '<span class="muted">—</span>' ?></dd>
                </div>
                <div class="reimb-info-item reimb-info-full">
                    <dt>备注</dt>
                    <dd class="reimb-info-long"><?= $note !== '' ? nl2br($escape($note)) : '<span class="muted">—</span>' ?></dd>
                </div>
            </dl>

            <?php if ($canEdit && $isPending): ?>
                <details class="record-tools reimb-edit-tools">
                    <summary>修改记录</summary>
                    <form method="post" action="" class="form-grid record-form reimb-edit-form">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                        <input type="hidden" name="action" value="reimbursement.save">
                        <input type="hidden" name="record_id" value="<?= (int) $recordId ?>">
                        <label>
                            发生日期
                            <input type="date" name="expense_date" value="<?= $escape($expenseDate) ?>" required>
                        </label>
                        <label>
                            类别
                            <select name="category" required>
                                <option value="">请选择类别</option>
                                <?php foreach ($editCategoryOptions as $editCategoryValue => $editCategoryLabel): ?>
                                    <option value="<?= $escape((string) $editCategoryValue) ?>" <?= $categoryKey === (string) $editCategoryValue ? 'selected' : '' ?>><?= $escape((string) $editCategoryLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            金额
                            <input type="number" name="amount" step="0.01" min="0.01" max="999999999.99" inputmode="decimal" value="<?= $escape($amountInput) ?>" required autocomplete="off">
                        </label>
                        <label>
                            币种
                            <select name="currency_code" required>
                                <?php foreach ($editCurrencyOptions as $editCurrencyCode => $editCurrencyLabel): ?>
                                    <option value="<?= $escape((string) $editCurrencyCode) ?>" <?= $editCurrency === (string) $editCurrencyCode ? 'selected' : '' ?>><?= $escape((string) $editCurrencyLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?php if ($projectOptions !== []): ?>
                            <label class="field-wide">
                                项目（可选）
                                <select name="project_id">
                                    <option value="">不关联项目</option>
                                    <?php if ($projectId > 0 && !$recordProjectInOptions): ?>
                                        <option value="<?= (int) $projectId ?>" selected><?= $escape($projectLabel !== '' ? $projectLabel : ('项目 #' . $projectId)) ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($projectOptions as $option): ?>
                                        <option value="<?= (int) $option['value'] ?>" <?= $projectId === $option['value'] ? 'selected' : '' ?>><?= $escape($option['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php elseif ($projectId > 0): ?>
                            <p class="muted field-wide reimb-project-locked">关联项目：<?= $escape($projectLabel) ?>。当前账号没有项目查看权限，此表单不显示项目选择。</p>
                        <?php endif; ?>
                        <label class="field-wide">
                            事由
                            <input type="text" name="purpose" maxlength="200" value="<?= $escape($purpose) ?>" required autocomplete="off">
                        </label>
                        <label>
                            商户（可选）
                            <input type="text" name="merchant" maxlength="120" value="<?= $escape($merchant) ?>" autocomplete="off">
                        </label>
                        <label>
                            备注（可选）
                            <textarea name="note" rows="2" maxlength="1000"><?= $escape($note) ?></textarea>
                        </label>
                        <div class="field-wide reimb-form-actions">
                            <button class="button button-primary" type="submit">保存修改</button>
                            <span class="muted">仅待报销记录可修改；保存后保留原收据与登记时间。</span>
                        </div>
                    </form>
                </details>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel reimb-actions-panel" aria-labelledby="reimb-actions-title">
        <div class="panel-heading">
            <h2 id="reimb-actions-title">状态与操作</h2>
        </div>
        <div class="panel-body">
            <?php if ($isReimbursed): ?>
                <p class="notice notice-info reimb-lock-notice">已报销记录已锁定，如需更正请先恢复为待报销。修改、删除与收据增删均已关闭。</p>
            <?php endif; ?>
            <?php if (!$canEdit): ?>
                <p class="notice notice-info reimb-readonly">当前账号仅有查看权限，可查看记录与收据；修改、删除、状态变更与收据上传需要“登记我的报销”权限。</p>
            <?php elseif ($isPending): ?>
                <form method="post" action="" class="form-grid reimb-reimburse-form" data-confirm="确认已收到这笔报销款并标记为已报销？标记后记录内容锁定，更正前需先恢复为待报销。">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="reimbursement.reimburse">
                    <input type="hidden" name="record_id" value="<?= (int) $recordId ?>">
                    <label>
                        报销日期
                        <input type="date" name="reimbursed_date" value="<?= $escape($today) ?>" min="<?= $escape($expenseDate) ?>" required>
                    </label>
                    <label>
                        报销单号 / 收款说明（可选）
                        <input type="text" name="reimbursement_ref" maxlength="100" placeholder="如：2026-12 报销单号" autocomplete="off">
                    </label>
                    <p class="muted field-wide reimb-action-hint">标记后记录内容锁定，不能再修改、删除或增删收据；如填错可恢复为待报销。报销日期不得早于发生日期<?= $expenseDate !== '' ? '（' . $escape($expenseDate) . '）' : '' ?>。</p>
                    <div class="field-wide reimb-form-actions">
                        <button class="button button-primary" type="submit">标记已报销</button>
                    </div>
                </form>
                <form method="post" action="" class="reimb-delete-form" data-confirm="删除后，该报销记录及其全部收据图片将一并删除，且无法恢复。确定删除？">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="reimbursement.delete">
                    <input type="hidden" name="record_id" value="<?= (int) $recordId ?>">
                    <div class="reimb-delete-copy">
                        <p class="reimb-danger-title">删除待报销记录</p>
                        <p class="muted">仅待报销记录可删除；删除会连同该记录下的全部收据图片一并移除，且无法恢复。</p>
                    </div>
                    <button class="button button-danger" type="submit">删除待报销记录</button>
                </form>
            <?php elseif ($isReimbursed): ?>
                <form method="post" action="" class="reimb-reopen-form" data-confirm="恢复为待报销后会清空报销日期与报销单号，记录可再次修改；原收据保留。确定恢复？">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="reimbursement.reopen">
                    <input type="hidden" name="record_id" value="<?= (int) $recordId ?>">
                    <button class="button button-secondary" type="submit">恢复待报销</button>
                    <span class="muted">恢复后报销日期与报销单号会被清空；修改完成后需重新标记已报销。</span>
                </form>
            <?php else: ?>
                <p class="notice notice-warning">当前记录状态未知，暂不提供状态操作。请联系管理员。</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel reimb-receipts-panel" aria-labelledby="reimb-receipts-title">
        <div class="panel-heading">
            <div>
                <h2 id="reimb-receipts-title">收据凭证</h2>
                <p class="muted">每条最多 <?= (int) $maxReceipts ?> 张，单张 ≤5 MB，PNG/JPEG/GIF/BMP/WebP；已上传 <?= (int) $receiptCount ?>/<?= (int) $maxReceipts ?>。</p>
            </div>
            <span class="muted reimb-receipt-total">本记录 <?= count($receipts) ?> 张</span>
        </div>
        <div class="panel-body">
            <?php if (!$imageStorageReady): ?>
                <p class="notice notice-info reimb-storage-notice">图片存储尚未配置：暂时不能上传或查看收据图片。请先在“系统设置”完成对象存储配置；收据记录会保留，不会降级为公开存储。</p>
            <?php endif; ?>
            <?php if ($isReimbursed): ?>
                <p class="notice notice-info reimb-receipt-lock">已报销记录的收据已锁定；如需增删收据，请先恢复为待报销。</p>
            <?php endif; ?>

            <?php if ($receipts === []): ?>
                <p class="empty-state">尚未上传收据凭证。<?= $isPending && $canEdit && $imageStorageReady ? '可在下方选择图片上传。' : '' ?></p>
            <?php else: ?>
                <ul class="reimb-receipt-grid">
                    <?php foreach ($receipts as $receipt): ?>
                        <?php
                        $receiptId = (int) ($receipt['receipt_id'] ?? 0);
                        $receiptName = trim((string) ($receipt['original_name'] ?? ''));
                        if ($receiptName === '') {
                            $receiptName = '收据 #' . $receiptId;
                        }
                        $receiptUrl = is_string($receipt['url'] ?? null) && $receipt['url'] !== ''
                            ? $receipt['url']
                            : '?page=reimbursement-receipt&receipt_id=' . $receiptId;
                        $receiptSize = $formatFileSize((int) ($receipt['file_size'] ?? 0));
                        $receiptCreated = is_string($receipt['created_at'] ?? null) && $receipt['created_at'] !== ''
                            ? \ProjectO\Support::formatDateTime($receipt['created_at'])
                            : '';
                        ?>
                        <li class="reimb-receipt-card">
                            <?php if ($imageStorageReady): ?>
                                <a class="reimb-receipt-thumb" href="<?= $escape($receiptUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="查看收据原图：<?= $escape($receiptName) ?>">
                                    <img src="<?= $escape($receiptUrl) ?>" alt="收据：<?= $escape($receiptName) ?>" loading="lazy" referrerpolicy="no-referrer">
                                </a>
                                <a class="reimb-receipt-name" href="<?= $escape($receiptUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($receiptName) ?></a>
                            <?php else: ?>
                                <span class="reimb-receipt-thumb is-unavailable" aria-hidden="true">暂不可预览</span>
                                <span class="reimb-receipt-name"><?= $escape($receiptName) ?></span>
                            <?php endif; ?>
                            <span class="reimb-receipt-meta">
                                <span><?= $escape($receiptSize) ?></span>
                                <?php if ($receiptCreated !== ''): ?>
                                    <span title="上传时间"><?= $escape($receiptCreated) ?></span>
                                <?php endif; ?>
                            </span>
                            <?php if ($canEdit && $isPending): ?>
                                <form method="post" action="" class="reimb-receipt-delete" data-confirm="删除后，该收据图片将从记录和对象存储中移除，且不可恢复。确定删除？">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="reimbursement.receipt.delete">
                                    <input type="hidden" name="record_id" value="<?= (int) $recordId ?>">
                                    <input type="hidden" name="receipt_id" value="<?= (int) $receiptId ?>">
                                    <button class="button button-quiet button-small" type="submit" aria-label="删除收据：<?= $escape($receiptName) ?>">删除收据</button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($canEdit && $isPending): ?>
                <?php if (!$imageStorageReady): ?>
                    <?php /* 未配置存储时隐藏上传控件，仅显示上方 notice-info。 */ ?>
                <?php elseif (!$hasReceiptCapacity): ?>
                    <p class="notice notice-warning reimb-upload-limit">已达到每条最多 <?= (int) $maxReceipts ?> 张的上限。如需继续上传，请先删除已有收据。</p>
                <?php else: ?>
                    <form method="post" action="" enctype="multipart/form-data" class="reimb-upload-form">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                        <input type="hidden" name="action" value="reimbursement.receipt.upload">
                        <input type="hidden" name="record_id" value="<?= (int) $recordId ?>">
                        <label class="reimb-upload-field">
                            上传收据图片（可多选）
                            <input type="file" name="image[]" accept="image/png,image/jpeg,image/gif,image/bmp,image/webp" multiple required>
                        </label>
                        <button class="button button-secondary" type="submit">上传收据</button>
                        <p class="muted reimb-upload-hint">最多还可上传 <?= (int) $receiptsRemaining ?> 张；单张 ≤5 MB，支持 PNG/JPEG/GIF/BMP/WebP。上传成功后收据会出现在上方网格。</p>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php
$content = ob_get_clean();
// 后端若传入带内容指纹的 pageStyles 则沿用；视图被独立调用时退回契约约定的默认声明。
if (!is_array($pageStyles ?? null) || $pageStyles === []) {
    $pageStyles = [['module' => 'finance.reimbursement', 'file' => 'reimbursement.css', 'version' => '1']];
}
require dirname(__DIR__, 3) . '/views/layout.php';
