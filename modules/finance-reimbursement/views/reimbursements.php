<?php
/**
 * 我的报销 — 列表、概览指标、筛选、登记与导出。
 *
 * 数据契约：49_Project_O_个人报销台账_设计与交付记录.md §8.3。
 * 本视图不查询数据库；金额按“分”整数换算与格式化，按币种分列、绝不跨币种相加。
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
$formToken = (is_string($formToken ?? null) && preg_match('/^[0-9a-f]{32}$/', $formToken) === 1)
    ? $formToken
    : bin2hex(random_bytes(16));

// 项目选项：value/label/status/archived；仅保留正整数 value。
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
// 项目标签：无 view_projects 权限时为空；此时一律显示“项目 #ID”，不泄露名称。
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

// 列表记录（列表行字段见 §8.1；金额为 DECIMAL 字符串）。
$recordsIn = is_array($records ?? null) ? $records : [];
$records = [];
foreach ($recordsIn as $record) {
    if (is_array($record)) {
        $records[] = $record;
    }
}
$total = max(0, (int) ($total ?? count($records)));
$limit = (int) ($limit ?? 50);
if ($limit <= 0) {
    $limit = 50;
}
$offset = max(0, (int) ($offset ?? 0));

// 归一化筛选状态：month, status, category, project_id, q。
$rawFilters = is_array($filters ?? null) ? $filters : [];
$filterMonth = (is_string($rawFilters['month'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $rawFilters['month']) === 1)
    ? $rawFilters['month']
    : '';
$filterStatus = (string) ($rawFilters['status'] ?? 'all');
if (!in_array($filterStatus, ['all', 'pending', 'reimbursed'], true)) {
    $filterStatus = 'all';
}
$filterCategory = is_scalar($rawFilters['category'] ?? null) ? (string) $rawFilters['category'] : '';
$filterProjectId = (int) ($rawFilters['project_id'] ?? 0);
if ($filterProjectId <= 0) {
    $filterProjectId = null;
}
$filterKeyword = is_scalar($rawFilters['q'] ?? null) ? (string) $rawFilters['q'] : '';

$hasFormFilters = $filterMonth !== '' || $filterCategory !== '' || $filterProjectId !== null || $filterKeyword !== '';
$hasActiveFilter = $hasFormFilters || $filterStatus !== 'all';

// 页签计数（按除 status 外的筛选条件计算）。
$rawStatusCounts = is_array($statusCounts ?? null) ? $statusCounts : [];
$countPending = max(0, (int) ($rawStatusCounts['pending'] ?? 0));
$countReimbursed = max(0, (int) ($rawStatusCounts['reimbursed'] ?? 0));
$countAll = isset($rawStatusCounts['all'])
    ? max(0, (int) $rawStatusCounts['all'])
    : $countPending + $countReimbursed;
$tabStatuses = ['all' => '全部', 'pending' => '待报销', 'reimbursed' => '已报销'];
$tabCounts = ['all' => $countAll, 'pending' => $countPending, 'reimbursed' => $countReimbursed];

// 当前筛选结果合计（分整数；按币种）。
$rawFiltered = is_array($filtered ?? null) ? $filtered : [];
$filteredCount = max(0, (int) ($rawFiltered['count'] ?? 0));
$filteredByCurrency = [];
foreach ((is_array($rawFiltered['by_currency'] ?? null) ? $rawFiltered['by_currency'] : []) as $code => $cents) {
    $code = strtoupper(trim((string) $code));
    if ($code !== '') {
        $filteredByCurrency[$code] = (int) $cents;
    }
}

// 本人全量指标（不随筛选变化）。
$rawOverview = is_array($overview ?? null) ? $overview : [];
$overviewPart = static function (array $source): array {
    $byCurrency = [];
    foreach ((is_array($source['by_currency'] ?? null) ? $source['by_currency'] : []) as $code => $cents) {
        $code = strtoupper(trim((string) $code));
        if ($code !== '') {
            $byCurrency[$code] = (int) $cents;
        }
    }

    return [
        'count' => max(0, (int) ($source['count'] ?? 0)),
        'by_currency' => $byCurrency,
        'month' => is_string($source['month'] ?? null) ? $source['month'] : '',
    ];
};
$pendingOverview = $overviewPart(is_array($rawOverview['pending'] ?? null) ? $rawOverview['pending'] : []);
$reimbursedOverview = $overviewPart(is_array($rawOverview['reimbursed'] ?? null) ? $rawOverview['reimbursed'] : []);
$monthOverview = $overviewPart(is_array($rawOverview['current_month'] ?? null) ? $rawOverview['current_month'] : []);
$oldestPending = is_string($rawOverview['oldest_pending_date'] ?? null)
    ? trim($rawOverview['oldest_pending_date'])
    : '';
$currentMonth = $monthOverview['month'];
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $currentMonth) !== 1) {
    $currentMonth = substr($today, 0, 7);
}

/* --------------------------------------------------------------------------
 * 金额与链接辅助（金额全程用整数“分”，不跨币种相加）
 * ----------------------------------------------------------------------- */
