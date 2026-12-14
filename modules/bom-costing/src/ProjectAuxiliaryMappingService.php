<?php
declare(strict_types=1);

namespace ProjectO\Modules\BomCosting;

use PDO;
use ProjectO\HttpException;

/**
 * Explicit project-local auxiliary to shared canonical auxiliary mappings.
 * Mapping is never inferred from names or units.
 */
final class ProjectAuxiliaryMappingService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $projectId): array
    {
        $stmt = $this->db->prepare(
            'SELECT m.mapping_id, m.project_id, m.aux_id, m.shared_aux_id,
                    a.aux_name, a.unit AS aux_unit,
                    s.name AS shared_aux_name, s.unit AS shared_aux_unit
             FROM project_auxiliary_mappings m
             JOIN Auxiliary_Materials a ON a.project_id = m.project_id AND a.aux_id = m.aux_id
             JOIN shared_auxiliary_catalog s ON s.shared_aux_id = m.shared_aux_id
             WHERE m.project_id = :project_id
             ORDER BY a.aux_name, a.aux_id'
        );
        $stmt->execute(['project_id' => $projectId]);

        return $stmt->fetchAll();
    }

    /** @param array<string, mixed> $data */
    public function save(int $projectId, array $data, int $userId): int
    {
        $auxId = $this->requiredId($data['aux_id'] ?? null, '辅材');
        $sharedAuxId = $this->requiredId($data['shared_aux_id'] ?? null, '共享辅材');
        $projectUnit = $this->requireProjectAuxiliary($projectId, $auxId);
        $sharedUnit = $this->requireSharedAuxiliary($sharedAuxId);
        if ($projectUnit !== $sharedUnit) {
            throw new HttpException('项目辅材与共享辅材单位不一致；当前不支持单位换算。', 422);
        }

        $stmt = $this->db->prepare(
            'SELECT mapping_id FROM project_auxiliary_mappings
             WHERE project_id = :project_id AND aux_id = :aux_id'
        );
        $stmt->execute(['project_id' => $projectId, 'aux_id' => $auxId]);
        $existing = $stmt->fetchColumn();

        if ($existing !== false) {
            $update = $this->db->prepare(
                'UPDATE project_auxiliary_mappings
                 SET shared_aux_id = :shared_aux_id, updated_by = :user_id
                 WHERE project_id = :project_id AND aux_id = :aux_id'
            );
            $update->execute([
                'shared_aux_id' => $sharedAuxId,
                'user_id' => $userId,
                'project_id' => $projectId,
                'aux_id' => $auxId,
            ]);

            return (int) $existing;
        }

        $insert = $this->db->prepare(
            'INSERT INTO project_auxiliary_mappings
                (project_id, aux_id, shared_aux_id, created_by, updated_by)
             VALUES (:project_id, :aux_id, :shared_aux_id, :created_by, :updated_by)'
        );
        $insert->execute([
            'project_id' => $projectId,
            'aux_id' => $auxId,
            'shared_aux_id' => $sharedAuxId,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function delete(int $projectId, int $mappingId): void
    {
        $stmt = $this->db->prepare(
            'DELETE FROM project_auxiliary_mappings
             WHERE project_id = :project_id AND mapping_id = :mapping_id'
        );
        $stmt->execute(['project_id' => $projectId, 'mapping_id' => $mappingId]);
        if ($stmt->rowCount() !== 1) {
            throw new HttpException('辅材映射不存在或不属于当前项目。', 404);
        }
    }

    private function requireProjectAuxiliary(int $projectId, int $auxId): string
    {
        $stmt = $this->db->prepare(
            'SELECT unit FROM Auxiliary_Materials WHERE project_id = :project_id AND aux_id = :aux_id'
        );
        $stmt->execute(['project_id' => $projectId, 'aux_id' => $auxId]);
        $unit = $stmt->fetchColumn();
        if ($unit === false) {
            throw new HttpException('辅材不存在或不属于当前项目。', 404);
        }

        return (string) $unit;
    }

    private function requireSharedAuxiliary(int $sharedAuxId): string
    {
        $stmt = $this->db->prepare('SELECT unit FROM shared_auxiliary_catalog WHERE shared_aux_id = :id');
        $stmt->execute(['id' => $sharedAuxId]);
        $unit = $stmt->fetchColumn();
        if ($unit === false) {
            throw new HttpException('共享辅材不存在。', 404);
        }

        return (string) $unit;
    }

    private function requiredId(mixed $value, string $label): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException($label . '编号无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException($label . '编号无效。', 422);
        }

        return $id;
    }
}
