<?php
declare(strict_types=1);

namespace ProjectO\Modules\ProjectFoundation;

use PDO;
use ProjectO\Contracts\ProjectDirectoryCatalog;
use ProjectO\HttpException;

/**
 * Read-only project directory published for cross-project features.
 *
 * Project ownership and the archive flag stay owned by project.foundation;
 * consumers only receive IDs, names, statuses and archive state. Archived
 * projects remain in the catalogue so historical associations keep a readable
 * label (the label carries a clear 「已归档」 suffix).
 */
final class ProjectDirectoryCatalogService implements ProjectDirectoryCatalog
{
    private ProjectService $projects;

    public function __construct(private readonly PDO $db)
    {
        $this->projects = new ProjectService($db);
    }

    public function projectCatalog(): array
    {
        $options = [];
        $labels = [];
        foreach ([false, true] as $archived) {
            foreach ($this->projects->list($archived) as $project) {
                $projectId = (int) $project['project_id'];
                $name = (string) $project['project_name'];
                $label = $archived ? $name . '（已归档）' : $name;
                $options[] = [
                    'value' => $projectId,
                    'label' => $label,
                    'status' => (string) $project['status'],
                    'archived' => $archived,
                ];
                $labels[$projectId] = $label;
            }
        }

        return ['options' => $options, 'labels' => $labels];
    }

    public function requireProject(int $projectId): array
    {
        if ($projectId < 1) {
            throw new HttpException('项目编号无效。', 422);
        }

        $statement = $this->db->prepare(
            'SELECT p.project_id, p.project_name, p.status,
                    EXISTS (
                        SELECT 1 FROM project_foundation_archive_records a
                        WHERE a.entity_type = \'project\'
                          AND a.entity_id = p.project_id
                          AND a.project_id = p.project_id
                    ) AS archived
             FROM Projects p
             WHERE p.project_id = :project_id'
        );
        $statement->execute(['project_id' => $projectId]);
        $project = $statement->fetch();
        if ($project === false) {
            throw new HttpException('项目不存在。', 404);
        }

        return [
            'project_id' => (int) $project['project_id'],
            'project_name' => (string) $project['project_name'],
            'status' => (string) $project['status'],
            'archived' => (bool) $project['archived'],
        ];
    }
}