$formatCents = static function (int $cents): string {
    $negative = $cents < 0;
    $absolute = $negative ? -$cents : $cents;

    return ($negative ? '-' : '')
        . number_format(intdiv($absolute, 100))
        . '.'
        . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
};

// 记录金额是 DECIMAL 字符串；先按字符串精确换算为“分”，再交给统一的格式化函数。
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

// 币种顺序：默认币种优先，其次按币种目录顺序，最后是额外的币种代码（字母序）。
$orderedCurrencyCodes = static function (array $byCurrency) use ($currencies, $defaultCurrency): array {
    $ordered = [];
    $seen = [];
    $preferred = array_merge([$defaultCurrency], array_map('strval', array_keys($currencies)));
    foreach ($preferred as $code) {
        if (isset($seen[$code]) || !array_key_exists($code, $byCurrency)) {
            continue;
        }
        $seen[$code] = true;
        $ordered[] = $code;
    }
    $extra = [];
    foreach (array_keys($byCurrency) as $code) {
        $code = (string) $code;
        if (!isset($seen[$code])) {
            $extra[] = $code;
        }
    }
    sort($extra, SORT_STRING);

    return array_merge($ordered, $extra);
};

// 生成保留筛选条件的列表链接；空值、默认 status=all、offset=0 不写入。
$listUrl = static function (array $overrides = []) use (
    $filterMonth,
    $filterStatus,
    $filterCategory,
    $filterProjectId,
    $filterKeyword,
    $offset
): string {
    $state = array_merge([
        'month' => $filterMonth,
        'status' => $filterStatus,
        'category' => $filterCategory,
        'project_id' => $filterProjectId,
        'q' => $filterKeyword,
        'offset' => $offset,
    ], $overrides);
    $parts = ['page=reimbursements'];
    if ((string) ($state['status'] ?? 'all') !== 'all') {
        $parts[] = 'status=' . rawurlencode((string) $state['status']);
    }
    foreach (['month', 'category', 'project_id', 'q'] as $key) {
        $value = $state[$key] ?? null;
        if ($value === null || $value === '') {
            continue;
        }
        $parts[] = rawurlencode($key) . '=' . rawurlencode((string) $value);
    }
    $urlOffset = max(0, (int) ($state['offset'] ?? 0));
    if ($urlOffset > 0) {
        $parts[] = 'offset=' . $urlOffset;
    }

    return '?' . implode('&', $parts);
};

$currentPage = intdiv($offset, $limit) + 1;
$totalPages = max(1, (int) ceil($total / $limit));
$projectFilterInOptions = false;
if ($filterProjectId !== null) {
    foreach ($projectOptions as $option) {
        if ($option['value'] === $filterProjectId) {
            $projectFilterInOptions = true;
            break;
        }
    }
}

