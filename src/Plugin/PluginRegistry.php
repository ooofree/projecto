<?php
declare(strict_types=1);

namespace ProjectO\Plugin;

use PDO;
use PDOException;
use ProjectO\Storage\ObjectStorageInterface;
use RuntimeException;

final class PluginRegistry
{
    private array $routes = [];
    private array $publicRoutes = [];
    private array $permissions = [];
    private array $permissionNames = [];
    private array $migrations = [];
    private array $assets = [];
    private array $manifests = [];
    private array $enabledStates = [];
    private array $sidebarItems = [];
    private array $projectDirectory = [];
    /** @var list<array{plugin: string, provider: ProjectProgressProvider}> */
    private array $progressProviders = [];
    /** @var list<array{plugin: string, provider: ProjectHomeSummaryProvider}> */
    private array $homeProviders = [];
    private PluginEventBus $eventBus;
    private PluginServiceRegistry $services;

    public function __construct(
        private readonly PDO $db,
        string $modulesDirectory,
        private readonly ?ObjectStorageInterface $objectStorage = null
    )
    {
        $this->eventBus = new PluginEventBus();
        $this->services = new PluginServiceRegistry();
        $this->permissionNames['manage_platform'] = true;
        $manifests = [];
        $states = $db->query('SELECT plugin_id, is_enabled FROM Plugin_States')->fetchAll();
        foreach ($states as $state) {
            $this->enabledStates[(string) $state['plugin_id']] = (bool) $state['is_enabled'];
        }

        foreach (glob($modulesDirectory . '/*/plugin.json') ?: [] as $manifestPath) {
            $contents = file_get_contents($manifestPath);
            if ($contents === false) {
                throw new RuntimeException('Unable to read plugin manifest: ' . $manifestPath);
            }

            $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || !isset($manifest['id'], $manifest['class'])) {
                throw new RuntimeException('Invalid plugin manifest: ' . $manifestPath);
            }
            if (isset($manifests[$manifest['id']])) {
                throw new RuntimeException('Duplicate plugin ID: ' . $manifest['id'] . '.');
            }

            $manifest['directory'] = dirname($manifestPath);
            $manifests[$manifest['id']] = $manifest;
        }

