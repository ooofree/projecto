<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

use PDO;
use ProjectO\HttpException;

/**
 * 甲方招标清单（BOQ）录入。
 *
 * 定位契约：
 * - 甲方清单是只读收入基线，只用于与 BOM 组价、实际成本对比，不参与任何成本计算。
 * - 金额权威只在清单父项；定额子行折叠进 work_desc 文本，不建子表。
 * - 合价不落库，由 数量 × 综合单价 现算，避免改量后总价失配。
 * - 单价口径：unit_price 一律是**不含税综合单价**（甲方清单原值，导入同时识别「综合单价」
 *   与「除税综合单价」两列表头）。税金不在清单口径内，因此清单合价与 BOM 不含税成本、
 *   实际不含税发生额天然同口径，可直接相减比较；清单侧不再做任何税务换算。
 * - 单位工程是计价与对比口径；专业（discipline）是横切分类，清单项为空即继承单位工程。
 */
final class TenderBoqService
{
    /** 表头关键字 => 内部字段。顺序即优先级，先匹配更具体的。 */
    private const HEADER_MAP = [
        '清单序号' => 'seq',
        '项目编码' => 'code',
        '项目名称' => 'name',
        '工作内容描述' => 'desc',
        '计量单位' => 'unit',
        '数量' => 'qty',
        '综合单价' => 'price',
        '除税综合单价' => 'price',
        '分组' => 'group',
        'group_path' => 'group',
        '备注' => 'remark',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * 解析原表导出的 CSV / 制表符文本（Excel 另存 CSV 或直接复制粘贴）。
     *
     * 支持两种输入：
     * - 原样导出（含定额子行、分页表头、分部标题行）→ 子行自动折叠进工作内容描述；
     * - 已折叠的干净清单（含“工作内容描述”列）→ 直接采用。
     *
     * @return array{items: list<array<string,mixed>>, skipped: int, issues: list<string>}
     */
    public function parse(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);
        $delimiter = $this->sniffDelimiter($text);

        $columns = null;
        $items = [];
        $skipped = 0;
        $issues = [];
        $groupStack = [];
        $current = null;

        foreach ($lines as $lineNo => $line) {
            if (trim($line) === '') {
                continue;
            }

            $cells = $this->splitLine($line, $delimiter);
            $cells = array_map(static fn ($v): string => trim((string) $v), $cells);
            $joined = implode('', $cells);

            // 表头行：记录列位。分页会重复出现，每次重新采样。
            if (str_contains($joined, '清单序号') && str_contains($joined, '项目编码')) {
                $columns = $this->mapHeader($cells);
                continue;
            }

            // 分页标记与表名行。
            if (str_starts_with($joined, '【表') || str_contains($joined, '综合单价计算表')
                || str_starts_with($joined, '工程名称：') || str_starts_with($joined, '单位（专业）工程名称：')) {
                continue;
            }

            if ($columns === null) {
                $columns = $this->defaultColumns();
            }

            $seq = $this->cell($cells, $columns['seq'] ?? null);
            $code = $this->cell($cells, $columns['code'] ?? null);
            $name = $this->cell($cells, $columns['name'] ?? null);

            // 合计/小计行不入库（小计属于分组聚合，不是清单行）。
            if (str_contains($seq, '小计') || str_contains($seq, '合计')
                || str_contains($name, '小计') || str_contains($name, '合计')) {
                $skipped++;
                continue;
            }

            // 分组标题行：序号与编码皆空，名称有值。
            if ($seq === '' && $code === '' && $name !== '') {
                $groupStack = $this->pushGroup($groupStack, $name);
                continue;
            }

            // 定额子行：序号为空、编码有值。
            if ($seq === '' && $code !== '') {
                if ($current === null) {
                    $issues[] = '第 ' . ($lineNo + 1) . ' 行的定额子行没有归属清单项，已跳过：' . $code;
                    $skipped++;
                    continue;
                }
                $component = $this->describeComponent(
                    $code,
                    $name,
                    $this->cell($cells, $columns['unit'] ?? null),
                    $this->cell($cells, $columns['qty'] ?? null),
                    $this->cell($cells, $columns['price'] ?? null)
                );
                if ($current['components'] === '') {
                    $current['components'] = $component;
                } else {
                    $current['components'] .= "\n" . $component;
                }
                // 回写到正在累积的那一项。
                $items[count($items) - 1] = $current;
                continue;
            }

            if ($seq === '' || $code === '') {
                $skipped++;
                continue;
            }

            if ($name === '') {
                $issues[] = '第 ' . ($lineNo + 1) . ' 行的清单项缺少项目名称，已跳过：' . $code;
                $skipped++;
                continue;
            }

            $quantity = $this->decimal($this->cell($cells, $columns['qty'] ?? null));
            $price = $this->decimal($this->cell($cells, $columns['price'] ?? null));
            if ($quantity === null || $price === null) {
                $issues[] = '清单 ' . $seq . '（' . $code . ' ' . $name . '）数量或综合单价为空，按 0 录入，需人工补录。';
            }

            // 显式「分组」列优先：填了就覆盖标题行继承值，并成为后续空行的继承值。
            $rowGroup = $this->normaliseGroupPath($this->cell($cells, $columns['group'] ?? null));
            if ($rowGroup !== []) {
                $groupStack = $rowGroup;
            }

            $current = [
                'seq_no' => (int) preg_replace('/\D+/', '', $seq),
                'item_code' => $code,
                'item_name' => $name,
                'work_desc_col' => $this->cell($cells, $columns['desc'] ?? null),
                'components' => '',
                'unit' => $this->cell($cells, $columns['unit'] ?? null) ?: '项',
                'quantity' => $quantity ?? '0',
                'unit_price' => $price ?? '0',
                'remark' => $this->cell($cells, $columns['remark'] ?? null) ?: null,
                'group_path' => $groupStack === [] ? null : implode(' / ', $groupStack),
                'source_row' => $lineNo + 1,
            ];
            $items[] = $current;
        }

        $normalised = [];
        foreach ($items as $item) {
            $desc = $item['components'] !== '' ? $item['components'] : $item['work_desc_col'];
            unset($item['components'], $item['work_desc_col']);
            $item['work_desc'] = $desc === '' ? null : $desc;
            $normalised[] = $item;
        }

        return ['items' => $normalised, 'skipped' => $skipped, 'issues' => $issues];
    }

