<?php
declare(strict_types=1);

namespace ProjectO\Modules\FinanceReimbursement;

use ProjectO\Contracts\ProjectDirectoryCatalog;
use ProjectO\CurrencyCatalog;
use ProjectO\Export\XlsxWorkbook;
use ProjectO\HttpException;
use ProjectO\Plugin\PluginContext;
use ProjectO\Plugin\PluginInterface;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Plugin\SidebarNavigationProvider;
use ProjectO\Storage\ImageUpload;
use ProjectO\Storage\ObjectStorageInterface;
use ProjectO\Storage\R2ObjectStorage;
use ProjectO\Support;

/**
 * 个人报销台账插件（49 号设计与交付记录）。
 *
 * 控制器职责：权限/迁移门禁、请求编排、审计与 flash、Excel 导出、视图装配。
 * 业务规则与 SQL 归 ReimbursementService / ReimbursementReceiptService。
 *
 * 对象边界：所有读写都以 session 当前用户为 user_id；项目仅作可选标签，
 * 通过核心 ProjectDirectoryCatalog 契约解析（hasService 兜底），不读项目业务表，
 * 不写 actual_cost_records，不进入任何项目成本/利润口径。
 */
final class FinanceReimbursementPlugin implements PluginInterface, SidebarNavigationProvider
{
    public const MIGRATION = 'finance.reimbursement/202612290001_reimbursement.sql';

    private const RECEIPT_STORAGE_MESSAGE = '收据图片存储未配置，暂时不能上传或查看收据图片。'
        . '请先在“系统设置 → 文档设置”完成对象存储配置。';

    private ?ObjectStorageInterface $receiptStorage = null;

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function dispatch(string $handler, array $input): PluginResponse
    {
        return match ($handler) {
            'index' => $this->index($input),
            'detail' => $this->detail($input),
            'receipt' => $this->receipt($input),
            'save' => $this->save($input),
            'delete' => $this->delete($input),
            'reimburse' => $this->reimburse($input),
            'reopen' => $this->reopen($input),
            'receipt.upload' => $this->uploadReceipt($input),
            'receipt.delete' => $this->deleteReceipt($input),
            'export' => $this->export($input),
            default => throw new HttpException('未找到对应操作。', 404),
        };
    }

    /**
     * 个人事务分组不要求当前项目；只按查看权限显示。
     * 这里只查权限，不查业务表/迁移表，避免未迁移时拖垮整站。
     */
    public function sidebarItems(): array
    {
        if (!Support::hasPermission($this->context->db, 'view_own_reimbursements')) {
            return [];
        }

        return [[
            'group' => 'personal',
            'page' => 'reimbursements',
            'label' => '我的报销',
            'icon' => '¥',
            'order' => 10,
        ]];
    }

    // ------------------------------------------------------------------ GET

    /**
     * 列表 + 登记表单；筛选/分页参数交给服务归一化。
     *
     * @param array<string, mixed> $input
     */
    private function index(array $input): PluginResponse
    {
        $this->requireViewPermission();
        $this->requireMigration();
        $userId = $this->userId();

        $service = $this->service();
        $page = $service->page($userId, $this->queryFilters($input));
        $today = Support::nowLocal('Y-m-d');
        $overview = $service->overview($userId, $today);
        [$projectOptions, $projectLabels] = $this->projectDirectoryData();

        return $this->context->view('reimbursements.php', array_merge([
            'title' => '我的报销',
            'canEdit' => Support::hasPermission($this->context->db, 'manage_own_reimbursements'),
            'categoryLabels' => ReimbursementService::CATEGORIES,
            'statusLabels' => ReimbursementService::STATUSES,
            'projectOptions' => $projectOptions,
            'projectLabels' => $projectLabels,
            'currencies' => CurrencyCatalog::options(),
            'defaultCurrency' => 'CNY',
            'today' => $today,
            'formToken' => bin2hex(random_bytes(16)),
            'records' => $page['records'],
            'total' => $page['total'],
            'offset' => $page['offset'],
            'limit' => $page['limit'],
            'filters' => $page['filters'],
            'statusCounts' => $page['status_counts'],
            'filtered' => $page['filtered'],
            'overview' => $overview,
        ], $this->assetData()));
    }