        $this->manifests = $manifests;
        foreach ($this->orderedPluginIds($manifests) as $id) {
            $manifest = $manifests[$id];
            $enabled = $this->isEnabled($id);
            if (!$enabled) {
                continue;
            }

            foreach ($manifest['requires'] ?? [] as $dependency) {
                if ($dependency !== 'platform.core' && !isset($manifests[$dependency])) {
                    throw new RuntimeException("Plugin {$id} requires missing plugin {$dependency}.");
                }
                if (
                    $dependency !== 'platform.core'
                    && !$this->isEnabled($dependency)
                ) {
                    throw new RuntimeException("Plugin {$id} requires disabled plugin {$dependency}.");
                }
            }

            $class = $manifest['class'];
            if (!class_exists($class)) {
                throw new RuntimeException("Plugin class {$class} could not be loaded.");
            }

            // Contract wiring is manifest-declared so cross-plugin access stays
            // auditable: "uses" lists the core interfaces this plugin consumes.
            $uses = $manifest['uses'] ?? [];
            if (!is_array($uses)) {
                throw new RuntimeException("Plugin {$id} declares an invalid contract list.");
            }
            foreach ($uses as $contract) {
                if (!is_string($contract) || !interface_exists($contract)) {
                    throw new RuntimeException("Plugin {$id} declares an unknown service contract.");
                }
                if (!str_starts_with($contract, 'ProjectO\\Contracts\\')) {
                    throw new RuntimeException("Plugin {$id} may only use core-owned service contracts.");
                }
            }
            $this->services->declare($id, $uses);

            $plugin = new $class(new PluginContext(
                $db,
                $manifest['directory'],
                $this->objectStorage,
                $this->eventBus,
                $this->services->forPlugin($id),
                fn (string $pluginId, string $file): string => $this->assetVersion($pluginId, $file)
            ));
            if (!$plugin instanceof PluginInterface) {
                throw new RuntimeException("Plugin {$id} must implement PluginInterface.");
            }

            // V2.1 sidebar: plugins opt in by declaring their own project-level
            // menu items. The core only validates shape and aggregates; the
            // permission gates inside sidebarItems() stay owned by the plugin.
            if ($plugin instanceof SidebarNavigationProvider) {
                foreach ($plugin->sidebarItems() as $item) {
                    if (
                        !is_array($item)
                        || !isset($item['group'], $item['page'], $item['label'])
                        || !is_string($item['group']) || $item['group'] === ''
                        || !is_string($item['page']) || preg_match('/^[a-z0-9-]+$/', $item['page']) !== 1
                        || !is_string($item['label']) || $item['label'] === ''
                    ) {
                        throw new RuntimeException("Plugin {$id} declares an invalid sidebar item.");
                    }
                    $this->sidebarItems[] = $item;
                }
            }

            // V2.1 top-bar switcher: the project directory is published by its
            // owning plugin (project.foundation) with its own permission gate.
            if ($plugin instanceof ProjectDirectoryProvider) {
                foreach ($plugin->projectDirectory() as $entry) {
                    if (
                        !is_array($entry)
                        || !isset($entry['project_id'], $entry['project_name'], $entry['status'])
                        || !is_int($entry['project_id'])
                        || !is_string($entry['project_name'])
                        || !is_string($entry['status'])
                    ) {
                        throw new RuntimeException("Plugin {$id} declares an invalid project directory entry.");
                    }
                    $this->projectDirectory[] = $entry;
                }
            }

            // V2.1 project-home cards: progress providers are collected here
            // but queried lazily (projectProgress()) so only the project list
            // pays for the aggregate; each provider keeps its own permission
            // gate and its own progress yardstick.
            if ($plugin instanceof ProjectProgressProvider) {
                $this->progressProviders[] = ['plugin' => $id, 'provider' => $plugin];
            }

            // V2.2 project cockpit: each module contributes its own read-only
            // figures (counts, pending work, cost-layer status). Collected here
            // but queried lazily by projectHomeSummary().
            if ($plugin instanceof ProjectHomeSummaryProvider) {
                $this->homeProviders[] = ['plugin' => $id, 'provider' => $plugin];
            }

            // "provides" publishes this plugin's implementation of a core
            // contract; the core validates the shape, never the business logic.
            foreach ($manifest['provides'] ?? [] as $contract) {
                if (!is_string($contract) || !interface_exists($contract)) {
                    throw new RuntimeException("Plugin {$id} declares an unknown provided contract.");
                }
                if (!str_starts_with($contract, 'ProjectO\\Contracts\\')) {
                    throw new RuntimeException("Plugin {$id} may only provide core-owned service contracts.");
                }
                if (!$plugin instanceof ServicePublisher) {
                    throw new RuntimeException("Plugin {$id} must implement ServicePublisher to provide contracts.");
                }
                $this->services->publish($id, $contract, $plugin->publishedService($contract));
            }

            // "emits" is documentation of the events a plugin announces; the
            // core validates the shape so manifests stay machine-checkable.
            foreach ($manifest['emits'] ?? [] as $event) {
                if (!is_string($event) || preg_match('/^[a-z0-9_.]+$/', $event) !== 1) {
                    throw new RuntimeException("Plugin {$id} declares an invalid emitted event.");
                }
            }

            // Manifest-declared subscriptions keep cross-plugin wiring visible
            // and auditable: event name => handler on this plugin.
            foreach ($manifest['subscribes'] ?? [] as $event => $handler) {
                if (!is_string($event) || $event === '' || !is_string($handler) || $handler === '') {
                    throw new RuntimeException("Plugin {$id} declares an invalid event subscription.");
                }
                $this->eventBus->subscribe($event, static function (array $payload) use ($plugin, $handler): void {
                    $plugin->dispatch($handler, $payload);
                });
            }

            foreach ($manifest['routes'] ?? [] as $route => $handler) {
                if (isset($this->routes[$route])) {
                    throw new RuntimeException("Duplicate plugin route: {$route}.");
                }
                $this->routes[$route] = [$plugin, $handler];
            }

            // Opt-in public routes: only these GET pages may be served without
            // a signed-in session. Disabled plugins contribute no routes at
            // all, so their public pages disappear with the plugin.
            foreach ($manifest['public_routes'] ?? [] as $route) {
                if (!is_string($route) || preg_match('/^GET [a-z0-9._-]+$/', $route) !== 1) {
                    throw new RuntimeException("Plugin {$id} declares an invalid public route.");
                }
                if (!isset($this->routes[$route])) {
                    throw new RuntimeException("Plugin {$id} public route {$route} is not a registered GET route.");
                }
                $this->publicRoutes[$route] = true;
            }

            foreach ($manifest['permissions'] ?? [] as $permission) {
                if (!isset($permission['name'], $permission['display_name'])) {
                    throw new RuntimeException("Plugin {$id} declares an invalid permission.");
                }
                if (isset($this->permissionNames[$permission['name']])) {
                    throw new RuntimeException(
                        "Duplicate plugin permission: {$permission['name']}."
                    );
                }
                $this->permissionNames[$permission['name']] = true;
                $permission['module'] = $manifest['name'] ?? $id;
                $this->permissions[] = $permission;
            }

            $moduleDirectory = realpath($manifest['directory']);
            if ($moduleDirectory === false) {
                throw new RuntimeException("Plugin {$id} directory could not be resolved.");
            }

            // Opt-in static assets. Only manifest-declared files inside the
            // plugin's own public directory are ever served, so the route can
            // never be turned into arbitrary file read.
            foreach ($manifest['assets'] ?? [] as $asset) {
                if (!is_string($asset) || preg_match('/^[a-z0-9._-]+\.(css|js)$/', $asset) !== 1) {
                    throw new RuntimeException("Plugin {$id} declares an invalid asset name.");
                }
                $assetPath = realpath($moduleDirectory . '/public/' . $asset);
                $publicDirectory = realpath($moduleDirectory . '/public');
                if (
                    $assetPath === false
                    || $publicDirectory === false
                    || !str_starts_with($assetPath, $publicDirectory . DIRECTORY_SEPARATOR)
                    || !is_file($assetPath)
                ) {
                    throw new RuntimeException("Plugin {$id} asset {$asset} is missing.");
                }
                $this->assets[$id . '/' . $asset] = $assetPath;
            }
            foreach ($manifest['migrations'] ?? [] as $migrationDirectory) {
                if (!is_string($migrationDirectory) || $migrationDirectory === '') {
                    throw new RuntimeException("Plugin {$id} declares an invalid migration directory.");
                }

                $resolvedDirectory = realpath($moduleDirectory . DIRECTORY_SEPARATOR . $migrationDirectory);
                if (
                    $resolvedDirectory === false
                    || !str_starts_with($resolvedDirectory, $moduleDirectory . DIRECTORY_SEPARATOR)
                    || !is_dir($resolvedDirectory)
                ) {
                    throw new RuntimeException("Plugin {$id} migration directory is invalid.");
                }

                foreach (glob($resolvedDirectory . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $migrationPath) {
                    $migrationKey = $id . '/' . basename($migrationPath);
                    if (isset($this->migrations[$migrationKey])) {
                        throw new RuntimeException("Duplicate plugin migration: {$migrationKey}.");
                    }
                    $this->migrations[$migrationKey] = $migrationPath;
                }
            }
        }
    }

