<?php
declare(strict_types=1);

namespace ProjectO\Plugin;

/**
 * Optional plugin capability: publish read-only project-home figures for the
 * project cockpit. The core only collects and lightly validates the rows; the
 * yardstick, the permission gate and the route a row links to stay owned by the
 * plugin that reports them.
 *
 * A provider returns an empty array when the viewer may not see its figures, so
 * a missing metric simply renders nothing instead of a zero. Values are already
 * formatted for display by the provider (e.g. "126" or "61 / 84"), because only
 * the owner knows whether a figure is a count, a rate or a missing-data state.
 */
interface ProjectHomeSummaryProvider
{
    /**
     * @return array{
     *     metrics?: list<array{key: string, label: string, value: string, note?: string, tone?: string, page?: string}>,
     *     tasks?: list<array{key: string, title: string, count?: int, note?: string, tone?: string, page?: string}>,
     *     costs?: list<array{label: string, value: string, note?: string, tone?: string}>
     * }
     */
    public function projectHomeSummary(int $projectId): array;
}