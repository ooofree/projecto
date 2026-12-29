<?php
declare(strict_types=1);

namespace ProjectO\Modules\FinanceReimbursement;

use PDO;
use PDOException;
use PDOStatement;
use ProjectO\Contracts\ProjectDirectoryCatalog;
use ProjectO\CurrencyCatalog;
use ProjectO\HttpException;
use ProjectO\Support;

/**
 * 个人报销台账服务（49 号设计与交付记录）。
 *
 * 业务边界：
 *  - 记录只属于报销人本人，全部读取/写入都带 user_id 条件；
 *  - 两态流转：待报销（可改可删）⇄ 已报销（锁定，只能恢复）；
 *  - 金额在服务内部按“分”整数处理与汇总，汇总按币种分列、绝不跨币种相加；
 *  - 项目只是可选归属标签，经核心 ProjectDirectoryCatalog 契约校验，
 *    不读取项目成本/预算，也不写入 actual_cost_records 或任何项目报表。
 */
final class ReimbursementService
{
    /** 类别白名单：key => 中文标签。 */
    public const CATEGORIES = [
        'transport' => '交通出行',
        'meal' => '餐饮',
        'accommodation' => '住宿',
        'materials' => '材料采购',
        'tools' => '工具耗材',
        'communication' => '通讯',
        'office' => '办公',
        'other' => '其他',
    ];

    /** 两态：key => 中文标签。 */
    public const STATUSES = [
        'pending' => '待报销',
        'reimbursed' => '已报销',
    ];

    public const PAGE_SIZE = 50;
    public const MAX_RECEIPTS = 10;

    /** 金额上限（分）：999,999,999.99；上限内金额可被共享 XLSX 导出数值精确到分。 */
    private const MAX_AMOUNT_CENTS = 99999999999;

    private const RECORD_FIELDS = 'r.record_id, r.user_id, r.project_id, r.expense_date, r.category, '
        . 'r.amount, r.currency_code, r.purpose, r.merchant, r.note, r.status, '
        . 'r.reimbursed_date, r.reimbursement_ref, r.created_at, r.updated_at';

    public function __construct(
        private readonly PDO $db,
        private readonly ?ProjectDirectoryCatalog $projects = null
    ) {
    }