    public function dispatch(string $method, string $route, array $input): ?PluginResponse
    {
        $key = strtoupper($method) . ' ' . $route;
        if (!isset($this->routes[$key])) {
            return null;
        }

        [$plugin, $handler] = $this->routes[$key];
        return $plugin->dispatch($handler, $input);
    }

    /** Whether the manifest explicitly exposes this GET route without login. */
    public function isPublicRoute(string $method, string $route): bool
    {
        return strtoupper($method) === 'GET'
            && isset($this->publicRoutes['GET ' . $route]);
    }

    public function permissions(): array
    {
        return $this->permissions;
    }

    /**
     * Aggregated project-sidebar entries declared by enabled plugins (V2.1).
     * Order follows plugin dependency order, then each plugin's declaration
     * order. Disabled plugins contribute nothing, so their entries disappear
     * together with their routes.
     */
    public function sidebarItems(): array
    {
        return $this->sidebarItems;
    }

    /** Project directory published by enabled plugins for the top-bar switcher. */
    public function projectDirectory(): array
    {
        return $this->projectDirectory;
    }

    /**
     * Aggregated project progress contributed by enabled plugins, keyed by
     * project id. Numbers from several providers are summed, so a future
     * yardstick (e.g. WBS tasks) can publish into the same card without the
     * core having to know where they came from.
     *
     * @return array<int, array{plan_count: int, item_total: int, item_closed: int, qty_total: float, qty_closed: float, qty_submitted: float}>
     */
    public function projectProgress(): array
    {
        $projects = [];
        foreach ($this->progressProviders as $entry) {
            foreach ($entry['provider']->projectProgress() as $row) {
                if (!is_array($row) || !isset($row['project_id']) || !is_int($row['project_id']) || $row['project_id'] < 1) {
                    throw new RuntimeException(
                        "Plugin {$entry['plugin']} declares an invalid project progress entry."
                    );
                }
                foreach (['plan_count', 'item_total', 'item_closed'] as $key) {
                    if (!isset($row[$key]) || !is_int($row[$key]) || $row[$key] < 0) {
                        throw new RuntimeException(
                            "Plugin {$entry['plugin']} declares an invalid project progress entry."
                        );
                    }
                }
                foreach (['qty_total', 'qty_closed', 'qty_submitted'] as $key) {
                    if (!isset($row[$key]) || !is_numeric($row[$key]) || (float) $row[$key] < 0) {
                        throw new RuntimeException(
                            "Plugin {$entry['plugin']} declares an invalid project progress entry."
                        );
                    }
                }

                $projectId = $row['project_id'];
                $projects[$projectId] ??= [
                    'plan_count' => 0,
                    'item_total' => 0,
                    'item_closed' => 0,
                    'qty_total' => 0.0,
                    'qty_closed' => 0.0,
                    'qty_submitted' => 0.0,
                ];
                $projects[$projectId]['plan_count'] += $row['plan_count'];
                $projects[$projectId]['item_total'] += $row['item_total'];
                $projects[$projectId]['item_closed'] += $row['item_closed'];
                $projects[$projectId]['qty_total'] += (float) $row['qty_total'];
                $projects[$projectId]['qty_closed'] += (float) $row['qty_closed'];
                $projects[$projectId]['qty_submitted'] += (float) $row['qty_submitted'];
            }
        }

        return $projects;
    }

