<?php
declare(strict_types=1);

namespace ProjectO\Modules\BomCosting;

use ProjectO\HttpException;
use ProjectO\Contracts\LaborPriceCatalog;
use ProjectO\Modules\MaterialManagement\MaterialCatalogService;
use ProjectO\Modules\MaterialManagement\TenderBoqService;
use ProjectO\Plugin\PluginContext;
use ProjectO\Plugin\PluginInterface;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Plugin\ProjectHomeSummaryProvider;
use ProjectO\Plugin\ServicePublisher;
use ProjectO\Plugin\SidebarNavigationProvider;
use ProjectO\Support;

final class BomCostingPlugin implements PluginInterface, ServicePublisher, SidebarNavigationProvider, ProjectHomeSummaryProvider
{
    private const SHARED_BASELINE_MIGRATION = 'bom.costing/202612140002_unify_auxiliary_catalog.sql';

    private CostingService $costings;
    private RecalcEngine $recalc;
    private ActualCostService $actuals;
    private ResourceCatalogService $catalog;
    private CostPriceService $costPrices;
    private SharedCostBaselineService $baselines;
    private PriceResolver $prices;
    private LaborPricingCatalogService $laborPricing;
    /** 清单项只读查询：组价页展示父材料挂接的清单特征描述，复用材料模块的服务，不自建查询。 */
    private TenderBoqService $boq;

    public function __construct(private readonly PluginContext $context)
    {
        $this->prices = new PriceResolver($context->db);
        $this->costings = new CostingService($context->db);
        $this->recalc = new RecalcEngine($context->db, $this->prices);
        $this->actuals = new ActualCostService($context->db);
        $this->catalog = new ResourceCatalogService($context->db);
        $this->costPrices = new CostPriceService($context->db);
        $this->baselines = new SharedCostBaselineService($context->db);
        $this->laborPricing = new LaborPricingCatalogService($context->db, $this->catalog, $this->prices);
        $this->boq = new TenderBoqService($context->db);
    }

    public function publishedService(string $contract): object
    {
        if ($contract !== LaborPriceCatalog::class) {
            throw new HttpException('未找到对应服务契约。', 404);
        }

        return $this->laborPricing;
    }

    public function dispatch(string $handler, array $input): PluginResponse
    {
        return match ($handler) {
            'bom-home' => $this->bomHome(),
            'costings' => $this->costingsIndex($input),
            'costing.detail' => $this->costingDetail($input),
            'costing.preview' => $this->previewCosting($input),
            'catalog.index' => $this->catalogIndex(),
            'prices.index' => $this->pricesIndex(),
            'baselines.index' => $this->baselinesIndex(),
            'actual.index' => $this->actualIndex(),
            'costing.create' => $this->createCosting($input),
            'resource.save' => $this->saveResource($input),
            'resource.delete' => $this->deleteResource($input),
            'composition.save' => $this->saveComposition($input),
            'composition.delete' => $this->deleteComposition($input),
            'quantities.save' => $this->saveQuantities($input),
            'costing.confirm' => $this->confirmCosting($input),
            'costing.recalc' => $this->recalcCosting($input),
            'catalog.save' => $this->saveCatalog($input),
            'catalog.delete' => $this->deleteCatalog($input),
            'price.save' => $this->savePrice($input),
            'price.delete' => $this->deletePrice($input),
            'baseline.save' => $this->saveBaseline($input),
            'baseline.delete' => $this->deleteBaseline($input),
            'actual.record.save' => $this->saveRecord($input),
            'actual.reversal.save' => $this->saveReversal($input),
            'actual.adjustment.save' => $this->saveAdjustment($input),
            'actual.allocation.save' => $this->saveAllocation($input),
            default => throw new HttpException('未找到对应操作。', 404),
        };
    }

    private function costingsIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        // 右栏成本预览：清单页只读当前态，不触发重算（重算发生在打开详情时）。
        // 未选中时右栏给出引导，和旧系统的“请点击左侧记录查看成本分析”一致。
        $selectedCosting = null;
        $preview = null;
        $previewNotice = null;
        $rawCostingId = $input['costing_id'] ?? null;
        if ($rawCostingId !== null && $rawCostingId !== '') {
            $this->requireSharedBaselineMigration();
            try {
                [$selectedCosting, $preview] = $this->costingWithPreview(
                    $projectId,
                    $this->requiredId($rawCostingId),
                    Support::nowLocal('Y-m-d')
                );
            } catch (HttpException $exception) {
                // 链接可能指向已删除的组价：清单页不该整页 404，右栏提示即可。
                if ($exception->statusCode !== 404) {
                    throw $exception;
                }
                $previewNotice = '该组价已不存在或已被删除，请在左侧清单中选择其他组价。';
            }
        }