    /**
     * 详情 + 修改/状态/收据操作（只读本人记录）。
     *
     * @param array<string, mixed> $input
     */
    private function detail(array $input): PluginResponse
    {
        $this->requireViewPermission();
        $this->requireMigration();
        $userId = $this->userId();
        $recordId = $this->recordIdFromInput($input['record_id'] ?? null);

        $service = $this->service();
        $record = $service->requireOwned($userId, $recordId);

        $receipts = $this->receiptService()->receiptsForRecord($userId, $recordId);
        foreach ($receipts as $index => $receipt) {
            $receipts[$index]['url'] = '?page=reimbursement-receipt&receipt_id=' . (int) $receipt['receipt_id'];
        }
        [$projectOptions, $projectLabels] = $this->projectDirectoryData();

        return $this->context->view('reimbursement-detail.php', array_merge([
            'title' => '我的报销',
            'record' => $record,
            'receipts' => $receipts,
            'imageStorageReady' => $this->storageReady(),
            'maxReceipts' => ReimbursementService::MAX_RECEIPTS,
            'receiptCount' => count($receipts),
            'categoryLabels' => ReimbursementService::CATEGORIES,
            'statusLabels' => ReimbursementService::STATUSES,
            'projectOptions' => $projectOptions,
            'projectLabels' => $projectLabels,
            'currencies' => CurrencyCatalog::options(),
            'defaultCurrency' => 'CNY',
            'today' => Support::nowLocal('Y-m-d'),
            'canEdit' => Support::hasPermission($this->context->db, 'manage_own_reimbursements'),
        ], $this->assetData()));
    }