    public function migrations(): array
    {
        return $this->migrations;
    }

    /**
     * Aggregated project-cockpit figures for one project, contributed by the
     * enabled plugins that implement ProjectHomeSummaryProvider.
     *
     * The core never computes a business number: it validates the row shape and
     * concatenates the sections in plugin dependency order. Providers keep their
     * own permission gates, so an unauthorized module contributes nothing.
     *
     * @return array{metrics: list<array<string,mixed>>, tasks: list<array<string,mixed>>, costs: list<array<string,mixed>>}
     */
    public function projectHomeSummary(int $projectId): array
    {
        $summary = ['metrics' => [], 'tasks' => [], 'costs' => []];
        if ($projectId < 1) {
            return $summary;
        }

        foreach ($this->homeProviders as $entry) {
            // A plugin can be enabled before its migrations run (the BOM module
            // already surfaces that state on its own pages). A missing table must
            // degrade this one section, not take down the whole home page, so a
            // database error is logged and the provider contributes nothing.
            // Programming errors are not caught.
            try {
                $contribution = $entry['provider']->projectHomeSummary($projectId);
            } catch (PDOException $exception) {
                error_log(sprintf(
                    'project home summary skipped for plugin %s: %s',
                    $entry['plugin'],
                    $exception->getMessage()
                ));
                continue;
            }
            if (!is_array($contribution)) {
                throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary.");
            }
            foreach (['metrics', 'tasks', 'costs'] as $section) {
                if (!array_key_exists($section, $contribution)) {
                    continue;
                }
                if (!is_array($contribution[$section])) {
                    throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary.");
                }
                foreach ($contribution[$section] as $row) {
                    if (!is_array($row)) {
                        throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary row.");
                    }
                    $labelKey = $section === 'tasks' ? 'title' : 'label';
                    if (!isset($row[$labelKey]) || !is_string($row[$labelKey]) || trim($row[$labelKey]) === '') {
                        throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary row.");
                    }
                    if ($section !== 'tasks' && (!isset($row['value']) || !is_string($row['value']))) {
                        throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary row.");
                    }
                    if ($section === 'tasks' && isset($row['count']) && !is_int($row['count'])) {
                        throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary row.");
                    }
                    if (isset($row['page']) && (!is_string($row['page']) || preg_match('/^[a-z0-9-]+$/', $row['page']) !== 1)) {
                        throw new RuntimeException("Plugin {$entry['plugin']} declares an invalid project home summary row.");
                    }
                    $summary[$section][] = $row;
                }
            }
        }

        return $summary;
    }

    /**
     * Resolve a manifest-declared plugin asset to an absolute path.
     *
     * Returns null when the plugin is disabled or the file was not declared, so
     * callers answer 404 instead of probing the filesystem.
     */
    public function assetPath(string $pluginId, string $file): ?string
    {
        if (!$this->isEnabled($pluginId)) {
            return null;
        }

        return $this->assets[$pluginId . '/' . $file] ?? null;
    }

    /** Content fingerprint used to cache-bust a declared plugin asset. */
    public function assetVersion(string $pluginId, string $file): string
    {
        $path = $this->assetPath($pluginId, $file);
        if ($path === null) {
            return '0';
        }
        $mtime = @filemtime($path);
        $size = @filesize($path);

        return substr(sha1(($mtime === false ? 0 : $mtime) . ':' . ($size === false ? 0 : $size)), 0, 10);
    }

