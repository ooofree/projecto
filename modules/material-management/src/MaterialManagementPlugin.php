<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

use ProjectO\CurrencyCatalog;
use ProjectO\Export\ExportImage;
use ProjectO\Export\XlsxFormula;
use ProjectO\Export\XlsxWorkbook;
use ProjectO\HttpException;
use ProjectO\Plugin\PluginContext;
use ProjectO\Plugin\PluginInterface;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Plugin\ProjectHomeSummaryProvider;
use ProjectO\Plugin\SidebarNavigationProvider;
use ProjectO\Storage\ImageUpload;
use ProjectO\Storage\ObjectStorageInterface;
use ProjectO\Storage\R2ObjectStorage;
use ProjectO\Support;
use Throwable;

final class MaterialManagementPlugin implements PluginInterface, SidebarNavigationProvider, ProjectHomeSummaryProvider
{
    private const UNIFIED_AUXILIARY_MIGRATION = 'bom.costing/202612140002_unify_auxiliary_catalog.sql';

    private MaterialCatalogService $catalog;
    private ProjectMaterialService $projectMaterials;
    private TenderListService $tenderList;
    private TenderBoqService $tenderBoq;
    private BoqProgressService $boqProgress;
    private MaterialDemandService $materialDemand;
    private CostComparisonService $costComparison;
    private ?ObjectStorageInterface $imageStorage;

    public function __construct(private readonly PluginContext $context)
    {
        $this->catalog = new MaterialCatalogService($context->db);
        $this->projectMaterials = new ProjectMaterialService($context->db);
        $this->tenderList = new TenderListService($context->db);
        $this->tenderBoq = new TenderBoqService($context->db);
        $this->boqProgress = new BoqProgressService($context->db, $this->tenderBoq);
        $this->materialDemand = new MaterialDemandService($context->db);
        $this->costComparison = new CostComparisonService($context->db);
        // Sample images use the shared platform object storage; without an
        // environment-injected adapter, fall back to the database-configured
        // R2 adapter managed from the document module's system settings.
        $this->imageStorage = $context->objectStorage() ?? new R2ObjectStorage($context->db);
    }

    public function dispatch(string $handler, array $input): PluginResponse
    {
        return match ($handler) {
            'materials' => $this->materialsIndex(),
            'material.detail' => $this->materialDetail($input),
            'brands' => $this->brandsIndex(),
            'brand.detail' => $this->brandDetail($input),
            'supplier-material.edit' => $this->supplierMaterialEdit($input),
            'auxiliaries' => $this->auxiliariesIndex(),
            'suppliers' => $this->suppliersIndex(),
            'supplier-materials' => $this->supplierMaterialsIndex(),
            'quotations' => $this->quotationsIndex(),
            'samples' => $this->samplesIndex(),
            'estimates' => $this->estimatesIndex($input),
            'demand-summary' => $this->demandSummaryIndex($input),
            'tender-list' => $this->tenderListIndex(),
            'boq-progress' => $this->boqProgressIndex($input),
            'material-cost-summary' => $this->materialCostSummaryIndex($input),
            'cost_summary.export' => $this->exportCostSummary($input),
            'cost-comparison' => $this->costComparisonIndex($input),
            'cost-comparison-discipline' => $this->costComparisonDisciplineIndex($input),
            'cost_comparison.export' => $this->exportCostComparison($input),
            'cost_comparison.discipline.export' => $this->exportCostComparisonDiscipline($input),
            'category.save' => $this->saveCategory($input),
            'category.delete' => $this->deleteCategory($input),
            'material.save' => $this->saveMaterial($input),
            'material.delete' => $this->deleteMaterial($input),
            'material.composition.save' => $this->saveComposition($input),
            'material.composition.delete' => $this->deleteComposition($input),
            'material.parent.createWithChild' => $this->createParentWithChild($input),
            'material.export' => $this->exportMaterials($input),
            'brand.save' => $this->saveBrand($input),
            'brand.delete' => $this->deleteBrand($input),
            'auxiliary.save' => $this->saveAuxiliary($input),
            'auxiliary.delete' => $this->deleteAuxiliary($input),
            'supplier.save' => $this->saveSupplier($input),
            'supplier.delete' => $this->deleteSupplier($input),
            'supplier_material.save' => $this->saveSupplierMaterial($input),
            'supplier_material.delete' => $this->deleteSupplierMaterial($input),
            'quotation.save' => $this->saveQuotation($input),
            'quotation.default' => $this->setDefaultQuotation($input),
            'quotation.clear_default' => $this->clearDefaultQuotation($input),
            'quotation.delete' => $this->deleteQuotation($input),
            'sample.save' => $this->saveSample($input),
            'sample.archive' => $this->archiveSample($input),
            'sample.image.upload' => $this->uploadSampleImage($input),
            'sample.image.view' => $this->viewSampleImage($input),
            'sample.export' => $this->exportSamples($input),
            'estimate.save' => $this->saveEstimate($input),
            'estimate.delete' => $this->deleteEstimate($input),
            'estimate.export' => $this->exportEstimates($input),
            'demand.export' => $this->exportDemands($input),
            'tender.save' => $this->saveTenderItem($input),
            'tender.delete' => $this->deleteTenderItem($input),
            'tender.boq.import' => $this->importBoqFile($input),
            'tender.boq.template' => $this->boqImportTemplate(),
            'tender.boq.save' => $this->saveBoqItem($input),
            'tender.boq.item' => $this->boqItemDetail($input),
            'tender.boq.delete' => $this->deleteBoqItem($input),
            'tender.boq.material' => $this->assignBoqMaterial($input),
            'tender.boq.createMaterial' => $this->createBoqMaterial($input),
            'tender.boq.materials' => $this->assignBoqMaterials($input),
            'tender.boq.progress' => $this->saveBoqProgress($input),
            'tender.boq.progress.plan' => $this->planBoqProgress($input),
            'tender.boq.progress.reset' => $this->resetBoqProgress($input),
            'tender.boq.progress.export' => $this->exportBoqProgress($input),
            'tender.boq.progress.image_export' => $this->exportImageProgress($input),
            'tender.boq.progress.backup' => $this->backupBoqProgress($input),
            'tender.boq.progress.restore' => $this->restoreBoqProgress($input),
            default => throw new HttpException('未找到对应操作。', 404),
        };
    }

    /**
     * V2.2 project cockpit: material-catalogue size, sample follow-up and the
     * tender-list material linking gap. Every figure is a read-only aggregate
     * over this module's own tables; nothing is inferred from names or keywords.
     *
     * "已关联" is never reported as "已组价" — the BOM module owns that number.
     *
     * @return array{metrics: list<array<string,mixed>>, tasks: list<array<string,mixed>>}
     */
    public function projectHomeSummary(int $projectId): array
    {
        if (!Support::hasPermission($this->context->db, 'view_materials')) {
            return [];
        }

        $metrics = [];
        $tasks = [];

        $countStatement = $this->context->db->prepare(
            'SELECT COUNT(*) FROM Materials WHERE project_id = :project_id'
        );
        $countStatement->execute(['project_id' => $projectId]);
        $materialCount = (int) $countStatement->fetchColumn();
        $metrics[] = [
            'key' => 'material_total',
            'label' => '材料条目',
            'value' => (string) $materialCount,
            'note' => '当前项目材料主档',
            'tone' => 'neutral',
            'page' => 'materials',
        ];

        if (Support::hasPermission($this->context->db, 'view_material_samples')) {
            $sampleStatement = $this->context->db->prepare(
                "SELECT COUNT(*) FROM Material_Samples s
                 WHERE s.project_id = :project_id
                   AND s.archived_at IS NULL
                   AND (s.owner_approval_status = 'pending'
                        OR s.sent_status = 'not_sent'
                        OR s.document_status = 'pending_submission')"
            );
            $sampleStatement->execute(['project_id' => $projectId]);
            $samplePending = (int) $sampleStatement->fetchColumn();
            $metrics[] = [
                'key' => 'sample_pending',
                'label' => '样品待处理',
                'value' => (string) $samplePending,
                'note' => '未归档且待提交/未送/待审批',
                'tone' => $samplePending > 0 ? 'warn' : 'ok',
                'page' => 'samples',
            ];
            if ($samplePending > 0) {
                $tasks[] = [
                    'key' => 'sample_pending',
                    'title' => '材料样品待处理',
                    'count' => $samplePending,
                    'note' => '进入样品跟踪，处理待提交、未送样或待审批的记录。',
                    'tone' => 'warn',
                    'page' => 'samples',
                ];
            }
        }

        if (Support::hasPermission($this->context->db, 'view_tenders')) {
            $coverage = $this->tenderBoq->materialCoverage($projectId);
            $unlinked = max(0, (int) $coverage['all_items'] - (int) $coverage['linked_items']);
            $metrics[] = [
                'key' => 'boq_linked',
                'label' => '清单材料关联',
                'value' => (int) $coverage['linked_items'] . ' / ' . (int) $coverage['all_items'],
                'note' => '按清单项计；已关联不等于已组价',
                'tone' => $unlinked > 0 ? 'warn' : 'ok',
                'page' => 'tender-list',
            ];
            if ($unlinked > 0) {
                $tasks[] = [
                    'key' => 'boq_unlinked',
                    'title' => '招标清单父材料待关联',
                    'count' => $unlinked,
                    'note' => '进入招标清单，逐项挂接父材料后才能在 BOM 中组价。',
                    'tone' => 'warn',
                    'page' => 'tender-list',
                ];
            }

            // 形象进度只读汇总：口径与清单进度驱动器一致（金额加权 vs 计划目标）。
            try {
                $progress = $this->boqProgress->overall($projectId);
            } catch (\Throwable $exception) {
                $progress = null;
            }
            if ($progress !== null && (int) $progress['items'] > 0) {
                $actual = $progress['wavg'];
                $target = $progress['target'];
                $metrics[] = [
                    'key' => 'boq_progress',
                    'label' => '清单形象进度',
                    'value' => ($actual === null ? '—' : number_format($actual, 1) . '%'),
                    'note' => $target === null
                        ? '按金额加权；尚未排计划'
                        : '按金额加权；计划目标 ' . number_format($target, 1) . '%',
                    'tone' => ($actual !== null && $target !== null && $actual < $target - 10) ? 'warn' : 'ok',
                    'page' => 'boq-progress',
                ];
            }
        }

        return ['metrics' => $metrics, 'tasks' => $tasks];
    }

    /**
     * V2.2 material detail drawer: a read-only HTML fragment for one material of
     * the current project. It is not a page and has no edit affordance — every
     * action stays in the catalogue, so opening the drawer never changes the
     * list, the filters or the scroll position.
     */
    private function materialDetail(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_materials');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $materialId = (int) ($input['id'] ?? 0);
        if ($materialId < 1) {
            throw new HttpException('材料不存在或不属于当前项目。', 404);
        }

        $detail = (new MaterialDetailService($this->context->db))
            ->detail((int) $project['project_id'], $materialId);
        if ($detail === null) {
            throw new HttpException('材料不存在或不属于当前项目。', 404);
        }

        $escape = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $money = static fn (float $value): string => number_format($value, 2, '.', ',');
        ob_start();
        require __DIR__ . '/../views/_material-detail.php';
        $body = (string) ob_get_clean();

        return PluginResponse::raw($body, 'text/html; charset=utf-8');
    }

