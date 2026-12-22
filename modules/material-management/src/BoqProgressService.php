<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

use DateTimeImmutable;
use PDO;
use ProjectO\HttpException;

/**
 * 清单完成进度（进度驱动器）服务。
 *
 * 定位契约（与工程消项彻底分离，改动前请先读这段）：
 * 1. 本服务只读写 Tender_Boq_Progress，绝不读取 project_closeout_* 参与任何完成度计算。
 * 2. 工程消项也不得读取本表改写自身进度。两边的百分比容许不一致，那是口径差异，不是数据错误，
 *    任何“自动对齐”都是错的。
 * 3. 计划日期两边各自独立：清单侧计划只服务形象进度目标线，消项侧计划只服务现场排期，不做联动。
 * 4. 唯一交汇处是页面上的只读“消项摘要”列，只展示不参与计算。
 *
 * 进度事实只存当前值，不留历史快照：历史由导出的 xlsx / json 承担，导入只回写进度与计划，
 * 绝不覆盖清单字段（编码、名称、数量、单价以库为准）。
 */
final class BoqProgressService
{
    /** 未分组条目的显示名，与招标清单页保持一致。 */
    public const UNGROUPED_LABEL = '未分组';

    /** 滞后判定阈值：实际低于目标 10 个百分点即标滞后。 */
    private const LAG_THRESHOLD = 10.0;

    public function __construct(
        private readonly PDO $db,
        private readonly TenderBoqService $boq
    ) {
    }

    /**
     * 补齐清单项的进度行（幂等）。页面打开、导入、手工新增都会调它。
     *
     * @return int 实际新增的行数
     */
    public function ensureRows(int $projectId): int
    {
        // 生产库是 MySQL（INSERT IGNORE）；测试用 sqlite 走 INSERT OR IGNORE。二者语义相同。
        $sql = $this->isSqlite()
            ? 'INSERT OR IGNORE INTO Tender_Boq_Progress (project_id, boq_item_id)
               SELECT project_id, boq_item_id FROM Tender_Boq_Items WHERE project_id = :project_id'
            : 'INSERT IGNORE INTO Tender_Boq_Progress (project_id, boq_item_id)
               SELECT project_id, boq_item_id FROM Tender_Boq_Items WHERE project_id = :project_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['project_id' => $projectId]);

