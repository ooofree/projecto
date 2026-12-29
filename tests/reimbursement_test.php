<?php
declare(strict_types=1);

/**
 * finance.reimbursement 服务层测试（SQLite 内存库，手工镜像核心表）。
 *
 * 覆盖：常量契约、金额/币种/日期/长度校验、创建幂等（同输入复用 / 不同输入冲突 /
 * 跨用户同 token）、更新待报销、状态流转与乐观冲突、删除与对象清理、收据上传/上限/
 * 归属/ETag 基础数据、项目关联（view_projects + 目录契约）、列表筛选/排序/分页/
 * 状态计数/筛选合计、概览按币种与本月、导出数据、迁移 key 与 SQL 静态断言。
 */

use ProjectO\Contracts\ProjectDirectoryCatalog;
use ProjectO\HttpException;
use ProjectO\Modules\FinanceReimbursement\FinanceReimbursementPlugin;
use ProjectO\Modules\FinanceReimbursement\ReimbursementReceiptService;
use ProjectO\Modules\FinanceReimbursement\ReimbursementService;
use ProjectO\Modules\ProjectFoundation\ProjectDirectoryCatalogService;
use ProjectO\Plugin\PluginRegistry;
use ProjectO\Storage\ObjectStorageInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

function reimbursementCheck(bool $condition, string $message): void
{
    $GLOBALS['reimbursementAssertions'] = ($GLOBALS['reimbursementAssertions'] ?? 0) + 1;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function reimbursementExpectStatus(callable $operation, int $status, string $message): void
{
    try {
        $operation();
    } catch (HttpException $exception) {
        if ($exception->statusCode === $status) {
            $GLOBALS['reimbursementAssertions'] = ($GLOBALS['reimbursementAssertions'] ?? 0) + 1;
            return;
        }
        throw new RuntimeException(
            $message . '（期望 HTTP ' . $status . '，实际 ' . $exception->statusCode . '：' . $exception->getMessage() . '）'
        );
    }
    throw new RuntimeException($message . '（期望 HTTP ' . $status . '，实际未抛出 HttpException）');
}

function reimbursementToken(string $seed): string
{
    return substr(hash('sha256', 'reimbursement-test-' . $seed), 0, 32);
}

function reimbursementActAs(int $userId): void
{
    $_SESSION = ['user_id' => $userId, 'username' => 'user' . $userId, 'csrf_token' => 'reimbursement-test-token'];
}

/** @param array<string, mixed> $overrides */
function reimbursementInput(array $overrides = []): array
{
    return array_merge([
        'expense_date' => '2026-12-05',
        'category' => 'transport',
        'amount' => '12.50',
        'currency_code' => 'CNY',
        'purpose' => '打车',
        'merchant' => 'CityCab',
        'note' => '',
    ], $overrides);
}

function reimbursementCents(string|int|float $amount): int
{
    if (is_int($amount)) {
        return $amount * 100;
    }
    $text = trim((string) $amount);
    if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $text, $matches) === 1) {
        $fraction = str_pad($matches[3] ?? '', 2, '0');
        $cents = (int) $matches[2] * 100 + (int) substr($fraction, 0, 2);
        return $matches[1] === '-' ? -$cents : $cents;
    }

    return (int) round((float) $amount * 100);
}

function reimbursementCount(PDO $db, string $table, string $where = '1 = 1'): int
{
    return (int) $db->query('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where)->fetchColumn();
}

/** @param array<string, mixed> $row */
function reimbursementInsert(PDO $db, int $recordId, array $row): void
{
    $row = array_merge([
        'user_id' => 1,
        'project_id' => null,
        'expense_date' => '2026-12-01',
        'category' => 'other',
        'amount' => '1.00',
        'currency_code' => 'CNY',
        'purpose' => '测试记录',
        'merchant' => null,
        'note' => null,
        'status' => 'pending',
        'reimbursed_date' => null,
        'reimbursement_ref' => null,
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ], $row);
    $row['record_id'] = $recordId;
    $row['request_token'] = reimbursementToken('seed-' . $recordId);
    $columns = array_keys($row);
    $statement = $db->prepare(
        'INSERT INTO reimbursement_records (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')'
    );
    $statement->execute($row);
}

/** @return list<int> */
function reimbursementIds(array $records): array
{
    return array_map(static fn (array $record): int => (int) $record['record_id'], $records);
}

/** @return array<string, int> */
function reimbursementCurrencyCents(array $summary): array
{
    $result = [];
    foreach ($summary['by_currency'] as $currency => $cents) {
        $result[(string) $currency] = (int) $cents;
    }
    ksort($result);

    return $result;
}

function reimbursementCheckSummary(array $summary, int $count, array $expectedCents, string $label): void
{
    reimbursementCheck(
        (int) $summary['count'] === $count,
        $label . '：笔数应为 ' . $count . '，实际 ' . (int) $summary['count']
    );
    $actual = reimbursementCurrencyCents($summary);
    ksort($expectedCents);
    reimbursementCheck(
        $actual === $expectedCents,
        $label . '：按币种金额（分）应为 ' . json_encode($expectedCents, JSON_UNESCAPED_UNICODE)
            . '，实际 ' . json_encode($actual, JSON_UNESCAPED_UNICODE)
    );
}

/** In-memory object storage double; records calls and can be switched off / made to fail. */
final class ReimbursementTestStorage implements ObjectStorageInterface
{
    public bool $configured = true;
    public bool $failUpload = false;
    public bool $failDelete = false;
    public bool $failRead = false;
    /** @var list<array{key: string, path: string, content_type: string, bytes: string}> */
    public array $uploads = [];
    /** @var list<string> */
    public array $deletes = [];
    /** @var list<string> */
    public array $reads = [];

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function upload(string $objectKey, string $filePath, string $contentType): void
    {
        if ($this->failUpload) {
            throw new RuntimeException('Simulated upload failure.');
        }
        $bytes = file_get_contents($filePath);
        $this->uploads[] = [
            'key' => $objectKey,
            'path' => $filePath,
            'content_type' => $contentType,
            'bytes' => is_string($bytes) ? $bytes : '',
        ];
    }

    public function signedReadUrl(string $objectKey, string $contentType): string
    {
        return 'https://example.invalid/' . $objectKey;
    }

    public function read(string $objectKey): string
    {
        if ($this->failRead) {
            throw new RuntimeException('Simulated read failure.');
        }
        $this->reads[] = $objectKey;

        return 'fake-image-bytes';
    }

    public function delete(string $objectKey): void
    {
        if ($this->failDelete) {
            throw new RuntimeException('Simulated delete failure.');
        }
        $this->deletes[] = $objectKey;
    }
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');

// ---- schema mirror (core + two reimbursement tables) ----
$db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY, project_name TEXT, status TEXT)');
$db->exec('CREATE TABLE project_foundation_archive_records (
    archive_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER,
    project_id INTEGER, archived_by INTEGER, archived_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, is_active INTEGER, timezone TEXT, theme TEXT)');
