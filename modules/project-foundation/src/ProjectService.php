<?php
declare(strict_types=1);

namespace ProjectO\Modules\ProjectFoundation;

use PDO;
use ProjectO\HttpException;
use ProjectO\Support;
use Throwable;

final class ProjectService
{
    private const STATUSES = ['planning', 'ongoing', 'completed', 'on-hold'];

    /** 项目档案里的参建单位与地址：列名 => 中文标签，顺序即表单顺序。 */
    public const PROFILE_FIELDS = [
        'client_name' => '建设单位',
        'contractor_name' => '施工单位',
        'supervisor_name' => '监理单位',
        'designer_name' => '设计、多媒体单位',
        'site_address' => '施工地址',
    ];
    private ProjectArchiveService $archive;

    public function __construct(private readonly PDO $db)
    {
        $this->archive = new ProjectArchiveService($db);
    }

    public function list(bool $archivedOnly = false): array
    {
        // p.* 而不是逐列列举：项目档案列（参建单位、施工地址）随迁移增删，
        // 让读取端自动跟上，也不必每加一列就改一遍 SELECT 与所有测试夹具。
        $sql = 'SELECT p.*
             FROM Projects p
             WHERE ' . ($archivedOnly ? 'EXISTS' : 'NOT EXISTS') . ' (
                 SELECT 1 FROM project_foundation_archive_records a
                 WHERE a.entity_type = \'project\'
                   AND a.entity_id = p.project_id AND a.project_id = p.project_id
             )
             ORDER BY p.project_name, p.project_id';
        return $this->db->query(
            $sql
        )->fetchAll();
    }

    public function create(
        string $name,
        ?string $startDate,
        ?string $endDate,
        string $status
    ): int {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new HttpException('项目名称不能为空，且不能超过 255 个字符。', 422);
        }

        $startDate = $this->normalizeDate($startDate, 'start date');
        $endDate = $this->normalizeDate($endDate, 'end date');
        if (!in_array($status, self::STATUSES, true)) {
            throw new HttpException('项目状态无效。', 422);
        }

        $stmt = $this->db->prepare(
            'INSERT INTO Projects (project_name, start_date, end_date, status)
             VALUES (:project_name, :start_date, :end_date, :status)'
        );
        $stmt->execute([
            'project_name' => $name,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'status' => $status,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * 项目设置保存：基础信息（名称/工期/状态）与参建单位、施工地址一次写完。
     * 只更新 Projects 自身的档案列，不碰任何业务表。
     */
    public function update(
        int $projectId,
        string $name,
        ?string $startDate,
        ?string $endDate,
        string $status,
        array $profile
    ): void {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new HttpException('项目名称不能为空，且不能超过 255 个字符。', 422);
        }

        $startDate = $this->normalizeDate($startDate, 'start date');
        $endDate = $this->normalizeDate($endDate, 'end date');
        if ($startDate !== null && $endDate !== null && $startDate > $endDate) {
            throw new HttpException('开始日期不能晚于结束日期。', 422);
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw new HttpException('项目状态无效。', 422);
        }

        $values = [];
        foreach (self::PROFILE_FIELDS as $column => $label) {
            $raw = $profile[$column] ?? null;
            $text = is_string($raw) ? trim($raw) : '';
            if (mb_strlen($text) > 255) {
                throw new HttpException($label . '不能超过 255 个字符。', 422);
            }
            $values[$column] = $text === '' ? null : $text;
        }

        $stmt = $this->db->prepare(
            'UPDATE Projects
             SET project_name = :project_name,
                 start_date = :start_date,
                 end_date = :end_date,
                 status = :status,
                 client_name = :client_name,
                 contractor_name = :contractor_name,
                 supervisor_name = :supervisor_name,
                 designer_name = :designer_name,
                 site_address = :site_address
             WHERE project_id = :project_id'
        );
        $stmt->execute([
            'project_name' => $name,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'status' => $status,
            'client_name' => $values['client_name'],
            'contractor_name' => $values['contractor_name'],
            'supervisor_name' => $values['supervisor_name'],
            'designer_name' => $values['designer_name'],
            'site_address' => $values['site_address'],
            'project_id' => $projectId,
        ]);
        if ($stmt->rowCount() === 0) {
            // 值完全没变时 MySQL 也返回 0，这里只用来排除「项目不存在」。
            $exists = $this->db->prepare('SELECT 1 FROM Projects WHERE project_id = :project_id');
            $exists->execute(['project_id' => $projectId]);
            if ($exists->fetchColumn() === false) {
                throw new HttpException('项目不存在。', 404);
            }
        }
    }

    public function select(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT *
             FROM Projects
             WHERE project_id = :project_id
               AND NOT EXISTS (
                   SELECT 1 FROM project_foundation_archive_records a
                   WHERE a.entity_type = \'project\'
                     AND a.entity_id = Projects.project_id AND a.project_id = Projects.project_id
               )
             LIMIT 1'
        );
        $stmt->execute(['project_id' => $projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            throw new HttpException('项目不存在。', 404);
        }

        Support::audit($this->db, 'project.select', 'Selected project ' . $project['project_id'] . '.');
        $_SESSION['active_project_id'] = (int) $project['project_id'];

        return $project;
    }

    public function deleteOrArchive(int $projectId, int $userId): string
    {
        return $this->transaction(function () use ($projectId, $userId): string {
            $lockClause = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $this->db->prepare(
                'SELECT project_id FROM Projects WHERE project_id = :project_id' . $lockClause
            );
            $stmt->execute(['project_id' => $projectId]);
            if ($stmt->fetchColumn() === false) {
                throw new HttpException('项目不存在。', 404);
            }
            if ($this->archive->isArchived('project', $projectId, $projectId)) {
                throw new HttpException('项目已归档。', 409);
            }

            if ($this->archive->hasReferences('Projects', 'project_id', $projectId)) {
                $this->archive->archive('project', $projectId, $projectId, $userId);
                return 'archived';
            }

            $delete = $this->db->prepare('DELETE FROM Projects WHERE project_id = :project_id');
            $delete->execute(['project_id' => $projectId]);
            if ($delete->rowCount() !== 1) {
                throw new HttpException('项目不存在或已被其他操作修改。', 409);
            }

            return 'deleted';
        });
    }

    public function restore(int $projectId): void
    {
        $this->transaction(function () use ($projectId): void {
            $stmt = $this->db->prepare('SELECT 1 FROM Projects WHERE project_id = :project_id');
            $stmt->execute(['project_id' => $projectId]);
            if ($stmt->fetchColumn() === false) {
                throw new HttpException('项目不存在。', 404);
            }
            $this->archive->restore('project', $projectId, $projectId);
        });
    }

    private function transaction(callable $operation): mixed
    {
        if ($this->db->inTransaction()) {
            return $operation();
        }

        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function normalizeDate(?string $date, string $field): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new HttpException(($field === 'start date' ? '开始日期' : '结束日期') . '无效。', 422);
        }

        return $date;
    }
}