// 指标卡按币种多行展示；无数据时显示“—”，不伪装为 0。
$renderStatValue = static function (array $byCurrency) use (
    $formatCents,
    $orderedCurrencyCodes,
    $currencies,
    $escape
): string {
    $codes = $orderedCurrencyCodes($byCurrency);
    if ($codes === []) {
        return '<span class="stat-value reimb-stat-empty" aria-label="无数据">—</span>';
    }
    $html = '<span class="stat-value reimb-stat-values">';
    foreach ($codes as $code) {
        $html .= '<span class="reimb-stat-line">'
            . '<span class="reimb-stat-amount">' . $escape($formatCents((int) $byCurrency[$code])) . '</span>'
            . '<span class="reimb-currency" title="' . $escape($currencies[$code] ?? $code) . '">' . $escape($code) . '</span>'
            . '</span>';
    }
    $html .= '</span>';

    return $html;
};
?>
<section class="page-heading reimb-heading">
    <div>
        <p class="eyebrow">个人事务 · 费用报销</p>
        <h1>我的报销</h1>
        <p class="muted">仅本人可见；记录垫付与报销进度；不自动计入项目实际成本，金额为个人实付默认含税。“已报销”仅表示本人确认收到报销款，不代表公司财务审批/入账；本模块不提供自动提醒。</p>
    </div>
    <div class="reimb-heading-actions">
        <?php if ($canEdit): ?>
            <a class="button button-primary" href="#reimbursement-create">＋ 登记垫付</a>
        <?php endif; ?>
        <form method="post" action="" class="reimb-export-form">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="reimbursement.export">
            <input type="hidden" name="month" value="<?= $escape($filterMonth) ?>">
            <input type="hidden" name="status" value="<?= $escape($filterStatus) ?>">
            <input type="hidden" name="category" value="<?= $escape($filterCategory) ?>">
            <input type="hidden" name="project_id" value="<?= $filterProjectId === null ? '' : (int) $filterProjectId ?>">
            <input type="hidden" name="q" value="<?= $escape($filterKeyword) ?>">
            <button class="button button-secondary" type="submit" title="按当前筛选导出全部匹配记录，不分页">导出 Excel</button>
        </form>
    </div>
</section>

<p class="muted reimb-scope-note">口径：上方指标统计本人全部记录，不随筛选变化；筛选合计只统计当前筛选结果。两者均按币种分列、不跨币种相加，金额以“分”汇总并显示两位小数。本模块是独立台账，不写入项目实际成本。</p>

<section class="stats portfolio-stats reimb-stats" aria-label="报销概览">
    <div class="stat">
        <span class="stat-label">待报销</span>
        <?= $renderStatValue($pendingOverview['by_currency']) ?>
        <span class="stat-foot">
            <?php if ($pendingOverview['count'] > 0): ?>
                共 <?= (int) $pendingOverview['count'] ?> 笔<?php if ($oldestPending !== ''): ?> · 最早垫付 <?= $escape($oldestPending) ?><?php endif; ?>
            <?php else: ?>
                暂无待报销垫付
            <?php endif; ?>
        </span>
    </div>
    <div class="stat">
        <span class="stat-label">已报销</span>
        <?= $renderStatValue($reimbursedOverview['by_currency']) ?>
        <span class="stat-foot">
            <?php if ($reimbursedOverview['count'] > 0): ?>
                共 <?= (int) $reimbursedOverview['count'] ?> 笔
            <?php else: ?>
                暂无已报销记录
            <?php endif; ?>
        </span>
    </div>
    <div class="stat">
        <span class="stat-label">本月垫付</span>
        <?= $renderStatValue($monthOverview['by_currency']) ?>
        <span class="stat-foot">
            <?= $escape($currentMonth) ?> · <?= $monthOverview['count'] > 0 ? '共 ' . (int) $monthOverview['count'] . ' 笔' : '暂无记录' ?>
        </span>
    </div>
</section>