    public function catalog(): array
    {
        $plugins = [];
        foreach ($this->manifests as $id => $manifest) {
            $plugins[] = [
                'id' => $id,
                'name' => (string) ($manifest['name'] ?? $id),
                'version' => (string) ($manifest['version'] ?? 'unknown'),
                'enabled' => $this->isEnabled($id),
                'required' => ($manifest['required'] ?? false) === true,
                'requires' => $manifest['requires'] ?? [],
            ];
        }

        return $plugins;
    }

    private function orderedPluginIds(array $manifests): array
    {
        $ordered = [];
        $visited = [];
        $visiting = [];
        $visit = function (string $pluginId) use (&$visit, &$ordered, &$visited, &$visiting, $manifests): void {
            if (isset($visited[$pluginId])) {
                return;
            }
            if (isset($visiting[$pluginId])) {
                throw new RuntimeException('Plugin dependency cycle detected at ' . $pluginId . '.');
            }
            $visiting[$pluginId] = true;
            foreach ($manifests[$pluginId]['requires'] ?? [] as $dependency) {
                if ($dependency !== 'platform.core' && isset($manifests[$dependency])) {
                    $visit($dependency);
                }
            }
            unset($visiting[$pluginId]);
            $visited[$pluginId] = true;
            $ordered[] = $pluginId;
        };

        foreach (array_keys($manifests) as $pluginId) {
            $visit($pluginId);
        }
        return $ordered;
    }

    public function setEnabled(string $pluginId, bool $enabled): void
    {
        if (!isset($this->manifests[$pluginId])) {
            throw new \ProjectO\HttpException('插件不存在。', 404);
        }

        $manifest = $this->manifests[$pluginId];
        if (!$enabled && ($manifest['required'] ?? false) === true) {
            throw new \ProjectO\HttpException('必需插件不可停用。', 422);
        }

        if ($enabled) {
            foreach ($manifest['requires'] ?? [] as $dependency) {
                if ($dependency !== 'platform.core' && !isset($this->manifests[$dependency])) {
                    throw new \ProjectO\HttpException('缺少必需插件：' . $dependency, 422);
                }
                if ($dependency !== 'platform.core' && !$this->isEnabled($dependency)) {
                    throw new \ProjectO\HttpException('请先启用依赖插件：' . $dependency, 422);
                }
            }
        } else {
            foreach ($this->manifests as $dependentId => $dependent) {
                if (
                    $dependentId !== $pluginId
                    && $this->isEnabled($dependentId)
                    && in_array($pluginId, $dependent['requires'] ?? [], true)
                ) {
                    throw new \ProjectO\HttpException(
                        '仍有已启用插件依赖此插件：' . $dependentId,
                        422
                    );
                }
            }
        }

        $select = $this->db->prepare('SELECT 1 FROM Plugin_States WHERE plugin_id = :plugin_id');
        $select->execute(['plugin_id' => $pluginId]);
        if ($select->fetchColumn() === false) {
            $write = $this->db->prepare(
                'INSERT INTO Plugin_States (plugin_id, is_enabled, updated_by)
                 VALUES (:plugin_id, :is_enabled, :updated_by)'
            );
        } else {
            $write = $this->db->prepare(
                'UPDATE Plugin_States
                 SET is_enabled = :is_enabled, updated_by = :updated_by
                 WHERE plugin_id = :plugin_id'
            );
        }
        $write->execute([
            'plugin_id' => $pluginId,
            'is_enabled' => $enabled ? 1 : 0,
            'updated_by' => (int) ($_SESSION['user_id'] ?? 0),
        ]);
        $this->enabledStates[$pluginId] = $enabled;

        // Let plugins withdraw or restore public artifacts. Listeners run after
        // the state is committed; failures are logged, never fatal.
        $emitted = [];
        $this->eventBus->emit(
            $enabled ? 'plugin.enabled' : 'plugin.disabled',
            ['plugin_id' => $pluginId],
            $emitted
        );
    }

    /** Publish a core-level domain event to subscribed plugins. */
    public function emit(string $event, array $payload = []): void
    {
        $emitted = [];
        $this->eventBus->emit($event, $payload, $emitted);
    }

    private function isEnabled(string $pluginId): bool
    {
        if (array_key_exists($pluginId, $this->enabledStates)) {
            return $this->enabledStates[$pluginId];
        }

        return ($this->manifests[$pluginId]['enabled'] ?? true) === true;
    }
}
