<?php
// Menu items and permission gates stay owned by this plugin ($nav comes from
// MaterialManagementPlugin). The shared partial only renders the structure.
$navItems = [];
foreach ([
    ['projects', 'projects', '项目首页'],
    ['materials', 'materials', '材料管理'],
    ['brands', 'brands', '品牌'],
    ['auxiliaries', 'auxiliary-materials', '辅材'],
    ['suppliers', 'suppliers', '供应商'],
    ['supplierMaterials', 'supplier-materials', '供应商材料'],
    ['quotations', 'quotations', '报价'],
    ['tenders', 'tender-list', '招标清单'],
    ['boqProgress', 'boq-progress', '清单进度'],
    ['costComparison', 'cost-comparison', '清单成本对比'],
    ['samples', 'samples', '样品跟踪'],
] as [$key, $page, $label]) {
    if (!empty($nav[$key])) {
        $navItems[] = ['page' => $page, 'label' => $label];
    }
}
$navCurrent = (string) ($_GET['page'] ?? '');
// 单专业三价页是「清单成本对比」的下级页，模块内导航高亮回父入口。
if ($navCurrent === 'cost-comparison-discipline') {
    $navCurrent = 'cost-comparison';
}
$navLabel = '材料管理';
require dirname(__DIR__, 3) . '/views/partials/module_nav.php';