    /**
     * 创建记录：按 (user_id, request_token) 幂等。
     *
     * @param array<string, mixed> $input
     * @return array{record_id:int, created:bool}
     */
    public function create(int $userId, array $input): array
    {
        $this->assertUserId($userId);
        $requestToken = $this->normalizeRequestToken($input['request_token'] ?? null);
        $fields = $this->normalizeRecordInput($input);
        $project = $this->parseProjectInput($input['project_id'] ?? null);
        $fields['project_id'] = $project['provided']
            ? $this->validateProjectAssociation($project['id'])
            : null;

        $this->db->beginTransaction();
        try {
            $existing = $this->findByRequestToken($userId, $requestToken);
            if ($existing !== null) {
                if ($this->sameInput($existing, $fields)) {
                    $this->db->commit();

                    return ['record_id' => (int) $existing['record_id'], 'created' => false];
                }
                throw new HttpException(
                    '该表单已提交过；请返回列表重新登记，避免覆盖已保存记录。',
                    409
                );
            }

            $now = $this->nowUtc();
            try {
                $this->execute(
                    'INSERT INTO reimbursement_records
                        (user_id, project_id, expense_date, category, amount, currency_code,
                         purpose, merchant, note, status, reimbursed_date, reimbursement_ref,
                         request_token, created_at, updated_at)
                     VALUES
                        (:user_id, :project_id, :expense_date, :category, :amount, :currency_code,
                         :purpose, :merchant, :note, :status, NULL, NULL,
                         :request_token, :created_at, :updated_at)',
                    [
                        'user_id' => $userId,
                        'project_id' => $fields['project_id'],
                        'expense_date' => $fields['expense_date'],
                        'category' => $fields['category'],
                        'amount' => $fields['amount'],
                        'currency_code' => $fields['currency_code'],
                        'purpose' => $fields['purpose'],
                        'merchant' => $fields['merchant'],
                        'note' => $fields['note'],
                        'status' => 'pending',
                        'request_token' => $requestToken,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
                $recordId = (int) $this->db->lastInsertId();
            } catch (PDOException $exception) {
                if (!$this->isUniqueViolation($exception)) {
                    throw $exception;
                }
                // 并发提交同一 token：回滚后重查，按相同规则（同输入复用 / 不同输入 409）处理。
                $this->safeRollback();
                $existing = $this->findByRequestToken($userId, $requestToken);
                if ($existing !== null) {
                    if ($this->sameInput($existing, $fields)) {
                        return ['record_id' => (int) $existing['record_id'], 'created' => false];
                    }
                    throw new HttpException(
                        '该表单已提交过；请返回列表重新登记，避免覆盖已保存记录。',
                        409
                    );
                }
                throw $exception;
            }

            $this->db->commit();

            return ['record_id' => $recordId, 'created' => true];
        } catch (\Throwable $exception) {
            $this->safeRollback();
            throw $exception;
        }
    }

    /**
     * 更新待报销记录；重复提交相同内容视为幂等覆盖（updated_at 变化）；已报销拒绝。
     *
     * @param array<string, mixed> $input
     */
    public function update(int $userId, int $recordId, array $input): void
    {
        $this->assertUserId($userId);

        // 项目字段采用“显式字段才变更”语义；字段校验在归属/状态确认之后进行，
        // 保证非本人或已报销记录优先返回 404/409：
        //  - project_id 字段缺失 → 一律保留原 project_id（无论有无 view_projects）；
        //  - 显式提交空值 → 有 view_projects 才清空，无权限时不得改项目、保留原值；
        //  - 显式提交非空 → 校验 view_projects + 目录契约后设置。
        $projectFieldPresent = array_key_exists('project_id', $input);

        $this->db->beginTransaction();
        try {
            $record = $this->fetchOwned($userId, $recordId, true);
            if ($record === null) {
                throw new HttpException('报销记录不存在。', 404);
            }
            if ((string) $record['status'] !== 'pending') {
                throw new HttpException(
                    '已报销记录已锁定，暂不能修改；如需更正，请先恢复为待报销。',
                    409
                );
            }

            $fields = $this->normalizeRecordInput($input);
            $projectProvided = false;
            $requestedProjectId = null;
            if ($projectFieldPresent) {
                $project = $this->parseProjectInput($input['project_id']);
                $projectProvided = $project['provided'];
                if ($projectProvided) {
                    $requestedProjectId = $this->validateProjectAssociation($project['id']);
                }
            }

            $existingProjectId = $this->nullableInt($record['project_id'] ?? null);
            $hasViewProjects = Support::hasPermission($this->db, 'view_projects');
            if ($projectProvided) {
                $projectId = $requestedProjectId;
            } elseif ($projectFieldPresent && $hasViewProjects) {
                // 有项目查看权限且表单显式提交空值 → 清空项目关联。
                $projectId = null;
            } else {
                // 字段缺失（或无权限时试图改动）→ 保留原项目关联。
                $projectId = $existingProjectId;
            }

            $updatedAt = $this->nextTimestamp((string) $record['updated_at']);
            $statement = $this->execute(
                'UPDATE reimbursement_records
                 SET project_id = :project_id, expense_date = :expense_date, category = :category,
                     amount = :amount, currency_code = :currency_code, purpose = :purpose,
                     merchant = :merchant, note = :note, updated_at = :updated_at
                 WHERE record_id = :record_id AND user_id = :user_id AND status = :status',
                [
                    'project_id' => $projectId,
                    'expense_date' => $fields['expense_date'],
                    'category' => $fields['category'],
                    'amount' => $fields['amount'],
                    'currency_code' => $fields['currency_code'],
                    'purpose' => $fields['purpose'],
                    'merchant' => $fields['merchant'],
                    'note' => $fields['note'],
                    'updated_at' => $updatedAt,
                    'record_id' => $recordId,
                    'user_id' => $userId,
                    'status' => 'pending',
                ]
            );
            if ($statement->rowCount() !== 1) {
                throw new HttpException('报销记录状态已变化，请刷新页面后重试。', 409);
            }
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->safeRollback();
            throw $exception;
        }
    }

    /**
     * 读取本人记录（列表行字段 + receipt_count）；不存在或非本人统一 404。
     *
     * @return array<string, mixed>
     */
    public function requireOwned(int $userId, int $recordId): array
    {
        $row = $this->fetchOwned($userId, $recordId);
        if ($row === null) {
            throw new HttpException('报销记录不存在。', 404);
        }

        return $this->publicRecord($row);
    }

    /**
     * 标记已报销；返回 true 表示本次发生了状态变化。
     *
     * @param array<string, mixed> $input
     */
    public function markReimbursed(int $userId, int $recordId, array $input): bool
    {
        $this->assertUserId($userId);

        $this->db->beginTransaction();
        try {
            $record = $this->fetchOwned($userId, $recordId, true);
            if ($record === null) {
                throw new HttpException('报销记录不存在。', 404);
            }
            // 归属确认后再校验日期/单号，避免非本人请求因参数错误先返回 422。
            $reimbursedDate = $this->normalizeDate($input['reimbursed_date'] ?? null, '报销日期');
            $reference = $this->normalizeOptionalText($input['reimbursement_ref'] ?? null, 100, '报销单号');
            $expenseDate = (string) $record['expense_date'];
            if ($reimbursedDate < $expenseDate) {
                throw new HttpException('报销日期不得早于费用发生日期。', 422);
            }

            if ((string) $record['status'] === 'reimbursed') {
                $sameDate = (string) ($record['reimbursed_date'] ?? '') === $reimbursedDate;
                $sameReference = $this->nullableString($record['reimbursement_ref'] ?? null) === $reference;
                if ($sameDate && $sameReference) {
                    $this->db->commit();

                    return false;
                }
                throw new HttpException(
                    '该记录已标记为已报销，且本次报销信息与已保存内容不一致；如需更正，请先恢复为待报销。',
                    409
                );
            }

            $updatedAt = $this->nextTimestamp((string) $record['updated_at']);
            $statement = $this->execute(
                "UPDATE reimbursement_records
                 SET status = 'reimbursed', reimbursed_date = :reimbursed_date,
                     reimbursement_ref = :reimbursement_ref, updated_at = :updated_at
                 WHERE record_id = :record_id AND user_id = :user_id AND status = 'pending'",
                [
                    'reimbursed_date' => $reimbursedDate,
                    'reimbursement_ref' => $reference,
                    'updated_at' => $updatedAt,
                    'record_id' => $recordId,
                    'user_id' => $userId,
                ]
            );
            if ($statement->rowCount() !== 1) {
                throw new HttpException('报销记录状态已变化，请刷新页面后重试。', 409);
            }
            $this->db->commit();

            return true;
        } catch (\Throwable $exception) {
            $this->safeRollback();
            throw $exception;
        }
    }

    /**
     * 恢复待报销，清空报销日期与报销单号；返回 true 表示本次发生了状态变化。
     */
    public function reopen(int $userId, int $recordId): bool
    {
        $this->assertUserId($userId);

        $this->db->beginTransaction();
        try {
            $record = $this->fetchOwned($userId, $recordId, true);
            if ($record === null) {
                throw new HttpException('报销记录不存在。', 404);
            }
            if ((string) $record['status'] === 'pending') {
                $this->db->commit();

                return false;
            }

            $updatedAt = $this->nextTimestamp((string) $record['updated_at']);
            $statement = $this->execute(
                "UPDATE reimbursement_records
                 SET status = 'pending', reimbursed_date = NULL, reimbursement_ref = NULL, updated_at = :updated_at
                 WHERE record_id = :record_id AND user_id = :user_id AND status = 'reimbursed'",
                [
                    'updated_at' => $updatedAt,
                    'record_id' => $recordId,
                    'user_id' => $userId,
                ]
            );
            if ($statement->rowCount() !== 1) {
                throw new HttpException('报销记录状态已变化，请刷新页面后重试。', 409);
            }
            $this->db->commit();

            return true;
        } catch (\Throwable $exception) {
            $this->safeRollback();
            throw $exception;
        }
    }

    /**
     * 删除待报销记录及其收据数据库记录；返回已删除的收据对象键，供调用方随后清理存储。
     * 已报销记录 409；对象清理不在本方法内进行（调用方提交后再清理，失败只记日志）。
     *
     * @return list<string>
     */
    public function deletePending(int $userId, int $recordId): array
    {
        $this->assertUserId($userId);

        $this->db->beginTransaction();
        try {
            $record = $this->fetchOwned($userId, $recordId, true);
            if ($record === null) {
                throw new HttpException('报销记录不存在。', 404);
            }
            if ((string) $record['status'] !== 'pending') {
                throw new HttpException(
                    '已报销记录不可删除；如需删除，请先恢复为待报销。',
                    409
                );
            }

            $keyStatement = $this->execute(
                'SELECT object_key FROM reimbursement_receipts WHERE record_id = :record_id ORDER BY receipt_id ASC',
                ['record_id' => $recordId]
            );
            $objectKeys = [];
            foreach ($keyStatement->fetchAll(PDO::FETCH_COLUMN) as $objectKey) {
                if (is_string($objectKey) && $objectKey !== '') {
                    $objectKeys[] = $objectKey;
                }
            }

            $this->execute(
                'DELETE FROM reimbursement_receipts WHERE record_id = :record_id',
                ['record_id' => $recordId]
            );
            $delete = $this->execute(
                "DELETE FROM reimbursement_records
                 WHERE record_id = :record_id AND user_id = :user_id AND status = 'pending'",
                ['record_id' => $recordId, 'user_id' => $userId]
            );
            if ($delete->rowCount() !== 1) {
                throw new HttpException('报销记录状态已变化，请刷新页面后重试。', 409);
            }
            $this->db->commit();

            return $objectKeys;
        } catch (\Throwable $exception) {
            $this->safeRollback();
            throw $exception;
        }
    }

    /**
     * 列表/筛选/分页（仅本人）。
     *
     * @param array<string, mixed> $query
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     offset: int,
     *     limit: int,
     *     filters: array{month:string,status:string,category:string,project_id:?int,q:string},
     *     status_counts: array{all:int,pending:int,reimbursed:int},
     *     filtered: array{count:int,by_currency:array<string,int>}
     * }
     */
    public function page(int $userId, array $query): array
    {
        $this->assertUserId($userId);
        $built = $this->buildQuery($userId, $query);
        $offset = $this->normalizeOffset($query['offset'] ?? null);
        $records = $this->selectRecords($built, self::PAGE_SIZE, $offset);
        $filtered = $this->summarise($built['where'], $built['params']);
        $statusCounts = $this->statusCounts($built);

        return [
            'records' => $records,
            'total' => $filtered['count'],
            'offset' => $offset,
            'limit' => self::PAGE_SIZE,
            'filters' => $built['filters'],
            'status_counts' => $statusCounts,
            'filtered' => $filtered,
        ];
    }

    /**
     * 本人全量卡片：待报销 / 已报销 / 本月垫付（按币种分列，金额为“分”整数）。
     *
     * @return array{
     *     pending: array{count:int,by_currency:array<string,int>},
     *     reimbursed: array{count:int,by_currency:array<string,int>},
     *     current_month: array{count:int,by_currency:array<string,int>,month:string},
     *     oldest_pending_date: ?string
     * }
     */
    public function overview(int $userId, ?string $today = null): array
    {
        $this->assertUserId($userId);
        $today = $today ?? Support::nowLocal('Y-m-d');
        if (!$this->isValidDate($today)) {
            throw new HttpException('日期无效，请使用真实日期（YYYY-MM-DD）。', 422);
        }
        $month = substr($today, 0, 7);

        $pending = ['count' => 0, 'by_currency' => []];
        $reimbursed = ['count' => 0, 'by_currency' => []];
        $currentMonth = ['count' => 0, 'by_currency' => []];
        $oldestPendingDate = null;

        $statement = $this->execute(
            'SELECT r.status, r.currency_code, r.amount, r.expense_date
             FROM reimbursement_records r WHERE r.user_id = :user_id',
            ['user_id' => $userId]
        );
        foreach ($statement->fetchAll() as $row) {
            $currency = (string) $row['currency_code'];
            $cents = self::amountToCents((string) $row['amount']);
            $status = (string) $row['status'];
            $expenseDate = (string) $row['expense_date'];

            if ($status === 'pending') {
                $pending['count']++;
                $pending['by_currency'][$currency] = ($pending['by_currency'][$currency] ?? 0) + $cents;
                if ($oldestPendingDate === null || $expenseDate < $oldestPendingDate) {
                    $oldestPendingDate = $expenseDate;
                }
            } elseif ($status === 'reimbursed') {
                $reimbursed['count']++;
                $reimbursed['by_currency'][$currency] = ($reimbursed['by_currency'][$currency] ?? 0) + $cents;
            }

            // 本月垫付：按发生日期落在当前自然月，不论状态。
            if (str_starts_with($expenseDate, $month . '-')) {
                $currentMonth['count']++;
                $currentMonth['by_currency'][$currency] = ($currentMonth['by_currency'][$currency] ?? 0) + $cents;
            }
        }

        ksort($pending['by_currency']);
        ksort($reimbursed['by_currency']);
        ksort($currentMonth['by_currency']);
        $currentMonth['month'] = $month;

        return [
            'pending' => $pending,
            'reimbursed' => $reimbursed,
            'current_month' => $currentMonth,
            'oldest_pending_date' => $oldestPendingDate,
        ];
    }

    /**
     * 导出数据：与 page 同筛选、不分页（仅本人）。
     *
     * @param array<string, mixed> $query
     * @return array{
     *     records: list<array<string, mixed>>,
     *     filters: array{month:string,status:string,category:string,project_id:?int,q:string},
     *     total: int,
     *     filtered: array{count:int,by_currency:array<string,int>}
     * }
     */
    public function exportData(int $userId, array $query): array
    {
        $this->assertUserId($userId);
        $built = $this->buildQuery($userId, $query);
        $records = $this->selectRecords($built, null, 0);
        $filtered = $this->summarise($built['where'], $built['params']);

        return [
            'records' => $records,
            'filters' => $built['filters'],
            'total' => $filtered['count'],
            'filtered' => $filtered,
        ];
    }

    /**
     * 把金额字符串精确换算为“分”整数（不使用浮点运算）。
     * 支持负数与超过两位的数据库小数字符串（截断到分）。
     */
    public static function amountToCents(string $amount): int
    {
        $amount = trim($amount);
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $amount, $matches) !== 1) {
            throw new \InvalidArgumentException('Invalid monetary amount.');
        }
        $negative = $matches[1] === '-';
        $whole = $matches[2];
        $fraction = isset($matches[3]) ? substr($matches[3], 0, 2) : '';
        $fraction = str_pad($fraction, 2, '0');
        $cents = ((int) $whole) * 100 + (int) $fraction;

        return $negative ? -$cents : $cents;
    }

