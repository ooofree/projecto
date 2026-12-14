<?php
declare(strict_types=1);

namespace ProjectO\Modules\LaborCrew;

use PDO;
use ProjectO\Contracts\LaborCrewCatalog;

final class LaborCrewCatalogService implements LaborCrewCatalog
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function activeCrews(int $projectId): array
    {
        $statement = $this->db->prepare(
            'SELECT c.crew_id, c.crew_name, t.type_name AS crew_type_name
             FROM Labor_Crews c
             JOIN Labor_Crew_Types t ON t.crew_type_id = c.crew_type_id
             WHERE c.project_id = :project_id AND c.is_active = 1
             ORDER BY t.sort_order, t.type_name, c.crew_name, c.crew_id'
        );
        $statement->execute(['project_id' => $projectId]);

        return array_map(
            static fn (array $row): array => [
                'crew_id' => (int) $row['crew_id'],
                'crew_name' => (string) $row['crew_name'],
                'crew_type_name' => (string) $row['crew_type_name'],
            ],
            $statement->fetchAll()
        );
    }

    public function findCrew(int $projectId, int $crewId): ?array
    {
        $statement = $this->db->prepare(
            'SELECT c.crew_id, c.crew_name, c.is_active, t.type_name AS crew_type_name
             FROM Labor_Crews c
             JOIN Labor_Crew_Types t ON t.crew_type_id = c.crew_type_id
             WHERE c.project_id = :project_id AND c.crew_id = :crew_id'
        );
        $statement->execute(['project_id' => $projectId, 'crew_id' => $crewId]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'crew_id' => (int) $row['crew_id'],
            'crew_name' => (string) $row['crew_name'],
            'crew_type_name' => (string) $row['crew_type_name'],
            'is_active' => (bool) $row['is_active'],
        ];
    }
}
