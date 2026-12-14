<?php
declare(strict_types=1);

namespace ProjectO\Contracts;

interface LaborCrewCatalog
{
    /**
     * @return list<array{crew_id: int, crew_name: string, crew_type_name: string}>
     */
    public function activeCrews(int $projectId): array;

    /**
     * Includes archived crews for existing historical records.
     *
     * @return array{crew_id: int, crew_name: string, crew_type_name: string, is_active: bool}|null
     */
    public function findCrew(int $projectId, int $crewId): ?array;
}
