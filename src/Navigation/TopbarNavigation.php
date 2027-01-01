<?php
declare(strict_types=1);

namespace ProjectO\Navigation;

/**
 * 顶栏业务区导航（V2.2-R3）。
 *
 * 左侧栏和顶栏是同一套信息架构的两种呈现：侧栏按业务区列出全部入口，顶栏只列
 * 当前页所属业务区的同级入口，并用业务区名做小标签。归属只在这里解析一次，
 * 页面视图不再各自维护一份入口数组——同一批入口不会在不同页漂移，也不会因为
 * 每页各写一份而重复调用权限查询（侧栏聚合已经付过这次查询）。
 *
 * 这里只做「当前页 → 业务区」的映射与取数，不加授权：传入的分组入口已经由
 * 各插件按权限过滤，路由侧仍然各自校验。
 */
final class TopbarNavigation
{
    /**
     * 没有独立侧栏条目的下级页 → 所属侧栏入口。
     *
     * 详情页、回收站、浏览页、单专业报表这类页面在侧栏里不单独占一行，但仍属于
     * 父入口所在的业务区，顶栏高亮也回落到父入口。
     */
    public const PAGE_ALIASES = [
        'costing-detail' => 'costings',
        'cost-comparison-discipline' => 'cost-comparison',
        'issue-browser' => 'issues',
        'material-detail' => 'materials',
        'brand-detail' => 'brands',
        'supplier-material-edit' => 'supplier-materials',
        'closeout-items' => 'closeouts',
        'closeout-select' => 'closeouts',
        'closeout-item' => 'closeouts',
        'labor-crew-share' => 'labor-crews',
        'labor-crew-share-image' => 'labor-crews',
        'reimbursement-detail' => 'reimbursements',
    ];

    /**
     * @param string $page 当前 ?page= 值（可以是下级页）
     * @param array<string, list<array<string, mixed>>> $grouped 业务区 => 已过滤的入口（按侧栏顺序）
     * @param array<string, string> $groups 业务区 => 中文名（数组顺序即侧栏顺序）
     * @param array<string, string> $aliases 下级页 => 侧栏入口
     * @return array{group: string, label: string, current: string, items: list<array{page: string, label: string}>}
     */
    public static function build(
        string $page,
        array $grouped,
        array $groups,
        array $aliases = self::PAGE_ALIASES
    ): array {
        $current = (string) ($aliases[$page] ?? $page);

        foreach ($groups as $groupKey => $groupLabel) {
            foreach ($grouped[$groupKey] ?? [] as $item) {
                if ((string) ($item['page'] ?? '') !== $current) {
                    continue;
                }

                $items = [];
                foreach ($grouped[$groupKey] as $sibling) {
                    $siblingPage = (string) ($sibling['page'] ?? '');
                    $siblingLabel = (string) ($sibling['label'] ?? '');
                    if ($siblingPage === '' || $siblingLabel === '') {
                        continue;
                    }
                    $items[] = ['page' => $siblingPage, 'label' => $siblingLabel];
                }

                return [
                    'group' => (string) $groupKey,
                    'label' => (string) $groupLabel,
                    'current' => $current,
                    'items' => $items,
                ];
            }
        }

        return ['group' => '', 'label' => '', 'current' => $current, 'items' => []];
    }
}
