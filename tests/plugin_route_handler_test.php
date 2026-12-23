<?php
declare(strict_types=1);

/**
 * 路由清单与插件 dispatch 的一致性检查（2026-12-23 新增）。
 *
 * 背景：`GET cost-comparison-discipline` 在 plugin.json 里写成
 * `cost_comparison_discipline`，而 MaterialManagementPlugin::dispatch 里的分支是
 * `cost-comparison-discipline`，结果页面直接 404「未找到对应操作。」——测试全程直接调
 * service 与 view，绕过了路由表，所以没被发现。
 *
 * 这里做静态校验：每个 plugin.json 的每条路由，其 handler 必须在本插件 dispatch 的
 * match 分支里出现，否则就是永远打不开的页面/永远发不出的表单。
 */

require dirname(__DIR__) . '/vendor/autoload.php';

function routeCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$modulesDir = dirname(__DIR__) . '/modules';
$manifests = glob($modulesDir . '/*/plugin.json') ?: [];
routeCheck($manifests !== [], '没有找到任何 plugin.json');

$checkedRoutes = 0;
$failures = [];

foreach ($manifests as $manifestPath) {
    $raw = (string) file_get_contents($manifestPath);
    $manifest = json_decode($raw, true);
    routeCheck(is_array($manifest), 'plugin.json 不是合法 JSON：' . $manifestPath);

    $pluginId = (string) ($manifest['id'] ?? '');
    $classPath = (string) ($manifest['class'] ?? '');
    routeCheck($pluginId !== '' && $classPath !== '', 'plugin.json 缺 id/class：' . $manifestPath);

    $shortClass = substr($classPath, (int) strrpos('\\' . $classPath, '\\'));
    $shortClass = ltrim($shortClass, '\\');
    $sourcePath = dirname($manifestPath) . '/src/' . $shortClass . '.php';
    routeCheck(is_file($sourcePath), '插件源码不存在：' . $sourcePath);

    $source = (string) file_get_contents($sourcePath);
    $dispatchStart = strpos($source, 'public function dispatch(');
    routeCheck($dispatchStart !== false, $pluginId . ' 没有 dispatch() 方法');
    $dispatchBody = substr($source, $dispatchStart);

    foreach ((array) ($manifest['routes'] ?? []) as $route => $handler) {
        $checkedRoutes++;
        $needle = "'" . (string) $handler . "' =>";
        if (!str_contains($dispatchBody, $needle)) {
            $failures[] = $pluginId . ' 的路由 `' . $route . '` 映射到 `' . $handler
                . '`，但 ' . $shortClass . '::dispatch() 里没有 `' . $needle . '` 分支';
        }
    }
}

routeCheck($checkedRoutes >= 60, '路由数量异常（' . $checkedRoutes . '），plugin.json 可能没被正确读取');

if ($failures !== []) {
    throw new RuntimeException("路由与 dispatch 不一致：\n  - " . implode("\n  - ", $failures));
}

echo 'plugin_route_handler_test: OK（' . count($manifests) . ' 个插件 / ' . $checkedRoutes . " 条路由）\n";