$db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY, role_name TEXT)');
$db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, permission_name TEXT UNIQUE, display_name TEXT, description TEXT, module TEXT)');
$db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
$db->exec('CREATE TABLE Plugin_States (plugin_id TEXT PRIMARY KEY, is_enabled INTEGER)');
$db->exec('CREATE TABLE reimbursement_records (
    record_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES Users (user_id) ON DELETE RESTRICT,
    project_id INTEGER NULL REFERENCES Projects (project_id) ON DELETE RESTRICT,
    expense_date TEXT NOT NULL,
    category TEXT NOT NULL,
    amount NUMERIC NOT NULL CHECK (amount > 0),
    currency_code TEXT NOT NULL DEFAULT \'CNY\',
    purpose TEXT NOT NULL,
    merchant TEXT NULL,
    note TEXT NULL,
    status TEXT NOT NULL DEFAULT \'pending\',
    reimbursed_date TEXT NULL,
    reimbursement_ref TEXT NULL,
    request_token TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (user_id, request_token),
    CHECK ((status = \'reimbursed\' AND reimbursed_date IS NOT NULL)
        OR (status = \'pending\' AND reimbursed_date IS NULL AND reimbursement_ref IS NULL)),
    CHECK (reimbursed_date IS NULL OR reimbursed_date >= expense_date)
)');
$db->exec('CREATE TABLE reimbursement_receipts (
    receipt_id INTEGER PRIMARY KEY AUTOINCREMENT,
    record_id INTEGER NOT NULL REFERENCES reimbursement_records (record_id) ON DELETE CASCADE,
    object_key TEXT NOT NULL UNIQUE,
    original_name TEXT NOT NULL,
    content_type TEXT NOT NULL,
    file_size INTEGER NOT NULL,
    uploaded_by INTEGER NOT NULL REFERENCES Users (user_id) ON DELETE RESTRICT,
    created_at TEXT NOT NULL
)');

$db->exec("INSERT INTO Projects (project_id, project_name, status) VALUES
    (1, 'Alpha', 'ongoing'), (2, 'Beta', 'completed'), (3, 'Gamma', 'planning')");
$db->exec("INSERT INTO project_foundation_archive_records (entity_type, entity_id, project_id, archived_by)
    VALUES ('project', 2, 2, 1)");
$db->exec("INSERT INTO Users (user_id, username, display_name, is_active, timezone) VALUES
    (1, 'admin', '管理员', 1, 'Asia/Shanghai'),
    (2, 'other', '其他同事', 1, 'Asia/Shanghai'),
    (3, 'query', '查询用户', 1, 'Asia/Shanghai'),
    (4, 'amount', '金额用户', 1, 'Asia/Shanghai'),
    (5, 'empty', '空用户', 1, 'Asia/Shanghai'),
    (6, 'boundary', '边界用户', 1, 'Asia/Shanghai')");
$db->exec("INSERT INTO Roles (role_id, role_name) VALUES (1, 'administrator'), (2, 'member'), (3, 'viewer')");
$db->exec("INSERT INTO Permissions (permission_id, permission_name, display_name, description, module) VALUES
    (1, 'view_projects', '查看项目', '', 'project.foundation'),
    (2, 'view_own_reimbursements', '查看我的报销', '', 'finance.reimbursement'),
    (3, 'manage_own_reimbursements', '登记我的报销', '', 'finance.reimbursement')");
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES
    (1, 1), (1, 2), (1, 3),
    (2, 2), (2, 3),
    (3, 1), (3, 2), (3, 3)');
$db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES
    (1, 1), (2, 2), (3, 3), (4, 2), (5, 2), (6, 2)');

$catalog = new ProjectDirectoryCatalogService($db);
$service = new ReimbursementService($db, $catalog);
$receipts = new ReimbursementReceiptService($db);
$storage = new ReimbursementTestStorage();
$token = static fn (string $seed): string => reimbursementToken($seed);

// ---------------------------------------------------------------- constants
reimbursementCheck(
    ReimbursementService::CATEGORIES === [
        'transport' => '交通出行',
        'meal' => '餐饮',
        'accommodation' => '住宿',
        'materials' => '材料采购',
        'tools' => '工具耗材',
        'communication' => '通讯',
        'office' => '办公',
        'other' => '其他',
    ],
    'CATEGORIES 必须是约定的 8 类及中文标签。'
);
reimbursementCheck(
    ReimbursementService::STATUSES === ['pending' => '待报销', 'reimbursed' => '已报销'],
    'STATUSES 必须是两态及中文标签。'
);
reimbursementCheck(ReimbursementService::PAGE_SIZE === 50, 'PAGE_SIZE 必须是 50。');
reimbursementCheck(ReimbursementService::MAX_RECEIPTS === 10, 'MAX_RECEIPTS 必须是 10。');
echo "PASS  常量契约（8 类 / 两态 / 分页 50 / 收据上限 10）\n";

// ------------------------------------------------- 1. create + field rules
reimbursementActAs(1);
$base = $service->create(1, reimbursementInput([
    'request_token' => $token('base'),
    'purpose' => ' 机场打车 ',
    'note' => '  ',
]) + [
    // Forged fields must be ignored on create.
    'user_id' => 2,
    'status' => 'reimbursed',
    'reimbursed_date' => '2026-12-06',
    'reimbursement_ref' => 'HACK',
]);
reimbursementCheck($base['created'] === true, '首次创建必须返回 created=true。');
$baseId = (int) $base['record_id'];
$row = $service->requireOwned(1, $baseId);
reimbursementCheck((int) $row['user_id'] === 1, '创建不得接受客户端伪造的 user_id。');
reimbursementCheck($row['status'] === 'pending', '创建不得接受客户端伪造的 status。');
reimbursementCheck($row['reimbursed_date'] === null && $row['reimbursement_ref'] === null, '创建时不得写入伪造的报销日期/单号。');
reimbursementCheck($row['purpose'] === '机场打车', 'purpose 必须去除首尾空白。');
reimbursementCheck($row['merchant'] === 'CityCab', 'merchant 应保存。');
reimbursementCheck($row['note'] === null, '空白 note 应归一化为 NULL。');
reimbursementCheck($row['project_id'] === null, '未提供项目时 project_id 必须为 NULL。');
$storedToken = (string) $db->query('SELECT request_token FROM reimbursement_records WHERE record_id = ' . $baseId)->fetchColumn();
reimbursementCheck($storedToken === $token('base'), '创建必须在数据库保存 request_token（对外记录不暴露该幂等键）。');
reimbursementCheck(!array_key_exists('request_token', $row), '对外记录行不得暴露 request_token（见 49 文档 8.1）。');
reimbursementCheck(reimbursementCents($row['amount']) === 1250, 'amount 应按 12.50 保存。');
reimbursementCheck($row['currency_code'] === 'CNY', '默认币种应为 CNY。');
reimbursementCheck($row['expense_date'] === '2026-12-05' && $row['category'] === 'transport', '日期与类别应保存。');
reimbursementCheck(
    is_string($row['created_at']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['created_at']) === 1
        && is_string($row['updated_at']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['updated_at']) === 1,
    'created_at/updated_at 必须由服务端显式写入（UTC 时间戳）。'
);
reimbursementCheck(
    str_contains((string) $row['created_at'], '2026-') || str_contains((string) $row['created_at'], '202'),
    'created_at 应为当前时间而非空值。'
);
echo "PASS  创建：字段归一化、伪造 user_id/status/日期被忽略\n";

// request_token must be exactly 32 lowercase hex chars.
$invalidTokens = [null, '', 'abc', str_repeat('a', 31), str_repeat('a', 33), str_repeat('A', 32), str_repeat('g', 32), str_repeat('a', 31) . 'Z'];
$before = reimbursementCount($db, 'reimbursement_records');
foreach ($invalidTokens as $index => $invalidToken) {
    $input = reimbursementInput();
    if ($invalidToken !== null) {
        $input['request_token'] = $invalidToken;
    }
    reimbursementExpectStatus(
        static fn () => $service->create(1, $input),
        422,
        '非法 request_token 必须按 422 拒绝（index ' . $index . '）。'
    );
}
reimbursementCheck(reimbursementCount($db, 'reimbursement_records') === $before, '非法 request_token 不得写入任何记录。');
echo "PASS  request_token 必须为 32 位小写十六进制\n";

// Amount rules: 0 / negative / 3 decimals / scientific notation / non-numeric rejected.
reimbursementActAs(6);
$invalidAmounts = [
    '0', '0.00', '0.0', '-1', '-0.01', '-12.50',
    '1.234', '0.001', '12.345',
    '1e2', '1E2', '1e-2', '2.5E3',
    'NaN', 'INF', 'abc', '12.3.4', '1,000.00', '1 000.00', '12.50元', '  ', '',
    '1000000000.00', '999999999999.99', '1000000000000.00', '999999999999.999',
    '99999999999999999999', '9999999999999999999999999999999999999999',
];
$before = reimbursementCount($db, 'reimbursement_records', 'user_id = 6');
foreach ($invalidAmounts as $index => $invalidAmount) {
    reimbursementExpectStatus(
        static fn () => $service->create(6, reimbursementInput([
            'request_token' => reimbursementToken('bad-amount-' . $index),
            'amount' => $invalidAmount,
        ])),
        422,
        '非法金额「' . $invalidAmount . '」必须按 422 拒绝。'
    );
}
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_records', 'user_id = 6') === $before,
    '非法金额不得写入任何记录。'
);
echo "PASS  金额：0、负数、三位小数、科学计数法、非数值与超上限均被 422 拒绝\n";

// Accepted amounts: two decimals, one decimal, integer, and the upper bound.
$acceptedAmounts = ['0.01', '12.5', '12.50', '1', '999999999.99'];
$acceptedIds = [];
foreach ($acceptedAmounts as $index => $acceptedAmount) {
    $created = $service->create(6, reimbursementInput([
        'request_token' => reimbursementToken('good-amount-' . $index),
        'amount' => $acceptedAmount,
    ]));
    reimbursementCheck($created['created'] === true, '合法金额「' . $acceptedAmount . '」应被接受。');
    $acceptedIds[$acceptedAmount] = (int) $created['record_id'];
}
foreach (['0.01' => 1, '12.5' => 1250, '12.50' => 1250, '1' => 100] as $amount => $cents) {
    $saved = $service->requireOwned(6, $acceptedIds[$amount]);
    reimbursementCheck(reimbursementCents($saved['amount']) === $cents, '金额「' . $amount . '」保存后应等于 ' . $cents . ' 分。');
}
$maxRow = $service->requireOwned(6, $acceptedIds['999999999.99']);
reimbursementCheck(
    abs((float) $maxRow['amount'] - 999999999.99) < 0.01,
    '上限金额 999999999.99 应被接受并保存。'
);
echo "PASS  金额：两位小数、一位小数、整数与 999999999.99 上限接受\n";

// Currency rules.
$before = reimbursementCount($db, 'reimbursement_records', 'user_id = 6');
foreach (['ZZZ', 'RMB', 'CN', 'CNY1', 'cny', 'usd', '12', 'US', 'EURO', 'C$'] as $index => $invalidCurrency) {
    reimbursementExpectStatus(
        static fn () => $service->create(6, reimbursementInput([
            'request_token' => reimbursementToken('bad-currency-' . $index),
            'currency_code' => $invalidCurrency,
        ])),
        422,
        '非法币种「' . $invalidCurrency . '」必须按 422 拒绝。'
    );
}
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_records', 'user_id = 6') === $before,
    '非法币种不得写入任何记录。'
);
$usd = $service->create(6, reimbursementInput([
    'request_token' => $token('usd'),
    'currency_code' => 'USD',
    'amount' => '5.00',
]));
$usdRow = $service->requireOwned(6, (int) $usd['record_id']);
reimbursementCheck($usdRow['currency_code'] === 'USD', '合法币种 USD 应被保存。');
$defaultCurrencyInput = reimbursementInput([
    'request_token' => $token('default-currency'),
    'amount' => '6.00',
]);
unset($defaultCurrencyInput['currency_code']);
$defaultCurrency = $service->create(6, $defaultCurrencyInput);
$defaultCurrencyRow = $service->requireOwned(6, (int) $defaultCurrency['record_id']);
reimbursementCheck($defaultCurrencyRow['currency_code'] === 'CNY', '未提供币种时默认应为 CNY。');
echo "PASS  币种：非法/小写/长度不符拒绝，USD 接受，缺省 CNY\n";

// ------------------------------------------------- 1b. cents aggregation
reimbursementActAs(4);
$amountRecords = [
    ['0.10', 'CNY'], ['0.20', 'CNY'], ['0.07', 'CNY'], ['1234567.89', 'CNY'], ['0.01', 'USD'],
];
foreach ($amountRecords as $index => [$amount, $currency]) {
    $service->create(4, reimbursementInput([
        'request_token' => $token('cents-' . $index),
        'amount' => $amount,
        'currency_code' => $currency,
    ]));
}
$overview4 = $service->overview(4, '2026-12-29');
reimbursementCheckSummary(
    $overview4['pending'],
    5,
    ['CNY' => 123456826, 'USD' => 1],
    '概览待报销（分为单位、按币种分列）'
);
reimbursementCheckSummary($overview4['current_month'], 5, ['CNY' => 123456826, 'USD' => 1], '概览本月垫付');
reimbursementCheckSummary($overview4['reimbursed'], 0, [], '概览已报销（无数据不伪装 0）');
reimbursementCheck($overview4['oldest_pending_date'] === '2026-12-05', '最早待报销日期应为 2026-12-05。');
$page4 = $service->page(4, []);
reimbursementCheckSummary($page4['filtered'], 5, ['CNY' => 123456826, 'USD' => 1], '列表筛选合计（分为单位）');
reimbursementCheck(
    $overview4['pending']['by_currency']['CNY'] === 123456826,
    '0.10+0.20+0.07+1234567.89 必须按分相加为 123456826，不能出现浮点误差。'
);
reimbursementCheck($overview4['current_month']['month'] === '2026-12', 'current_month.month 应为 YYYY-MM。');
echo "PASS  金额以分为单位汇总，币种不混加（0.10+0.20+0.07+1234567.89=123456826 分）\n";

// ------------------------------------------------- 2. create idempotency
reimbursementActAs(1);
$idemInput = reimbursementInput([
    'request_token' => $token('idem'),
    'amount' => '20.00',
    'purpose' => '重复提交测试',
]);
$first = $service->create(1, $idemInput);
$second = $service->create(1, array_merge($idemInput, ['purpose' => '  重复提交测试  ', 'note' => null]));
reimbursementCheck($first['created'] === true && $second['created'] === false, '同输入重复提交：首次 created=true，重复 created=false。');
reimbursementCheck((int) $first['record_id'] === (int) $second['record_id'], '同输入重复提交必须返回同一 record_id。');
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_records', 'user_id = 1 AND request_token = ' . $db->quote($token('idem'))) === 1,
    '同输入重复提交不得重复插入。'
);
$conflict = array_merge($idemInput, ['amount' => '20.01']);
reimbursementExpectStatus(
    static fn () => $service->create(1, $conflict),
    409,
    '同一 request_token 不同输入必须返回 409。'
);
$idemRow = $service->requireOwned(1, (int) $first['record_id']);
reimbursementCheck(reimbursementCents($idemRow['amount']) === 2000, '409 冲突不得覆盖已保存记录。');
reimbursementCheck($idemRow['purpose'] === '重复提交测试', '409 冲突不得覆盖已保存事由。');
$newRecord = $service->create(1, array_merge($idemInput, ['request_token' => $token('idem-other-token')]));
reimbursementCheck(
    (int) $newRecord['record_id'] !== (int) $first['record_id'],
    '不同 request_token 的相同输入应新建一条记录。'
);
// request_token is unique per user, not globally.
$otherUserRecord = $service->create(2, $idemInput);
reimbursementCheck(
    (int) $otherUserRecord['record_id'] !== (int) $first['record_id']
        && (int) $service->requireOwned(2, (int) $otherUserRecord['record_id'])['user_id'] === 2,
    '不同用户可使用相同 request_token，各自独立保存。'
);
$otherUserId = (int) $otherUserRecord['record_id'];
$idemRecordId = (int) $first['record_id'];
echo "PASS  创建幂等：同输入复用、不同输入 409、不同 token/用户独立\n";

// ------------------------------------------------- 3. update (pending only)
$_SESSION = ['user_id' => 1, 'username' => 'admin', 'csrf_token' => 'reimbursement-test-token'];
$upd = $service->create(1, reimbursementInput([
    'request_token' => $token('update'),
    'amount' => '10.00',
    'purpose' => '待更新',
]));
$updId = (int) $upd['record_id'];
$service->update(1, $updId, [
    'expense_date' => '2026-12-06',
    'category' => 'meal',
    'amount' => '33.30',
    'currency_code' => 'USD',
    'project_id' => '',
    'purpose' => ' 更新后的餐费 ',
    'merchant' => '',
    'note' => ' 备注 ',
    'user_id' => 2,
    'status' => 'reimbursed',
    'reimbursed_date' => '2026-12-07',
    'reimbursement_ref' => 'HACK',
    'request_token' => $token('update-forged'),
]);
$updRow = $service->requireOwned(1, $updId);
reimbursementCheck($updRow['expense_date'] === '2026-12-06' && $updRow['category'] === 'meal', '更新应写入日期与类别。');
reimbursementCheck(reimbursementCents($updRow['amount']) === 3330 && $updRow['currency_code'] === 'USD', '更新应写入金额与币种。');
reimbursementCheck($updRow['purpose'] === '更新后的餐费' && $updRow['note'] === '备注', '更新应归一化 purpose/note。');
reimbursementCheck($updRow['merchant'] === null, '空 merchant 应归一化为 NULL。');
reimbursementCheck((int) $updRow['user_id'] === 1 && $updRow['status'] === 'pending', '更新不得通过伪造 user_id/status 越权或改状态。');
reimbursementCheck($updRow['reimbursed_date'] === null && $updRow['reimbursement_ref'] === null, '待报销更新不得写入报销日期/单号。');
$updStoredToken = (string) $db->query('SELECT request_token FROM reimbursement_records WHERE record_id = ' . $updId)->fetchColumn();
reimbursementCheck($updStoredToken === $token('update'), '更新忽略提交的 request_token，不得改写已保存的幂等键。');
reimbursementCheck($updRow['project_id'] === null, '空项目应归一化为 NULL。');

// Invalid update must not change anything.
reimbursementExpectStatus(
    static fn () => $service->update(1, $updId, reimbursementInput([
        'amount' => '1.234',
        'purpose' => '非法金额不应写入',
    ])),
    422,
    '更新时的非法金额必须按 422 拒绝。'
);
$afterBadUpdate = $service->requireOwned(1, $updId);
reimbursementCheck(
    reimbursementCents($afterBadUpdate['amount']) === 3330 && $afterBadUpdate['purpose'] === '更新后的餐费',
    '校验失败的更新不得改动记录。'
);
// Ownership and existence.
reimbursementExpectStatus(
    static fn () => $service->update(2, $updId, reimbursementInput(['request_token' => $token('x')])),
    404,
    '更新他人记录必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $service->update(1, 999999, reimbursementInput()),
    404,
    '更新不存在记录必须按 404 拒绝。'
);
reimbursementCheck($service->requireOwned(1, $updId)['purpose'] === '更新后的餐费', '越权/不存在更新不得改动原记录。');
echo "PASS  更新：待报销可改、伪造字段忽略、非法/越权/不存在拒绝\n";

// ------------------------------------------------- 4. state transitions
$st = $service->create(1, reimbursementInput([
    'request_token' => $token('status'),
    'expense_date' => '2026-12-10',
    'amount' => '10.00',
    'purpose' => '状态流转',
]));
$stId = (int) $st['record_id'];
reimbursementExpectStatus(
    static fn () => $service->markReimbursed(1, $stId, ['reimbursed_date' => '2026-12-09']),
    422,
    '报销日期早于发生日期必须按 422 拒绝。'
);
$badMarks = [
    ['reimbursed_date' => '2026-12-1'],
    ['reimbursed_date' => '2026-13-01'],
    ['reimbursed_date' => '2026-02-30'],
    ['reimbursed_date' => '2026-12-10', 'reimbursement_ref' => str_repeat('x', 101)],
    [],
];
foreach ($badMarks as $index => $badMark) {
    reimbursementExpectStatus(
        static fn () => $service->markReimbursed(1, $stId, $badMark),
        422,
        '非法标记已报销输入必须按 422 拒绝（index ' . $index . '）。'
    );
}
$stillPending = $service->requireOwned(1, $stId);
reimbursementCheck(
    $stillPending['status'] === 'pending' && $stillPending['reimbursed_date'] === null && $stillPending['reimbursement_ref'] === null,
    '标记失败不得改变状态或写入报销日期/单号。'
);

// Mark: same-day reimbursement is allowed; forged status must be ignored.
$changed = $service->markReimbursed(1, $stId, [
    'reimbursed_date' => '2026-12-10',
    'reimbursement_ref' => 'R-100',
    'status' => 'pending',
]);
reimbursementCheck($changed === true, '首次标记已报销应返回 true。');
$reimbursed = $service->requireOwned(1, $stId);
reimbursementCheck($reimbursed['status'] === 'reimbursed', '标记后状态应为 reimbursed（忽略伪造 status）。');
reimbursementCheck($reimbursed['reimbursed_date'] === '2026-12-10' && $reimbursed['reimbursement_ref'] === 'R-100', '标记应保存报销日期与单号。');
// Idempotent repeat: same data => no change (false); conflicting data => 409.
reimbursementCheck(
    $service->markReimbursed(1, $stId, ['reimbursed_date' => '2026-12-10', 'reimbursement_ref' => 'R-100']) === false,
    '重复提交相同标记数据应视为无变化（false）。'
);
reimbursementExpectStatus(
    static fn () => $service->markReimbursed(1, $stId, ['reimbursed_date' => '2026-12-11', 'reimbursement_ref' => 'R-100']),
    409,
    '已报销后以不同报销日期重复标记必须返回 409。'
);
reimbursementExpectStatus(
    static fn () => $service->markReimbursed(1, $stId, ['reimbursed_date' => '2026-12-10', 'reimbursement_ref' => 'R-999']),
    409,
    '已报销后以不同单号重复标记必须返回 409。'
);
$afterConflict = $service->requireOwned(1, $stId);
reimbursementCheck(
    $afterConflict['reimbursed_date'] === '2026-12-10' && $afterConflict['reimbursement_ref'] === 'R-100',
    '冲突的重复标记不得覆盖原报销日期/单号。'
);
// Reimbursed records are locked.
reimbursementExpectStatus(
    static fn () => $service->update(1, $stId, reimbursementInput(['purpose' => '已报销不可改'])),
    409,
    '更新已报销记录必须返回 409。'
);
reimbursementExpectStatus(
    static fn () => $service->deletePending(1, $stId),
    409,
    '删除已报销记录必须返回 409。'
);
reimbursementCheck($service->requireOwned(1, $stId)['purpose'] === '状态流转', '锁定期间记录不得改变。');
// Reopen clears the reimbursement fields.
$reopened = $service->reopen(1, $stId);
reimbursementCheck($reopened === true, '恢复待报销应返回 true。');
$pendingAgain = $service->requireOwned(1, $stId);
reimbursementCheck(
    $pendingAgain['status'] === 'pending' && $pendingAgain['reimbursed_date'] === null && $pendingAgain['reimbursement_ref'] === null,
    '恢复待报销必须清空报销日期与单号。'
);
reimbursementCheck($service->reopen(1, $stId) === false, '重复恢复待报销应视为无变化（false）。');
// Re-mark after reopening, with an empty optional ref.
reimbursementCheck(
    $service->markReimbursed(1, $stId, ['reimbursed_date' => '2026-12-11', 'reimbursement_ref' => '']) === true,
    '恢复后应可重新标记已报销。'
);
$reMarked = $service->requireOwned(1, $stId);
reimbursementCheck(
    $reMarked['status'] === 'reimbursed' && $reMarked['reimbursed_date'] === '2026-12-11' && $reMarked['reimbursement_ref'] === null,
    '重新标记应使用新日期，空单号归一化为 NULL。'
);
// Ownership / nonexistent.
reimbursementExpectStatus(
    static fn () => $service->markReimbursed(2, $stId, ['reimbursed_date' => '2026-12-11']),
    404,
    '标记他人记录必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $service->reopen(2, $stId),
    404,
    '恢复他人记录必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $service->markReimbursed(1, 999999, ['reimbursed_date' => '2026-12-11']),
    404,
    '标记不存在记录必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $service->reopen(1, 999999),
    404,
    '恢复不存在记录必须按 404 拒绝。'
);
// Reopen a pending record that was never reimbursed: no change.
$neverReimbursed = $service->create(1, reimbursementInput(['request_token' => $token('never-reimbursed'), 'purpose' => '从未报销']));
reimbursementCheck($service->reopen(1, (int) $neverReimbursed['record_id']) === false, '待报销记录恢复应视为无变化。');
echo "PASS  状态：日期顺序、锁定、幂等/冲突、恢复清空、越权 404\n";

// ------------------------------------------------- 5. project association
reimbursementActAs(1);
$projectRecord = $service->create(1, reimbursementInput([
    'request_token' => $token('project'),
    'project_id' => '1',
    'purpose' => '关联活动项目',
]));
$projectId = (int) $projectRecord['record_id'];
reimbursementCheck((int) $service->requireOwned(1, $projectId)['project_id'] === 1, '合法项目（字符串 ID）应保存为整数 project_id。');
// Missing project_id means "not provided": the existing association must be
// preserved for a viewer with view_projects too (only an explicit empty value
// from a viewer allowed to choose projects clears it).
$service->update(1, $projectId, reimbursementInput(['purpose' => '有权限更新但不提交项目']));
$preservedWithPerm = $service->requireOwned(1, $projectId);
reimbursementCheck((int) $preservedWithPerm['project_id'] === 1, '有 view_projects 时更新未提交 project_id 也必须保留原项目关联。');
reimbursementCheck($preservedWithPerm['purpose'] === '有权限更新但不提交项目', '未提交 project_id 的更新仍应写入其他字段。');
$archivedRecord = $service->create(1, reimbursementInput([
    'request_token' => $token('project-archived'),
    'project_id' => '2',
    'purpose' => '关联归档项目',
]));
reimbursementCheck((int) $service->requireOwned(1, (int) $archivedRecord['record_id'])['project_id'] === 2, '归档项目仍可作为历史归属标签。');
$emptyProject = $service->create(1, reimbursementInput([
    'request_token' => $token('project-empty'),
    'project_id' => '',
    'purpose' => '空项目',
]));
reimbursementCheck($service->requireOwned(1, (int) $emptyProject['record_id'])['project_id'] === null, '空项目字符串应归一化为 NULL。');
// Without view_projects the service must refuse project association and not write.
reimbursementActAs(2);
$before = reimbursementCount($db, 'reimbursement_records', 'user_id = 2');
reimbursementExpectStatus(
    static fn () => $service->create(2, reimbursementInput([
        'request_token' => reimbursementToken('project-no-perm'),
        'project_id' => '1',
    ])),
    403,
    '无 view_projects 时关联项目必须按 403 拒绝。'
);
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_records', 'user_id = 2') === $before,
    '无 view_projects 的项目关联失败不得写入记录。'
);
reimbursementActAs(1);
// Unknown / malformed project IDs map to 422 (contract 404 is not leaked).
foreach (['999', '0', '-1', 'abc', '1.5', '999999'] as $index => $badProject) {
    reimbursementExpectStatus(
        static fn () => $service->create(1, reimbursementInput([
            'request_token' => reimbursementToken('project-bad-' . $index),
            'project_id' => $badProject,
        ])),
        422,
        '非法/不存在项目「' . $badProject . '」必须按 422 拒绝。'
    );
}
// Missing contract cannot validate a project.
$noCatalogService = new ReimbursementService($db);
$before = reimbursementCount($db, 'reimbursement_records', 'user_id = 1');
reimbursementExpectStatus(
    static fn () => $noCatalogService->create(1, reimbursementInput([
        'request_token' => reimbursementToken('project-no-catalog'),
        'project_id' => '1',
    ])),
    422,
    '缺少项目目录契约时关联项目必须按 422 拒绝。'
);
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_records', 'user_id = 1') === $before,
    '缺少项目目录契约时不得写入记录。'
);
// Update can set, reject and clear a project.
$service->update(1, $updId, reimbursementInput([
    'expense_date' => '2026-12-06',
    'category' => 'meal',
    'amount' => '33.30',
    'currency_code' => 'USD',
    'project_id' => '2',
    'purpose' => '更新为归档项目',
]));
reimbursementCheck((int) $service->requireOwned(1, $updId)['project_id'] === 2, '更新应可设置项目关联。');
// Omitting project_id preserves the archived association; an explicit empty
// value (form select cleared) is what clears it.
$service->update(1, $updId, reimbursementInput([
    'expense_date' => '2026-12-06',
    'category' => 'meal',
    'amount' => '33.30',
    'currency_code' => 'USD',
    'purpose' => '省略项目保留归档关联',
]));
$preservedArchived = $service->requireOwned(1, $updId);
reimbursementCheck((int) $preservedArchived['project_id'] === 2, '更新省略 project_id 时必须保留原归档项目关联。');
reimbursementExpectStatus(
    static fn () => $service->update(1, $updId, reimbursementInput(['project_id' => '999'])),
    422,
    '更新为不存在项目必须按 422 拒绝。'
);
reimbursementCheck((int) $service->requireOwned(1, $updId)['project_id'] === 2, '更新项目校验失败不得改动记录。');
$service->update(1, $updId, reimbursementInput([
    'expense_date' => '2026-12-06',
    'category' => 'meal',
    'amount' => '33.30',
    'currency_code' => 'USD',
    'project_id' => '',
    'purpose' => '清除项目',
]));
reimbursementCheck($service->requireOwned(1, $updId)['project_id'] === null, '更新空项目应清除关联。');
// Without view_projects a viewer still edits their own record. The permission
// is checked only when a project is actually submitted; omitting project_id
// (which is how the edit form renders for such a viewer) must keep the stored
// association instead of silently clearing it.
reimbursementActAs(2);
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (2, 1)');
$service->update(2, $otherUserId, reimbursementInput([
    'project_id' => '1',
    'purpose' => '用户 2 先关联项目',
]));
reimbursementCheck((int) $service->requireOwned(2, $otherUserId)['project_id'] === 1, '有 view_projects 时用户 2 可设置项目关联。');
$db->exec('DELETE FROM Role_Permissions WHERE role_id = 2 AND permission_id = 1');
$service->update(2, $otherUserId, reimbursementInput(['purpose' => '无权限编辑保留项目']));
$preservedNoPerm = $service->requireOwned(2, $otherUserId);
reimbursementCheck(
    (int) $preservedNoPerm['project_id'] === 1,
    '无 view_projects 编辑自己已关联项目的记录且表单不提交 project_id 时，必须保留原 project_id。'
);
reimbursementCheck($preservedNoPerm['purpose'] === '无权限编辑保留项目', '无 view_projects 仍可编辑自己记录的其他字段。');
reimbursementCheck((int) $preservedNoPerm['user_id'] === 2 && $preservedNoPerm['status'] === 'pending', '保留项目的编辑不得改变归属或状态。');
reimbursementExpectStatus(
    static fn () => $service->update(2, $otherUserId, reimbursementInput(['project_id' => '1'])),
    403,
    '无 view_projects 时显式提交项目必须按 403 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $service->update(2, $otherUserId, reimbursementInput(['project_id' => '2'])),
    403,
    '无 view_projects 时改为其他项目必须按 403 拒绝。'
);
$afterDeniedUpdates = $service->requireOwned(2, $otherUserId);
reimbursementCheck((int) $afterDeniedUpdates['project_id'] === 1, '被 403 拒绝的项目变更不得改动原关联。');
reimbursementCheck($afterDeniedUpdates['purpose'] === '无权限编辑保留项目', '被 403 拒绝的更新不得改动其他字段。');
echo "PASS  项目关联：view_projects + 契约校验、非法/不存在 422、归档可保留、可清除、无权限编辑保留原项目\n";

// ------------------------------------------------- 6. receipts
$pngBytes = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
);
if (!is_string($pngBytes) || $pngBytes === '') {
    throw new RuntimeException('Unable to decode the PNG fixture.');
}
$tempFiles = [];
$makeTemp = static function (string $content, string $prefix) use (&$tempFiles): string {
    $path = tempnam(sys_get_temp_dir(), $prefix);
    if ($path === false) {
        throw new RuntimeException('Unable to create temp file.');
    }
    file_put_contents($path, $content);
    $tempFiles[] = $path;

    return $path;
};
$pngPath = $makeTemp($pngBytes, 'reimb-png-');
$textPath = $makeTemp('this is not an image', 'reimb-txt-');
$bigPath = $makeTemp(str_repeat('x', 5 * 1024 * 1024 + 1), 'reimb-big-');

reimbursementActAs(1);
$rec = $service->create(1, reimbursementInput([
    'request_token' => $token('receipt-main'),
    'expense_date' => '2026-12-10',
    'amount' => '50.00',
    'purpose' => '收据主记录',
]));
$recId = (int) $rec['record_id'];

$uploadCountBefore = count($storage->uploads);
$rid1 = $receipts->add(1, $recId, $pngPath, '收据 1.png', $storage);
reimbursementCheck($rid1 > 0, 'add() 应返回收据主键。');
$key1 = (string) $db->query('SELECT object_key FROM reimbursement_receipts WHERE receipt_id = ' . $rid1)->fetchColumn();
reimbursementCheck(
    preg_match('#^reimbursements/1/' . $recId . '/[0-9a-f]{32}\.png$#', $key1) === 1,
    '对象键必须为 reimbursements/<user>/<record>/<32 hex>.<ext>，实际：' . $key1
);
$receiptRow1 = $db->query('SELECT * FROM reimbursement_receipts WHERE receipt_id = ' . $rid1)->fetch();
reimbursementCheck((int) $receiptRow1['record_id'] === $recId, '收据记录必须归属指定报销。');
reimbursementCheck($receiptRow1['original_name'] === '收据 1.png', '应保留清洗后的原文件名。');
reimbursementCheck($receiptRow1['content_type'] === 'image/png', 'content_type 必须由服务端嗅探为 image/png。');
reimbursementCheck((int) $receiptRow1['file_size'] === strlen($pngBytes), 'file_size 应为实际字节数。');
reimbursementCheck((int) $receiptRow1['uploaded_by'] === 1, 'uploaded_by 必须为当前上传用户。');
reimbursementCheck(is_string($receiptRow1['created_at']) && $receiptRow1['created_at'] !== '', 'created_at 应写入。');
reimbursementCheck(count($storage->uploads) === $uploadCountBefore + 1, '上传成功后应写入对象存储一次。');
$upload1 = $storage->uploads[count($storage->uploads) - 1];
reimbursementCheck(
    $upload1['key'] === $key1 && $upload1['content_type'] === 'image/png' && $upload1['bytes'] === $pngBytes,
    '对象存储收到的键、类型与字节必须与数据库记录一致。'
);
$rid2 = $receipts->add(1, $recId, $pngPath, '..\\..\\evil.png', $storage);
$key2 = (string) $db->query('SELECT object_key FROM reimbursement_receipts WHERE receipt_id = ' . $rid2)->fetchColumn();
$receiptRow2 = $db->query('SELECT * FROM reimbursement_receipts WHERE receipt_id = ' . $rid2)->fetch();
reimbursementCheck($receiptRow2['original_name'] === 'evil.png', '原文件名必须去除路径部分。');
reimbursementCheck($key1 !== $key2, '同一记录的每张收据必须使用唯一对象键。');

$listed = $receipts->receiptsForRecord(1, $recId);
reimbursementCheck(count($listed) === 2, 'receiptsForRecord 应返回 2 张收据。');
foreach (['receipt_id', 'original_name', 'content_type', 'file_size', 'created_at'] as $needle) {
    reimbursementCheck(array_key_exists($needle, $listed[0]), 'receiptsForRecord 行必须包含 ' . $needle . '。');
}
$ownedReceipt = $receipts->requireOwnedReceipt(1, $rid1);
reimbursementCheck(
    (int) $ownedReceipt['receipt_id'] === $rid1
        && (int) $ownedReceipt['record_id'] === $recId
        && $ownedReceipt['object_key'] === $key1,
    'requireOwnedReceipt 应返回收据与归属信息。'
);

// Ownership: another user cannot list/add/read/delete.
reimbursementExpectStatus(
    static fn () => $receipts->receiptsForRecord(2, $recId),
    404,
    '查看他人记录收据必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $receipts->add(2, $recId, $pngPath, 'hack.png', $storage),
    404,
    '向他人记录上传收据必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $receipts->requireOwnedReceipt(2, $rid1),
    404,
    '读取他人收据必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $receipts->delete(2, $recId, $rid1, $storage),
    404,
    '删除他人收据必须按 404 拒绝。'
);
reimbursementCheck(reimbursementCount($db, 'reimbursement_receipts', 'record_id = ' . $recId) === 2, '越权操作不得改动收据。');
// Invalid uploads.
$uploadsBefore = count($storage->uploads);
reimbursementExpectStatus(
    static fn () => $receipts->add(1, $recId, $textPath, 'note.txt', $storage),
    422,
    '非图片格式必须按 422 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $receipts->add(1, $recId, $bigPath, 'big.png', $storage),
    422,
    '超过 5 MiB 的图片必须按 422 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $receipts->add(1, 999999, $pngPath, 'ghost.png', $storage),
    404,
    '向不存在记录上传收据必须按 404 拒绝。'
);
reimbursementCheck(
    count($storage->uploads) === $uploadsBefore
        && reimbursementCount($db, 'reimbursement_receipts', 'record_id = ' . $recId) === 2,
    '校验失败的收据上传不得写对象或数据库。'
);
// NOTE: the "storage not configured" 503 guard lives in the plugin route
// handler (covered by reimbursement_web_test.php), because the service only
// receives an ObjectStorageInterface and the contract has no configured flag.
// Reimbursed records lock receipts (add/delete 409) while viewing still works.
reimbursementCheck(
    $service->markReimbursed(1, $recId, ['reimbursed_date' => '2026-12-10']) === true,
    '有收据的记录应可标记已报销。'
);
reimbursementExpectStatus(
    static fn () => $receipts->add(1, $recId, $pngPath, 'locked.png', $storage),
    409,
    '给已报销记录新增收据必须返回 409。'
);
reimbursementExpectStatus(
    static fn () => $receipts->delete(1, $recId, $rid1, $storage),
    409,
    '删除已报销记录的收据必须返回 409。'
);
reimbursementCheck(
    count($receipts->receiptsForRecord(1, $recId)) === 2,
    '已报销记录应仍可查看收据列表。'
);
reimbursementCheck(
    (int) $receipts->requireOwnedReceipt(1, $rid1)['receipt_id'] === $rid1,
    '已报销记录应仍可查看单张收据。'
);
reimbursementCheck(
    $service->reopen(1, $recId) === true,
    '已报销记录应可恢复待报销以修改收据。'
);
// Delete: ownership/mismatch guards, then success.
$rec2 = $service->create(1, reimbursementInput([
    'request_token' => $token('receipt-other-record'),
    'purpose' => '另一条记录',
]));
$rec2Id = (int) $rec2['record_id'];
reimbursementExpectStatus(
    static fn () => $receipts->delete(1, $rec2Id, $rid1, $storage),
    404,
    '收据不属于指定记录时必须按 404 拒绝。'
);
reimbursementExpectStatus(
    static fn () => $receipts->delete(1, $recId, 999999, $storage),
    404,
    '删除不存在收据必须按 404 拒绝。'
);
reimbursementCheck(reimbursementCount($db, 'reimbursement_receipts', 'record_id = ' . $recId) === 2, '失败的删除不得改动收据。');
$deletesBefore = count($storage->deletes);
$receipts->delete(1, $recId, $rid1, $storage);
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_receipts', 'receipt_id = ' . $rid1) === 0,
    '删除收据应先删除数据库记录。'
);
reimbursementCheck(
    count($storage->deletes) === $deletesBefore + 1 && $storage->deletes[$deletesBefore] === $key1,
    '删除收据后应清理对应对象。'
);
reimbursementExpectStatus(
    static fn () => $receipts->delete(1, $recId, $rid1, $storage),
    404,
    '重复删除已删除收据必须按 404 拒绝。'
);
$receipts->delete(1, $recId, $rid2, $storage);
reimbursementCheck(reimbursementCount($db, 'reimbursement_receipts', 'record_id = ' . $recId) === 0, '两张收据都应可删除。');
// removeStoredObjects never throws on cleanup failure (best effort, logs only).
$storage->failDelete = true;
try {
    $receipts->removeStoredObjects(['reimbursements/1/x/' . str_repeat('a', 32) . '.png'], $storage);
} catch (Throwable $exception) {
    throw new RuntimeException('removeStoredObjects 清理失败不得抛出，应由调用方记录日志：' . $exception->getMessage());
} finally {
    $storage->failDelete = false;
}