    /**
     * 导入到指定专业。按 (project_id, item_code) 幂等：重复导入只更新，不产生重复行。
     *
     * 专业就是清单的分类口径——每个专业的综合单价计算表对应一份清单，
     * 清单序号在该专业内唯一。不再引入“单位工程”中间层。
     *
     * @return array{inserted: int, updated: int, skipped: int, issues: list<string>}
     */
    public function import(int $projectId, string $disciplineCode, string $text, ?string $batch = null): array
    {
        $this->requireDiscipline($disciplineCode);
        $parsed = $this->parse($text);
        if ($parsed['items'] === []) {
            throw new HttpException('未识别到任何清单项，请确认表格包含“清单序号、项目编码、项目名称”表头。', 422);
        }

        $batch ??= 'manual-' . date('YmdHis');
        $inserted = 0;
        $updated = 0;

        $this->db->beginTransaction();
        try {
            foreach ($parsed['items'] as $item) {
                $existing = $this->findItemId($projectId, $item['item_code']);
                if ($existing === null) {
                    $stmt = $this->db->prepare(
                        'INSERT INTO Tender_Boq_Items
                           (project_id, discipline_code, group_path, seq_no, item_code, code_norm,
                            item_name, work_desc, unit, quantity, unit_price, remark, source_row, import_batch)
                         VALUES
                           (:project_id, :discipline_code, :group_path, :seq_no, :item_code, :code_norm,
                            :item_name, :work_desc, :unit, :quantity, :unit_price, :remark, :source_row, :batch)'
                    );
                    $stmt->execute([
                        'project_id' => $projectId,
                        'discipline_code' => $disciplineCode,
                        'group_path' => $item['group_path'],
                        'seq_no' => $item['seq_no'],
                        'item_code' => $item['item_code'],
                        'code_norm' => $this->normaliseCode($item['item_code']),
                        'item_name' => $item['item_name'],
                        'work_desc' => $item['work_desc'],
                        'unit' => $item['unit'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'remark' => $item['remark'],
                        'source_row' => $item['source_row'],
                        'batch' => $batch,
                    ]);
                    $inserted++;
                    continue;
                }

                $stmt = $this->db->prepare(
                    'UPDATE Tender_Boq_Items
                        SET discipline_code = :discipline_code, group_path = :group_path, seq_no = :seq_no,
                            code_norm = :code_norm, item_name = :item_name, work_desc = :work_desc,
                            unit = :unit, quantity = :quantity, unit_price = :unit_price,
                            remark = :remark, source_row = :source_row, import_batch = :batch
                      WHERE project_id = :project_id AND boq_item_id = :id'
                );
                $stmt->execute([
                    'discipline_code' => $disciplineCode,
                    'group_path' => $item['group_path'],
                    'seq_no' => $item['seq_no'],
                    'code_norm' => $this->normaliseCode($item['item_code']),
                    'item_name' => $item['item_name'],
                    'work_desc' => $item['work_desc'],
                    'unit' => $item['unit'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'remark' => $item['remark'],
                    'source_row' => $item['source_row'],
                    'batch' => $batch,
                    'project_id' => $projectId,
                    'id' => $existing,
                ]);
                $updated++;
            }
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }

        $this->syncLocations($projectId);
        $this->syncProgressRows($projectId);

        return [
            'inserted' => $inserted,
            'updated' => $updated,
            'skipped' => $parsed['skipped'],
            'issues' => $parsed['issues'],
        ];
    }

    /**
     * 生成清单完成进度行（一清单项一行，0% 起）。
     *
     * 与工程消项无关：这里只补空白行，绝不写任何推测进度，也不重置已有百分比。
     * 进度表尚未建（个别测试用最小 schema）时静默跳过，由驱动器页面打开自愈兜底。
     */
    private function syncProgressRows(int $projectId): void
    {
        try {
            $stmt = $this->db->prepare(
                'INSERT IGNORE INTO Tender_Boq_Progress (project_id, boq_item_id)
                 SELECT project_id, boq_item_id FROM Tender_Boq_Items WHERE project_id = :project_id'
            );
            $stmt->execute(['project_id' => $projectId]);
        } catch (\Throwable $exception) {
            return;
        }
    }

    /**
     * 按 group_path 的首段回填楼层（「二层 / 拆除工程」→ 二层）。
     *
     * 只认与楼层名称完全相同的首段，认不出就留空，绝不按“第一个数字”之类去猜。
     * 位置属于可选增强：没有空间字典时（如测试用 sqlite）静默跳过，不影响导入。
     */
    private function syncLocations(int $projectId): void
    {
        try {
            $floors = $this->floorOptions($projectId);
        } catch (\Throwable $exception) {
            return;
        }
        if ($floors === []) {
            return;
        }

        $byName = [];
        foreach ($floors as $floor) {
            $name = trim((string) ($floor['floor_name'] ?? ''));
            if ($name !== '') {
                $byName[$name] = $floor;
            }
        }
        if ($byName === []) {
            return;
        }

        $stmt = $this->db->prepare(
            'SELECT boq_item_id, group_path FROM Tender_Boq_Items
              WHERE project_id = :pid AND floor_id IS NULL AND group_path IS NOT NULL'
        );
        $stmt->execute(['pid' => $projectId]);

        $update = $this->db->prepare(
            'UPDATE Tender_Boq_Items SET building_id = :building_id, floor_id = :floor_id
              WHERE project_id = :pid AND boq_item_id = :id'
        );
        foreach ($stmt->fetchAll() as $row) {
            $segments = explode('/', (string) $row['group_path']);
            $first = trim((string) ($segments[0] ?? ''));
            if ($first === '' || !isset($byName[$first])) {
                continue;
            }
            $update->execute([
                'building_id' => (int) $byName[$first]['building_id'],
                'floor_id' => (int) $byName[$first]['floor_id'],
                'pid' => $projectId,
                'id' => (int) $row['boq_item_id'],
            ]);
        }
    }

    /** @return list<array<string,mixed>> */
    public function disciplines(): array
    {
        $stmt = $this->db->query(
            'SELECT discipline_code, discipline_name, display_order
               FROM Disciplines WHERE is_active = 1
              ORDER BY display_order, discipline_code'
        );
        return $stmt->fetchAll();
    }

    /**
     * 清单项列表（带父材料与结构化位置）。
     *
     * @return list<array<string,mixed>>
     */
    public function items(int $projectId, ?string $disciplineCode = null): array
    {
        $sql = 'SELECT i.boq_item_id, i.discipline_code, i.group_path, i.seq_no,
                       i.item_code, i.item_name, i.work_desc, i.unit, i.quantity, i.unit_price,
                       i.remark, i.source_row,
                       i.material_id, i.building_id, i.floor_id, i.room_id,
                       d.discipline_name,
                       mat.material_code, mat.material_name, mat.unit AS material_unit,
                       f.floor_name, f.floor_number, r.room_number
                  FROM Tender_Boq_Items i
                  JOIN Disciplines d ON d.discipline_code = i.discipline_code
                  LEFT JOIN Materials mat
                    ON mat.project_id = i.project_id AND mat.material_id = i.material_id
                  LEFT JOIN Building_Floors f ON f.floor_id = i.floor_id
                  LEFT JOIN Rooms r ON r.room_id = i.room_id
                 WHERE i.project_id = :project_id';
        $params = ['project_id' => $projectId];
        if ($disciplineCode !== null && $disciplineCode !== '') {
            $sql .= ' AND i.discipline_code = :discipline_code';
            $params['discipline_code'] = $disciplineCode;
        }
        $sql .= ' ORDER BY d.display_order, i.discipline_code, i.seq_no, i.boq_item_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * 某个父材料挂接的清单项（组价页对照清单特征用）。
     *
     * 清单项自己持有 material_id（不设映射表），一个父材料可能挂多条清单项，
     * 所以按 material_id 聚合、按清单序号排序，供组价页并列展示特征描述。
     * 只读：不参与任何金额换算，组价口径不变。
     *
     * @return list<array<string,mixed>>
     */
    public function itemsByMaterial(int $projectId, int $materialId): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.boq_item_id, i.discipline_code, i.group_path, i.seq_no,
                    i.item_code, i.item_name, i.work_desc, i.unit, i.quantity, i.unit_price,
                    i.remark, d.discipline_name
               FROM Tender_Boq_Items i
               LEFT JOIN Disciplines d ON d.discipline_code = i.discipline_code
              WHERE i.project_id = :project_id AND i.material_id = :material_id
              ORDER BY i.seq_no, i.boq_item_id'
        );
        $stmt->execute(['project_id' => $projectId, 'material_id' => $materialId]);

        return $stmt->fetchAll();
    }

    /** 单条清单项的完整字段，供编辑弹层回填与一键新建父材料预填。 */
    public function itemDetail(int $projectId, int $boqItemId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT i.boq_item_id, i.discipline_code, i.group_path, i.seq_no, i.item_code,
                    i.item_name, i.work_desc, i.unit, i.quantity, i.unit_price, i.remark,
                    i.material_id, i.floor_id, i.room_id,
                    mat.material_code, mat.material_name, mat.unit AS material_unit,
                    f.floor_name, f.floor_number
               FROM Tender_Boq_Items i
               LEFT JOIN Materials mat
                 ON mat.project_id = i.project_id AND mat.material_id = i.material_id
               LEFT JOIN Building_Floors f ON f.floor_id = i.floor_id
              WHERE i.project_id = :project_id AND i.boq_item_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $boqItemId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * 手工新增/修改清单项。boq_item_id 为空即新增；按 (project_id, discipline, seq_no) 唯一。
     */
    public function saveItem(int $projectId, array $data): int
    {
        $discipline = trim((string) ($data['discipline_code'] ?? ''));
        $this->requireDiscipline($discipline);

        $seqNo = (int) ($data['seq_no'] ?? 0);
        if ($seqNo < 1) {
            throw new HttpException('清单序号必须为正整数。', 422);
        }

        $itemCode = trim((string) ($data['item_code'] ?? ''));
        $itemName = trim((string) ($data['item_name'] ?? ''));
        if ($itemCode === '' || mb_strlen($itemCode) > 64) {
            throw new HttpException('项目编码不能为空且不超过 64 字符。', 422);
        }
        if ($itemName === '' || mb_strlen($itemName) > 255) {
            throw new HttpException('项目名称不能为空且不超过 255 字符。', 422);
        }

        $unit = trim((string) ($data['unit'] ?? ''));
        if ($unit === '' || mb_strlen($unit) > 50) {
            throw new HttpException('计量单位不能为空且不超过 50 字符。', 422);
        }

        $quantity = $this->decimal((string) ($data['quantity'] ?? ''));
        $unitPrice = $this->decimal((string) ($data['unit_price'] ?? ''));
        if ($quantity === null || (float) $quantity < 0) {
            throw new HttpException('数量格式无效。', 422);
        }
        if ($unitPrice === null || (float) $unitPrice < 0) {
            throw new HttpException('综合单价格式无效。', 422);
        }

        $workDesc = trim((string) ($data['work_desc'] ?? ''));
        $remark = trim((string) ($data['remark'] ?? ''));
        $groupPath = trim((string) ($data['group_path'] ?? ''));

        $materialId = $this->optionalMaterialId($projectId, (int) ($data['material_id'] ?? 0), $unit);
        $location = $this->resolveLocation(
            $projectId,
            (int) ($data['building_id'] ?? 0),
            (int) ($data['floor_id'] ?? 0),
            (int) ($data['room_id'] ?? 0)
        );

        $params = [
            'project_id' => $projectId,
            'discipline_code' => $discipline,
            'group_path' => $groupPath === '' ? null : $groupPath,
            'seq_no' => $seqNo,
            'item_code' => $itemCode,
            'code_norm' => $this->normaliseCode($itemCode),
            'item_name' => $itemName,
            'work_desc' => $workDesc === '' ? null : $workDesc,
            'unit' => $unit,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'remark' => $remark === '' ? null : $remark,
            'material_id' => $materialId,
            'building_id' => $location['building_id'],
            'floor_id' => $location['floor_id'],
            'room_id' => $location['room_id'],
        ];

        $id = (int) ($data['boq_item_id'] ?? 0);
        if ($id > 0) {
            $this->requireItem($projectId, $id);
            $stmt = $this->db->prepare(
                'UPDATE Tender_Boq_Items
                    SET discipline_code = :discipline_code, group_path = :group_path, seq_no = :seq_no,
                        item_code = :item_code, code_norm = :code_norm, item_name = :item_name,
                        work_desc = :work_desc, unit = :unit, quantity = :quantity,
                        unit_price = :unit_price, remark = :remark,
                        material_id = :material_id, building_id = :building_id,
                        floor_id = :floor_id, room_id = :room_id
                  WHERE project_id = :project_id AND boq_item_id = :id'
            );
            $stmt->execute($params + ['id' => $id]);
            return $id;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO Tender_Boq_Items
               (project_id, discipline_code, group_path, seq_no, item_code, code_norm,
                item_name, work_desc, unit, quantity, unit_price, remark,
                material_id, building_id, floor_id, room_id, import_batch)
             VALUES
               (:project_id, :discipline_code, :group_path, :seq_no, :item_code, :code_norm,
                :item_name, :work_desc, :unit, :quantity, :unit_price, :remark,
                :material_id, :building_id, :floor_id, :room_id, :batch)'
        );
        $stmt->execute($params + ['batch' => 'manual']);
        $id = (int) $this->db->lastInsertId();
        $this->syncProgressRows($projectId);

        return $id;
    }

    /** 按材料编码定位本项目材料（编码在项目内唯一）。 */
    public function materialIdByCode(int $projectId, string $code): ?int
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT material_id FROM Materials WHERE project_id = :pid AND material_code = :code'
        );
        $stmt->execute(['pid' => $projectId, 'code' => $code]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * 批量挂接：一次提交一屏（一个专业）的材料编码。
     *
     * 效率与容错取向：
     * - 空字符串表示「这一行不动」，不会被当成解除——避免一次保存把未填的行清空。
     * - 逐条独立提交，不包大事务：一条单位不一致不该让整屏回滚。
     * - 失败项逐条收集（含编码与原因），成功的照常落库，由调用方汇总提示。
     *
     * @param array<int|string,string> $codes boq_item_id => material_code
     * @return array{updated:int, failed:list<array{boq_item_id:int, code:string, message:string}>}
     */
    public function assignMaterialsBatch(int $projectId, array $codes): array
    {
        $updated = 0;
        $failed = [];

        foreach ($codes as $itemId => $code) {
            $itemId = (int) $itemId;
            $code = trim((string) $code);
            if ($itemId <= 0 || $code === '') {
                continue;
            }
            try {
                $materialId = $this->materialIdByCode($projectId, $code);
                if ($materialId === null) {
                    $failed[] = [
                        'boq_item_id' => $itemId,
                        'code' => $code,
                        'message' => '材料编码「' . $code . '」不存在',
                    ];
                    continue;
                }
                $this->assignMaterial($projectId, $itemId, $materialId);
                $updated++;
            } catch (HttpException $exception) {
                $failed[] = [
                    'boq_item_id' => $itemId,
                    'code' => $code,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    /**
     * 给某个清单项挂父材料（传 0 即解除）。
     *
     * 单位一致是硬约束：清单与父材料单位不同就直接拒绝，
     * 因为一旦单位错配，清单数量与材料数量就不再是同一件事，
     * 后面所有对比和用量都会算错且很难发现。
     */
    public function assignMaterial(int $projectId, int $boqItemId, int $materialId): void
    {
        $this->requireItem($projectId, $boqItemId);

        $stmt = $this->db->prepare(
            'SELECT unit FROM Tender_Boq_Items WHERE project_id = :project_id AND boq_item_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $boqItemId]);
        $boqUnit = (string) $stmt->fetchColumn();

        $resolved = $this->optionalMaterialId($projectId, $materialId, $boqUnit);

        $update = $this->db->prepare(
            'UPDATE Tender_Boq_Items SET material_id = :material_id
              WHERE project_id = :project_id AND boq_item_id = :id'
        );
        $update->execute(['material_id' => $resolved, 'project_id' => $projectId, 'id' => $boqItemId]);
    }

    /**
     * 清单项的父材料覆盖情况（按条数与金额各算一遍）。
     *
     * @return array{all_items:int, all_amount:float, linked_items:int, linked_amount:float}
     */
    public function materialCoverage(int $projectId, string $discipline = ''): array
    {
        $sql = 'SELECT COUNT(1) AS all_items,
                       COALESCE(SUM(i.quantity * i.unit_price), 0) AS all_amount,
                       COUNT(i.material_id) AS linked_items,
                       COALESCE(SUM(CASE WHEN i.material_id IS NULL THEN 0 ELSE i.quantity * i.unit_price END), 0) AS linked_amount
                  FROM Tender_Boq_Items i
                 WHERE i.project_id = :pid' . ($discipline !== '' ? ' AND i.discipline_code = :discipline' : '');
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_filter(['pid' => $projectId, 'discipline' => $discipline], static fn ($v) => $v !== ''));
        $row = $stmt->fetch() ?: [];

        return [
            'all_items' => (int) ($row['all_items'] ?? 0),
            'all_amount' => (float) ($row['all_amount'] ?? 0),
            'linked_items' => (int) ($row['linked_items'] ?? 0),
            'linked_amount' => (float) ($row['linked_amount'] ?? 0),
        ];
    }

    /**
     * 材料维度的收入 / 目标成本 / 实际成本汇总（对比单元是材料，不是空间、不是清单项）。
     *
     * 口径约定（写死在这里，避免各页面各算一套）：
     * - 收入：清单侧 Σ(数量 × 综合单价)，按 material_id 聚合；未挂材料的清单单独成一行。
     * - 目标成本单价：该父材料组价 Σ(数量 × 单价) 现算，不读 subtotal/comprehensive
     *   （这两列当前全为 NULL，费率未落值），因此是**成本价口径，不含管理费/利润/税**。
     * - 实际成本：本材料自身记录净额（原额 + 冲销 + 调整），只做加法不做减法。
     * - 子件已发生：其子材料的实际成本合计，单列展示，不擅自折算进父材料。
     * - 任何一侧缺数据都返回 null，页面显示“未知”，绝不置 0。
     * - 搜索：按材料编码 / 名称 / 分类 / 单位做包含匹配（已转小写），命中的行才进入
     *   合计与未组价、未归集计数，因此页面与导出的口径永远一致。
     *
     * @return array{
     *   rows: list<array<string,mixed>>,
     *   unlinked: array{items:int, income:float},
     *   totals: array<string,float|null>,
     *   unreferenced_materials: int
     * }
     */
    public function materialSummary(int $projectId, string $discipline = '', string $search = ''): array
    {
        $needle = mb_strtolower(trim($search), 'UTF-8');
        $filter = $discipline !== '' ? ' AND i.discipline_code = :discipline' : '';
        $params = ['pid' => $projectId];
        if ($discipline !== '') {
            $params['discipline'] = $discipline;
        }

        // 1) 清单侧按材料聚合
        $stmt = $this->db->prepare(
            'SELECT i.material_id,
                    COUNT(1) AS items_cnt,
                    COALESCE(SUM(i.quantity), 0) AS qty,
                    COALESCE(SUM(i.quantity * i.unit_price), 0) AS income
               FROM Tender_Boq_Items i
              WHERE i.project_id = :pid' . $filter . '
              GROUP BY i.material_id'
        );
        $stmt->execute($params);

        $boq = [];
        $unlinkedItems = 0;
        $unlinkedIncome = 0.0;
        foreach ($stmt->fetchAll() as $row) {
            if ($row['material_id'] === null) {
                $unlinkedItems = (int) $row['items_cnt'];
                $unlinkedIncome = (float) $row['income'];
                continue;
            }
            $boq[(int) $row['material_id']] = [
                'items' => (int) $row['items_cnt'],
                'qty' => (float) $row['qty'],
                'income' => (float) $row['income'],
            ];
        }

        // 2) 组价单价（成本价口径，现算，不取已落库金额）
        $stmt = $this->db->prepare(
            'SELECT c.parent_material_id,
                    COUNT(l.result_id) AS lines_cnt,
                    COALESCE(SUM(l.quantity * l.unit_price), 0) AS unit_cost
               FROM bom_costings c
               LEFT JOIN cost_line_results l
                      ON l.costing_id = c.costing_id AND l.project_id = c.project_id
              WHERE c.project_id = :pid
              GROUP BY c.parent_material_id'
        );
        $stmt->execute(['pid' => $projectId]);

        $costing = [];
        foreach ($stmt->fetchAll() as $row) {
            $costing[(int) $row['parent_material_id']] = [
                'lines' => (int) $row['lines_cnt'],
                'unit_cost' => (float) $row['unit_cost'],
            ];
        }

        // 3) 实际成本：本材料自身净额
        $stmt = $this->db->prepare(
            'SELECT material_id, COALESCE(SUM(amount), 0) AS net, COUNT(1) AS cnt
               FROM actual_cost_records
              WHERE project_id = :pid AND material_id IS NOT NULL
              GROUP BY material_id'
        );
        $stmt->execute(['pid' => $projectId]);

        $actual = [];
        foreach ($stmt->fetchAll() as $row) {
            $actual[(int) $row['material_id']] = [
                'net' => (float) $row['net'],
                'cnt' => (int) $row['cnt'],
            ];
        }

        // 4) 子件已发生（原样合计，不乘系数、不折算）
        $stmt = $this->db->prepare(
            'SELECT mc.parent_material_id,
                    COALESCE(SUM(r.net), 0) AS child_net,
                    COUNT(1) AS child_cnt
               FROM Material_Compositions mc
               JOIN (SELECT material_id, SUM(amount) AS net
                       FROM actual_cost_records
                      WHERE project_id = :pid_child AND material_id IS NOT NULL
                      GROUP BY material_id) r
                    ON r.material_id = mc.child_material_id
              WHERE mc.project_id = :pid_parent
              GROUP BY mc.parent_material_id'
        );
        $stmt->execute(['pid_child' => $projectId, 'pid_parent' => $projectId]);

        $childActual = [];
        foreach ($stmt->fetchAll() as $row) {
            $childActual[(int) $row['parent_material_id']] = [
                'net' => (float) $row['child_net'],
                'cnt' => (int) $row['child_cnt'],
            ];
        }

        // 5) 材料基础信息（只取被清单引用或已有成本数据的）
        $stmt = $this->db->prepare(
            'SELECT m.material_id, m.material_code, m.material_name, m.unit,
                    COALESCE(cat.category_name, \'未分类\') AS category_name,
                    COALESCE(cat.sort_order, 0) AS category_sort
               FROM Materials m
               LEFT JOIN Material_Categories cat ON cat.category_id = m.category_id
              WHERE m.project_id = :pid'
        );
        $stmt->execute(['pid' => $projectId]);
        $materials = [];
        foreach ($stmt->fetchAll() as $row) {
            $materials[(int) $row['material_id']] = $row;
        }

        $rows = [];
        $totals = [
            'income' => 0.0,
            'target' => 0.0,
            'actual' => 0.0,
            'child_actual' => 0.0,
        ];
        $unpricedCount = 0;
        $uncollectedCount = 0;

        foreach ($materials as $materialId => $material) {
            if (!isset($boq[$materialId]) && !isset($actual[$materialId]) && !isset($childActual[$materialId])) {
                continue;
            }
            if ($needle !== '' && !$this->materialSummaryMatches($material, $needle)) {
                continue;
            }

            $qty = $boq[$materialId]['qty'] ?? null;
            $income = $boq[$materialId]['income'] ?? null;
            $unitCost = isset($costing[$materialId]) && $costing[$materialId]['lines'] > 0
                ? $costing[$materialId]['unit_cost']
                : null;
            // 组价存在但没有任何计价行 → 视为未组价，不按 0 处理
            if ($unitCost !== null && $unitCost <= 0.0) {
                $unitCost = null;
            }
            $target = ($unitCost !== null && $qty !== null) ? $unitCost * $qty : null;

            $net = $actual[$materialId]['net'] ?? null;
            $childNet = $childActual[$materialId]['net'] ?? null;

            if ($target === null) {
                $status = 'unpriced';       // 未组价
                $unpricedCount++;
            } elseif (($net ?? 0.0) + ($childNet ?? 0.0) === 0.0) {
                $status = 'uncollected';    // 已组价、未归集实际
                $uncollectedCount++;
            } else {
                $status = 'collected';
            }

            if ($income !== null) {
                $totals['income'] += $income;
            }
            if ($target !== null) {
                $totals['target'] += $target;
            }
            if ($net !== null) {
                $totals['actual'] += $net;
            }
            if ($childNet !== null) {
                $totals['child_actual'] += $childNet;
            }

            $rows[] = [
                'material_id' => $materialId,
                'material_code' => (string) $material['material_code'],
                'material_name' => (string) $material['material_name'],
                'unit' => (string) $material['unit'],
                'category_name' => (string) $material['category_name'],
                'category_sort' => (int) $material['category_sort'],
                'boq_items' => $boq[$materialId]['items'] ?? null,
                'boq_qty' => $qty,
                'income' => $income,
                'unit_cost' => $unitCost,
                'target_cost' => $target,
                'actual_cost' => $net,
                'child_actual' => $childNet,
                'status' => $status,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['category_sort'], $a['category_name'], $a['material_name']]
                <=> [$b['category_sort'], $b['category_name'], $b['material_name']];
        });

        $referenced = 0;
        foreach ($materials as $materialId => $material) {
            if (isset($boq[$materialId])) {
                $referenced++;
            }
        }

        return [
            'rows' => $rows,
            'unlinked' => ['items' => $unlinkedItems, 'income' => $unlinkedIncome],
            'totals' => $totals,
            'unreferenced_materials' => count($materials) - $referenced,
            'unpriced_count' => $unpricedCount,
            'uncollected_count' => $uncollectedCount,
        ];
    }

    /**
     * 汇总页搜索的单行匹配：字段与页面占位提示一致（编码 / 名称 / 分类 / 单位），
     * 关键字已由调用方转小写，这里只做包含判断。
     */
    private function materialSummaryMatches(array $material, string $needle): bool
    {
        $haystack = mb_strtolower(implode(' ', [
            (string) ($material['material_code'] ?? ''),
            (string) ($material['material_name'] ?? ''),
            (string) ($material['category_name'] ?? ''),
            (string) ($material['unit'] ?? ''),
        ]), 'UTF-8');

        return str_contains($haystack, $needle);
    }

    /**
     * 本项目可选的父材料（Materials 全部条目；辅材与工序在别的表里）。
     *
     * @return list<array<string,mixed>>
     */
    public function materialOptions(int $projectId): array
    {
        $sql = 'SELECT m.material_id, m.material_code, m.material_name, m.unit,
                       COALESCE(cat.category_name, \'未分类\') AS category_name,
                       COALESCE(cat.sort_order, 0) AS category_sort,
                       CASE WHEN c.costing_id IS NULL THEN 0 ELSE 1 END AS has_costing,
                       COALESCE(cc.child_count, 0) AS child_count
                  FROM Materials m
                  LEFT JOIN Material_Categories cat ON cat.category_id = m.category_id
                  LEFT JOIN bom_costings c
                    ON c.project_id = m.project_id AND c.parent_material_id = m.material_id
                  LEFT JOIN (
                        SELECT project_id, parent_material_id, COUNT(1) AS child_count
                          FROM Material_Compositions
                         GROUP BY project_id, parent_material_id
                  ) cc
                    ON cc.project_id = m.project_id AND cc.parent_material_id = m.material_id
                 WHERE m.project_id = :pid
                 ORDER BY category_sort, category_name, m.material_name, m.material_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['pid' => $projectId]);

        return $stmt->fetchAll();
    }

    /** 本项目可选楼层（按栋 + 楼层号排序）。 */
    public function floorOptions(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT f.floor_id, f.floor_number, f.floor_name, b.building_id, b.building_name
               FROM Building_Floors f
               JOIN Buildings b ON b.building_id = f.building_id
              WHERE b.project_id = :pid
              ORDER BY b.building_number, f.floor_number'
        );
        $stmt->execute(['pid' => $projectId]);

        return $stmt->fetchAll();
    }

    /** 本项目可选房间（供需要精确到房间时指定）。 */
    public function roomOptions(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.room_id, r.room_number, r.room_type, r.floor_id, b.building_id, b.building_name
               FROM Rooms r
               JOIN Buildings b ON b.building_id = r.building_id
              WHERE b.project_id = :pid
              ORDER BY b.building_number, r.floor_id, r.room_number'
        );
        $stmt->execute(['pid' => $projectId]);

        return $stmt->fetchAll();
    }

    /** 材料 id 归一：0 表示不挂；挂了就必须存在且单位与清单一致。 */
    private function optionalMaterialId(int $projectId, int $materialId, string $boqUnit): ?int
    {
        if ($materialId <= 0) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT unit FROM Materials WHERE project_id = :project_id AND material_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $materialId]);
        $materialUnit = $stmt->fetchColumn();
        if ($materialUnit === false) {
            throw new HttpException('材料不存在或不属于当前项目。', 404);
        }
        if (!$this->unitsComparable((string) $materialUnit, $boqUnit)) {
            throw new HttpException(
                '材料单位「' . $materialUnit . '」与清单单位「' . $boqUnit . '」不一致，不能直接关联；'
                . '请按清单单位新建材料，避免后续换算出错。',
                422
            );
        }
        return $materialId;
    }

    /**
     * 计量单位写法归一（只消除上标/全角写法差异，不做同义归并、不做跨维度换算）。
     *
     * 依据业务澄清：「m2」与「m^2」就是同一个单位，甲方清单写 m2、材料表写 m^2
     * 只是录入习惯不同，不构成单位不一致。
     *
     * 刻意不做的事：
     * - 不把「个/只/件」「套/台套」等近义单位并成一个，那属于业务口径决策，
     *   未经确认不能擅自放宽，否则会把本该拦住的错配放过去。
     * - 不做任何数值换算（m 与 m2 永远不可比）。
     */
    public function unitCanonical(string $unit): string
    {
        // 全角转半角后统一小写去空白。
        $unit = mb_strtolower(trim(str_replace(['　', ' '], ' ', $unit)));
        // 去掉上标符号与残余空格：m^2 / m 2 / m² → m2
        $unit = str_replace(['^', ' ', '·'], '', $unit);

        // 仅收敛写法上确属同一计量单位的符号。
        return strtr($unit, [
            '㎡' => 'm2',
            'm²' => 'm2',
            '㎥' => 'm3',
            'm³' => 'm3',
            '㎞' => 'km',
            '㎜' => 'mm',
            '㎝' => 'cm',
        ]);
    }

    /** 两个单位是否可比（同一归一结果才可比，不做任何数值换算）。 */
    public function unitsComparable(string $left, string $right): bool
    {
        return $this->unitCanonical($left) === $this->unitCanonical($right);
    }

    /**
     * 位置归一：楼层决定栋；给了房间则房间必须属于同一栋（同层不一致时以房间为准并置楼层）。
     *
     * @return array{building_id:?int, floor_id:?int, room_id:?int}
     */
    private function resolveLocation(int $projectId, int $buildingId, int $floorId, int $roomId): array
    {
        if ($floorId > 0) {
            $stmt = $this->db->prepare(
                'SELECT f.floor_id, f.building_id FROM Building_Floors f
                   JOIN Buildings b ON b.building_id = f.building_id
                  WHERE f.floor_id = :id AND b.project_id = :pid'
            );
            $stmt->execute(['id' => $floorId, 'pid' => $projectId]);
            $floor = $stmt->fetch();
            if ($floor === false) {
                throw new HttpException('楼层不存在或不属于当前项目。', 422);
            }
            $buildingId = (int) $floor['building_id'];
        }

        if ($roomId > 0) {
            $stmt = $this->db->prepare(
                'SELECT r.room_id, r.floor_id, r.building_id FROM Rooms r
                   JOIN Buildings b ON b.building_id = r.building_id
                  WHERE r.room_id = :id AND b.project_id = :pid'
            );
            $stmt->execute(['id' => $roomId, 'pid' => $projectId]);
            $room = $stmt->fetch();
            if ($room === false) {
                throw new HttpException('房间不存在或不属于当前项目。', 422);
            }
            if ($floorId > 0 && (int) $room['floor_id'] !== $floorId) {
                throw new HttpException('所选房间不在所选楼层内。', 422);
            }
            $floorId = (int) $room['floor_id'];
            $buildingId = (int) $room['building_id'];
        }

        return [
            'building_id' => $buildingId > 0 ? $buildingId : null,
            'floor_id' => $floorId > 0 ? $floorId : null,
            'room_id' => $roomId > 0 ? $roomId : null,
        ];
    }

    /**
     * 从工作表名推断专业。甲方表格的 sheet 名形如
     * 「表F1.2.22 分部分项工程综合单价计算表【电气部分】」，按关键字识别。
     * 识别不出返回 null，由调用方提示而不是猜。
     */
    public function disciplineForSheetName(string $sheetName): ?string
    {
        // 顺序即优先级：「房屋建筑与装饰工程」要先命中装饰，不能被“建筑”抢先匹配。
        // Excel 工作表名上限 31 字符，甲方表名常被截断成「【房屋建筑与装」，
        // 所以“房屋建筑”整词也要显式归到装饰。
        $map = [
            '弱电' => 'elv',
            '电气' => 'elec',
            '给排水' => 'plumb',
            '暖通' => 'hvac',
            '装饰' => 'decor',
            '装修' => 'decor',
            '房屋建筑' => 'decor',
            '结构' => 'struc',
            '建筑' => 'archi',
        ];
        foreach ($map as $keyword => $code) {
            if (str_contains($sheetName, $keyword)) {
                return $code;
            }
        }
        return null;
    }

    /** 收入基线汇总：按专业与总计。合价现算。 */
    public function totals(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.discipline_code, d.discipline_name, d.display_order,
                    COUNT(i.boq_item_id) AS item_count,
                    COALESCE(SUM(i.quantity * i.unit_price), 0) AS amount
               FROM Disciplines d
               LEFT JOIN Tender_Boq_Items i
                 ON i.discipline_code = d.discipline_code AND i.project_id = :project_id
              WHERE d.is_active = 1
              GROUP BY d.discipline_code, d.discipline_name, d.display_order
              ORDER BY d.display_order'
        );
        $stmt->execute(['project_id' => $projectId]);
        $rows = $stmt->fetchAll();
        $grand = 0.0;
        foreach ($rows as $row) {
            $grand += (float) $row['amount'];
        }
        return ['rows' => $rows, 'total' => $grand];
    }

    public function deleteItem(int $projectId, int $boqItemId): void
    {
        $this->requireItem($projectId, $boqItemId);
        $stmt = $this->db->prepare(
            'DELETE FROM Tender_Boq_Items WHERE project_id = :project_id AND boq_item_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $boqItemId]);
    }

    private function findItemId(int $projectId, string $itemCode): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT boq_item_id FROM Tender_Boq_Items WHERE project_id = :project_id AND item_code = :code'
        );
        $stmt->execute(['project_id' => $projectId, 'code' => $itemCode]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function requireItem(int $projectId, int $boqItemId): int
    {
        $stmt = $this->db->prepare(
            'SELECT boq_item_id FROM Tender_Boq_Items WHERE project_id = :project_id AND boq_item_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $boqItemId]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException('清单项不存在或不属于当前项目。', 404);
        }
        return $boqItemId;
    }

    private function requireMaterial(int $projectId, int $materialId): void
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM Materials WHERE project_id = :project_id AND material_id = :id'
        );
        $stmt->execute(['project_id' => $projectId, 'id' => $materialId]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException('材料不存在或不属于当前项目。', 404);
        }
    }