    /** 把“分”整数格式化为两位小数的金额字符串。 */
    public static function formatCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return $sign . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------ 查询构建

    /**
     * @param array<string, mixed> $query
     * @return array{
     *     where: string,
     *     params: array<string, string|int>,
     *     status_where: string,
     *     status_params: array<string, string|int>,
     *     filters: array{month:string,status:string,category:string,project_id:?int,q:string},
     *     order: string
     * }
     */
    private function buildQuery(int $userId, array $query): array
    {
        $month = $this->normalizeMonthFilter($query['month'] ?? null);
        $status = $this->normalizeStatusFilter($query['status'] ?? null);
        $category = $this->normalizeCategoryFilter($query['category'] ?? null);
        $projectId = $this->normalizeProjectFilter($query['project_id'] ?? null);
        if ($projectId !== null && !Support::hasPermission($this->db, 'view_projects')) {
            // 无项目查看权限时忽略项目筛选（不解析项目，也不泄露项目维度）。
            $projectId = null;
        }
        $keyword = $this->normalizeSearchFilter($query['q'] ?? null);

        $baseWhere = ['r.user_id = :user_id'];
        $baseParams = ['user_id' => $userId];

        if ($month !== '') {
            [$year, $monthNumber] = array_map('intval', explode('-', $month));
            $monthEnd = $monthNumber === 12
                ? sprintf('%04d-01-01', $year + 1)
                : sprintf('%04d-%02d-01', $year, $monthNumber + 1);
            $baseWhere[] = 'r.expense_date >= :month_start AND r.expense_date < :month_end';
            $baseParams['month_start'] = $month . '-01';
            $baseParams['month_end'] = $monthEnd;
        }
        if ($category !== '') {
            $baseWhere[] = 'r.category = :category';
            $baseParams['category'] = $category;
        }
        if ($projectId !== null) {
            $baseWhere[] = 'r.project_id = :project_id';
            $baseParams['project_id'] = $projectId;
        }
        if ($keyword !== '') {
            $pattern = '%' . $this->escapeLike($keyword) . '%';
            // 三个独立占位符：MySQL 原生预处理不允许重复命名占位符。
            $baseWhere[] = "(LOWER(r.purpose) LIKE LOWER(:q_purpose) ESCAPE '!'"
                . " OR LOWER(COALESCE(r.merchant, '')) LIKE LOWER(:q_merchant) ESCAPE '!'"
                . " OR LOWER(COALESCE(r.note, '')) LIKE LOWER(:q_note) ESCAPE '!')";
            $baseParams['q_purpose'] = $pattern;
            $baseParams['q_merchant'] = $pattern;
            $baseParams['q_note'] = $pattern;
        }

        $where = $baseWhere;
        $params = $baseParams;
        if ($status !== 'all') {
            $where[] = 'r.status = :status';
            $params['status'] = $status;
        }

        return [
            'where' => implode(' AND ', $where),
            'params' => $params,
            'status_where' => implode(' AND ', $baseWhere),
            'status_params' => $baseParams,
            'filters' => [
                'month' => $month,
                'status' => $status,
                'category' => $category,
                'project_id' => $projectId,
                'q' => $keyword,
            ],
            'order' => $status === 'pending'
                ? 'r.expense_date ASC, r.record_id ASC'
                : 'r.expense_date DESC, r.record_id DESC',
        ];
    }