        return (int) $stmt->rowCount();
    }

    /**
     * 驱动器看板数据：专业 → 分组 → 条目，三层各带统计。
     *
     * 统计口径写死在这里，页面不再算第二套：
     * - 金额加权 = Σ(完成度×合价) / Σ合价，用于报进度与请款。
     * - 按项完成度 = Σ完成度 / 条目数，每项权重恒为 1（一项就是一），用于施工参考；
     *   不按数量、也不按单位分桶 —— 按数量加权会让大数量条目吞掉整组成绩，是错的。
     * - 两个口径并列展示，差值属口径差异，不做任何对齐。
     *
     * @return array<string,mixed>
     */
    public function board(int $projectId, string $disciplineCode = '', string $search = ''): array
    {
        $this->ensureRows($projectId);

        $rows = $this->loadRows($projectId);
        $today = $this->today();

        foreach ($rows as &$row) {
            $row = $this->decorateRow($row, $today);
        }
        unset($row);

        $closeout = $this->closeoutSummary($projectId);

        // 头部统计始终针对全项目，不受筛选影响——筛选只改“看到哪些”，不改“项目完成多少”。
        $overall = $this->stats($rows);

        $needle = $this->normaliseSearch($search);
        $visible = $rows;
        if ($disciplineCode !== '') {
            $visible = array_values(array_filter(
                $visible,
                static fn (array $row): bool => (string) $row['discipline_code'] === $disciplineCode
            ));
        }
        if ($needle !== '') {
            $visible = array_values(array_filter(
                $visible,
                fn (array $row): bool => $this->rowMatches($row, $needle)
            ));
        }

        $disciplines = $this->buildTree($visible);

        foreach ($disciplines as &$discipline) {
            foreach ($discipline['groups'] as &$group) {
                $group['closeout'] = ['done' => 0, 'total' => 0];
                foreach ($group['rows'] as $groupRow) {
                    $summary = $closeout[$groupRow['boq_item_id']] ?? null;
                    if ($summary !== null) {
                        $group['closeout']['done'] += (int) $summary['done'];
                        $group['closeout']['total'] += (int) $summary['total'];
                    }
                }
            }
            unset($group);
        }
        unset($discipline);

        return [
            'overall' => $overall,
            'disciplines' => $disciplines,
            'visibleCount' => count($visible),
            'totalCount' => count($rows),
            'today' => $today,
        ];
    }

    /**
     * 全项目口径（驾驶舱与页面顶部共用同一套算法）。
     *
     * @return array<string,mixed>
     */
    public function overall(int $projectId): array
    {
        $this->ensureRows($projectId);
        $rows = $this->loadRows($projectId);
        $today = $this->today();
        foreach ($rows as &$row) {
            $row = $this->decorateRow($row, $today);
        }
        unset($row);

        return $this->stats($rows);
    }

    /** 单条进度保存：只写完成度 / 计划 / 备注，不动清单字段。 */
    public function saveItem(int $projectId, int $boqItemId, array $data, int $userId): array
    {
        $this->requireItem($projectId, $boqItemId);
        $this->ensureRows($projectId);

        $percent = $this->normalisePercent($data['percent'] ?? null);
        $start = $this->normaliseDate($data['planned_start_date'] ?? null, '计划开始');
        $end = $this->normaliseDate($data['planned_end_date'] ?? null, '计划完成');
        $note = $this->normaliseNote($data['note'] ?? null);
        $this->assertPlanOrder($start, $end);

        $existing = $this->loadRow($projectId, $boqItemId);
        // 只提交完成度时（滑块拖动），保留原有计划日期与备注，避免一次拖动抹掉排期。
        if (!array_key_exists('planned_start_date', $data)) {
            $start = $existing['planned_start_date'] ?? null;
        }
        if (!array_key_exists('planned_end_date', $data)) {
            $end = $existing['planned_end_date'] ?? null;
        }
        if (!array_key_exists('note', $data)) {
            $note = $existing['note'] ?? null;
        }

        $sql = $this->isSqlite()
            ? 'INSERT INTO Tender_Boq_Progress
                (project_id, boq_item_id, percent, planned_start_date, planned_end_date, note, updated_by)
               VALUES (:project_id, :boq_item_id, :percent, :start, :end, :note, :updated_by)
               ON CONFLICT (boq_item_id) DO UPDATE SET
                percent = excluded.percent,
                planned_start_date = excluded.planned_start_date,
                planned_end_date = excluded.planned_end_date,
                note = excluded.note,
                updated_by = excluded.updated_by'
            : 'INSERT INTO Tender_Boq_Progress
                (project_id, boq_item_id, percent, planned_start_date, planned_end_date, note, updated_by)
               VALUES (:project_id, :boq_item_id, :percent, :start, :end, :note, :updated_by)
               ON DUPLICATE KEY UPDATE
                percent = VALUES(percent),
                planned_start_date = VALUES(planned_start_date),
                planned_end_date = VALUES(planned_end_date),
                note = VALUES(note),
                updated_by = VALUES(updated_by)';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'project_id' => $projectId,
            'boq_item_id' => $boqItemId,
            'percent' => $percent,
            'start' => $start,
            'end' => $end,
            'note' => $note,
            'updated_by' => $userId,
        ]);

        $row = $this->decorateRow($this->loadRow($projectId, $boqItemId) ?? [], $this->today());

        return [
            'boq_item_id' => $boqItemId,
            'percent' => (float) $row['percent'],
            'target' => $row['target'],
            'state' => $row['state'],
            'stateLabel' => $row['stateLabel'],
            'planned_start_date' => $row['planned_start_date'],
            'planned_end_date' => $row['planned_end_date'],
            'note' => $row['note'],
            'updated_at' => $row['updated_at'],
            'updated_by_name' => $row['updated_by_name'],
        ];
    }

    /**
     * 组级批量排期：按 group_path（必要时叠加专业）一次下发计划日期。
     *
     * @return int 受影响的条目数
     */
    public function planGroup(
        int $projectId,
        string $groupPath,
        string $disciplineCode,
        ?string $start,
        ?string $end,
        int $userId
    ): int {
        $start = $this->normaliseDate($start, '计划开始');
        $end = $this->normaliseDate($end, '计划完成');
        $this->assertPlanOrder($start, $end);
        if ($start === null && $end === null) {
            throw new HttpException('请至少填一个计划日期，或改用「清除排期」。', 422);
        }

        $this->ensureRows($projectId);
        $groupPath = trim($groupPath);

        // 用 IN 子查询而不是 UPDATE ... JOIN：MySQL 与 sqlite 都能跑，语义完全一致。
        $sql = 'UPDATE Tender_Boq_Progress
                   SET planned_start_date = :start,
                       planned_end_date = :end,
                       updated_by = :updated_by
                 WHERE project_id = :project_id
                   AND boq_item_id IN (SELECT boq_item_id FROM Tender_Boq_Items
                                        WHERE project_id = :project_id_for_scope';
        $params = [
            'start' => $start,
            'end' => $end,
            'updated_by' => $userId,
            'project_id' => $projectId,
            'project_id_for_scope' => $projectId,
        ];
        if ($groupPath === '') {
            $sql .= ' AND (group_path IS NULL OR group_path = \'\')';
        } else {
            $sql .= ' AND group_path = :group_path';
            $params['group_path'] = $groupPath;
        }
        if ($disciplineCode !== '') {
            $sql .= ' AND discipline_code = :discipline_code';
            $params['discipline_code'] = $disciplineCode;
        }
        $sql .= ')';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->rowCount();
    }

    /** 清除整组排期（计划日期置空），完成度与备注不动。 */
    public function clearGroupPlan(int $projectId, string $groupPath, string $disciplineCode, int $userId): int
    {
        $this->ensureRows($projectId);
        $groupPath = trim($groupPath);

        $sql = 'UPDATE Tender_Boq_Progress
                   SET planned_start_date = NULL,
                       planned_end_date = NULL,
                       updated_by = :updated_by
                 WHERE project_id = :project_id
                   AND boq_item_id IN (SELECT boq_item_id FROM Tender_Boq_Items
                                        WHERE project_id = :project_id_for_scope';
        $params = [
            'updated_by' => $userId,
            'project_id' => $projectId,
            'project_id_for_scope' => $projectId,
        ];
        if ($groupPath === '') {
            $sql .= ' AND (group_path IS NULL OR group_path = \'\')';
        } else {
            $sql .= ' AND group_path = :group_path';
            $params['group_path'] = $groupPath;
        }
        if ($disciplineCode !== '') {
            $sql .= ' AND discipline_code = :discipline_code';
            $params['discipline_code'] = $disciplineCode;
        }
        $sql .= ')';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->rowCount();
    }

    /** 清空本项目全部进度（完成度归零、计划与备注清空）。调用方负责二次确认与审计。 */
    public function resetProject(int $projectId, int $userId): int
    {
        $this->ensureRows($projectId);
        $stmt = $this->db->prepare(
            'UPDATE Tender_Boq_Progress
                SET percent = 0, planned_start_date = NULL, planned_end_date = NULL,
                    note = NULL, updated_by = :updated_by
              WHERE project_id = :project_id'
        );
        $stmt->execute(['updated_by' => $userId, 'project_id' => $projectId]);

        return (int) $stmt->rowCount();
    }

    /**
     * 备份载荷：自包含，脱离数据库也能读懂当时的量价背景。
     * 导入端只认 percent / planned_* / note / item_code，其余字段仅用于人工核对。
     *
     * @return array<string,mixed>
     */
    public function backup(int $projectId, string $projectName): array
    {
        $rows = $this->loadRows($projectId);
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'boq_item_id' => (int) $row['boq_item_id'],
                'item_code' => (string) $row['item_code'],
                'item_name' => (string) $row['item_name'],
                'discipline_code' => (string) $row['discipline_code'],
                'group_path' => $row['group_path'],
                'unit' => (string) $row['unit'],
                'quantity' => (float) $row['quantity'],
                'unit_price' => (float) $row['unit_price'],
                'amount' => round((float) $row['quantity'] * (float) $row['unit_price'], 2),
                'percent' => (float) $row['percent'],
                'planned_start_date' => $row['planned_start_date'],
                'planned_end_date' => $row['planned_end_date'],
                'note' => $row['note'],
            ];
        }

        return [
            'format' => 'project_o.boq_progress.backup',
            'version' => 1,
            'project_id' => $projectId,
            'project_name' => $projectName,
            'exported_at' => date('c'),
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * 从备份恢复：只回写进度与计划，清单字段一律以库为准。
     * 匹配优先用 boq_item_id，其次 item_code；库里没有的条目跳过并计数。
     *
     * @param array<string,mixed> $payload 已解析的备份 JSON
     * @return array{updated:int, matched:int, skipped:int, missing:int}
     */
    public function restore(int $projectId, array $payload, int $userId): array
    {
        $items = $payload['items'] ?? null;
        if (!is_array($items)) {
            throw new HttpException('备份文件缺少 items 列表，不是本功能的备份。', 422);
        }
        if (isset($payload['project_id']) && (int) $payload['project_id'] !== $projectId) {
            throw new HttpException('这份备份属于其他项目，不能在当前项目恢复。', 422);
        }

        $this->ensureRows($projectId);
        $byId = $this->loadRows($projectId);
        $idMap = [];
        $codeMap = [];
        foreach ($byId as $row) {
            $idMap[(int) $row['boq_item_id']] = true;
            $codeMap[(string) $row['item_code']] = (int) $row['boq_item_id'];
        }

        $updated = 0;
        $matched = 0;
        $skipped = 0;
        $missing = 0;

        $stmt = $this->db->prepare(
            'UPDATE Tender_Boq_Progress
                SET percent = :percent, planned_start_date = :start, planned_end_date = :end,
                    note = :note, updated_by = :updated_by
              WHERE project_id = :project_id AND boq_item_id = :boq_item_id'
        );

        $this->db->beginTransaction();
        try {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    $skipped++;
                    continue;
                }
                $itemId = (int) ($item['boq_item_id'] ?? 0);
                if ($itemId <= 0 || !isset($idMap[$itemId])) {
                    $code = trim((string) ($item['item_code'] ?? ''));
                    $itemId = $code !== '' ? ($codeMap[$code] ?? 0) : 0;
                }
                if ($itemId <= 0) {
                    $missing++;
                    continue;
                }
                try {
                    $percent = $this->normalisePercent($item['percent'] ?? null);
                    $start = $this->normaliseDate($item['planned_start_date'] ?? null, '计划开始');
                    $end = $this->normaliseDate($item['planned_end_date'] ?? null, '计划完成');
                    $this->assertPlanOrder($start, $end);
                    $note = $this->normaliseNote($item['note'] ?? null);
                } catch (HttpException $exception) {
                    $skipped++;
                    continue;
                }

                $matched++;
                $stmt->execute([
                    'percent' => $percent,
                    'start' => $start,
                    'end' => $end,
                    'note' => $note,
                    'updated_by' => $userId,
                    'project_id' => $projectId,
                    'boq_item_id' => $itemId,
                ]);
                $updated += (int) $stmt->rowCount();
            }
            $this->db->commit();
        } catch (\Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }

        return ['updated' => $updated, 'matched' => $matched, 'skipped' => $skipped, 'missing' => $missing];
    }

    /** 分组导出：一行一个「专业 + 分组」，金额加权与按项完成度并列。 */
    public function groupExportRows(int $projectId): array
    {
        $rows = $this->loadRows($projectId);
        $today = $this->today();
        foreach ($rows as &$row) {
            $row = $this->decorateRow($row, $today);
        }
        unset($row);

        $out = [];
        foreach ($this->buildTree($rows) as $discipline) {
            foreach ($discipline['groups'] as $group) {
                $stats = $group['stats'];
                $out[] = [
                    $discipline['name'],
                    $group['path'],
                    $stats['items'],
                    $stats['done'],
                    $stats['doing'],
                    $stats['todo'],
                    $stats['overdue'],
                    $stats['lagging'],
                    $stats['unplanned'],
                    $stats['avg'],
                    $stats['wavg'] ?? '',
                    round($stats['amount'], 2),
                    round($stats['doneAmount'], 2),
                    $stats['planStart'] ?? '',
                    $stats['planEnd'] ?? '',
                    $stats['target'] ?? '',
                ];
            }
        }

        return $out;
    }

    /**
     * 形象进度确认单（对外报进度用）：一行一个分组，形象进度只取金额加权百分比。
     *
     * 口径：金额加权 = Σ(完成度×合价) / Σ合价，即请款口径；按项完成度不进这张表，
     * 避免同一个分组出现两个百分比让甲方困惑。备注由统计事实拼成，不写主观判断。
     *
     * @return list<array{seq:int,name:string,unit:string,progress:string,note:string,percent:float,discipline:string}>
     */
    public function imageProgressRows(int $projectId): array
    {
        $rows = $this->loadRows($projectId);
        $today = $this->today();
        foreach ($rows as &$row) {
            $row = $this->decorateRow($row, $today);
        }
        unset($row);

        $out = [];
        $seq = 0;
        foreach ($this->buildTree($rows) as $discipline) {
            foreach ($discipline['groups'] as $group) {
                $stats = $group['stats'];
                $seq++;
                $percent = round((float) ($stats['wavg'] ?? 0), 1);

                $note = ['已完工 ' . (int) $stats['done'] . '/' . (int) $stats['items'] . ' 项'];
                if ((int) $stats['doing'] > 0) {
                    $note[] = '进行中 ' . (int) $stats['doing'] . ' 项';
                }
                if ((int) $stats['overdue'] > 0) {
                    $note[] = '逾期未开始 ' . (int) $stats['overdue'] . ' 项';
                }
                if ((int) $stats['lagging'] > 0) {
                    $note[] = '滞后 ' . (int) $stats['lagging'] . ' 项';
                }
                // 一分钱产值都没有的分组不写「0.00/…元」，备注留干净的完成数。
                if ((float) $stats['doneAmount'] > 0) {
                    $note[] = '产值 ' . number_format((float) $stats['doneAmount'], 2, '.', ',')
                        . '/' . number_format((float) $stats['amount'], 2, '.', ',') . ' 元';
                }
                if (($stats['planStart'] ?? null) !== null && ($stats['planEnd'] ?? null) !== null) {
                    $note[] = '计划 ' . $stats['planStart'] . '—' . $stats['planEnd'];
                }

                $out[] = [
                    'seq' => $seq,
                    'name' => (string) $group['path'],
                    'unit' => '项',
                    'progress' => '完成' . rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.') . '%',
                    'note' => implode('；', $note),
                    'percent' => $percent,
                    'discipline' => (string) $discipline['name'],
                ];
            }
        }

        return $out;
    }

    /**
     * 明细导出：一行一个清单项，带计划、目标与偏差。
     *
     * @return list<array<int|string,mixed>>
     */
    public function detailExportRows(int $projectId, string $disciplineCode = ''): array    {
        $rows = $this->loadRows($projectId);
        $today = $this->today();
        $out = [];
        foreach ($rows as $row) {
            if ($disciplineCode !== '' && (string) $row['discipline_code'] !== $disciplineCode) {
                continue;
            }
            $row = $this->decorateRow($row, $today);
            $deviation = $row['target'] === null ? null : round((float) $row['percent'] - (float) $row['target'], 1);
            $out[] = [
                (string) $row['discipline_name'],
                $row['group_path'] === null || $row['group_path'] === '' ? self::UNGROUPED_LABEL : (string) $row['group_path'],
                (int) $row['seq_no'],
                (string) $row['item_code'],
                (string) $row['item_name'],
                (string) ($row['work_desc'] ?? ''),
                (string) $row['unit'],
                (float) $row['quantity'],
                (float) $row['unit_price'],
                round((float) $row['amount'], 2),
                $row['planned_start_date'] ?? '',
                $row['planned_end_date'] ?? '',
                $row['target'] === null ? '' : $row['target'],
                (float) $row['percent'],
                $deviation === null ? '' : $deviation,
                $row['stateLabel'],
                (string) ($row['note'] ?? ''),
                (string) ($row['updated_by_name'] ?? ''),
                (string) ($row['updated_at'] ?? ''),
            ];
        }

        return $out;
    }

    // ===== 内部实现 =====

    /** @return list<array<string,mixed>> */
    private function loadRows(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.boq_item_id, i.discipline_code, i.group_path, i.seq_no, i.item_code,
                    i.item_name, i.work_desc, i.unit, i.quantity, i.unit_price, i.material_id,
                    d.discipline_name, d.display_order,
                    p.percent, p.planned_start_date, p.planned_end_date, p.note, p.updated_at,
                    u.display_name AS updated_by_name, u.username AS updated_by_username
               FROM Tender_Boq_Items i
               JOIN Disciplines d ON d.discipline_code = i.discipline_code
               LEFT JOIN Tender_Boq_Progress p ON p.boq_item_id = i.boq_item_id
               LEFT JOIN Users u ON u.user_id = p.updated_by
              WHERE i.project_id = :project_id
              ORDER BY d.display_order, i.seq_no, i.boq_item_id'
        );
        $stmt->execute(['project_id' => $projectId]);

        return $stmt->fetchAll();
    }

    /** @return array<string,mixed>|null */
    private function loadRow(int $projectId, int $boqItemId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT i.boq_item_id, i.discipline_code, i.group_path, i.seq_no, i.item_code,
                    i.item_name, i.work_desc, i.unit, i.quantity, i.unit_price, i.material_id,
                    d.discipline_name, d.display_order,
                    p.percent, p.planned_start_date, p.planned_end_date, p.note, p.updated_at,
                    u.display_name AS updated_by_name, u.username AS updated_by_username
               FROM Tender_Boq_Items i
               JOIN Disciplines d ON d.discipline_code = i.discipline_code
               LEFT JOIN Tender_Boq_Progress p ON p.boq_item_id = i.boq_item_id
               LEFT JOIN Users u ON u.user_id = p.updated_by
              WHERE i.project_id = :project_id AND i.boq_item_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $boqItemId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * 只读“消项摘要”数据：按清单项 → 父材料 → 消项记录数一遍已验收数。
     * 仅供页面展示，绝不参与本服务任何完成度计算。
     *
     * @return array<int,array{done:int,total:int}>
     */
    private function closeoutSummary(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.boq_item_id,
                    COUNT(ci.item_id) AS total,
                    COALESCE(SUM(CASE WHEN ci.status = 'closed' THEN 1 ELSE 0 END), 0) AS done
               FROM Tender_Boq_Items i
               JOIN project_closeout_items ci
                 ON ci.project_id = i.project_id AND ci.material_id = i.material_id
              WHERE i.project_id = :project_id AND i.material_id IS NOT NULL
              GROUP BY i.boq_item_id"
        );
        $stmt->execute(['project_id' => $projectId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['boq_item_id']] = [
                'done' => (int) $row['done'],
                'total' => (int) $row['total'],
            ];
        }

        return $out;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function decorateRow(array $row, string $today): array
    {
        $quantity = (float) $row['quantity'];
        $unitPrice = (float) $row['unit_price'];
        $row['amount'] = $quantity * $unitPrice;
        $row['percent'] = $row['percent'] === null ? 0.0 : (float) $row['percent'];
        $row['unit_canonical'] = $this->boq->unitCanonical((string) $row['unit']);
        $row['plan_start'] = $this->dateOrNull($row['planned_start_date'] ?? null);
        $row['plan_end'] = $this->dateOrNull($row['planned_end_date'] ?? null);
        $row['target'] = $this->targetOf($row['plan_start'], $row['plan_end'], $today);
        $row['state'] = $this->stateOf($row['percent'], $row['target'], $row['plan_start'], $row['plan_end'], $today);
        $row['stateLabel'] = $this->stateLabel($row['state']);
        $row['amount_earned'] = $row['amount'] * $row['percent'] / 100;

        return $row;
    }

    /**
     * 目标完成度：按计划起止线性插值到今天。没有完整计划即 null（页面显示“未排计划”）。
     */
    private function targetOf(?string $start, ?string $end, string $today): ?float
    {
        if ($start === null || $end === null) {
            return null;
        }
        if ($today < $start) {
            return 0.0;
        }
        if ($today >= $end) {
            return 100.0;
        }
        $startAt = new DateTimeImmutable($start);
        $endAt = new DateTimeImmutable($end);
        $total = $endAt->getTimestamp() - $startAt->getTimestamp();
        if ($total <= 0) {
            return 100.0;
        }
        $elapsed = (new DateTimeImmutable($today))->getTimestamp() - $startAt->getTimestamp();

        return round(max(0.0, min(100.0, $elapsed / $total * 100)), 1);
    }

    private function stateOf(float $percent, ?float $target, ?string $start, ?string $end, string $today): string
    {
        if ($percent >= 100) {
            return 'done';
        }
        if ($end !== null && $today > $end && $percent <= 0) {
            return 'overdue';
        }
        if ($target !== null && $percent < $target - self::LAG_THRESHOLD) {
            return 'lagging';
        }
        if ($percent > 0) {
            return 'doing';
        }

        return 'todo';
    }

    private function stateLabel(string $state): string
    {
        return match ($state) {
            'done' => '已完成',
            'doing' => '进行中',
            'lagging' => '滞后',
            'overdue' => '逾期未开始',
            default => '未开始',
        };
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function stats(array $rows): array
    {
        $count = count($rows);
        $sumPercent = 0.0;
        $amount = 0.0;
        $weightedAmount = 0.0;
        $doneAmount = 0.0;
        $done = $doing = $todo = $overdue = $lagging = $unplanned = 0;
        $planStart = null;
        $planEnd = null;
        $targetAmount = 0.0;
        $targetWeight = 0.0;

        foreach ($rows as $row) {
            $percent = (float) $row['percent'];
            $rowAmount = (float) $row['amount'];
            $sumPercent += $percent;
            $amount += $rowAmount;
            $weightedAmount += $percent * $rowAmount;

            if ($row['target'] === null) {
                $unplanned++;
            } else {
                $targetAmount += (float) $row['target'] * $rowAmount;
                $targetWeight += $rowAmount;
            }
            if ($row['plan_start'] !== null && ($planStart === null || $row['plan_start'] < $planStart)) {
                $planStart = $row['plan_start'];
            }
            if ($row['plan_end'] !== null && ($planEnd === null || $row['plan_end'] > $planEnd)) {
                $planEnd = $row['plan_end'];
            }

            switch ($row['state']) {
                case 'done':
                    $done++;
                    $doneAmount += $rowAmount;
                    break;
                case 'doing':
                    $doing++;
                    break;
                case 'lagging':
                    $doing++;
                    $lagging++;
                    break;
                case 'overdue':
                    $overdue++;
                    break;
                default:
                    $todo++;
            }
        }

        return [
            'items' => $count,
            // 按项口径（施工参考）：每一项权重恒为 1，完成度直接累加后除以项数。
            // 不按数量、也不按单位分桶 —— 一张 1000 m² 的墙面和 1 个灯具在施工意义上都是一"项"，
            // 用数量加权会让大数量条目吞掉整组成绩，反而是错的。金额口径单独算，见 wavg。
            'countWavg' => $count > 0 ? round($sumPercent / $count, 1) : 0.0,
            'avg' => $count > 0 ? round($sumPercent / $count, 1) : 0.0,
            'wavg' => $amount > 0 ? round($weightedAmount / $amount, 1) : null,
            'amount' => $amount,
            'doneAmount' => $doneAmount,
            'target' => $targetWeight > 0 ? round($targetAmount / $targetWeight, 1) : null,
            'done' => $done,
            'doing' => $doing,
            'todo' => $todo,
            'overdue' => $overdue,
            'lagging' => $lagging,
            'unplanned' => $unplanned,
            'planStart' => $planStart,
            'planEnd' => $planEnd,
        ];
    }

    /**
     * 建树：专业（按 display_order）→ 分组（按首次出现顺序）→ 条目（已按序号排好）。
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function buildTree(array $rows): array
    {
        $disciplines = [];
        foreach ($rows as $row) {
            $code = (string) $row['discipline_code'];
            if (!isset($disciplines[$code])) {
                $disciplines[$code] = [
                    'code' => $code,
                    'name' => (string) $row['discipline_name'],
                    'order' => (int) $row['display_order'],
                    'rows' => [],
                    'groups' => [],
                ];
            }
            $disciplines[$code]['rows'][] = $row;
        }

        $out = [];
        foreach ($disciplines as $discipline) {
            $grouped = [];
            foreach ($discipline['rows'] as $row) {
                $path = $row['group_path'] === null || $row['group_path'] === ''
                    ? self::UNGROUPED_LABEL
                    : (string) $row['group_path'];
                $grouped[$path] ??= ['path' => $path, 'rows' => []];
                $grouped[$path]['rows'][] = $row;
            }

            $groups = [];
            foreach ($grouped as $group) {
                $groups[] = [
                    'path' => $group['path'],
                    'segments' => $this->segmentLabel($group['path']),
                    'rows' => $group['rows'],
                    'stats' => $this->stats($group['rows']),
                ];
            }

            $out[] = [
                'code' => $discipline['code'],
                'name' => $discipline['name'],
                'order' => $discipline['order'],
                'stats' => $this->stats($discipline['rows']),
                'groups' => $groups,
            ];
        }

        return $out;
    }

    /**
     * 分组路径的可折叠族：两段路径（“三层 / 拆除工程”）的族取首段，
     * 单段带 “-” 的（“消防电系统-消防报警系统”）取 “-” 前部分。
     */
    private function segmentLabel(string $path): array
    {
        if ($path === self::UNGROUPED_LABEL) {
            return ['family' => '', 'leaf' => self::UNGROUPED_LABEL];
        }
        if (str_contains($path, ' / ')) {
            $segments = explode(' / ', $path);
            $leaf = (string) array_pop($segments);

            return ['family' => implode(' / ', $segments), 'leaf' => $leaf];
        }
        $position = strpos($path, '-');
        if ($position !== false && $position > 0) {
            return ['family' => substr($path, 0, $position), 'leaf' => substr($path, $position + 1)];
        }

        return ['family' => '', 'leaf' => $path];
    }

    /** @param array<string,mixed> $row */
    private function rowMatches(array $row, string $needle): bool
    {
        $haystack = mb_strtolower(implode(' ', [
            (string) $row['item_code'],
            (string) $row['item_name'],
            (string) ($row['work_desc'] ?? ''),
            (string) ($row['group_path'] ?? ''),
            (string) ($row['note'] ?? ''),
        ]), 'UTF-8');

        return str_contains($haystack, $needle);
    }

    private function normaliseSearch(string $search): string
    {
        return mb_strtolower(trim($search), 'UTF-8');
    }

    private function requireItem(int $projectId, int $boqItemId): void
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM Tender_Boq_Items WHERE project_id = :project_id AND boq_item_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $boqItemId]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException('清单项不存在或不属于当前项目。', 404);
        }
    }

    private function normalisePercent(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (!is_numeric($value)) {
            throw new HttpException('完成度必须是数字。', 422);
        }
        $percent = round((float) $value, 2);
        if ($percent < 0 || $percent > 100) {
            throw new HttpException('完成度必须在 0 到 100 之间。', 422);
        }

        return $percent;
    }

    private function normaliseDate(mixed $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new HttpException($label . '日期格式应为 YYYY-MM-DD。', 422);
        }

        return $value;
    }

    private function normaliseNote(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $note = trim((string) $value);

        return $note === '' ? null : mb_substr($note, 0, 255, 'UTF-8');
    }

    private function assertPlanOrder(?string $start, ?string $end): void
    {
        if ($start !== null && $end !== null && $start > $end) {
            throw new HttpException('计划开始不能晚于计划完成。', 422);
        }
    }

    private function dateOrNull(?string $value): ?string
    {
        return $value === null || $value === '' ? null : substr($value, 0, 10);
    }

    private function today(): string
    {
        return date('Y-m-d');
    }

    /** 只有少数语句需要按方言分叉（幂等插入、upsert）；其余 SQL 两边通用。 */
    private function isSqlite(): bool
    {
        try {
            return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        } catch (\Throwable $exception) {
            return false;
        }
    }
}