<?php if ($canEdit): ?>
<section class="panel reimb-create-panel" id="reimbursement-create" aria-labelledby="reimb-create-title">
    <div class="panel-heading">
        <div>
            <h2 id="reimb-create-title">登记垫付</h2>
            <p class="muted">一条垫付一条记录，保存后进入详情页；待报销记录可继续修改、上传收据，标记已报销后内容锁定。</p>
        </div>
    </div>
    <div class="panel-body">
        <form method="post" action="" class="form-grid reimb-create-form">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="reimbursement.save">
            <input type="hidden" name="request_token" value="<?= $escape($formToken) ?>">
            <label>
                发生日期
                <input type="date" name="expense_date" value="<?= $escape($today) ?>" required>
            </label>
            <label>
                类别
                <select name="category" required>
                    <option value="">请选择类别</option>
                    <?php foreach ($categoryLabels as $categoryValue => $categoryLabel): ?>
                        <option value="<?= $escape((string) $categoryValue) ?>"><?= $escape((string) $categoryLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                金额
                <input type="number" name="amount" step="0.01" min="0.01" max="999999999.99" inputmode="decimal" placeholder="0.00" required autocomplete="off">
            </label>
            <label>
                币种
                <select name="currency_code" required>
                    <?php foreach ($currencies as $currencyCode => $currencyLabel): ?>
                        <option value="<?= $escape((string) $currencyCode) ?>" <?= $currencyCode === $defaultCurrency ? 'selected' : '' ?>><?= $escape((string) $currencyLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($projectOptions !== []): ?>
                <label class="field-wide">
                    项目（可选）
                    <select name="project_id">
                        <option value="">不关联项目</option>
                        <?php foreach ($projectOptions as $option): ?>
                            <option value="<?= (int) $option['value'] ?>"><?= $escape($option['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label class="field-wide">
                事由
                <input type="text" name="purpose" maxlength="200" placeholder="如：去工地打车、客户餐费" required autocomplete="off">
            </label>
            <label>
                商户（可选）
                <input type="text" name="merchant" maxlength="120" placeholder="收款方或商户名称" autocomplete="off">
            </label>
            <label>
                备注（可选）
                <textarea name="note" rows="2" maxlength="1000" placeholder="补充说明，不参与金额计算"></textarea>
            </label>
            <div class="field-wide reimb-form-actions">
                <button class="button button-primary" type="submit">保存为待报销</button>
                <span class="muted">金额按原币种保存，不换算、不跨币种合计；保存后进入详情页。</span>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<section class="panel reimb-ledger-panel" id="reimbursement-ledger" aria-labelledby="reimb-ledger-title">
    <div class="panel-heading">
        <div>
            <h2 id="reimb-ledger-title">报销流水</h2>
            <p class="muted">默认最新在前；切换到“待报销”页签后按最早垫付优先排序，便于先处理。每页 <?= (int) $limit ?> 条。</p>
        </div>
        <span class="muted reimb-result-count">共 <?= (int) $total ?> 条<?= $hasActiveFilter ? '（当前筛选）' : '' ?></span>
    </div>

    <div class="toolbar reimb-tabs-bar">
        <nav class="reimb-tabs" aria-label="按报销状态筛选">
            <?php foreach ($tabStatuses as $tabStatus => $tabLabel): ?>
                <?php $isCurrentTab = $filterStatus === $tabStatus; ?>
                <a class="reimb-tab<?= $isCurrentTab ? ' is-active' : '' ?>" href="<?= $escape($listUrl(['status' => $tabStatus, 'offset' => 0])) ?>"<?= $isCurrentTab ? ' aria-current="page"' : '' ?>>
                    <span><?= $escape($tabLabel) ?></span>
                    <span class="reimb-tab-count"><?= (int) ($tabCounts[$tabStatus] ?? 0) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <span class="toolbar-count reimb-toolbar-count">共 <?= (int) $total ?> 条</span>
    </div>

    <form method="get" action="" class="toolbar reimb-filter-form" role="search" aria-label="筛选报销记录">
        <input type="hidden" name="page" value="reimbursements">
        <input type="hidden" name="status" value="<?= $escape($filterStatus) ?>">
        <label>
            月份
            <input type="month" name="month" value="<?= $escape($filterMonth) ?>">
        </label>
        <label>
            类别
            <select name="category">
                <option value="">全部类别</option>
                <?php foreach ($categoryLabels as $categoryValue => $categoryLabel): ?>
                    <option value="<?= $escape((string) $categoryValue) ?>" <?= $filterCategory === (string) $categoryValue ? 'selected' : '' ?>><?= $escape((string) $categoryLabel) ?></option>
                <?php endforeach; ?>
                <?php if ($filterCategory !== '' && !isset($categoryLabels[$filterCategory])): ?>
                    <option value="<?= $escape($filterCategory) ?>" selected><?= $escape($filterCategory) ?></option>
                <?php endif; ?>
            </select>
        </label>
        <?php if ($projectOptions !== []): ?>
            <label>
                项目
                <select name="project_id">
                    <option value="">全部项目</option>
                    <?php if ($filterProjectId !== null && !$projectFilterInOptions): ?>
                        <option value="<?= (int) $filterProjectId ?>" selected><?= $escape($projectLabels[$filterProjectId] ?? ('项目 #' . $filterProjectId)) ?></option>
                    <?php endif; ?>
                    <?php foreach ($projectOptions as $option): ?>
                        <option value="<?= (int) $option['value'] ?>" <?= $filterProjectId === $option['value'] ? 'selected' : '' ?>><?= $escape($option['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label class="reimb-filter-keyword">
            关键字
            <input type="search" name="q" value="<?= $escape($filterKeyword) ?>" maxlength="100" placeholder="搜索事由、商户、备注" autocomplete="off">
        </label>
        <button class="button button-secondary" type="submit">筛选</button>
        <?php if ($hasFormFilters): ?>
            <a class="button button-quiet" href="<?= $escape($listUrl(['month' => '', 'category' => '', 'project_id' => null, 'q' => '', 'offset' => 0])) ?>">清除筛选</a>
        <?php endif; ?>
    </form>

    <?php if ($records === []): ?>
        <?php if ($total === 0 && !$hasActiveFilter): ?>
            <div class="reimb-empty">
                <p class="empty-state">尚无报销记录。<?= $canEdit ? '登记第一笔垫付后，这里会显示你的报销流水。' : '当前账号没有登记权限，请联系管理员授权。' ?></p>
                <?php if ($canEdit): ?>
                    <div class="reimb-empty-actions">
                        <a class="button button-primary" href="#reimbursement-create">＋ 登记垫付</a>
                    </div>
                <?php endif; ?>
            </div>
        <?php elseif ($total > 0): ?>
            <div class="reimb-empty">
                <p class="empty-state">当前页没有记录，可能是翻页越界。可返回第一页继续查看。</p>
                <div class="reimb-empty-actions">
                    <a class="button button-secondary" href="<?= $escape($listUrl(['offset' => 0])) ?>">返回第一页</a>
                </div>
            </div>
        <?php else: ?>
            <div class="reimb-empty">
                <p class="empty-state">当前筛选条件下没有报销记录。换一个月份、类别、项目或关键词，或清除筛选查看全部。</p>
                <div class="reimb-empty-actions">
                    <a class="button button-secondary" href="?page=reimbursements">清除筛选，查看全部</a>
                </div>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="table-wrap reimb-table-wrap">
            <table class="data-table reimb-table">
                <caption class="sr-only">我的报销流水</caption>
                <thead>
                    <tr>
                        <th scope="col">发生日期</th>
                        <th scope="col">类别与事由</th>
                        <th scope="col">项目</th>
                        <th scope="col" class="reimb-col-amount">金额</th>
                        <th scope="col" class="reimb-col-receipts">收据</th>
                        <th scope="col">状态</th>
                        <th scope="col">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($records as $record): ?>
                        <?php
                        $recordId = (int) ($record['record_id'] ?? 0);
                        $recordCategory = (string) ($record['category'] ?? '');
                        $recordCategoryLabel = (string) ($categoryLabels[$recordCategory] ?? $recordCategory);
                        $recordStatus = (string) ($record['status'] ?? '');
                        $recordStatusLabel = (string) ($statusLabels[$recordStatus] ?? $recordStatus);
                        $recordBadgeClass = $recordStatus === 'pending'
                            ? 'is-amber'
                            : ($recordStatus === 'reimbursed' ? 'is-green' : 'is-neutral');
                        $recordPurpose = (string) ($record['purpose'] ?? '');
                        $recordMerchant = trim((string) ($record['merchant'] ?? ''));
                        $recordDate = (string) ($record['expense_date'] ?? '');
                        $recordProjectId = (int) ($record['project_id'] ?? 0);
                        $recordProjectLabel = $recordProjectId > 0
                            ? ($projectLabels[$recordProjectId] ?? ('项目 #' . $recordProjectId))
                            : '';
                        $recordCurrency = strtoupper(trim((string) ($record['currency_code'] ?? '')));
                        $recordAmountCents = $amountToCents($record['amount'] ?? null);
                        $recordAmountText = $recordAmountCents !== null
                            ? $formatCents($recordAmountCents)
                            : (string) ($record['amount'] ?? '');
                        $recordReceiptCount = max(0, (int) ($record['receipt_count'] ?? 0));
                        $recordActionLabel = $canEdit && $recordStatus === 'pending' ? '查看/处理' : '查看';
                        ?>
                        <tr>
                            <td class="reimb-col-date">
                                <?php if ($recordDate !== ''): ?>
                                    <time datetime="<?= $escape($recordDate) ?>"><?= $escape($recordDate) ?></time>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="reimb-col-main">
                                <span class="table-primary-cell reimb-purpose"><?= $escape($recordPurpose !== '' ? $recordPurpose : '（无事由）') ?></span>
                                <span class="record-meta reimb-record-meta">
                                    <span class="reimb-category"><?= $escape($recordCategoryLabel !== '' ? $recordCategoryLabel : '未分类') ?></span>
                                    <?php if ($recordMerchant !== ''): ?>
                                        <span class="reimb-meta-sep" aria-hidden="true">·</span>
                                        <span class="reimb-merchant"><?= $escape($recordMerchant) ?></span>
                                    <?php endif; ?>
                                </span>
                            </td>
                            <td class="reimb-col-project">
                                <?php if ($recordProjectId > 0): ?>
                                    <?= $escape($recordProjectLabel) ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="reimb-col-amount">
                                <?php if ($recordAmountText !== ''): ?>
                                    <span class="reimb-amount"><?= $escape($recordAmountText) ?></span>
                                    <?php if ($recordCurrency !== ''): ?>
                                        <span class="reimb-currency" title="<?= $escape($currencies[$recordCurrency] ?? $recordCurrency) ?>"><?= $escape($recordCurrency) ?></span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="reimb-col-receipts">
                                <?php if ($recordReceiptCount > 0): ?>
                                    <?= (int) $recordReceiptCount ?> 张
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="reimb-col-status">
                                <span class="status-badge <?= $recordBadgeClass ?>"><?= $escape($recordStatusLabel !== '' ? $recordStatusLabel : '未知') ?></span>
                            </td>
                            <td class="reimb-col-actions">
                                <a class="reimb-row-link" href="<?= $escape('?page=reimbursement-detail&record_id=' . $recordId) ?>" aria-label="<?= $escape($recordActionLabel . '报销记录：' . $recordPurpose) ?>"><?= $escape($recordActionLabel) ?> →</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total > $limit): ?>
            <nav class="reimb-pagination" aria-label="报销流水分页">
                <?php if ($offset > 0): ?>
                    <a class="button button-secondary" href="<?= $escape($listUrl(['offset' => max(0, $offset - $limit)])) ?>">← 上一页</a>
                <?php endif; ?>
                <span class="reimb-page-info">第 <?= (int) $currentPage ?> / <?= (int) $totalPages ?> 页 · 共 <?= (int) $total ?> 条</span>
                <?php if ($offset + $limit < $total): ?>
                    <a class="button button-secondary" href="<?= $escape($listUrl(['offset' => $offset + $limit])) ?>">下一页 →</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>

    <?php $filteredCodes = $orderedCurrencyCodes($filteredByCurrency); ?>
    <div class="reimb-summary">
        <span class="reimb-summary-label">筛选合计</span>
        <?php if ($filteredCount > 0): ?>
            <span class="reimb-summary-count">共 <?= (int) $filteredCount ?> 笔</span>
            <?php if ($filteredCodes !== []): ?>
                <span class="reimb-summary-values">
                    <?php foreach ($filteredCodes as $filteredCode): ?>
                        <span class="reimb-summary-line">
                            <span class="reimb-amount"><?= $escape($formatCents((int) $filteredByCurrency[$filteredCode])) ?></span>
                            <span class="reimb-currency" title="<?= $escape($currencies[$filteredCode] ?? $filteredCode) ?>"><?= $escape($filteredCode) ?></span>
                        </span>
                    <?php endforeach; ?>
                </span>
            <?php else: ?>
                <span class="muted">—</span>
            <?php endif; ?>
        <?php else: ?>
            <span class="muted">—</span>
        <?php endif; ?>
        <span class="muted reimb-summary-note">仅统计当前筛选结果（不含分页影响），按币种分别合计；与上方全部记录指标卡口径不同。</span>
    </div>
</section>

<?php
$content = ob_get_clean();
// 后端若传入带内容指纹的 pageStyles 则沿用；视图被独立调用时退回契约约定的默认声明。
if (!is_array($pageStyles ?? null) || $pageStyles === []) {
    $pageStyles = [['module' => 'finance.reimbursement', 'file' => 'reimbursement.css', 'version' => '1']];
}
require dirname(__DIR__, 3) . '/views/layout.php';