    /**
     * @param array{where:string,params:array<string,string|int>,order:string} $built
     * @return list<array<string, mixed>>
     */
    private function selectRecords(array $built, ?int $limit, int $offset): array
    {
        $sql = 'SELECT ' . self::RECORD_FIELDS . ','
            . ' (SELECT COUNT(*) FROM reimbursement_receipts rc WHERE rc.record_id = r.record_id) AS receipt_count'
            . ' FROM reimbursement_records r WHERE ' . $built['where']
            . ' ORDER BY ' . $built['order'];
        $params = $built['params'];
        if ($limit !== null) {
            $sql .= ' LIMIT :limit OFFSET :offset';
            $params['limit'] = $limit;
            $params['offset'] = $offset;
        }
        $records = [];
        foreach ($this->execute($sql, $params)->fetchAll() as $row) {
            $records[] = $this->publicRecord($row);
        }

        return $records;
    }

    /**
     * 状态页签计数：按除 status 外的筛选条件计算。
     *
     * @param array{status_where:string,status_params:array<string,string|int>} $built
     * @return array{all:int,pending:int,reimbursed:int}
     */
    private function statusCounts(array $built): array
    {
        $counts = ['all' => 0, 'pending' => 0, 'reimbursed' => 0];
        $statement = $this->execute(
            'SELECT r.status, COUNT(*) AS total FROM reimbursement_records r WHERE '
                . $built['status_where'] . ' GROUP BY r.status',
            $built['status_params']
        );
        foreach ($statement->fetchAll() as $row) {
            $status = (string) $row['status'];
            if (!array_key_exists($status, self::STATUSES)) {
                continue;
            }
            $total = (int) $row['total'];
            $counts[$status] += $total;
            $counts['all'] += $total;
        }

        return $counts;
    }