// Max 10 receipts per record.
$maxRec = $service->create(1, reimbursementInput([
    'request_token' => $token('receipt-max'),
    'expense_date' => '2026-12-12',
    'amount' => '5.00',
    'purpose' => '收据上限',
]));
$maxRecId = (int) $maxRec['record_id'];
$maxIds = [];
for ($index = 1; $index <= 10; $index++) {
    $maxIds[] = $receipts->add(1, $maxRecId, $pngPath, '收据-' . $index . '.png', $storage);
}
reimbursementCheck(count($receipts->receiptsForRecord(1, $maxRecId)) === 10, '每条记录应可上传 10 张收据。');
$uploadsBefore = count($storage->uploads);
reimbursementExpectStatus(
    static fn () => $receipts->add(1, $maxRecId, $pngPath, '收据-11.png', $storage),
    422,
    '第 11 张收据必须按 422 拒绝。'
);
reimbursementCheck(
    count($storage->uploads) === $uploadsBefore
        && count($receipts->receiptsForRecord(1, $maxRecId)) === 10,
    '超过上限时不得写入对象或数据库。'
);
$service->markReimbursed(1, $maxRecId, ['reimbursed_date' => '2026-12-12']);
reimbursementExpectStatus(
    static fn () => $receipts->add(1, $maxRecId, $pngPath, 'locked.png', $storage),
    409,
    '已报销记录不得再新增收据（上限场景）。'
);
echo "PASS  收据：上传/嗅探/归属/上限 10/锁定 409/删除/失败清理不抛\n";

