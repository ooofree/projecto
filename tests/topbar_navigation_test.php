<?php
declare(strict_types=1);

/**
 * 顶栏业务区导航（TopbarNavigation）归属测试。
 *
 * 锁定一条规则：顶栏只显示当前页所属业务区的同级入口，业务区、顺序与名称
 * 完全取自左侧栏的同一份声明；下级页回落到父入口所在业务区。
 */

use ProjectO\Navigation\TopbarNavigation;

require dirname(__DIR__) . '/vendor/autoload.php';

function navCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$groups = [
    'projects' => '项目管理',
    'materials' => '材料管理',
    'supply' => '供应链管理',
    'bom' => 'BOM 与成本管理',
    'estimates' => '材料测算与汇总',
    'actuals' => '实际成本',
    'collab' => '工程协同',
    'construction' => '施工管理',
    'settings' => '基础设置',
];
$grouped = [
    'projects' => [
        ['page' => 'projects', 'label' => '项目首页'],
        ['page' => 'spaces', 'label' => '项目空间'],
        ['page' => 'tender-list', 'label' => '招标清单'],
        ['page' => 'boq-progress', 'label' => '清单进度'],
        ['page' => 'cost-comparison', 'label' => '清单成本对比'],
    ],
    'materials' => [
        ['page' => 'materials', 'label' => '材料管理'],
        ['page' => 'auxiliary-materials', 'label' => '辅材目录'],
        ['page' => 'samples', 'label' => '样品跟踪'],
    ],
    'supply' => [
        ['page' => 'suppliers', 'label' => '供应商管理'],
        ['page' => 'brands', 'label' => '品牌管理'],
        ['page' => 'supplier-materials', 'label' => '供应商材料'],
        ['page' => 'quotations', 'label' => '供应商报价'],
    ],
    'bom' => [
        ['page' => 'bom-home', 'label' => 'BOM 首页'],
        ['page' => 'costings', 'label' => 'BOM 组价'],
        ['page' => 'cost-prices', 'label' => '成本价'],
        ['page' => 'cost-catalog', 'label' => '资源目录'],
        ['page' => 'cost-baselines', 'label' => '共享基准价'],
    ],
    'estimates' => [
        ['page' => 'demand-summary', 'label' => '子材料数量汇总'],
        ['page' => 'material-cost-summary', 'label' => '材料成本汇总'],
        ['page' => 'estimates', 'label' => '材料测算'],
    ],
    'actuals' => [
        ['page' => 'actual-costs', 'label' => '实际费用'],
    ],
    'collab' => [
        ['page' => 'documents', 'label' => '文档管理'],
        ['page' => 'issues', 'label' => '问题管理'],
        ['page' => 'rfis', 'label' => 'RFI 管理'],
    ],
    'construction' => [
        ['page' => 'closeouts', 'label' => '工程消项'],
        ['page' => 'labor-actuals', 'label' => '工人录入'],
        ['page' => 'labor-crews', 'label' => '施工班组'],
        ['page' => 'labor-crew-types', 'label' => '工种目录'],
    ],
    'settings' => [
        ['page' => 'admin', 'label' => '系统设置'],
        ['page' => 'document-settings', 'label' => '文档设置'],
    ],
];

$pagesOf = static function (array $nav): array {
    return array_map(static fn (array $item): string => $item['page'], $nav['items']);
};

// 1. 材料测算：顶栏必须出现同组的三个入口，而不是材料目录那一组。
$estimatesNav = TopbarNavigation::build('estimates', $grouped, $groups);
navCheck(
    $estimatesNav['group'] === 'estimates'
        && $estimatesNav['label'] === '材料测算与汇总'
        && $estimatesNav['current'] === 'estimates'
        && $pagesOf($estimatesNav) === ['demand-summary', 'material-cost-summary', 'estimates'],
    '材料测算页的顶栏必须是「子材料数量汇总 / 材料成本汇总 / 材料测算」，且按侧栏顺序。'
);
navCheck(
    !in_array('materials', $pagesOf($estimatesNav), true)
        && !in_array('quotations', $pagesOf($estimatesNav), true)
        && !in_array('tender-list', $pagesOf($estimatesNav), true),
    '材料测算页的顶栏不得混入材料目录、供应商报价或招标清单。'
);