    /**
     * 收据图片 inline（本人路由）：权限 → 迁移 → 归属 → 存储 → ETag/304 → 读取。
     *
     * @param array<string, mixed> $input
     */
    private function receipt(array $input): PluginResponse
    {
        $this->requireViewPermission();
        $this->requireMigration();
        $userId = $this->userId();
        $receiptId = $this->receiptIdFromInput($input['receipt_id'] ?? null);

        $receipt = $this->receiptService()->requireOwnedReceipt($userId, $receiptId);
        $this->requireReceiptStorage();

        $contentType = (string) $receipt['content_type'];
        if (!isset(ImageUpload::EXTENSIONS[$contentType])) {
            // 收据 MIME 只可能由服务端嗅探写入；非法值按上游数据损坏处理，不以内联方式输出。
            throw new HttpException('收据图片类型无效。', 502);
        }
        $extension = ImageUpload::EXTENSIONS[$contentType];
        // 对象键内嵌 16 字节随机数且从不原地改写，因此对象键的哈希就是所缓存字节的可靠校验器；
        // 命中条件请求时直接 304，避免远程读取。
        $etag = '"' . hash('sha256', (string) $receipt['object_key']) . '"';
        // 收据含个人财务信息：浏览器可以保存用于条件请求，但每次使用前必须向
        // 服务端重新校验（ETag/304），保证删除或撤销权限后不会长期显示旧图。
        $cacheControl = 'private, no-cache, max-age=0, must-revalidate';

        // 释放 session 锁前先铸造 CSRF token，保证读取失败的错误页仍有可用的退出表单。
        Support::csrfToken();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (self::etagMatches($etag)) {
            return PluginResponse::notModified([
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }
        try {
            $body = $this->storage()->read((string) $receipt['object_key']);
        } catch (\Throwable $exception) {
            error_log('Unable to read reimbursement receipt ' . $receiptId . ': ' . get_class($exception));
            throw new HttpException('收据图片读取失败，请稍后重试。', 502);
        }

        return PluginResponse::inline(
            'receipt-' . $receiptId . '.' . $extension,
            $contentType,
            $body,
            $etag,
            $cacheControl
        );
    }

    // ------------------------------------------------------------------ POST

    /**
     * 创建（无 record_id，带 request_token）或更新（带 record_id）。
     *
     * @param array<string, mixed> $input
     */
    private function save(array $input): PluginResponse
    {
        $this->requireManagePermission();
        $this->requireMigration();
        $userId = $this->userId();
        $service = $this->service();

        $recordIdValue = $input['record_id'] ?? null;
        $hasRecordId = $recordIdValue !== null
            && !(is_string($recordIdValue) && trim($recordIdValue) === '');
        if ($hasRecordId) {
            $recordId = $this->recordIdFromInput($recordIdValue);
            $service->update($userId, $recordId, $input);
            Support::audit(
                $this->context->db,
                'reimbursement.update',
                'Reimbursement record ' . $recordId . ' updated.'
            );
            Support::flash('报销记录已更新。');

            return PluginResponse::redirect('?page=reimbursement-detail&record_id=' . $recordId);
        }

        $result = $service->create($userId, $input);
        $recordId = $result['record_id'];
        if ($result['created']) {
            Support::audit(
                $this->context->db,
                'reimbursement.create',
                'Reimbursement record ' . $recordId . ' created.'
            );
            Support::flash('报销记录已保存为待报销。');
        } else {
            // 幂等重放：不重复插入、不重复审计，回到已保存记录。
            Support::flash('该报销记录已保存，无需重复提交。');
        }

        return PluginResponse::redirect('?page=reimbursement-detail&record_id=' . $recordId);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function delete(array $input): PluginResponse
    {
        $this->requireManagePermission();
        $this->requireMigration();
        $userId = $this->userId();
        $recordId = $this->recordIdFromInput($input['record_id'] ?? null);

        // 先提交数据库删除（含收据记录），返回的对象键随后尽力清理；清理失败只记日志。
        $objectKeys = $this->service()->deletePending($userId, $recordId);
        $this->receiptService()->removeStoredObjects($objectKeys, $this->storage());

        Support::audit(
            $this->context->db,
            'reimbursement.delete',
            'Reimbursement record ' . $recordId . ' deleted with ' . count($objectKeys) . ' receipt(s).'
        );
        Support::flash('待报销记录已删除。');

        return PluginResponse::redirect('?page=reimbursements');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function reimburse(array $input): PluginResponse
    {
        $this->requireManagePermission();
        $this->requireMigration();
        $userId = $this->userId();
        $recordId = $this->recordIdFromInput($input['record_id'] ?? null);

        $changed = $this->service()->markReimbursed($userId, $recordId, $input);
        if ($changed) {
            Support::audit(
                $this->context->db,
                'reimbursement.reimburse',
                'Reimbursement record ' . $recordId . ' marked reimbursed.'
            );
            Support::flash('已标记为已报销。');
        } else {
            // 重复提交且状态与已保存的报销信息一致：无变化，不重复审计。
            Support::flash('该记录已标记为已报销，无需重复操作。');
        }

        return PluginResponse::redirect('?page=reimbursement-detail&record_id=' . $recordId);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function reopen(array $input): PluginResponse
    {
        $this->requireManagePermission();
        $this->requireMigration();
        $userId = $this->userId();
        $recordId = $this->recordIdFromInput($input['record_id'] ?? null);

        $changed = $this->service()->reopen($userId, $recordId);
        if ($changed) {
            Support::audit(
                $this->context->db,
                'reimbursement.reopen',
                'Reimbursement record ' . $recordId . ' reopened as pending.'
            );
            Support::flash('已恢复为待报销。');
        } else {
            Support::flash('该记录已是待报销状态，无需重复操作。');
        }

        return PluginResponse::redirect('?page=reimbursement-detail&record_id=' . $recordId);
    }

    /**
     * 多图上传（image[]）；全部预校验通过后逐张入库，避免批量中后一张非法导致前一张已上传。
     *
     * @param array<string, mixed> $input
     */
    private function uploadReceipt(array $input): PluginResponse
    {
        $this->requireManagePermission();
        $this->requireMigration();
        $userId = $this->userId();
        $recordId = $this->recordIdFromInput($input['record_id'] ?? null);

        $service = $this->service();
        $record = $service->requireOwned($userId, $recordId);
        $this->requireReceiptStorage();

        $files = $this->uploadedFiles($input);
        if ($files === []) {
            throw new HttpException('请选择要上传的收据图片。', 422);
        }
        if ((string) $record['status'] !== 'pending') {
            throw new HttpException(
                '已报销记录已锁定，暂不能新增收据；请先恢复为待报销。',
                409
            );
        }
        $receiptCount = (int) $record['receipt_count'];
        $maxReceipts = ReimbursementService::MAX_RECEIPTS;
        if ($receiptCount + count($files) > $maxReceipts) {
            throw new HttpException(
                '每条报销最多上传 ' . $maxReceipts . ' 张收据图片（当前已有 ' . $receiptCount . ' 张）。',
                422
            );
        }
        // 先统一校验 MIME/大小（ImageUpload 是唯一来源），任何一张非法都不写入。
        foreach ($files as $file) {
            ImageUpload::inspect($file['tmp']);
        }

        $receiptService = $this->receiptService();
        $storage = $this->storage();
        $receiptIds = [];
        try {
            foreach ($files as $file) {
                $receiptIds[] = $receiptService->add(
                    $userId,
                    $recordId,
                    $file['tmp'],
                    $file['name'],
                    $storage
                );
            }
        } catch (\Throwable $exception) {
            // 批量上传保持全有或全无：后一张失败时清理本次已成功的前几张（数据库 + 对象）。
            foreach ($receiptIds as $addedReceiptId) {
                try {
                    $receiptService->delete($userId, $recordId, $addedReceiptId, $storage);
                } catch (\Throwable $cleanupException) {
                    error_log(
                        'Unable to roll back reimbursement receipt ' . $addedReceiptId . ': '
                            . get_class($cleanupException)
                    );
                }
            }
            throw $exception;
        }

        Support::audit(
            $this->context->db,
            'reimbursement.receipt.upload',
            'Uploaded ' . count($receiptIds) . ' receipt(s) for reimbursement record ' . $recordId
                . ' (receipt_id=' . implode(',', $receiptIds) . ').'
        );
        Support::flash('已上传 ' . count($receiptIds) . ' 张收据图片。');

        return PluginResponse::redirect('?page=reimbursement-detail&record_id=' . $recordId);
    }

    /**
     * 删除单张收据；归属由 receipt_id 反查，不信任客户端 user_id。
     *
     * @param array<string, mixed> $input
     */
    private function deleteReceipt(array $input): PluginResponse
    {
        $this->requireManagePermission();
        $this->requireMigration();
        $userId = $this->userId();
        $receiptId = $this->receiptIdFromInput($input['receipt_id'] ?? null);

        $receiptService = $this->receiptService();
        $receipt = $receiptService->requireOwnedReceipt($userId, $receiptId);
        $recordId = (int) $receipt['record_id'];

        $suppliedRecordId = $input['record_id'] ?? null;
        if ($suppliedRecordId !== null && !(is_string($suppliedRecordId) && trim($suppliedRecordId) === '')) {
            if ($this->recordIdFromInput($suppliedRecordId) !== $recordId) {
                throw new HttpException('收据不存在。', 404);
            }
        }

        $receiptService->delete($userId, $recordId, $receiptId, $this->storage());

        Support::audit(
            $this->context->db,
            'reimbursement.receipt.delete',
            'Receipt ' . $receiptId . ' deleted from reimbursement record ' . $recordId . '.'
        );
        Support::flash('收据图片已删除。');

        return PluginResponse::redirect('?page=reimbursement-detail&record_id=' . $recordId);
    }

    /**
     * Excel 导出：当前筛选全部匹配记录（不分页、仅本人），两张工作表。
     *
     * @param array<string, mixed> $input
     */
    private function export(array $input): PluginResponse
    {
        // 导出属于查看权限（3.2 权限表：查看本人报销列表、详情、收据图片、导出本人报销）。
        $this->requireViewPermission();
        $this->requireMigration();
        $userId = $this->userId();

        $data = $this->service()->exportData($userId, $this->queryFilters($input));
        $filters = $data['filters'];
        [, $projectLabels] = $this->projectDirectoryData();

        $rows = [];
        $summary = [];
        foreach ($data['records'] as $record) {
            $projectId = $record['project_id'] === null ? null : (int) $record['project_id'];
            $projectLabel = '';
            if ($projectId !== null) {
                // 无 view_projects 时 projectLabels 为空：不解析项目名，只显示编号。
                $projectLabel = $projectLabels[$projectId] ?? ('项目 #' . $projectId);
            }
            $currency = (string) $record['currency_code'];
            $status = (string) $record['status'];
            $cents = ReimbursementService::amountToCents((string) $record['amount']);
            $summary[$currency] ??= [
                'pending' => ['count' => 0, 'cents' => 0],
                'reimbursed' => ['count' => 0, 'cents' => 0],
            ];
            if (isset($summary[$currency][$status])) {
                $summary[$currency][$status]['count']++;
                $summary[$currency][$status]['cents'] += $cents;
            }

            $rows[] = [
                count($rows) + 1,
                (string) $record['expense_date'],
                ReimbursementService::CATEGORIES[(string) $record['category']] ?? (string) $record['category'],
                (string) $record['purpose'],
                $projectLabel,
                $cents / 100,
                $currency,
                ReimbursementService::STATUSES[$status] ?? $status,
                (string) ($record['reimbursed_date'] ?? ''),
                (string) ($record['reimbursement_ref'] ?? ''),
                (int) $record['receipt_count'],
                (string) ($record['merchant'] ?? ''),
                (string) ($record['note'] ?? ''),
            ];
        }

        ksort($summary);
        $summaryRows = [];
        foreach ($summary as $currency => $buckets) {
            $currencyCount = 0;
            $currencyCents = 0;
            foreach (['pending', 'reimbursed'] as $status) {
                $count = $buckets[$status]['count'];
                $cents = $buckets[$status]['cents'];
                $currencyCount += $count;
                $currencyCents += $cents;
                $summaryRows[] = [
                    ReimbursementService::STATUSES[$status],
                    (string) $currency,
                    $count,
                    $cents / 100,
                ];
            }
            $summaryRows[] = [
                '当前筛选合计',
                (string) $currency,
                $currencyCount,
                $currencyCents / 100,
            ];
        }

        $xlsx = XlsxWorkbook::buildSheets([
            [
                'name' => '报销明细',
                'headers' => [
                    '序号', '发生日期', '类别', '事由', '项目', '金额', '币种', '状态',
                    '报销日期', '报销单号', '收据(张)', '商户', '备注',
                ],
                'rows' => $rows,
                'options' => [
                    // 金额列由“分”精确换算为数值，Excel 可直接求和。
                    'fixedWidths' => [0 => 6.0, 3 => 32.0, 4 => 20.0, 12 => 32.0],
                ],
            ],
            [
                'name' => '汇总',
                'headers' => ['口径', '币种', '笔数', '金额合计'],
                'rows' => $summaryRows,
                'options' => [
                    'fixedWidths' => [0 => 16.0, 1 => 10.0, 2 => 10.0, 3 => 16.0],
                ],
            ],
        ]);

        $nameSource = $this->userDisplayName($userId);
        $nameLabel = Support::safeFileSegment($nameSource);
        if ($nameLabel === '') {
            $nameLabel = '用户';
        }
        $exportDay = Support::nowLocal('Ymd');
        $sequence = Support::nextDailySequence(
            $this->context->db,
            'finance.reimbursement.export_sequence',
            $exportDay
        );
        $fileName = '我的报销_' . $nameLabel . '_' . $exportDay . '_' . $sequence . '.xlsx';

        Support::audit(
            $this->context->db,
            'reimbursement.export',
            'Exported ' . count($rows) . ' reimbursement record(s); filters: '
                . $this->filterSummary($filters) . '.'
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsx
        );
    }

    // ------------------------------------------------------------------ 权限、迁移与当前用户

    private function requireViewPermission(): void
    {
        Support::requirePermission($this->context->db, 'view_own_reimbursements');
    }

    private function requireManagePermission(): void
    {
        Support::requirePermission($this->context->db, 'view_own_reimbursements');
        Support::requirePermission($this->context->db, 'manage_own_reimbursements');
    }

    /**
     * 页面/写/收据/导出前校验迁移台账；缺失 503 并提示运行安装器。
     */
    private function requireMigration(): void
    {
        $db = $this->context->db;
        $driver = (string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $tableExists = (int) $db->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'ProjectO_Migrations'"
            )->fetchColumn() > 0;
        } elseif ($driver === 'sqlite') {
            $statement = $db->prepare(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ProjectO_Migrations'"
            );
            $statement->execute();
            $tableExists = $statement->fetchColumn() !== false;
        } else {
            throw new HttpException('当前数据库驱动不支持个人报销台账迁移状态检查。', 503);
        }
        if (!$tableExists) {
            throw $this->migrationRequired();
        }

        $statement = $db->prepare('SELECT 1 FROM ProjectO_Migrations WHERE migration = :migration');
        $statement->execute(['migration' => self::MIGRATION]);
        if ($statement->fetchColumn() === false) {
            throw $this->migrationRequired();
        }
    }

    private function migrationRequired(): HttpException
    {
        return new HttpException(
            '个人报销台账数据库迁移尚未应用。请先运行 php bin/install.php 完成迁移，再重试。',
            503
        );
    }

    private function userId(): int
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId < 1) {
            throw new HttpException('登录状态无效，请重新登录。', 403);
        }

        return $userId;
    }

    /**
     * 解析 record_id：缺失/非法按“不存在”处理（404），不泄露记录是否存在。
     */
    private function recordIdFromInput(mixed $value): int
    {
        $id = $this->positiveInt($value);
        if ($id === null) {
            throw new HttpException('报销记录不存在。', 404);
        }

        return $id;
    }

    private function receiptIdFromInput(mixed $value): int
    {
        $id = $this->positiveInt($value);
        if ($id === null) {
            throw new HttpException('收据不存在。', 404);
        }

        return $id;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if (is_int($value)) {
            return $value >= 1 ? $value : null;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : $id;
    }

    // ------------------------------------------------------------------ 服务、项目目录与存储

    private function service(): ReimbursementService
    {
        return new ReimbursementService($this->context->db, $this->projectCatalog());
    }

    private function receiptService(): ReimbursementReceiptService
    {
        return new ReimbursementReceiptService($this->context->db);
    }

    /**
     * 项目目录契约（project.foundation 发布）；未发布时返回 null，页面优雅降级为不显示项目控件。
     */
    private function projectCatalog(): ?ProjectDirectoryCatalog
    {
        if (!$this->context->hasService(ProjectDirectoryCatalog::class)) {
            return null;
        }
        try {
            $service = $this->context->service(ProjectDirectoryCatalog::class);
        } catch (\Throwable $exception) {
            error_log(
                'Unable to resolve the project directory contract for reimbursements: '
                    . get_class($exception)
            );

            return null;
        }

        return $service instanceof ProjectDirectoryCatalog ? $service : null;
    }

    /**
     * 视图用项目选项与标签：无 view_projects 时不读取、不泄露项目名。
     *
     * @return array{0: list<array{value:int,label:string,status:string,archived:bool}>, 1: array<int,string>}
     */
    private function projectDirectoryData(): array
    {
        if (!Support::hasPermission($this->context->db, 'view_projects')) {
            return [[], []];
        }
        $catalog = $this->projectCatalog();
        if ($catalog === null) {
            return [[], []];
        }
        try {
            $directory = $catalog->projectCatalog();
        } catch (\Throwable $exception) {
            error_log(
                'Unable to load the project directory for reimbursements: ' . get_class($exception)
            );

            return [[], []];
        }

        $options = [];
        foreach ((array) ($directory['options'] ?? []) as $option) {
            if (!is_array($option) || !array_key_exists('value', $option) || !array_key_exists('label', $option)) {
                continue;
            }
            $options[] = [
                'value' => (int) $option['value'],
                'label' => (string) $option['label'],
                'status' => (string) ($option['status'] ?? ''),
                'archived' => (bool) ($option['archived'] ?? false),
            ];
        }
        $labels = [];
        foreach ((array) ($directory['labels'] ?? []) as $projectId => $label) {
            $labels[(int) $projectId] = (string) $label;
        }

        return [$options, $labels];
    }

    private function storage(): ObjectStorageInterface
    {
        return $this->receiptStorage ??= ($this->context->objectStorage() ?? new R2ObjectStorage($this->context->db));
    }

    private function storageReady(): bool
    {
        try {
            return $this->storage()->isConfigured();
        } catch (\Throwable $exception) {
            error_log(
                'Unable to inspect reimbursement receipt storage: ' . get_class($exception)
            );

            return false;
        }
    }

    private function requireReceiptStorage(): void
    {
        if (!$this->storageReady()) {
            throw new HttpException(self::RECEIPT_STORAGE_MESSAGE, 503);
        }
    }

    // ------------------------------------------------------------------ 请求辅助

    /**
     * @param array<string, mixed> $input
     * @return array{month:mixed,status:mixed,category:mixed,project_id:mixed,q:mixed,offset:mixed}
     */
    private function queryFilters(array $input): array
    {
        return [
            'month' => $input['month'] ?? null,
            'status' => $input['status'] ?? null,
            'category' => $input['category'] ?? null,
            'project_id' => $input['project_id'] ?? null,
            'q' => $input['q'] ?? null,
            'offset' => $input['offset'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assetData(): array
    {
        $version = $this->context->assetVersion('finance.reimbursement', 'reimbursement.css');

        return [
            'moduleAssetVersions' => ['reimbursement.css' => $version],
            'pageStyles' => [[
                'module' => 'finance.reimbursement',
                'file' => 'reimbursement.css',
                'version' => $version,
            ]],
        ];
    }

    /**
     * 表单多图字段归一化：接受 PHP `image[]` 的多文件结构，也兼容单文件结构便于直接调用。
     * Web SAPI 下仅接受 PHP 真实上传的临时文件；CLI 测试可注入本地临时文件。
     *
     * @param array<string, mixed> $input
     * @return list<array{tmp:string,name:string}>
     */
    private function uploadedFiles(array $input): array
    {
        $files = $input['_files'] ?? null;
        $entry = is_array($files) ? ($files['image'] ?? null) : null;
        if (!is_array($entry)) {
            return [];
        }

        $entries = [];
        $rawNames = $entry['name'] ?? null;
        if (is_array($rawNames)) {
            $rawErrors = $entry['error'] ?? null;
            foreach (array_keys($rawNames) as $index) {
                $entries[] = [
                    'tmp' => $entry['tmp_name'][$index] ?? null,
                    'name' => $rawNames[$index] ?? '',
                    'error' => is_array($rawErrors) ? ($rawErrors[$index] ?? null) : null,
                ];
            }
        } else {
            $entries[] = [
                'tmp' => $entry['tmp_name'] ?? null,
                'name' => $rawNames ?? '',
                'error' => array_key_exists('error', $entry) ? $entry['error'] : null,
            ];
        }

        $result = [];
        foreach ($entries as $entryFile) {
            $tmp = $entryFile['tmp'];
            $rawError = $entryFile['error'];
            if ($rawError === null) {
                $error = (is_string($tmp) && $tmp !== '') ? UPLOAD_ERR_OK : UPLOAD_ERR_NO_FILE;
            } else {
                $error = (int) $rawError;
            }
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                throw new HttpException('收据图片上传失败，请重试。', 422);
            }
            if (!is_string($tmp) || $tmp === '' || !$this->trustedUploadPath($tmp)) {
                throw new HttpException('收据图片上传失败，请重试。', 422);
            }
            $result[] = [
                'tmp' => $tmp,
                'name' => is_string($entryFile['name']) ? $entryFile['name'] : '',
            ];
        }

        return $result;
    }

    private function trustedUploadPath(string $path): bool
    {
        if (is_uploaded_file($path)) {
            return true;
        }

        // 仅 CLI（测试/脚本）允许注入本地临时文件；Web SAPI 必须由 PHP 上传校验通过。
        return PHP_SAPI === 'cli' && is_file($path);
    }

    /**
     * 当前用户的姓名（优先 display_name，否则登录名），用于导出文件名。
     */
    private function userDisplayName(int $userId): string
    {
        $statement = $this->context->db->prepare(
            'SELECT username, display_name FROM Users WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        $user = $statement->fetch();
        if ($user === false) {
            return '';
        }
        $displayName = trim((string) ($user['display_name'] ?? ''));
        if ($displayName !== '') {
            return $displayName;
        }

        return trim((string) ($user['username'] ?? ''));
    }

    /**
     * 审计用筛选摘要：不写 q 原文、事由、备注等敏感文本。
     *
     * @param array{month:string,status:string,category:string,project_id:?int,q:string} $filters
     */
    private function filterSummary(array $filters): string
    {
        return 'month=' . ($filters['month'] !== '' ? $filters['month'] : 'all')
            . '; status=' . $filters['status']
            . '; category=' . ($filters['category'] !== '' ? $filters['category'] : 'all')
            . '; project_id=' . ($filters['project_id'] !== null ? (string) $filters['project_id'] : 'all')
            . '; q=' . ($filters['q'] !== '' ? 'set' : 'empty');
    }

    /**
     * 判断浏览器条件请求是否命中 ETag（支持逗号分隔列表、弱校验与 *）。
     */
    private static function etagMatches(string $etag): bool
    {
        $header = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        if (!is_string($header) || trim($header) === '') {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