        return $this->context->view('costings.php', [
            'title' => 'BOM 组价',
            'currentProject' => $project,
            'costings' => $this->costings->listCostings($projectId),
            'availableMaterials' => $this->costings->listAvailableMaterials($projectId),
            'selectedCosting' => $selectedCosting,
            'preview' => $preview,
            'previewNotice' => $previewNotice,
            'canEdit' => Support::hasPermission($this->context->db, 'edit_costings'),
            'nav' => $this->nav(),
        ]);
    }

    private function costingDetail(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $this->requireSharedBaselineMigration();

        // 打开详情即按当前有效输入补算一次（输入驱动自动重算，不退草稿）；
        // 并发冲突/锁占用不阻断页面渲染，保留当前态供查看，可手动再算。
        $today = Support::nowLocal('Y-m-d');
        try {
            $this->recalc->recalc($projectId, $costingId, $this->userId(), $today);
        } catch (HttpException $exception) {
            error_log('BOM detail auto-recalc skipped: ' . $exception->getMessage());
        }

        [$costing, $preview] = $this->costingWithPreview($projectId, $costingId, $today);

        return $this->context->view('costing-detail.php', [
            'title' => '组价详情',
            'currentProject' => $project,
            'costing' => $costing,
            'preview' => $preview,
            'catalogOptions' => $this->catalog->groupedOptions(),
            'auxiliaries' => $this->auxiliaryCatalog(),
            'materials' => $this->projectMaterials($projectId),
            'compositionCandidates' => $this->compositionCandidates($projectId, $costing),
            // 甲方清单特征：只读对照，一个父材料可能挂多条清单项，按清单序号排列。
            'boqItems' => $this->boq->itemsByMaterial($projectId, (int) $costing['parent_material_id']),
            'canEdit' => Support::hasPermission($this->context->db, 'edit_costings'),
            // 改数量即时重算右栏：模块自带脚本，经 ?page=module-asset 输出（CSP 禁内联）。
            'pageScripts' => [['module' => 'bom.costing', 'file' => 'costing-preview.js', 'version' => '1']],
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 可在本组价里补充为子材料的候选。
     *
     * 父—子关系只有一套：候选规则直接复用材料管理的
     * MaterialCatalogService::compositionCandidates，BOM 不再自维护一套查询。
     * 保存仍走同一服务，服务端会再校验单层规则。
     *
     * @return list<array<string, mixed>>
     */
    private function compositionCandidates(int $projectId, array $costing): array
    {
        return (new MaterialCatalogService($this->context->db))
            ->compositionCandidates($projectId, (int) $costing['parent_material_id']);
    }

    /**
     * 读取组价并装配“参考金额分解”（饼图/汇总/明细共用同一份明细行）。
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function costingWithPreview(int $projectId, int $costingId, string $today): array
    {
        $costing = $this->costings->requireCosting($projectId, $costingId);
        $costing['detail_rows'] = $this->buildDetailRows($projectId, $costing, $today);

        return [$costing, CostBreakdown::fromRows($costing['detail_rows'])];
    }

    /**
     * 实时试算：拿页面上还没保存的数字重算右栏“成本预览”，只返回这一段 HTML。
     *
     * 不写库、不动结果表：明细行就地换成草稿数量，再走同一套 CostBreakdown 与
     * _cost-preview.php，所以曲线、占比、明细与保存后的结果口径完全一致。
     */
    private function previewCosting(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);

        [$costing, $preview] = $this->costingWithPreview($projectId, $costingId, Support::nowLocal('Y-m-d'));

        $draft = is_array($input['qty'] ?? null) ? $input['qty'] : [];
        $lossDraft = is_array($input['loss'] ?? null) ? $input['loss'] : [];
        $invalid = $this->applyDraftQuantities($costing['detail_rows'], $draft, $lossDraft);
        $preview = CostBreakdown::fromRows($costing['detail_rows']);

        $primary = $preview['currencies'][0] ?? null;

        return PluginResponse::raw(
            json_encode([
                'ok' => $invalid === null,
                'message' => $invalid,
                'html' => $this->renderPreviewHtml($costing, $preview, true),
                'total' => $primary !== null ? (float) $primary['total'] : 0.0,
                'code' => $primary['code'] ?? null,
                'missing' => (int) $preview['missing'],
                'priced' => (int) $preview['priced'],
            ], JSON_UNESCAPED_UNICODE),
            'application/json'
        );
    }

    /**
     * 把草稿数字写进明细行：键 c<composition_id> / r<resource_line_id>。
     * 组分行再按 净含量 ×(1+损耗率) 还原成实际用量，损耗率同样取页面上的草稿值。
     * 非法值不采用（保留已保存值），返回第一条可读提示供页面显示。
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>       $draft
     * @param array<string, mixed>       $lossDraft
     */
    private function applyDraftQuantities(array &$rows, array $draft, array $lossDraft = []): ?string
    {
        $error = null;
        foreach ($rows as $index => $row) {
            $key = str_starts_with((string) ($row['kind'] ?? ''), 'resource:')
                ? 'r' . (int) ($row['resource_line_id'] ?? 0)
                : 'c' . (int) ($row['composition_id'] ?? 0);
            $isComposition = !str_starts_with((string) ($row['kind'] ?? ''), 'resource:');
            // 损耗率草稿先落到行上，数量换算才有依据。
            if ($isComposition && array_key_exists($key, $lossDraft)) {
                $lossRaw = $lossDraft[$key];
                if (is_string($lossRaw) || is_int($lossRaw) || is_float($lossRaw)) {
                    $lossText = trim((string) $lossRaw);
                    if ($lossText === '') {
                        $lossText = '0';
                    }
                    if (is_numeric($lossText) && (float) $lossText >= 0 && (float) $lossText <= 999.99) {
                        $rows[$index]['loss_rate'] = (string) ((float) $lossText / 100);
                    } else {
                        $error ??= '损耗率需为 0~999.99 的百分比数字。';
                    }
                }
            }
            if ($key === 'c0' || $key === 'r0' || !array_key_exists($key, $draft)) {
                continue;
            }
            $raw = $draft[$key];
            if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
                $error ??= '数量需为数字。';
                continue;
            }
            $raw = trim((string) $raw);
            if ($raw === '') {
                $error ??= '有数量还空着，先填上再看试算。';
                continue;
            }
            if (!is_numeric($raw)) {
                $error ??= '数量里含有非数字字符。';
                continue;
            }
            $quantity = (float) $raw;
            if ($quantity <= 0) {
                $error ??= '数量需大于 0。';
                continue;
            }
            // 组分行填的是净含量，试算要按 净含量 ×(1+损耗率) 还原成实际用量。
            if ($isComposition) {
                $quantity *= 1 + (float) ($row['loss_rate'] ?? 0);
            }
            $rows[$index]['quantity'] = number_format($quantity, 6, '.', '');
        }

        return $error;
    }

    /** 与 views/costing-detail.php 里那段缓冲渲染保持同一组标志，保证两处输出一致。 */
    private function renderPreviewHtml(array $costing, array $preview, bool $showDetailTable): string
    {
        $escape = [Support::class, 'escape'];
        $previewHead = false;
        $previewLink = false;
        $showDetailTable = $showDetailTable;

        ob_start();
        require dirname(__DIR__) . '/views/_cost-preview.php';

        return (string) ob_get_clean();
    }

    /**
     * 装配详情明细视图模型：已计价结果行 ＋ 未命中有效取价的组件/资源缺项行（带缺价原因）。
     * @return list<array<string, mixed>>
     */
    private function buildDetailRows(int $projectId, array $costing, string $today): array
    {
        $resultsByComposition = [];
        $resultsByResource = [];
        foreach ($costing['results'] as $result) {
            if ($result['composition_id'] !== null) {
                $resultsByComposition[(int) $result['composition_id']] = $result;
            }
            if ($result['resource_line_id'] !== null) {
                $resultsByResource[(int) $result['resource_line_id']] = $result;
            }
        }

        $rows = [];
        foreach ($costing['compositions'] as $comp) {
            $result = $resultsByComposition[(int) $comp['composition_id']] ?? null;
            // 行内可改的是净含量；实际用量 = 净含量 ×(1+损耗率)，只有它参与金额。
            $netQuantity = $this->coefficientQuantity((string) $comp['quantity']);
            $lossRate = (string) ($comp['loss_rate'] ?? '0');
            $effectiveQuantity = $this->coefficientQuantity(
                number_format((float) $netQuantity * (1 + (float) $lossRate), 6, '.', '')
            );
            if ($result !== null) {
                $rows[] = [
                    'kind' => 'composition',
                    'composition_id' => (int) $comp['composition_id'],
                    'child_material_id' => (int) $comp['child_material_id'],
                    'object_name' => $result['comp_material_name'] ?? $comp['material_name'],
                    'object_code' => $result['comp_material_code'] ?? $comp['material_code'],
                    'unit' => $result['comp_unit'] ?? $comp['unit'],
                    'quantity' => (string) $result['quantity'],
                    'net_quantity' => $netQuantity,
                    'loss_rate' => $lossRate,
                    'effective_quantity' => $effectiveQuantity,
                    'unit_price' => (string) $result['unit_price'],
                    'currency_code' => (string) $result['currency_code'],
                    'pricing_unit' => (string) $result['pricing_unit'],
                    'tax_status' => (string) $result['source_tax_status'],
                    'source' => $this->resultSourceLabel($result),
                    'status' => 'priced',
                    'reason' => null,
                ];
                continue;
            }
            $resolved = $this->prices->forMaterial($projectId, (int) $comp['child_material_id'], $today);
            $rows[] = [
                'kind' => 'composition',
                'composition_id' => (int) $comp['composition_id'],
                'child_material_id' => (int) $comp['child_material_id'],
                'object_name' => $comp['material_name'],
                'object_code' => $comp['material_code'],
                'unit' => $comp['unit'],
                'quantity' => $effectiveQuantity,
                'net_quantity' => $netQuantity,
                'loss_rate' => $lossRate,
                'effective_quantity' => $effectiveQuantity,
                'unit_price' => null,
                'currency_code' => null,
                'pricing_unit' => null,
                'tax_status' => 'unknown',
                'source' => '缺价',
                'status' => 'missing',
                'reason' => $resolved['reason'],
            ];
        }

        foreach ($costing['resources'] as $resource) {
            $result = $resultsByResource[(int) $resource['resource_line_id']] ?? null;
            if ($result !== null) {
                $rows[] = [
                    'kind' => 'resource:' . $resource['resource_type'],
                    'resource_line_id' => (int) $resource['resource_line_id'],
                    'resource_type' => (string) $resource['resource_type'],
                    'aux_id' => $resource['aux_id'] !== null ? (int) $resource['aux_id'] : null,
                    'catalog_id' => $resource['catalog_id'] !== null ? (int) $resource['catalog_id'] : null,
                    'resource_material_id' => $resource['material_id'] !== null ? (int) $resource['material_id'] : null,
                    'object_name' => $result['aux_name'] ?? $result['catalog_name'] ?? $result['res_material_name'] ?? '—',
                    'object_code' => $result['res_material_code'] ?? null,
                    'unit' => $result['aux_unit'] ?? $result['catalog_unit'] ?? $result['res_material_unit'] ?? null,
                    'quantity' => (string) $result['quantity'],
                    'unit_price' => (string) $result['unit_price'],
                    'currency_code' => (string) $result['currency_code'],
                    'pricing_unit' => (string) $result['pricing_unit'],
                    'tax_status' => (string) $result['source_tax_status'],
                    'source' => $this->resultSourceLabel($result),
                    'status' => 'priced',
                    'reason' => null,
                ];
                continue;
            }
            $resolved = $this->recalc->resolveResourceLine($projectId, $resource, $today);
            $rows[] = [
                'kind' => 'resource:' . $resource['resource_type'],
                'resource_line_id' => (int) $resource['resource_line_id'],
                'resource_type' => (string) $resource['resource_type'],
                'aux_id' => $resource['aux_id'] !== null ? (int) $resource['aux_id'] : null,
                'catalog_id' => $resource['catalog_id'] !== null ? (int) $resource['catalog_id'] : null,
                'resource_material_id' => $resource['material_id'] !== null ? (int) $resource['material_id'] : null,
                'object_name' => $resource['aux_name'] ?? $resource['catalog_name'] ?? $resource['material_name'] ?? '—',
                'object_code' => $resource['material_code'] ?? null,
                'unit' => $resource['aux_unit'] ?? $resource['catalog_unit'] ?? $resource['material_unit'] ?? null,
                'quantity' => (string) $resource['quantity'],
                'unit_price' => null,
                'currency_code' => null,
                'pricing_unit' => null,
                'tax_status' => 'unknown',
                'source' => '缺价',
                'status' => 'missing',
                'reason' => $resolved['reason'],
            ];
        }

        return $rows;
    }

    private function resultSourceLabel(array $result): string
    {
        if ($result['quotation_id'] !== null) {
            return '报价 #' . (int) $result['quotation_id'];
        }
        if ($result['project_cost_price_id'] !== null) {
            return '项目成本价 #' . (int) $result['project_cost_price_id'];
        }
        if ($result['shared_cost_baseline_id'] !== null) {
            return '共享基准价 #' . (int) $result['shared_cost_baseline_id'];
        }
        if ($result['manual_price'] !== null) {
            return '人工确认价';
        }

        return '缺价';
    }

    private function coefficientQuantity(string $coefficient): string
    {
        return number_format((float) $coefficient, 6, '.', '');
    }

    private function catalogIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_cost_catalog');
        return $this->context->view('catalog.php', [
            'title' => '资源目录',
            'catalog' => $this->catalog->list(),
            'canEdit' => Support::hasPermission($this->context->db, 'edit_cost_catalog'),
            'nav' => $this->nav(),
        ]);
    }

    private function pricesIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $this->requireSharedBaselineMigration();

        return $this->context->view('cost-prices.php', [
            'title' => '项目成本价',
            'currentProject' => $project,
            'prices' => $this->costPrices->list($projectId),
            'auxiliaries' => $this->auxiliaryCatalog(),
            'catalogOptions' => $this->catalog->groupedOptions(),
            'currencies' => \ProjectO\CurrencyCatalog::options(),
            'defaultCurrency' => 'CNY',
            'canEdit' => Support::hasPermission($this->context->db, 'edit_costings'),
            'nav' => $this->nav(),
        ]);
    }

    private function baselinesIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'manage_cost_baselines');
        $this->requireSharedBaselineMigration();

        return $this->context->view('cost-baselines.php', [
            'title' => '共享成本基准价',
            'baselines' => $this->baselines->list(),
            'auxiliaries' => $this->auxiliaryCatalog(),
            'catalogOptions' => $this->catalog->groupedOptions(),
            'currencies' => \ProjectO\CurrencyCatalog::options(),
            'defaultCurrency' => 'CNY',
            'nav' => $this->nav(),
        ]);
    }

    private function createCosting(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $materialId = $this->requiredId($input['material_id'] ?? null);

        $costingId = $this->costings->ensureCosting($projectId, $materialId, $this->userId());
        Support::audit($this->context->db, 'bom.costing.create', 'Costing ' . $costingId . ' created for material ' . $materialId . '.');

        // 建单后按当前有效输入补算一次；冲突不阻断进入详情。
        try {
            $this->recalc->recalc($projectId, $costingId, $this->userId(), Support::nowLocal('Y-m-d'));
        } catch (HttpException $exception) {
            error_log('BOM create auto-recalc skipped: ' . $exception->getMessage());
        }

        Support::flash('组价已建立，可在详情中维护资源行并取价。');

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    private function actualIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_actual_costs');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        return $this->context->view('actual-costs.php', [
            'title' => '实际费用',
            'currentProject' => $project,
            'statistics' => $this->actuals->statistics($projectId),
            'records' => $this->actualRecords($projectId),
            'costings' => $this->costings->listCostings($projectId),
            'materials' => $this->projectMaterials($projectId),
            'auxiliaries' => $this->auxiliaryCatalog(),
            'catalogOptions' => $this->catalog->groupedOptions(),
            'canEdit' => Support::hasPermission($this->context->db, 'edit_actual_costs'),
            'nav' => $this->nav(),
        ]);
    }

    private function saveResource(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);

        // 表单校验类错误（类型与目标不匹配、重复行等）不该整页报错：回到本页给提示条，
        // 用户还留在刚填的表单旁边，能立刻改正。
        try {
            $this->costings->saveResource($projectId, $costingId, $input, $this->userId());
        } catch (HttpException $exception) {
            if ($exception->statusCode >= 500) {
                throw $exception;
            }
            Support::flash($exception->getMessage(), 'error');
            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        Support::audit($this->context->db, 'bom.resource.save', 'Costing ' . $costingId . ' resource updated.');
        Support::flash('资源行已保存。');

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    private function deleteResource(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $lineId = $this->requiredId($input['resource_line_id'] ?? null);
        $this->costings->deleteResource($projectId, $costingId, $lineId);
        Support::audit($this->context->db, 'bom.resource.delete', 'Costing ' . $costingId . ' resource ' . $lineId . ' deleted.');
        Support::flash('资源行已删除。');

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    /**
     * 在组价页维护父材料的组成（新增/改用量系数）。
     *
     * 组成仍只有一份真身：写回材料管理的 Material_Compositions，组价不复制组件行；
     * 保存后按新组成补算本组价，右栏预览立刻反映新占比。
     */
    private function saveComposition(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $costing = $this->costings->requireCosting($projectId, $costingId);

        try {
            $payload = [
                'composition_id' => $input['composition_id'] ?? null,
                'parent_material_id' => (int) $costing['parent_material_id'],
                'child_material_id' => $input['child_material_id'] ?? null,
                'quantity' => $input['quantity'] ?? null,
            ];
            // 只有表单真的带了这个字段才写损耗率，避免没带字段的调用把已有损耗清零。
            if (array_key_exists('loss_rate', $input)) {
                $payload['loss_rate'] = $input['loss_rate'];
            }
            $compositionId = (new MaterialCatalogService($this->context->db))->saveComposition($projectId, $payload);
        } catch (HttpException $exception) {
            if ($exception->statusCode >= 500) {
                throw $exception;
            }
            Support::flash($exception->getMessage(), 'error');
            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        Support::audit(
            $this->context->db,
            'bom.composition.save',
            'Costing ' . $costingId . ' composition ' . $compositionId . ' saved on parent material.'
        );
        Support::flash('子材料已保存，组成已同步回材料管理，本组价按新组成重算。');
        $this->recalcAfterStructureChange($projectId, $costingId);

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    /** 从本组价的父材料里移除一条子材料（同样是材料管理那份组成）。 */
    private function deleteComposition(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $costing = $this->costings->requireCosting($projectId, $costingId);
        $compositionId = $this->requiredId($input['composition_id'] ?? null);

        // 只允许删除挂在本组价父材料下的组成，避免越权改动其他材料的组成。
        $stmt = $this->context->db->prepare(
            'SELECT parent_material_id FROM Material_Compositions
             WHERE project_id = :project_id AND composition_id = :composition_id'
        );
        $stmt->execute(['project_id' => $projectId, 'composition_id' => $compositionId]);
        $parentId = $stmt->fetchColumn();
        if ($parentId === false || (int) $parentId !== (int) $costing['parent_material_id']) {
            Support::flash('该子材料不属于当前组价的父材料。', 'error');
            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        try {
            (new MaterialCatalogService($this->context->db))->deleteComposition($projectId, $compositionId);
        } catch (HttpException $exception) {
            if ($exception->statusCode >= 500) {
                throw $exception;
            }
            Support::flash($exception->getMessage(), 'error');
            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        Support::audit(
            $this->context->db,
            'bom.composition.delete',
            'Costing ' . $costingId . ' composition ' . $compositionId . ' removed from parent material.'
        );
        Support::flash('子材料已移除，本组价已按剩余组成重算。');
        $this->recalcAfterStructureChange($projectId, $costingId);

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    /** 结构变化后补算一次；锁冲突等不阻断保存，页面显示当前态即可。 */
    private function recalcAfterStructureChange(int $projectId, int $costingId): void
    {
        try {
            $this->recalc->recalc($projectId, $costingId, $this->userId(), Support::nowLocal('Y-m-d'));
        } catch (HttpException $exception) {
            error_log('BOM composition recalc skipped: ' . $exception->getMessage());
        }
    }

    /**
     * 一键保存：把左栏两表里改过的数量一次写库（组成用量系数 + 资源行数量）。
     *
     * 与逐行保存的差别只在“次数”：一个事务、一次 version+1、一次重算，避免多行修改点多次、
     * 版本号跳好几格。校验失败整批不写，回到页面只给提示条。
     */
    private function saveQuantities(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $compositionQuantities = is_array($input['comp_qty'] ?? null) ? $input['comp_qty'] : [];
        $compositionLossRates = is_array($input['comp_loss'] ?? null) ? $input['comp_loss'] : [];
        $resourceQuantities = is_array($input['res_qty'] ?? null) ? $input['res_qty'] : [];

        try {
            $changed = $this->costings->saveQuantities($projectId, $costingId, $compositionQuantities, $resourceQuantities, $compositionLossRates);
        } catch (HttpException $exception) {
            if ($exception->statusCode >= 500) {
                throw $exception;
            }
            Support::flash($exception->getMessage(), 'error');
            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        $next = (string) ($input['next'] ?? '');
        $parts = [];
        $total = 0;
        if ($changed['compositions'] === 0 && $changed['resources'] === 0 && ($changed['loss_rates'] ?? 0) === 0 && $next !== 'confirm') {
            Support::flash('没有数量改动，未写库。');
            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        if ($changed['compositions'] > 0) {
            $parts[] = '子材料净含量 ' . $changed['compositions'] . ' 行';
        }
        if (($changed['loss_rates'] ?? 0) > 0) {
            $parts[] = '损耗率 ' . $changed['loss_rates'] . ' 行';
        }
        if ($changed['resources'] > 0) {
            $parts[] = '资源 ' . $changed['resources'] . ' 行';
        }
        $total = $changed['compositions'] + $changed['resources'] + (int) ($changed['loss_rates'] ?? 0);
        if ($total > 0) {
            Support::audit(
                $this->context->db,
                'bom.costing.quantities.save',
                'Costing ' . $costingId . ' quantities saved: compositions=' . $changed['compositions']
                    . ' loss_rates=' . (int) ($changed['loss_rates'] ?? 0)
                    . ' resources=' . $changed['resources'] . '.'
            );
            $this->recalcAfterStructureChange($projectId, $costingId);
        }

        // “保存并确认”：改完数量直接提交组价，省得再点一次确认。确认失败不回滚已保存的数量，
        // 只把失败原因说清楚，用户补完缺项再确认即可。
        if ($next === 'confirm') {
            try {
                $this->costings->confirm($projectId, $costingId, $this->userId());
                Support::audit($this->context->db, 'bom.costing.confirm', 'Costing ' . $costingId . ' confirmed (save+confirm).');
                $headline = $total > 0
                    ? '已保存 ' . $total . ' 处数量改动（' . implode('、', $parts) . '）'
                    : '没有数量改动';
                Support::flash($headline . '，组价已确认。');
            } catch (HttpException $exception) {
                if ($exception->statusCode >= 500) {
                    throw $exception;
                }
                Support::flash(($total > 0 ? '数量已保存，' : '') . '但确认失败：' . $exception->getMessage(), 'error');
            }

            return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
        }

        Support::flash('已保存 ' . $total . ' 处数量改动（' . implode('、', $parts) . '），本组价已重算。');

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    private function confirmCosting(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $this->costings->confirm($projectId, $costingId, $this->userId());
        Support::audit($this->context->db, 'bom.costing.confirm', 'Costing ' . $costingId . ' confirmed.');
        Support::flash('组价已确认。');

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    private function recalcCosting(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $this->requireSharedBaselineMigration();
        $costingId = $this->requiredId($input['costing_id'] ?? null);
        $today = Support::nowLocal('Y-m-d');
        $committed = $this->recalc->recalc($projectId, $costingId, $this->userId(), $today);
        Support::audit($this->context->db, 'bom.costing.recalc', 'Costing ' . $costingId . ' recalculated (committed=' . ($committed ? '1' : '0') . ').');
        Support::flash($committed ? '组价已按当前有效输入重算。' : '期间结构有变动，本轮重算已丢弃，请稍后重试。');

        return PluginResponse::redirect('?page=costing-detail&costing_id=' . $costingId);
    }

    private function saveCatalog(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_cost_catalog');
        Support::requirePermission($this->context->db, 'edit_cost_catalog');
        $id = $this->catalog->save($input);
        Support::audit($this->context->db, 'bom.catalog.save', 'Resource catalog ' . $id . ' saved.');
        Support::flash('目录项已保存。');

        return PluginResponse::redirect('?page=cost-catalog');
    }

    private function deleteCatalog(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_cost_catalog');
        Support::requirePermission($this->context->db, 'edit_cost_catalog');
        $id = $this->requiredId($input['catalog_id'] ?? null);
        $this->catalog->delete($id);
        Support::audit($this->context->db, 'bom.catalog.delete', 'Resource catalog ' . $id . ' deleted.');
        Support::flash('目录项已删除。');

        return PluginResponse::redirect('?page=cost-catalog');
    }

    private function savePrice(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $priceId = $this->costPrices->save($projectId, $input, $this->userId());
        Support::audit($this->context->db, 'bom.cost_price.save', 'Cost price ' . $priceId . ' saved.');
        Support::flash('项目成本价已保存。');

        return PluginResponse::redirect('?page=cost-prices');
    }

    private function deletePrice(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'edit_costings');
        $projectId = $this->currentProjectId();
        $priceId = $this->requiredId($input['price_id'] ?? null);
        $this->costPrices->delete($projectId, $priceId);
        Support::audit($this->context->db, 'bom.cost_price.delete', 'Cost price ' . $priceId . ' deleted.');
        Support::flash('成本价已删除。');

        return PluginResponse::redirect('?page=cost-prices');
    }

    private function saveBaseline(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'manage_cost_baselines');
        $this->requireSharedBaselineMigration();
        $id = $this->baselines->save($input, $this->userId());
        Support::audit(
            $this->context->db,
            'bom.baseline.save',
            'Shared cost baseline ' . $id . ' saved: target='
                . (string) ($input['aux_id'] ?? $input['catalog_id'] ?? '')
                . ', unit_price=' . (string) ($input['unit_price'] ?? '')
                . ', currency=' . (string) ($input['currency_code'] ?? 'CNY')
                . ', pricing_unit=' . (string) ($input['pricing_unit'] ?? '')
                . ', status=' . (string) ($input['status'] ?? 'active')
                . ', valid_from=' . (string) ($input['valid_from'] ?? '')
                . ', valid_to=' . (string) ($input['valid_to'] ?? '') . '.'
        );
        Support::flash('共享成本基准价已保存。');

        return PluginResponse::redirect('?page=cost-baselines');
    }

    private function deleteBaseline(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'manage_cost_baselines');
        $this->requireSharedBaselineMigration();
        $id = $this->requiredId($input['baseline_id'] ?? null);
        $this->baselines->delete($id);
        Support::audit($this->context->db, 'bom.baseline.delete', 'Shared cost baseline ' . $id . ' deleted.');
        Support::flash('共享成本基准价已删除。');

        return PluginResponse::redirect('?page=cost-baselines');
    }

    private function saveRecord(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_actual_costs');
        Support::requirePermission($this->context->db, 'edit_actual_costs');
        $id = $this->actuals->recordNormal($this->currentProjectId(), $input, $this->userId());
        Support::audit($this->context->db, 'actual.record.save', 'Actual record ' . $id . '.');
        Support::flash('费用已登记。');

        return PluginResponse::redirect('?page=actual-costs');
    }

    private function saveReversal(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_actual_costs');
        Support::requirePermission($this->context->db, 'edit_actual_costs');
        $id = $this->actuals->recordReversal($this->currentProjectId(), $input, $this->userId());
        Support::audit($this->context->db, 'actual.reversal.save', 'Reversal ' . $id . '.');
        Support::flash('冲销已登记。');

        return PluginResponse::redirect('?page=actual-costs');
    }

    private function saveAdjustment(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_actual_costs');
        Support::requirePermission($this->context->db, 'edit_actual_costs');
        $id = $this->actuals->recordAdjustment($this->currentProjectId(), $input, $this->userId());
        Support::audit($this->context->db, 'actual.adjustment.save', 'Adjustment ' . $id . '.');
        Support::flash('调整已登记。');

        return PluginResponse::redirect('?page=actual-costs');
    }

    private function saveAllocation(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_actual_costs');
        Support::requirePermission($this->context->db, 'edit_actual_costs');
        $this->actuals->allocate($this->currentProjectId(), $input, $this->userId());
        Support::audit($this->context->db, 'actual.allocation.save', 'Allocation for record ' . ($input['record_id'] ?? '?') . '.');
        Support::flash('分摊已保存。');

        return PluginResponse::redirect('?page=actual-costs');
    }

    /** @return list<array<string, mixed>> */
    private function actualRecords(int $projectId): array
    {
        $stmt = $this->context->db->prepare(
            'SELECT r.*, m.material_name, a.aux_name, c.name AS catalog_name
             FROM actual_cost_records r
             LEFT JOIN Materials m ON m.material_id = r.material_id AND m.project_id = r.project_id
             LEFT JOIN Auxiliary_Materials a ON a.aux_id = r.aux_id
             LEFT JOIN resource_catalog c ON c.catalog_id = r.catalog_id
             WHERE r.project_id = :project_id
             ORDER BY r.occurred_at DESC, r.record_id DESC'
        );
        $stmt->execute(['project_id' => $projectId]);

        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private function projectMaterials(int $projectId): array
    {
        $stmt = $this->context->db->prepare(
            'SELECT material_id, material_code, material_name, unit
             FROM Materials WHERE project_id = :project_id ORDER BY material_name, material_id'
        );
        $stmt->execute(['project_id' => $projectId]);

        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private function auxiliaryCatalog(): array
    {
        return (new MaterialCatalogService($this->context->db))->auxiliaryData();
    }

    private function nav(): array
    {
        return [
            'home' => Support::hasPermission($this->context->db, 'view_costings')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'costings' => Support::hasPermission($this->context->db, 'view_costings')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'prices' => Support::hasPermission($this->context->db, 'view_costings')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'catalog' => Support::hasPermission($this->context->db, 'view_cost_catalog'),
            'baselines' => Support::hasPermission($this->context->db, 'manage_cost_baselines'),
            'actuals' => Support::hasPermission($this->context->db, 'view_actual_costs')
                && Support::hasPermission($this->context->db, 'view_projects'),
        ];
    }

    /** Keep actual project expenses separate from BOM estimating and pricing. */
    public function sidebarItems(): array
    {
        $nav = $this->nav();
        $items = [];
        foreach ([
            ['home', 'bom-home', 'BOM 首页', '▦', 5],
            ['costings', 'costings', 'BOM 组价', '◧', 10],
            ['prices', 'cost-prices', '成本价', '¥', 40],
            ['catalog', 'cost-catalog', '资源目录', '⚙', 60],
            ['baselines', 'cost-baselines', '共享基准价', '◇', 70],
        ] as [$key, $page, $label, $icon, $order]) {
            if (!empty($nav[$key])) {
                $items[] = ['group' => 'bom', 'page' => $page, 'label' => $label, 'icon' => $icon, 'order' => $order];
            }
        }

        if (!empty($nav['actuals'])) {
            $items[] = [
                'group' => 'actuals',
                'page' => 'actual-costs',
                'label' => '实际费用',
                'icon' => '￥',
                'order' => 10,
            ];
        }

        return $items;
    }

    /**
     * V2.2 BOM home: the module landing page. It reads the same services as the
     * detail pages, so no figure here can drift from them; every number links
     * to the page that owns it instead of letting the user edit upstream data
     * in place.
     */
    private function bomHome(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_costings');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        return $this->context->view('bom-home.php', [
            'title' => 'BOM 首页',
            'currentProject' => $project,
            'data' => (new BomHomeService($this->context->db))->overview($projectId),
            'canEditCostings' => Support::hasPermission($this->context->db, 'edit_costings'),
            'canViewActuals' => Support::hasPermission($this->context->db, 'view_actual_costs'),
            'canViewTenders' => Support::hasPermission($this->context->db, 'view_tenders'),
            'canViewEstimates' => Support::hasPermission($this->context->db, 'view_material_estimates'),
            'nav' => $this->nav(),
            'generatedAt' => Support::nowLocal('Y-m-d H:i'),
        ]);
    }

    /**
     * V2.2 project cockpit: costing progress and the four cost layers.
     *
     * The paid layer has no data source anywhere in the platform, so it is
     * reported as 未接入 instead of a zero; the target cost covers only priced
     * materials and says so.
     *
     * @return array{metrics: list<array<string,mixed>>, tasks: list<array<string,mixed>>, costs: list<array<string,mixed>>}
     */
    public function projectHomeSummary(int $projectId): array
    {
        if (
            !Support::hasPermission($this->context->db, 'view_costings')
            || !Support::hasPermission($this->context->db, 'view_projects')
        ) {
            return [];
        }

        $overview = (new BomHomeService($this->context->db))->overview($projectId);
        $costing = $overview['costing'];
        $costs = $overview['costs'];

        $metrics = [
            [
                'key' => 'costing_progress',
                'label' => 'BOM 组价',
                'value' => $costing['confirmed'] . ' / ' . $costing['total'],
                'note' => '已确认 / 全部组价',
                'tone' => $costing['total'] > 0 && $costing['confirmed'] === $costing['total'] ? 'ok' : 'neutral',
                'page' => 'costings',
            ],
            [
                'key' => 'costing_unpriced',
                'label' => '未组价材料',
                'value' => (string) $overview['unpriced_materials'],
                'note' => '清单已挂父材料、尚无组价',
                'tone' => $overview['unpriced_materials'] > 0 ? 'warn' : 'ok',
                'page' => 'costings',
            ],
        ];

        $tasks = [];
        if ($costing['draft'] > 0) {
            $tasks[] = [
                'key' => 'costing_draft',
                'title' => 'BOM 组价待确认',
                'count' => $costing['draft'],
                'note' => '草稿组价不进入目标成本口径，进入 BOM 组价逐项核对确认。',
                'tone' => 'warn',
                'page' => 'costings',
            ];
        }
        if ($overview['unpriced_materials'] > 0) {
            $tasks[] = [
                'key' => 'costing_unpriced',
                'title' => '清单材料未组价',
                'count' => $overview['unpriced_materials'],
                'note' => '这些材料已挂清单但无组价，目标成本不含其成本。',
                'tone' => 'warn',
                'page' => 'costings',
            ];
        }
        if ($costing['incomplete'] > 0) {
            $tasks[] = [
                'key' => 'costing_incomplete',
                'title' => '组价缺项待补',
                'count' => $costing['incomplete'],
                'note' => '组价存在未定价资源行，结果不完整。',
                'tone' => 'danger',
                'page' => 'costings',
            ];
        }

        $costRows = [
            [
                'label' => '招标收入',
                'value' => self::money($costs['income']),
                'note' => $costs['income_unlinked'] > 0
                    ? '未关联父材料的清单金额 ' . self::money($costs['income_unlinked']) . ' 未计入'
                    : '按清单数量 × 综合单价合计',
                'tone' => $costs['income'] > 0 ? 'ok' : 'muted',
            ],
            [
                'label' => '目标成本',
                'value' => $costs['target'] > 0 ? self::money($costs['target']) : '无数据',
                'note' => '成本价口径（数量×不含税单价），不含管理费/利润/税；未组价（成本口径，含零计价）' . $costs['unpriced_count'] . ' 项不计入',
                'tone' => $costs['unpriced_count'] > 0 ? 'warn' : ($costs['target'] > 0 ? 'ok' : 'muted'),
            ],
            [
                'label' => '施工实耗',
                'value' => ($costs['actual'] + $costs['actual_child']) > 0
                    ? self::money($costs['actual'] + $costs['actual_child'])
                    : '无数据',
                'note' => '手工台账净额；子件实耗 ' . self::money($costs['actual_child']),
                'tone' => 'neutral',
            ],
            [
                'label' => '财务实付',
                'value' => '未接入',
                'note' => '平台暂无支付数据源，不按 0 计',
                'tone' => 'muted',
            ],
        ];

        return ['metrics' => $metrics, 'tasks' => $tasks, 'costs' => $costRows];
    }

    /** Display-only money formatting; the currency stays whatever the rows record. */
    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', ',') . ' 元';
    }

    private function currentProjectId(): int
    {
        Support::requirePermission($this->context->db, 'view_projects');

        return (int) $this->context->requireCurrentProject()['project_id'];
    }

    private function requireSharedBaselineMigration(): void
    {
        $driver = (string) $this->context->db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $tableExists = (int) $this->context->db->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'ProjectO_Migrations'"
            )->fetchColumn() > 0;
        } elseif ($driver === 'sqlite') {
            $statement = $this->context->db->prepare(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ProjectO_Migrations'"
            );
            $statement->execute();
            $tableExists = $statement->fetchColumn() !== false;
        } else {
            throw new HttpException('当前数据库驱动不支持 BOM 迁移状态检查。', 503);
        }

        if (!$tableExists) {
            throw $this->sharedBaselineMigrationRequired();
        }

        $statement = $this->context->db->prepare(
            'SELECT 1 FROM ProjectO_Migrations WHERE migration = :migration'
        );
        $statement->execute(['migration' => self::SHARED_BASELINE_MIGRATION]);
        if ($statement->fetchColumn() === false) {
            throw $this->sharedBaselineMigrationRequired();
        }
    }

    private function sharedBaselineMigrationRequired(): HttpException
    {
        return new HttpException(
            '辅材目录与共享基准价数据库升级尚未应用，相关页面和组价操作暂不可用。请先在专用测试库验证迁移，再按部署流程应用待处理升级；可使用项目 CLI 升级入口 php bin/install.php。生产库请勿直接手工执行 SQL。',
            503
        );
    }

    private function requiredId(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException('记录编号无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException('记录编号无效。', 422);
        }

        return $id;
    }

    private function userId(): int
    {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($userId === false || $userId < 1) {
            throw new HttpException('登录状态已失效，请重新登录。', 401);
        }

        return $userId;
    }
}