    private function requireDiscipline(string $code): void
    {
        if ($code === '') {
            throw new HttpException('请选择专业。', 422);
        }
        $stmt = $this->db->prepare('SELECT 1 FROM Disciplines WHERE discipline_code = :code AND is_active = 1');
        $stmt->execute(['code' => $code]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException('专业不存在或已停用。', 422);
        }
    }

    private function sniffDelimiter(string $text): string
    {
        $sample = substr($text, 0, 4000);
        return substr_count($sample, "\t") > substr_count($sample, ',') ? "\t" : ',';
    }

    /** @return list<string> */
    private function splitLine(string $line, string $delimiter): array
    {
        $handle = fopen('php://memory', 'r+');
        if ($handle === false) {
            return explode($delimiter, $line);
        }
        fwrite($handle, $line);
        rewind($handle);
        $cells = fgetcsv($handle, 0, $delimiter, '"', '\\');
        fclose($handle);
        return is_array($cells) ? array_map(static fn ($v): string => (string) ($v ?? ''), $cells) : [];
    }

    /** @param list<string> $cells @return array<string,int> */
    private function mapHeader(array $cells): array
    {
        $map = [];
        foreach ($cells as $index => $cell) {
            $flat = preg_replace('/\s+/u', '', (string) $cell) ?? '';
            if ($flat === '') {
                continue;
            }
            foreach (self::HEADER_MAP as $keyword => $field) {
                if (isset($map[$field])) {
                    continue;
                }
                if (str_contains($flat, $keyword)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }
        return $map;
    }

    /** 无表头时的固定列序（原表前 8 列：序号/编码/名称/单位/数量/…/单价/合计）。 */
    private function defaultColumns(): array
    {
        return ['seq' => 0, 'code' => 1, 'name' => 2, 'unit' => 3, 'qty' => 4, 'price' => 10, 'group' => null, 'remark' => null];
    }

    private function cell(array $cells, ?int $index): string
    {
        if ($index === null || !array_key_exists($index, $cells)) {
            return '';
        }
        return trim((string) $cells[$index]);
    }

    /**
     * 分组标题入栈。
     *
     * 原表的分组只有两级语义：楼层（二层/三层）与其下的分区标题。分区之间是**同级**
     * 关系——"拆除工程""单间*3间"并列于同一楼层，电气表的"照明电气/应急照明/消防报警"
     * 也互为同级，而不是层层嵌套。所以不能按名称后缀推断层级，只需判断是否楼层标题：
     * 楼层入第 1 层，其余在同层内替换；没有楼层标题的工作表（机电各专业）统统按第 1 层。
     *
     * @param list<string> $stack
     * @return list<string>
     */
    private function pushGroup(array $stack, string $name): array
    {
        $isFloor = preg_match('/^(地下|地上)?[一二三四五六七八九十百零\d]+层$/u', $name) === 1;
        if ($isFloor) {
            return [$name];
        }

        // 已有楼层标题时，分区挂在其下；否则分区自己就是顶层。
        $hasFloor = $stack !== [] && preg_match('/^(地下|地上)?[一二三四五六七八九十百零\d]+层$/u', $stack[0]) === 1;
        return $hasFloor ? [$stack[0], $name] : [$name];
    }

    /**
     * 把「二层 / 拆除工程」「二层/拆除工程」之类文本统一成 ['二层','拆除工程']。
     * 空串返回空数组，调用方据此判断是否沿用继承值。
     *
     * @return list<string>
     */
    private function normaliseGroupPath(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }
        $segments = preg_split('#[/／>＞]+#u', $value) ?: [];
        $segments = array_map(static fn ($s): string => trim((string) $s), $segments);
        return array_values(array_filter($segments, static fn (string $s): bool => $s !== ''));
    }

    private function describeComponent(string $code, string $name, string $unit, string $qty, string $price): string
    {
        $amount = $this->decimal($qty);
        $unitPrice = $this->decimal($price);
        $parts = [$code, $name];
        if ($amount !== null && $unit !== '') {
            $parts[] = $this->formatAmount($amount) . $unit;
        } elseif ($unit !== '') {
            $parts[] = $unit;
        }
        if ($unitPrice !== null) {
            $parts[] = $this->formatAmount($unitPrice);
        }
        return implode('｜', $parts);
    }

    /**
     * xlsx 的 <v> 存的是二进制浮点（44.689999999999998），直接拼进描述会污染文本。
     * 统一保留 6 位再去掉尾零，既不丢有效精度，也还原原表显示值。
     */
    private function formatAmount(string $value): string
    {
        $formatted = number_format((float) $value, 6, '.', '');
        return rtrim(rtrim($formatted, '0'), '.');
    }

    private function normaliseCode(string $code): string
    {
        return strtoupper(preg_replace('/\s+/u', '', $code) ?? $code);
    }

    /** 数值归一：去千分位与货币符号；无法解析返回 null（不抛错，导入时记待补）。 */
    private function decimal(string $value): ?string
    {
        $clean = preg_replace('/[^0-9.\-]/', '', $value) ?? '';
        if ($clean === '' || $clean === '-' || $clean === '.') {
            return null;
        }
        if (substr_count($clean, '.') > 1) {
            return null;
        }
        return $clean;
    }
}