// 2. 材料目录页反过来也不带测算入口。
$materialsNav = TopbarNavigation::build('materials', $grouped, $groups);
navCheck(
    $materialsNav['label'] === '材料管理'
        && $pagesOf($materialsNav) === ['materials', 'auxiliary-materials', 'samples'],
    '材料管理页的顶栏只能是材料管理三项。'
);

// 3. 逐页穷举：每个侧栏入口都解析回它自己所在的业务区，且拿到同组同序的入口。
foreach ($grouped as $groupKey => $items) {
    $expectedPages = array_map(static fn (array $item): string => $item['page'], $items);
    foreach ($items as $item) {
        $nav = TopbarNavigation::build($item['page'], $grouped, $groups);
        navCheck(
            $nav['group'] === $groupKey
                && $nav['label'] === $groups[$groupKey]
                && $nav['current'] === $item['page']
                && $pagesOf($nav) === $expectedPages,
            '入口 ' . $item['page'] . ' 必须解析到业务区 ' . $groupKey . ' 并按侧栏顺序列出同组入口。'
        );
    }
}

// 4. 没有独立侧栏条目的下级页回落父入口，业务区不变。
$aliasCases = [
    'costing-detail' => ['bom', 'costings'],
    'cost-comparison-discipline' => ['projects', 'cost-comparison'],
    'issue-browser' => ['collab', 'issues'],
    'material-detail' => ['materials', 'materials'],
    'brand-detail' => ['supply', 'brands'],
    'supplier-material-edit' => ['supply', 'supplier-materials'],
    'closeout-items' => ['construction', 'closeouts'],
    'closeout-item' => ['construction', 'closeouts'],
    'labor-crew-share' => ['construction', 'labor-crews'],
    'reimbursement-detail' => ['personal', 'reimbursements'],
];
foreach ($aliasCases as $alias => [$expectedGroup, $expectedCurrent]) {
    $nav = TopbarNavigation::build($alias, $grouped, $groups);
    navCheck(
        $nav['current'] === $expectedCurrent,
        '下级页 ' . $alias . ' 必须回落到入口 ' . $expectedCurrent . '。'
    );
    if ($expectedGroup !== 'personal') {
        navCheck($nav['group'] === $expectedGroup, '下级页 ' . $alias . ' 必须留在业务区 ' . $expectedGroup . '。');
    }
}
navCheck(
    $pagesOf(TopbarNavigation::build('costing-detail', $grouped, $groups)) === $pagesOf(TopbarNavigation::build('costings', $grouped, $groups)),
    'BOM 组价详情页的顶栏必须与 BOM 组价页完全一致。'
);

// 5. 单入口业务区照样只列自己；不属于任何业务区的页面（个人设置）不输出导航。
$actualsNav = TopbarNavigation::build('actual-costs', $grouped, $groups);
navCheck(
    $actualsNav['group'] === 'actuals' && $pagesOf($actualsNav) === ['actual-costs'],
    '实际费用必须独立成一个业务区，不并入 BOM 组价。'
);
$profileNav = TopbarNavigation::build('profile', $grouped, $groups);
navCheck(
    $profileNav['items'] === [] && $profileNav['label'] === '' && $profileNav['group'] === '',
    '没有业务区归属的页面不输出顶栏导航。'
);

// 6. 权限过滤后的空组不会凭空造出入口。
$filtered = $grouped;
$filtered['estimates'] = [];
navCheck(
    TopbarNavigation::build('estimates', $filtered, $groups)['items'] === [],
    '当前用户看不到本组任何入口时，顶栏导航必须为空。'
);

echo "Topbar navigation test passed.\n";