    /**
     * 按币种汇总金额（分）与笔数；金额在 PHP 中按分累加，避免数据库浮点求和误差。
     *
     * @param array<string, string|int> $params
     * @return array{count:int,by_currency:array<string,int>}
     */
    private function summarise(string $where, array $params): array
    {
        $statement = $this->execute(
            'SELECT r.currency_code, r.amount FROM reimbursement_records r WHERE ' . $where,
            $params
        );
        $count = 0;
        $byCurrency = [];
        foreach ($statement->fetchAll() as $row) {
            $count++;
            $currency = (string) $row['currency_code'];
            $byCurrency[$currency] = ($byCurrency[$currency] ?? 0)
                + self::amountToCents((string) $row['amount']);
        }
        ksort($byCurrency);

        return ['count' => $count, 'by_currency' => $byCurrency];
    }

    // ------------------------------------------------------------------ 记录读取

    /**
     * @return array<string, mixed>|null
     */
    private function fetchOwned(int $userId, int $recordId, bool $forUpdate = false): ?array
    {
        if ($userId < 1 || $recordId < 1) {
            return null;
        }
        $statement = $this->execute(
            'SELECT ' . self::RECORD_FIELDS . ','
                . ' (SELECT COUNT(*) FROM reimbursement_receipts rc WHERE rc.record_id = r.record_id) AS receipt_count'
                . ' FROM reimbursement_records r'
                . ' WHERE r.record_id = :record_id AND r.user_id = :user_id'
                . ($forUpdate ? $this->forUpdateSql() : ''),
            ['record_id' => $recordId, 'user_id' => $userId]
        );
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByRequestToken(int $userId, string $requestToken): ?array
    {
        // 不加 FOR UPDATE：不存在键上的间隙锁与随后 INSERT 容易互相死锁；
        // 唯一索引负责并发去重，冲突后回滚重查再按“同输入复用 / 不同输入 409”处理。
        $statement = $this->execute(
            'SELECT ' . self::RECORD_FIELDS . ' FROM reimbursement_records r'
                . ' WHERE r.user_id = :user_id AND r.request_token = :request_token',
            ['user_id' => $userId, 'request_token' => $requestToken]
        );
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * 对外记录形状（不含 request_token；金额统一为两位小数字符串）。
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRecord(array $row): array
    {
        return [
            'record_id' => (int) $row['record_id'],
            'user_id' => (int) $row['user_id'],
            'project_id' => $this->nullableInt($row['project_id'] ?? null),
            'expense_date' => (string) $row['expense_date'],
            'category' => (string) $row['category'],
            'amount' => self::formatCents(self::amountToCents((string) $row['amount'])),
            'currency_code' => (string) $row['currency_code'],
            'purpose' => (string) $row['purpose'],
            'merchant' => $this->nullableString($row['merchant'] ?? null),
            'note' => $this->nullableString($row['note'] ?? null),
            'status' => (string) $row['status'],
            'reimbursed_date' => $this->nullableString($row['reimbursed_date'] ?? null),
            'reimbursement_ref' => $this->nullableString($row['reimbursement_ref'] ?? null),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'receipt_count' => (int) ($row['receipt_count'] ?? 0),
        ];
    }

    /**
     * 比较已有记录与本次归一化输入是否完全一致（含项目）。
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     */
    private function sameInput(array $row, array $fields): bool
    {
        return (string) $row['expense_date'] === $fields['expense_date']
            && (string) $row['category'] === $fields['category']
            && self::formatCents(self::amountToCents((string) $row['amount'])) === $fields['amount']
            && (string) $row['currency_code'] === $fields['currency_code']
            && (string) $row['purpose'] === $fields['purpose']
            && $this->nullableString($row['merchant'] ?? null) === $fields['merchant']
            && $this->nullableString($row['note'] ?? null) === $fields['note']
            && $this->nullableInt($row['project_id'] ?? null) === $fields['project_id'];
    }

    // ------------------------------------------------------------------ 输入归一化与校验

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     expense_date:string,category:string,amount:string,currency_code:string,
     *     purpose:string,merchant:?string,note:?string
     * }
     */
    private function normalizeRecordInput(array $input): array
    {
        return [
            'expense_date' => $this->normalizeDate($input['expense_date'] ?? null, '发生日期'),
            'category' => $this->normalizeCategory($input['category'] ?? null),
            'amount' => $this->normalizeAmount($input['amount'] ?? null),
            'currency_code' => $this->normalizeCurrency($input['currency_code'] ?? null),
            'purpose' => $this->normalizePurpose($input['purpose'] ?? null),
            'merchant' => $this->normalizeOptionalText($input['merchant'] ?? null, 120, '商户/收款方'),
            'note' => $this->normalizeOptionalText($input['note'] ?? null, 1000, '备注'),
        ];
    }

    private function normalizeRequestToken(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[0-9a-f]{32}$/', $value) !== 1) {
            throw new HttpException('表单校验令牌无效，请刷新页面后重新提交。', 422);
        }

        return $value;
    }