    private function materialsIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_materials');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $materialData = $this->catalog->materialData($projectId);
        // 组成关系按父材料分组，供编辑对话框渲染；与送样要求相互独立。
        $compositionsByParent = [];
        foreach ($materialData['materials'] as $material) {
            if ((int) ($material['child_count'] ?? 0) > 0) {
                $compositionsByParent[(int) $material['material_id']] =
                    $this->catalog->compositionsForParent($projectId, (int) $material['material_id']);
            }
        }
        return $this->context->view('materials.php', [
            'title' => '材料管理',
            'currentProject' => $project,
            'data' => $materialData,
            // V2.2 read-only detail drawer: the fragment is fetched per material
            // so the catalogue HTML stays the same size and filters keep working.
            'pageScripts' => [['module' => 'material.management', 'file' => 'material-drawer.js', 'version' => '1']],
            'compositionsByParent' => $compositionsByParent,
            // 「CP-子项编码」建议：集成件父项默认沿用子件自身编码，可自定义或留空。
            'assemblyCodeSuggestions' => $this->catalog->assemblyCodeSuggestions($projectId, $materialData['materials']),
            'canEdit' => Support::hasPermission($this->context->db, 'edit_materials'),
            'canDelete' => Support::hasPermission($this->context->db, 'delete_materials'),
            'nav' => $this->nav(),
        ]);
    }

    private function brandsIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_brands');
        return $this->context->view('brands.php', [
            'title' => '品牌管理',
            'brands' => $this->catalog->brandData(),
            // Read-only usage counts so the directory can show what each brand covers.
            'brandUsage' => $this->catalog->brandUsage(),
            'pageScripts' => [['module' => 'material.management', 'file' => 'brands.js', 'version' => '1']],
            'canEdit' => Support::hasPermission($this->context->db, 'edit_brands'),
            'canDelete' => Support::hasPermission($this->context->db, 'delete_brands'),
            'nav' => $this->nav(),
        ]);
    }

    /**
     * V2.2 品牌详情抽屉：单个品牌的只读 HTML 片段，由 brands.js 取回注入。
     */
    private function brandDetail(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_brands');
        $brandId = (int) ($input['id'] ?? 0);

        return $this->renderBrandDetail($brandId);
    }

    /**
     * 品牌详情片段：抽屉首屏、以及抽屉内保存供应商材料后的回写都走这里。
     */
    private function renderBrandDetail(int $brandId, string $notice = ''): PluginResponse
    {
        $detail = $brandId > 0 ? $this->catalog->brandDetail($brandId) : null;
        if ($detail === null) {
            throw new HttpException('品牌不存在。', 404);
        }

        $escape = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $money = static fn (float $value): string => number_format($value, 2, '.', ',');
        // 「编辑」入口按供应商材料权限决定，不拿品牌权限顶替。
        $canEditMaterials = Support::hasPermission($this->context->db, 'edit_supplier_materials');
        ob_start();
        require __DIR__ . '/../views/_brand-detail.php';
        $body = (string) ob_get_clean();

        return PluginResponse::raw($body, 'text/html; charset=utf-8');
    }

    /**
     * 抽屉内的供应商材料编辑表单；保存沿用它已有的 material.supplier_material.save。
     */
    private function supplierMaterialEdit(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_supplier_materials');
        Support::requirePermission($this->context->db, 'edit_supplier_materials');
        $id = (int) ($input['id'] ?? 0);
        $item = $id > 0 ? $this->catalog->supplierMaterial($id) : null;
        if ($item === null) {
            throw new HttpException('供应商材料不存在。', 404);
        }

        return $this->renderSupplierMaterialEdit($item, (int) ($input['brand'] ?? 0));
    }

    /**
     * @param array<string, mixed> $item
     */
    private function renderSupplierMaterialEdit(array $item, int $brandId, string $error = ''): PluginResponse
    {
        $data = $this->catalog->supplierData();
        $escape = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $suppliers = $data['suppliers'];
        $brands = $data['brands'];
        $currencies = CurrencyCatalog::options();
        $csrfToken = Support::csrfToken();
        ob_start();
        require __DIR__ . '/../views/_supplier-material-edit.php';
        $body = (string) ob_get_clean();

        return PluginResponse::raw($body, 'text/html; charset=utf-8');
    }

    private function auxiliariesIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_auxiliary_catalog');
        $this->requireUnifiedAuxiliaryMigration();
        return $this->context->view('auxiliaries.php', [
            'title' => '共享辅材目录',
            'auxiliaries' => $this->catalog->auxiliaryData(),
            'canEdit' => Support::hasPermission($this->context->db, 'manage_auxiliary_catalog'),
            'moduleAssetVersions' => [
                'auxiliaries.js' => $this->context->assetVersion('material.management', 'auxiliaries.js'),
            ],
            'nav' => $this->nav(),
        ]);
    }

    private function suppliersIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_suppliers');
        $data = $this->catalog->supplierData();
        return $this->context->view('suppliers.php', [
            'title' => '供应商管理',
            'suppliers' => $data['suppliers'],
            // Read-only aggregates for the directory cards: how many supplier
            // materials and brands each supplier already covers.
            'supplierMaterials' => $data['supplierMaterials'],
            'brands' => $data['brands'],
            // V2.2 directory: local search/country filter only, no extra requests.
            'pageScripts' => [['module' => 'material.management', 'file' => 'suppliers.js', 'version' => '1']],
            'canEdit' => Support::hasPermission($this->context->db, 'edit_suppliers'),
            'nav' => $this->nav(),
        ]);
    }

    private function supplierMaterialsIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_supplier_materials');
        $data = $this->catalog->supplierData();
        return $this->context->view('supplier-materials.php', [
            'title' => '供应商材料',
            'suppliers' => $data['suppliers'],
            'brands' => $data['brands'],
            'supplierMaterials' => $data['supplierMaterials'],
            'currencies' => CurrencyCatalog::options(),
            // V2.2 目录：本地搜索/供应商筛选与行内展开编辑，不新增请求。
            'pageScripts' => [['module' => 'material.management', 'file' => 'supplier-materials.js', 'version' => '1']],
            'canEdit' => Support::hasPermission($this->context->db, 'edit_supplier_materials'),
            'nav' => $this->nav(),
        ]);
    }

    private function quotationsIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_quotations');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        return $this->context->view('quotations.php', [
            'title' => '材料报价',
            'currentProject' => $project,
            'data' => $this->catalog->quotationData((int) $project['project_id']),
            'currencies' => CurrencyCatalog::options(),
            'defaultCurrency' => 'CNY',
            'canEdit' => Support::hasPermission($this->context->db, 'edit_material_quotations'),
            'nav' => $this->nav(),
        ]);
    }

    private function samplesIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_samples');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $canViewQuotations = Support::hasPermission($this->context->db, 'view_material_quotations');
        $samples = $this->projectMaterials->listSamples($projectId, $canViewQuotations);
        $this->attachImageProxyUrls($samples);

        $canManageSettings = Support::hasPermission($this->context->db, 'manage_document_settings')
            || Support::hasPermission($this->context->db, 'manage_platform');
        $readiness = $this->projectMaterials->compositionReadiness($projectId);
        // 组成明细（子材料 × 净含量，可带损耗率）仅展示，不参与齐套判定。
        foreach ($readiness as &$readinessRow) {
            $detailParts = [];
            foreach ($this->projectMaterials->compositionChildren($projectId, (int) $readinessRow['material_id']) as $child) {
                $lossRate = (float) ($child['loss_rate'] ?? 0);
                $lossText = $lossRate > 0
                    ? '（损耗 ' . rtrim(rtrim(number_format($lossRate * 100, 2, '.', ''), '0'), '.') . '%）'
                    : '';
                $detailParts[] = $child['material_name'] . ' ×' . rtrim(rtrim((string) $child['quantity'], '0'), '.') . $lossText
                    . ($child['covered'] ? '（已覆盖）' : '（未覆盖）');
            }
            $readinessRow['composition_detail'] = implode('；', $detailParts);
        }
        unset($readinessRow);
        return $this->context->view('samples.php', [
            'title' => '材料样品跟踪',
            'currentProject' => $project,
            'samples' => $samples,
            'coverage' => $this->projectMaterials->sampleCoverage($projectId),
            'readiness' => $readiness,
            'choices' => $this->projectMaterials->sampleChoices($projectId, $canViewQuotations),
            'locations' => $this->projectMaterials->locations($projectId),
            'canCreate' => Support::hasPermission($this->context->db, 'add_sample'),
            'canEdit' => Support::hasPermission($this->context->db, 'edit_sample'),
            'canViewQuotations' => $canViewQuotations,
            'canEditSampleQuotation' => $canViewQuotations
                && Support::hasPermission($this->context->db, 'edit_material_quotations'),
            'canArchive' => Support::hasPermission($this->context->db, 'delete_sample'),
            'canManageSettings' => $canManageSettings,
            'storageStatus' => $this->imageStorage instanceof R2ObjectStorage
                ? $this->imageStorage->configurationStatus()
                : null,
            'imageStorageReady' => $this->imageStorage->isConfigured(),
            'moduleAssetVersions' => [
                'sample-coverage.js' => $this->context->assetVersion('material.management', 'sample-coverage.js'),
            ],
            'nav' => $this->nav(),
        ]);
    }

    private function estimatesIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_estimates');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'view_materials');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $group = ($input['group'] ?? '') === 'category' ? 'category' : 'space';
        return $this->context->view('estimates.php', [
            'title' => '材料测算明细',
            'currentProject' => $project,
            'estimates' => $this->projectMaterials->estimateData($projectId),
            'choices' => $this->projectMaterials->estimateChoices($projectId),
            'group' => $group,
            'canEdit' => Support::hasPermission($this->context->db, 'edit_material_estimates'),
            'unmeasurableCount' => $this->materialDemand->unmeasurableEstimateCount($projectId),
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 子材料数量汇总：测算行 × BOM 组成 → 子材料需求量，按材料编号平铺明细并跟一条汇总行。
     */
    private function demandSummaryIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_estimates');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'view_materials');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $filters = $this->demandFilters($input);

        return $this->context->view('demand-summary.php', [
            'title' => '子材料数量汇总',
            'currentProject' => $project,
            'summary' => $this->materialDemand->summary($projectId, $filters),
            'options' => $this->materialDemand->options($projectId),
            'filters' => $filters,
            'nav' => $this->nav(),
        ]);
    }

    private function tenderListIndex(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $filters = [
            'discipline' => is_string($_GET['discipline'] ?? null) ? (string) $_GET['discipline'] : '',
        ];
        $discipline = $filters['discipline'] !== '' ? $filters['discipline'] : null;

        return $this->context->view('tender-boq.php', [
            'title' => '招标清单',
            'currentProject' => $project,
            'disciplines' => $this->tenderBoq->disciplines(),
            'items' => $this->tenderBoq->items($projectId, $discipline),
            'totals' => $this->tenderBoq->totals($projectId),
            'materials' => $this->tenderBoq->materialOptions($projectId),
            'floors' => $this->tenderBoq->floorOptions($projectId),
            'rooms' => $this->tenderBoq->roomOptions($projectId),
            'coverage' => $this->tenderBoq->materialCoverage($projectId, $filters['discipline']),
            'filters' => $filters,
            'canEdit' => Support::hasPermission($this->context->db, 'edit_tender_list'),
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 材料维度成本汇总（独立统计页）：对比单元是材料，收入 / 目标成本 / 实际成本按材料聚合。
     * 数据口径与 TenderBoqService::materialSummary 写死一致，不在页面再算一套。
     */
    private function materialCostSummaryIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $filters = [
            'discipline' => is_string($input['discipline'] ?? null) ? (string) $input['discipline'] : '',
            'search' => $this->estimateSearchKeyword($input['search'] ?? null),
        ];

        return $this->context->view('material-cost-summary.php', [
            'title' => '材料成本汇总',
            'currentProject' => $project,
            'disciplines' => $this->tenderBoq->disciplines(),
            'summary' => $this->tenderBoq->materialSummary($projectId, $filters['discipline'], $filters['search']),
            'filters' => $filters,
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 材料成本汇总导出：列与页面一致，收入/目标成本/实际/子件已发生按当前筛选求和，
     * 缺数据显示「未知」，不按 0 计；合计行高亮并带 SUM 公式。
     */
    private function exportCostSummary(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $discipline = is_string($input['discipline'] ?? null) ? trim((string) $input['discipline']) : '';
        $search = $this->estimateSearchKeyword($input['search'] ?? null);
        $summary = $this->tenderBoq->materialSummary($projectId, $discipline, $search);

        $statusLabels = [
            'unpriced' => '未组价',
            'uncollected' => '未归集实际',
            'collected' => '已归集',
        ];
        $money = static fn ($value): string|float => $value === null ? '未知' : (float) $value;

        $headers = ['分类', '材料编码', '父材料', '单位', '清单项', '清单量', '清单收入', '组价单价', '目标成本', '实际（本材料）', '子件已发生', '状态'];
        $rows = [];
        foreach ($summary['rows'] as $row) {
            $rows[] = [
                (string) $row['category_name'],
                (string) $row['material_code'],
                (string) $row['material_name'],
                (string) $row['unit'],
                $row['boq_items'] === null ? '—' : (int) $row['boq_items'],
                $money($row['boq_qty']),
                $money($row['income']),
                $money($row['unit_cost']),
                $money($row['target_cost']),
                $money($row['actual_cost']),
                $money($row['child_actual']),
                $statusLabels[$row['status']] ?? '未知',
            ];
        }

        $totals = $summary['totals'];
        $highlightRows = [];
        if ($rows !== []) {
            // 标题 + 3 行元信息 + 空行 + 表头，明细从第 6 行起（与子材料汇总导出一致）。
            $firstDataRow = 6 + 1;
            $lastDataRow = 6 + count($rows);
            $rows[] = [
                '合计',
                '',
                '',
                '',
                '',
                '',
                new XlsxFormula('SUM(G' . $firstDataRow . ':G' . $lastDataRow . ')', (float) ($totals['income'] ?? 0)),
                '—',
                new XlsxFormula('SUM(I' . $firstDataRow . ':I' . $lastDataRow . ')', (float) ($totals['target'] ?? 0)),
                new XlsxFormula('SUM(J' . $firstDataRow . ':J' . $lastDataRow . ')', (float) ($totals['actual'] ?? 0)),
                new XlsxFormula('SUM(K' . $firstDataRow . ':K' . $lastDataRow . ')', (float) ($totals['child_actual'] ?? 0)),
                '',
            ];
            $highlightRows[] = 6 + count($rows);
        }

        $exportDay = Support::nowLocal('Ymd');
        $exportSequence = Support::nextDailySequence($this->context->db, 'material.cost_summary.export_sequence', $exportDay);
        $projectLabel = Support::safeFileSegment((string) $project['project_name']) ?: '项目';
        $fileName = '材料成本汇总_' . $projectLabel . '_' . $exportDay . '_' . $exportSequence . '.xlsx';
        if ($search !== '') {
            $searchLabel = Support::safeFileSegment($search);
            if ($searchLabel !== '') {
                $fileName = $searchLabel . '_' . $fileName;
            }
        }

        $filterNotes = [];
        if ($discipline !== '') {
            $filterNotes[] = '专业 ' . $discipline;
        }
        if ($search !== '') {
            $filterNotes[] = '搜索「' . $search . '」';
        }

        $body = XlsxWorkbook::build('材料成本汇总', $headers, $rows, [
            'title' => '💰 ' . $project['project_name'] . '材料成本汇总',
            'meta' => [
                '导出时间: ' . Support::nowLocal('Y-m-d H:i:s'),
                '材料行数: ' . count($summary['rows']) . ($filterNotes === [] ? '（全部专业）' : '（' . implode(' · ', $filterNotes) . '）'),
                '口径: 目标成本为成本价口径（数量×不含税单价，不含管理费、利润、税）；实际与子件已发生同口径；缺失数据显示「未知」，不按 0 计',
            ],
            'fixedWidths' => [
                0 => 18.0,
                1 => 18.0,
                2 => 34.0,
                3 => 8.0,
                4 => 10.0,
                5 => 12.0,
                6 => 14.0,
                7 => 12.0,
                8 => 14.0,
                9 => 14.0,
                10 => 14.0,
                11 => 12.0,
            ],
            'highlightRows' => $highlightRows,
        ]);
        Support::audit(
            $this->context->db,
            'material.cost_summary.export',
            'Exported ' . count($summary['rows']) . ' material cost-summary rows for project ' . $projectId
                . ($filterNotes === [] ? ' (all disciplines).' : ' (' . implode('; ', $filterNotes) . ').')
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * 清单成本对比（三向对比报表）：清单收入 / 测算成本 / 实际成本。
     * 只读聚合，口径集中在 CostComparisonService，页面不另算一套；
     * 实际成本未接入时显示「未接入」，不按 0 参与差额。
     */
    private function costComparisonIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $filters = [
            'discipline' => is_string($input['discipline'] ?? null) ? trim((string) $input['discipline']) : '',
        ];

        return $this->context->view('cost-comparison.php', [
            'title' => '清单成本对比',
            'currentProject' => $project,
            'report' => $this->costComparison->report($projectId, $filters['discipline']),
            'threePrice' => $this->costComparison->threePriceReport($projectId),
            'filters' => $filters,
            'moduleAssetVersions' => [
                'cost-comparison.css' => $this->context->assetVersion('material.management', 'cost-comparison.css'),
                'cost-comparison.js' => $this->context->assetVersion('material.management', 'cost-comparison.js'),
            ],
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 单专业三价对比页（一个专业一页）：入口是清单成本对比第四节的导航。
     * 数据仍由 CostComparisonService 统一聚合，页面不另算一套。
     */
    private function costComparisonDisciplineIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $requested = is_string($input['discipline'] ?? null) ? trim((string) $input['discipline']) : '';

        $threePrice = $this->costComparison->threePriceDiscipline($projectId, $requested);
        $group = $threePrice['group'];
        $groupName = $group === null ? '专业' : (string) $group['name'];

        return $this->context->view('cost-comparison-discipline.php', [
            'title' => $groupName . ' · 三价对比',
            'currentProject' => $project,
            'threePrice' => $threePrice,
            'discipline' => $group === null ? '' : (string) $group['code'],
            'moduleAssetVersions' => [
                'cost-comparison.css' => $this->context->assetVersion('material.management', 'cost-comparison.css'),
                'cost-comparison.js' => $this->context->assetVersion('material.management', 'cost-comparison.js'),
            ],
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 清单成本对比导出：三张工作表对应页面的三个区块（清单与测算 / 测算与实际 / 清单与实际）。
     * 缺数据显示「未接入」/「未归集」，不按 0 计；合计行高亮。
     */
    private function exportCostComparison(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $discipline = is_string($input['discipline'] ?? null) ? trim((string) $input['discipline']) : '';
        $sheets = $this->costComparison->exportSheets($projectId, (string) $project['project_name'], $discipline);

        $exportDay = Support::nowLocal('Ymd');
        $exportSequence = Support::nextDailySequence($this->context->db, 'material.cost_comparison.export_sequence', $exportDay);
        $projectLabel = Support::safeFileSegment((string) $project['project_name']) ?: '项目';
        $fileName = '清单成本对比_' . $projectLabel . '_' . $exportDay . '_' . $exportSequence . '.xlsx';

        $body = XlsxWorkbook::buildSheets($sheets);
        Support::audit(
            $this->context->db,
            'material.cost_comparison.export',
            'Exported cost comparison for project ' . $projectId
                . ' (discipline: ' . ($discipline === '' ? 'all' : $discipline) . ').'
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * 单专业三价对比导出：只导当前专业的材料三价明细（一张表，列与页面明细表一致），
     * 不重复总表导出的四个区块。文件名带项目 + 专业，便于和总表导出区分。
     */
    private function exportCostComparisonDiscipline(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $discipline = is_string($input['discipline'] ?? null) ? trim((string) $input['discipline']) : '';
        $three = $this->costComparison->threePriceDiscipline($projectId, $discipline);
        $group = $three['group'] ?? null;
        $groupName = (string) ($group['name'] ?? '专业');
        $sheets = $this->costComparison->disciplineExportSheets($projectId, (string) $project['project_name'], $discipline);

        $exportDay = Support::nowLocal('Ymd');
        $exportSequence = Support::nextDailySequence($this->context->db, 'material.cost_comparison.discipline_export_sequence', $exportDay);
        $projectLabel = Support::safeFileSegment((string) $project['project_name']) ?: '项目';
        $groupLabel = Support::safeFileSegment($groupName) ?: '专业';
        $fileName = '三价对比_' . $projectLabel . '_' . $groupLabel . '_' . $exportDay . '_' . $exportSequence . '.xlsx';

        $body = XlsxWorkbook::buildSheets($sheets);
        Support::audit(
            $this->context->db,
            'material.cost_comparison.discipline.export',
            'Exported three-price comparison for project ' . $projectId . ' (discipline: ' . ($discipline === '' ? 'default' : $discipline) . ').'
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * 上传甲方导出的 xlsx，按工作表名识别专业后逐表导入。
     * 识别不出专业的工作表整体跳过并在提示里点名，绝不猜一个专业写库。
     */
    /**
     * 下载导入模板：每个专业一张「xx工程分部分项」工作表（表名满足导入识别规则），
     * 第一页是填写说明。列头与 TenderBoqService 的表头映射一一对应。
     */
    private function boqImportTemplate(): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');

        $headers = ['清单序号', '项目编码', '项目名称', '工作内容描述', '计量单位', '数量', '综合单价', '分组', '备注'];
        $widths = [0 => 10.0, 1 => 20.0, 2 => 32.0, 3 => 48.0, 4 => 10.0, 5 => 12.0, 6 => 14.0, 7 => 26.0, 8 => 26.0];

        $sheets = [[
            'name' => '填写说明',
            'headers' => ['项', '说明'],
            'rows' => [
                ['工作表命名', '一个专业一张表，表名必须同时含「分部分项」和专业词；已预置：装饰工程分部分项、电气工程分部分项、给排水工程分部分项、弱电工程分部分项、暖通工程分部分项。'],
                ['必填列', '清单序号、项目编码、项目名称、计量单位、数量、综合单价；缺任何一项该行会被跳过。'],
                ['可选列', '工作内容描述（每行一条定额子行：定额编号｜名称｜数量单位｜单价）、分组（分项路径，如「二层 / 拆除工程」）、备注。'],
                ['单位写法', '面积写 m^2、体积写 m^3、长度写 m；父材料单位必须与清单单位一致，否则无法关联。'],
                ['重复导入', '按项目编码幂等更新，不会产生重复行；改数量或单价会就地覆盖。'],
                ['示例行', '1 ｜ Z011601001001 ｜ 砖砌体拆除 ｜ 拆除 240 墙，含垃圾清理 ｜ m^2 ｜ 12.5 ｜ 86.50 ｜ 二层 / 拆除工程 ｜'],
            ],
            'options' => ['title' => '招标清单导入模板 · 填写说明', 'fixedWidths' => [0 => 18.0, 1 => 96.0]],
        ]];
        foreach (['装饰工程分部分项', '电气工程分部分项', '给排水工程分部分项', '弱电工程分部分项', '暖通工程分部分项'] as $sheetName) {
            $sheets[] = [
                'name' => $sheetName,
                'headers' => $headers,
                'rows' => [],
                'options' => ['fixedWidths' => $widths],
            ];
        }

        $body = XlsxWorkbook::buildSheets($sheets);
        Support::audit($this->context->db, 'material.tender.boq.template', 'Downloaded import template.');

        return PluginResponse::download(
            '招标清单导入模板.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    private function importBoqFile(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();

        $files = $input['_files'] ?? null;
        $file = is_array($files) ? ($files['boq_file'] ?? null) : null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException('请选择一份有效的 .xlsx 清单文件。', 422);
        }
        $temporaryPath = $file['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
            throw new HttpException('上传文件校验失败。', 422);
        }

        $originalName = (string) ($file['name'] ?? 'boq.xlsx');
        if (!str_ends_with(strtolower($originalName), '.xlsx')) {
            throw new HttpException('仅支持 .xlsx 文件；旧版 .xls 请先在 Excel 中另存为 .xlsx。', 422);
        }

        $reader = new TenderBoqXlsxReader($temporaryPath);
        $batch = 'web-' . date('YmdHis');
        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $summary = [];
        $notes = [];

        foreach ($reader->sheetNames() as $sheetName) {
            // 只导入分部分项表；措施项目、费用汇总、工料机汇总表另行处理。
            if (!str_contains($sheetName, '分部分项')) {
                continue;
            }
            $code = $this->tenderBoq->disciplineForSheetName($sheetName);
            if ($code === null) {
                $notes[] = '未识别专业的表已跳过：' . mb_substr($sheetName, 0, 40);
                continue;
            }

            $text = $reader->toTabSeparated($sheetName);
            $preview = $this->tenderBoq->parse($text);
            if ($preview['items'] === []) {
                $notes[] = '未解析到清单项的表已跳过：' . mb_substr($sheetName, 0, 40);
                continue;
            }

            $result = $this->tenderBoq->import($projectId, $code, $text, $batch);
            $inserted += $result['inserted'];
            $updated += $result['updated'];
            $skipped += $result['skipped'];

            $label = $this->disciplineLabel($code);
            $summary[] = $label . ' ' . ($result['inserted'] + $result['updated']) . ' 条';
            foreach (array_slice($result['issues'], 0, 3) as $issue) {
                $notes[] = $label . '：' . $issue;
            }
        }

        if ($summary === []) {
            throw new HttpException('未在该文件中找到可导入的分部分项清单表。', 422);
        }

        Support::audit($this->context->db, 'material.tender.boq.import', 'Imported ' . $inserted . ' row(s), updated ' . $updated . '.');
        Support::flash('清单导入完成：新增 ' . $inserted . ' 条，更新 ' . $updated . ' 条，跳过 ' . $skipped . ' 行（' . implode('、', $summary) . '）'
            . ($notes === [] ? '' : '。需确认：' . implode('；', array_slice($notes, 0, 4))));
        return PluginResponse::redirect('?page=tender-list');
    }

    private function saveBoqItem(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();
        $async = ($input['async'] ?? '') === '1';

        try {
            $code = trim((string) ($input['material_code'] ?? ''));
            if ($code !== '') {
                $materialId = $this->tenderBoq->materialIdByCode($projectId, $code);
                if ($materialId === null) {
                    throw new HttpException('材料编码「' . $code . '」在当前项目中不存在，请先在材料表中新建。', 422);
                }
                $input['material_id'] = $materialId;
            }

            $id = $this->tenderBoq->saveItem($projectId, $input);
            // 行内编辑：返回最新记录，前端就地改写这一行，不整页刷新。
            if ($async) {
                Support::audit($this->context->db, 'material.tender.boq.save', 'Record ' . $id . '.');
                return $this->boqItemJson($projectId, $id);
            }
            return $this->complete('material.tender.boq.save', '清单项已保存。', $id, '?page=tender-list');
        } catch (HttpException $exception) {
            if ($async) {
                return PluginResponse::raw(
                    (string) json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE),
                    'application/json; charset=utf-8',
                    ['Cache-Control' => 'private, no-store']
                );
            }
            throw $exception;
        }
    }

    /** 读取单条清单项（编辑弹层回填）。 */
    private function boqItemDetail(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        return $this->boqItemJson($this->currentProjectId(), $this->requiredId($input, 'boq_item_id'));
    }

    private function boqItemJson(int $projectId, int $boqItemId): PluginResponse
    {
        $item = $this->tenderBoq->itemDetail($projectId, $boqItemId);
        if ($item === null) {
            throw new HttpException('清单项不存在或不属于当前项目。', 404);
        }
        return PluginResponse::raw(
            (string) json_encode(['ok' => true, 'item' => $item], JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * 批量挂接一屏（一个专业）的父材料。
     * 空编码即“这行不动”，因此一次保存不会把没填的行清空。
     */
    private function assignBoqMaterials(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();

        $codes = $input['material'] ?? [];
        if (!is_array($codes)) {
            throw new HttpException('提交的内容格式不正确。', 422);
        }

        // 解除优先：被解除的行不再参与本批挂接，避免同一次提交里先挂后解互相打架。
        $clearId = (int) ($input['clear_item'] ?? 0);
        if ($clearId > 0) {
            $this->tenderBoq->assignMaterial($projectId, $clearId, 0);
            unset($codes[$clearId]);
        }

        $result = $this->tenderBoq->assignMaterialsBatch($projectId, $codes);
        $message = '已更新 ' . $result['updated'] . ' 条材料关联。';
        if ($result['failed'] !== []) {
            $detail = [];
            foreach (array_slice($result['failed'], 0, 3) as $failure) {
                $detail[] = '清单项 #' . $failure['boq_item_id'] . ' ' . $failure['message'];
            }
            $message .= ' 有 ' . count($result['failed']) . ' 条未保存：' . implode('；', $detail)
                . (count($result['failed']) > 3 ? ' …' : '');
        }

        Support::audit($this->context->db, 'material.tender.boq.materials', 'Updated ' . $result['updated'] . ' material link(s).');
        Support::flash($message, $result['failed'] === [] ? 'success' : 'warning');

        $discipline = is_string($input['discipline_code'] ?? null) ? (string) $input['discipline_code'] : '';
        return PluginResponse::redirect('?page=tender-list' . ($discipline !== '' ? '&discipline=' . urlencode($discipline) : ''));
    }

    /**
     * 清单进度驱动器页面。
     *
     * 与工程消项页完全独立：这里只算清单自身的完成度，消项数据仅作为只读对照列出现。
     */
    private function boqProgressIndex(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $filters = [
            'discipline' => is_string($input['discipline'] ?? null) ? (string) $input['discipline'] : '',
            'search' => $this->estimateSearchKeyword($input['search'] ?? null),
        ];

        $board = $this->boqProgress->board($projectId, $filters['discipline'], $filters['search']);

        return $this->context->view('boq-progress.php', [
            'title' => '清单进度驱动器',
            'currentProject' => $project,
            'disciplines' => $this->tenderBoq->disciplines(),
            'board' => $board,
            'filters' => $filters,
            'canEdit' => Support::hasPermission($this->context->db, 'edit_tender_list'),
            'moduleAssetVersions' => [
                'boq-progress.js' => $this->context->assetVersion('material.management', 'boq-progress.js'),
                'boq-progress.css' => $this->context->assetVersion('material.management', 'boq-progress.css'),
            ],
            'pageStyles' => [['module' => 'material.management', 'file' => 'boq-progress.css', 'version' => $this->context->assetVersion('material.management', 'boq-progress.css')]],
            'pageScripts' => [['module' => 'material.management', 'file' => 'boq-progress.js', 'version' => $this->context->assetVersion('material.management', 'boq-progress.js')]],
            'nav' => $this->nav(),
        ]);
    }

    /**
     * 保存单条进度。
     *
     * 滑块拖动走 async=1，只回传这一行的状态与所属分组的重算统计，页面不重载、也不留快照。
     */
    private function saveBoqProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();
        $id = $this->requiredId($input, 'boq_item_id');
        $async = ($input['async'] ?? '') === '1';

        $payload = [];
        foreach (['percent', 'planned_start_date', 'planned_end_date', 'note'] as $field) {
            if (array_key_exists($field, $input)) {
                $payload[$field] = $input[$field];
            }
        }
        if ($payload === []) {
            throw new HttpException('没有提交需要保存的进度内容。', 422);
        }

        try {
            $item = $this->boqProgress->saveItem($projectId, $id, $payload, $this->userId());
        } catch (HttpException $exception) {
            if ($async) {
                return $this->progressErrorJson($exception->getMessage());
            }
            throw $exception;
        }

        Support::audit(
            $this->context->db,
            'material.tender.boq.progress',
            'Save progress record ' . $id . ' at ' . $item['percent'] . '%.'
        );

        if ($async) {
            $board = $this->boqProgress->board($projectId);
            return PluginResponse::raw(
                (string) json_encode([
                    'ok' => true,
                    'message' => '已保存',
                    'item' => $item,
                    'stats' => $this->progressStatsPayload($board),
                ], JSON_UNESCAPED_UNICODE),
                'application/json; charset=utf-8',
                ['Cache-Control' => 'private, no-store']
            );
        }

        Support::flash('进度已保存。');
        return PluginResponse::redirect('?page=boq-progress');
    }

    /**
     * 组级批量排期：按「专业 + group_path」一次下发计划起止，或清除排期。
     * 只动计划日期与 updated_by，完成度和备注原样保留。
     */
    private function planBoqProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();

        $groupPath = is_string($input['group_path'] ?? null) ? trim((string) $input['group_path']) : '';
        $discipline = is_string($input['discipline_code'] ?? null) ? (string) $input['discipline_code'] : '';
        $clear = (int) ($input['clear_plan'] ?? 0) === 1;

        if ($clear) {
            $count = $this->boqProgress->clearGroupPlan($projectId, $groupPath, $discipline, $this->userId());
            $message = '已清除 ' . $count . ' 条计划日期。';
        } else {
            $count = $this->boqProgress->planGroup(
                $projectId,
                $groupPath,
                $discipline,
                $input['planned_start_date'] ?? null,
                $input['planned_end_date'] ?? null,
                $this->userId()
            );
            $message = '已为 ' . $count . ' 条更新计划日期。';
        }

        Support::audit(
            $this->context->db,
            'material.tender.boq.progress.plan',
            ($clear ? 'Clear' : 'Plan') . ' group "' . ($groupPath === '' ? '(未分组)' : $groupPath) . '": ' . $count . ' row(s).'
        );
        Support::flash($message);

        return PluginResponse::redirect('?page=boq-progress');
    }

    /** 清空本项目全部进度：完成度归零、计划与备注清空。前端必须二次确认。 */
    private function resetBoqProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();
        $count = $this->boqProgress->resetProject($projectId, $this->userId());

        Support::audit($this->context->db, 'material.tender.boq.progress.reset', 'Reset project ' . $projectId . ': ' . $count . ' row(s).');
        Support::flash('已清空本项目 ' . $count . ' 条进度。');

        return PluginResponse::redirect('?page=boq-progress');
    }

    /**
     * 导出「形象进度确认单」：一行一个分组，形象进度取金额加权百分比，
     * 版式对齐施工日志里在用的确认单（标题 + 四方单位 + 五列表格 + 监理/审核/签字/日期）。
     */
    private function exportImageProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $projectName = (string) $project['project_name'];

        $today = Support::nowLocal('Y-m-d');
        $from = $this->normaliseReportDate($input['from'] ?? null) ?? Support::nowLocal('Y-m-01');
        $to = $this->normaliseReportDate($input['to'] ?? null) ?? $today;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $rows = $this->boqProgress->imageProgressRows($projectId);
        $siteAddress = trim((string) ($project['site_address'] ?? ''));
        $body = XlsxWorkbook::build(
            '形象进度确认单',
            ['序号', '工程名称', '单位', '形象进度', '备注'],
            array_map(
                static fn (array $row): array => [$row['seq'], $row['name'], $row['unit'], $row['progress'], $row['note']],
                $rows
            ),
            [
                'title' => $this->chineseDate($from) . '—' . $this->chineseDate($to) . '形象进度确认单',
                'meta' => [
                    // 与实样一致：工程名称后跟括号里的施工地址；没填地址就只写项目名。
                    '工程名称：' . $projectName . ($siteAddress === '' ? '' : '（' . $siteAddress . '）'),
                    '建设单位：' . $this->reportParty($project, 'client') . '　　　　施工单位：' . $this->reportParty($project, 'contractor'),
                    '监理单位：' . $this->reportParty($project, 'supervisor') . '　　　设计、多媒体单位：' . $this->reportParty($project, 'designer'),
                ],
                'fixedWidths' => [7, 30, 9, 26, 38],
                'footer' => [
                    [],
                    [['text' => '监理单位：' . $this->reportParty($project, 'supervisor'), 'span' => 5]],
                    [],
                    [['text' => '审核意见：', 'span' => 2], ['text' => '签字/盖章：', 'span' => 3]],
                    [['text' => '', 'span' => 3], ['text' => '日期：' . $this->chineseDate($to), 'span' => 2, 'align' => 'right']],
                ],
            ]
        );

        $fileName = '形象进度确认单_' . Support::safeFileSegment($projectName)
            . '_' . str_replace('-', '', $from) . '-' . str_replace('-', '', $to) . '.xlsx';
        Support::audit($this->context->db, 'material.tender.boq.progress.image_export', 'Export ' . count($rows) . ' group row(s).');

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /** 只接受 YYYY-MM-DD，其余一律当没填。 */
    private function normaliseReportDate(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match)) {
            return null;
        }
        if (!checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        return $value;
    }

    private function chineseDate(string $date): string
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return $year . '年' . $month . '月' . $day . '日';
    }

    /**
     * 确认单上的四方单位名：先读项目档案（项目设置里录入，随项目走），
     * 没填才回落到系统设置；两边都空就留空给手填，不编造。
     */
    private function reportParty(array $project, string $role): string
    {
        $column = [
            'client' => 'client_name',
            'contractor' => 'contractor_name',
            'supervisor' => 'supervisor_name',
            'designer' => 'designer_name',
        ][$role] ?? '';
        $fromProject = $column === '' ? '' : trim((string) ($project[$column] ?? ''));
        if ($fromProject !== '') {
            return $fromProject;
        }

        $stmt = $this->context->db->prepare('SELECT setting_value FROM System_Settings WHERE setting_key = :key');
        $stmt->execute(['key' => 'progress.report.' . $role]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? trim($value) : '';
    }

    /** 导出进度工作簿（分组汇总 + 明细两张表）。这也是本项目“历史”的正式载体，库里不留快照。 */
    private function exportBoqProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $discipline = is_string($input['discipline_code'] ?? null) ? (string) $input['discipline_code'] : '';

        $groupRows = $this->boqProgress->groupExportRows($projectId);
        $detailRows = $this->boqProgress->detailExportRows($projectId, $discipline);

        $body = XlsxWorkbook::buildSheets([
            [
                'name' => '分组进度',
                'headers' => [
                    '专业', '分组', '条目数', '已完成', '进行中', '未开始', '逾期未开始', '滞后', '未排计划',
                    '按项完成度%', '金额加权%', '清单合价', '已完成产值', '计划开始', '计划完成', '目标%',
                ],
                'rows' => $groupRows,
            ],
            [
                'name' => '明细进度',
                'headers' => [
                    '专业', '分组', '序号', '项目编码', '项目名称', '项目特征', '单位', '数量', '单价', '合价',
                    '计划开始', '计划完成', '目标%', '实际%', '偏差', '状态', '备注', '更新人', '更新时间',
                ],
                'rows' => $detailRows,
            ],
        ]);

        $fileName = '清单进度_' . Support::safeFileSegment((string) $project['project_name']) . '_' . Support::nowLocal('Ymd') . '.xlsx';
        Support::audit($this->context->db, 'material.tender.boq.progress.export', 'Export ' . count($detailRows) . ' row(s).');

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /** 备份为 JSON：自包含项目名与量价，用于换机/回滚，不做服务端快照。 */
    private function backupBoqProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];

        $payload = $this->boqProgress->backup($projectId, (string) $project['project_name']);
        $fileName = '清单进度备份_' . Support::safeFileSegment((string) $project['project_name']) . '_' . Support::nowLocal('Ymd_His') . '.json';
        Support::audit($this->context->db, 'material.tender.boq.progress.backup', 'Backup ' . $payload['count'] . ' row(s).');

        return PluginResponse::download(
            $fileName,
            'application/json',
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    /**
     * 从 JSON 备份恢复：只回写完成度、计划、备注，绝不改清单编码/名称/数量/单价。
     */
    private function restoreBoqProgress(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();

        $files = $input['_files'] ?? null;
        $file = is_array($files) ? ($files['progress_file'] ?? null) : null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException('请选择要恢复的 JSON 备份文件。', 422);
        }
        $temporaryPath = (string) ($file['tmp_name'] ?? '');
        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new HttpException('上传文件校验失败，请重新选择。', 422);
        }
        $raw = (string) file_get_contents($temporaryPath);
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw new HttpException('备份文件不是合法的 JSON。', 422);
        }

        $result = $this->boqProgress->restore($projectId, $payload, $this->userId());

        Support::audit(
            $this->context->db,
            'material.tender.boq.progress.restore',
            'Restore: matched ' . $result['matched'] . ', updated ' . $result['updated']
                . ', skipped ' . $result['skipped'] . ', missing ' . $result['missing'] . '.'
        );
        Support::flash(sprintf(
            '恢复完成：匹配 %d 条，更新 %d 条，跳过 %d 条，未在本项目找到 %d 条。',
            $result['matched'],
            $result['updated'],
            $result['skipped'],
            $result['missing']
        ), $result['missing'] > 0 ? 'warning' : 'success');

        return PluginResponse::redirect('?page=boq-progress');
    }

    /** 局部保存失败的回执，格式与成功一致，前端只需读 ok。 */
    private function progressErrorJson(string $message): PluginResponse
    {
        return PluginResponse::raw(
            (string) json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * 给前端重算用的统计包：全项目 + 各专业 + 各分组（键为「专业|分组路径」）。
     * 口径与后端完全同源，前端不再自算百分比。
     */
    private function progressStatsPayload(array $board): array
    {
        $disciplines = [];
        $groups = [];
        foreach ($board['disciplines'] as $discipline) {
            $disciplines[$discipline['code']] = $this->progressStatsScalar($discipline['stats']);
            foreach ($discipline['groups'] as $group) {
                $groups[$discipline['code'] . '|' . $group['path']] = $this->progressStatsScalar($group['stats']);
            }
        }

        return [
            'overall' => $this->progressStatsScalar($board['overall']),
            'disciplines' => $disciplines,
            'groups' => $groups,
        ];
    }

    private function progressStatsScalar(array $stats): array
    {
        return [
            'items' => $stats['items'],
            'wavg' => $stats['wavg'],
            'avg' => $stats['avg'],
            'countWavg' => $stats['countWavg'],
            'target' => $stats['target'],
            'done' => $stats['done'],
            'doing' => $stats['doing'],
            'todo' => $stats['todo'],
            'overdue' => $stats['overdue'],
            'lagging' => $stats['lagging'],
            'unplanned' => $stats['unplanned'],
            'amount' => round($stats['amount'], 2),
            'doneAmount' => round($stats['doneAmount'], 2),
        ];
    }

    private function deleteBoqItem(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $id = $this->requiredId($input, 'boq_item_id', 'delete_item');
        $this->tenderBoq->deleteItem($this->currentProjectId(), $id);
        return $this->complete('material.tender.boq.delete', '清单项已删除。', $id, '?page=tender-list');
    }

    /**
     * 给清单项挂父材料（传 0 即解除）。
     * 单位必须与清单一致，服务层会拒绝并把差异说明清楚。
     */
    private function assignBoqMaterial(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $projectId = $this->currentProjectId();
        $id = $this->requiredId($input, 'boq_item_id');
        // 单元即存：选完材料就发一次局部请求，页面不重载。返回 JSON 由前端就地更新这一行。
        $async = ($input['async'] ?? '') === '1';

        try {
            $materialId = (int) ($input['material_id'] ?? 0);
            if ((int) ($input['clear'] ?? 0) === 1) {
                $this->tenderBoq->assignMaterial($projectId, $id, 0);
                if ($async) {
                    Support::audit($this->context->db, 'material.tender.boq.material', 'Clear record ' . $id . '.');
                    return $this->boqLinkJson($id, 0, '已解除材料关联。');
                }
                return $this->complete('material.tender.boq.material', '已解除材料关联。', $id, '?page=tender-list');
            }

            $code = trim((string) ($input['material_code'] ?? ''));
            if ($code !== '') {
                $materialId = $this->tenderBoq->materialIdByCode($projectId, $code) ?? 0;
                if ($materialId === 0) {
                    throw new HttpException('材料编码「' . $code . '」在当前项目中不存在，请先在材料表中新建。', 422);
                }
            }

            $this->tenderBoq->assignMaterial($projectId, $id, $materialId);
            $message = $materialId > 0 ? '已关联父材料。' : '已解除材料关联。';
            if ($async) {
                Support::audit($this->context->db, 'material.tender.boq.material', 'Link record ' . $id . '.');
                return $this->boqLinkJson($id, $materialId, $message);
            }
            return $this->complete('material.tender.boq.material', $message, $id, '?page=tender-list');
        } catch (HttpException $exception) {
            if ($async) {
                return PluginResponse::raw(
                    (string) json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE),
                    'application/json; charset=utf-8',
                    ['Cache-Control' => 'private, no-store']
                );
            }
            throw $exception;
        }
    }

    /** 单条挂接的 JSON 回执：带上名称与单位，前端直接改写这一格。 */
    private function boqLinkJson(int $boqItemId, int $materialId, string $message, array $extra = []): PluginResponse
    {
        $record = null;
        if ($materialId > 0) {
            foreach ($this->tenderBoq->materialOptions($this->currentProjectId()) as $option) {
                if ((int) $option['material_id'] === $materialId) {
                    $record = $option;
                    break;
                }
            }
        }

        return PluginResponse::raw(
            (string) json_encode([
                'ok' => true,
                'boq_item_id' => $boqItemId,
                'material_id' => $materialId,
                'material_code' => $record['material_code'] ?? null,
                'material_name' => $record['material_name'] ?? null,
                'material_unit' => $record['unit'] ?? null,
                'message' => $message,
            ] + $extra, JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * 清单里找不到对应父材料时的一键兜底：按清单项新建父材料并立即挂接。
     * 名称/单位默认取清单项（保证单位一致），编码可留空自动生成。
     */
    private function createBoqMaterial(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        Support::requirePermission($this->context->db, 'edit_materials');
        $projectId = $this->currentProjectId();
        $id = $this->requiredId($input, 'boq_item_id');
        $async = ($input['async'] ?? '') === '1';

        try {
            $item = $this->tenderBoq->itemDetail($projectId, $id);
            if ($item === null) {
                throw new HttpException('清单项不存在或不属于当前项目。', 404);
            }

            $name = trim((string) ($input['material_name'] ?? ''));
            if ($name === '') {
                $name = (string) $item['item_name'];
            }
            // 父材料单位一律取清单单位：不允许前端改成别的，口径跟着清单走。
            $unit = (string) $item['unit'];
            $code = trim((string) ($input['material_code'] ?? ''));
            if ($code === '') {
                $code = $this->suggestBoqMaterialCode($projectId, $id);
            }
            // 先解析子材料，避免父材料建完才发现数据格式不对。
            $childRows = $this->parseBoqChildRows((string) ($input['children'] ?? ''));

            $materialId = $this->catalog->saveMaterial($projectId, [
                'material_code' => $code,
                'material_name' => $name,
                'unit' => $unit,
                'category_id' => (string) ((int) ($input['category_id'] ?? 0) ?: ''),
            ]);
            $this->tenderBoq->assignMaterial($projectId, $id, $materialId);

            // 子材料组成一并落库：新建的父材料只有带了子材料，才会出现在可关联列表里。
            $added = 0;
            $warnings = [];
            foreach ($childRows as $child) {
                try {
                    $this->catalog->saveComposition($projectId, [
                        'parent_material_id' => (string) $materialId,
                        'child_material_id' => (string) $child['child_material_id'],
                        'quantity' => $child['quantity'],
                    ]);
                    $added++;
                } catch (HttpException $exception) {
                    $warnings[] = $exception->getMessage();
                }
            }

            Support::audit($this->context->db, 'material.tender.boq.create-material', 'Record ' . $id . ' -> material ' . $materialId . ' (+' . $added . ' children).');

            $message = '已新建父材料并关联。';
            if ($async) {
                return $this->boqLinkJson($id, $materialId, $message, [
                    'created' => 1,
                    'child_count' => $added,
                    'warnings' => $warnings,
                ]);
            }
            return $this->complete('material.tender.boq.create-material', $message, $id, '?page=tender-list');
        } catch (HttpException $exception) {
            if ($async) {
                return PluginResponse::raw(
                    (string) json_encode(['ok' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE),
                    'application/json; charset=utf-8',
                    ['Cache-Control' => 'private, no-store']
                );
            }
            throw $exception;
        }
    }

    /** 解析一键新建时附带的子材料组成（JSON 数组）。数量系数默认 1，交给组成服务做严格校验。 */
    private function parseBoqChildRows(string $json): array
    {
        $json = trim($json);
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new HttpException('子材料数据格式无效。', 422);
        }
        $rows = [];
        foreach (array_slice($decoded, 0, 50) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $childId = (int) ($row['child_material_id'] ?? 0);
            if ($childId <= 0) {
                continue;
            }
            $quantity = trim((string) ($row['quantity'] ?? ''));
            if ($quantity === '') {
                $quantity = '1';
            }
            $rows[] = ['child_material_id' => $childId, 'quantity' => $quantity];
        }
        return $rows;
    }

    /** 自动编码：M-<清单项id>，撞号时加序号后缀。 */
    private function suggestBoqMaterialCode(int $projectId, int $boqItemId): string
    {
        $base = 'M-' . $boqItemId;
        $code = $base;
        $suffix = 1;
        while ($this->tenderBoq->materialIdByCode($projectId, $code) !== null) {
            $code = $base . '-' . (++$suffix);
        }
        return $code;
    }

    private function disciplineLabel(string $code): string
    {
        foreach ($this->tenderBoq->disciplines() as $discipline) {
            if ($discipline['discipline_code'] === $code) {
                return (string) $discipline['discipline_name'];
            }
        }
        return $code;
    }

    private function saveCategory(array $input): PluginResponse
    {
        $projectId = $this->requireMaterialEdit();
        $id = $this->catalog->saveCategory($projectId, $input);
        return $this->complete('material.category.save', '材料分类已保存。', $id, '?page=materials');
    }

    private function deleteCategory(array $input): PluginResponse
    {
        $projectId = $this->requireMaterialEdit();
        Support::requirePermission($this->context->db, 'delete_materials');
        $id = $this->requiredId($input, 'category_id');
        $this->catalog->deleteCategory($projectId, $id);
        return $this->complete('material.category.delete', '材料分类已删除。', $id, '?page=materials');
    }

    private function saveMaterial(array $input): PluginResponse
    {
        $projectId = $this->requireMaterialEdit();
        $id = $this->catalog->saveMaterial($projectId, $input);
        // Continuous catalogue entry posts asynchronously: answer with the saved
        // record so the list, category counts and edit dialogs refresh in place.
        // The same permissions, project context and audit trail apply as for a
        // normal form post.
        if (($input['async'] ?? '') === '1') {
            Support::audit($this->context->db, 'material.save', 'Record ' . $id . '.');
            $record = null;
            foreach ($this->catalog->materialData($projectId)['materials'] as $row) {
                if ((int) $row['material_id'] === $id) {
                    $record = $row;
                    break;
                }
            }
            if ($record === null) {
                throw new HttpException('材料已保存，但暂时无法读取记录，请刷新页面。', 500);
            }
            return PluginResponse::raw(
                (string) json_encode(['ok' => true, 'id' => $id, 'material' => $record], JSON_UNESCAPED_UNICODE),
                'application/json; charset=utf-8',
                ['Cache-Control' => 'private, no-store']
            );
        }
        return $this->complete('material.save', '材料已保存。', $id, '?page=materials');
    }

    private function deleteMaterial(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_materials');
        Support::requirePermission($this->context->db, 'delete_materials');
        $projectId = $this->currentProjectId();
        $id = $this->requiredId($input, 'material_id');
        $this->catalog->deleteMaterial($projectId, $id);
        return $this->complete('material.delete', '材料已删除。', $id, '?page=materials');
    }

    private function saveComposition(array $input): PluginResponse
    {
        $projectId = $this->requireMaterialEdit();
        $id = $this->catalog->saveComposition($projectId, $input);
        // The material edit dialog adds children one after another: answer
        // asynchronously so the dialog can stay open, append the new row and
        // clear the picker instead of reloading and bouncing to the list page.
        // Same permissions, project scope, validation and audit as a normal post.
        if (($input['async'] ?? '') === '1') {
            Support::audit($this->context->db, 'material.composition.save', 'Record ' . $id . '.');
            $parentId = $this->requiredId($input, 'parent_material_id');
            $childId = $this->requiredId($input, 'child_material_id');
            return $this->compositionJson($projectId, $parentId, $id, [], $childId);
        }
        return $this->complete('material.composition.save', '材料组成已保存。', $id, '?page=materials');
    }

    /**
     * Bottom-up entry: create an assembly parent from a child and attach it as
     * the first component. Answers with the same JSON shape as in-dialog
     * composition edits so the page can refresh one row and open the new parent.
     */
    private function createParentWithChild(array $input): PluginResponse
    {
        $projectId = $this->requireMaterialEdit();
        $result = $this->catalog->createParentWithChild($projectId, $input);
        if (($input['async'] ?? '') === '1') {
            Support::audit(
                $this->context->db,
                'material.parent.create',
                'Record ' . $result['parent_material_id'] . '.'
            );
            return $this->compositionJson(
                $projectId,
                $result['parent_material_id'],
                $result['composition_id'],
                ['created_parent_material_id' => $result['parent_material_id']],
                $this->requiredId($input, 'child_material_id')
            );
        }
        return $this->complete(
            'material.parent.create',
            '父项已创建，子材料已纳入。',
            $result['parent_material_id'],
            '?page=materials'
        );
    }

    private function deleteComposition(array $input): PluginResponse
    {
        $projectId = $this->requireMaterialEdit();
        $id = $this->requiredId($input, 'composition_id');
        $edge = $this->catalog->deleteComposition($projectId, $id);
        if (($input['async'] ?? '') === '1') {
            Support::audit($this->context->db, 'material.composition.delete', 'Record ' . $id . '.');
            return $this->compositionJson($projectId, (int) $edge['parent_material_id'], null, [
                'removed' => [
                    'composition_id' => $id,
                    'child_material_id' => (int) $edge['child_material_id'],
                ],
            ], (int) $edge['child_material_id']);
        }
        return $this->complete('material.composition.delete', '材料组成已删除。', $id, '?page=materials');
    }

    /**
     * JSON answer for in-dialog composition edits: the saved edge plus the
     * parent's fresh sample/exemption state and counts, so the dialog row and
     * the catalogue row can be updated in place without a second page load.
     */
    private function compositionJson(
        int $projectId,
        int $parentId,
        ?int $compositionId,
        array $extra = [],
        ?int $childId = null
    ): PluginResponse {
        $parent = null;
        $child = null;
        foreach ($this->catalog->materialData($projectId)['materials'] as $row) {
            $rowId = (int) $row['material_id'];
            if ($rowId === $parentId) {
                $parent = $row;
            }
            if ($childId !== null && $rowId === $childId) {
                $child = $row;
            }
        }
        if ($parent === null) {
            throw new HttpException('材料不存在或不属于当前项目。', 404);
        }
        $composition = null;
        if ($compositionId !== null) {
            foreach ($this->catalog->compositionsForParent($projectId, $parentId) as $row) {
                if ((int) $row['composition_id'] === $compositionId) {
                    $composition = $row;
                    break;
                }
            }
            if ($composition === null) {
                throw new HttpException('组成关系已保存，但暂时无法读取记录，请刷新页面重试。', 500);
            }
        }
        $payload = [
            'ok' => true,
            'id' => $compositionId,
            'composition' => $composition === null ? null : [
                'composition_id' => (int) $composition['composition_id'],
                'child_material_id' => (int) $composition['child_material_id'],
                'material_code' => (string) ($composition['material_code'] ?? ''),
                'material_name' => (string) $composition['material_name'],
                'unit' => (string) $composition['unit'],
                'quantity' => (string) $composition['quantity'],
            ],
            'parent' => [
                'material_id' => (int) $parent['material_id'],
                'material_name' => (string) $parent['material_name'],
                'sample_required' => (string) ($parent['sample_required'] ?? 'required'),
                'child_count' => (int) ($parent['child_count'] ?? 0),
                'parent_count' => (int) ($parent['parent_count'] ?? 0),
            ],
            // 子件侧的计数：从子件建父/加入父项后，列表里「被 N 个父项引用」同步刷新。
            'child' => $child === null ? null : [
                'material_id' => (int) $child['material_id'],
                'sample_required' => (string) ($child['sample_required'] ?? 'required'),
                'child_count' => (int) ($child['child_count'] ?? 0),
                'parent_count' => (int) ($child['parent_count'] ?? 0),
            ],
        ];
        return PluginResponse::raw(
            (string) json_encode($payload + $extra, JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'private, no-store']
        );
    }

    private function saveBrand(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_brands');
        Support::requirePermission($this->context->db, 'edit_brands');
        $id = $this->catalog->saveBrand($input);
        return $this->complete('material.brand.save', '品牌已保存。', $id, '?page=brands');
    }

    private function deleteBrand(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_brands');
        Support::requirePermission($this->context->db, 'delete_brands');
        $id = $this->requiredId($input, 'brand_id');
        $this->catalog->deleteBrand($id);
        return $this->complete('material.brand.delete', '品牌已删除。', $id, '?page=brands');
    }

    private function saveAuxiliary(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'manage_auxiliary_catalog');
        $this->requireUnifiedAuxiliaryMigration();
        $id = $this->catalog->saveAuxiliary($input, $this->userId());
        Support::audit(
            $this->context->db,
            'material.auxiliary.save',
            'Shared auxiliary ' . $id . ' saved: name=' . (string) ($input['aux_name'] ?? '')
                . ', unit=' . (string) ($input['unit'] ?? '') . '.'
        );
        Support::flash('辅材已保存。');
        // “保存并继续录入”只为连续登记同类辅材：回到列表页并重新打开新增窗口，
        // 单位沿用刚保存的这一条，避免每次从零开始点选。
        if (array_key_exists('continue', $input)) {
            return PluginResponse::redirect(
                '?page=auxiliary-materials&new=1&unit=' . rawurlencode(trim((string) ($input['unit'] ?? '')))
            );
        }
        return PluginResponse::redirect('?page=auxiliary-materials');
    }

    private function deleteAuxiliary(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'manage_auxiliary_catalog');
        $this->requireUnifiedAuxiliaryMigration();
        $id = $this->requiredId($input, 'aux_id');
        $this->catalog->deleteAuxiliary($id);
        Support::audit($this->context->db, 'material.auxiliary.delete', 'Shared auxiliary ' . $id . ' deleted.');
        Support::flash('辅材已删除。');
        return PluginResponse::redirect('?page=auxiliary-materials');
    }

    private function saveSupplier(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_suppliers');
        Support::requirePermission($this->context->db, 'edit_suppliers');
        $id = $this->catalog->saveSupplier($input);
        return $this->complete('material.supplier.save', '供应商已保存。', $id, '?page=suppliers');
    }

    private function deleteSupplier(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_suppliers');
        Support::requirePermission($this->context->db, 'edit_suppliers');
        $id = $this->requiredId($input, 'supplier_id');
        $this->catalog->deleteSupplier($id);
        return $this->complete('material.supplier.delete', '供应商已删除。', $id, '?page=suppliers');
    }

    private function saveSupplierMaterial(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_supplier_materials');
        Support::requirePermission($this->context->db, 'edit_supplier_materials');

        // 抽屉内保存：不跳页，就地刷新品牌详情，失败则把表单连提示一起回写。
        if ($this->isDrawerRequest()) {
            try {
                $id = $this->catalog->saveSupplierMaterial($input);
            } catch (HttpException $exception) {
                $existingId = (int) ($input['supplier_material_id'] ?? 0);
                $item = $existingId > 0 ? $this->catalog->supplierMaterial($existingId) : null;
                if ($item === null) {
                    throw $exception;
                }

                return $this->renderSupplierMaterialEdit(
                    $item,
                    (int) ($input['brand_context'] ?? 0),
                    $exception->getMessage()
                );
            }

            Support::audit($this->context->db, 'material.supplier_material.save', 'Record ' . $id . '.');
            $brandId = (int) ($input['brand_id'] ?? 0);
            if ($brandId < 1) {
                $brandId = (int) ($input['brand_context'] ?? 0);
            }

            return $this->renderBrandDetail($brandId, '供应商材料已保存。');
        }

        $id = $this->catalog->saveSupplierMaterial($input);
        return $this->complete('material.supplier_material.save', '供应商材料已保存。', $id, '?page=supplier-materials');
    }

    /** 抽屉里的 fetch 提交，靠自定义请求头区分，不走普通表单跳转。 */
    private function isDrawerRequest(): bool
    {
        return strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'fetch';
    }

    private function deleteSupplierMaterial(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_supplier_materials');
        Support::requirePermission($this->context->db, 'edit_supplier_materials');
        $id = $this->requiredId($input, 'supplier_material_id');
        $this->catalog->deleteSupplierMaterial($id);
        return $this->complete('material.supplier_material.delete', '供应商材料已删除。', $id, '?page=supplier-materials');
    }

    private function saveQuotation(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_quotations');
        Support::requirePermission($this->context->db, 'edit_material_quotations');
        $id = $this->catalog->saveQuotation($this->currentProjectId(), $input);
        return $this->complete('material.quotation.save', '报价已保存，版本已更新。', $id, '?page=quotations');
    }

    private function setDefaultQuotation(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_quotations');
        Support::requirePermission($this->context->db, 'edit_material_quotations');
        $materialId = $this->requiredId($input, 'material_id');
        $quotationId = $this->requiredId($input, 'quotation_id');
        $this->catalog->setDefaultQuotation($this->currentProjectId(), $materialId, $quotationId);
        return $this->complete('material.quotation.default', '默认报价已设置。', $quotationId, '?page=quotations');
    }

    private function clearDefaultQuotation(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_quotations');
        Support::requirePermission($this->context->db, 'edit_material_quotations');
        $materialId = $this->requiredId($input, 'material_id');
        $this->catalog->clearDefaultQuotation($this->currentProjectId(), $materialId);
        return $this->complete('material.quotation.clear_default', '默认报价已清除。', $materialId, '?page=quotations');
    }

    private function deleteQuotation(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_quotations');
        Support::requirePermission($this->context->db, 'edit_material_quotations');
        $id = $this->requiredId($input, 'quotation_id');
        $this->catalog->deleteQuotation($this->currentProjectId(), $id);
        return $this->complete('material.quotation.delete', '报价已删除。', $id, '?page=quotations');
    }

    private function saveSample(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_samples');
        Support::requirePermission($this->context->db, 'view_projects');
        $isEdit = isset($input['sample_id']) && $input['sample_id'] !== '';
        if (
            (isset($input['quotation_id']) && $input['quotation_id'] !== '')
            || ($isEdit && array_key_exists('quotation_id', $input))
        ) {
            Support::requirePermission($this->context->db, 'view_material_quotations');
            Support::requirePermission($this->context->db, 'edit_material_quotations');
        }
        if ($isEdit) {
            $this->requireSampleEdit();
        } else {
            $this->requireSampleCreate();
        }
        $project = $this->context->requireCurrentProject();
        $location = $input['location'] ?? null;
        if (!is_string($location) || !preg_match('/^(building|floor|area|room):([1-9]\d*)$/', $location, $matches)) {
            throw new HttpException('请选择当前项目中的有效样品位置。', 422);
        }
        $input['location_type'] = $matches[1];
        $input['location_id'] = $matches[2];
        $sampleId = $this->projectMaterials->saveSample(
            (int) $project['project_id'],
            $this->userId(),
            $input
        );
        return $this->complete('material.sample.save', '样品跟踪记录已保存。', $sampleId, '?page=samples');
    }

    private function archiveSample(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_samples');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'delete_sample');
        $project = $this->context->requireCurrentProject();
        $sampleId = $this->requiredId($input, 'sample_id');
        $this->projectMaterials->archiveSample(
            (int) $project['project_id'],
            $sampleId,
            $this->userId()
        );
        return $this->complete('material.sample.archive', '样品已删除，跟踪记录与图片保留（软删除）。', $sampleId, '?page=samples');
    }

    private function uploadSampleImage(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_samples');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'edit_sample');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $sampleId = $this->requiredId($input, 'sample_id');
        $this->projectMaterials->requireActiveSample($projectId, $sampleId);
        if (!$this->imageStorage->isConfigured()) {
            throw new HttpException(
                '尚未配置图片存储：请在文件模块“系统设置”完成设置，或核对部署环境变量与 AWS SDK。',
                503
            );
        }

        $file = $this->uploadedFile($input);
        $image = ImageUpload::inspect($file['path']);
        $originalName = ImageUpload::originalName($file['name'], $image['extension']);
        $objectKey = 'samples/' . $projectId . '/' . $sampleId . '/'
            . bin2hex(random_bytes(16)) . '.' . $image['extension'];

        $this->imageStorage->upload($objectKey, $file['path'], $image['mime']);
        try {
            $imageId = $this->projectMaterials->addImage(
                $projectId,
                $sampleId,
                $this->userId(),
                $objectKey,
                $originalName,
                $image['mime'],
                $image['size']
            );
        } catch (Throwable $exception) {
            try {
                $this->imageStorage->delete($objectKey);
            } catch (\RuntimeException $cleanupException) {
                error_log('Unable to remove an unreferenced R2 sample image: ' . get_class($cleanupException));
            }
            throw $exception;
        }

        Support::audit($this->context->db, 'material.sample.image.upload', 'Added image ' . $imageId . ' to sample ' . $sampleId . '.');
        Support::flash('样品图片已上传至私有对象存储。');
        return PluginResponse::redirect('?page=samples');
    }

    private function exportSamples(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_samples');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $canViewQuotations = Support::hasPermission($this->context->db, 'view_material_quotations');
        $samples = $this->projectMaterials->listSamples($projectId, $canViewQuotations, null);
        $this->attachImageUrls($samples);

        // Column labels and layout follow the legacy 样品信息追踪表 export.
        $headers = [
            '材料代号', '材料名称', '适用范围', '供应商', '样品图片', '样品数量', '颜色',
            '文档状态', '寄送状态', '寄送日期', '业主审批状态', '业主审批日期', '备注',
        ];
        if ($canViewQuotations) {
            array_splice($headers, 4, 0, ['品牌']);
        }
        $imageColumn = $canViewQuotations ? 5 : 4;

        $rows = [];
        $images = [];
        $totalQuantity = 0;
        $sentQuantity = 0;
        $approvedQuantity = 0;
        // Report layout: title row 1, three metadata lines, blank spacer, header row 6, data from row 7.
        $firstDataRow = 7;
        foreach ($samples as $index => $sample) {
            $rowNumber = $firstDataRow + count($rows);
            $quantity = (int) $sample['sample_quantity'];
            $totalQuantity += $quantity;
            if ($sample['sent_status'] === 'sent') {
                $sentQuantity += $quantity;
            }
            if ($sample['owner_approval_status'] === 'approved') {
                $approvedQuantity += $quantity;
            }
            $row = [
                self::exportText($sample['material_code'] ?? null),
                self::exportText($sample['material_name'] ?? null),
                isset($sample['location_name']) && $sample['location_name'] !== ''
                    ? (string) $sample['location_name']
                    : '未指定',
                self::exportText($sample['supplier_name'] ?? null),
            ];
            if ($canViewQuotations) {
                $row[] = self::exportText($sample['quotation_brand_name'] ?? null);
            }
            $row[] = $this->exportImageCell($sample, $images, $rowNumber, $imageColumn);
            $row[] = (int) $sample['sample_quantity'];
            $row[] = isset($sample['color']) && $sample['color'] !== null && $sample['color'] !== ''
                ? '█ ' . $sample['color']
                : '-';
            $row[] = SampleStatusLabels::document((string) $sample['document_status']);
            $row[] = SampleStatusLabels::sent((string) $sample['sent_status']);
            $row[] = self::exportText($sample['sent_date'] ?? null);
            $row[] = SampleStatusLabels::approval((string) $sample['owner_approval_status']);
            $row[] = self::exportText($sample['owner_approval_date'] ?? null);
            $row[] = self::exportText($sample['remarks'] ?? null);
            $rows[] = $row;
        }

        $exportDay = Support::nowLocal('Ymd');
        $exportSequence = Support::nextDailySequence($this->context->db, 'material.sample.export_sequence', $exportDay);
        $body = XlsxWorkbook::build('样品信息追踪表', $headers, $rows, [
            'title' => '📦 ' . $project['project_name'] . '材料样品信息追踪表',
            'meta' => [
                '导出时间: ' . Support::nowLocal('Y-m-d H:i:s'),
                '记录总数: ' . count($rows),
                '内容统计: 总样品数量 ' . $totalQuantity
                    . '，已送样品数量 ' . $sentQuantity
                    . '，已审批样品数量 ' . $approvedQuantity,
            ],
            'images' => $images,
            'fixedWidths' => [$imageColumn => 15.0],
        ]);
        Support::audit(
            $this->context->db,
            'material.sample.export',
            'Exported ' . count($rows) . ' sample rows for project ' . $projectId . '.'
        );

        return PluginResponse::download(
            '材料样品信息表_' . $exportDay . '_' . $exportSequence . '.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * Excel export of the current project's material catalogue, optionally
     * limited to the category selected in the list filter. File name follows the
     * confirmed pattern 项目名材料_分类名_日期.xlsx (全部 when no category is
     * selected), so no daily sequence is appended.
     */
    private function exportMaterials(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_materials');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $categoryId = $this->optionalCategoryId($input['category_id'] ?? null);
        $category = $categoryId === null ? null : $this->catalog->requireCategory($projectId, $categoryId);
        $materials = $this->catalog->exportRows($projectId, $categoryId);

        $headers = ['序号', '材料代号', '材料名称', '单位', '分类', '规格', '详细说明'];
        $rows = [];
        foreach ($materials as $index => $material) {
            $categoryName = trim((string) ($material['category_name'] ?? ''));
            $rows[] = [
                $index + 1,
                self::exportText($material['material_code'] ?? null),
                (string) $material['material_name'],
                (string) $material['unit'],
                $categoryName === '' ? '未分类' : $categoryName,
                self::exportText($material['specifications'] ?? null),
                self::exportText($material['material_description_detailed'] ?? null),
            ];
        }

        $projectLabel = Support::safeFileSegment((string) $project['project_name']);
        if ($projectLabel === '') {
            $projectLabel = '项目';
        }
        $categoryLabel = $category === null
            ? '全部'
            : (Support::safeFileSegment((string) $category['category_name']) ?: ('分类' . $categoryId));
        $fileName = $projectLabel . '材料_' . $categoryLabel . '_' . Support::nowLocal('Ymd') . '.xlsx';

        $body = XlsxWorkbook::build('材料清单', $headers, $rows, [
            'title' => '📋 ' . $project['project_name'] . '材料清单',
            'meta' => [
                '导出时间: ' . Support::nowLocal('Y-m-d H:i:s'),
                '记录总数: ' . count($rows),
                '导出范围: ' . ($category === null ? '全部材料' : '分类：' . $category['category_name']),
            ],
            // Auto width under-sizes Chinese text; keep the catalogue readable.
            'fixedWidths' => [
                0 => 6.0,
                1 => 16.0,
                2 => 28.0,
                3 => 8.0,
                4 => 14.0,
                5 => 30.0,
                6 => 45.0,
            ],
        ]);
        Support::audit(
            $this->context->db,
            'material.export',
            'Exported ' . count($rows) . ' material rows for project ' . $projectId
                . ($categoryId === null ? ' (all categories).' : ' (category ' . $categoryId . ').')
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * Adds short-lived signed read URLs to the sample images so the list
     * thumbnails and the Excel export can embed them without exposing the
     * private bucket.
     *
     * @param list<array<string, mixed>> $samples
     */
    private function viewSampleImage(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_samples');
        Support::requirePermission($this->context->db, 'view_projects');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $sampleId = $this->requiredId($input, 'sample_id');
        $imageId = $this->requiredId($input, 'image_id');
        if (!$this->imageStorage->isConfigured()) {
            throw new HttpException(
                '尚未配置图片存储：请在文件模块“系统设置”完成设置，或核对部署环境变量与 AWS SDK 安装。',
                503
            );
        }
        $image = $this->projectMaterials->requireImage($projectId, $sampleId, $imageId);
        $contentType = (string) $image['content_type'];
        $extension = ImageUpload::EXTENSIONS[$contentType] ?? 'img';
        // The validator comes from the object key, which embeds 16 random bytes
        // and is never rewritten in place, so it identifies the exact bytes the
        // browser already holds. Checking it here -- before the remote read --
        // means an unchanged image costs one indexed query and no R2 round trip
        // and no payload, instead of a multi-second fetch.
        $etag = '"' . hash('sha256', (string) $image['object_key']) . '"';
        // Everything above is the only part of this route that needs the session.
        // Reading the object can take seconds, and PHP's file session lock
        // serialises every request from the same user, so a samples page with
        // dozens of thumbnails queues navigation behind the last image and the
        // UI appears to freeze. Releasing the lock before the slow remote read
        // lets images load concurrently in the background while page clicks are
        // served immediately. The token is minted first because nothing can be
        // persisted once the session is closed, and the error page rendered on
        // a read failure still offers a logout form.
        Support::csrfToken();
        session_write_close();
        if (self::etagMatches($etag)) {
            return PluginResponse::notModified([
                'ETag' => $etag,
                'Cache-Control' => 'private, max-age=31536000, immutable',
            ]);
        }
        try {
            $body = $this->imageStorage->read((string) $image['object_key']);
        } catch (Throwable $exception) {
            error_log('Unable to read sample image ' . $imageId . ': ' . get_class($exception));
            throw new HttpException('图片读取失败，请稍后重试。', 502);
        }

        return PluginResponse::inline(
            '样品图片-' . $sampleId . '-' . $imageId . '.' . $extension,
            $contentType,
            $body,
            $etag
        );
    }

    /**
     * Whether the browser's conditional request already holds these exact bytes.
     *
     * Handles a comma-separated If-None-Match list and the "*" wildcard, and
     * tolerates the weak-validator prefix some proxies add.
     */
    private static function etagMatches(string $etag): bool
    {
        $header = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        if (!is_string($header) || trim($header) === '') {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * The browser loads images through the application so it never needs
     * direct access to the private object-storage bucket.
     *
     * @param list<array<string, mixed>> $samples
     */
    private function attachImageProxyUrls(array &$samples): void
    {
        if (!$this->imageStorage->isConfigured()) {
            return;
        }
        foreach ($samples as &$sample) {
            foreach ($sample['images'] as &$image) {
                $image['url'] = '?page=sample-image&sample_id=' . (int) $sample['sample_id']
                    . '&image_id=' . (int) $image['image_id'];
            }
            unset($image);
        }
        unset($sample);
    }

    private function imageProxyUrl(int $sampleId, int $imageId): string
    {
        $query = '?page=sample-image&sample_id=' . $sampleId . '&image_id=' . $imageId;
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return $query;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $base = rtrim(str_replace('\\', '/', dirname($script)), '/');

        return $scheme . '://' . $host . $base . '/' . $query;
    }

    private function attachImageUrls(array &$samples): void
    {
        if (!$this->imageStorage->isConfigured()) {
            return;
        }
        foreach ($samples as &$sample) {
            foreach ($sample['images'] as &$image) {
                $image['url'] = $this->imageStorage->signedReadUrl(
                    (string) $image['object_key'],
                    (string) $image['content_type']
                );
            }
            unset($image);
        }
        unset($sample);
    }

    private static function exportText(mixed $value): string
    {
        $text = $value === null ? '' : trim((string) $value);

        return $text === '' ? '-' : $text;
    }

    /**
     * Embeds the first readable sample image into its cell, like the legacy
     * export; the cell stays "-" when storage is unconfigured or an image
     * cannot be fetched.
     *
     * @param array<string, mixed> $sample
     * @param list<array{row: int, column: int, bytes: string, extension: string, hyperlink?: string}> $images
     */
    private function exportImageCell(array $sample, array &$images, int $rowNumber, int $imageColumn): string
    {
        if (!$this->imageStorage->isConfigured()) {
            return '-';
        }
        foreach ($sample['images'] ?? [] as $image) {
            if (!is_array($image) || !isset($image['url']) || !is_string($image['url']) || $image['url'] === '') {
                continue;
            }
            $payload = ExportImage::fetch($image['url'], (string) ($image['content_type'] ?? ''));
            if ($payload === null) {
                continue;
            }
            $images[] = [
                'row' => $rowNumber,
                'column' => $imageColumn,
                'bytes' => $payload['bytes'],
                'extension' => $payload['extension'],
                'hyperlink' => $this->imageProxyUrl((int) $sample['sample_id'], (int) $image['image_id']),
            ];

            return ''; // the drawing overlays the cell
        }

        return '-';
    }

    private function saveEstimate(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_estimates');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'edit_material_estimates');
        $project = $this->context->requireCurrentProject();
        $id = $this->projectMaterials->saveEstimate((int) $project['project_id'], $input);
        // Continuous quick entry posts asynchronously: answer with the saved
        // record so the ledger can refresh in place. The same permissions,
        // project context and audit trail apply as for a normal form post.
        if (($input['async'] ?? '') === '1') {
            Support::audit($this->context->db, 'material.estimate.save', 'Record ' . $id . '.');
            $record = null;
            foreach ($this->projectMaterials->estimateData((int) $project['project_id']) as $row) {
                if ((int) $row['estimate_detail_id'] === $id) {
                    $record = $row;
                    break;
                }
            }
            if ($record === null) {
                throw new HttpException('测算明细已保存，但暂时无法读取记录，请刷新页面。', 500);
            }
            return PluginResponse::raw(
                (string) json_encode(['ok' => true, 'id' => $id, 'estimate' => $record], JSON_UNESCAPED_UNICODE),
                'application/json; charset=utf-8',
                ['Cache-Control' => 'private, no-store']
            );
        }
        return $this->complete('material.estimate.save', '材料测算明细已保存。', $id, '?page=estimates');
    }

    private function deleteEstimate(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_estimates');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'edit_material_estimates');
        $project = $this->context->requireCurrentProject();
        $id = $this->requiredId($input, 'estimate_detail_id');
        $this->projectMaterials->deleteEstimate((int) $project['project_id'], $id);
        return $this->complete('material.estimate.delete', '材料测算明细已删除。', $id, '?page=estimates');
    }

    /**
     * Excel export of the current project's estimate records, narrowed to the
     * page's search box when a keyword is submitted. Columns cover the location
     * space, the material code, specification, the quantity (plus name/unit)
     * and remarks. One summary row per material code follows the detail rows
     * on the same sheet, reusing the same columns with 汇总 in the location
     * column and a light highlight background; its quantity is an Excel SUM
     * formula over that code's detail rows; its remarks follow the same rule
     * as the demand summary (2026-12-23) — 不含损耗 when every BOM edge of that
     * material carries 0 损耗率, 含损耗 x% (or x%–y%) otherwise.
     * File name follows 筛选词_材料测算明细_项目名_日期_当天序号.xlsx; the
     * 筛选词_ prefix is present only when a search keyword is submitted.
     */
    private function exportEstimates(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_estimates');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'view_materials');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $search = $this->estimateSearchKeyword($input['search'] ?? null);
        $records = $this->projectMaterials->estimateData($projectId);
        if ($search !== '') {
            $records = array_values(array_filter(
                $records,
                fn (array $record): bool => str_contains($this->estimateSearchText($record), $search)
            ));
        }

        $headers = ['序号', '位置空间', '材料编号', '材料名称', '规格', '测算数量', '单位', '备注'];
        $rows = [];
        $summaryByCode = [];
        // Title + meta lines + blank row + header row; detail rows start right
        // after, so detail row N sits on sheet row $headerRowNumber + N.
        $headerRowNumber = 6;
        foreach ($records as $index => $record) {
            $rows[] = [
                $index + 1,
                $this->estimateSpaceLabel($record),
                self::exportText($record['material_code'] ?? null),
                (string) $record['material_name'],
                self::exportText($record['specifications'] ?? null),
                (float) $record['estimated_quantity'],
                (string) $record['unit'],
                (string) ($record['remarks'] ?? ''),
            ];
            // One summary row per material code (2026-11-18 requirement): the
            // total quantity is computed by an Excel SUM formula over that
            // code's detail rows. Quantities are stored with 4 decimals, so
            // accumulate scaled integers for the cached value to avoid float
            // drift instead of adding the floats directly.
            $code = self::exportText($record['material_code'] ?? null);
            if (!isset($summaryByCode[$code])) {
                $summaryByCode[$code] = [
                    'name' => (string) $record['material_name'],
                    'spec' => self::exportText($record['specifications'] ?? null),
                    'unit' => (string) $record['unit'],
                    'material_id' => (int) ($record['material_id'] ?? 0),
                    'scaled' => 0,
                    'detailRows' => [],
                ];
            }
            $summaryByCode[$code]['scaled'] += (int) round(((float) $record['estimated_quantity']) * 10000);
            $summaryByCode[$code]['detailRows'][] = $headerRowNumber + $index + 1;
        }
        ksort($summaryByCode, SORT_STRING);

        // 汇总行备注按该材料自身 BOM 组成里维护的损耗率判定（2026-12-23）：
        // 全是 0 → 不含损耗，否则 含损耗 x%（多个值给区间）。与子材料数量汇总同一口径、同一个 lossLabel()。
        $lossRanges = $this->materialDemand->compositionLossRanges(
            array_map(static fn (array $summary): int => (int) $summary['material_id'], $summaryByCode)
        );

        $detailCount = count($rows);
        $summarySheetRows = [];
        if ($rows !== []) {
            // Blank spacer row, then one summary row per code on the same
            // sheet, reusing the detail columns (no extra block title).
            $rows[] = ['', '', '', '', '', '', '', ''];
            $summaryIndex = 0;
            foreach ($summaryByCode as $code => $summary) {
                $summaryIndex++;
                $summarySheetRows[] = $headerRowNumber + count($rows) + 1;
                $ranges = [];
                $start = $summary['detailRows'][0];
                $previous = $start;
                foreach (array_slice($summary['detailRows'], 1) as $detailRow) {
                    if ($detailRow === $previous + 1) {
                        $previous = $detailRow;
                        continue;
                    }
                    $ranges[] = $start === $previous ? 'F' . $start : 'F' . $start . ':F' . $previous;
                    $start = $detailRow;
                    $previous = $detailRow;
                }
                $ranges[] = $start === $previous ? 'F' . $start : 'F' . $start . ':F' . $previous;
                $lossRange = $lossRanges[(int) $summary['material_id']] ?? [];
                $rows[] = [
                    $summaryIndex,
                    '汇总',
                    $code,
                    $summary['name'],
                    $summary['spec'],
                    new XlsxFormula('SUM(' . implode(',', $ranges) . ')', $summary['scaled'] / 10000),
                    $summary['unit'],
                    MaterialDemandService::lossLabel($lossRange),
                ];
            }
        }

        $exportDay = Support::nowLocal('Ymd');
        $exportSequence = Support::nextDailySequence($this->context->db, 'material.estimate.export_sequence', $exportDay);
        $projectLabel = Support::safeFileSegment((string) $project['project_name']) ?: '项目';
        $fileName = '材料测算明细_' . $projectLabel . '_' . $exportDay . '_' . $exportSequence . '.xlsx';
        if ($search !== '') {
            // The page's filter keyword leads the file name (2026-11-18
            // requirement); sanitise it like the project label and skip the
            // prefix when nothing usable survives.
            $searchLabel = Support::safeFileSegment($search);
            if ($searchLabel !== '') {
                $fileName = $searchLabel . '_' . $fileName;
            }
        }

        $body = XlsxWorkbook::build('材料测算明细', $headers, $rows, [
            'title' => '📐 ' . $project['project_name'] . '材料测算明细',
            'meta' => [
                '导出时间: ' . Support::nowLocal('Y-m-d H:i:s'),
                '记录总数: ' . $detailCount . '（汇总行备注随组成里维护的损耗率）',
                '导出范围: ' . ($search === '' ? '全部测算记录（最近 500 条内）' : '搜索「' . $search . '」匹配的测算记录'),
            ],
            'fixedWidths' => [
                0 => 6.0,
                1 => 30.0,
                2 => 16.0,
                3 => 28.0,
                4 => 32.0,
                5 => 12.0,
                6 => 8.0,
                7 => 34.0,
            ],
            'highlightRows' => $summarySheetRows,
        ]);
        Support::audit(
            $this->context->db,
            'material.estimate.export',
            'Exported ' . $detailCount . ' estimate rows for project ' . $projectId
                . ($search === '' ? ' (all records).' : ' (search filter applied).')
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * 子材料数量汇总导出：同一材料编号的明细行连续排列，紧跟一条 SUM 汇总行
     * （#F4F1E8 高亮、备注按组成里维护的损耗率标注是否含损耗），不按材料大类分块。
     */
    private function exportDemands(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_material_estimates');
        Support::requirePermission($this->context->db, 'view_projects');
        Support::requirePermission($this->context->db, 'view_materials');
        $project = $this->context->requireCurrentProject();
        $projectId = (int) $project['project_id'];
        $filters = $this->demandFilters($input);
        $summary = $this->materialDemand->summary($projectId, $filters);

        $headers = ['序号', '材料编号', '材料名称', '规格', '单位', '位置空间', '父材料', '父材料单位', '测算数量', '用量系数', '子材料数量', '备注'];
        $rows = [];
        $summarySheetRows = [];
        // 明细行打 1 级大纲，汇总行留 0 级：Excel 中每种材料形成可折叠分组，
        // 折叠后只剩该编号的汇总行（2026-11-23 需求）。
        $outlineRows = [];
        // 标题 + 3 行元信息 + 空行 + 表头，明细从第 6 行起。
        $headerRowNumber = 6;
        $detailSerial = 0;
        $groupSerial = 0;
        foreach ($summary['groups'] as $group) {
            $firstSheetRow = $headerRowNumber + count($rows) + 1;
            foreach ($group['rows'] as $row) {
                $detailSerial++;
                $rows[] = [
                    $detailSerial,
                    $group['code'],
                    $group['name'],
                    $group['spec'],
                    $group['unit'],
                    $row['space'],
                    $row['parent_code'] !== '' ? $row['parent_code'] . ' · ' . $row['parent_name'] : $row['parent_name'],
                    $row['parent_unit'],
                    (float) $row['quantity'],
                    (float) $row['coefficient'],
                    (float) $row['demand'],
                    $row['remarks'],
                ];
            }
            $lastSheetRow = $headerRowNumber + count($rows);
            if ($lastSheetRow < $firstSheetRow) {
                continue;
            }
            for ($outlineRow = $firstSheetRow; $outlineRow <= $lastSheetRow; $outlineRow++) {
                $outlineRows[$outlineRow] = 1;
            }
            $groupSerial++;
            $summarySheetRows[] = $headerRowNumber + count($rows) + 1;
            $rows[] = [
                $groupSerial,
                $group['code'],
                $group['name'],
                $group['spec'],
                $group['unit'],
                '汇总（' . count($group['rows']) . ' 条明细）',
                '',
                '',
                '',
                '',
                new XlsxFormula(
                    'SUM(K' . $firstSheetRow . ':K' . $lastSheetRow . ')',
                    (float) $group['total']
                ),
                // 备注按该编号的组成系数判定是否含损耗（2026-12-23）。
                $group['loss_label'],
            ];
        }

        $exportDay = Support::nowLocal('Ymd');
        $exportSequence = Support::nextDailySequence($this->context->db, 'material.demand.export_sequence', $exportDay);
        $projectLabel = Support::safeFileSegment((string) $project['project_name']) ?: '项目';
        $fileName = '子材料数量汇总_' . $projectLabel . '_' . $exportDay . '_' . $exportSequence . '.xlsx';
        if ($filters['search'] !== '') {
            $searchLabel = Support::safeFileSegment($filters['search']);
            if ($searchLabel !== '') {
                $fileName = $searchLabel . '_' . $fileName;
            }
        }

        $body = XlsxWorkbook::build('子材料数量汇总', $headers, $rows, [
            'title' => '📦 ' . $project['project_name'] . '子材料数量汇总',
            'meta' => [
                '导出时间: ' . Support::nowLocal('Y-m-d H:i:s'),
                '明细行数: ' . $summary['detail_count'] . '（材料编号 ' . $summary['group_count'] . ' 个）',
                '口径: 测算数量 × BOM 用量系数（仅同单位系数 > 1 才算损耗，跨单位为换算，备注逐编号标注）；未建 BOM 的测算行 ' . $summary['skipped_rows'] . ' 条未计入',
            ],
            'fixedWidths' => [
                0 => 6.0,
                1 => 16.0,
                2 => 26.0,
                3 => 28.0,
                4 => 8.0,
                5 => 30.0,
                6 => 30.0,
                7 => 10.0,
                8 => 12.0,
                9 => 14.0,
                10 => 12.0,
                11 => 34.0,
            ],
            'highlightRows' => $summarySheetRows,
            'outlineLevels' => $outlineRows,
        ]);
        Support::audit(
            $this->context->db,
            'material.demand.export',
            'Exported ' . $summary['detail_count'] . ' demand rows (' . $summary['group_count']
                . ' material codes) for project ' . $projectId
                . ($filters['search'] === '' ? ' (all records).' : ' (search filter applied).')
        );

        return PluginResponse::download(
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $body
        );
    }

    /**
     * 拆解页筛选：分类/楼栋/楼层/房间均可选，空值与非法值分别按“不过滤”和 422 处理。
     *
     * @return array{category_id:?int,building_id:?int,floor_id:?int,room_id:?int,search:string}
     */
    private function demandFilters(array $input): array
    {
        return [
            'category_id' => $this->optionalFilterId($input['category_id'] ?? null, '材料分类'),
            'building_id' => $this->optionalFilterId($input['building_id'] ?? null, '楼栋'),
            'floor_id' => $this->optionalFilterId($input['floor_id'] ?? null, '楼层'),
            'room_id' => $this->optionalFilterId($input['room_id'] ?? null, '房间'),
            'search' => $this->estimateSearchKeyword($input['search'] ?? null),
        ];
    }

    private function optionalFilterId(mixed $value, string $label): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException($label . '筛选无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException($label . '筛选无效。', 422);
        }

        return $id;
    }

    /**
     * Normalises the export keyword exactly like the page search box
     * (app.js: lowercase, collapse whitespace, trim) so both filter the same
     * records. Over-long input is rejected instead of silently truncated.
     */
    private function estimateSearchKeyword(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_string($value)) {
            throw new HttpException('搜索关键词无效。', 422);
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($text, 'UTF-8') > 200) {
            throw new HttpException('搜索关键词不能超过 200 个字符。', 422);
        }
        return mb_strtolower($text, 'UTF-8');
    }

    /**
     * Server-side mirror of the estimates view $searchText closure: the same
     * fields in the same order, lowercased and joined with single spaces.
     *
     * @param array<string, mixed> $record
     */
    private function estimateSearchText(array $record): string
    {
        $parts = [
            (string) ($record['material_code'] ?? ''),
            (string) $record['material_name'],
            (string) ($record['category_name'] ?? ''),
            (string) $record['building_number'],
            (string) $record['building_name'],
            (string) ($record['floor_number'] ?? ''),
            (string) ($record['room_number'] ?? ''),
            (string) ($record['remarks'] ?? ''),
        ];
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
        return mb_strtolower(implode(' ', $parts), 'UTF-8');
    }

    /**
     * Location label matching the page record header: building name (or
     * number) · floor · room, with the same 未指定 fallbacks.
     *
     * @param array<string, mixed> $record
     */
    private function estimateSpaceLabel(array $record): string
    {
        $building = trim((string) ($record['building_name'] ?? '')) !== ''
            ? (string) $record['building_name']
            : (string) $record['building_number'];
        $floor = ($record['floor_number'] ?? '') !== ''
            ? trim($record['floor_number'] . ' · ' . ($record['floor_name'] ?? ''), ' ·')
            : '未指定楼层';
        $room = ($record['room_number'] ?? '') !== '' ? (string) $record['room_number'] : '未指定房间';
        return $building . ' · ' . $floor . ' · ' . $room;
    }

    private function saveTenderItem(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $id = $this->tenderList->save($this->currentProjectId(), $input);
        return $this->complete('material.tender.save', '招标清单项已保存。', $id, '?page=tender-list');
    }

    private function deleteTenderItem(array $input): PluginResponse
    {
        Support::requirePermission($this->context->db, 'view_tenders');
        Support::requirePermission($this->context->db, 'edit_tender_list');
        $id = $this->requiredId($input, 'tender_item_id');
        $this->tenderList->delete($this->currentProjectId(), $id);
        return $this->complete('material.tender.delete', '招标清单项已删除。', $id, '?page=tender-list');
    }

    /**
     * @return array{path: string, name: string}
     */
    private function uploadedFile(array $input): array
    {
        $files = $input['_files'] ?? null;
        $file = is_array($files) ? ($files['image'] ?? null) : null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException('请选择一张有效的图片后重试。', 422);
        }
        $temporaryPath = $file['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
            throw new HttpException('上传文件校验失败。', 422);
        }
        $originalName = $file['name'] ?? '';
        if (!is_string($originalName)) {
            $originalName = '';
        }

        return ['path' => $temporaryPath, 'name' => $originalName];
    }

    private function requireMaterialEdit(): int
    {
        Support::requirePermission($this->context->db, 'view_materials');
        Support::requirePermission($this->context->db, 'edit_materials');
        return $this->currentProjectId();
    }

    private function currentProjectId(): int
    {
        Support::requirePermission($this->context->db, 'view_projects');
        return (int) $this->context->requireCurrentProject()['project_id'];
    }

    private function requireUnifiedAuxiliaryMigration(): void
    {
        $driver = (string) $this->context->db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $tableExists = (int) $this->context->db->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'ProjectO_Migrations'"
            )->fetchColumn() > 0;
        } elseif ($driver === 'sqlite') {
            $tableExists = $this->context->db->query(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ProjectO_Migrations'"
            )->fetchColumn() !== false;
        } else {
            throw new HttpException('当前数据库驱动不支持辅材目录升级状态检查。', 503);
        }

        if (!$tableExists) {
            throw $this->unifiedAuxiliaryMigrationRequired();
        }

        $statement = $this->context->db->prepare(
            'SELECT 1 FROM ProjectO_Migrations WHERE migration = :migration'
        );
        $statement->execute(['migration' => self::UNIFIED_AUXILIARY_MIGRATION]);
        if ($statement->fetchColumn() === false) {
            throw $this->unifiedAuxiliaryMigrationRequired();
        }
    }

    private function unifiedAuxiliaryMigrationRequired(): HttpException
    {
        return new HttpException(
            '共享辅材目录升级尚未应用，相关页面和操作暂不可用。请先在专用测试库验证迁移，再按部署流程应用升级；生产库请勿直接手工执行 SQL。',
            503
        );
    }

    private function requireSampleCreate(): void
    {
        Support::requirePermission($this->context->db, 'add_sample');
    }

    private function requireSampleEdit(): void
    {
        Support::requirePermission($this->context->db, 'edit_sample');
    }

    private function nav(): array
    {
        return [
            'projects' => Support::hasPermission($this->context->db, 'view_projects'),
            'materials' => Support::hasPermission($this->context->db, 'view_materials')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'brands' => Support::hasPermission($this->context->db, 'view_brands'),
            'auxiliaries' => Support::hasPermission($this->context->db, 'view_auxiliary_catalog'),
            'suppliers' => Support::hasPermission($this->context->db, 'view_suppliers'),
            'supplierMaterials' => Support::hasPermission($this->context->db, 'view_supplier_materials'),
            'quotations' => Support::hasPermission($this->context->db, 'view_material_quotations')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'samples' => Support::hasPermission($this->context->db, 'view_material_samples')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'estimates' => Support::hasPermission($this->context->db, 'view_material_estimates')
                && Support::hasPermission($this->context->db, 'view_materials')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'demandSummary' => Support::hasPermission($this->context->db, 'view_material_estimates')
                && Support::hasPermission($this->context->db, 'view_materials')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'tenders' => Support::hasPermission($this->context->db, 'view_tenders')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'costSummary' => Support::hasPermission($this->context->db, 'view_tenders')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'costComparison' => Support::hasPermission($this->context->db, 'view_tenders')
                && Support::hasPermission($this->context->db, 'view_projects'),
            'boqProgress' => Support::hasPermission($this->context->db, 'view_tenders')
                && Support::hasPermission($this->context->db, 'view_projects'),
        ];
    }

    /**
     * V2.1 project sidebar: materials, supply chain, tender list and quantity
     * entries. Reuses the exact permission gates of nav() — shared directories
     * (brands/suppliers/supplier materials) keep their cross-project semantics,
     * project-scoped pages additionally require view_projects. UX only; routes
     * stay guarded.
     */
    public function sidebarItems(): array
    {
        $nav = $this->nav();
        $items = [];
        // Business areas (user directive 2026-11-23): materials & samples stay
        // a project-material area; the supplier directory, brands and quoted
        // prices form the supply-chain area; the tender list is the legal basis
        // of 项目管理; estimates and their rollups have a separate area.
        foreach ([
            ['materials', 'materials', '材料管理', '▤', 'materials', 10],
            ['auxiliaries', 'auxiliary-materials', '辅材目录', '◫', 'materials', 20],
            ['samples', 'samples', '样品跟踪', '◉', 'materials', 30],
            ['suppliers', 'suppliers', '供应商管理', '▧', 'supply', 10],
            ['brands', 'brands', '品牌管理', '◇', 'supply', 20],
            ['supplierMaterials', 'supplier-materials', '供应商材料', '▱', 'supply', 30],
            ['quotations', 'quotations', '供应商报价', '￥', 'supply', 40],
            ['tenders', 'tender-list', '招标清单', '☷', 'projects', 30],
            ['boqProgress', 'boq-progress', '清单进度', '◔', 'projects', 40],
            ['costComparison', 'cost-comparison', '清单成本对比', '◨', 'projects', 45],
            ['demandSummary', 'demand-summary', '子材料数量汇总', '⇲', 'estimates', 20],
            ['costSummary', 'material-cost-summary', '材料成本汇总', '⌗', 'estimates', 25],
            ['estimates', 'estimates', '材料测算', '∑', 'estimates', 30],
        ] as [$key, $page, $label, $icon, $group, $order]) {
            if (!empty($nav[$key])) {
                $items[] = ['group' => $group, 'page' => $page, 'label' => $label, 'icon' => $icon, 'order' => $order];
            }
        }

        return $items;
    }

    private function complete(string $action, string $message, int $id, string $location): PluginResponse
    {
        Support::audit($this->context->db, $action, 'Record ' . $id . '.');
        Support::flash($message);
        return PluginResponse::redirect($location);
    }

    /** Null means "all categories"; anything submitted must be a positive id. */
    private function optionalCategoryId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException('材料分类无效。', 422);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new HttpException('材料分类无效。', 422);
        }

        return $id;
    }

    private function requiredId(array $input, string $key, ?string $fallbackKey = null): int
    {
        $value = $input[$key] ?? ($fallbackKey !== null ? ($input[$fallbackKey] ?? null) : null);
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