// ------------------------------------------------- 7. delete record + objects
$delRec = $service->create(1, reimbursementInput([
    'request_token' => $token('delete-record'),
    'expense_date' => '2026-12-13',
    'amount' => '8.00',
    'purpose' => '待删除记录',
]));
$delRecId = (int) $delRec['record_id'];
$delReceiptIds = [
    $receipts->add(1, $delRecId, $pngPath, '删除收据 1.png', $storage),
    $receipts->add(1, $delRecId, $pngPath, '删除收据 2.png', $storage),
];
$delKeys = [];
foreach ($delReceiptIds as $delReceiptId) {
    $delKeys[] = (string) $receipts->requireOwnedReceipt(1, $delReceiptId)['object_key'];
}
reimbursementExpectStatus(
    static fn () => $service->deletePending(2, $delRecId),
    404,
    '删除他人记录必须按 404 拒绝。'
);
reimbursementCheck(reimbursementCount($db, 'reimbursement_records', 'record_id = ' . $delRecId) === 1, '越权删除不得改动记录。');
$deletedKeys = $service->deletePending(1, $delRecId);
sort($deletedKeys);
$expectedKeys = $delKeys;
sort($expectedKeys);
reimbursementCheck($deletedKeys === $expectedKeys, 'deletePending 必须返回待清理的收据对象键。');
reimbursementCheck(reimbursementCount($db, 'reimbursement_records', 'record_id = ' . $delRecId) === 0, '删除后记录必须消失。');
reimbursementCheck(
    reimbursementCount($db, 'reimbursement_receipts', 'record_id = ' . $delRecId) === 0,
    '删除记录时收据数据库记录必须一并删除。'
);
reimbursementExpectStatus(
    static fn () => $service->requireOwned(1, $delRecId),
    404,
    '删除后读取记录必须按 404 拒绝。'
);
$deletesBefore = count($storage->deletes);
$receipts->removeStoredObjects($deletedKeys, $storage);
$newDeletes = array_slice($storage->deletes, $deletesBefore);
sort($newDeletes);
reimbursementCheck($newDeletes === $expectedKeys, 'removeStoredObjects 必须清理 deletePending 返回的对象。');
// No receipts => empty key list; nonexistent => 404.
$plain = $service->create(1, reimbursementInput(['request_token' => $token('delete-plain'), 'purpose' => '无收据']));
$plainId = (int) $plain['record_id'];
reimbursementCheck($service->deletePending(1, $plainId) === [], '无收据记录删除应返回空对象键列表。');
reimbursementExpectStatus(
    static fn () => $service->deletePending(1, 999999),
    404,
    '删除不存在记录必须按 404 拒绝。'
);
echo "PASS  删除：仅待报销可删、收据数据库记录级联删除、对象键返回并清理\n";

