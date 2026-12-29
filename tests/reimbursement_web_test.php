<?php
declare(strict_types=1);

/**
 * finance.reimbursement Web 层测试：真实 Application 路由/布局/权限/CSRF/表单/
 * 详情/上传/导出/无项目入口/项目目录契约；SQLite 内存库手工镜像。
 *
 * 说明：成功写入后的 303 跳转由 Application::redirect() 执行 exit，无法在单进程内
 * 断言；与既有 closeout/bom 冒烟测试一致，成功 POST 走 PluginRegistry::dispatch()
 * 断言同样的 redirect 响应、数据库副作用、审计与 flash，错误路径（403/404/409/419/
 * 422/503）与导出/收据图片则走真实 Application。应用级 303 跳转由既有套件覆盖。
 */

use ProjectO\Application;
use ProjectO\HttpException;
use ProjectO\Plugin\PluginRegistry;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Storage\ObjectStorageInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

function reimbWebCheck(bool $condition, string $message): void
{
    $GLOBALS['reimbWebAssertions'] = ($GLOBALS['reimbWebAssertions'] ?? 0) + 1;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function reimbWebExpectHttp(callable $operation, int $status, string $message): void
{
    try {
        $operation();
    } catch (HttpException $exception) {
        if ($exception->statusCode === $status) {
            $GLOBALS['reimbWebAssertions'] = ($GLOBALS['reimbWebAssertions'] ?? 0) + 1;
            return;
        }
        throw new RuntimeException(
            $message . '（期望 HTTP ' . $status . '，实际 ' . $exception->statusCode . '：' . $exception->getMessage() . '）'
        );
    }
    throw new RuntimeException($message . '（期望 HTTP ' . $status . '，实际未抛出 HttpException）');
}

function reimbWebToken(string $seed): string
{
    return substr(hash('sha256', 'reimb-web-' . $seed), 0, 32);
}

function reimbWebActAs(int $userId, ?int $activeProjectId = null): void
{
    $accounts = [
        1 => ['admin', '管理员'],
        2 => ['member', '成员'],
        3 => ['reader', '只读'],
        4 => ['nobody', '无权'],
        5 => ['emptyview', '空视图'],
    ];
    [$username, $displayName] = $accounts[$userId] ?? ['user' . $userId, '用户' . $userId];
    $_SESSION = [
        'user_id' => $userId,
        'username' => $username,
        'display_name' => $displayName,
        'csrf_token' => 'web-token',
    ];
    if ($activeProjectId !== null) {
        $_SESSION['active_project_id'] = $activeProjectId;
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

function reimbWebGet(PDO $db, string $page, array $params = []): string
{
    $_GET = ['page' => $page] + $params;
    $_POST = [];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    http_response_code(200);
    ob_start();
    try {
        (new Application($db))->run();
    } finally {
        $html = (string) ob_get_clean();
    }

    return $html;
}

/** @param array<string, mixed> $post @param array<string, mixed> $files */
function reimbWebPost(PDO $db, array $post, array $files = []): string
{
    $_GET = [];
    $_POST = $post;
    $_FILES = $files;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    http_response_code(200);
    ob_start();
    try {
        (new Application($db))->run();
    } finally {
        $html = (string) ob_get_clean();
    }
    $_POST = [];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';

    return $html;
}

function reimbWebRegistry(PDO $db, ?ObjectStorageInterface $storage = null): PluginRegistry
{
    return new PluginRegistry($db, dirname(__DIR__) . '/modules', $storage);
}

function reimbWebRedirectRecordId(PluginResponse $response, string $message): int
{
    if (
        $response->type !== 'redirect'
        || !is_string($response->location)
        || preg_match('/^\?page=reimbursement-detail&record_id=(\d+)$/', $response->location, $matches) !== 1
    ) {
        throw new RuntimeException($message . '（实际响应：' . $response->type . ' / ' . (string) $response->location . '）');
    }

    return (int) $matches[1];
}

function reimbWebAuditCount(PDO $db, string $action, ?int $userId = null): int
{
    $sql = 'SELECT COUNT(*) FROM audit_logs WHERE action = ' . $db->quote($action);
    if ($userId !== null) {
        $sql .= ' AND user_id = ' . $userId;
    }

    return (int) $db->query($sql)->fetchColumn();
}

/** @return array<string, mixed> */
function reimbWebLastAudit(PDO $db, string $action): array
{
    $row = $db->query(
        'SELECT * FROM audit_logs WHERE action = ' . $db->quote($action) . ' ORDER BY id DESC LIMIT 1'
    )->fetch();

    return $row === false ? [] : $row;
}

/** @param array<string, mixed> $row */
function reimbWebSeed(PDO $db, int $recordId, array $row): void
{
    $row = array_merge([
        'user_id' => 1,
        'project_id' => null,
        'expense_date' => '2026-12-01',
        'category' => 'other',
        'amount' => '1.00',
        'currency_code' => 'CNY',
        'purpose' => '种子记录',
        'merchant' => null,
        'note' => null,
        'status' => 'pending',
        'reimbursed_date' => null,
        'reimbursement_ref' => null,
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ], $row);
    $row['record_id'] = $recordId;
    $row['request_token'] = reimbWebToken('seed-' . $recordId);
    $columns = array_keys($row);
    $statement = $db->prepare(
        'INSERT INTO reimbursement_records (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')'
    );
    $statement->execute($row);
}

/** Build the PHP multi-file upload shape for `image[]`. @param list<string> $names @param list<string> $paths */
function reimbWebUploadFiles(array $names, array $paths): array
{
    return [
        'image' => [
            'name' => $names,
            'full_path' => $names,
            'tmp_name' => $paths,
            'error' => array_fill(0, count($names), UPLOAD_ERR_OK),
            'size' => array_map(static fn (string $path): int => (int) filesize($path), $paths),
            'type' => array_fill(0, count($names), 'image/png'),
        ],
    ];
}

/** @return array<string, string> part name => XML/content */
function reimbWebXlsxParts(string $body): array
{
    $path = tempnam(sys_get_temp_dir(), 'reimb-web-xlsx-');
    if ($path === false) {
        throw new RuntimeException('Unable to create a temp file for the xlsx export.');
    }
    file_put_contents($path, $body);
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        @unlink($path);
        throw new RuntimeException('Export body is not a readable xlsx zip package.');
    }
    $parts = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = $zip->getNameIndex($index);
        if (!is_string($name)) {
            continue;
        }
        $content = $zip->getFromIndex($index);
        if (is_string($content)) {
            $parts[$name] = $content;
        }
    }
    $zip->close();
    @unlink($path);

    return $parts;
}

/** @return array{found:bool,numeric:bool,text:string} */
function reimbWebCell(string $sheetXml, string $reference): array
{
    if (preg_match('~<c r="' . preg_quote($reference, '~') . '"[^>]*>(.*?)</c>~s', $sheetXml, $matches) !== 1) {
        return ['found' => false, 'numeric' => false, 'text' => ''];
    }
    $inner = $matches[1];
    if (preg_match('~<v>(.*?)</v>~s', $inner, $value) === 1) {
        return [
            'found' => true,
            'numeric' => !str_contains($inner, 'inlineStr') && !str_contains($inner, '<f>'),
            'text' => html_entity_decode($value[1], ENT_QUOTES | ENT_XML1, 'UTF-8'),
        ];
    }
    if (preg_match('~<t[^>]*>(.*?)</t>~s', $inner, $text) === 1) {
        return [
            'found' => true,
            'numeric' => false,
            'text' => html_entity_decode($text[1], ENT_QUOTES | ENT_XML1, 'UTF-8'),
        ];
    }

    return ['found' => true, 'numeric' => false, 'text' => ''];
}

/** @param array<string, string> $parts */
function reimbWebAssertCell(array $parts, string $sheet, string $reference, string $expected, ?bool $numeric, string $label): void
{
    $xml = $parts[$sheet] ?? '';
    $cell = reimbWebCell($xml, $reference);
    reimbWebCheck($cell['found'], $label . '：缺少单元格 ' . $reference . '。');
    reimbWebCheck(
        $cell['text'] === $expected,
        $label . '：单元格 ' . $reference . ' 应为「' . $expected . '」，实际「' . $cell['text'] . '」。'
    );
    if ($numeric !== null) {
        reimbWebCheck(
            $cell['numeric'] === $numeric,
            $label . '：单元格 ' . $reference . ' 数值类型应为 ' . ($numeric ? '数值' : '文本') . '，实际「' . $cell['text'] . '」。'
        );
    }
}

/** In-memory object storage used by both PluginRegistry dispatch and the Application (via APP_OBJECT_STORAGE_ADAPTER). */
final class ReimbursementWebTestStorage implements ObjectStorageInterface
{
    /** @var array<string, string> */
    public static array $objects = [];
    /** @var list<string> */
    public static array $deleted = [];
    public static int $reads = 0;
    public static bool $failRead = false;