    private function normalizeDate(mixed $value, string $label): string
    {
        if (!is_string($value)) {
            throw new HttpException($label . '格式无效，请使用真实日期（YYYY-MM-DD）。', 422);
        }
        $value = trim($value);
        if (!$this->isValidDate($value)) {
            throw new HttpException($label . '格式无效，请使用真实日期（YYYY-MM-DD）。', 422);
        }

        return $value;
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function normalizeCategory(mixed $value): string
    {
        if (!is_string($value)) {
            throw new HttpException('报销类别无效。', 422);
        }
        $value = trim($value);
        if (!array_key_exists($value, self::CATEGORIES)) {
            throw new HttpException('报销类别无效。', 422);
        }

        return $value;
    }

    /**
     * 金额校验：只接受最多两位小数的正数，不使用浮点判断字符串输入。
     */
    private function normalizeAmount(mixed $value): string
    {
        if (is_int($value)) {
            $raw = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                throw new HttpException('金额格式无效；请输入最多两位小数的正数金额。', 422);
            }
            $raw = (string) $value;
        } elseif (is_string($value)) {
            $raw = trim($value);
        } else {
            throw new HttpException('金额格式无效；请输入最多两位小数的正数金额。', 422);
        }

        // 拒绝 0、负数、三位小数、NaN、科学计数法、逗号、空白等；整数位最多 12 位，`
        // 避免超长数字转整数时溢出成 float 导致 500（超过上限时再统一返回 422）。
        if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $raw) !== 1) {
            throw new HttpException('金额格式无效；请输入最多两位小数的正数金额。', 422);
        }
        $cents = self::amountToCents($raw);
        if ($cents <= 0) {
            throw new HttpException('金额必须大于 0。', 422);
        }
        if ($cents > self::MAX_AMOUNT_CENTS) {
            throw new HttpException('金额不能超过 999999999.99。', 422);
        }

        return self::formatCents($cents);
    }

    private function normalizeCurrency(mixed $value): string
    {
        if ($value === null) {
            return 'CNY';
        }
        if (!is_string($value)) {
            throw new HttpException('币种代码无效。', 422);
        }
        $value = trim($value);
        if ($value === '') {
            return 'CNY';
        }
        // 规范要求三位大写字母；小写/混合大小写不接受（不静默改写客户端提交值）。
        if (preg_match('/^[A-Z]{3}$/', $value) !== 1 || !CurrencyCatalog::supports($value)) {
            throw new HttpException('币种代码无效；请选择三位大写 ISO 4217 币种代码。', 422);
        }

        return $value;
    }

    private function normalizePurpose(mixed $value): string
    {
        if (!is_string($value)) {
            throw new HttpException('事由必填，且不能超过 200 个字符。', 422);
        }
        $value = trim($value);
        $length = mb_strlen($value, 'UTF-8');
        if ($length < 1 || $length > 200) {
            throw new HttpException('事由必填，且不能超过 200 个字符。', 422);
        }

        return $value;
    }

    private function normalizeOptionalText(mixed $value, int $maxLength, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new HttpException($label . '格式无效。', 422);
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new HttpException($label . '不能超过 ' . $maxLength . ' 个字符。', 422);
        }

        return $value;
    }

    /**
     * @return array{provided:bool,id:?int}
     */
    private function parseProjectInput(mixed $value): array
    {
        if ($value === null) {
            return ['provided' => false, 'id' => null];
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return ['provided' => false, 'id' => null];
            }
        }
        $id = $this->positiveInt($value);
        if ($id === null) {
            throw new HttpException('项目编号无效。', 422);
        }

        return ['provided' => true, 'id' => $id];
    }

    /**
     * 项目关联校验：必须是正整数、调用者有 view_projects、目录契约能解析该项目。
     */
    private function validateProjectAssociation(int $projectId): int
    {
        if (!Support::hasPermission($this->db, 'view_projects')) {
            throw new HttpException('您没有权限关联项目。', 403);
        }
        if ($this->projects === null) {
            throw new HttpException('当前无法关联项目，请稍后重试。', 422);
        }
        try {
            $project = $this->projects->requireProject($projectId);
        } catch (HttpException $exception) {
            if ($exception->statusCode === 404 || $exception->statusCode === 422) {
                throw new HttpException('所选项目不存在或不可用。', 422);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            error_log('Unable to resolve reimbursement project ' . $projectId . ': ' . get_class($exception));
            throw new HttpException('当前无法关联项目，请稍后重试。', 422);
        }
        $resolved = (int) ($project['project_id'] ?? 0);
        if ($resolved !== $projectId) {
            throw new HttpException('所选项目不存在或不可用。', 422);
        }

        return $resolved;
    }

    private function normalizeMonthFilter(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new HttpException('月份筛选无效，请使用 YYYY-MM。', 422);
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) !== 1) {
            throw new HttpException('月份筛选无效，请使用 YYYY-MM。', 422);
        }

        return $value;
    }

    private function normalizeStatusFilter(mixed $value): string
    {
        if ($value === null) {
            return 'all';
        }
        if (!is_string($value)) {
            throw new HttpException('状态筛选无效。', 422);
        }
        $value = trim($value);
        if ($value === '') {
            return 'all';
        }
        if (!in_array($value, ['all', 'pending', 'reimbursed'], true)) {
            throw new HttpException('状态筛选无效。', 422);
        }

        return $value;
    }

    private function normalizeCategoryFilter(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new HttpException('类别筛选无效。', 422);
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (!array_key_exists($value, self::CATEGORIES)) {
            throw new HttpException('类别筛选无效。', 422);
        }

        return $value;
    }

    private function normalizeProjectFilter(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
        }
        $id = $this->positiveInt($value);
        if ($id === null) {
            throw new HttpException('项目筛选无效。', 422);
        }

        return $id;
    }

    private function normalizeSearchFilter(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new HttpException('关键字筛选无效。', 422);
        }

        $value = trim($value);
        if (mb_strlen($value, 'UTF-8') > 100) {
            throw new HttpException('关键字过长，最多 100 个字符。', 422);
        }

        return $value;
    }

    private function normalizeOffset(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (is_int($value)) {
            return $value >= 0 ? $value : 0;
        }
        if (!is_string($value)) {
            return 0;
        }
        $value = trim($value);
        if ($value === '' || preg_match('/^\d+$/', $value) !== 1 || strlen($value) > 18) {
            return 0;
        }

        return (int) $value;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    // ------------------------------------------------------------------ 数据库与通用工具

    /**
     * 执行预处理语句并显式绑定类型（MySQL 原生预处理下 LIMIT/整数参数需要整数绑定）。
     *
     * @param array<string, string|int|null> $params
     */
    private function execute(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $key = ':' . ltrim((string) $name, ':');
            if ($value === null) {
                $statement->bindValue($key, null, PDO::PARAM_NULL);
            } elseif (is_int($value)) {
                $statement->bindValue($key, $value, PDO::PARAM_INT);
            } else {
                $statement->bindValue($key, (string) $value, PDO::PARAM_STR);
            }
        }
        $statement->execute();

        return $statement;
    }

    private function driver(): string
    {
        return (string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** SQLite 不支持 SELECT ... FOR UPDATE；仅在 MySQL 使用行锁。 */
    private function forUpdateSql(): string
    {
        return $this->driver() === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function isUniqueViolation(PDOException $exception): bool
    {
        $driver = $this->driver();
        $code = (int) ($exception->errorInfo[1] ?? 0);
        if ($driver === 'mysql') {
            return $code === 1062;
        }
        if ($driver === 'sqlite') {
            return $code === 19
                || stripos($exception->getMessage(), 'UNIQUE constraint failed') !== false;
        }

        return (string) $exception->getCode() === '23000';
    }

    private function safeRollback(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    private function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * 让 updated_at 严格变化：同一秒内的再次更新也至少推进 1 秒，保证幂等覆盖可观察。
     */
    private function nextTimestamp(?string $existing): string
    {
        $now = $this->nowUtc();
        if ($existing !== null && $existing !== '' && $now <= $existing) {
            $timestamp = strtotime($existing . ' UTC');
            if ($timestamp !== false) {
                return gmdate('Y-m-d H:i:s', $timestamp + 1);
            }
        }

        return $now;
    }

    private function assertUserId(int $userId): void
    {
        if ($userId < 1) {
            throw new HttpException('登录状态无效，请重新登录。', 403);
        }
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 ? $value : null;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : $id;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = (string) $value;

        return $value === '' ? null : $value;
    }
}