// ------------------------------------------------- 8. query dataset (user 3)
reimbursementActAs(3);
// user1 record exists only to prove filters never cross users.
reimbursementInsert($db, 107, [
    'user_id' => 1, 'project_id' => 1, 'expense_date' => '2026-12-15', 'category' => 'meal',
    'amount' => '99.00', 'purpose' => '他人的午餐', 'merchant' => 'PrivateDiner',
]);
reimbursementInsert($db, 101, [
    'user_id' => 3, 'project_id' => 1, 'expense_date' => '2026-12-05', 'category' => 'transport',
    'amount' => '12.50', 'purpose' => 'Taxi', 'merchant' => 'CityCab',
]);
reimbursementInsert($db, 102, [
    'user_id' => 3, 'project_id' => 1, 'expense_date' => '2026-12-20', 'category' => 'meal',
    'amount' => '20.00', 'purpose' => '客户午餐', 'merchant' => '楼下面馆',
]);
reimbursementInsert($db, 103, [
    'user_id' => 3, 'project_id' => 2, 'expense_date' => '2026-11-28', 'category' => 'office',
    'amount' => '7.30', 'purpose' => '打印纸', 'status' => 'reimbursed',
    'reimbursed_date' => '2026-12-01', 'reimbursement_ref' => 'R-001',
]);
reimbursementInsert($db, 104, [
    'user_id' => 3, 'project_id' => null, 'expense_date' => '2026-12-10', 'category' => 'materials',
    'amount' => '100.00', 'currency_code' => 'USD', 'purpose' => 'Lumber 100%',
    'merchant' => 'BuildMart', 'note' => 'urgent',
]);
reimbursementInsert($db, 105, [
    'user_id' => 3, 'project_id' => 3, 'expense_date' => '2026-12-11', 'category' => 'tools',
    'amount' => '3.00', 'purpose' => '螺丝刀',
]);
reimbursementInsert($db, 106, [
    'user_id' => 3, 'project_id' => null, 'expense_date' => '2026-12-05', 'category' => 'other',
    'amount' => '1.00', 'purpose' => '杂项',
]);
$db->exec("INSERT INTO reimbursement_receipts (receipt_id, record_id, object_key, original_name, content_type, file_size, uploaded_by, created_at)
    VALUES (501, 101, 'reimbursements/3/101/abcdef0123456789abcdef0123456789.png', '打车发票.png', 'image/png', 100, 3, '2026-12-05 10:00:00')");

$page = $service->page(3, []);
reimbursementCheck($page['total'] === 6, '未筛选时本人记录总数应为 6，实际 ' . $page['total']);
reimbursementCheck($page['offset'] === 0 && $page['limit'] === 50, '默认 offset=0、limit=50。');
reimbursementCheck(
    reimbursementIds($page['records']) === [102, 105, 104, 106, 101, 103],
    '默认排序必须为 expense_date DESC, record_id DESC：' . json_encode(reimbursementIds($page['records']))
);
reimbursementCheck(
    $page['filters'] === ['month' => '', 'status' => 'all', 'category' => '', 'project_id' => null, 'q' => ''],
    '默认 filters 必须归一化：' . json_encode($page['filters'], JSON_UNESCAPED_UNICODE)
);
reimbursementCheck(
    $page['status_counts'] === ['all' => 6, 'pending' => 5, 'reimbursed' => 1],
    '默认状态计数应为 all=6/pending=5/reimbursed=1：' . json_encode($page['status_counts'])
);
reimbursementCheckSummary($page['filtered'], 6, ['CNY' => 4380, 'USD' => 10000], '未筛选筛选合计');
$requiredRecordKeys = [
    'record_id', 'user_id', 'project_id', 'expense_date', 'category', 'amount', 'currency_code',
    'purpose', 'merchant', 'note', 'status', 'reimbursed_date', 'reimbursement_ref',
    'created_at', 'updated_at', 'receipt_count',
];
foreach ($requiredRecordKeys as $key) {
    reimbursementCheck(array_key_exists($key, $page['records'][0]), 'page 记录行缺少字段 ' . $key . '。');
}
$recordByIndex = [];
foreach ($page['records'] as $record) {
    $recordByIndex[(int) $record['record_id']] = $record;
    reimbursementCheck((int) $record['user_id'] === 3, '列表只能返回本人记录。');
}
reimbursementCheck((int) $recordByIndex[101]['receipt_count'] === 1, '记录 101 收据张数应为 1。');
reimbursementCheck((int) $recordByIndex[102]['receipt_count'] === 0, '记录 102 收据张数应为 0。');
reimbursementCheck($recordByIndex[104]['currency_code'] === 'USD', 'USD 记录币种应正确。');

// pending: earliest first (expense_date ASC, record_id ASC).
$pendingPage = $service->page(3, ['status' => 'pending']);
reimbursementCheck(
    reimbursementIds($pendingPage['records']) === [101, 106, 104, 105, 102],
    '待报销必须按最早垫付优先（expense_date ASC, record_id ASC）：' . json_encode(reimbursementIds($pendingPage['records']))
);
reimbursementCheck($pendingPage['total'] === 5, '待报销总数应为 5。');
reimbursementCheck($pendingPage['status_counts'] === ['all' => 6, 'pending' => 5, 'reimbursed' => 1], '状态计数不随 status 筛选变化。');
reimbursementCheckSummary($pendingPage['filtered'], 5, ['CNY' => 3650, 'USD' => 10000], '待报销筛选合计');
reimbursementCheck($pendingPage['filters']['status'] === 'pending', 'filters.status 应为 pending。');

$reimbursedPage = $service->page(3, ['status' => 'reimbursed']);
reimbursementCheck(reimbursementIds($reimbursedPage['records']) === [103], '已报销筛选应只返回 103。');
reimbursementCheck($reimbursedPage['total'] === 1, '已报销总数应为 1。');
reimbursementCheck($reimbursedPage['status_counts'] === ['all' => 6, 'pending' => 5, 'reimbursed' => 1], '已报销筛选下状态计数仍为全量计数。');
reimbursementCheckSummary($reimbursedPage['filtered'], 1, ['CNY' => 730], '已报销筛选合计');

// month / category / project / q filters.
$monthPage = $service->page(3, ['month' => '2026-12']);
reimbursementCheck(
    reimbursementIds($monthPage['records']) === [102, 105, 104, 106, 101],
    '月份筛选只应包含 12 月记录并按最新在前：' . json_encode(reimbursementIds($monthPage['records']))
);
reimbursementCheck($monthPage['filters']['month'] === '2026-12', 'filters.month 应保留 2026-12。');
reimbursementCheck($monthPage['status_counts'] === ['all' => 5, 'pending' => 5, 'reimbursed' => 0], '月份筛选下状态计数应排除 11 月记录。');
reimbursementCheckSummary($monthPage['filtered'], 5, ['CNY' => 3650, 'USD' => 10000], '月份筛选合计');

$categoryPage = $service->page(3, ['category' => 'meal']);
reimbursementCheck(reimbursementIds($categoryPage['records']) === [102], '类别筛选 meal 只应返回 102。');
reimbursementCheck($categoryPage['status_counts'] === ['all' => 1, 'pending' => 1, 'reimbursed' => 0], '类别筛选下状态计数应随之变化。');
reimbursementCheckSummary($categoryPage['filtered'], 1, ['CNY' => 2000], '类别筛选合计');
$categoryEmpty = $service->page(3, ['category' => 'meal', 'status' => 'reimbursed']);
reimbursementCheck($categoryEmpty['records'] === [] && $categoryEmpty['total'] === 0, '组合筛选无结果时应返回空列表。');
reimbursementCheck($categoryEmpty['status_counts'] === ['all' => 1, 'pending' => 1, 'reimbursed' => 0], '无结果时状态计数仍按非 status 条件计算。');
reimbursementCheckSummary($categoryEmpty['filtered'], 0, [], '无结果筛选合计');

$projectPage = $service->page(3, ['project_id' => '1']);
reimbursementCheck(reimbursementIds($projectPage['records']) === [102, 101], '项目筛选 1 应返回 102、101。');
reimbursementCheck($projectPage['filters']['project_id'] === 1, 'filters.project_id 应归一化为 int。');
reimbursementCheck($projectPage['status_counts'] === ['all' => 2, 'pending' => 2, 'reimbursed' => 0], '项目筛选下状态计数应为 2/2/0。');
reimbursementCheckSummary($projectPage['filtered'], 2, ['CNY' => 3250], '项目筛选合计');
$archivedProjectPage = $service->page(3, ['project_id' => '2']);
reimbursementCheck(reimbursementIds($archivedProjectPage['records']) === [103], '归档项目筛选应返回历史记录 103。');
reimbursementCheckSummary($archivedProjectPage['filtered'], 1, ['CNY' => 730], '归档项目筛选合计');

$queryCases = [
    'lumber' => [104],
    'LUMBER' => [104],
    '100%' => [104],
    '%' => [104],
    '_' => [],
    'buildmart' => [104],
    'citycab' => [101],
    'urgent' => [104],
    '午餐' => [102],
    '楼下面馆' => [102],
    '他人的午餐' => [],
    'no-such-purpose' => [],
];
foreach ($queryCases as $keyword => $expectedIds) {
    $keywordPage = $service->page(3, ['q' => (string) $keyword]);
    reimbursementCheck(
        reimbursementIds($keywordPage['records']) === $expectedIds,
        '关键字「' . $keyword . '」应匹配 ' . json_encode($expectedIds) . '，实际 ' . json_encode(reimbursementIds($keywordPage['records']))
    );
    reimbursementCheck($keywordPage['filters']['q'] === (string) $keyword, 'filters.q 应保留关键字。');
}
// % and _ are literal, not SQL wildcards: q='%' must not match every row.
$percentPage = $service->page(3, ['q' => '%']);
reimbursementCheck($percentPage['total'] === 1 && reimbursementIds($percentPage['records']) === [104], 'q 中的 % 必须按字面匹配，不得匹配全部记录。');

$combined = $service->page(3, ['status' => 'pending', 'month' => '2026-12', 'category' => 'meal']);
reimbursementCheck(reimbursementIds($combined['records']) === [102], '组合筛选应只返回 102。');
reimbursementCheck($combined['status_counts'] === ['all' => 1, 'pending' => 1, 'reimbursed' => 0], '组合筛选下状态计数应为 1/1/0。');
reimbursementCheckSummary($combined['filtered'], 1, ['CNY' => 2000], '组合筛选合计');

// Pagination: offset slice, filtered total independent of offset.
$offsetPage = $service->page(3, ['offset' => '2']);
reimbursementCheck(reimbursementIds($offsetPage['records']) === [104, 106, 101, 103], 'offset=2 应跳过前两条：' . json_encode(reimbursementIds($offsetPage['records'])));
reimbursementCheck($offsetPage['offset'] === 2 && $offsetPage['total'] === 6, 'offset=2 时 offset=2、total=6。');
reimbursementCheckSummary($offsetPage['filtered'], 6, ['CNY' => 4380, 'USD' => 10000], '分页不改变筛选合计');
foreach (['-5', 'abc', '2.5', ''] as $badOffset) {
    $fallbackPage = $service->page(3, ['offset' => $badOffset]);
    reimbursementCheck($fallbackPage['offset'] === 0, '非法 offset「' . $badOffset . '」必须按 0 处理。');
    reimbursementCheck(reimbursementIds($fallbackPage['records']) === [102, 105, 104, 106, 101, 103], '非法 offset 应返回第一页。');
}
$beyondPage = $service->page(3, ['offset' => '100']);
reimbursementCheck($beyondPage['records'] === [] && $beyondPage['total'] === 6 && $beyondPage['offset'] === 100, '超出范围的 offset 应返回空页但保留 total。');
reimbursementCheckSummary($beyondPage['filtered'], 6, ['CNY' => 4380, 'USD' => 10000], '超出范围分页仍保留筛选合计');

// Invalid filters are rejected (422) per contract.
reimbursementExpectStatus(static fn () => $service->page(3, ['status' => 'bogus']), 422, '非法 status 筛选必须按 422 拒绝。');
reimbursementExpectStatus(static fn () => $service->page(3, ['category' => 'bogus']), 422, '非法 category 筛选必须按 422 拒绝。');
reimbursementExpectStatus(static fn () => $service->page(3, ['month' => '2026-13']), 422, '非法 month 筛选必须按 422 拒绝。');
reimbursementExpectStatus(static fn () => $service->page(3, ['month' => '2026-1']), 422, '非 YYYY-MM 的 month 筛选必须按 422 拒绝。');
echo "PASS  筛选：月份/状态/类别/项目/关键字（% 与 _ 字面）、组合、分页、状态计数、筛选合计\n";

// Isolation and permission-dependent project filter.
reimbursementActAs(2);
$user2Page = $service->page(2, ['project_id' => '1']);
reimbursementCheck($user2Page['total'] === 1 && reimbursementIds($user2Page['records']) === [$otherUserId], '用户 2 只应看到自己的 1 条记录。');
reimbursementCheck($user2Page['filters']['project_id'] === null, '无 view_projects 时项目筛选应被忽略（project_id 归一化为 null）。');
$user3Own = $service->page(3, ['q' => '他人的午餐']);
reimbursementCheck($user3Own['records'] === [], '用户 3 的查询不得命中用户 1 的记录。');
reimbursementActAs(1);
$user1Search = $service->page(1, ['q' => 'Lumber']);
reimbursementCheck($user1Search['records'] === [], '用户 1 的查询不得命中用户 3 的记录。');
$emptyPage = $service->page(5, []);
reimbursementCheck(
    $emptyPage['records'] === [] && $emptyPage['total'] === 0 && $emptyPage['status_counts'] === ['all' => 0, 'pending' => 0, 'reimbursed' => 0],
    '无记录用户的列表应为空且计数为 0。'
);
reimbursementCheckSummary($emptyPage['filtered'], 0, [], '无记录用户筛选合计');
echo "PASS  隔离：仅本人、无 view_projects 时项目筛选忽略\n";

// ------------------------------------------------- 9. overview
$overview = $service->overview(3, '2026-12-29');
reimbursementCheckSummary($overview['pending'], 5, ['CNY' => 3650, 'USD' => 10000], '概览待报销');
reimbursementCheckSummary($overview['reimbursed'], 1, ['CNY' => 730], '概览已报销');
reimbursementCheckSummary($overview['current_month'], 5, ['CNY' => 3650, 'USD' => 10000], '概览本月垫付');
reimbursementCheck($overview['current_month']['month'] === '2026-12', '概览本月月份应为 2026-12。');
reimbursementCheck($overview['oldest_pending_date'] === '2026-12-05', '最早待报销日期应为 2026-12-05。');
// Cards are all-time own records, independent of any list filter: switching the
// "today" only changes current_month, not pending/reimbursed.
$overviewNov = $service->overview(3, '2026-11-15');
reimbursementCheckSummary($overviewNov['pending'], 5, ['CNY' => 3650, 'USD' => 10000], '概览待报销不随 today 变化');
reimbursementCheckSummary($overviewNov['reimbursed'], 1, ['CNY' => 730], '概览已报销不随 today 变化');
reimbursementCheckSummary($overviewNov['current_month'], 1, ['CNY' => 730], '概览本月按传入 today 的月份统计');
reimbursementCheck($overviewNov['current_month']['month'] === '2026-11', 'today=2026-11-15 时本月应为 2026-11。');
reimbursementCheck($overviewNov['oldest_pending_date'] === '2026-12-05', '最早待报销日期不随 today 变化。');
$emptyOverview = $service->overview(5, '2026-12-29');
reimbursementCheckSummary($emptyOverview['pending'], 0, [], '空用户待报销');
reimbursementCheckSummary($emptyOverview['reimbursed'], 0, [], '空用户已报销');
reimbursementCheckSummary($emptyOverview['current_month'], 0, [], '空用户本月');
reimbursementCheck($emptyOverview['current_month']['month'] === '2026-12', '空用户本月仍应返回月份。');
reimbursementCheck($emptyOverview['oldest_pending_date'] === null, '空用户最早待报销日期必须为 null，不得伪装日期。');
echo "PASS  概览：全部记录按币种分列、已报销/待报销/本月、最早待报销日期、空用户不伪装 0\n";

// ------------------------------------------------- 10. exportData
reimbursementActAs(3);
$exportPending = $service->exportData(3, ['status' => 'pending']);
reimbursementCheck(
    reimbursementIds($exportPending['records']) === [101, 106, 104, 105, 102],
    '导出与列表同筛选（pending 最早在前）：' . json_encode(reimbursementIds($exportPending['records']))
);
reimbursementCheck($exportPending['total'] === 5, '导出 total 应为 5。');
reimbursementCheckSummary($exportPending['filtered'], 5, ['CNY' => 3650, 'USD' => 10000], '导出 pending 筛选合计');
reimbursementCheck($exportPending['filters']['status'] === 'pending', '导出 filters.status 应为 pending。');
$exportNov = $service->exportData(3, ['month' => '2026-11']);
reimbursementCheck(reimbursementIds($exportNov['records']) === [103] && $exportNov['total'] === 1, '导出月份筛选应只含 103。');
reimbursementCheckSummary($exportNov['filtered'], 1, ['CNY' => 730], '导出月份筛选合计');
$exportAll = $service->exportData(3, ['offset' => '2']);
reimbursementCheck(count($exportAll['records']) === 6 && $exportAll['total'] === 6, '导出忽略 offset，必须返回全部匹配记录。');
reimbursementCheck(
    reimbursementIds($exportAll['records']) === [102, 105, 104, 106, 101, 103],
    '导出默认顺序应与列表一致（最新在前）。'
);
$exportKeyword = $service->exportData(3, ['q' => 'lumber']);
reimbursementCheck(reimbursementIds($exportKeyword['records']) === [104], '导出关键字筛选应与列表一致。');
$exportProject = $service->exportData(3, ['project_id' => '1']);
reimbursementCheck(reimbursementIds($exportProject['records']) === [102, 101], '导出项目筛选应与列表一致。');
$exportEmpty = $service->exportData(5, []);
reimbursementCheck($exportEmpty['records'] === [] && $exportEmpty['total'] === 0, '无记录用户导出应为空。');
reimbursementCheckSummary($exportEmpty['filtered'], 0, [], '空导出筛选合计');
reimbursementActAs(2);
$exportUser2 = $service->exportData(2, ['project_id' => '1']);
reimbursementCheck(reimbursementIds($exportUser2['records']) === [$otherUserId], '导出只含本人；无 view_projects 时项目筛选忽略。');
echo "PASS  导出数据：同筛选不分页、仅本人、仅依赖状态/月份/关键字/项目筛选\n";

// ------------------------------------------------- 11. migration + manifest
$registry = new PluginRegistry($db, dirname(__DIR__) . '/modules');
$migrations = $registry->migrations();
$migrationKey = 'finance.reimbursement/202612290001_reimbursement.sql';
reimbursementCheck(isset($migrations[$migrationKey]), 'PluginRegistry::migrations() 必须包含 ' . $migrationKey);
reimbursementCheck(is_file((string) $migrations[$migrationKey]), '迁移 key 必须解析到真实 SQL 文件。');
$permissions = [];
foreach ($registry->permissions() as $permission) {
    $permissions[(string) $permission['name']] = $permission;
}
reimbursementCheck(isset($permissions['view_own_reimbursements']), 'permissions() 必须包含 view_own_reimbursements。');
reimbursementCheck(isset($permissions['manage_own_reimbursements']), 'permissions() 必须包含 manage_own_reimbursements。');
reimbursementCheck($permissions['view_own_reimbursements']['display_name'] === '查看我的报销', 'view_own_reimbursements 展示名应为「查看我的报销」。');
reimbursementCheck($permissions['manage_own_reimbursements']['display_name'] === '登记我的报销', 'manage_own_reimbursements 展示名应为「登记我的报销」。');
reimbursementCheck(
    FinanceReimbursementPlugin::MIGRATION === $migrationKey,
    'FinanceReimbursementPlugin::MIGRATION 必须等于迁移 key。'
);

$manifestPath = dirname(__DIR__) . '/modules/finance-reimbursement/plugin.json';
reimbursementCheck(is_file($manifestPath), '缺少 finance-reimbursement/plugin.json。');
$manifest = json_decode((string) file_get_contents($manifestPath), true);
reimbursementCheck(is_array($manifest), 'plugin.json 必须是合法 JSON。');
reimbursementCheck(($manifest['id'] ?? '') === 'finance.reimbursement', '插件 id 必须为 finance.reimbursement。');
$expectedRoutes = [
    'GET reimbursements' => 'index',
    'GET reimbursement-detail' => 'detail',
    'GET reimbursement-receipt' => 'receipt',
    'POST reimbursement.save' => 'save',
    'POST reimbursement.delete' => 'delete',
    'POST reimbursement.reimburse' => 'reimburse',
    'POST reimbursement.reopen' => 'reopen',
    'POST reimbursement.receipt.upload' => 'receipt.upload',
    'POST reimbursement.receipt.delete' => 'receipt.delete',
    'POST reimbursement.export' => 'export',
];
$routes = $manifest['routes'] ?? [];
reimbursementCheck(is_array($routes), 'plugin.json routes 必须是对象。');
ksort($expectedRoutes);
ksort($routes);
reimbursementCheck($routes === $expectedRoutes, 'plugin.json 路由必须与契约的 10 条路由完全一致：' . json_encode($routes));
reimbursementCheck(
    in_array(ProjectDirectoryCatalog::class, (array) ($manifest['uses'] ?? []), true),
    'plugin.json uses 必须声明 ProjectDirectoryCatalog。'
);
reimbursementCheck(
    in_array('project.foundation', (array) ($manifest['requires'] ?? []), true),
    'finance.reimbursement 必须依赖 project.foundation。'
);
reimbursementCheck(
    in_array('reimbursement.css', (array) ($manifest['assets'] ?? []), true),
    'plugin.json assets 必须声明 reimbursement.css。'
);
reimbursementCheck(
    in_array('database/migrations', (array) ($manifest['migrations'] ?? []), true),
    'plugin.json migrations 必须声明 database/migrations。'
);
$manifestPermissions = [];
foreach ((array) ($manifest['permissions'] ?? []) as $permission) {
    $manifestPermissions[(string) $permission['name']] = $permission['display_name'] ?? '';
}
reimbursementCheck(
    $manifestPermissions === ['view_own_reimbursements' => '查看我的报销', 'manage_own_reimbursements' => '登记我的报销'],
    'plugin.json 必须声明两个报销权限及展示名：' . json_encode($manifestPermissions, JSON_UNESCAPED_UNICODE)
);
echo "PASS  迁移发现与权限注册，plugin.json 路由/uses/requires/assets/permissions 契约一致\n";

// ---- SQL static assertions ----
$sqlPath = dirname(__DIR__) . '/modules/finance-reimbursement/database/migrations/202612290001_reimbursement.sql';
reimbursementCheck(is_file($sqlPath), '缺少迁移文件 202612290001_reimbursement.sql。');
$rawSql = (string) file_get_contents($sqlPath);
$sql = strtolower(str_replace('`', '', (string) preg_replace('/\s+/', ' ', $rawSql)));
$sqlCheck = static function (string $pattern, string $message) use ($sql): void {
    if (preg_match($pattern, $sql) !== 1) {
        throw new RuntimeException($message);
    }
};
$sqlCheck('/create table if not exists reimbursement_records\s*\(/', '迁移必须用 CREATE TABLE IF NOT EXISTS 创建 reimbursement_records。');
$sqlCheck('/create table if not exists reimbursement_receipts\s*\(/', '迁移必须用 CREATE TABLE IF NOT EXISTS 创建 reimbursement_receipts。');
reimbursementCheck(preg_match('/\bdrop\s+table\b/i', $sql) !== 1, '迁移不得包含 DROP TABLE（必须可重复安全）。');
reimbursementCheck(preg_match('/\btruncate\b/i', $sql) !== 1, '迁移不得包含 TRUNCATE。');
reimbursementCheck(preg_match('/\bdelete\s+from\b/i', $sql) !== 1, '迁移不得包含 DELETE FROM（不得删数据）。');

foreach ([
    'record_id', 'user_id', 'project_id', 'expense_date', 'category', 'amount', 'currency_code',
    'purpose', 'merchant', 'note', 'status', 'reimbursed_date', 'reimbursement_ref',
    'request_token', 'created_at', 'updated_at',
] as $column) {
    $sqlCheck('/\b' . $column . '\b/', 'reimbursement_records 缺少关键列 ' . $column . '。');
}
foreach ([
    'receipt_id', 'record_id', 'object_key', 'original_name', 'content_type', 'file_size',
    'uploaded_by', 'created_at',
] as $column) {
    $sqlCheck('/\b' . $column . '\b/', 'reimbursement_receipts 缺少关键列 ' . $column . '。');
}
$sqlCheck('/amount\s+decimal\s*\(\s*14\s*,\s*2\s*\)/', 'amount 必须为 decimal(14,2)。');
$sqlCheck('/currency_code\s+char\s*\(\s*3\s*\)/', 'currency_code 必须为 char(3)。');
$sqlCheck('/unique\s+key\s+uq_reimbursement_request\s*\(\s*user_id\s*,\s*request_token\s*\)/', '必须声明 UNIQUE KEY uq_reimbursement_request (user_id, request_token)。');
$sqlCheck('/foreign key\s*\(\s*user_id\s*\)\s*references users\s*\(\s*user_id\s*\)/', 'reimbursement_records.user_id 必须外键引用 Users(user_id)。');
$sqlCheck('/references users\s*\(\s*user_id\s*\)\s*on delete restrict/', 'user_id 外键必须为 ON DELETE RESTRICT。');
$sqlCheck('/foreign key\s*\(\s*project_id\s*\)\s*references projects\s*\(\s*project_id\s*\)\s*on delete restrict/', 'project_id 必须外键引用 Projects(project_id) 且 ON DELETE RESTRICT。');
$sqlCheck('/check\s*\(\s*amount\s*>\s*0\s*\)/', '必须声明 CHECK (amount > 0)。');
$sqlCheck("/status\s*=\s*'reimbursed'\s+and\s+reimbursed_date\s+is\s+not\s+null/", 'CHECK 必须约束已报销时 reimbursed_date 非空。');
$sqlCheck("/status\s*=\s*'pending'\s+and\s+reimbursed_date\s+is\s+null\s+and\s+reimbursement_ref\s+is\s+null/", 'CHECK 必须约束待报销时报销日期/单号为空。');
$sqlCheck('/check\s*\([^)]*reimbursed_date\s+is\s+null\s+or\s+reimbursed_date\s*>=\s*expense_date/', '必须声明 CHECK (reimbursed_date IS NULL OR reimbursed_date >= expense_date)。');
$sqlCheck('/foreign key\s*\(\s*record_id\s*\)\s*references reimbursement_records\s*\(\s*record_id\s*\)\s*on delete cascade/', 'reimbursement_receipts.record_id 必须外键引用 reimbursement_records(record_id) 且 ON DELETE CASCADE。');
$sqlCheck('/foreign key\s*\(\s*uploaded_by\s*\)\s*references users\s*\(\s*user_id\s*\)/', 'reimbursement_receipts.uploaded_by 必须外键引用 Users(user_id)。');
reimbursementCheck(
    preg_match('/unique\s+key\s+[a-z0-9_]+\s*\(\s*object_key\s*\)/', $sql) === 1
        || preg_match('/object_key\s+varchar\s*\(\s*255\s*\)\s+not\s+null\s+unique/', $sql) === 1,
    'reimbursement_receipts.object_key 必须声明唯一。'
);
$sqlCheck('/key\s+idx_reimbursement_user_date\s*\(\s*user_id\s*,\s*expense_date\s*\)/', '必须声明 idx_reimbursement_user_date (user_id, expense_date)。');
$sqlCheck('/key\s+idx_reimbursement_user_status\s*\(\s*user_id\s*,\s*status\s*\)/', '必须声明 idx_reimbursement_user_status (user_id, status)。');
$sqlCheck('/key\s+idx_reimbursement_project\s*\(\s*project_id\s*\)/', '必须声明 idx_reimbursement_project (project_id)。');
$sqlCheck('/create table if not exists reimbursement_receipts\s*\(/', '收据表也应可重复安全创建。');
echo "PASS  迁移 SQL 静态断言：两张表/关键列/UNIQUE/FK/CHECK/金额精度/索引/可重复安全\n";

// Clean up temp fixtures.
foreach ($tempFiles as $tempFile) {
    @unlink($tempFile);
}

echo 'reimbursement_test: OK (' . (int) ($GLOBALS['reimbursementAssertions'] ?? 0) . " assertions)\n";