    public function __construct(?PDO $db = null)
    {
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function upload(string $objectKey, string $filePath, string $contentType): void
    {
        $bytes = file_get_contents($filePath);
        self::$objects[$objectKey] = is_string($bytes) ? $bytes : '';
    }

    public function signedReadUrl(string $objectKey, string $contentType): string
    {
        return 'https://example.invalid/' . $objectKey;
    }

    public function read(string $objectKey): string
    {
        self::$reads++;
        if (self::$failRead) {
            throw new RuntimeException('Simulated receipt read failure.');
        }

        return self::$objects[$objectKey] ?? '';
    }

    public function delete(string $objectKey): void
    {
        self::$deleted[] = $objectKey;
        unset(self::$objects[$objectKey]);
    }
}

$envKeys = [
    'APP_OBJECT_STORAGE_ADAPTER',
    'APP_R2_ACCOUNT_ID',
    'APP_R2_BUCKET',
    'APP_R2_ACCESS_KEY_ID',
    'APP_R2_SECRET_ACCESS_KEY',
];
$savedEnv = [];
foreach ($envKeys as $envKey) {
    $savedEnv[$envKey] = getenv($envKey);
    putenv($envKey);
}
// Application resolves the object storage adapter from the environment; point it
// at the in-memory double so pages render the configured (upload) branch. The
// unconfigured-storage section clears this again to exercise the 503 branch.
putenv('APP_OBJECT_STORAGE_ADAPTER=ReimbursementWebTestStorage');

ob_start();

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');

// ---- schema mirror ----
$db->exec('CREATE TABLE Projects (project_id INTEGER PRIMARY KEY, project_name TEXT, start_date TEXT, end_date TEXT, status TEXT)');
$db->exec('CREATE TABLE project_foundation_archive_records (
    archive_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER,
    project_id INTEGER, archived_by INTEGER, archived_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (entity_type, entity_id)
)');
$db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, password_hash TEXT, country_code TEXT, is_active INTEGER, timezone TEXT, theme TEXT)');
$db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY, role_name TEXT)');
$db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, permission_name TEXT UNIQUE, display_name TEXT, description TEXT, module TEXT)');
$db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
$db->exec('CREATE TABLE Plugin_States (plugin_id TEXT PRIMARY KEY, is_enabled INTEGER)');
$db->exec('CREATE TABLE ProjectO_Migrations (migration TEXT PRIMARY KEY, applied_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE System_Settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, updated_by INTEGER, updated_at TEXT)');
$db->exec('CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, project_id INTEGER, entity_type TEXT,
    entity_id INTEGER, action TEXT, details TEXT, ip_address TEXT, user_agent TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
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
// Guard table: reimbursements must never write actual costs (D2).
$db->exec('CREATE TABLE actual_cost_records (
    record_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, amount NUMERIC NOT NULL,
    description TEXT, created_by INTEGER
)');

$db->exec("INSERT INTO Projects (project_id, project_name, start_date, end_date, status) VALUES
    (1, 'Alpha', '2026-01-01', '2026-12-31', 'ongoing'),
    (2, 'Beta', '2025-01-01', '2025-12-31', 'completed')");
$db->exec("INSERT INTO project_foundation_archive_records (entity_type, entity_id, project_id, archived_by)
    VALUES ('project', 2, 2, 1)");
$db->exec("INSERT INTO Users (user_id, username, display_name, password_hash, country_code, is_active, timezone) VALUES
    (1, 'admin', '管理员', 'hash', 'CN', 1, 'Asia/Shanghai'),
    (2, 'member', '成员', 'hash', 'CN', 1, 'Asia/Shanghai'),
    (3, 'reader', '只读', 'hash', 'CN', 1, 'Asia/Shanghai'),
    (4, 'nobody', '无权', 'hash', 'CN', 1, 'Asia/Shanghai'),
    (5, 'emptyview', '空视图', 'hash', 'CN', 1, 'Asia/Shanghai')");
$db->exec("INSERT INTO Roles (role_id, role_name) VALUES
    (1, 'administrator'), (2, 'member'), (3, 'reader'), (4, 'nobody'), (5, 'emptyview')");
$db->exec("INSERT INTO Permissions (permission_id, permission_name, display_name, description, module) VALUES
    (1, 'view_projects', '查看项目', '', 'project.foundation'),
    (2, 'view_own_reimbursements', '查看我的报销', '', 'finance.reimbursement'),
    (3, 'manage_own_reimbursements', '登记我的报销', '', 'finance.reimbursement')");
// member (role 2) starts with view_projects so it can tag its own record; the grant is
// revoked later to prove the no-view_projects view/service branch.
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES
    (1, 1), (1, 2), (1, 3),
    (2, 1), (2, 2), (2, 3),
    (3, 2),
    (5, 2)');
$db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES
    (1, 1), (2, 2), (3, 3), (4, 4), (5, 5)');
$db->exec("INSERT INTO System_Settings (setting_key, setting_value) VALUES
    ('theme', 'light'), ('language', 'zh-CN'), ('default_country_code', 'CN'),
    ('default_currency_code', 'CNY'), ('timezone', 'Asia/Shanghai')");
$db->exec("INSERT INTO ProjectO_Migrations (migration) VALUES ('finance.reimbursement/202612290001_reimbursement.sql')");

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
        throw new RuntimeException('Unable to create a temp file.');
    }
    file_put_contents($path, $content);
    $tempFiles[] = $path;

    return $path;
};
$pngPath1 = $makeTemp($pngBytes, 'reimb-web-png-');
$pngPath2 = $makeTemp($pngBytes, 'reimb-web-png-');
$storage = new ReimbursementWebTestStorage();
$uploadInput = static function (int $recordId, array $names, array $paths): array {
    return ['record_id' => (string) $recordId, '_files' => reimbWebUploadFiles($names, $paths)];
};

try {
    // ================================================================ A. no-project entry + layout
    reimbWebActAs(1);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '无当前项目时 GET reimbursements 应返回 200，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '<h1>我的报销</h1>'), '列表页应有唯一 h1「我的报销」。');
    reimbWebCheck(str_contains($html, '个人事务 · 费用报销'), '列表页应有 eyebrow「个人事务 · 费用报销」。');
    reimbWebCheck(str_contains($html, '<p class="sidebar-label">个人事务</p>'), '无当前项目时侧栏仍应显示「个人事务」分组。');
    reimbWebCheck(str_contains($html, 'href="?page=reimbursements" aria-current="page"'), '列表页侧栏应高亮「我的报销」。');
    reimbWebCheck(str_contains($html, '我的报销'), '侧栏/页面应显示「我的报销」。');
    reimbWebCheck(!str_contains($html, '<p class="sidebar-label">项目管理</p>'), '无当前项目时侧栏不应显示项目业务分组。');
    reimbWebCheck(str_contains($html, '尚无报销记录'), '空列表应显示「尚无报销记录」空态。');
    reimbWebCheck(
        str_contains($html, 'module=finance.reimbursement&amp;file=reimbursement.css'),
        '列表页应只加载 reimbursement.css 模块样式。'
    );
    reimbWebCheck(
        !str_contains($html, 'closeout.css') && !str_contains($html, 'document-management.css') && !str_contains($html, 'cost-comparison.css'),
        '报销页不得加载其他插件 CSS。'
    );
    reimbWebCheck(!str_contains($html, 'onchange=') && !str_contains($html, 'onclick='), '报销页不得使用内联事件处理器。');
    reimbWebCheck(!str_contains($html, 'reimbursement.js'), '报销页不得加载新增 JS 文件。');
    foreach ([
        'name="csrf_token"',
        'name="action" value="reimbursement.save"',
        'name="request_token"',
        'name="action" value="reimbursement.export"',
        'name="month"',
        'name="category"',
        'name="q"',
        'id="reimbursement-create"',
    ] as $needle) {
        reimbWebCheck(str_contains($html, $needle), '列表页缺少「' . $needle . '」。');
    }
    // With a current project the same personal page still renders, next to project groups.
    reimbWebActAs(1, 1);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '有当前项目时 GET reimbursements 也应返回 200。');
    reimbWebCheck(str_contains($html, '<p class="sidebar-label">个人事务</p>'), '有当前项目时仍应显示「个人事务」分组。');
    reimbWebCheck(str_contains($html, '<p class="sidebar-label">项目管理</p>'), '有当前项目时项目业务分组应同时显示。');
    reimbWebCheck(str_contains($html, 'href="?page=reimbursements" aria-current="page"'), '有当前项目时「我的报销」仍应高亮。');
    echo "PASS  无项目/有项目入口：200、个人事务全局分组、仅加载 reimbursement.css、无内联脚本\n";

    // ================================================================ B. create via dispatch + idempotency
    reimbWebActAs(1);
    $createInput = [
        'request_token' => reimbWebToken('create-r1'),
        'expense_date' => '2026-12-05',
        'category' => 'transport',
        'amount' => '12.50',
        'currency_code' => 'CNY',
        'project_id' => '1',
        'purpose' => 'Taxi',
        'merchant' => 'CityCab',
        'note' => '',
        // Forged fields must not bypass ownership or state.
        'user_id' => '2',
        'status' => 'reimbursed',
        'reimbursed_date' => '2026-12-06',
        'reimbursement_ref' => 'HACK',
    ];
    $registry = reimbWebRegistry($db, $storage);
    $created = $registry->dispatch('POST', 'reimbursement.save', $createInput);
    reimbWebCheck($created->type === 'redirect', '创建成功应返回 redirect 响应。');
    reimbWebCheck($created->location === '?page=reimbursement-detail&record_id=1', '创建成功应重定向到详情页，实际：' . (string) $created->location);
    $r1Id = 1;
    $r1 = $db->query('SELECT * FROM reimbursement_records WHERE record_id = 1')->fetch();
    reimbWebCheck(is_array($r1), '创建后数据库应写入记录 1。');
    reimbWebCheck((int) $r1['user_id'] === 1, '创建不得接受伪造 user_id。');
    reimbWebCheck($r1['status'] === 'pending' && $r1['reimbursed_date'] === null && $r1['reimbursement_ref'] === null, '创建不得接受伪造状态/报销日期。');
    reimbWebCheck((int) $r1['project_id'] === 1 && reimbWebCents((string) $r1['amount']) === 1250, '创建应保存项目与金额。');
    reimbWebCheck($r1['request_token'] === reimbWebToken('create-r1'), '创建应持久化 request_token。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.create') === 1, '创建应写审计 reimbursement.create 一次。');
    $createAudit = reimbWebLastAudit($db, 'reimbursement.create');
    reimbWebCheck((int) ($createAudit['user_id'] ?? 0) === 1 && str_contains((string) ($createAudit['details'] ?? ''), 'record 1 created'), '创建审计应记录用户与记录 ID。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '报销记录已保存为待报销。', '创建成功 flash 应为「报销记录已保存为待报销。」。');
    // Follow the redirect target: detail page carries the flash and no project context is required.
    reimbWebCheck(!isset($_SESSION['active_project_id']), '跟随详情页前应无当前项目上下文。');
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '1']);
    reimbWebCheck(http_response_code() === 200, '无当前项目时详情页应返回 200，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '报销记录已保存为待报销。'), '跟随重定向后的详情页应显示创建成功 flash。');
    reimbWebCheck(str_contains($html, '<h1>报销详情</h1>'), '详情页 h1 应为「报销详情」。');
    reimbWebCheck(str_contains($html, 'href="?page=reimbursements" aria-current="page"'), '详情页应高亮侧栏「我的报销」（别名）。');

    // Idempotent replay: same token + same normalized input => same record, no duplicate, no duplicate audit.
    $replay = $registry->dispatch('POST', 'reimbursement.save', $createInput);
    reimbWebCheck($replay->type === 'redirect' && $replay->location === '?page=reimbursement-detail&record_id=1', '幂等重放应回到已保存记录。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn() === 1, '幂等重放不得重复插入。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.create') === 1, '幂等重放不得重复写创建审计。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '该报销记录已保存，无需重复提交。', '幂等重放 flash 应为「该报销记录已保存，无需重复提交。」。');
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('POST', 'reimbursement.save', array_merge($createInput, ['amount' => '13.00'])),
        409,
        '同一 request_token 不同输入应返回 409。'
    );
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn() === 1, '409 冲突不得插入或覆盖记录。');
    echo "PASS  创建：redirect 到详情、写入/审计/flash、伪造字段忽略、幂等重放与 409 冲突\n";

    // ================================================================ C. seed admin dataset (R2..R5) + reader record
    reimbWebSeed($db, 2, ['project_id' => 1, 'expense_date' => '2026-12-20', 'category' => 'meal', 'amount' => '20.00', 'purpose' => '客户午餐', 'merchant' => '楼下面馆']);
    reimbWebSeed($db, 3, ['project_id' => 2, 'expense_date' => '2026-11-28', 'category' => 'office', 'amount' => '7.30', 'purpose' => '打印纸', 'status' => 'reimbursed', 'reimbursed_date' => '2026-12-01', 'reimbursement_ref' => 'R-001']);
    reimbWebSeed($db, 4, ['expense_date' => '2026-12-10', 'category' => 'materials', 'amount' => '100.00', 'currency_code' => 'USD', 'purpose' => 'Lumber 100%', 'merchant' => 'BuildMart', 'note' => 'urgent']);
    reimbWebSeed($db, 5, ['expense_date' => '2026-12-21', 'category' => 'tools', 'amount' => '3.00', 'purpose' => '收据记录']);
    $r7Id = (int) $db->query('SELECT COALESCE(MAX(record_id), 0) + 1 FROM reimbursement_records')->fetchColumn();
    reimbWebSeed($db, $r7Id, ['user_id' => 3, 'expense_date' => '2026-12-09', 'category' => 'other', 'amount' => '1.00', 'purpose' => '只读记录']);
    echo "PASS  数据集就绪（管理员 5 条、只读用户 1 条）\n";

    // ================================================================ D. member (view_projects then revoked) project contract
    reimbWebActAs(2);
    $registry = reimbWebRegistry($db, $storage);
    $memberCreate = $registry->dispatch('POST', 'reimbursement.save', [
        'request_token' => reimbWebToken('member-project'),
        'expense_date' => '2026-12-18',
        'category' => 'meal',
        'amount' => '8.00',
        'currency_code' => 'CNY',
        'project_id' => '1',
        'purpose' => '成员垫付',
        'merchant' => '',
        'note' => '',
    ]);
    $m1Id = reimbWebRedirectRecordId($memberCreate, '成员创建关联项目记录应重定向详情。');
    $m1 = $db->query('SELECT * FROM reimbursement_records WHERE record_id = ' . $m1Id)->fetch();
    reimbWebCheck((int) $m1['user_id'] === 2 && (int) $m1['project_id'] === 1, '成员在有 view_projects 时可登记并关联项目。');
    // Revoke view_projects from the member role; the record keeps its project association.
    $db->exec('DELETE FROM Role_Permissions WHERE role_id = 2 AND permission_id = 1');
    reimbWebActAs(2);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '无 view_projects 成员打开自己的报销列表应返回 200。');
    reimbWebCheck(str_contains($html, '成员垫付'), '成员列表应显示自己的记录。');
    reimbWebCheck(str_contains($html, '项目 #1'), '无 view_projects 时列表项目列应显示「项目 #1」。');
    reimbWebCheck(!str_contains($html, 'Alpha') && !str_contains($html, 'Beta（已归档）'), '无 view_projects 时列表不得泄露项目名称。');
    reimbWebCheck(!str_contains($html, '<select name="project_id"'), '无 view_projects 时列表不得渲染项目下拉。');
    reimbWebCheck(str_contains($html, 'name="project_id" value=""'), '导出表单隐藏项目字段应为空（不泄露/不提交项目）。');
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => (string) $m1Id]);
    reimbWebCheck(http_response_code() === 200, '无 view_projects 成员打开自己的详情应返回 200。');
    reimbWebCheck(str_contains($html, '项目 #1'), '无 view_projects 时详情项目应显示「项目 #1」。');
    reimbWebCheck(!str_contains($html, 'Alpha') && !str_contains($html, 'Beta（已归档）'), '无 view_projects 时详情不得泄露项目名称。');
    reimbWebCheck(!str_contains($html, '<select name="project_id"'), '无 view_projects 时编辑表单不得渲染项目下拉。');
    reimbWebCheck(str_contains($html, '当前账号没有项目查看权限，此表单不显示项目选择。'), '无 view_projects 的编辑表单应显示项目锁定说明。');
    // Editing without project_id must preserve the association (lead boundary).
    $registry = reimbWebRegistry($db, $storage);
    $memberEdit = $registry->dispatch('POST', 'reimbursement.save', [
        'record_id' => (string) $m1Id,
        'expense_date' => '2026-12-18',
        'category' => 'meal',
        'amount' => '8.50',
        'currency_code' => 'CNY',
        'purpose' => '成员垫付（已改）',
        'merchant' => '',
        'note' => '',
    ]);
    reimbWebCheck($memberEdit->type === 'redirect' && $memberEdit->location === '?page=reimbursement-detail&record_id=' . $m1Id, '编辑保存应重定向详情。');
    $m1After = $db->query('SELECT * FROM reimbursement_records WHERE record_id = ' . $m1Id)->fetch();
    reimbWebCheck((int) $m1After['project_id'] === 1, '无 view_projects 编辑不提交 project_id 时必须保留原项目关联。');
    reimbWebCheck($m1After['purpose'] === '成员垫付（已改）' && reimbWebCents((string) $m1After['amount']) === 850, '编辑应写入其他字段。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.update', 2) === 1, '编辑应写 reimbursement.update 审计。');
    // Explicit project submission without view_projects must be rejected through the real Application (403, no write).
    reimbWebActAs(2);
    $countBefore = (int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn();
    $html = reimbWebPost($db, [
        'csrf_token' => 'web-token',
        'action' => 'reimbursement.save',
        'request_token' => reimbWebToken('member-project-2'),
        'expense_date' => '2026-12-18',
        'category' => 'meal',
        'amount' => '9.00',
        'currency_code' => 'CNY',
        'project_id' => '1',
        'purpose' => '无权限仍提交项目',
        'merchant' => '',
        'note' => '',
    ]);
    reimbWebCheck(http_response_code() === 403, '无 view_projects 提交项目应返回 403，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '没有访问权限') && str_contains($html, '您没有权限关联项目。'), '403 页面应说明无权限关联项目。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn() === $countBefore, '403 不得写入记录。');
    // Project filter is ignored without view_projects (no error, own records still listed).
    reimbWebActAs(2);
    $html = reimbWebGet($db, 'reimbursements', ['project_id' => '1']);
    reimbWebCheck(http_response_code() === 200, '无 view_projects 传项目筛选应忽略并返回 200。');
    reimbWebCheck(str_contains($html, '成员垫付（已改）'), '项目筛选被忽略后仍应显示本人记录。');
    reimbWebCheck(!str_contains($html, 'Alpha'), '项目筛选被忽略后页面仍不得泄露项目名。');
    echo "PASS  项目契约：无 view_projects 不泄露项目名/不渲染项目字段、编辑保留原项目、显式提交项目 403、筛选忽略\n";

    // ================================================================ E. admin list (labels, filters, counts)
    reimbWebActAs(1);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '管理员列表应返回 200。');
    foreach (['Taxi', '客户午餐', '打印纸', 'Lumber 100%', '收据记录'] as $needle) {
        reimbWebCheck(str_contains($html, $needle), '管理员列表应显示记录「' . $needle . '」。');
    }
    reimbWebCheck(!str_contains($html, '成员垫付') && !str_contains($html, '只读记录'), '管理员列表不得包含他人记录。');
    reimbWebCheck(str_contains($html, 'Beta（已归档）'), '归档项目标签应显示在列表/项目选项中。');
    reimbWebCheck(str_contains($html, 'Alpha'), '活动项目标签应显示。');
    reimbWebCheck(str_contains($html, '<select name="project_id">'), '有 view_projects 时列表应渲染项目下拉。');
    reimbWebCheck(str_contains($html, '不关联项目') && str_contains($html, '全部项目'), '项目下拉应提供「不关联项目」与「全部项目」选项。');
    reimbWebCheck(str_contains($html, 'reimb-amount">12.50') && str_contains($html, 'reimb-amount">20.00') && str_contains($html, 'reimb-amount">7.30'), '列表金额应格式化为两位小数。');
    reimbWebCheck(str_contains($html, 'reimb-tab-count">5<') && str_contains($html, 'reimb-tab-count">4<') && str_contains($html, 'reimb-tab-count">1<'), '状态页签计数应为 全部 5 / 待报销 4 / 已报销 1。');
    reimbWebCheck(str_contains($html, '共 5 条'), '列表应显示共 5 条。');
    reimbWebCheck(str_contains($html, '筛选合计') && str_contains($html, '共 5 笔'), '列表页脚应显示筛选合计与笔数。');
    reimbWebCheck(str_contains($html, 'reimb-amount">42.80') && str_contains($html, 'reimb-amount">100.00'), '筛选合计应按币种分列显示 42.80 CNY 与 100.00 USD。');
    reimbWebCheck(str_contains($html, 'Lumber 100%') && str_contains($html, 'BuildMart'), '列表应显示商户。');
    reimbWebCheck(str_contains($html, 'data-confirm') === false, '列表本身无删除表单，不应出现 data-confirm。');

    // Filtered list: category=meal only (tab counts follow the other filters; summary follows filtered set).
    $html = reimbWebGet($db, 'reimbursements', ['category' => 'meal']);
    reimbWebCheck(str_contains($html, '客户午餐') && !str_contains($html, 'Taxi') && !str_contains($html, '打印纸'), '类别 meal 只应显示客户午餐。');
    reimbWebCheck(str_contains($html, 'reimb-tab-count">1<'), '类别筛选后页签计数应按非 status 条件重算为 1。');
    reimbWebCheck(str_contains($html, '共 1 笔') && str_contains($html, 'reimb-amount">20.00'), '类别筛选的筛选合计应为 20.00。');
    // Combined status+month+category.
    $html = reimbWebGet($db, 'reimbursements', ['status' => 'pending', 'month' => '2026-12', 'category' => 'meal']);
    reimbWebCheck(str_contains($html, '客户午餐') && !str_contains($html, 'Taxi') && !str_contains($html, '打印纸'), '组合筛选只应显示客户午餐。');
    reimbWebCheck(str_contains($html, 'name="status" value="pending"'), '筛选表单应保留 status 隐藏字段。');
    // Status filter.
    $html = reimbWebGet($db, 'reimbursements', ['status' => 'reimbursed']);
    reimbWebCheck(str_contains($html, '打印纸') && !str_contains($html, 'Taxi') && !str_contains($html, '客户午餐'), '已报销筛选只应显示打印纸。');
    reimbWebCheck(str_contains($html, 'is-green') && str_contains($html, '已报销'), '已报销记录应带绿色状态徽章。');
    // Month filter.
    $html = reimbWebGet($db, 'reimbursements', ['month' => '2026-11']);
    reimbWebCheck(str_contains($html, '打印纸') && !str_contains($html, 'Taxi'), '月份筛选 2026-11 只应显示 11 月记录。');
    // Project filter (archived project 2).
    $html = reimbWebGet($db, 'reimbursements', ['project_id' => '2']);
    reimbWebCheck(str_contains($html, '打印纸') && str_contains($html, 'Beta（已归档）') && !str_contains($html, 'Taxi'), '归档项目筛选应返回其历史记录并显示归档标签。');
    // Keyword: case-insensitive literal %, _, merchant/note.
    foreach (['lumber' => 'Lumber 100%', '100%' => 'Lumber 100%', 'buildmart' => 'BuildMart', 'urgent' => 'Lumber 100%'] as $keyword => $expected) {
        $html = reimbWebGet($db, 'reimbursements', ['q' => (string) $keyword]);
        reimbWebCheck(str_contains($html, $expected), '关键字「' . $keyword . '」应命中「' . $expected . '」。');
        reimbWebCheck(!str_contains($html, 'Taxi') && !str_contains($html, '客户午餐'), '关键字「' . $keyword . '」不应命中无关记录。');
    }
    $html = reimbWebGet($db, 'reimbursements', ['q' => '%']);
    reimbWebCheck(str_contains($html, 'Lumber 100%') && !str_contains($html, 'Taxi'), '关键字 % 必须按字面匹配，不能匹配全部记录。');
    // Empty filtered state.
    $html = reimbWebGet($db, 'reimbursements', ['q' => 'zzz-no-such']);
    reimbWebCheck(str_contains($html, '当前筛选条件下没有报销记录'), '无结果筛选应显示专用空态。');
    reimbWebCheck(str_contains($html, '清除筛选，查看全部'), '无结果筛选空态应提供清除筛选链接。');
    // Invalid filter => 422 through the Application.
    $html = reimbWebGet($db, 'reimbursements', ['status' => 'bogus']);
    reimbWebCheck(http_response_code() === 422, '非法 status 筛选应返回 422，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '状态筛选无效。'), '非法 status 筛选应显示安全错误信息。');
    // Non-numeric offset falls back to page 1.
    $html = reimbWebGet($db, 'reimbursements', ['offset' => 'abc']);
    reimbWebCheck(http_response_code() === 200 && str_contains($html, '共 5 条'), '非法 offset 应按 0 处理并正常渲染。');
    echo "PASS  列表：本人范围、归档标签、页签计数、筛选（状态/月份/类别/项目/关键字字面）、筛选合计、空态、非法筛选 422\n";

    // ================================================================ F. detail pages
    reimbWebActAs(1);
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '1']);
    reimbWebCheck(http_response_code() === 200, '管理员详情应返回 200。');
    foreach ([
        '<h1>报销详情</h1>',
        'Taxi',
        'CityCab',
        '12.50',
        'CNY',
        '交通出行',
        '待报销',
        'Alpha',
        'name="action" value="reimbursement.save"',
        'name="record_id" value="1"',
        'name="action" value="reimbursement.reimburse"',
        'name="action" value="reimbursement.delete"',
        'name="action" value="reimbursement.receipt.upload"',
        'enctype="multipart/form-data"',
        'name="image[]"',
        'data-confirm=',
        '返回我的报销',
    ] as $needle) {
        reimbWebCheck(str_contains($html, $needle), '待报销详情页缺少「' . $needle . '」。');
    }
    reimbWebCheck(str_contains($html, 'name="reimbursed_date"'), '标记已报销表单应有报销日期字段。');
    reimbWebCheck(str_contains($html, 'name="reimbursement_ref"'), '标记已报销表单应有报销单号字段。');
    // Reimbursed record is locked: only reopen, no edit/delete/upload.
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '3']);
    reimbWebCheck(http_response_code() === 200, '已报销详情应返回 200。');
    reimbWebCheck(str_contains($html, '已报销记录已锁定') && str_contains($html, '恢复待报销'), '已报销详情应提示锁定并提供恢复入口。');
    reimbWebCheck(str_contains($html, 'name="action" value="reimbursement.reopen"'), '已报销详情应有恢复待报销表单。');
    reimbWebCheck(str_contains($html, 'R-001') && str_contains($html, '7.30') && str_contains($html, 'Beta（已归档）'), '已报销详情应显示报销单号、金额与归档项目标签。');
    reimbWebCheck(!str_contains($html, 'name="action" value="reimbursement.save"'), '已报销详情不得显示编辑表单。');
    reimbWebCheck(!str_contains($html, 'name="action" value="reimbursement.reimburse"'), '已报销详情不得显示再次标记表单。');
    reimbWebCheck(!str_contains($html, 'name="action" value="reimbursement.delete"'), '已报销详情不得显示删除表单。');
    reimbWebCheck(!str_contains($html, 'name="image[]"'), '已报销详情不得显示上传控件。');
    // Ownership: other users get 404 (not 403) when they have view permission but not ownership.
    reimbWebActAs(2);
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '1']);
    reimbWebCheck(http_response_code() === 404, '查看他人详情应返回 404，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '页面不存在') && str_contains($html, '报销记录不存在。'), '他人详情 404 页面应安全提示记录不存在。');
    reimbWebActAs(3);
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '1']);
    reimbWebCheck(http_response_code() === 404, '只读用户查看他人详情应返回 404。');
    reimbWebActAs(1);
    foreach (['999999', 'abc', ''] as $badRecordId) {
        $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => $badRecordId]);
        reimbWebCheck(http_response_code() === 404, '不存在/非法 record_id「' . $badRecordId . '」应返回 404，实际 ' . http_response_code() . '。');
    }
    echo "PASS  详情：字段/表单/标记/上传/删除、已报销锁定仅恢复、他人与不存在 404\n";

    // ================================================================ G. permissions, CSRF, read-only UX
    // reader (view only): list 200, no create form, export form present.
    reimbWebActAs(3);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '仅有 view_own_reimbursements 时列表应返回 200。');
    reimbWebCheck(str_contains($html, '只读记录') && !str_contains($html, 'Taxi'), '只读用户列表只应显示自己的记录。');
    reimbWebCheck(!str_contains($html, 'id="reimbursement-create"') && !str_contains($html, 'value="reimbursement.save"'), '无 manage 权限时不应渲染登记表单。');
    reimbWebCheck(str_contains($html, 'value="reimbursement.export"'), '仅有查看权限仍应有导出入口。');
    reimbWebCheck(str_contains($html, '<p class="sidebar-label">个人事务</p>'), '只读用户可见个人事务分组。');
    // reader detail: read-only notice, no write forms.
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => (string) $r7Id]);
    reimbWebCheck(http_response_code() === 200, '只读用户查看自己详情应返回 200。');
    reimbWebCheck(str_contains($html, '当前账号仅有查看权限'), '只读详情应提示只有查看权限。');
    foreach (['reimbursement.save', 'reimbursement.reimburse', 'reimbursement.delete', 'reimbursement.receipt.upload', 'name="image[]"'] as $needle) {
        reimbWebCheck(!str_contains($html, $needle), '只读详情不得出现写入控件「' . $needle . '」。');
    }
    // reader POST save => 403 and no write through the real Application.
    $countBefore = (int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn();
    $html = reimbWebPost($db, [
        'csrf_token' => 'web-token',
        'action' => 'reimbursement.save',
        'request_token' => reimbWebToken('reader-write'),
        'expense_date' => '2026-12-09',
        'category' => 'other',
        'amount' => '2.00',
        'currency_code' => 'CNY',
        'purpose' => '只读用户越权写入',
        'merchant' => '',
        'note' => '',
    ]);
    reimbWebCheck(http_response_code() === 403, '无 manage 权限 POST 创建应返回 403，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '没有访问权限') && str_contains($html, '您没有权限执行此操作。'), '403 页面应给出安全提示。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn() === $countBefore, '403 不得写入记录。');
    // reader POST export with only view permission => xlsx of own record.
    $html = reimbWebPost($db, ['csrf_token' => 'web-token', 'action' => 'reimbursement.export', 'status' => 'all', 'month' => '', 'category' => '', 'project_id' => '', 'q' => '']);
    reimbWebCheck(http_response_code() === 200 && str_starts_with($html, 'PK'), '仅有查看权限的导出 POST 应返回 xlsx。');
    $parts = reimbWebXlsxParts($html);
    reimbWebCheck(isset($parts['xl/worksheets/sheet1.xml']), '只读用户导出应为合法 xlsx。');
    $readerSheet1 = $parts['xl/worksheets/sheet1.xml'];
    reimbWebCheck(str_contains($readerSheet1, '只读记录') && !str_contains($readerSheet1, 'Taxi'), '只读用户导出只能包含本人记录。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.export', 3) === 1, '只读用户导出应写本人审计。');

    // nobody (no permissions): 403 page, no personal sidebar entry.
    reimbWebActAs(4);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 403, '无任何权限 GET 报销列表应返回 403，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '没有访问权限'), '无权限页面应说明没有访问权限。');
    reimbWebCheck(!str_contains($html, 'href="?page=reimbursements"') && !str_contains($html, '<p class="sidebar-label">个人事务</p>'), '无权限时侧栏不得显示个人事务/我的报销。');
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '1']);
    reimbWebCheck(http_response_code() === 403, '无权限 GET 详情应返回 403。');
    $html = reimbWebGet($db, 'reimbursements', ['status' => 'pending']);
    reimbWebCheck(http_response_code() === 403, '无权限带筛选 GET 列表仍应返回 403。');

    // Empty read-only viewer: empty state with read-only copy, no create form.
    reimbWebActAs(5);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '空只读用户列表应返回 200。');
    reimbWebCheck(str_contains($html, '尚无报销记录') && str_contains($html, '当前账号没有登记权限，请联系管理员授权。'), '无记录且只读时应显示只读空态。');
    reimbWebCheck(!str_contains($html, 'id="reimbursement-create"'), '只读空态不应显示登记表单。');

    // CSRF: wrong or missing token => 419, no write (Application-level check).
    reimbWebActAs(1);
    $countBefore = (int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn();
    $validPost = [
        'action' => 'reimbursement.save',
        'request_token' => reimbWebToken('csrf-write'),
        'expense_date' => '2026-12-09',
        'category' => 'other',
        'amount' => '2.00',
        'currency_code' => 'CNY',
        'purpose' => 'CSRF 测试',
        'merchant' => '',
        'note' => '',
    ];
    foreach ([['csrf_token' => 'wrong-token'] + $validPost, $validPost] as $index => $post) {
        $html = reimbWebPost($db, $post);
        reimbWebCheck(http_response_code() === 419, 'CSRF 错误/缺失应返回 419（case ' . $index . '），实际 ' . http_response_code() . '。');
        reimbWebCheck(str_contains($html, '表单已过期，请刷新页面后重试。'), '419 页面应提示表单过期。');
    }
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn() === $countBefore, 'CSRF 失败不得写入记录。');
    // CSRF error must win even when an action is otherwise valid.
    $html = reimbWebPost($db, ['csrf_token' => 'bad'] + $validPost);
    reimbWebCheck(http_response_code() === 419 && !str_contains($html, 'reimbursement-detail'), 'CSRF 校验必须先于任何业务处理。');
    echo "PASS  权限/CSRF：无权限 403 不写、只读用户无写入控件、只读导出、CSRF 419 不写\n";

    // ================================================================ H. status flow + delete (R6)
    reimbWebActAs(1);
    $registry = reimbWebRegistry($db, $storage);
    $r6Create = $registry->dispatch('POST', 'reimbursement.save', [
        'request_token' => reimbWebToken('status-r6'),
        'expense_date' => '2026-12-22',
        'category' => 'other',
        'amount' => '5.00',
        'currency_code' => 'CNY',
        'purpose' => '状态测试',
        'merchant' => '',
        'note' => '',
    ]);
    $r6Id = reimbWebRedirectRecordId($r6Create, '创建状态测试记录应重定向详情。');
    // Upload one receipt so the locked/delete paths exercise receipt handling too.
    $r6Upload = $registry->dispatch('POST', 'reimbursement.receipt.upload', $uploadInput($r6Id, ['状态收据.png'], [$pngPath1]));
    reimbWebCheck($r6Upload->type === 'redirect' && $r6Upload->location === '?page=reimbursement-detail&record_id=' . $r6Id, '上传收据成功后应重定向详情。');
    $r6Receipt = $db->query('SELECT * FROM reimbursement_receipts WHERE record_id = ' . $r6Id)->fetch();
    reimbWebCheck(is_array($r6Receipt), '上传应写入收据数据库记录。');
    $r6Key = (string) $r6Receipt['object_key'];
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.receipt.upload') === 1, '上传应写 reimbursement.receipt.upload 审计。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '已上传 1 张收据图片。', '上传 flash 应注明张数。');

    // Marking with a date earlier than the expense is rejected (422), unchanged.
    $registry = reimbWebRegistry($db, $storage);
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('POST', 'reimbursement.reimburse', [
            'record_id' => (string) $r6Id,
            'reimbursed_date' => '2026-12-21',
        ]),
        422,
        '报销日期早于发生日期应返回 422。'
    );
    reimbWebCheck($db->query('SELECT status FROM reimbursement_records WHERE record_id = ' . $r6Id)->fetchColumn() === 'pending', '422 不得改变状态。');
    $registry = reimbWebRegistry($db, $storage);
    $reimburseResp = $registry->dispatch('POST', 'reimbursement.reimburse', [
        'record_id' => (string) $r6Id,
        'reimbursed_date' => '2026-12-22',
        'reimbursement_ref' => 'R-6',
    ]);
    reimbWebCheck($reimburseResp->type === 'redirect' && $reimburseResp->location === '?page=reimbursement-detail&record_id=' . $r6Id, '标记已报销应重定向详情。');
    $r6Row = $db->query('SELECT * FROM reimbursement_records WHERE record_id = ' . $r6Id)->fetch();
    reimbWebCheck($r6Row['status'] === 'reimbursed' && $r6Row['reimbursed_date'] === '2026-12-22' && $r6Row['reimbursement_ref'] === 'R-6', '标记应写入状态/日期/单号。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.reimburse') === 1, '标记应写 reimbursement.reimburse 审计一次。');
    // Idempotent repeat: same data => no change, no extra audit.
    $registry = reimbWebRegistry($db, $storage);
    $repeat = $registry->dispatch('POST', 'reimbursement.reimburse', [
        'record_id' => (string) $r6Id,
        'reimbursed_date' => '2026-12-22',
        'reimbursement_ref' => 'R-6',
    ]);
    reimbWebCheck($repeat->type === 'redirect' && $repeat->location === '?page=reimbursement-detail&record_id=' . $r6Id, '重复标记应无害重定向。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.reimburse') === 1, '重复标记不得重复写审计。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '该记录已标记为已报销，无需重复操作。', '重复标记 flash 应说明无需重复操作。');
    // Conflicting repeat => 409, unchanged.
    $registry = reimbWebRegistry($db, $storage);
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('POST', 'reimbursement.reimburse', [
            'record_id' => (string) $r6Id,
            'reimbursed_date' => '2026-12-23',
            'reimbursement_ref' => 'R-6',
        ]),
        409,
        '已报销后以不同日期重复标记应返回 409。'
    );
    // Reimbursed record is locked for every mutation.
    $registry = reimbWebRegistry($db, $storage);
    foreach ([
        ['save', ['record_id' => (string) $r6Id, 'request_token' => reimbWebToken('lock'), 'expense_date' => '2026-12-22', 'category' => 'other', 'amount' => '5.00', 'currency_code' => 'CNY', 'purpose' => '锁定后修改', 'merchant' => '', 'note' => ''], 409, '已报销后修改'],
        ['delete', ['record_id' => (string) $r6Id], 409, '已报销后删除记录'],
        ['reimbursement.receipt.upload', $uploadInput($r6Id, ['锁定.png'], [$pngPath2]), 409, '已报销后上传收据'],
        ['reimbursement.receipt.delete', ['record_id' => (string) $r6Id, 'receipt_id' => (string) (int) $r6Receipt['receipt_id']], 409, '已报销后删除收据'],
    ] as [$route, $input, $expected, $label]) {
        if ($route === 'save') {
            $route = 'reimbursement.save';
        } elseif ($route === 'delete') {
            $route = 'reimbursement.delete';
        }
        $registry = reimbWebRegistry($db, $storage);
        reimbWebExpectHttp(
            static fn () => $registry->dispatch('POST', $route, $input),
            $expected,
            $label . ' 应返回 ' . $expected . '。'
        );
    }
    $r6Locked = $db->query('SELECT * FROM reimbursement_records WHERE record_id = ' . $r6Id)->fetch();
    reimbWebCheck($r6Locked['status'] === 'reimbursed' && $r6Locked['purpose'] === '状态测试', '已报销锁定期间记录不得改变。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = ' . $r6Id)->fetchColumn() === 1, '已报销锁定期间收据不得增删。');
    // Locked detail page.
    reimbWebActAs(1);
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => (string) $r6Id]);
    reimbWebCheck(http_response_code() === 200 && str_contains($html, '已报销记录已锁定'), '已报销 R6 详情应显示锁定提示。');
    reimbWebCheck(str_contains($html, 'name="action" value="reimbursement.reopen"'), '已报销 R6 详情应提供恢复待报销。');
    reimbWebCheck(!str_contains($html, 'name="action" value="reimbursement.save"') && !str_contains($html, 'name="action" value="reimbursement.delete"') && !str_contains($html, 'name="action" value="reimbursement.reimburse"') && !str_contains($html, 'name="image[]"'), '已报销 R6 详情不得显示修改/删除/再标记/上传。');
    // Reopen.
    $registry = reimbWebRegistry($db, $storage);
    $reopenResp = $registry->dispatch('POST', 'reimbursement.reopen', ['record_id' => (string) $r6Id]);
    reimbWebCheck($reopenResp->type === 'redirect' && $reopenResp->location === '?page=reimbursement-detail&record_id=' . $r6Id, '恢复待报销应重定向详情。');
    $r6Reopened = $db->query('SELECT * FROM reimbursement_records WHERE record_id = ' . $r6Id)->fetch();
    reimbWebCheck($r6Reopened['status'] === 'pending' && $r6Reopened['reimbursed_date'] === null && $r6Reopened['reimbursement_ref'] === null, '恢复待报销应清空报销日期与单号。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.reopen') === 1, '恢复应写 reimbursement.reopen 审计一次。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = ' . $r6Id)->fetchColumn() === 1, '恢复待报销应保留原收据。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '已恢复为待报销。', '恢复 flash 应为「已恢复为待报销。」。');
    $registry = reimbWebRegistry($db, $storage);
    $reopenAgain = $registry->dispatch('POST', 'reimbursement.reopen', ['record_id' => (string) $r6Id]);
    reimbWebCheck($reopenAgain->type === 'redirect' && reimbWebAuditCount($db, 'reimbursement.reopen') === 1, '重复恢复应无变化且不重复审计。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '该记录已是待报销状态，无需重复操作。', '重复恢复 flash 应说明无需重复操作。');
    reimbWebCheck($db->query('SELECT status FROM reimbursement_records WHERE record_id = ' . $r6Id)->fetchColumn() === 'pending', '重复恢复后仍为待报销。');
    // Delete pending record with receipt: DB rows removed and the object cleaned up.
    $registry = reimbWebRegistry($db, $storage);
    $deleteResp = $registry->dispatch('POST', 'reimbursement.delete', ['record_id' => (string) $r6Id]);
    reimbWebCheck($deleteResp->type === 'redirect' && $deleteResp->location === '?page=reimbursements', '删除成功后应重定向列表。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records WHERE record_id = ' . $r6Id)->fetchColumn() === 0, '删除后记录应消失。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = ' . $r6Id)->fetchColumn() === 0, '删除记录时收据数据库记录应一并删除。');
    reimbWebCheck(in_array($r6Key, ReimbursementWebTestStorage::$deleted, true), '删除记录时应清理收据对象。');
    $deleteAudit = reimbWebLastAudit($db, 'reimbursement.delete');
    reimbWebCheck(str_contains((string) ($deleteAudit['details'] ?? ''), '1 receipt(s)'), '删除审计应记录清理的收据数量。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '待报销记录已删除。', '删除 flash 应为「待报销记录已删除。」。');
    echo "PASS  状态与删除：422 日期顺序、标记/重复/冲突、已报销锁定、恢复清空、删除记录并清理对象\n";

    // ================================================================ I. receipts (R5) + ETag + ownership
    reimbWebActAs(1);
    ReimbursementWebTestStorage::$reads = 0;
    $registry = reimbWebRegistry($db, $storage);
    $uploadResp = $registry->dispatch('POST', 'reimbursement.receipt.upload', $uploadInput(5, ['发票1.png', '发票2.png'], [$pngPath1, $pngPath2]));
    reimbWebCheck($uploadResp->type === 'redirect' && $uploadResp->location === '?page=reimbursement-detail&record_id=5', '多图上传应重定向详情。');
    $r5Receipts = $db->query('SELECT * FROM reimbursement_receipts WHERE record_id = 5 ORDER BY receipt_id ASC')->fetchAll();
    reimbWebCheck(count($r5Receipts) === 2, 'R5 应写入 2 条收据记录。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.receipt.upload') === 2, '多图上传应写一次 reimbursement.receipt.upload 审计（R6 一次 + R5 一次）。');
    $uploadAudit = reimbWebLastAudit($db, 'reimbursement.receipt.upload');
    reimbWebCheck(str_contains((string) ($uploadAudit['details'] ?? ''), 'Uploaded 2 receipt(s)'), '上传审计应记录 2 张。');
    reimbWebCheck(($_SESSION['flash']['message'] ?? '') === '已上传 2 张收据图片。', '上传 flash 应记录 2 张。');
    foreach ($r5Receipts as $index => $receiptRow) {
        $receiptKey = (string) $receiptRow['object_key'];
        reimbWebCheck(
            preg_match('#^reimbursements/1/5/[0-9a-f]{32}\.png$#', $receiptKey) === 1,
            '收据对象键格式错误：' . $receiptKey
        );
        reimbWebCheck(isset(ReimbursementWebTestStorage::$objects[$receiptKey]), '上传后对象应存在于存储中。');
    }
    $r5Receipt1 = $r5Receipts[0];
    $r5Receipt2 = $r5Receipts[1];
    $r5Key1 = (string) $r5Receipt1['object_key'];
    // Detail page with configured storage shows receipt links and the upload form with count.
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '5']);
    reimbWebCheck(http_response_code() === 200, 'R5 详情应返回 200。');
    reimbWebCheck(str_contains($html, '已上传 2/10'), '详情应显示已上传 2/10。');
    reimbWebCheck(str_contains($html, '发票1.png') && str_contains($html, '发票2.png'), '详情应显示收据文件名。');
    reimbWebCheck(str_contains($html, '?page=reimbursement-receipt&amp;receipt_id=' . (int) $r5Receipt1['receipt_id']), '详情应链接收据图片路由。');
    reimbWebCheck(str_contains($html, 'name="action" value="reimbursement.receipt.delete"'), '待报销详情应有删除收据表单。');
    reimbWebCheck(str_contains($html, 'name="image[]"') && str_contains($html, 'enctype="multipart/form-data"'), '待报销详情应有上传表单。');

    // ETag via plugin dispatch: inline + 304 (strong/weak/list/*) + stale refetch.
    $expectedEtag = '"' . hash('sha256', $r5Key1) . '"';
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    ReimbursementWebTestStorage::$reads = 0;
    $fresh = $registry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck($fresh->type === 'inline', '本人查看收据应返回 inline 响应。');
    reimbWebCheck(($fresh->data['content_type'] ?? null) === 'image/png' && ($fresh->data['body'] ?? null) === $pngBytes, 'inline 响应应带服务端嗅探类型与原图字节。');
    reimbWebCheck(($fresh->data['etag'] ?? null) === $expectedEtag, 'ETag 应为对象键 sha256。');
    reimbWebCheck(($fresh->data['filename'] ?? '') === 'receipt-' . (int) $r5Receipt1['receipt_id'] . '.png', 'inline 文件名应为 receipt-<id>.png。');
    reimbWebCheck(ReimbursementWebTestStorage::$reads === 1, '首次查看应读取对象一次。');
    foreach ([$expectedEtag, 'W/' . $expectedEtag, '"unrelated", ' . $expectedEtag, '*'] as $ifNoneMatch) {
        $_SERVER['HTTP_IF_NONE_MATCH'] = $ifNoneMatch;
        ReimbursementWebTestStorage::$reads = 0;
        $notModified = $registry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
        reimbWebCheck($notModified->type === 'not_modified', 'If-None-Match 命中应返回 304（' . $ifNoneMatch . '）。');
        reimbWebCheck(($notModified->data['headers']['ETag'] ?? null) === $expectedEtag, '304 应带同一 ETag。');
        reimbWebCheck(ReimbursementWebTestStorage::$reads === 0, '304 不得读取对象。');
    }
    $_SERVER['HTTP_IF_NONE_MATCH'] = '"stale-etag"';
    ReimbursementWebTestStorage::$reads = 0;
    $stale = $registry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck($stale->type === 'inline' && ReimbursementWebTestStorage::$reads === 1, '过期 ETag 应重新读取对象。');
    unset($_SERVER['HTTP_IF_NONE_MATCH']);

    // Ownership / permission on the receipt route; ETag must not bypass authorization.
    reimbWebActAs(2);
    $registry = reimbWebRegistry($db, $storage);
    $_SERVER['HTTP_IF_NONE_MATCH'] = $expectedEtag;
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]),
        404,
        '他人收据（即使带匹配 ETag）必须按 404 拒绝。'
    );
    reimbWebActAs(4);
    $registry = reimbWebRegistry($db, $storage);
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]),
        403,
        '无 view 权限读取收据（即使带匹配 ETag）必须按 403 拒绝。'
    );
    reimbWebActAs(1);
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    // Read failure => 502 (storage configured, read throws).
    $registry = reimbWebRegistry($db, $storage);
    ReimbursementWebTestStorage::$failRead = true;
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]),
        502,
        '对象读取失败应返回 502。'
    );
    ReimbursementWebTestStorage::$failRead = false;

    // ETag / inline / 304 through the real Application with the env storage adapter.
    putenv('APP_OBJECT_STORAGE_ADAPTER=ReimbursementWebTestStorage');
    ReimbursementWebTestStorage::$objects[$r5Key1] = $pngBytes;
    reimbWebActAs(1);
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    ReimbursementWebTestStorage::$reads = 0;
    $body = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck(http_response_code() === 200 && $body === $pngBytes, 'Application 收据路由应 inline 返回原图字节。');
    reimbWebCheck(ReimbursementWebTestStorage::$reads === 1, 'Application 首次查看应读取对象一次。');
    $_SERVER['HTTP_IF_NONE_MATCH'] = $expectedEtag;
    ReimbursementWebTestStorage::$reads = 0;
    $body = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck(http_response_code() === 304 && $body === '', 'Application 收据路由匹配 ETag 应返回 304 且无正文。');
    reimbWebCheck(ReimbursementWebTestStorage::$reads === 0, 'Application 304 不得读取对象。');
    // Other user via Application: 404 even with matching ETag.
    reimbWebActAs(2);
    $body = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck(http_response_code() === 404 && str_contains($body, '收据不存在。'), 'Application 查看他人收据应返回 404。');
    reimbWebActAs(4);
    $body = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck(http_response_code() === 403, 'Application 无权限查看收据应返回 403。');
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    reimbWebActAs(1);
    echo "PASS  收据：多图上传、对象键、详情网格、ETag/304（强/弱/列表/*）、归属 404、无权限 403、读取失败 502\n";

    // ================================================================ J. unconfigured storage (503 / notice / hidden upload)
    putenv('APP_OBJECT_STORAGE_ADAPTER'); // fall back to R2ObjectStorage, which has no configuration here
    reimbWebActAs(1);
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200, '存储未配置时列表仍应返回 200。');
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '5']);
    reimbWebCheck(http_response_code() === 200, '存储未配置时详情仍应返回 200。');
    reimbWebCheck(str_contains($html, '图片存储尚未配置'), '存储未配置时详情应显示 notice-info 提示。');
    reimbWebCheck(!str_contains($html, 'name="image[]"'), '存储未配置时详情应隐藏上传控件。');
    reimbWebCheck(str_contains($html, '发票1.png') && str_contains($html, '暂不可预览'), '存储未配置时收据记录仍保留但不可预览。');
    $body = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck(http_response_code() === 503, '存储未配置时查看收据应返回 503，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($body, '收据图片存储未配置'), '503 应提示存储未配置。');
    reimbWebCheck(!str_contains($body, '系统发生错误'), '503 不应退化为泛化系统错误。');
    // Ownership is checked before the storage guard: other user gets 404, not 503.
    reimbWebActAs(2);
    $body = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck(http_response_code() === 404, '存储未配置时他人收据仍应先返回 404。');
    // Upload via the real Application => 503, no write.
    reimbWebActAs(1);
    $receiptCountBefore = (int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts')->fetchColumn();
    $html = reimbWebPost($db, [
        'csrf_token' => 'web-token',
        'action' => 'reimbursement.receipt.upload',
        'record_id' => '5',
    ], reimbWebUploadFiles(['不应上传.png'], [$pngPath1]));
    reimbWebCheck(http_response_code() === 503, '存储未配置时上传应返回 503，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '收据图片存储未配置'), '上传 503 应提示存储未配置。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts')->fetchColumn() === $receiptCountBefore, '存储未配置时不得写入收据。');
    // Registry without storage also guards upload/receipt with 503, and never writes.
    $unconfiguredRegistry = reimbWebRegistry($db);
    reimbWebActAs(1);
    reimbWebExpectHttp(
        static fn () => $unconfiguredRegistry->dispatch('POST', 'reimbursement.receipt.upload', $uploadInput(5, ['不应上传2.png'], [$pngPath1])),
        503,
        '未注入存储时上传收据应返回 503。'
    );
    reimbWebExpectHttp(
        static fn () => $unconfiguredRegistry->dispatch('GET', 'reimbursement-receipt', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]),
        503,
        '未注入存储时查看收据应返回 503。'
    );
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts')->fetchColumn() === $receiptCountBefore, '未配置存储的 503 不得写入收据。');
    // Restore configured storage for the remaining tests.
    putenv('APP_OBJECT_STORAGE_ADAPTER=ReimbursementWebTestStorage');
    echo "PASS  存储未配置：详情 hidden 上传 + notice、收据查看/上传 503 不写、归属校验先于 503\n";

    // ================================================================ K. export (real Application + plugin response)
    reimbWebActAs(1);
    $registry = reimbWebRegistry($db, $storage);
    $exportAuditBefore = reimbWebAuditCount($db, 'reimbursement.export');
    $exportAll = $registry->dispatch('POST', 'reimbursement.export', []);
    reimbWebCheck($exportAll->type === 'download', '导出应返回 download 响应。');
    reimbWebCheck(($exportAll->data['content_type'] ?? '') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', '导出 MIME 应为 xlsx。');
    $filename1 = (string) ($exportAll->data['filename'] ?? '');
    $filename2 = '';
    reimbWebCheck(
        preg_match('/^我的报销_管理员_\d{8}_(\d+)\.xlsx$/u', $filename1, $filenameMatch) === 1,
        '导出文件名应为 我的报销_管理员_<Ymd>_<序号>.xlsx，实际：' . $filename1
    );
    $seq1 = (int) $filenameMatch[1];
    $exportBodyAll = (string) ($exportAll->data['body'] ?? '');
    reimbWebCheck(str_starts_with($exportBodyAll, 'PK'), '导出正文应为 xlsx（PK 开头）。');
    $allParts = reimbWebXlsxParts($exportBodyAll);
    reimbWebCheck(isset($allParts['xl/workbook.xml'], $allParts['xl/worksheets/sheet1.xml'], $allParts['xl/worksheets/sheet2.xml']), '导出应为含两张工作表的工作簿。');
    reimbWebCheck(str_contains($allParts['xl/workbook.xml'], 'name="报销明细"') && str_contains($allParts['xl/workbook.xml'], 'name="汇总"'), '工作表名称应为 报销明细 与 汇总。');
    $sheet1 = $allParts['xl/worksheets/sheet1.xml'];
    $sheet2 = $allParts['xl/worksheets/sheet2.xml'];
    // Headers.
    foreach ([
        'A1' => '序号', 'B1' => '发生日期', 'C1' => '类别', 'D1' => '事由', 'E1' => '项目', 'F1' => '金额',
        'G1' => '币种', 'H1' => '状态', 'I1' => '报销日期', 'J1' => '报销单号', 'K1' => '收据(张)',
        'L1' => '商户', 'M1' => '备注',
    ] as $ref => $expected) {
        reimbWebAssertCell($allParts, 'xl/worksheets/sheet1.xml', $ref, $expected, false, '明细表头');
    }
    foreach (['A1' => '口径', 'B1' => '币种', 'C1' => '笔数', 'D1' => '金额合计'] as $ref => $expected) {
        reimbWebAssertCell($allParts, 'xl/worksheets/sheet2.xml', $ref, $expected, false, '汇总表头');
    }
    // Detail rows (order: 2026-12-21 R5, 12-20 R2, 12-10 R4, 12-05 R1, 11-28 R3).
    $expectedRows = [
        2 => ['1', '2026-12-21', '工具耗材', '收据记录', '', '3', 'CNY', '待报销', '', '', '2', '', ''],
        3 => ['2', '2026-12-20', '餐饮', '客户午餐', 'Alpha', '20', 'CNY', '待报销', '', '', '0', '楼下面馆', ''],
        4 => ['3', '2026-12-10', '材料采购', 'Lumber 100%', '', '100', 'USD', '待报销', '', '', '0', 'BuildMart', 'urgent'],
        5 => ['4', '2026-12-05', '交通出行', 'Taxi', 'Alpha', '12.5', 'CNY', '待报销', '', '', '0', 'CityCab', ''],
        6 => ['5', '2026-11-28', '办公', '打印纸', 'Beta（已归档）', '7.3', 'CNY', '已报销', '2026-12-01', 'R-001', '0', '', ''],
    ];
    foreach ($expectedRows as $row => $columns) {
        foreach ($columns as $index => $expected) {
            $ref = chr(ord('A') + $index) . $row;
            // Text columns: B/C/D/E/G/H/I/J/L/M; numeric columns: A (序号), F (金额), K (收据张数).
            $isNumeric = in_array($index, [0, 5, 10], true);
            if ($expected === '') {
                // Empty cells: numeric? no; string cells are omitted by XlsxWorkbook.
                continue;
            }
            if ($isNumeric && $index === 0) {
                // 序号 is written as int.
                reimbWebAssertCell($allParts, 'xl/worksheets/sheet1.xml', $ref, (string) ((int) $expected), true, '明细行 ' . $row . ' 列 ' . $ref);
            } elseif ($isNumeric) {
                reimbWebAssertCell($allParts, 'xl/worksheets/sheet1.xml', $ref, $expected, true, '明细行 ' . $row . ' 列 ' . $ref . '（金额/张数必须为数值单元格）');
            } else {
                reimbWebAssertCell($allParts, 'xl/worksheets/sheet1.xml', $ref, $expected, false, '明细行 ' . $row . ' 列 ' . $ref);
            }
        }
    }
    // Summary sheet: 待报销/已报销/当前筛选合计 per currency, not summed across currencies.
    $expectedSummary = [
        2 => ['待报销', 'CNY', '3', '35.5'],
        3 => ['已报销', 'CNY', '1', '7.3'],
        4 => ['当前筛选合计', 'CNY', '4', '42.8'],
        5 => ['待报销', 'USD', '1', '100'],
        6 => ['已报销', 'USD', '0', '0'],
        7 => ['当前筛选合计', 'USD', '1', '100'],
    ];
    foreach ($expectedSummary as $row => $columns) {
        foreach ($columns as $index => $expected) {
            $ref = chr(ord('A') + $index) . $row;
            reimbWebAssertCell(
                $allParts,
                'xl/worksheets/sheet2.xml',
                $ref,
                $expected,
                $index >= 2,
                '汇总行 ' . $row . ' 列 ' . $ref
            );
        }
    }
    reimbWebCheck(!str_contains($sheet2, 'CNYUSD') && !str_contains($sheet2, '135.5'), '汇总不得跨币种相加。');
    // Audit is written and does not leak reasons/notes/merchant.
    $exportAudit = reimbWebLastAudit($db, 'reimbursement.export');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.export') === $exportAuditBefore + 1, '导出应写 reimbursement.export 审计。');
    reimbWebCheck(str_contains((string) ($exportAudit['details'] ?? ''), 'Exported 5 reimbursement record(s)'), '导出审计应记录条数。');
    reimbWebCheck(str_contains((string) ($exportAudit['details'] ?? ''), 'q=empty'), '导出审计应记录筛选摘要。');
    foreach (['Taxi', '客户午餐', 'Lumber', 'urgent', 'CityCab', '楼下面馆', 'BuildMart'] as $sensitive) {
        reimbWebCheck(!str_contains((string) ($exportAudit['details'] ?? ''), $sensitive), '导出审计不得写入事由/商户/备注/关键字：' . $sensitive);
    }

    // Second export: daily sequence increments; filtered export mirrors the list.
    $registry = reimbWebRegistry($db, $storage);
    $exportPending = $registry->dispatch('POST', 'reimbursement.export', ['status' => 'pending']);
    $filename2 = (string) ($exportPending->data['filename'] ?? '');
    reimbWebCheck(preg_match('/^我的报销_管理员_\d{8}_(\d+)\.xlsx$/u', $filename2, $match2) === 1, '筛选导出也应有规范文件名：' . $filename2);
    reimbWebCheck((int) $match2[1] === $seq1 + 1, '同一天导出序号应递增 1（' . $seq1 . ' → ' . $match2[1] . '）。');
    $pendingParts = reimbWebXlsxParts((string) ($exportPending->data['body'] ?? ''));
    $pendingSheet1 = $pendingParts['xl/worksheets/sheet1.xml'];
    reimbWebCheck(!str_contains($pendingSheet1, '打印纸'), 'pending 导出不得包含已报销记录。');
    reimbWebCheck(str_contains($pendingSheet1, '客户午餐') && str_contains($pendingSheet1, 'Taxi'), 'pending 导出应包含待报销记录。');
    // status=pending 的导出顺序与列表一致：最早垫付优先（R1 12-05, R4 12-10, R2 12-20, R5 12-21）。
    reimbWebCheck(
        reimbWebCell($pendingSheet1, 'A2')['text'] === '1'
            && reimbWebCell($pendingSheet1, 'D2')['text'] === 'Taxi'
            && reimbWebCell($pendingSheet1, 'A5')['text'] === '4'
            && reimbWebCell($pendingSheet1, 'D5')['text'] === '收据记录',
        'pending 导出应有 4 行且按最早垫付优先排序。'
    );
    reimbWebCheck(!reimbWebCell($pendingSheet1, 'A6')['found'], 'pending 导出不应有第 5 行。');
    $pendingSummary = $pendingParts['xl/worksheets/sheet2.xml'];
    reimbWebCheck(reimbWebCell($pendingSummary, 'B2')['text'] === 'CNY' && reimbWebCell($pendingSummary, 'D2')['text'] === '35.5', 'pending 汇总 CNY 待报销应为 35.5。');
    reimbWebCheck(reimbWebCell($pendingSummary, 'A3')['text'] === '已报销' && reimbWebCell($pendingSummary, 'C3')['text'] === '0' && reimbWebCell($pendingSummary, 'D3')['text'] === '0', 'pending 汇总 CNY 已报销应为 0 笔 0 金额。');
    reimbWebCheck(reimbWebCell($pendingSummary, 'D4')['text'] === '35.5' && reimbWebCell($pendingSummary, 'C4')['text'] === '3', 'pending 汇总当前筛选合计 CNY 应为 3 笔 35.5。');
    reimbWebCheck(reimbWebCell($pendingSummary, 'B5')['text'] === 'USD' && reimbWebCell($pendingSummary, 'D5')['text'] === '100', 'pending 汇总 USD 待报销应为 100。');
    $pendingAudit = reimbWebLastAudit($db, 'reimbursement.export');
    reimbWebCheck(str_contains((string) ($pendingAudit['details'] ?? ''), 'Exported 4 reimbursement record(s)') && str_contains((string) ($pendingAudit['details'] ?? ''), 'status=pending'), '筛选导出审计应记录条数与筛选摘要。');

    // Keyword export: filter is applied, keyword text is not written to audit.
    $registry = reimbWebRegistry($db, $storage);
    $exportKeyword = $registry->dispatch('POST', 'reimbursement.export', ['q' => 'Lumber']);
    $keywordParts = reimbWebXlsxParts((string) ($exportKeyword->data['body'] ?? ''));
    reimbWebCheck(str_contains($keywordParts['xl/worksheets/sheet1.xml'], 'Lumber 100%') && !str_contains($keywordParts['xl/worksheets/sheet1.xml'], 'Taxi'), '关键字导出只应包含匹配记录。');
    $keywordAudit = reimbWebLastAudit($db, 'reimbursement.export');
    reimbWebCheck(str_contains((string) ($keywordAudit['details'] ?? ''), 'Exported 1 reimbursement record(s)') && str_contains((string) ($keywordAudit['details'] ?? ''), 'q=set'), '关键字导出审计应记录条数与 q=set。');
    reimbWebCheck(!str_contains((string) ($keywordAudit['details'] ?? ''), 'Lumber'), '导出审计不得写入关键字原文。');
    reimbWebCheck(!str_contains((string) ($keywordAudit['details'] ?? ''), 'urgent'), '导出审计不得写入备注。');

    // Export is reachable through the real Application POST (CSRF + action) and returns xlsx bytes.
    reimbWebActAs(1);
    $exportCountBefore = reimbWebAuditCount($db, 'reimbursement.export');
    $xlsxBody = reimbWebPost($db, [
        'csrf_token' => 'web-token',
        'action' => 'reimbursement.export',
        'month' => '',
        'status' => 'pending',
        'category' => '',
        'project_id' => '',
        'q' => '',
    ]);
    reimbWebCheck(http_response_code() === 200 && str_starts_with($xlsxBody, 'PK'), 'Application 导出 POST 应返回 xlsx 字节。');
    $appParts = reimbWebXlsxParts($xlsxBody);
    reimbWebCheck(isset($appParts['xl/worksheets/sheet1.xml'], $appParts['xl/worksheets/sheet2.xml']), 'Application 导出应为完整工作簿。');
    reimbWebCheck(str_contains($appParts['xl/worksheets/sheet1.xml'], '客户午餐') && !str_contains($appParts['xl/worksheets/sheet1.xml'], '打印纸'), 'Application 导出应遵循提交的筛选。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.export') === $exportCountBefore + 1, 'Application 导出应写审计。');
    // Export permission: nobody => 403, no audit; reader (view only) can export (covered above).
    reimbWebActAs(4);
    $beforeN = reimbWebAuditCount($db, 'reimbursement.export');
    $html = reimbWebPost($db, ['csrf_token' => 'web-token', 'action' => 'reimbursement.export']);
    reimbWebCheck(http_response_code() === 403, '无权限导出应返回 403，实际 ' . http_response_code() . '。');
    reimbWebCheck(!str_starts_with($html, 'PK'), '无权限导出不得返回 xlsx。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.export') === $beforeN, '无权限导出不得写审计。');
    echo "PASS  导出：Application POST 返回 xlsx、金额数值单元格、明细/汇总两张表、筛选一致、审计不泄敏感文本、文件名/日序号\n";

    // ================================================================ L. receipt delete route (R5)
    reimbWebActAs(1);
    $registry = reimbWebRegistry($db, $storage);
    $deleteReceipt = $registry->dispatch('POST', 'reimbursement.receipt.delete', ['receipt_id' => (string) (int) $r5Receipt1['receipt_id']]);
    reimbWebCheck($deleteReceipt->type === 'redirect' && $deleteReceipt->location === '?page=reimbursement-detail&record_id=5', '删除收据应重定向详情（record_id 可由 receipt 反查）。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = 5')->fetchColumn() === 1, '删除后 R5 应剩 1 张收据。');
    reimbWebCheck(in_array($r5Key1, ReimbursementWebTestStorage::$deleted, true), '删除收据应清理对应对象。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.receipt.delete') === 1, '删除收据应写 reimbursement.receipt.delete 审计。');
    // Mismatched record_id must not delete: 404, receipt stays.
    $registry = reimbWebRegistry($db, $storage);
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('POST', 'reimbursement.receipt.delete', [
            'record_id' => '2',
            'receipt_id' => (string) (int) $r5Receipt2['receipt_id'],
        ]),
        404,
        '收据与 record_id 不匹配应返回 404。'
    );
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = 5')->fetchColumn() === 1, '不匹配的删除不得移除收据。');
    // Another user cannot delete it.
    reimbWebActAs(2);
    $registry = reimbWebRegistry($db, $storage);
    reimbWebExpectHttp(
        static fn () => $registry->dispatch('POST', 'reimbursement.receipt.delete', ['receipt_id' => (string) (int) $r5Receipt2['receipt_id']]),
        404,
        '他人删除收据应返回 404。'
    );
    // Owner deletes the remaining receipt with matching record_id.
    reimbWebActAs(1);
    $registry = reimbWebRegistry($db, $storage);
    $deleteReceipt2 = $registry->dispatch('POST', 'reimbursement.receipt.delete', [
        'record_id' => '5',
        'receipt_id' => (string) (int) $r5Receipt2['receipt_id'],
    ]);
    reimbWebCheck($deleteReceipt2->type === 'redirect' && $deleteReceipt2->location === '?page=reimbursement-detail&record_id=5', '删除最后一张收据应重定向详情。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = 5')->fetchColumn() === 0, 'R5 收据应全部删除。');
    reimbWebCheck(reimbWebAuditCount($db, 'reimbursement.receipt.delete') === 2, '删除收据审计应累计 2 次。');
    reimbWebCheck(($r5Receipt2['object_key'] ?? '') !== '' && in_array((string) $r5Receipt2['object_key'], ReimbursementWebTestStorage::$deleted, true), '第二张收据对象也应清理。');
    echo "PASS  收据删除：由 receipt_id 反查归属、record_id 不匹配 404、他人 404、对象清理与审计\n";

    // ================================================================ M. migration guard 503
    reimbWebActAs(1);
    $db->exec("DELETE FROM ProjectO_Migrations WHERE migration = 'finance.reimbursement/202612290001_reimbursement.sql'");
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 503, '缺少迁移记录时列表应返回 503，实际 ' . http_response_code() . '。');
    reimbWebCheck(str_contains($html, '个人报销台账数据库迁移尚未应用') && str_contains($html, 'php bin/install.php'), '503 应提示运行 php bin/install.php。');
    reimbWebCheck(str_contains($html, 'href="?page=reimbursements"'), '未迁移时侧栏仍应显示「我的报销」入口（sidebarItems 不查业务表）。');
    $html = reimbWebGet($db, 'reimbursement-detail', ['record_id' => '1']);
    reimbWebCheck(http_response_code() === 503 && str_contains($html, 'php bin/install.php'), '缺少迁移记录时详情应返回 503。');
    $html = reimbWebGet($db, 'reimbursement-receipt', ['receipt_id' => '1']);
    reimbWebCheck(http_response_code() === 503, '缺少迁移记录时收据路由应返回 503。');
    $countBefore = (int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn();
    $auditBefore = (int) $db->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
    $html = reimbWebGet($db, 'reimbursements', ['status' => 'pending']);
    reimbWebCheck(http_response_code() === 503, '缺少迁移记录时带筛选列表应返回 503。');
    $html = reimbWebPost($db, ['csrf_token' => 'web-token', 'action' => 'reimbursement.export']);
    reimbWebCheck(http_response_code() === 503 && !str_starts_with($html, 'PK'), '缺少迁移记录时导出 POST 应返回 503 且不返回 xlsx。');
    $html = reimbWebPost($db, [
        'csrf_token' => 'web-token',
        'action' => 'reimbursement.save',
        'request_token' => reimbWebToken('no-migration'),
        'expense_date' => '2026-12-09',
        'category' => 'other',
        'amount' => '2.00',
        'currency_code' => 'CNY',
        'purpose' => '缺迁移写入',
        'merchant' => '',
        'note' => '',
    ]);
    reimbWebCheck(http_response_code() === 503, '缺少迁移记录时写入 POST 应返回 503。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM reimbursement_records')->fetchColumn() === $countBefore, '缺少迁移时不得写入记录。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn() === $auditBefore, '缺少迁移时不得写审计。');
    // Migration table missing entirely => same clear 503.
    $db->exec('ALTER TABLE ProjectO_Migrations RENAME TO ProjectO_Migrations_hidden');
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 503 && str_contains($html, 'php bin/install.php'), '缺少迁移台账表时应返回明确 503。');
    $db->exec('ALTER TABLE ProjectO_Migrations_hidden RENAME TO ProjectO_Migrations');
    $db->exec("INSERT INTO ProjectO_Migrations (migration) VALUES ('finance.reimbursement/202612290001_reimbursement.sql')");
    $html = reimbWebGet($db, 'reimbursements');
    reimbWebCheck(http_response_code() === 200 && str_contains($html, 'Taxi'), '恢复迁移记录后列表应恢复 200。');
    echo "PASS  缺迁移：列表/详情/收据/筛选/POST 导出与写入均 503 不写，侧栏入口仍可见，补迁移后恢复\n";

    // ================================================================ N. cross-module invariants (D2)
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM actual_cost_records')->fetchColumn() === 0, '报销操作不得写入 actual_cost_records（独立台账）。');
    reimbWebCheck((int) $db->query('SELECT COUNT(*) FROM Projects')->fetchColumn() === 2, '报销操作不得改动项目表。');
    $alpha = $db->query('SELECT project_name FROM Projects WHERE project_id = 1')->fetchColumn();
    $beta = $db->query('SELECT project_name FROM Projects WHERE project_id = 2')->fetchColumn();
    reimbWebCheck($alpha === 'Alpha' && $beta === 'Beta', '项目名称不得被报销模块改写。');
    reimbWebCheck((int) $db->query("SELECT COUNT(*) FROM project_foundation_archive_records WHERE entity_type = 'project' AND entity_id = 2")->fetchColumn() === 1, '归档项目保持归档（报销只作标签引用）。');
    echo "PASS  边界：不写 actual_cost_records、不改项目/归档数据\n";

    echo 'reimbursement_web_test: OK (' . (int) ($GLOBALS['reimbWebAssertions'] ?? 0) . " assertions)\n";
} finally {
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    foreach ($tempFiles as $tempFile) {
        @unlink($tempFile);
    }
    foreach ($savedEnv as $envKey => $envValue) {
        if ($envValue === false) {
            putenv($envKey);
        } else {
            putenv($envKey . '=' . $envValue);
        }
    }
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
}

/** Parse a two-decimal amount string to cents (test-side only). */
function reimbWebCents(string $amount): int
{
    $amount = trim($amount);
    if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $amount, $matches) !== 1) {
        return (int) round((float) $amount * 100);
    }
    $fraction = str_pad($matches[3] ?? '', 2, '0', STR_PAD_RIGHT);
    $cents = (int) $matches[2] * 100 + (int) substr($fraction, 0, 2);

    return $matches[1] === '-' ? -$cents : $cents;
}
