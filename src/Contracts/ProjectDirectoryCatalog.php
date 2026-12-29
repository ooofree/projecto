<?php
declare(strict_types=1);

namespace ProjectO\Contracts;

use ProjectO\HttpException;

/**
 * Read-only public contract for the project directory (active and archived
 * projects plus their display names).
 *
 * The core owns this interface so plugins that keep cross-project personal or
 * reference data can offer an optional project association without reading
 * another plugin's tables. `project.foundation` provides the implementation;
 * consumers depend on this interface only.
 *
 * Access is still governed by the caller: callers must require the relevant
 * project permission before exposing options or accepting a project ID. The
 * contract only proves that the project exists and supplies its label; it does
 * not grant membership or data access.
 */
interface ProjectDirectoryCatalog
{
    /**
     * Projects selectable for an association, plus labels for every project
     * (archived included) so existing records keep a readable name.
     *
     * Options are safe to feed into a selection control. Archived projects are
     * included and marked `archived` so historical records can still be tagged
     * or corrected deliberately; callers that only want active options can
     * filter on that flag.
     *
     * @return array{
     *     options: list<array{
     *         value: int,
     *         label: string,
     *         status: string,
     *         archived: bool
     *     }>,
     *     labels: array<int, string>
     * }
     */
    public function projectCatalog(): array;

    /**
     * Resolve one project by ID, active or archived.
     *
     * @return array{project_id: int, project_name: string, status: string, archived: bool}
     * @throws HttpException when the project does not exist
     */
    public function requireProject(int $projectId): array;
}
