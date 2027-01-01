<?php
declare(strict_types=1);

use ProjectO\HttpException;
use ProjectO\Modules\MaterialManagement\MaterialCatalogService;
use ProjectO\Modules\MaterialManagement\MaterialManagementPlugin;
use ProjectO\Modules\MaterialManagement\ProjectMaterialService;
use ProjectO\Export\XlsxWorkbook;
use ProjectO\Storage\CloudStorageSettings;
use ProjectO\Modules\ProjectFoundation\ProjectSpaceService;
use ProjectO\Plugin\PluginContext;
use ProjectO\Plugin\PluginRegistry;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Storage\ObjectStorageInterface;
use ProjectO\Storage\StorageFactory;
use ProjectO\Support;

require dirname(__DIR__) . '/vendor/autoload.php';

function materialTestCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function materialTestExpectStatus(callable $operation, int $status, string $message): void
{
    try {
        $operation();
        throw new RuntimeException($message);
    } catch (HttpException $exception) {
        if ($exception->statusCode !== $status) {
            throw $exception;
        }
    }
}

function renderMaterialTestView(PluginResponse $response): string
{
    if ($response->type !== 'view' || $response->viewPath === null) {
        throw new RuntimeException('Expected a material-management view response.');
    }

    $escape = [Support::class, 'escape'];
    $csrfToken = 'material-test-token';
    $username = 'admin';
    $canManagePlatform = false;
    $theme = 'light';
    $flash = null;
    $viewData = $response->data;
    extract($viewData, EXTR_SKIP);
    ob_start();
    require $response->viewPath;
    return (string) ob_get_clean();
}

function materialTestXlsxPart(PluginResponse $response, string $part): string
{
    $body = $response->data['body'] ?? null;
    if ($response->type !== 'download' || !is_string($body)) {
        throw new RuntimeException('Expected an xlsx download response.');
    }
    $path = tempnam(sys_get_temp_dir(), 'material-xlsx-');
    if ($path === false) {
        throw new RuntimeException('Unable to create a temporary file for the xlsx export.');
    }
    file_put_contents($path, $body);
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        @unlink($path);
        throw new RuntimeException('Export is not a readable xlsx zip package.');
    }
    $xml = $zip->getFromName($part);
    $zip->close();
    @unlink($path);
    if (!is_string($xml) || $xml === '') {
        throw new RuntimeException('Export is missing its ' . $part . ' part.');
    }

    return $xml;
}

function materialTestXlsxSheet(PluginResponse $response): string
{
    return materialTestXlsxPart($response, 'xl/worksheets/sheet1.xml');
}

final class MaterialTestImageStorage implements ObjectStorageInterface
{
    public static string $fileUrl = '';

    public function __construct(?PDO $db = null)
    {
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function upload(string $objectKey, string $filePath, string $contentType): void
    {
    }

    public function signedReadUrl(string $objectKey, string $contentType): string
    {
        return self::$fileUrl;
    }

    public function read(string $objectKey): string
    {
        $contents = @file_get_contents(self::$fileUrl);

        return is_string($contents) ? $contents : '';
    }

    public function delete(string $objectKey): void
    {
    }
}

$db = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec(
    'CREATE TABLE Projects (
        project_id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_name TEXT NOT NULL,
        start_date TEXT,
        end_date TEXT,
        status TEXT
    )'
);
$db->exec(
    'CREATE TABLE project_foundation_archive_records (
        archive_id INTEGER PRIMARY KEY AUTOINCREMENT,
        entity_type TEXT NOT NULL,
        entity_id INTEGER NOT NULL,
        project_id INTEGER NOT NULL REFERENCES Projects (project_id),
        archived_by INTEGER NOT NULL,
        archived_at TEXT DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (entity_type, entity_id)
    )'
);
$db->exec('CREATE TABLE Users (user_id INTEGER PRIMARY KEY, username TEXT, is_active INTEGER NOT NULL DEFAULT 1, timezone TEXT, theme TEXT)');
$db->exec('CREATE TABLE Roles (role_id INTEGER PRIMARY KEY, role_name TEXT)');
$db->exec('CREATE TABLE User_Roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE Permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, permission_name TEXT UNIQUE, display_name TEXT, description TEXT, module TEXT)');
$db->exec('CREATE TABLE Role_Permissions (role_id INTEGER, permission_id INTEGER)');
$db->exec('CREATE TABLE Plugin_States (plugin_id TEXT PRIMARY KEY, is_enabled INTEGER)');
$db->exec(
    'CREATE TABLE System_Settings (
        setting_key TEXT PRIMARY KEY,
        setting_value TEXT NOT NULL,
        updated_by INTEGER,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);
$db->exec(
    "INSERT INTO System_Settings (setting_key, setting_value) VALUES
        ('theme', 'light'),
        ('language', 'zh-CN'),
        ('default_country_code', 'CN'),
        ('default_currency_code', 'CNY'),
        ('timezone', 'Asia/Shanghai'),
        ('admin_guard', '1')"
);
$db->exec(
    'CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, details TEXT,
        ip_address TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);
$db->exec("INSERT INTO Projects (project_name, status) VALUES ('Project One', 'planning'), ('Project Two', 'planning')");
$db->exec("INSERT INTO Users (user_id, username, is_active) VALUES (1, 'admin', 1)");
$db->exec("INSERT INTO Roles (role_id, role_name) VALUES (1, 'administrator')");
$db->exec('INSERT INTO User_Roles (user_id, role_id) VALUES (1, 1)');

$registry = new PluginRegistry($db, dirname(__DIR__) . '/modules');
$permissionInsert = $db->prepare(
    'INSERT INTO Permissions (permission_name, display_name, description, module)
     VALUES (:name, :display_name, :description, :module)'
);
$rolePermissionInsert = $db->prepare(
    'INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, :permission_id)'
);
foreach ($registry->permissions() as $permission) {
    $permissionInsert->execute([
        'name' => $permission['name'],
        'display_name' => $permission['display_name'],
        'description' => $permission['description'] ?? null,
        'module' => $permission['module'],
    ]);
    $rolePermissionInsert->execute(['permission_id' => (int) $db->lastInsertId()]);
}

$db->exec(
    'CREATE TABLE Material_Categories (
        category_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, category_name TEXT NOT NULL,
        parent_category_id INTEGER, sort_order INTEGER NOT NULL DEFAULT 0
    )'
);
$db->exec(
    'CREATE TABLE Materials (
        material_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER,
        material_code TEXT, material_name TEXT NOT NULL, unit TEXT NOT NULL, specifications TEXT,
        material_description_detailed TEXT, category_id INTEGER, default_quotation_id INTEGER,
        sample_required TEXT NOT NULL DEFAULT "required",
        sample_requirement_explicit INTEGER NOT NULL DEFAULT 0,
        UNIQUE (project_id, material_code)
    )'
);
// Only the columns the BOQ page reads (whether a parent material has a costing yet).
$db->exec(
    'CREATE TABLE bom_costings (
        costing_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        parent_material_id INTEGER NOT NULL, status TEXT NOT NULL DEFAULT "draft",
        calc_status TEXT NOT NULL DEFAULT "incomplete",
        UNIQUE (project_id, parent_material_id)
    )'
);
// Only the columns the material cost summary reads (quantity × unit_price, never the
// pre-computed amount columns, which stay NULL until the rate engine runs).
$db->exec(
    'CREATE TABLE cost_line_results (
        result_id INTEGER PRIMARY KEY AUTOINCREMENT, costing_id INTEGER NOT NULL,
        project_id INTEGER NOT NULL, composition_id INTEGER, resource_line_id INTEGER,
        quantity NUMERIC NOT NULL, unit_price NUMERIC NOT NULL,
        subtotal NUMERIC, comprehensive NUMERIC
    )'
);
// Actual cost: only the columns the summary reads (net amount per material).
$db->exec(
    'CREATE TABLE actual_cost_records (
        record_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        material_id INTEGER, aux_id INTEGER, catalog_id INTEGER,
        cost_category TEXT NOT NULL DEFAULT "material",
        amount NUMERIC NOT NULL, record_type TEXT NOT NULL DEFAULT "normal"
    )'
);
// SQLite mirror of 202611180001_material_compositions.sql (same columns,
// composite project-scoped uniqueness; single-level rules live in the service).
$db->exec(
    'CREATE TABLE Material_Compositions (
        composition_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        parent_material_id INTEGER NOT NULL, child_material_id INTEGER NOT NULL,
        quantity NUMERIC NOT NULL DEFAULT 1.00,
        loss_rate NUMERIC NOT NULL DEFAULT 0,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (project_id, parent_material_id, child_material_id),
        CHECK (parent_material_id <> child_material_id),
        CHECK (quantity > 0),
        CHECK (loss_rate >= 0)
    )'
);
$db->exec('CREATE TABLE Brands (brand_id INTEGER PRIMARY KEY AUTOINCREMENT, brand_name TEXT UNIQUE, external_link TEXT)');
$db->exec(
    'CREATE TABLE Suppliers (
        supplier_id INTEGER PRIMARY KEY AUTOINCREMENT, supplier_name TEXT NOT NULL,
        main_business TEXT,
        contact_person TEXT, phone_number TEXT, address TEXT, country_code TEXT, website_url TEXT
    )'
);
$db->exec(
    'CREATE TABLE Supplier_Materials (
        supplier_material_id INTEGER PRIMARY KEY AUTOINCREMENT, supplier_id INTEGER NOT NULL,
        brand_id INTEGER, supplier_material_code TEXT NOT NULL, supplier_material_name TEXT NOT NULL,
        lead_time_days INTEGER, material_details TEXT, specification TEXT,
        coverage_quantity NUMERIC, coverage_unit TEXT, price_total NUMERIC, currency_code TEXT,
        UNIQUE (supplier_id, supplier_material_code)
    )'
);
$db->exec(
    'CREATE TABLE Material_Quotations (
        quotation_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, supplier_material_id INTEGER NOT NULL,
        material_id INTEGER NOT NULL, purchase_unit_price NUMERIC NOT NULL,
        quotation_date TEXT NOT NULL,
        currency_code TEXT NOT NULL, min_order_quantity NUMERIC, confirmed_tax_rate NUMERIC NOT NULL DEFAULT 0,
        version INTEGER NOT NULL DEFAULT 1
    )'
);
$db->exec(
    'CREATE TABLE Material_Mappings (
        mapping_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, material_id INTEGER NOT NULL,
        quotation_id INTEGER NOT NULL UNIQUE, supplier_material_id INTEGER NOT NULL
    )'
);
$db->exec(
    'CREATE TABLE Tender_List (
        tender_item_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        material_id INTEGER NOT NULL, tender_quantity NUMERIC NOT NULL,
        tender_unit_price NUMERIC NOT NULL, currency_code TEXT NOT NULL DEFAULT "CNY",
        status TEXT NOT NULL DEFAULT "pending", updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);
$db->exec(
    'CREATE TABLE Disciplines (
        discipline_code TEXT PRIMARY KEY, discipline_name TEXT NOT NULL,
        display_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1
    )'
);
foreach ([
    ['decor', '装饰', 1], ['archi', '建筑', 2], ['struc', '结构', 3], ['elec', '电气', 4],
    ['elv', '弱电', 5], ['hvac', '暖通', 6], ['plumb', '给排水', 7],
] as [$code, $name, $order]) {
    $db->prepare('INSERT INTO Disciplines (discipline_code, discipline_name, display_order) VALUES (?, ?, ?)')
        ->execute([$code, $name, $order]);
}
$db->exec(
    'CREATE TABLE Tender_Boq_Items (
        boq_item_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        discipline_code TEXT NOT NULL, group_path TEXT, seq_no INTEGER NOT NULL,
        item_code TEXT NOT NULL, code_norm TEXT NOT NULL, item_name TEXT NOT NULL,
        work_desc TEXT, unit TEXT NOT NULL, quantity NUMERIC NOT NULL, unit_price NUMERIC NOT NULL,
        remark TEXT, source_row INTEGER, import_batch TEXT,
        material_id INTEGER, building_id INTEGER, floor_id INTEGER, room_id INTEGER,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (project_id, item_code)
    )'
);
$db->exec(
    'CREATE TABLE Auxiliary_Materials (
        aux_id INTEGER PRIMARY KEY AUTOINCREMENT,
        aux_name TEXT NOT NULL, unit TEXT NOT NULL, description TEXT,
        created_by INTEGER, updated_by INTEGER, UNIQUE (aux_name)
    )'
);
$db->exec(
    'CREATE TABLE Buildings (
        building_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        building_number TEXT NOT NULL, building_name TEXT NOT NULL,
        UNIQUE (project_id, building_number)
    )'
);
$db->exec(
    'CREATE TABLE Building_Floors (
        floor_id INTEGER PRIMARY KEY AUTOINCREMENT, building_id INTEGER NOT NULL,
        floor_number TEXT NOT NULL, floor_name TEXT, usage_type TEXT,
        UNIQUE (floor_id, building_id)
    )'
);
$db->exec(
    'CREATE TABLE Construction_Areas (
        area_id INTEGER PRIMARY KEY AUTOINCREMENT, building_id INTEGER NOT NULL,
        area_name TEXT NOT NULL, description TEXT
    )'
);
$db->exec(
    'CREATE TABLE Rooms (
        room_id INTEGER PRIMARY KEY AUTOINCREMENT, building_id INTEGER NOT NULL, floor_id INTEGER NOT NULL,
        room_number TEXT NOT NULL, room_type TEXT, room_area NUMERIC, room_height NUMERIC,
        room_status TEXT DEFAULT "空闲", UNIQUE (room_id, building_id, floor_id)
    )'
);
$db->exec(
    'CREATE TABLE Construction_Area_Rooms (
        area_room_id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INTEGER NOT NULL, area_id INTEGER NOT NULL,
        floor_id INTEGER NOT NULL, building_id INTEGER NOT NULL, room_number TEXT NOT NULL, remarks TEXT
    )'
);
$db->exec(
    'CREATE TABLE Initial_Cost_Estimate_Detail (
        estimate_detail_id INTEGER PRIMARY KEY AUTOINCREMENT, building_id INTEGER NOT NULL,
        floor_id INTEGER, room_id INTEGER, material_id INTEGER NOT NULL,
        estimated_quantity NUMERIC NOT NULL DEFAULT 0, remarks TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);
$db->exec(
    'CREATE TABLE Material_Samples (
        sample_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
        material_id INTEGER NOT NULL, supplier_id INTEGER NOT NULL, quotation_id INTEGER,
        sample_quantity INTEGER NOT NULL DEFAULT 0, color TEXT, document_status TEXT NOT NULL,
        sent_status TEXT NOT NULL, sent_date TEXT, owner_approval_status TEXT NOT NULL,
        owner_approval_date TEXT, remarks TEXT, created_by INTEGER NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
        archived_at TEXT, archived_by INTEGER
    )'
);
$db->exec(
    'CREATE TABLE Sample_Location_Map (
        sample_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, location_type TEXT NOT NULL,
        location_id INTEGER NOT NULL, remarks TEXT
    )'
);
$db->exec(
    'CREATE TABLE Material_Sample_Images (
        image_id INTEGER PRIMARY KEY AUTOINCREMENT, sample_id INTEGER NOT NULL, project_id INTEGER NOT NULL,
        object_key TEXT NOT NULL, original_name TEXT NOT NULL, content_type TEXT NOT NULL,
        file_size INTEGER NOT NULL, uploaded_by INTEGER NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);

$catalog = new MaterialCatalogService($db);
$rootCategoryId = $catalog->saveCategory(1, ['category_name' => '装修材料', 'sort_order' => '10']);
$childCategoryId = $catalog->saveCategory(1, [
    'category_name' => '地面材料',
    'parent_category_id' => (string) $rootCategoryId,
]);
$materialId = $catalog->saveMaterial(1, [
    'material_code' => 'FL-001',
    'material_name' => '地砖',
    'unit' => 'm2',
    'category_id' => (string) $childCategoryId,
    'specifications' => '600×600',
]);
$brandId = $catalog->saveBrand(['brand_name' => '示例品牌', 'external_link' => 'https://example.test/brand']);
$supplierId = $catalog->saveSupplier([
    'supplier_name' => '供应商甲',
    'main_business' => '石材 · 人造石',
    'country_code' => 'cn',
    'website_url' => 'https://example.test',
]);
$supplierRow = null;
foreach ($catalog->supplierData()['suppliers'] as $row) {
    if ((int) $row['supplier_id'] === (int) $supplierId) {
        $supplierRow = $row;
    }
}
materialTestCheck(
    $supplierRow !== null && $supplierRow['main_business'] === '石材 · 人造石',
    'Supplier main business must round-trip through save and the directory query.'
);
$supplierMaterialId = $catalog->saveSupplierMaterial([
    'supplier_id' => (string) $supplierId,
    'brand_id' => (string) $brandId,
    'supplier_material_code' => 'A-001',
    'supplier_material_name' => '600 方砖',
    'lead_time_days' => '12',
    'currency_code' => 'cny',
]);
materialTestExpectStatus(
    static fn () => $catalog->saveSupplierMaterial([
        'supplier_id' => (string) $supplierId,
        'supplier_material_code' => 'A-INVALID',
        'supplier_material_name' => '无效币种材料',
        'currency_code' => 'ZZZ',
    ]),
    422,
    'Shared supplier material prices must use a code from the ISO 4217 catalog.'
);
$quoteId = $catalog->saveQuotation(1, [
    'material_id' => (string) $materialId,
    'supplier_material_id' => (string) $supplierMaterialId,
    'purchase_unit_price' => '123.4500',
    'quotation_date' => '2026-03-01',
    'currency_code' => 'cny',
    'min_order_quantity' => '10.0000',
    'confirmed_tax_rate' => '13.00',
]);
materialTestCheck((int) $db->query('SELECT version FROM Material_Quotations')->fetchColumn() === 1, 'New quotations must start at version 1.');
materialTestCheck((string) $db->query('SELECT confirmed_tax_rate FROM Material_Quotations')->fetchColumn() === '0.13', 'Tax percentage must be stored as its confirmed decimal snapshot.');
materialTestCheck(abs((float) $db->query('SELECT purchase_unit_price FROM Material_Quotations')->fetchColumn() - 123.45) < 0.00005, 'The typed unit price is always an ex-tax price and must be stored as typed.');
materialTestCheck((int) $db->query('SELECT COUNT(*) FROM Material_Mappings')->fetchColumn() === 1, 'Saving a quotation must maintain the material mapping.');
materialTestExpectStatus(
    static fn () => $catalog->saveQuotation(1, [
        'material_id' => (string) $materialId,
        'supplier_material_id' => (string) $supplierMaterialId,
        'purchase_unit_price' => '10',
        'quotation_date' => '2026-03-01',
        'currency_code' => 'ZZZ',
    ]),
    422,
    'Project quotations must use a code from the ISO 4217 catalog.'
);
$catalog->setDefaultQuotation(1, $materialId, $quoteId);
materialTestCheck((int) $db->query('SELECT default_quotation_id FROM Materials')->fetchColumn() === $quoteId, 'Default quotation selection must persist explicitly.');

$catalog->saveQuotation(1, [
    'quotation_id' => (string) $quoteId,
    'version' => '1',
    'material_id' => (string) $materialId,
    'supplier_material_id' => (string) $supplierMaterialId,
    'purchase_unit_price' => '124.0000',
    'quotation_date' => '2026-03-02',
    'currency_code' => 'CNY',
    'min_order_quantity' => '10',
    'confirmed_tax_rate' => '13',
]);
materialTestCheck((int) $db->query('SELECT version FROM Material_Quotations')->fetchColumn() === 2, 'Quotation edits must increment the version.');
materialTestCheck(abs((float) $db->query('SELECT purchase_unit_price FROM Material_Quotations')->fetchColumn() - 124.0) < 0.00005, 'Editing a tax-rated quote must keep the ex-tax price as typed (no tax math on save).');
$catalog->saveQuotation(1, [
    'quotation_id' => (string) $quoteId,
    'version' => '2',
    'material_id' => (string) $materialId,
    'supplier_material_id' => (string) $supplierMaterialId,
    'purchase_unit_price' => '200.0000',
    'quotation_date' => '2026-03-02',
    'currency_code' => 'CNY',
]);
materialTestCheck(abs((float) $db->query('SELECT purchase_unit_price FROM Material_Quotations')->fetchColumn() - 200.0) < 0.00005, 'A quote without a tax rate must be taken as an ex-tax price as typed.');
materialTestCheck((string) $db->query('SELECT confirmed_tax_rate FROM Material_Quotations')->fetchColumn() === '0', 'Clearing the tax rate must reset the stored rate to zero.');
materialTestExpectStatus(
    static fn () => $catalog->saveQuotation(1, [
        'quotation_id' => (string) $quoteId,
        'version' => '3',
        'material_id' => (string) $materialId,
        'supplier_material_id' => (string) $supplierMaterialId,
        'purchase_unit_price' => '200',
        'confirmed_tax_rate' => '120',
        'quotation_date' => '2026-03-03',
        'currency_code' => 'CNY',
    ]),
    422,
    'Tax rates above 100 percent must be rejected.'
);
materialTestExpectStatus(
    static fn () => $catalog->saveQuotation(1, [
        'quotation_id' => (string) $quoteId,
        'version' => '1',
        'material_id' => (string) $materialId,
        'supplier_material_id' => (string) $supplierMaterialId,
        'purchase_unit_price' => '125',
        'quotation_date' => '2026-03-03',
        'currency_code' => 'CNY',
    ]),
    409,
    'Stale quotation versions must be rejected.'
);
materialTestExpectStatus(
    static fn () => $catalog->saveCategory(1, [
        'category_id' => (string) $rootCategoryId,
        'category_name' => '装修材料',
        'parent_category_id' => (string) $childCategoryId,
    ]),
    422,
    'Category cycles must be rejected.'
);
materialTestExpectStatus(
    static fn () => $catalog->deleteCategory(1, $childCategoryId),
    409,
    'Categories used by materials must not be deleted.'
);
materialTestExpectStatus(
    static fn () => $catalog->deleteBrand($brandId),
    409,
    'Brands used by supplier materials must not be deleted.'
);
materialTestExpectStatus(
    static fn () => $catalog->deleteSupplierMaterial($supplierMaterialId),
    409,
    'Supplier materials used by quotations must not be deleted.'
);
materialTestExpectStatus(
    static fn () => $catalog->saveBrand(['brand_name' => '错误链接', 'external_link' => 'javascript:alert(1)']),
    422,
    'Non-HTTP external links must be rejected.'
);
$auxId = $catalog->saveAuxiliary(['aux_name' => '填缝剂', 'unit' => 'kg'], 1);
materialTestCheck((int) $db->query('SELECT COUNT(*) FROM Auxiliary_Materials WHERE aux_id = ' . $auxId)->fetchColumn() === 1, 'Auxiliary materials must be manageable.');
materialTestExpectStatus(
    static fn () => $catalog->saveAuxiliary(['aux_name' => '填缝剂', 'unit' => 'kg'], 2),
    409,
    'Duplicate auxiliary names must reuse the global catalog entry.'
);
materialTestCheck(count($catalog->auxiliaryData()) === 1, 'A global auxiliary must have one catalog identity.');

$otherProjectCategoryId = $catalog->saveCategory(2, ['category_name' => '装修材料']);
$otherProjectMaterialId = $catalog->saveMaterial(2, [
    'material_code' => 'FL-001',
    'material_name' => '项目二地砖',
    'unit' => 'm2',
    'category_id' => (string) $otherProjectCategoryId,
]);
materialTestCheck(
    count($catalog->materialData(1)['materials']) === 1
        && count($catalog->materialData(2)['materials']) === 1
        && $catalog->materialData(1)['materials'][0]['material_name'] === '地砖'
        && $catalog->materialData(2)['materials'][0]['material_name'] === '项目二地砖',
    'Material catalogs and duplicate material codes must remain independent by project.'
);
materialTestExpectStatus(
    static fn () => $catalog->saveMaterial(1, [
        'material_name' => '跨项目分类材料',
        'unit' => 'm2',
        'category_id' => (string) $otherProjectCategoryId,
    ]),
    404,
    'Materials must not reference another project’s category.'
);
materialTestExpectStatus(
    static fn () => $catalog->saveMaterial(1, [
        'material_id' => (string) $otherProjectMaterialId,
        'material_name' => '越权编辑',
        'unit' => 'm2',
    ]),
    404,
    'Material updates must reject IDs from another project.'
);
// Duplicate material codes inside one project must fail with a clear business
// error (409), not an unhandled database exception; other projects stay free
// to reuse the same code (covered above).
materialTestExpectStatus(
    static fn () => $catalog->saveMaterial(1, [
        'material_code' => 'FL-001',
        'material_name' => '重复编码新材料',
        'unit' => 'm2',
    ]),
    409,
    'Creating a material with a code already used in the same project must return 409.'
);
$secondMaterialId = $catalog->saveMaterial(1, [
    'material_code' => 'FL-002',
    'material_name' => '墙砖',
    'unit' => 'm2',
]);
materialTestExpectStatus(
    static fn () => $catalog->saveMaterial(1, [
        'material_id' => (string) $secondMaterialId,
        'material_code' => 'FL-001',
        'material_name' => '墙砖',
        'unit' => 'm2',
    ]),
    409,
    'Renaming a material code onto another material in the same project must return 409.'
);
materialTestCheck(
    $catalog->saveMaterial(1, [
        'material_id' => (string) $materialId,
        'material_code' => 'FL-001',
        'material_name' => '地砖',
        'unit' => 'm2',
        'specifications' => '600×600',
    ]) === $materialId,
    'Updating a material while keeping its own code must still succeed.'
);

// Extra project-one categories and materials so the Excel export can be filtered.
$lightingCategoryId = $catalog->saveCategory(1, ['category_name' => '灯具', 'sort_order' => '20']);
$plumbingCategoryId = $catalog->saveCategory(1, ['category_name' => '水电', 'sort_order' => '30']);
$lightingMaterialId = $catalog->saveMaterial(1, [
    'material_code' => 'DG-001', 'material_name' => '筒灯', 'unit' => '个',
    'category_id' => (string) $lightingCategoryId, 'specifications' => '9W 暖光',
]);
$catalog->saveMaterial(1, [
    'material_code' => 'DG-002', 'material_name' => '射灯', 'unit' => '个',
    'category_id' => (string) $lightingCategoryId,
]);
$catalog->saveMaterial(1, [
    'material_code' => 'SD-001', 'material_name' => 'PVC 线管', 'unit' => 'm',
    'category_id' => (string) $plumbingCategoryId,
]);

$tenderService = new \ProjectO\Modules\MaterialManagement\TenderListService($db);
$tenderId = $tenderService->save(1, [
    'project_id' => '2',
    'material_id' => (string) $materialId,
    'tender_quantity' => '12.50',
    'tender_unit_price' => '25.75',
    'currency_code' => 'etb',
]);
materialTestCheck(
    count($tenderService->items(1)) === 1
        && $tenderService->items(1)[0]['project_id'] === 1
        && $tenderService->items(1)[0]['currency_code'] === 'ETB'
        && $tenderService->items(2) === [],
    'Tender records must use server project context, preserve currency and remain isolated.'
);
$otherTenderId = $tenderService->save(2, [
    'material_id' => (string) $otherProjectMaterialId,
    'tender_quantity' => '3',
    'tender_unit_price' => '8.25',
]);
materialTestCheck(
    count($tenderService->items(2)) === 1
        && $tenderService->items(2)[0]['tender_item_id'] === $otherTenderId
        && $tenderService->items(2)[0]['currency_code'] === 'CNY',
    'Project two should only see its own tender items.'
);
materialTestExpectStatus(
    static fn () => $tenderService->save(1, [
        'material_id' => (string) $materialId,
        'tender_quantity' => '1',
        'tender_unit_price' => '1',
        'currency_code' => 'ZZZ',
    ]),
    422,
    'Tender items must reject currency codes outside the ISO 4217 catalog.'
);
materialTestExpectStatus(
    static fn () => $tenderService->save(1, [
        'material_id' => (string) $otherProjectMaterialId,
        'tender_quantity' => '1',
        'tender_unit_price' => '1',
    ]),
    404,
    'Tender items must reject materials owned by another project.'
);
materialTestExpectStatus(
    static fn () => $tenderService->save(2, [
        'tender_item_id' => (string) $tenderId,
        'material_id' => (string) $otherProjectMaterialId,
        'tender_quantity' => '1',
        'tender_unit_price' => '1',
    ]),
    404,
    'Tender item updates must reject item IDs owned by another project.'
);
materialTestExpectStatus(
    static fn () => $tenderService->save(1, [
        'material_id' => (string) $materialId,
        'tender_quantity' => '1.234',
        'tender_unit_price' => '1',
    ]),
    422,
    'Tender quantities must enforce the legacy two-decimal precision.'
);

$spaceService = new ProjectSpaceService($db);
$buildingId = $spaceService->save(1, [
    'type' => 'building',
    'number' => 'A',
    'name' => 'A 栋',
]);
$floorId = $spaceService->save(1, [
    'type' => 'floor',
    'building_id' => (string) $buildingId,
    'number' => '1F',
    'name' => '首层',
]);
$areaId = $spaceService->save(1, [
    'type' => 'area',
    'building_id' => (string) $buildingId,
    'name' => '公共走廊',
]);
$roomId = $spaceService->save(1, [
    'type' => 'room',
    'building_id' => (string) $buildingId,
    'floor_id' => (string) $floorId,
    'number' => '101',
]);
$spaceService->mapRoom(1, [
    'area_id' => (string) $areaId,
    'floor_id' => (string) $floorId,
    'room_id' => (string) $roomId,
    'remarks' => '北侧',
]);
materialTestCheck(count($spaceService->list(1)[0]['area_rooms']) === 1, 'Project-space area/room mappings must be listed.');
materialTestExpectStatus(
    static fn () => $spaceService->save(2, [
        'type' => 'room',
        'building_id' => (string) $buildingId,
        'floor_id' => (string) $floorId,
        'number' => 'cross-project',
    ]),
    404,
    'Space records must not be created under another project.'
);
materialTestExpectStatus(
    static fn () => $spaceService->save(1, [
        'type' => 'building',
        'number' => 'A',
        'name' => '重复编号楼栋',
    ]),
    422,
    'Duplicate building numbers in a project must produce a validation error.'
);
$spaceService->save(1, [
    'type' => 'building',
    'id' => (string) $buildingId,
    'number' => 'A',
    'name' => 'A栋已更新',
]);
materialTestCheck(
    (string) $db->query('SELECT building_name FROM Buildings WHERE building_id = ' . $buildingId)->fetchColumn() === 'A栋已更新',
    'A building must be allowed to retain its own number when updated.'
);

$projectMaterials = new ProjectMaterialService($db);
materialTestExpectStatus(
    static fn () => $tenderService->delete(2, $tenderId),
    404,
    'Tender item deletion must be scoped to its owning project.'
);
$tenderService->delete(1, $tenderId);
$tenderService->delete(2, $otherTenderId);
// 测算口径 D2-A（2026-11-23）：只有建立了 BOM 组成的父材料才能录入测算。
// 测试用直接写组成的方式造父项，避开 saveComposition 的「首次组成翻转送样要求」，
// 否则地砖/筒灯的 sample_required 会变成 exempt，破坏后面的样品断言。
$seedComposition = static function (int $parentId, int $childId, string $quantity): void {
    global $db;
    $db->prepare(
        'INSERT INTO Material_Compositions (project_id, parent_material_id, child_material_id, quantity)
         VALUES (1, ?, ?, ?)'
    )->execute([$parentId, $childId, $quantity]);
};
$seedComposition($materialId, $secondMaterialId, '2.5000');
$estimateId = $projectMaterials->saveEstimate(1, [
    'building_id' => (string) $buildingId,
    'floor_id' => (string) $floorId,
    'room_id' => (string) $roomId,
    'material_id' => (string) $materialId,
    'estimated_quantity' => '12.3456',
    'remarks' => '首层试算',
]);
materialTestCheck((string) $projectMaterials->estimateData(1)[0]['estimated_quantity'] === '12.3456', 'Estimate quantities must preserve decimal precision without cost calculations.');
$estimateRows = $projectMaterials->estimateData(1);
materialTestCheck(
    (string) $estimateRows[0]['floor_name'] === '首层'
        && array_key_exists('category_name', $estimateRows[0])
        && array_key_exists('category_id', $estimateRows[0]),
    'Estimate rows must expose floor names and material category fields for record grouping and labels.'
);
$secondBuildingId = $spaceService->save(2, ['type' => 'building', 'number' => 'B', 'name' => 'B 栋']);
materialTestExpectStatus(
    static fn () => $projectMaterials->saveEstimate(1, [
        'building_id' => (string) $secondBuildingId,
        'material_id' => (string) $materialId,
        'estimated_quantity' => '1',
    ]),
    404,
    'Estimates must reject a building owned by another project.'
);
materialTestExpectStatus(
    static fn () => $projectMaterials->deleteEstimate(2, $estimateId),
    404,
    'Estimate deletion must be scoped to its owning project.'
);

$sampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $materialId,
    'supplier_id' => (string) $supplierId,
    'quotation_id' => (string) $quoteId,
    'sample_quantity' => '2',
    'color' => '暖灰',
    'document_status' => 'submitted',
    'sent_status' => 'partially_sent',
    'sent_date' => '2026-03-03',
    'owner_approval_status' => 'approved',
    'owner_approval_date' => '2026-03-04',
    'location_type' => 'floor',
    'location_id' => (string) $floorId,
    'remarks' => '一层样板',
]);
$projectMaterials->saveSample(1, 1, [
    'sample_id' => (string) $sampleId,
    'material_id' => (string) $materialId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '2',
    'color' => '暖灰',
    'document_status' => 'submitted',
    'sent_status' => 'partially_sent',
    'sent_date' => '2026-03-03',
    'owner_approval_status' => 'approved',
    'owner_approval_date' => '2026-03-04',
    'location_type' => 'floor',
    'location_id' => (string) $floorId,
    'remarks' => '技术更新不应清除商业关联',
]);
materialTestCheck(
    (int) $db->query("SELECT quotation_id FROM Material_Samples WHERE sample_id = {$sampleId}")->fetchColumn() === $quoteId,
    'Technical sample updates without quotation fields must preserve existing commercial associations.'
);
materialTestExpectStatus(
    static fn () => $projectMaterials->saveSample(2, 1, [
        'material_id' => (string) $materialId,
        'supplier_id' => (string) $supplierId,
        'quotation_id' => (string) $quoteId,
        'location_type' => 'floor',
        'location_id' => (string) $floorId,
    ]),
    404,
    'Sample locations must not cross project boundaries.'
);
$db->exec("UPDATE Material_Samples SET owner_approval_status = '已审批通过' WHERE sample_id = {$sampleId}");
$samples = $projectMaterials->listSamples(1);
materialTestCheck($samples[0]['location_name'] === 'A栋已更新 首层', 'Samples must show the selected project floor by name.');
materialTestCheck($samples[0]['owner_approval_status'] === 'approved', 'The legacy approved label must be normalized for display.');
$spaceArchiveResult = $spaceService->deleteOrArchive(1, 'floor', $floorId, 1);
materialTestCheck($spaceArchiveResult === 'archived', 'A floor used by a sample should be archived.');
materialTestCheck(
    $projectMaterials->locations(1)['floors'] === []
        && $projectMaterials->estimateChoices(1)['floors'] === [],
    'Archived floors must no longer be selectable for new sample or estimate records.'
);
materialTestExpectStatus(
    static fn () => $projectMaterials->saveSample(1, 1, [
        'material_id' => (string) $materialId,
        'supplier_id' => (string) $supplierId,
        'quotation_id' => (string) $quoteId,
        'location_type' => 'floor',
        'location_id' => (string) $floorId,
    ]),
    404,
    'Sample writes must reject archived locations.'
);
materialTestCheck(
    $projectMaterials->listSamples(1)[0]['location_name'] === 'A栋已更新 首层',
    'Archiving a referenced space must retain sample history and its recorded location.'
);
$projectMaterials->addImage(1, $sampleId, 1, 'samples/1/' . $sampleId . '/test.png', 'test.png', 'image/png', 123);
materialTestExpectStatus(
    static fn () => $catalog->deleteQuotation(1, $quoteId),
    409,
    'Quotations referenced by samples must not be deleted.'
);
$projectMaterials->archiveSample(1, $sampleId, 1);
materialTestCheck($projectMaterials->listSamples(1) === [], 'Archived samples must be excluded from active tracking.');
materialTestCheck((int) $db->query('SELECT COUNT(*) FROM Material_Sample_Images')->fetchColumn() === 1, 'Archiving a sample must retain its images.');
$unquotedSampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $materialId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
]);
$unquotedSamples = $projectMaterials->listSamples(1);
materialTestCheck(
    count($unquotedSamples) === 1
        && (int) $unquotedSamples[0]['sample_id'] === $unquotedSampleId
        && $unquotedSamples[0]['quotation_id'] === null
        && $unquotedSamples[0]['material_name'] === '地砖'
        && $unquotedSamples[0]['supplier_name'] === '供应商甲',
    'A sample should be trackable by material and supplier before a quotation exists.'
);
$otherMaterialId = $catalog->saveMaterial(1, [
    'material_name' => '墙砖',
    'unit' => 'm2',
]);
materialTestExpectStatus(
    static fn () => $projectMaterials->saveSample(1, 1, [
        'material_id' => (string) $otherMaterialId,
        'supplier_id' => (string) $supplierId,
        'quotation_id' => (string) $quoteId,
        'location_type' => 'building',
        'location_id' => (string) $buildingId,
    ]),
    422,
    'A quotation must match the sample material.'
);
$linkedSampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $materialId,
    'supplier_id' => (string) $supplierId,
    'quotation_id' => (string) $quoteId,
    'color' => '暖灰',
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
]);
$db->exec("UPDATE Material_Samples SET sent_status = 'sent', owner_approval_status = 'approved' WHERE sample_id = {$linkedSampleId}");

$_SESSION = ['user_id' => 1, 'username' => 'admin', 'active_project_id' => 1];
$_SERVER = [];
$plugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management')
);
$materialPage = $plugin->dispatch('materials', []);
materialTestCheck($materialPage->type === 'view' && is_file((string) $materialPage->viewPath), 'Global material catalog should not require an active project.');
$samplePage = $plugin->dispatch('samples', []);
$sampleTestHtml = renderMaterialTestView($samplePage);
materialTestCheck(
    substr_count($sampleTestHtml, '<!doctype html>') === 1
        && substr_count($sampleTestHtml, '<main class="container">') === 1
        && substr_count($sampleTestHtml, '<nav class="module-nav"') === 0,
    'Sample tracking view must render its page shell exactly once and leave the top-bar navigation to the shell.'
);

materialTestCheck(
    str_contains($sampleTestHtml, 'id="samples-table"')
        && str_contains($sampleTestHtml, 'value="material.sample.export"')
        && str_contains($sampleTestHtml, 'data-dialog-open="sample-create"')
        && str_contains($sampleTestHtml, 'data-dialog-open="sample-edit-' . $linkedSampleId . '"'),
    'Sample tracking should render its table, Excel export, and create/edit dialogs.'
);

preg_match_all('/\sid="([^"]+)"/', $sampleTestHtml, $sampleIdMatches);
materialTestCheck(
    count($sampleIdMatches[1]) === count(array_unique($sampleIdMatches[1])),
    'Sample tracking page markup must not repeat element IDs.'
);
materialTestCheck(
    str_contains($sampleTestHtml, 'status-badge is-green')
        && str_contains($sampleTestHtml, 'status-badge is-purple')
        && str_contains($sampleTestHtml, 'status-badge is-blue')
        && str_contains($sampleTestHtml, 'status-badge is-orange')
        && str_contains($sampleTestHtml, 'status-badge is-amber'),
    'Sample tracking should render status columns as colored badges.'
);
materialTestCheck(
    substr_count($sampleTestHtml, '<dialog class="edit-dialog') === count($samplePage->data['samples']) * 2 + 1,
    'Sample tracking should render create, edit and delete dialogs for each sample.'
);
materialTestCheck(
    str_contains($sampleTestHtml, '<th scope="col">使用位置</th>')
        && str_contains($sampleTestHtml, 'data-dialog-open="sample-delete-' . $linkedSampleId . '"')
        && substr_count($sampleTestHtml, '确认删除') === count($samplePage->data['samples'])
        && !str_contains($sampleTestHtml, '>归档</button>'),
    'Samples must use the 使用位置 column and a 删除 action with a confirmation dialog.'
);
materialTestCheck(
    str_contains($sampleTestHtml, 'A栋已更新')
        && !str_contains($sampleTestHtml, 'A 1F'),
    'Sample locations must show building and floor names instead of their numbers.'
);

// Sample coverage aggregate: catalogue materials vs active samples, ordered by
// urgency (no record, registered but unsent, sent), ignoring archived samples.
$coverageOnlyMaterialId = $catalog->saveMaterial(1, [
    'material_name' => '覆盖统计专用板',
    'unit' => '张',
]);
$coverage = $projectMaterials->sampleCoverage(1);
$coverageByMaterial = [];
$coverageTierLastIndex = ['none' => -1, 'registered' => -1, 'sent' => -1];
$coverageTierFirstIndex = ['none' => PHP_INT_MAX, 'registered' => PHP_INT_MAX, 'sent' => PHP_INT_MAX];
$coverageOrdered = true;
foreach ($coverage as $coverageIndex => $coverageRow) {
    $coverageByMaterial[(int) $coverageRow['material_id']] = $coverageRow;
    $coverageTier = $coverageRow['coverage_status'];
    $coverageTierFirstIndex[$coverageTier] = min($coverageTierFirstIndex[$coverageTier], $coverageIndex);
    $coverageTierLastIndex[$coverageTier] = $coverageIndex;
}
$coverageOrdered = $coverageTierLastIndex['none'] < $coverageTierFirstIndex['registered']
    && $coverageTierLastIndex['registered'] < $coverageTierFirstIndex['sent'];
materialTestCheck(
    isset($coverageByMaterial[$coverageOnlyMaterialId], $coverageByMaterial[$otherMaterialId], $coverageByMaterial[$materialId])
        && $coverageByMaterial[$coverageOnlyMaterialId]['coverage_status'] === 'none'
        && $coverageByMaterial[$coverageOnlyMaterialId]['sample_count'] === 0
        && $coverageByMaterial[$otherMaterialId]['coverage_status'] === 'none'
        && $coverageByMaterial[$materialId]['coverage_status'] === 'sent'
        && $coverageOrdered,
    'Sample coverage must list every catalogue material and order gaps before sent materials.'
);
materialTestCheck(
    $coverageByMaterial[$materialId]['sample_count'] === 2
        && $coverageByMaterial[$materialId]['sent_count'] === 1
        && $coverageByMaterial[$materialId]['unsent_count'] === 1
        && $coverageByMaterial[$materialId]['last_sent_date'] === null,
    'Sample coverage must count active samples only, split sent/unsent, and ignore sent rows without a date.'
);
$pendingCoverageSampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $otherMaterialId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
]);
$registeredCoverage = [];
$registeredNoneLast = -1;
$registeredFirst = PHP_INT_MAX;
foreach ($projectMaterials->sampleCoverage(1) as $coverageIndex => $coverageRow) {
    $registeredCoverage[(int) $coverageRow['material_id']] = $coverageRow;
    if ($coverageRow['coverage_status'] === 'none') {
        $registeredNoneLast = $coverageIndex;
    }
    if ($coverageRow['coverage_status'] === 'registered') {
        $registeredFirst = min($registeredFirst, $coverageIndex);
    }
}
materialTestCheck(
    $registeredCoverage[$otherMaterialId]['coverage_status'] === 'registered'
        && $registeredCoverage[$otherMaterialId]['unsent_count'] === 1
        && $registeredCoverage[$otherMaterialId]['sent_count'] === 0
        && $registeredCoverage[$coverageOnlyMaterialId]['coverage_status'] === 'none'
        && $registeredNoneLast < $registeredFirst,
    'A material with only unsent samples must rank as registered-but-unsent, after materials with no record.'
);
$registeredCoverageHtml = renderMaterialTestView($plugin->dispatch('samples', []));
materialTestCheck(
    str_contains($registeredCoverageHtml, '已登记未送样')
        && str_contains($registeredCoverageHtml, '已登记 1 条，未送样'),
    'The coverage overview and create dialog must flag registered-but-unsent materials.'
);
$projectMaterials->archiveSample(1, $pendingCoverageSampleId, 1);
$archivedCoverage = [];
foreach ($projectMaterials->sampleCoverage(1) as $coverageRow) {
    $archivedCoverage[(int) $coverageRow['material_id']] = $coverageRow;
}
materialTestCheck(
    $archivedCoverage[$otherMaterialId]['coverage_status'] === 'none'
        && $archivedCoverage[$otherMaterialId]['sample_count'] === 0,
    'Archived samples must not count towards material coverage.'
);
$db->exec("UPDATE Material_Samples SET owner_approval_status = 'rejected' WHERE sample_id = {$linkedSampleId}");
$rejectedCoverage = [];
foreach ($projectMaterials->sampleCoverage(1) as $coverageRow) {
    $rejectedCoverage[(int) $coverageRow['material_id']] = $coverageRow;
}
materialTestCheck(
    $rejectedCoverage[$materialId]['rejected_count'] === 1,
    'Sample coverage must surface rejected samples so re-submissions can be prioritised.'
);
$db->exec("UPDATE Material_Samples SET owner_approval_status = 'approved' WHERE sample_id = {$linkedSampleId}");
materialTestCheck(
    str_contains($sampleTestHtml, 'id="sample-coverage-table"')
        && str_contains($sampleTestHtml, '样品覆盖一览')
        && str_contains($sampleTestHtml, '无样品记录')
        && str_contains($sampleTestHtml, '已送样')
        && str_contains($sampleTestHtml, 'data-sample-material="' . $otherMaterialId . '"')
        && str_contains($sampleTestHtml, '登记样品')
        && str_contains($sampleTestHtml, '再登记一版'),
    'Sample tracking should render the coverage overview with per-material create shortcuts.'
);
materialTestCheck(
    str_contains($sampleTestHtml, '（无样品记录）')
        && str_contains($sampleTestHtml, 'data-sample-material-hint'),
    'The create dialog must annotate materials with their coverage and expose a hint element.'
);
// Searchable pickers: create + edit dialogs each carry material/supplier/
// quotation/location combos; the native selects remain the submitted values.
materialTestCheck(
    substr_count($sampleTestHtml, '<div class="combo" data-combo') === (count($samplePage->data['samples']) + 1) * 4
        && str_contains($sampleTestHtml, 'name="material_id" data-combo-select required aria-label="材料" data-sample-material-select')
        && str_contains($sampleTestHtml, 'name="supplier_id" data-combo-select required')
        && str_contains($sampleTestHtml, 'name="location" data-combo-select required')
        && str_contains($sampleTestHtml, 'name="quotation_id" data-combo-select aria-label="关联报价"')
        && substr_count($sampleTestHtml, 'class="combo-input" data-combo-input') === (count($samplePage->data['samples']) + 1) * 4
        && str_contains($sampleTestHtml, 'page=module-asset&amp;module=material.management&amp;file=sample-coverage.js'),
    'Sample dialogs must render searchable combos for material, supplier, quotation and location, wired to the shared initializer.'
);
materialTestCheck(
    str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.js'), 'window.projectOInitCombos = initCombos')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.js'), 'combo.dataset.comboNoun'),
    'The shared bundle must expose the combo initializer and per-field validation nouns.'
);
materialTestCheck(
    str_contains($sampleTestHtml, 'name="sent_date" value="' . Support::nowLocal('Y-m-d') . '"'),
    'The create dialog must prefill the sent date with today.'
);
$samplePageScript = (string) file_get_contents(dirname(__DIR__) . '/modules/material-management/public/sample-coverage.js');
materialTestCheck(
    str_contains($sampleTestHtml, 'id="sample-coverage-config"')
        && str_contains($samplePageScript, 'window.projectOInitCombos')
        && str_contains($samplePageScript, 'form.reset()')
        && str_contains($samplePageScript, 'trigger.dataset.sampleMaterial')
        && str_contains($samplePageScript, 'setComboValue(select, trigger.dataset.sampleMaterial)'),
    'The deferred page script must initialize combos, reset stale fields and prefill the coverage material directly.'
);
materialTestCheck(
    str_contains($sampleTestHtml, 'sample-coverage.js')
        && strpos($sampleTestHtml, 'assets/app.js') < strpos($sampleTestHtml, 'sample-coverage.js'),
    'The layout must load app.js before the sample page script so the initializer exists.'
);
$coverageProjectTwoMaterialId = $catalog->saveMaterial(2, [
    'material_name' => '项目二覆盖材料',
    'unit' => '件',
]);
$projectTwoCoverage = [];
foreach ($projectMaterials->sampleCoverage(2) as $coverageRow) {
    $projectTwoCoverage[(int) $coverageRow['material_id']] = $coverageRow;
}
materialTestCheck(
    count($projectTwoCoverage) === 2
        && isset($projectTwoCoverage[$coverageProjectTwoMaterialId], $projectTwoCoverage[$otherProjectMaterialId])
        && $projectTwoCoverage[$coverageProjectTwoMaterialId]['coverage_status'] === 'none'
        && $projectTwoCoverage[$coverageProjectTwoMaterialId]['sample_count'] === 0
        && $projectTwoCoverage[$otherProjectMaterialId]['sample_count'] === 0
        && !isset($projectTwoCoverage[$materialId]),
    'Sample coverage must only include the current project catalogue and never leak other projects samples.'
);
// The coverage-only test materials carry no samples or estimates; remove them
// so the catalogue export assertions below keep their expected row counts.
$catalog->deleteMaterial(1, $coverageOnlyMaterialId);
$catalog->deleteMaterial(2, $coverageProjectTwoMaterialId);
// ---------------------------------------------------------------------------
// 材料组成（BOM 式父—子单层）与送样要求（2026-11-18 业务确认）。
// 组成与送样是两套数据：组成边不派生送样义务；首条组成把父项默认翻转为
// 无需送样（可人工改回）；覆盖一览隐藏无需送样材料，另设只读齐套汇总。
// ---------------------------------------------------------------------------
$compDoorId = $catalog->saveMaterial(1, ['material_name' => '定制玻璃门', 'unit' => '樘']);
$compGlassId = $catalog->saveMaterial(1, ['material_name' => '门用玻璃', 'unit' => 'm2']);
$compSteelId = $catalog->saveMaterial(1, ['material_name' => '门用不锈钢', 'unit' => 'kg']);
$compHandleId = $catalog->saveMaterial(1, ['material_name' => '门用拉手', 'unit' => '套']);
$compNestedParentId = $catalog->saveMaterial(1, ['material_name' => '嵌套测试框', 'unit' => '樘']);
$compProjectTwoChildId = $catalog->saveMaterial(2, ['material_name' => '项目二子件', 'unit' => '件']);

$compGlassEdgeId = $catalog->saveComposition(1, [
    'parent_material_id' => (string) $compDoorId,
    'child_material_id' => (string) $compGlassId,
    'quantity' => '1.50',
]);
materialTestCheck($compGlassEdgeId > 0, 'Composition edge must be created.');
$compDoorRow = null;
foreach ($catalog->materialData(1)['materials'] as $compCatalogRow) {
    if ((int) $compCatalogRow['material_id'] === $compDoorId) {
        $compDoorRow = $compCatalogRow;
    }
}
materialTestCheck(
    $compDoorRow !== null
        && $compDoorRow['sample_required'] === 'exempt'
        && (int) $compDoorRow['child_count'] === 1,
    'The first composition edge must default the parent to exempt and expose child_count.'
);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compGlassId}")->fetchColumn() === 'required',
    'Composition edges must never change the child sample requirement.'
);
$compEdgeRows = $catalog->compositionsForParent(1, $compDoorId);
materialTestCheck(
    count($compEdgeRows) === 1
        && (int) $compEdgeRows[0]['child_material_id'] === $compGlassId
        && (float) $compEdgeRows[0]['quantity'] === 1.5,
    'Composition rows must expose the child material and its quantity coefficient.'
);
// 显式覆盖默认：父项可以人工改回需送样；再加组成不重复翻转。
$catalog->saveMaterial(1, ['material_id' => (string) $compDoorId, 'material_name' => '定制玻璃门', 'unit' => '樘', 'sample_required' => 'required']);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compDoorId}")->fetchColumn() === 'required',
    'An explicit sample requirement must override the composition default.'
);
$compSteelEdgeId = $catalog->saveComposition(1, [
    'parent_material_id' => (string) $compDoorId,
    'child_material_id' => (string) $compSteelId,
    'quantity' => '2.00',
]);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compDoorId}")->fetchColumn() === 'required',
    'Later composition edges must not re-flip an explicitly set sample requirement.'
);
// 编辑未传送样要求时保留原值。
$catalog->saveMaterial(1, ['material_id' => (string) $compDoorId, 'material_name' => '定制玻璃门', 'unit' => '樘']);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compDoorId}")->fetchColumn() === 'required',
    'Editing a material without the sample field must keep its current requirement.'
);
// 人工设置持久性（验收场景 1）：显式标记落库；删除全部组成后重新添加，
// 不得再次覆盖人工设置——判定依据是持久化标记，而非当前是否存在组成。
materialTestCheck(
    (int) $db->query("SELECT sample_requirement_explicit FROM Materials WHERE material_id = {$compDoorId}")->fetchColumn() === 1,
    'An explicit sample requirement must persist the explicit flag.'
);
$catalog->deleteComposition(1, $compGlassEdgeId);
$catalog->deleteComposition(1, $compSteelEdgeId);
materialTestCheck(
    (int) $db->query("SELECT COUNT(*) FROM Material_Compositions WHERE parent_material_id = {$compDoorId}")->fetchColumn() === 0,
    'All composition edges must be removable for the persistence scenario.'
);
$compGlassEdgeId = $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compGlassId, 'quantity' => '1.50']);
$compSteelEdgeId = $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compSteelId, 'quantity' => '2.00']);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compDoorId}")->fetchColumn() === 'required',
    'Re-adding compositions after deleting them all must never override the manual sample requirement.'
);
// 新建时显式选择送样要求同样视为人工决定。
$compExplicitNewId = $catalog->saveMaterial(1, ['material_name' => '显式新建定制项', 'unit' => '樘', 'sample_required' => 'required']);
$catalog->saveComposition(1, ['parent_material_id' => (string) $compExplicitNewId, 'child_material_id' => (string) $compHandleId, 'quantity' => '1']);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compExplicitNewId}")->fetchColumn() === 'required'
        && (int) $db->query("SELECT sample_requirement_explicit FROM Materials WHERE material_id = {$compExplicitNewId}")->fetchColumn() === 1,
    'Creating a material with an explicit requirement must keep it when compositions are added.'
);
// 系数修改与重复/单层/自引用/跨项目校验。
$catalog->saveComposition(1, ['composition_id' => (string) $compGlassEdgeId, 'parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compGlassId, 'quantity' => '1.75']);
materialTestCheck(
    (float) $db->query("SELECT quantity FROM Material_Compositions WHERE composition_id = {$compGlassEdgeId}")->fetchColumn() === 1.75,
    'Updating a composition edge must persist the new quantity coefficient.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compGlassId, 'quantity' => '1']),
    409,
    'Duplicate composition edges must be rejected with 409.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compDoorId, 'quantity' => '1']),
    422,
    'Self-referencing composition must be rejected.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compGlassId, 'quantity' => '0']),
    422,
    'Zero quantity coefficients must be rejected.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compGlassId, 'quantity' => '-1']),
    422,
    'Negative quantity coefficients must be rejected.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compGlassId, 'quantity' => '1.234']),
    422,
    'Quantity coefficients beyond two decimals must be rejected.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compProjectTwoChildId, 'quantity' => '1']),
    404,
    'Cross-project composition children must be rejected.'
);
$catalog->saveComposition(1, ['parent_material_id' => (string) $compNestedParentId, 'child_material_id' => (string) $compHandleId, 'quantity' => '1']);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compNestedParentId, 'quantity' => '1']),
    422,
    'A material that already has children cannot become a child (single level).'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compGlassId, 'child_material_id' => (string) $compHandleId, 'quantity' => '1']),
    422,
    'A material already used as a child cannot gain children (single level).'
);
// 删除保护：作为父或子被组成引用的材料拒绝硬删除。
materialTestExpectStatus(
    fn () => $catalog->deleteMaterial(1, $compDoorId),
    409,
    'Materials referenced as a composition parent must not be hard-deleted.'
);
materialTestExpectStatus(
    fn () => $catalog->deleteMaterial(1, $compGlassId),
    409,
    'Materials referenced as a composition child must not be hard-deleted.'
);
// 测算口径：只按 BOM 顶层项（父项或独立材料）测算，子材料不进候选、不能新建或改绑。
$estimateScopeChoices = $projectMaterials->estimateChoices(1);
$estimateScopeIds = array_map(
    static fn (array $choice): int => (int) $choice['material_id'],
    $estimateScopeChoices['materials']
);
materialTestCheck(
    in_array($compDoorId, $estimateScopeIds, true)
        && in_array($compNestedParentId, $estimateScopeIds, true)
        && !in_array($compGlassId, $estimateScopeIds, true)
        && !in_array($compSteelId, $estimateScopeIds, true)
        && !in_array($compHandleId, $estimateScopeIds, true),
    'Estimate choices must stay on BOM top-level items: parents and standalone materials in, composition children out.'
);
materialTestCheck(
    in_array($compGlassId, $estimateScopeChoices['child_material_ids'], true)
        && in_array($compHandleId, $estimateScopeChoices['child_material_ids'], true),
    'Estimate choices must report composition children so the page can flag legacy rows.'
);
materialTestExpectStatus(
    fn () => $projectMaterials->saveEstimate(1, [
        'building_id' => (string) $buildingId,
        'material_id' => (string) $compGlassId,
        'estimated_quantity' => '1',
    ]),
    422,
    'Creating an estimate line for a composition child must be rejected with 422.'
);
materialTestExpectStatus(
    fn () => $projectMaterials->saveEstimate(1, [
        'estimate_detail_id' => (string) $estimateId,
        'building_id' => (string) $buildingId,
        'material_id' => (string) $compGlassId,
        'estimated_quantity' => '1',
    ]),
    422,
    'Rebinding an existing estimate line to a composition child must be rejected with 422.'
);
// D2-A（2026-11-23）：没有 BOM 组成的材料不能作为测算对象，必须先建组成。
$noBomMaterialId = $catalog->saveMaterial(1, [
    'material_code' => 'NOBOM-01', 'material_name' => '无组成测试件', 'unit' => '件',
]);
materialTestExpectStatus(
    fn () => $projectMaterials->saveEstimate(1, [
        'building_id' => (string) $buildingId,
        'material_id' => (string) $noBomMaterialId,
        'estimated_quantity' => '1',
    ]),
    422,
    'A material without any BOM composition must be rejected as an estimate target with 422.'
);
materialTestCheck(
    !in_array($noBomMaterialId, array_map(
        static fn (array $choice): int => (int) $choice['material_id'],
        $projectMaterials->estimateChoices(1)['materials']
    ), true)
        && $projectMaterials->estimateChoices(1)['uncomposed_material_count'] >= 1,
    'Estimate choices must exclude materials without composition and report how many lack BOM.'
);
// 存量行（组成关系后建/口径收紧前录入）材料不变时仍可改数量，不能变成死记录。
$db->prepare('INSERT INTO Initial_Cost_Estimate_Detail (building_id, material_id, estimated_quantity) VALUES (?, ?, ?)')
    ->execute([$buildingId, $noBomMaterialId, '1']);
$legacyNoBomEstimateId = (int) $db->lastInsertId();
$projectMaterials->saveEstimate(1, [
    'estimate_detail_id' => (string) $legacyNoBomEstimateId,
    'building_id' => (string) $buildingId,
    'material_id' => (string) $noBomMaterialId,
    'estimated_quantity' => '4',
    'remarks' => '历史无组成行',
]);
materialTestCheck(
    (string) $projectMaterials->estimateData(1)[0]['estimated_quantity'] === '4',
    'A legacy estimate row whose material has no composition must stay editable when the material is unchanged.'
);
$projectMaterials->deleteEstimate(1, $legacyNoBomEstimateId);
// 清理这个一次性材料，避免影响后面的材料清单导出行数断言。
$catalog->deleteMaterial(1, $noBomMaterialId);
// 组成关系后建的存量行：材料不变时仍可改数量，历史记录不能变成死行。
$db->prepare('INSERT INTO Initial_Cost_Estimate_Detail (building_id, material_id, estimated_quantity) VALUES (?, ?, ?)')
    ->execute([$buildingId, $compGlassId, '2']);
$legacyChildEstimateId = (int) $db->lastInsertId();
$projectMaterials->saveEstimate(1, [
    'estimate_detail_id' => (string) $legacyChildEstimateId,
    'building_id' => (string) $buildingId,
    'material_id' => (string) $compGlassId,
    'estimated_quantity' => '5',
    'remarks' => '历史子材料行',
]);
materialTestCheck(
    (string) $projectMaterials->estimateData(1)[0]['estimated_quantity'] === '5',
    'A legacy estimate row that now points at a composition child must stay editable when the material is unchanged.'
);
$projectMaterials->deleteEstimate(1, $legacyChildEstimateId);
// 样品口径：无需送样材料拒绝新建/改绑；材料不变的存量编辑放行。
$compExemptId = $catalog->saveMaterial(1, ['material_name' => '免送样测试件', 'unit' => '件', 'sample_required' => 'exempt']);
materialTestExpectStatus(
    fn () => $projectMaterials->saveSample(1, 1, [
        'material_id' => (string) $compExemptId,
        'supplier_id' => (string) $supplierId,
        'sample_quantity' => '1',
        'location_type' => 'building',
        'location_id' => (string) $buildingId,
    ]),
    422,
    'Creating a sample for an exempt material must be rejected.'
);
$compLegacySampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $compHandleId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
]);
$db->exec("UPDATE Materials SET sample_required = 'exempt' WHERE material_id = {$compHandleId}");
$projectMaterials->saveSample(1, 1, [
    'sample_id' => (string) $compLegacySampleId,
    'material_id' => (string) $compHandleId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '2',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'quotation_id' => '',
]);
materialTestCheck(
    (int) $db->query("SELECT sample_quantity FROM Material_Samples WHERE sample_id = {$compLegacySampleId}")->fetchColumn() === 2,
    'Editing a legacy sample whose material became exempt must stay possible when the material is unchanged.'
);
materialTestExpectStatus(
    fn () => $projectMaterials->saveSample(1, 1, [
        'sample_id' => (string) $compLegacySampleId,
        'material_id' => (string) $compExemptId,
        'supplier_id' => (string) $supplierId,
        'sample_quantity' => '1',
        'location_type' => 'building',
        'location_id' => (string) $buildingId,
        'quotation_id' => '',
    ]),
    422,
    'Rebinding a sample to an exempt material must be rejected.'
);
$compChoiceIds = array_map(
    static fn (array $choice): int => (int) $choice['material_id'],
    $projectMaterials->sampleChoices(1, true)['materials']
);
materialTestCheck(
    !in_array($compExemptId, $compChoiceIds, true) && !in_array($compHandleId, $compChoiceIds, true),
    'Sample choices must exclude exempt materials.'
);
// 覆盖一览隐藏无需送样材料；齐套汇总只读派生。
$compCoverageIds = array_map(
    static fn (array $row): int => (int) $row['material_id'],
    $projectMaterials->sampleCoverage(1)
);
materialTestCheck(
    !in_array($compExemptId, $compCoverageIds, true)
        && !in_array($compHandleId, $compCoverageIds, true)
        && in_array($compDoorId, $compCoverageIds, true)
        && in_array($compGlassId, $compCoverageIds, true),
    'Coverage must hide exempt materials but keep required ones, including parents explicitly set back to required.'
);
$compReadinessNone = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessNone[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    isset($compReadinessNone[$compDoorId])
        && $compReadinessNone[$compDoorId]['readiness_status'] === 'none'
        && $compReadinessNone[$compDoorId]['child_count'] === 2
        && $compReadinessNone[$compDoorId]['covered_count'] === 0,
    'A parent whose children have no sent samples must read as not ready.'
);
$compGlassSampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $compGlassId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-18',
]);
$compReadinessPartial = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessPartial[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    $compReadinessPartial[$compDoorId]['readiness_status'] === 'partial'
        && $compReadinessPartial[$compDoorId]['covered_count'] === 1,
    'One covered child out of two must read as partially ready (sent-but-pending counts as covered).'
);
$projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $compSteelId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-18',
    'owner_approval_status' => 'rejected',
]);
$compReadinessRejected = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessRejected[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    $compReadinessRejected[$compDoorId]['readiness_status'] === 'partial'
        && $compReadinessRejected[$compDoorId]['rejected_child_count'] === 1,
    'A rejected child sample must not count as covered and must be surfaced separately.'
);
$db->exec("UPDATE Material_Samples SET owner_approval_status = 'approved' WHERE material_id = {$compSteelId} AND project_id = 1");
$compReadinessComplete = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessComplete[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    $compReadinessComplete[$compDoorId]['readiness_status'] === 'complete'
        && $compReadinessComplete[$compDoorId]['covered_count'] === 2,
    'All children covered must read as fully ready.'
);
// 多条样品记录按最新有效送样判定（验收场景 3）。
// 给玻璃追加一条更新的被拒送样（created_at 显式更晚）：历史已通过不能掩盖最新被拒。
// 显式固定两条记录的新旧顺序（created_at 为秒级，避免同秒歧义）。
$db->exec("UPDATE Material_Samples SET created_at = '2026-11-18 08:00:00' WHERE sample_id = {$compGlassSampleId}");
$compGlassRejectedNewId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $compGlassId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-18',
    'owner_approval_status' => 'rejected',
]);
$db->exec("UPDATE Material_Samples SET created_at = '2026-11-18 12:00:00' WHERE sample_id = {$compGlassRejectedNewId}");
$compReadinessLatestRejected = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessLatestRejected[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    $compReadinessLatestRejected[$compDoorId]['readiness_status'] === 'partial'
        && $compReadinessLatestRejected[$compDoorId]['covered_count'] === 1
        && $compReadinessLatestRejected[$compDoorId]['rejected_child_count'] >= 1,
    'A newer rejected sent sample must block coverage even when an older version was approved.'
);
$compGlassChildren = $projectMaterials->compositionChildren(1, $compDoorId);
$compGlassChildCovered = null;
foreach ($compGlassChildren as $compChildRow) {
    if ((int) $compChildRow['child_material_id'] === $compGlassId) {
        $compGlassChildCovered = $compChildRow['covered'];
    }
}
materialTestCheck($compGlassChildCovered === false, 'The readiness detail must mark the child with a rejected latest sample as uncovered.');
// 再登记一版更新的待审批送样：最新有效记录非被拒即恢复覆盖。
$compGlassPendingNewId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $compGlassId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-18',
]);
$db->exec("UPDATE Material_Samples SET created_at = '2026-11-18 13:00:00' WHERE sample_id = {$compGlassPendingNewId}");
$compReadinessLatestPending = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessLatestPending[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    $compReadinessLatestPending[$compDoorId]['readiness_status'] === 'complete'
        && $compReadinessLatestPending[$compDoorId]['covered_count'] === 2
        && $compReadinessLatestPending[$compDoorId]['rejected_child_count'] === 0,
    'A newer sent-but-pending sample must restore coverage after an older rejection.'
);
// 最新送样改为已通过：同样计入覆盖。
$projectMaterials->saveSample(1, 1, [
    'sample_id' => (string) $compGlassPendingNewId,
    'material_id' => (string) $compGlassId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-18',
    'owner_approval_status' => 'approved',
    'quotation_id' => '',
]);
$compReadinessLatestApproved = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessLatestApproved[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    $compReadinessLatestApproved[$compDoorId]['readiness_status'] === 'complete'
        && $compReadinessLatestApproved[$compDoorId]['covered_count'] === 2,
    'A newer approved sent sample must count as covered.'
);
// 仅有未送样登记（无有效送样记录）的子件不计入覆盖：拉手此时只有 not_sent 样品。
$compReadinessUnsent = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compReadinessUnsent[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    isset($compReadinessUnsent[$compNestedParentId])
        && $compReadinessUnsent[$compNestedParentId]['readiness_status'] === 'none'
        && $compReadinessUnsent[$compNestedParentId]['covered_count'] === 0,
    'A child with only unsent registrations must not count as covered.'
);
// 路由与权限：组成编辑复用 edit_materials。
$compRouteResponse = $registry->dispatch('POST', 'material.composition.save', [
    'parent_material_id' => (string) $compDoorId,
    'child_material_id' => (string) $compHandleId,
    'quantity' => '4',
]);
materialTestCheck($compRouteResponse instanceof PluginResponse, 'Composition save must be registered as a plugin route.');
$compHandleEdgeId = (int) $db->query("SELECT composition_id FROM Material_Compositions WHERE parent_material_id = {$compDoorId} AND child_material_id = {$compHandleId}")->fetchColumn();
materialTestCheck($compHandleEdgeId > 0, 'Composition route must persist the edge.');
$compPermissionRow = $db->query("SELECT permission_id FROM Permissions WHERE permission_name = 'edit_materials'")->fetch();
materialTestCheck(is_array($compPermissionRow), 'The material edit permission must exist for the composition denial test.');
$db->exec('DELETE FROM Role_Permissions WHERE role_id = 1 AND permission_id = ' . (int) $compPermissionRow['permission_id']);
materialTestExpectStatus(
    fn () => $plugin->dispatch('material.composition.save', ['parent_material_id' => (string) $compDoorId, 'child_material_id' => (string) $compHandleId, 'quantity' => '1']),
    403,
    'Composition save must enforce the material edit permission.'
);
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, ' . (int) $compPermissionRow['permission_id'] . ')');
// 对话框内连续添加（2026-11-25）：组成保存/删除支持异步 JSON，弹窗不关闭、
// 不跳回列表页；非异步提交仍保持整页跳转兜底。
$compAsyncParentId = $catalog->saveMaterial(1, ['material_name' => '异步连续添加定制项', 'unit' => '樘']);
$compAsyncChildAId = $catalog->saveMaterial(1, ['material_name' => '异步子材料甲', 'unit' => 'm2']);
$compAsyncChildBId = $catalog->saveMaterial(1, ['material_name' => '异步子材料乙', 'unit' => '个']);
$compAsyncChildCId = $catalog->saveMaterial(1, ['material_name' => '异步子材料丙', 'unit' => '套']);
$compAsyncFirstResponse = $plugin->dispatch('material.composition.save', [
    'async' => '1',
    'parent_material_id' => (string) $compAsyncParentId,
    'child_material_id' => (string) $compAsyncChildAId,
    'quantity' => '2.50',
]);
$compAsyncFirstJson = json_decode((string) ($compAsyncFirstResponse->data['body'] ?? ''), true);
materialTestCheck(
    $compAsyncFirstResponse->type === 'raw'
        && str_contains((string) ($compAsyncFirstResponse->data['content_type'] ?? ''), 'application/json')
        && is_array($compAsyncFirstJson)
        && ($compAsyncFirstJson['ok'] ?? false) === true
        && (int) ($compAsyncFirstJson['composition']['child_material_id'] ?? 0) === $compAsyncChildAId
        && (string) ($compAsyncFirstJson['composition']['material_name'] ?? '') === '异步子材料甲'
        && abs((float) ($compAsyncFirstJson['composition']['quantity'] ?? 0) - 2.5) < 0.0001
        && (int) ($compAsyncFirstJson['parent']['child_count'] ?? 0) === 1
        && (string) ($compAsyncFirstJson['parent']['sample_required'] ?? '') === 'exempt',
    'Async composition save must return the new child and parent state as JSON so the dialog can add another without reloading.'
);
$compAsyncSecondResponse = $plugin->dispatch('material.composition.save', [
    'async' => '1',
    'parent_material_id' => (string) $compAsyncParentId,
    'child_material_id' => (string) $compAsyncChildBId,
    'quantity' => '1',
]);
$compAsyncSecondJson = json_decode((string) ($compAsyncSecondResponse->data['body'] ?? ''), true);
materialTestCheck(
    (int) ($compAsyncSecondJson['parent']['child_count'] ?? 0) === 2
        && (int) ($compAsyncSecondJson['composition']['child_material_id'] ?? 0) === $compAsyncChildBId,
    'A second async composition save must keep the dialog flow and report the updated child count.'
);
$compAsyncDeleteResponse = $plugin->dispatch('material.composition.delete', [
    'async' => '1',
    'composition_id' => (string) (int) ($compAsyncFirstJson['id'] ?? 0),
]);
$compAsyncDeleteJson = json_decode((string) ($compAsyncDeleteResponse->data['body'] ?? ''), true);
materialTestCheck(
    $compAsyncDeleteResponse->type === 'raw'
        && ($compAsyncDeleteJson['ok'] ?? false) === true
        && (int) ($compAsyncDeleteJson['removed']['child_material_id'] ?? 0) === $compAsyncChildAId
        && (int) ($compAsyncDeleteJson['parent']['child_count'] ?? 0) === 1,
    'Async composition delete must report the removed child and the remaining count without a page reload.'
);
$compSyncResponse = $plugin->dispatch('material.composition.save', [
    'parent_material_id' => (string) $compAsyncParentId,
    'child_material_id' => (string) $compAsyncChildCId,
    'quantity' => '1',
]);
materialTestCheck(
    $compSyncResponse->type === 'redirect' && $compSyncResponse->location === '?page=materials',
    'Without the async flag the composition form must still fall back to the list redirect.'
);
// 父材料历史样品（验收场景 4）：已有审批通过的样品，首次组成自动转为无需送样后，
// 历史记录与审批信息完整保留；候选过滤；存量编辑兼容。
$compHistoryParentId = $catalog->saveMaterial(1, ['material_name' => '历史样品定制项', 'unit' => '樘']);
$compHistorySampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $compHistoryParentId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-01',
    'owner_approval_status' => 'approved',
    'owner_approval_date' => '2026-11-05',
]);
$catalog->saveComposition(1, ['parent_material_id' => (string) $compHistoryParentId, 'child_material_id' => (string) $compGlassId, 'quantity' => '1']);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$compHistoryParentId}")->fetchColumn() === 'exempt',
    'A parent with legacy samples must still auto-flip to exempt on its first composition.'
);
$compHistoryRow = $db->query("SELECT sent_status, owner_approval_status, owner_approval_date, archived_at FROM Material_Samples WHERE sample_id = {$compHistorySampleId}")->fetch();
materialTestCheck(
    $compHistoryRow['sent_status'] === 'sent'
        && $compHistoryRow['owner_approval_status'] === 'approved'
        && $compHistoryRow['owner_approval_date'] === '2026-11-05'
        && $compHistoryRow['archived_at'] === null,
    'Auto-flipping a parent to exempt must never delete or alter its legacy sample and approval data.'
);
$compHistoryChoiceIds = array_map(
    static fn (array $choice): int => (int) $choice['material_id'],
    $projectMaterials->sampleChoices(1, true)['materials']
);
materialTestCheck(
    !in_array($compHistoryParentId, $compHistoryChoiceIds, true),
    'After the auto-flip the parent must disappear from new-sample choices.'
);
$projectMaterials->saveSample(1, 1, [
    'sample_id' => (string) $compHistorySampleId,
    'material_id' => (string) $compHistoryParentId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '3',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
    'sent_status' => 'sent',
    'sent_date' => '2026-11-01',
    'owner_approval_status' => 'approved',
    'owner_approval_date' => '2026-11-05',
    'quotation_id' => '',
]);
materialTestCheck(
    (int) $db->query("SELECT sample_quantity FROM Material_Samples WHERE sample_id = {$compHistorySampleId}")->fetchColumn() === 3,
    'Legacy samples of an exempt parent must remain editable when the material is unchanged.'
);
$compHistoryHtml = renderMaterialTestView($plugin->dispatch('samples', []));
materialTestCheck(
    str_contains($compHistoryHtml, '历史样品定制项（无需送样 · 仅保留历史样品）'),
    'The edit dialog must keep the exempt parent selectable for its legacy sample.'
);
// 多父材料引用（验收场景 5）：同一子材料可被多个父项共享，单层约束不受影响。
$compPartitionId = $catalog->saveMaterial(1, ['material_name' => '玻璃隔断', 'unit' => 'm2']);
$compColumnId = $catalog->saveMaterial(1, ['material_name' => '玻璃装饰柱', 'unit' => '根']);
$compPartitionEdgeId = $catalog->saveComposition(1, ['parent_material_id' => (string) $compPartitionId, 'child_material_id' => (string) $compGlassId, 'quantity' => '2.50']);
$compColumnEdgeId = $catalog->saveComposition(1, ['parent_material_id' => (string) $compColumnId, 'child_material_id' => (string) $compGlassId, 'quantity' => '1.20']);
materialTestCheck(
    $compPartitionEdgeId > 0 && $compColumnEdgeId > 0
        && (int) $db->query("SELECT COUNT(*) FROM Material_Compositions WHERE child_material_id = {$compGlassId}")->fetchColumn() === 4,
    'One child material must be shareable across multiple parents (door, history parent, partition, column).'
);
$compMultiReadiness = [];
foreach ($projectMaterials->compositionReadiness(1) as $compReadinessRow) {
    $compMultiReadiness[(int) $compReadinessRow['material_id']] = $compReadinessRow;
}
materialTestCheck(
    isset($compMultiReadiness[$compPartitionId], $compMultiReadiness[$compColumnId])
        && $compMultiReadiness[$compPartitionId]['covered_count'] === 1
        && $compMultiReadiness[$compColumnId]['covered_count'] === 1,
    'Each parent sharing a covered child must independently read as ready for that child.'
);
materialTestExpectStatus(
    fn () => $catalog->saveComposition(1, ['parent_material_id' => (string) $compGlassId, 'child_material_id' => (string) $compHandleId, 'quantity' => '1']),
    422,
    'A shared child must still be barred from gaining its own children (single level).'
);
// 页面渲染：材料编辑对话框含送样要求与组成面板；样品页含齐套汇总。
$compMaterialsHtml = renderMaterialTestView($plugin->dispatch('materials', []));
materialTestCheck(
    str_contains($compMaterialsHtml, 'name="sample_required"')
        && str_contains($compMaterialsHtml, '组成关系（组合父项 · 父—子单层）')
        && str_contains($compMaterialsHtml, 'material.composition.save')
        && str_contains($compMaterialsHtml, 'material.composition.delete')
        && str_contains($compMaterialsHtml, 'data-composition-section')
        && str_contains($compMaterialsHtml, 'data-composition-add')
        && str_contains($compMaterialsHtml, 'data-composition-row-template')
        && str_contains($compMaterialsHtml, 'data-composition-status')
        && str_contains($compMaterialsHtml, '无需送样')
        && str_contains($compMaterialsHtml, '角色 / 送样'),
    'The material edit dialog must expose the sample requirement and composition management.'
);
$compSamplesHtml = renderMaterialTestView($plugin->dispatch('samples', []));
materialTestCheck(
    str_contains($compSamplesHtml, 'id="composition-readiness-table"')
        && str_contains($compSamplesHtml, '定制项组件齐套汇总')
        && str_contains($compSamplesHtml, '定制玻璃门')
        && str_contains($compSamplesHtml, '仅保留历史样品'),
    'The samples page must render the readiness roll-up and keep legacy exempt materials selectable in edit dialogs.'
);
materialTestCheck(
    !str_contains($compSamplesHtml, 'data-sample-material="' . $compExemptId . '"')
        && !str_contains($compSamplesHtml, 'data-sample-material="' . $compHandleId . '"'),
    'Exempt materials must not appear in the coverage create shortcuts.'
);
// 清理组成夹具：先验证归档样品仍构成删除保护，再直接移除本夹具自产的
// 样品行（仅内存测试库），随后删边、删材料，恢复后续导出断言的行数基数。
$projectMaterials->archiveSample(1, $compLegacySampleId, 1);
$projectMaterials->archiveSample(1, $compGlassSampleId, 1);
$compSteelSampleId = (int) $db->query("SELECT sample_id FROM Material_Samples WHERE project_id = 1 AND material_id = {$compSteelId}")->fetchColumn();
$projectMaterials->archiveSample(1, $compSteelSampleId, 1);
materialTestExpectStatus(
    fn () => $catalog->deleteMaterial(1, $compGlassId),
    409,
    'Archived samples must still protect their material from hard deletion.'
);
$compFixtureSampleIds = implode(', ', [
    $compLegacySampleId, $compGlassSampleId, $compSteelSampleId,
    $compGlassRejectedNewId, $compGlassPendingNewId, $compHistorySampleId,
]);
$db->exec("DELETE FROM Sample_Location_Map WHERE sample_id IN ({$compFixtureSampleIds})");
$db->exec("DELETE FROM Material_Samples WHERE sample_id IN ({$compFixtureSampleIds})");
foreach ($db->query("SELECT composition_id FROM Material_Compositions WHERE project_id = 1")->fetchAll() as $compEdgeRow) {
    $catalog->deleteComposition(1, (int) $compEdgeRow['composition_id']);
}
materialTestExpectStatus(
    fn () => $catalog->deleteComposition(1, $compGlassEdgeId),
    404,
    'Deleting a composition edge twice must report 404.'
);
foreach ([$compDoorId, $compGlassId, $compSteelId, $compHandleId, $compNestedParentId, $compExemptId, $compExplicitNewId, $compHistoryParentId, $compPartitionId, $compColumnId, $compAsyncParentId, $compAsyncChildAId, $compAsyncChildBId, $compAsyncChildCId] as $compCleanupId) {
    $catalog->deleteMaterial(1, $compCleanupId);
}
$catalog->deleteMaterial(2, $compProjectTwoChildId);
// 组成边被上面的清理全部删除，重新给测算用父项造 BOM 组成（地砖 2.5 系数、筒灯 3.0 系数）。
$seedComposition($materialId, $secondMaterialId, '2.5000');
$seedComposition($lightingMaterialId, $secondMaterialId, '3.0000');

$sampleExport = $plugin->dispatch('sample.export', []);
materialTestCheck(
    $sampleExport->type === 'download'
        && ($sampleExport->data['content_type'] ?? '') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        && preg_match('/^材料样品信息表_\d{8}_\d+\.xlsx$/u', (string) ($sampleExport->data['filename'] ?? '')) === 1,
    'Sample export should produce an .xlsx download response with a daily sequence number.'
);
$sampleExportSequence = (int) preg_replace(
    '/^材料样品信息表_\d{8}_(\d+)\.xlsx$/u',
    '$1',
    (string) $sampleExport->data['filename']
);
$registryExport = $registry->dispatch('POST', 'material.sample.export', []);
materialTestCheck(
    $registryExport instanceof PluginResponse && $registryExport->type === 'download',
    'Sample export must be registered as a plugin route in its manifest.'
);
$registryExportSequence = (int) preg_replace(
    '/^材料样品信息表_\d{8}_(\d+)\.xlsx$/u',
    '$1',
    (string) ($registryExport->data['filename'] ?? '')
);
materialTestCheck(
    $sampleExportSequence > 0 && $registryExportSequence === $sampleExportSequence + 1,
    'Export file names must use a daily sequence number.'
);
$sampleSheetXml = materialTestXlsxSheet($sampleExport);
$sampleStylesXml = materialTestXlsxPart($sampleExport, 'xl/styles.xml');
materialTestCheck(
    substr_count($sampleStylesXml, 'wrapText="1"') >= 2,
    'Exported cells must wrap long text inside the fixed column widths.'
);
materialTestCheck(
    str_contains($sampleStylesXml, 'horizontal="center"')
        && str_contains($sampleSheetXml, 'ht="30"'),
    'The report title row must be taller and horizontally centered.'
);
materialTestCheck(
    str_contains($sampleSheetXml, 'Project One材料样品信息追踪表')
        && str_contains($sampleSheetXml, '导出时间: ')
        && str_contains($sampleSheetXml, '记录总数: ' . count($samplePage->data['samples']))
        && str_contains($sampleSheetXml, '内容统计: 总样品数量 2')
        && str_contains($sampleSheetXml, '已送样品数量 1')
        && str_contains($sampleSheetXml, '已审批样品数量 1')
        && str_contains($sampleSheetXml, '材料代号')
        && str_contains($sampleSheetXml, '适用范围')
        && str_contains($sampleSheetXml, '样品图片')
        && str_contains($sampleSheetXml, '品牌')
        && str_contains($sampleSheetXml, '示例品牌')
        && str_contains($sampleSheetXml, 'A1:N1')
        && str_contains($sampleSheetXml, '地砖')
        && str_contains($sampleSheetXml, 'A栋已更新')
        && str_contains($sampleSheetXml, '供应商甲')
        && str_contains($sampleSheetXml, '未送')
        && str_contains($sampleSheetXml, '█ 暖灰')
        && !str_contains($sampleSheetXml, '报价单价')
        && !str_contains($sampleSheetXml, 'EEU')
        && substr_count($sampleSheetXml, '<row r=') === count($samplePage->data['samples']) + 6,
    'Exported sample rows should mirror the legacy 样品信息追踪表 layout.'
);

$previousMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf_token' => Support::csrfToken(), 'action' => 'material.sample.export'];
ob_start();
(new \ProjectO\Application($db))->run();
$downloadResponse = (string) ob_get_clean();
$_POST = [];
$_SERVER['REQUEST_METHOD'] = $previousMethod;
materialTestCheck(
    str_starts_with($downloadResponse, 'PK'),
    'Sample export must be reachable through the application POST route.'
);
materialTestCheck($samplePage->type === 'view' && is_file((string) $samplePage->viewPath), 'Sample tracking should resolve its plugin view.');
$categorizedMaterialId = (int) $db->query("SELECT material_id FROM Materials WHERE project_id = 1 AND material_code = 'DG-001'")->fetchColumn();
$projectMaterials->saveEstimate(1, [
    'building_id' => (string) $buildingId,
    'material_id' => (string) $categorizedMaterialId,
    'estimated_quantity' => '2',
    'remarks' => '灯具测算',
]);
materialTestCheck(
    (string) $projectMaterials->estimateData(1)[0]['category_name'] === '灯具',
    'Estimate rows must resolve the material category through the project-scoped category table.'
);
$estimatePage = $plugin->dispatch('estimates', []);
materialTestCheck($estimatePage->type === 'view' && is_file((string) $estimatePage->viewPath), 'Material estimates should resolve their plugin view.');
// Parent-material binding: one BOQ item holds one parent material, unit equality
// is a hard rule, and a mismatched unit must be rejected rather than converted.
$boqService = new \ProjectO\Modules\MaterialManagement\TenderBoqService($db);
$orderedDisciplines = array_column($boqService->disciplines(), 'discipline_code');
materialTestCheck(
    $orderedDisciplines === ['decor', 'archi', 'struc', 'elec', 'elv', 'hvac', 'plumb'],
    'Disciplines must order 装饰 first, then 建筑/结构/电气/弱电/暖通/给排水.'
);
$m2MaterialId = (int) $db->query("SELECT material_id FROM Materials WHERE project_id = 1 AND unit = 'm2' AND material_code IS NOT NULL AND material_code <> '' LIMIT 1")->fetchColumn();
materialTestCheck($m2MaterialId > 0, 'Fixture must include an m2-measured material.');
$boqMatchedId = (int) $boqService->saveItem(1, [
    'discipline_code' => 'decor',
    'seq_no' => '1',
    'item_code' => '011104001001',
    'item_name' => '地毯楼地面',
    'unit' => 'm2',
    'quantity' => '100',
    'unit_price' => '107.13',
    'group_path' => '首层 / 地面',
    'floor_id' => (string) $floorId,
    'material_id' => (string) $m2MaterialId,
]);
$boqRow = $db->query('SELECT material_id, building_id, floor_id FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId)->fetch(PDO::FETCH_ASSOC);
materialTestCheck(
    (int) $boqRow['material_id'] === $m2MaterialId
        && (int) $boqRow['building_id'] === $buildingId
        && (int) $boqRow['floor_id'] === $floorId,
    'A BOQ item must keep its parent material and derive the building from the floor.'
);
// 组价页按父材料取清单特征：返回挂在该材料上的清单项，别的材料的不串。
$linkedItems = $boqService->itemsByMaterial(1, $m2MaterialId);
materialTestCheck(
    count($linkedItems) === 1
        && (int) $linkedItems[0]['boq_item_id'] === $boqMatchedId
        && (string) $linkedItems[0]['item_name'] === '地毯楼地面',
    'itemsByMaterial must return only the BOQ items bound to that parent material.'
);
materialTestCheck(
    $boqService->itemsByMaterial(1, $m2MaterialId + 100000) === [],
    'itemsByMaterial must return an empty list for a material with no BOQ item.'
);
$mismatchId = (int) $boqService->saveItem(1, [
    'discipline_code' => 'decor',
    'seq_no' => '2',
    'item_code' => '011104001002',
    'item_name' => '踢脚线',
    'unit' => 'm',
    'quantity' => '50',
    'unit_price' => '40',
]);
$mismatchException = null;
try {
    $boqService->assignMaterial(1, $mismatchId, $m2MaterialId);
} catch (\Throwable $exception) {
    $mismatchException = $exception;
}
materialTestCheck(
    $mismatchException instanceof \ProjectO\HttpException
        && str_contains($mismatchException->getMessage(), '单位'),
    'A parent material measured in a different unit must be rejected, not converted.'
);
// Unit equality is compared after normalising spelling only: superscript / caret /
// full-width variants of the same unit are the same unit, but no synonym merging and
// no cross-dimension conversion is allowed.
foreach ([
    ['m2', 'm^2'], ['m2', 'm²'], ['m2', '㎡'], ['m^2', 'm2'], ['M2', 'm2'], ['m 2', 'm2'],
    ['m3', 'm^3'], ['m3', '㎥'],
] as [$leftUnit, $rightUnit]) {
    materialTestCheck(
        $boqService->unitsComparable($leftUnit, $rightUnit),
        'Unit spelling variants must compare equal: ' . $leftUnit . ' vs ' . $rightUnit
    );
}
foreach ([
    ['m', 'm2'], ['m2', 'm3'], ['个', '只'], ['个', '件'], ['个', '台'],
    ['套', '台套'], ['m', '米'], ['kg', 't'], ['系统', '点'],
] as [$leftUnit, $rightUnit]) {
    materialTestCheck(
        !$boqService->unitsComparable($leftUnit, $rightUnit),
        'Different or synonym units must stay incomparable: ' . $leftUnit . ' vs ' . $rightUnit
    );
}
// A spelling variant of the same unit is accepted where the strict comparison used to reject.
$spelledMaterialId = (int) $catalog->saveMaterial(1, [
    'material_name' => '地毯（写法差异用例）',
    'unit' => 'm^2',
]);
$spelledItemId = (int) $boqService->saveItem(1, [
    'discipline_code' => 'decor',
    'seq_no' => '3',
    'item_code' => '011104001003',
    'item_name' => '方块地毯',
    'unit' => 'm2',
    'quantity' => '10',
    'unit_price' => '50',
]);
$spelledException = null;
try {
    $boqService->assignMaterial(1, $spelledItemId, $spelledMaterialId);
} catch (\Throwable $exception) {
    $spelledException = $exception;
}
$spelledLinked = (int) $db->query('SELECT material_id FROM Tender_Boq_Items WHERE boq_item_id = ' . $spelledItemId)->fetchColumn();
materialTestCheck(
    $spelledException === null && $spelledLinked === $spelledMaterialId,
    'A material unit written as m^2 must be accepted for an m2 BOQ item.'
);
$boqService->deleteItem(1, $spelledItemId);
// 清理该写法用例材料，避免污染后面目录导出的行数断言。
$catalog->deleteMaterial(1, $spelledMaterialId);
$boqCoverage = $boqService->materialCoverage(1);
materialTestCheck(
    $boqCoverage['all_items'] === 2 && $boqCoverage['linked_items'] === 1,
    'Coverage must count only items that actually hold a parent material.'
);
$m2MaterialCode = (string) $db->query("SELECT material_code FROM Materials WHERE material_id = " . $m2MaterialId)->fetchColumn();
$batchFailure = $boqService->assignMaterialsBatch(1, [(string) $boqMatchedId => 'NO-SUCH-CODE']);
materialTestCheck(
    $batchFailure['updated'] === 0
        && count($batchFailure['failed']) === 1
        && str_contains($batchFailure['failed'][0]['message'], 'NO-SUCH-CODE'),
    'Batch assignment must report an unknown material code instead of silently skipping the row.'
);
$db->exec('UPDATE Tender_Boq_Items SET material_id = NULL WHERE boq_item_id = ' . $boqMatchedId);
$batchOk = $boqService->assignMaterialsBatch(1, [(string) $boqMatchedId => $m2MaterialCode]);
$reassigned = (int) $db->query('SELECT material_id FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId)->fetchColumn();
materialTestCheck(
    $batchOk['updated'] === 1 && $batchOk['failed'] === [] && $reassigned === $m2MaterialId,
    'Batch assignment must write a resolvable code in one pass.'
);
// 材料维度汇总：对比单元是材料，缺数据必须显示未知（null），不得按 0 计。
$summaryBefore = $boqService->materialSummary(1);
$summaryRow = null;
foreach ($summaryBefore['rows'] as $candidate) {
    if ((int) $candidate['material_id'] === $m2MaterialId) {
        $summaryRow = $candidate;
    }
}
materialTestCheck(
    $summaryRow !== null
        && $summaryRow['boq_items'] === 1
        && abs((float) $summaryRow['boq_qty'] - 100.0) < 1e-6
        && abs((float) $summaryRow['income'] - 10713.0) < 0.01,
    'Material summary must aggregate BOQ quantity and income by parent material.'
);
materialTestCheck(
    $summaryRow['target_cost'] === null
        && $summaryRow['unit_cost'] === null
        && $summaryRow['status'] === 'unpriced',
    'A material without any priced BOM line must report unknown target cost, never zero.'
);
materialTestCheck(
    $summaryBefore['unlinked']['items'] === 1
        && abs((float) $summaryBefore['unlinked']['income'] - 2000.0) < 0.01,
    'BOQ items without a parent material must be reported separately, not folded into any material.'
);
// 有计价行 → 目标成本可算；有实际记录 → 状态转为已归集。
$db->exec('INSERT INTO bom_costings (project_id, parent_material_id, calc_status) VALUES (1, ' . $m2MaterialId . ', "calculable")');
$summaryCostingId = (int) $db->lastInsertId();
$db->exec(
    'INSERT INTO cost_line_results (costing_id, project_id, quantity, unit_price, subtotal, comprehensive)
     VALUES (' . $summaryCostingId . ', 1, 1, 90, NULL, NULL)'
);
$summaryAfterCosting = $boqService->materialSummary(1);
$summaryRow = null;
foreach ($summaryAfterCosting['rows'] as $candidate) {
    if ((int) $candidate['material_id'] === $m2MaterialId) {
        $summaryRow = $candidate;
    }
}
materialTestCheck(
    $summaryRow !== null
        && abs((float) $summaryRow['unit_cost'] - 90.0) < 0.01
        && abs((float) $summaryRow['target_cost'] - 9000.0) < 0.01
        && $summaryRow['status'] === 'uncollected',
    'Target cost must be computed from quantity × unit price, not from the NULL amount columns.'
);
$db->exec(
    'INSERT INTO actual_cost_records (project_id, material_id, cost_category, amount, record_type)
     VALUES (1, ' . $m2MaterialId . ', "material", 8500, "normal")'
);
$summaryAfterActual = $boqService->materialSummary(1);
$summaryRow = null;
foreach ($summaryAfterActual['rows'] as $candidate) {
    if ((int) $candidate['material_id'] === $m2MaterialId) {
        $summaryRow = $candidate;
    }
}
materialTestCheck(
    $summaryRow !== null
        && abs((float) $summaryRow['actual_cost'] - 8500.0) < 0.01
        && $summaryRow['status'] === 'collected',
    'Actual cost must be summed per material and flip the status to collected.'
);
// 恢复现场，避免影响后面的页面与导出断言。
$db->exec('DELETE FROM cost_line_results WHERE costing_id = ' . $summaryCostingId);
$db->exec('DELETE FROM bom_costings WHERE costing_id = ' . $summaryCostingId);
$db->exec('DELETE FROM actual_cost_records WHERE project_id = 1 AND material_id = ' . $m2MaterialId);

// 选中即保存：单行挂接走 JSON 回执，页面不重载；错误也回 JSON 供行内提示。
$asyncLinkResponse = $plugin->dispatch('tender.boq.material', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'material_code' => $m2MaterialCode,
]);
$asyncLinkJson = json_decode((string) ($asyncLinkResponse->data['body'] ?? ''), true);
materialTestCheck(
    $asyncLinkResponse->type === 'raw'
        && str_contains((string) ($asyncLinkResponse->data['content_type'] ?? ''), 'application/json')
        && ($asyncLinkJson['ok'] ?? false) === true
        && (int) ($asyncLinkJson['material_id'] ?? 0) === $m2MaterialId
        && (string) ($asyncLinkJson['material_code'] ?? '') === $m2MaterialCode
        && (string) ($asyncLinkJson['material_unit'] ?? '') !== '',
    'Picking a material in a row must return JSON with the linked material so the cell updates without a reload.'
);
materialTestCheck(
    (int) $db->query('SELECT material_id FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId)->fetchColumn() === $m2MaterialId,
    'The async row link must persist exactly like the form post.'
);
$asyncBadLinkResponse = $plugin->dispatch('tender.boq.material', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'material_code' => 'NO-SUCH-CODE',
]);
$asyncBadLinkJson = json_decode((string) ($asyncBadLinkResponse->data['body'] ?? ''), true);
materialTestCheck(
    $asyncBadLinkResponse->type === 'raw'
        && ($asyncBadLinkJson['ok'] ?? true) === false
        && str_contains((string) ($asyncBadLinkJson['message'] ?? ''), 'NO-SUCH-CODE'),
    'An unknown material code must come back as JSON so the row can show the reason instead of a 500 page.'
);
$asyncClearResponse = $plugin->dispatch('tender.boq.material', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'clear' => '1',
]);
$asyncClearJson = json_decode((string) ($asyncClearResponse->data['body'] ?? ''), true);
materialTestCheck(
    ($asyncClearJson['ok'] ?? false) === true
        && (int) ($asyncClearJson['material_id'] ?? -1) === 0
        && (int) $db->query('SELECT COUNT(1) FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId . ' AND material_id IS NOT NULL')->fetchColumn() === 0,
    'Clearing a row must unlink it and answer with material_id 0.'
);
// 一键新建父材料：名称/单位默认取清单项，编码留空自动生成，建完立即挂接。
$boqRow = $db->query('SELECT item_name, unit FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId)->fetch();
$createMaterialResponse = $plugin->dispatch('tender.boq.createMaterial', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
]);
$createMaterialJson = json_decode((string) ($createMaterialResponse->data['body'] ?? ''), true);
$createdMaterialId = (int) ($createMaterialJson['material_id'] ?? 0);
materialTestCheck(
    $createMaterialResponse->type === 'raw'
        && ($createMaterialJson['ok'] ?? false) === true
        && ($createMaterialJson['created'] ?? 0) === 1
        && $createdMaterialId > 0
        && (string) ($createMaterialJson['material_name'] ?? '') === (string) $boqRow['item_name']
        && (string) ($createMaterialJson['material_unit'] ?? '') === (string) $boqRow['unit']
        && str_starts_with((string) ($createMaterialJson['material_code'] ?? ''), 'M-'),
    'One-click parent creation must prefill the name and unit from the BOQ item, auto-code it, and link the row.'
);
materialTestCheck(
    (int) $db->query('SELECT COUNT(1) FROM Materials WHERE project_id = 1 AND material_id = ' . $createdMaterialId)->fetchColumn() === 1
        && (int) $db->query('SELECT material_id FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId)->fetchColumn() === $createdMaterialId,
    'The created parent must exist in the catalogue and be linked to the BOQ item.'
);
$duplicateCreateResponse = $plugin->dispatch('tender.boq.createMaterial', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'material_code' => (string) ($createMaterialJson['material_code'] ?? ''),
]);
$duplicateCreateJson = json_decode((string) ($duplicateCreateResponse->data['body'] ?? ''), true);
materialTestCheck(
    ($duplicateCreateJson['ok'] ?? true) === false
        && (string) ($duplicateCreateJson['message'] ?? '') !== '',
    'A duplicate material code must come back as a JSON error instead of a fatal page.'
);
// 一键新建 + 子材料组成：单位强制取清单单位，子材料随父材料一起落库。
$childLeafId = $catalog->saveMaterial(1, ['material_code' => 'BL-BOQ-CHILD', 'material_name' => '清单子材料测试', 'unit' => 'kg']);
$createWithChildren = $plugin->dispatch('tender.boq.createMaterial', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'material_code' => 'M-BOQ-CHILDREN',
    'unit' => '樘',
    'children' => json_encode([['child_material_id' => $childLeafId, 'quantity' => '2.5']]),
]);
$createWithChildrenJson = json_decode((string) ($createWithChildren->data['body'] ?? ''), true);
$parentWithChildrenId = (int) ($createWithChildrenJson['material_id'] ?? 0);
materialTestCheck(
    ($createWithChildrenJson['ok'] ?? false) === true
        && ($createWithChildrenJson['created'] ?? 0) === 1
        && (int) ($createWithChildrenJson['child_count'] ?? 0) === 1
        && (string) ($createWithChildrenJson['material_unit'] ?? '') === (string) $boqRow['unit'],
    'One-click creation must ignore a posted unit and keep the BOQ unit, then report the child count.'
);
materialTestCheck(
    (string) $db->query('SELECT unit FROM Materials WHERE project_id = 1 AND material_id = ' . $parentWithChildrenId)->fetchColumn() === (string) $boqRow['unit']
        && (int) $db->query('SELECT COUNT(1) FROM Material_Compositions WHERE project_id = 1 AND parent_material_id = ' . $parentWithChildrenId . ' AND child_material_id = ' . $childLeafId)->fetchColumn() === 1,
    'The created parent must keep the BOQ unit and the child component must be inserted.'
);
$db->exec('DELETE FROM Material_Compositions WHERE project_id = 1 AND parent_material_id = ' . $parentWithChildrenId);
$db->exec('UPDATE Tender_Boq_Items SET material_id = NULL WHERE boq_item_id = ' . $boqMatchedId);
$catalog->deleteMaterial(1, $parentWithChildrenId);
$catalog->deleteMaterial(1, $childLeafId);

$db->exec('UPDATE Tender_Boq_Items SET material_id = NULL WHERE boq_item_id = ' . $boqMatchedId);
$catalog->deleteMaterial(1, $createdMaterialId);

$db->exec('UPDATE Tender_Boq_Items SET material_id = ' . $m2MaterialId . ' WHERE boq_item_id = ' . $boqMatchedId);

// 行内编辑：详情回填 + 异步保存 + 校验错误走 JSON。
$itemDetailResponse = $plugin->dispatch('tender.boq.item', ['boq_item_id' => (string) $boqMatchedId]);
$itemDetailJson = json_decode((string) ($itemDetailResponse->data['body'] ?? ''), true);
materialTestCheck(
    $itemDetailResponse->type === 'raw'
        && ($itemDetailJson['ok'] ?? false) === true
        && (int) ($itemDetailJson['item']['boq_item_id'] ?? 0) === $boqMatchedId
        && (string) ($itemDetailJson['item']['item_name'] ?? '') === (string) $boqRow['item_name']
        && (string) ($itemDetailJson['item']['discipline_code'] ?? '') !== ''
        && array_key_exists('work_desc', $itemDetailJson['item'] ?? []),
    'The edit dialog must be able to read every editable field of a BOQ item as JSON.'
);
$editSaveResponse = $plugin->dispatch('tender.boq.save', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'discipline_code' => (string) ($itemDetailJson['item']['discipline_code'] ?? 'decor'),
    'seq_no' => (string) (int) ($itemDetailJson['item']['seq_no'] ?? 1),
    'item_code' => (string) $itemDetailJson['item']['item_code'],
    'item_name' => '编辑后的清单项名称',
    'unit' => (string) $boqRow['unit'],
    'quantity' => '9.5',
    'unit_price' => '12.34',
    'material_id' => (string) $m2MaterialId,
]);
$editSaveJson = json_decode((string) ($editSaveResponse->data['body'] ?? ''), true);
materialTestCheck(
    ($editSaveJson['ok'] ?? false) === true
        && (string) ($editSaveJson['item']['item_name'] ?? '') === '编辑后的清单项名称'
        && (float) ($editSaveJson['item']['quantity'] ?? 0) === 9.5
        && (int) $db->query('SELECT COUNT(1) FROM Tender_Boq_Items WHERE boq_item_id = ' . $boqMatchedId . " AND item_name = '编辑后的清单项名称' AND quantity = 9.5")->fetchColumn() === 1,
    'Editing a BOQ row must save asynchronously and return the updated record for in-place refresh.'
);
$editUnitMismatchResponse = $plugin->dispatch('tender.boq.save', [
    'async' => '1',
    'boq_item_id' => (string) $boqMatchedId,
    'discipline_code' => (string) ($itemDetailJson['item']['discipline_code'] ?? 'decor'),
    'seq_no' => (string) (int) ($itemDetailJson['item']['seq_no'] ?? 1),
    'item_code' => (string) $itemDetailJson['item']['item_code'],
    'item_name' => '单位冲突尝试',
    'unit' => '台',
    'quantity' => '1',
    'unit_price' => '1',
    'material_id' => (string) $m2MaterialId,
]);
$editUnitMismatchJson = json_decode((string) ($editUnitMismatchResponse->data['body'] ?? ''), true);
materialTestCheck(
    ($editUnitMismatchJson['ok'] ?? true) === false
        && str_contains((string) ($editUnitMismatchJson['message'] ?? ''), '单位'),
    'Editing the unit away from the linked material must fail with a readable JSON message.'
);
$db->exec("UPDATE Tender_Boq_Items SET item_name = '关联测试材料项', quantity = 3 WHERE boq_item_id = " . $boqMatchedId);

$tenderPage = $plugin->dispatch('tender-list', []);
materialTestCheck($tenderPage->type === 'view' && is_file((string) $tenderPage->viewPath), 'Tender lists should resolve their plugin view.');
foreach ([
    [$materialPage, '材料管理'],
    [$plugin->dispatch('quotations', []), '材料报价'],
    [$samplePage, '样品跟踪'],
    [$estimatePage, '材料测算明细'],
    [$tenderPage, '招标清单'],
] as [$pageResponse, $expectedHeading]) {
    materialTestCheck(
        str_contains(renderMaterialTestView($pageResponse), $expectedHeading),
        "Material-management page should render its expected heading: {$expectedHeading}."
    );
}
$tenderHtml = renderMaterialTestView($tenderPage);
materialTestCheck(
    !str_contains($tenderHtml, '材料维度成本汇总') && str_contains($tenderHtml, '父材料关联进度'),
    'Material cost summary must move off the tender list page; the parent-material coverage panel stays.'
);
$costSummaryPage = $plugin->dispatch('material-cost-summary', []);
materialTestCheck($costSummaryPage->type === 'view' && is_file((string) $costSummaryPage->viewPath), 'Material cost summary should resolve its dedicated plugin view.');
$costSummaryHtml = renderMaterialTestView($costSummaryPage);
materialTestCheck(
    str_contains($costSummaryHtml, '材料成本汇总') && str_contains($costSummaryHtml, '材料维度成本汇总'),
    'Dedicated cost summary page should render its heading and the material-dimension summary table.'
);
// 2026-12-16: 搜索与导出。搜索按编码/名称/分类/单位匹配，合计与未组价计数同步收窄；
// 导出列与页面一致，筛选条件同时带进文件与审计。
$costSummaryByCode = $boqService->materialSummary(1, '', mb_strtolower((string) $m2MaterialCode));
materialTestCheck(
    count($costSummaryByCode['rows']) === 1
        && (int) $costSummaryByCode['rows'][0]['material_id'] === $m2MaterialId,
    'Cost summary search must match the material code and keep only that material row.'
);
$costSummaryByCategory = $boqService->materialSummary(1, '', '不存在-zzz');
materialTestCheck(
    $costSummaryByCategory['rows'] === []
        && $costSummaryByCategory['totals']['income'] === 0.0
        && $costSummaryByCategory['unpriced_count'] === 0,
    'Cost summary search must return an empty result with zeroed totals when nothing matches.'
);
$costSummarySearchPage = $plugin->dispatch('material-cost-summary', ['search' => (string) $m2MaterialCode]);
$costSummarySearchHtml = renderMaterialTestView($costSummarySearchPage);
materialTestCheck(
    str_contains($costSummarySearchHtml, 'name="search"')
        && str_contains($costSummarySearchHtml, 'value="material.cost_summary.export"')
        && str_contains($costSummarySearchHtml, '清除筛选'),
    'Cost summary page must expose the search box, the export action and a reset link.'
);
materialTestCheck(
    !str_contains($costSummaryHtml, '<h2>筛选</h2>')
        && str_contains($costSummaryHtml, 'class="toolbar" role="search"')
        && substr_count($costSummaryHtml, 'class="panel"') === 1,
    'Cost summary filters must live inside the summary panel instead of a separate filter block.'
);
materialTestCheck(
    str_contains($costSummarySearchHtml, '1 条材料'),
    'Cost summary search must narrow the rendered rows to the matched material.'
);
$costSummaryMissHtml = renderMaterialTestView(
    $plugin->dispatch('material-cost-summary', ['search' => '不存在-zzz'])
);
materialTestCheck(
    str_contains($costSummaryMissHtml, '没有匹配的材料')
        && !str_contains($costSummaryMissHtml, 'class="badge badge-warning"'),
    'Cost summary search must show a clear empty state instead of stale rows when nothing matches.'
);
$costSummaryExport = $plugin->dispatch('cost_summary.export', ['search' => (string) $m2MaterialCode]);
materialTestCheck(
    $costSummaryExport->type === 'download'
        && str_contains((string) ($costSummaryExport->data['content_type'] ?? ''), 'spreadsheetml')
        && preg_match('/_材料成本汇总_.+_\d{8}_\d+\.xlsx$/u', (string) ($costSummaryExport->data['filename'] ?? '')) === 1,
    'Cost summary export must produce an .xlsx download named after the filter, the page and the date.'
);
$costSummarySheetXml = materialTestXlsxSheet($costSummaryExport);
materialTestCheck(
    str_contains($costSummarySheetXml, '材料成本汇总')
        && str_contains($costSummarySheetXml, '材料编码')
        && str_contains($costSummarySheetXml, '合计')
        && str_contains($costSummarySheetXml, '<f>SUM(G')
        && !str_contains($costSummarySheetXml, '不存在-zzz'),
    'Cost summary export must reuse the page columns, append a highlighted totals row with SUM formulas, and skip unmatched rows.'
);
materialTestCheck(
    (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'material.cost_summary.export'")->fetchColumn() >= 1,
    'Cost summary exports must write an audit entry.'
);
$registryCostSummaryExport = $registry->dispatch('POST', 'material.cost_summary.export', []);
materialTestCheck(
    $registryCostSummaryExport instanceof PluginResponse && $registryCostSummaryExport->type === 'download',
    'Cost summary export must be registered as a plugin route in its manifest.'
);
$estimateHtml = renderMaterialTestView($estimatePage);
materialTestCheck(
    str_contains($estimateHtml, '快速录入')
        && str_contains($estimateHtml, 'data-estimate-add')
        && str_contains($estimateHtml, 'data-combo')
        && str_contains($estimateHtml, 'data-combo-select')
        && str_contains($estimateHtml, 'data-estimate-filter')
        && str_contains($estimateHtml, 'data-ledger-group')
        && str_contains($estimateHtml, 'A · A栋已更新')
        && str_contains($estimateHtml, '1F · 首层')
        && str_contains($estimateHtml, 'href="?page=estimates&amp;group=category"'),
    'Estimates page must render the quick-entry material picker and group records by building and floor.'
);
materialTestCheck(
    preg_match('/<option value="' . $compGlassId . '"/', $estimateHtml) !== 1
        && str_contains($estimateHtml, 'BOM 基本单位'),
    'The estimates page must not offer composition children as measuring targets and must state the BOM base-unit scope.'
);
materialTestCheck(
    str_contains($estimateHtml, 'data-entry-counter')
        && str_contains($estimateHtml, 'data-entry-status')
        && str_contains($estimateHtml, 'data-entry-recent')
        && str_contains($estimateHtml, 'data-quantity-unit')
        && str_contains($estimateHtml, 'entry-location')
        && str_contains($estimateHtml, '保存并继续')
        && str_contains($estimateHtml, 'data-estimate-id='),
    'Estimates quick entry must render the continuous-entry workbench (location bar, unit hint, status line, recent chips).'
);
$tenderHtml = renderMaterialTestView($tenderPage);
materialTestCheck(
    str_contains($tenderHtml, '清单导入')
        && str_contains($tenderHtml, 'name="boq_file"')
        && str_contains($tenderHtml, 'enctype="multipart/form-data"')
        && str_contains($tenderHtml, 'material.tender.boq.import'),
    'Tender page must offer the xlsx import entry for the customer BOQ.'
);
materialTestCheck(
    str_contains($tenderHtml, '工作内容描述')
        && str_contains($tenderHtml, 'name="seq_no"')
        && str_contains($tenderHtml, 'name="item_code"')
        && str_contains($tenderHtml, 'name="work_desc"')
        && str_contains($tenderHtml, 'name="discipline_code"'),
    'Tender page must expose the customer-BOQ columns (sequence, code, description, discipline).'
);
materialTestCheck(
    str_contains($tenderHtml, '全部专业') && str_contains($tenderHtml, '按专业筛选')
        && str_contains($tenderHtml, 'name="discipline"'),
    'Tender filter form must submit the discipline as GET field discipline.'
);
materialTestCheck(
    str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '.combo.is-enhanced .combo-native')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '.entry-line')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '.ledger-record-head'),
    'The shared stylesheet must style the material combo, the entry workbench and the record ledger.'
);
$asyncEstimateResponse = $plugin->dispatch('estimate.save', [
    'async' => '1',
    'building_id' => (string) $buildingId,
    'material_id' => (string) $categorizedMaterialId,
    'estimated_quantity' => '3.5',
    'remarks' => '连续录入',
]);
$asyncEstimateJson = json_decode((string) ($asyncEstimateResponse->data['body'] ?? ''), true);
materialTestCheck(
    $asyncEstimateResponse->type === 'raw'
        && str_contains((string) ($asyncEstimateResponse->data['content_type'] ?? ''), 'application/json')
        && is_array($asyncEstimateJson)
        && ($asyncEstimateJson['ok'] ?? false) === true
        && (int) ($asyncEstimateJson['id'] ?? 0) > 0
        && (float) ($asyncEstimateJson['estimate']['estimated_quantity'] ?? 0) === 3.5
        && (string) ($asyncEstimateJson['estimate']['material_name'] ?? '') !== ''
        && (string) ($asyncEstimateJson['estimate']['building_name'] ?? '') !== '',
    'Async estimate save must return the saved record as JSON for the continuous-entry ledger.'
);
materialTestCheck(
    (string) $projectMaterials->estimateData(1)[0]['remarks'] === '连续录入',
    'Async estimate save must persist the record like a normal form post.'
);
materialTestExpectStatus(
    fn () => $plugin->dispatch('estimate.save', [
        'async' => '1',
        'building_id' => (string) $buildingId,
        'material_id' => (string) $categorizedMaterialId,
        'estimated_quantity' => '-2',
    ]),
    422,
    'Async estimate save must reject negative quantities with 422.'
);
$estimatePermissionRow = $db->query("SELECT permission_id FROM Permissions WHERE permission_name = 'edit_material_estimates'")->fetch();
materialTestCheck(is_array($estimatePermissionRow), 'The estimate edit permission must exist for the denial test.');
$db->exec('DELETE FROM Role_Permissions WHERE role_id = 1 AND permission_id = ' . (int) $estimatePermissionRow['permission_id']);
materialTestExpectStatus(
    fn () => $plugin->dispatch('estimate.save', [
        'async' => '1',
        'building_id' => (string) $buildingId,
        'material_id' => (string) $categorizedMaterialId,
        'estimated_quantity' => '1',
    ]),
    403,
    'Async estimate save must enforce the edit permission.'
);
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, ' . (int) $estimatePermissionRow['permission_id'] . ')');
$categoryEstimatePage = $plugin->dispatch('estimates', ['group' => 'category']);
materialTestCheck(
    $categoryEstimatePage->type === 'view'
        && ($categoryEstimatePage->data['group'] ?? '') === 'category',
    'The estimates page must accept a material-category grouping mode.'
);
$categoryEstimateHtml = renderMaterialTestView($categoryEstimatePage);
materialTestCheck(
    str_contains($categoryEstimateHtml, 'class="ledger-group-title">灯具<')
        && str_contains($categoryEstimateHtml, 'href="?page=estimates&amp;group=space"'),
    'Category grouping must show material categories and link back to space grouping.'
);
// 子材料数量汇总（2026-11-23）：测算数量 × BOM 用量系数 → 子材料需求量；
// 按材料编号平铺明细 + 每个编号一条汇总行，不做大类小计。
$demandService = new \ProjectO\Modules\MaterialManagement\MaterialDemandService($db);
$demandSummary = $demandService->summary(1);
// 当前项目测算行：地砖 12.3456（×2.5）、筒灯 3.5（×3）、筒灯 2（×3），子件均为墙砖 FL-002。
materialTestCheck(
    $demandSummary['detail_count'] === 3
        && $demandSummary['group_count'] === 1
        && ($demandSummary['groups'][0]['code'] ?? '') === 'FL-002'
        && count($demandSummary['groups'][0]['rows']) === 3,
    'Demand summary must flatten every estimate row into one child-material contribution per composition edge.'
);
materialTestCheck(
    ($demandSummary['groups'][0]['total'] ?? '') === '47.3640',
    'Demand totals must multiply quantity by the BOM coefficient with 4-decimal precision (30.8640 + 6 + 10.5).'
);
// 2026-12-23: quantity 是净含量（含单位换算、不含损耗），损耗单独一列 loss_rate；
// 种子里的组成边没填损耗，所以备注必须如实写「不含损耗」。
materialTestCheck(
    ($demandSummary['groups'][0]['has_loss'] ?? null) === false
        && ($demandSummary['groups'][0]['loss_label'] ?? '') === '不含损耗',
    'Demand summary must mark 不含损耗 when every composition edge carries 0 损耗率.'
);
// 给两条组成边都加 5% 损耗：子材料数量按 (1+5%) 放大，同一编号的损耗率一致 → 「含损耗 5%」。
$db->exec("UPDATE Material_Compositions SET loss_rate = 0.0500 WHERE parent_material_id IN (" . (int) $materialId . ', ' . (int) $lightingMaterialId . ') AND child_material_id = ' . (int) $secondMaterialId);
$demandWithLoss = $demandService->summary(1);
materialTestCheck(
    ($demandWithLoss['groups'][0]['has_loss'] ?? null) === true
        && ($demandWithLoss['groups'][0]['loss_label'] ?? '') === '含损耗 5%',
    'Demand summary must read 损耗率 directly: 5% on an edge becomes 含损耗 5%.'
);
$lossTileRow = null;
foreach ($demandWithLoss['groups'][0]['rows'] as $lossRow) {
    if ($lossRow['coefficient'] === '2.6250') {
        $lossTileRow = $lossRow;
    }
}
materialTestCheck(
    $lossTileRow !== null && $lossTileRow['demand'] === '32.4072',
    'Actual coefficient must be 净含量 ×(1+损耗率): 2.50 × 1.05 = 2.6250, 12.3456 × 2.625 = 32.4072.'
);
$db->exec("UPDATE Material_Compositions SET loss_rate = 0.0000 WHERE parent_material_id IN (" . (int) $materialId . ', ' . (int) $lightingMaterialId . ') AND child_material_id = ' . (int) $secondMaterialId);
$demandSummary = $demandService->summary(1);
$demandByRoom = $demandService->summary(1, ['room_id' => $roomId]);
materialTestCheck(
    $demandByRoom['detail_count'] === 1
        && ($demandByRoom['groups'][0]['total'] ?? '') === '30.8640',
    'Space filters must narrow the demand rows and recompute the per-code total.'
);
$demandBySearch = $demandService->summary(1, ['search' => '地砖']);
materialTestCheck(
    $demandBySearch['detail_count'] === 1 && $demandBySearch['group_count'] === 1,
    'Demand search must match the parent material name and keep only its contribution rows.'
);
$demandPage = $plugin->dispatch('demand-summary', []);
$demandHtml = renderMaterialTestView($demandPage);
materialTestCheck(
    $demandPage->type === 'view'
        && is_file((string) $demandPage->viewPath)
        && str_contains($demandHtml, '子材料数量汇总')
        && str_contains($demandHtml, '材料编号')
        && str_contains($demandHtml, '47.364')
        && substr_count($demandHtml, 'class="summary-row"') === 1
        && str_contains($demandHtml, 'value="material.demand.export"'),
    'The demand summary page must list a code\'s detail rows followed by one highlighted summary row and expose the export action.'
);
materialTestCheck(
    str_contains($demandHtml, 'data-demand-table')
        && str_contains($demandHtml, 'data-cascade-form')
        && str_contains($demandHtml, '不含损耗'),
    'The demand summary page must render filters and label the summary row from the composition 损耗率.'
);
$demandRoomPage = $plugin->dispatch('demand-summary', ['room_id' => (string) $roomId]);
$demandRoomHtml = renderMaterialTestView($demandRoomPage);
materialTestCheck(
    str_contains($demandRoomHtml, '30.864')
        && !str_contains($demandRoomHtml, '47.364')
        && str_contains($demandRoomHtml, '清除筛选'),
    'Demand filters must be applied on the page and offer a reset link.'
);
$demandExport = $plugin->dispatch('demand.export', ['search' => '地砖']);
materialTestCheck(
    $demandExport->type === 'download'
        && str_contains((string) ($demandExport->data['content_type'] ?? ''), 'spreadsheetml')
        && preg_match('/^地砖_子材料数量汇总_.+_\d{8}_\d+\.xlsx$/u', (string) ($demandExport->data['filename'] ?? '')) === 1,
    'Demand export must produce an .xlsx download that respects the search filter in its file name.'
);
materialTestCheck(
    (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'material.demand.export'")->fetchColumn() >= 1,
    'Demand exports must write an audit entry.'
);
// 2026-11-23: each material code is an Excel outline group. Detail rows carry
// outlineLevel 1 and the code's summary row stays outside the group, so the
// sheet shows +/- buttons and collapsing leaves the total row visible.
$demandSheetXml = materialTestXlsxSheet($demandExport);
$demandSummaryChunk = '';
foreach (explode('<row ', $demandSheetXml) as $rowChunk) {
    if (str_contains($rowChunk, '>不含损耗') && str_contains($rowChunk, '<f>SUM(')) {
        $demandSummaryChunk = $rowChunk;
        break;
    }
}
materialTestCheck(
    preg_match('/<sheetFormatPr[^>]*outlineLevelRow="1"/', $demandSheetXml) === 1
        && substr_count($demandSheetXml, 'outlineLevel="1"') === 1
        && $demandSummaryChunk !== ''
        && !str_contains($demandSummaryChunk, 'outlineLevel='),
    'Demand export must group each code: detail rows at outline level 1, summary row outside the group.'
);
$registryDemandExport = $registry->dispatch('POST', 'material.demand.export', []);
materialTestCheck(
    $registryDemandExport instanceof PluginResponse && $registryDemandExport->type === 'download',
    'Demand export must be registered as a plugin route in its manifest.'
);
$tenderHtml = renderMaterialTestView($tenderPage);
materialTestCheck(
    str_contains($tenderHtml, '专业 → 分组') && str_contains($tenderHtml, '不做换算'),
    'Tender page must state the discipline→group layout and that the BOQ performs no unit conversion.'
);
materialTestCheck(
    str_contains($tenderHtml, 'class="group-row"') && str_contains($tenderHtml, '小计'),
    'Tender page must render each customer-BOQ group as a section row with its own subtotal.'
);
materialTestCheck(
    str_contains($tenderHtml, 'id="boq-material-options"'),
    'Tender page must expose one shared material datalist.'
);
materialTestCheck(
    str_contains($tenderHtml, 'name="material_code"'),
    'Tender page must let the create form name the parent material by code.'
);
materialTestCheck(
    str_contains($tenderHtml, 'data-boq-autosave') && str_contains($tenderHtml, 'data-boq-pick=')
        && str_contains($tenderHtml, 'data-boq-picker') && str_contains($tenderHtml, 'id="boq-material-data"')
        && str_contains($tenderHtml, 'data-boq-search') && str_contains($tenderHtml, 'data-boq-create>')
        && !str_contains($tenderHtml, 'name="material['),
    'Tender page must open a searchable material picker per row and offer one-click parent creation, not a batch form.'
);
materialTestCheck(
    substr_count($tenderHtml, 'csrf_token') <= 20,
    'Tender page must not repeat a CSRF token per row: forms live outside the table.'
);
// 导入模板：多工作表，表名满足导入识别规则，列头与解析映射一致。
$templateResponse = $plugin->dispatch('tender.boq.template', []);
$templateWorkbookXml = materialTestXlsxPart($templateResponse, 'xl/workbook.xml');
$templateSheetXml = materialTestXlsxPart($templateResponse, 'xl/worksheets/sheet2.xml');
$templateBody = (string) ($templateResponse->data['body'] ?? '');
$templatePath = tempnam(sys_get_temp_dir(), 'boq-template-');
file_put_contents($templatePath, $templateBody);
$templateReader = new \ProjectO\Modules\MaterialManagement\TenderBoqXlsxReader($templatePath);
$templateSheets = $templateReader->sheetNames();
unset($templateReader);
@unlink($templatePath);
materialTestCheck(
    $templateResponse->type === 'download'
        && str_contains((string) ($templateResponse->data['filename'] ?? ''), '模板')
        && substr_count($templateWorkbookXml, '<sheet name=') === 6
        && in_array('装饰工程分部分项', $templateSheets, true)
        && in_array('填写说明', $templateSheets, true)
        && str_contains($templateSheetXml, '清单序号')
        && str_contains($templateSheetXml, '项目编码')
        && str_contains($templateSheetXml, '工作内容描述')
        && str_contains($templateSheetXml, '分组')
        && $boqService->disciplineForSheetName('装饰工程分部分项') === 'decor'
        && $boqService->disciplineForSheetName('电气工程分部分项') === 'elec',
    'The import template must ship one 分部分项 sheet per discipline with the exact parse headers.'
);

// 模板新增「分组」列后，导入必须真正写入 group_path：显式值优先，空单元格继承上一行。
$groupParsed = $boqService->parse(
    "清单序号\t项目编码\t项目名称\t工作内容描述\t计量单位\t数量\t综合单价\t分组\t备注\n"
    . "1\tZ011601001001\t砖砌体拆除\t\tm^2\t12.5\t86.50\t二层 / 拆除工程\t\n"
    . "2\tZ011602001001\t墙面抹灰\t\tm^2\t30\t25.00\t\t\n"
    . "3\tZ011603001001\t地面找平\t\tm^2\t8\t18.00\t三层/地面工程\t\n"
);
$groupItems = $groupParsed['items'];
materialTestCheck(
    count($groupItems) === 3
        && $groupItems[0]['group_path'] === '二层 / 拆除工程'
        && $groupItems[1]['group_path'] === '二层 / 拆除工程'
        && $groupItems[2]['group_path'] === '三层 / 地面工程',
    'The 分组 column must land in group_path and blank cells must inherit the previous group.'
);

// 主题约束：弹层样式必须走 token，暗黑模式下不允许出现写死的浅色底/边框。
$boqCss = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css');
$boqCssBlock = substr($boqCss, (int) strpos($boqCss, '.boq-pick {'));
materialTestCheck(
    str_contains($boqCssBlock, '.boq-picker-dialog')
        && str_contains($boqCssBlock, 'background: var(--surface-0)')
        && str_contains($boqCssBlock, 'background: var(--backdrop)')
        && preg_match('/#[0-9a-f]{3,8}\b/i', $boqCssBlock) === 0,
    'The BOQ picker styles must use theme tokens so dark mode stays legible.'
);

preg_match('#id="boq-material-data">(.*?)</script>#s', $tenderHtml, $pickerDataMatch);
$pickerData = json_decode((string) ($pickerDataMatch[1] ?? ''), true);
materialTestCheck(
    is_array($pickerData)
        && is_array($pickerData['parents'] ?? null)
        && is_array($pickerData['leaves'] ?? null)
        && array_reduce((array) ($pickerData['parents'] ?? []), static fn (bool $ok, array $row): bool => $ok && (int) $row[6] > 0, true)
        && array_reduce((array) ($pickerData['leaves'] ?? []), static fn (bool $ok, array $row): bool => $ok && (int) $row[6] === 0, true),
    'The picker data must split parent materials (with children) from leaf candidates for the child list.'
);

materialTestCheck(
    str_contains($tenderHtml, 'data-boq-edit-dialog')
        && str_contains($tenderHtml, 'data-boq-edit="' . $boqMatchedId . '"')
        && str_contains($tenderHtml, 'data-boq-row="' . $boqMatchedId . '"')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.js'), 'material.tender.boq.item'),
    'Every BOQ row must expose an edit button backed by the detail endpoint and a shared edit dialog.'
);

materialTestCheck(
    str_contains($tenderHtml, 'class="panel boq-manual-add"')
        && !preg_match('/class="panel boq-manual-add"[^>]*\bopen\b/', $tenderHtml)
        && str_contains($tenderHtml, 'boq-template-form')
        && str_contains($tenderHtml, '下载导入模板'),
    'The manual add form must start collapsed and the import panel must offer the template download.'
);

materialTestCheck(
    str_contains($tenderHtml, 'material-cell is-linked')
        && str_contains($tenderHtml, 'boq-linked-badge')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '.material-cell.is-linked'),
    'A linked BOQ row must render the green linked state and badge, with matching styles.'
);

materialTestCheck(
    str_contains($tenderHtml, '父材料关联进度'),
    'Tender page must show parent-material coverage.'
);
materialTestCheck(
    str_contains($tenderHtml, 'name="floor_id"'),
    'Tender page must let items carry a floor.'
);
materialTestCheck(
    !str_contains($tenderHtml, 'content_coefficient'),
    'Tender page must not expose a content coefficient: unit equality makes quantity identical.'
);

$navAreas = [
    'materials' => ['materials', '材料管理'],
    'quotations' => ['supply', '供应链管理'],
    'samples' => ['materials', '材料管理'],
    'tender-list' => ['projects', '项目管理'],
    'material-cost-summary' => ['estimates', '材料测算与汇总'],
    'demand-summary' => ['estimates', '材料测算与汇总'],
    'estimates' => ['estimates', '材料测算与汇总'],
];
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach ([
    'materials' => '材料管理',
    'quotations' => '材料报价',
    'samples' => '样品跟踪',
    'tender-list' => '招标清单',
    'material-cost-summary' => '材料成本汇总',
    'demand-summary' => '子材料数量汇总',
    'estimates' => '材料测算明细',
] as $page => $heading) {
    $_GET = ['page' => $page];
    http_response_code(200);
    ob_start();
    (new \ProjectO\Application($db))->run();
    $html = (string) ob_get_clean();
    materialTestCheck(
        http_response_code() === 200 && str_contains($html, $heading),
        "Application must render the {$page} page data without errors."
    );
    [$areaKey, $areaLabel] = $navAreas[$page];
    materialTestCheck(
        preg_match('/<nav class="module-nav" aria-label="[^"]*" data-nav-group="' . preg_quote($areaKey, '/') . '">/', $html) === 1
            && str_contains($html, '<span class="module-nav-area">' . $areaLabel . '</span>')
            && str_contains($html, 'href="?page=' . $page . '" aria-current="page"'),
        "顶栏导航必须只显示 {$page} 所属业务区（{$areaLabel}）并高亮当前页。"
    );
    if ($page === 'materials') {
        $navHtml = [];
        preg_match('/<nav class="module-nav".*?<\/nav>/s', $html, $navHtml);
        materialTestCheck(
            isset($navHtml[0])
                && str_contains($navHtml[0], 'href="?page=samples"')
                && !str_contains($navHtml[0], 'href="?page=quotations"')
                && !str_contains($navHtml[0], 'href="?page=estimates"'),
            'Material catalogue pages must show only their own business area in the top-bar navigation.'
        );
    }
    if ($page === 'materials') {
        materialTestCheck(
            str_contains($html, 'id="material-search"')
            && str_contains($html, 'id="material-category"')
            && str_contains($html, 'class="report-table"')
            && str_contains($html, 'data-dialog-open="material-edit-')
            && str_contains($html, 'id="material-export-form"')
            && str_contains($html, 'value="material.export"')
            && str_contains($html, 'id="material-category" name="category_id" form="material-export-form"'),
            'Materials page should render its report filters, table, edit dialog and category-aware Excel export.'
        );
    }
}

// Materials page redesign: persistent category rail + continuous entry
// workbench + async material save (same permissions/project scope as the form).
$materialWorkbenchHtml = renderMaterialTestView($plugin->dispatch('materials', []));
materialTestCheck(
    str_contains($materialWorkbenchHtml, 'id="material-rail"')
        && str_contains($materialWorkbenchHtml, 'data-rail-category=')
        && str_contains($materialWorkbenchHtml, 'data-material-workspace')
        && str_contains($materialWorkbenchHtml, 'data-material-add')
        && str_contains($materialWorkbenchHtml, 'data-entry-category')
        && str_contains($materialWorkbenchHtml, 'data-entry-code-next')
        && str_contains($materialWorkbenchHtml, 'data-material-entry-counter')
        && str_contains($materialWorkbenchHtml, 'data-entry-status')
        && str_contains($materialWorkbenchHtml, 'data-entry-recent')
        && str_contains($materialWorkbenchHtml, 'data-materials-body')
        && str_contains($materialWorkbenchHtml, 'data-material-dialogs')
        && str_contains($materialWorkbenchHtml, 'data-material-edit')
        && str_contains($materialWorkbenchHtml, 'id="material-unit-options"')
        && str_contains($materialWorkbenchHtml, '保存并继续'),
    'Materials page must render the category rail, continuous-entry workbench, refreshable table/dialog hosts and unit suggestions.'
);
preg_match_all('/\sid="([^"]+)"/', $materialWorkbenchHtml, $materialIdMatches);
materialTestCheck(
    count($materialIdMatches[1]) === count(array_unique($materialIdMatches[1])),
    'Materials page markup must not repeat element IDs.'
);
materialTestCheck(
    str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '.material-rail')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'), '.entry-context')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.js'), 'data-material-workspace'),
    'The shared assets must style and drive the materials category rail and entry workbench.'
);
$asyncMaterialResponse = $plugin->dispatch('material.save', [
    'async' => '1',
    'material_code' => 'DG-900',
    'material_name' => '连续录入测试灯',
    'unit' => '个',
    'category_id' => (string) $lightingCategoryId,
    'specifications' => '测试规格',
]);
$asyncMaterialJson = json_decode((string) ($asyncMaterialResponse->data['body'] ?? ''), true);
materialTestCheck(
    $asyncMaterialResponse->type === 'raw'
        && str_contains((string) ($asyncMaterialResponse->data['content_type'] ?? ''), 'application/json')
        && is_array($asyncMaterialJson)
        && ($asyncMaterialJson['ok'] ?? false) === true
        && (int) ($asyncMaterialJson['id'] ?? 0) > 0
        && (string) ($asyncMaterialJson['material']['material_code'] ?? '') === 'DG-900'
        && (string) ($asyncMaterialJson['material']['material_name'] ?? '') === '连续录入测试灯'
        && (int) ($asyncMaterialJson['material']['category_id'] ?? 0) === (int) $lightingCategoryId,
    'Async material save must return the saved record as JSON for the continuous-entry workbench.'
);
$asyncMaterialId = (int) $asyncMaterialJson['id'];
materialTestExpectStatus(
    fn () => $plugin->dispatch('material.save', [
        'async' => '1',
        'material_code' => 'DG-900',
        'material_name' => '编码冲突材料',
        'unit' => '个',
    ]),
    409,
    'Async material save must surface duplicate-code conflicts like a normal form post.'
);
materialTestExpectStatus(
    fn () => $plugin->dispatch('material.save', [
        'async' => '1',
        'material_name' => '',
        'unit' => '个',
    ]),
    422,
    'Async material save must validate required fields.'
);
materialTestExpectStatus(
    fn () => $plugin->dispatch('material.save', [
        'async' => '1',
        'material_name' => '跨项目分类材料',
        'unit' => '个',
        'category_id' => (string) $otherProjectCategoryId,
    ]),
    404,
    'Async material save must reject categories from another project.'
);
$materialEditPermissionRow = $db->query("SELECT permission_id FROM Permissions WHERE permission_name = 'edit_materials'")->fetch();
materialTestCheck(is_array($materialEditPermissionRow), 'The material edit permission must exist for the denial test.');
$db->exec('DELETE FROM Role_Permissions WHERE role_id = 1 AND permission_id = ' . (int) $materialEditPermissionRow['permission_id']);
materialTestExpectStatus(
    fn () => $plugin->dispatch('material.save', [
        'async' => '1',
        'material_name' => '无权限材料',
        'unit' => '个',
    ]),
    403,
    'Async material save must enforce the edit permission.'
);
$db->exec('INSERT INTO Role_Permissions (role_id, permission_id) VALUES (1, ' . (int) $materialEditPermissionRow['permission_id'] . ')');
$asyncMaterialAuditCount = (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'material.save'")->fetchColumn();
materialTestCheck($asyncMaterialAuditCount >= 1, 'Async material save must write the same audit entry as a form post.');
// Normal (non-async) save keeps redirecting; clean the async test record up so
// the export assertions below keep their expected row counts.
$normalMaterialResponse = $plugin->dispatch('material.save', [
    'material_code' => 'DG-901',
    'material_name' => '常规保存测试灯',
    'unit' => '个',
]);
materialTestCheck(
    $normalMaterialResponse->type === 'redirect' && $normalMaterialResponse->location === '?page=materials',
    'Non-async material save must keep the flash + redirect contract.'
);
$catalog->deleteMaterial(1, $asyncMaterialId);
$normalMaterialRow = $db->query("SELECT material_id FROM Materials WHERE material_code = 'DG-901'")->fetch();
materialTestCheck(is_array($normalMaterialRow), 'The normal-save test material must exist before cleanup.');
$catalog->deleteMaterial(1, (int) $normalMaterialRow['material_id']);

// Material catalogue Excel export: all rows, or only the category chosen in the
// list filter; the file name carries the project, category and date.
$allMaterialsExport = $plugin->dispatch('material.export', []);
materialTestCheck(
    $allMaterialsExport->type === 'download'
        && ($allMaterialsExport->data['content_type'] ?? '') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        && preg_match('/^Project One材料_全部_\d{8}\.xlsx$/u', (string) ($allMaterialsExport->data['filename'] ?? '')) === 1,
    'Material export without a category must download an all-category workbook named after the project and date.'
);
$allMaterialsSheet = materialTestXlsxSheet($allMaterialsExport);
materialTestCheck(
    str_contains($allMaterialsSheet, 'Project One材料清单')
        && str_contains($allMaterialsSheet, '导出范围: 全部材料')
        && str_contains($allMaterialsSheet, '序号')
        && str_contains($allMaterialsSheet, '材料代号')
        && str_contains($allMaterialsSheet, '材料名称')
        && str_contains($allMaterialsSheet, '单位')
        && str_contains($allMaterialsSheet, '分类')
        && str_contains($allMaterialsSheet, '规格')
        && str_contains($allMaterialsSheet, '详细说明')
        && str_contains($allMaterialsSheet, '地砖')
        && str_contains($allMaterialsSheet, '筒灯')
        && str_contains($allMaterialsSheet, '射灯')
        && str_contains($allMaterialsSheet, 'PVC 线管')
        && !str_contains($allMaterialsSheet, '项目二地砖')
        && str_contains($allMaterialsSheet, '<col min="3" max="3" width="28" customWidth="1"/>')
        && str_contains($allMaterialsSheet, '<col min="7" max="7" width="45" customWidth="1"/>')
        && substr_count($allMaterialsSheet, '<row r=') === 6 + 6,
    'The all-category export must contain every current-project material and no other project rows.'
);
$lightingExport = $plugin->dispatch('material.export', ['category_id' => (string) $lightingCategoryId]);
materialTestCheck(
    $lightingExport->type === 'download'
        && preg_match('/^Project One材料_灯具_\d{8}\.xlsx$/u', (string) ($lightingExport->data['filename'] ?? '')) === 1,
    'Selecting a category must put its name into the export file name.'
);
$lightingSheet = materialTestXlsxSheet($lightingExport);
materialTestCheck(
    str_contains($lightingSheet, '导出范围: 分类：灯具')
        && str_contains($lightingSheet, '筒灯')
        && str_contains($lightingSheet, '射灯')
        && !str_contains($lightingSheet, '地砖')
        && !str_contains($lightingSheet, 'PVC 线管')
        && substr_count($lightingSheet, '<row r=') === 2 + 6,
    'The category export must contain only the selected category materials.'
);
$registryMaterialExport = $registry->dispatch('POST', 'material.export', ['category_id' => (string) $lightingCategoryId]);
materialTestCheck(
    $registryMaterialExport instanceof PluginResponse && $registryMaterialExport->type === 'download',
    'Material export must be registered as a plugin route in its manifest.'
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('material.export', ['category_id' => (string) $otherProjectCategoryId]),
    404,
    'Material export must reject a category from another project.'
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('material.export', ['category_id' => 'abc']),
    422,
    'Material export must reject malformed category ids.'
);
unset($_SESSION['active_project_id']);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('material.export', []),
    409,
    'Material export must require an active project.'
);
$_SESSION['active_project_id'] = 1;
$db->exec(
    "DELETE FROM Role_Permissions
     WHERE permission_id = (SELECT permission_id FROM Permissions WHERE permission_name = 'view_materials')"
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('material.export', []),
    403,
    'Material export must require the view_materials permission.'
);
$db->exec(
    "INSERT INTO Role_Permissions (role_id, permission_id)
     SELECT 1, permission_id FROM Permissions WHERE permission_name = 'view_materials'"
);

// ---------------------------------------------------------------------------
// 父项编号族「CP-子项编码」与子件侧「归入父项」（2026-11-27）。
// 编号不承载层级：父项编码记录它由哪个子件建起，可自定义或留空；父子关系
// 仍只由 Material_Compositions 表达。建父 + 建首条边必须是一个事务。
// ---------------------------------------------------------------------------
$assemblyChildId = $catalog->saveMaterial(1, [
    'material_code' => 'BL-777',
    'material_name' => '归入测试超白玻璃',
    'unit' => 'm2',
]);
$assemblySuggestions = $catalog->assemblyCodeSuggestions(1, $catalog->materialData(1)['materials']);
materialTestCheck(
    (string) ($assemblySuggestions[$assemblyChildId] ?? '') === 'CP-BL-777',
    'An assembly code suggestion must be CP- plus the originating child material code.'
);
$assemblyCodelessChildId = $catalog->saveMaterial(1, [
    'material_name' => '归入测试无码玻璃',
    'unit' => 'm2',
]);
$assemblySuggestionsWithCodeless = $catalog->assemblyCodeSuggestions(1, $catalog->materialData(1)['materials']);
materialTestCheck(
    preg_match('/^CP-\d{3}$/', (string) ($assemblySuggestionsWithCodeless[$assemblyCodelessChildId] ?? '')) === 1
        && (string) ($assemblySuggestionsWithCodeless[$assemblyCodelessChildId] ?? '') !== 'CP-BL-777',
    'A child without a code must fall back to a project-unique CP- sequence number.'
);
$assemblyCreated = $catalog->createParentWithChild(1, [
    'child_material_id' => (string) $assemblyChildId,
    'material_name' => '归入测试玻璃门',
    'unit' => '樘',
    'material_code' => 'CP-BL-777',
    'quantity' => '3.90',
]);
$assemblyParentId = (int) ($assemblyCreated['parent_material_id'] ?? 0);
$assemblyCompositionId = (int) ($assemblyCreated['composition_id'] ?? 0);
$assemblyParentRow = null;
foreach ($catalog->materialData(1)['materials'] as $assemblyRow) {
    if ((int) $assemblyRow['material_id'] === $assemblyParentId) {
        $assemblyParentRow = $assemblyRow;
    }
}
materialTestCheck(
    $assemblyParentId > 0
        && $assemblyCompositionId > 0
        && $assemblyParentRow !== null
        && (int) $assemblyParentRow['child_count'] === 1
        && (string) $assemblyParentRow['sample_required'] === 'exempt'
        && abs((float) $db->query("SELECT quantity FROM Material_Compositions WHERE composition_id = {$assemblyCompositionId}")->fetchColumn() - 3.9) < 0.0001
        && (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$assemblyChildId}")->fetchColumn() === 'required',
    'Creating a parent from a child must persist both rows, flip the parent to exempt and keep the child requirement.'
);
$assemblyChildParentCount = 0;
foreach ($catalog->materialData(1)['materials'] as $assemblyRow) {
    if ((int) $assemblyRow['material_id'] === $assemblyChildId) {
        $assemblyChildParentCount = (int) $assemblyRow['parent_count'];
    }
}
materialTestCheck(
    $assemblyChildParentCount === 1,
    'The child catalogue row must report that one parent now references it.'
);
// 失败必须整体回滚：编码冲突时不能留下孤儿父项或半条组成边。
$assemblyMaterialCountBefore = (int) $db->query('SELECT COUNT(*) FROM Materials WHERE project_id = 1')->fetchColumn();
$assemblyEdgeCountBefore = (int) $db->query('SELECT COUNT(*) FROM Material_Compositions WHERE project_id = 1')->fetchColumn();
materialTestExpectStatus(
    fn () => $catalog->createParentWithChild(1, [
        'child_material_id' => (string) $assemblyChildId,
        'material_name' => '归入测试冲突父项',
        'unit' => '樘',
        'material_code' => 'CP-BL-777',
        'quantity' => '1',
    ]),
    409,
    'A duplicate assembly code must be rejected with 409.'
);
materialTestCheck(
    (int) $db->query('SELECT COUNT(*) FROM Materials WHERE project_id = 1')->fetchColumn() === $assemblyMaterialCountBefore
        && (int) $db->query('SELECT COUNT(*) FROM Material_Compositions WHERE project_id = 1')->fetchColumn() === $assemblyEdgeCountBefore,
    'A rejected create-parent request must roll back the parent row and its edge (no orphan).'
);
materialTestExpectStatus(
    fn () => $catalog->createParentWithChild(1, [
        'child_material_id' => (string) $assemblyChildId,
        'material_name' => '归入测试玻璃门',
        'unit' => '樘',
        'material_code' => 'CP-BL-777-B',
        'quantity' => '1',
    ]),
    409,
    'A duplicate parent name must be rejected instead of silently creating a twin.'
);
$assemblyMaterialCountAfterName = (int) $db->query('SELECT COUNT(*) FROM Materials WHERE project_id = 1')->fetchColumn();
materialTestCheck(
    $assemblyMaterialCountAfterName === $assemblyMaterialCountBefore,
    'A duplicate parent name must not create a second material row.'
);
// 子件本身已有子项 → 单层规则拒绝；父项行必须回滚。
materialTestExpectStatus(
    fn () => $catalog->createParentWithChild(1, [
        'child_material_id' => (string) $materialId,
        'material_name' => '非法嵌套父项',
        'unit' => '樘',
        'quantity' => '1',
    ]),
    422,
    'A material that already has children must not be attached upward (single level).'
);
materialTestCheck(
    (int) $db->query('SELECT COUNT(*) FROM Materials WHERE project_id = 1')->fetchColumn() === $assemblyMaterialCountBefore,
    'A single-level rejection must roll back the just-inserted parent row.'
);
materialTestExpectStatus(
    fn () => $catalog->createParentWithChild(1, [
        'child_material_id' => (string) $assemblyChildId,
        'material_name' => '归入测试缺系数父项',
        'unit' => '樘',
        'material_code' => '',
        'quantity' => '',
    ]),
    422,
    'Creating a parent without a quantity coefficient must be rejected.'
);
// 路由与异步 JSON：新父项 + 首条组成边 + 子件父项计数一起返回。
$assemblyAsyncChildId = $catalog->saveMaterial(1, [
    'material_code' => 'BL-888',
    'material_name' => '归入测试异步玻璃',
    'unit' => 'm2',
]);
$assemblyRouteResponse = $registry->dispatch('POST', 'material.parent.createWithChild', [
    'async' => '1',
    'child_material_id' => (string) $assemblyAsyncChildId,
    'material_name' => '归入测试异步玻璃门',
    'unit' => '樘',
    'material_code' => 'CP-BL-888',
    'quantity' => '2.50',
]);
$assemblyRouteJson = json_decode((string) ($assemblyRouteResponse->data['body'] ?? ''), true);
materialTestCheck(
    $assemblyRouteResponse instanceof PluginResponse
        && $assemblyRouteResponse->type === 'raw'
        && str_contains((string) ($assemblyRouteResponse->data['content_type'] ?? ''), 'application/json')
        && is_array($assemblyRouteJson)
        && ($assemblyRouteJson['ok'] ?? false) === true
        && (int) ($assemblyRouteJson['created_parent_material_id'] ?? 0) > 0
        && (int) ($assemblyRouteJson['composition']['child_material_id'] ?? 0) === $assemblyAsyncChildId
        && (int) ($assemblyRouteJson['parent']['child_count'] ?? 0) === 1
        && (int) ($assemblyRouteJson['child']['parent_count'] ?? 0) === 1
        && (string) ($assemblyRouteJson['parent']['sample_required'] ?? '') === 'exempt',
    'The create-parent route must answer asynchronously with the new edge, the parent state and the child parent count.'
);
$assemblySyncResponse = $plugin->dispatch('material.parent.createWithChild', [
    'child_material_id' => (string) $assemblyCodelessChildId,
    'material_name' => '归入测试无码玻璃门',
    'unit' => '樘',
    'material_code' => '',
    'quantity' => '1',
]);
materialTestCheck(
    $assemblySyncResponse->type === 'redirect' && $assemblySyncResponse->location === '?page=materials',
    'Without the async flag the create-parent form must still fall back to the list redirect.'
);
$assemblyAuditCount = (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'material.parent.create'")->fetchColumn();
materialTestCheck(
    $assemblyAuditCount >= 1,
    'Create-parent must write the same audit entry as a normal form post.'
);
// 页面：父行组件数可点开组成区；子件行给出被引用父项数；弹窗带归入父项区。
$assemblyHtml = renderMaterialTestView($plugin->dispatch('materials', []));
materialTestCheck(
    str_contains($assemblyHtml, 'data-assembly-section')
        && str_contains($assemblyHtml, 'data-assembly-create')
        && str_contains($assemblyHtml, 'data-assembly-attach')
        && str_contains($assemblyHtml, 'value="material.parent.createWithChild"')
        && str_contains($assemblyHtml, '被 1 个父项引用')
        && str_contains($assemblyHtml, '1 个组成子件')
        && str_contains($assemblyHtml, 'data-focus-composition')
        && str_contains($assemblyHtml, 'CP-BL-777-2'),
    'The materials page must expose the bottom-up entry, CP- child-code suggestions (with collision suffix) and parent/child counts.'
);

$db->exec(
    "DELETE FROM Role_Permissions
     WHERE permission_id = (SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_quotations')"
);
$sampleWithoutCommercialPermission = $plugin->dispatch('samples', []);
$linkedSampleWithoutCommercialDetails = array_values(array_filter(
    $sampleWithoutCommercialPermission->data['samples'],
    static fn (array $sample): bool => (int) $sample['sample_id'] === $linkedSampleId
));
materialTestCheck(
    $sampleWithoutCommercialPermission->type === 'view'
        && $sampleWithoutCommercialPermission->data['choices']['quotations'] === []
        && $sampleWithoutCommercialPermission->data['canViewQuotations'] === false
        && count($linkedSampleWithoutCommercialDetails) === 1
        && $linkedSampleWithoutCommercialDetails[0]['purchase_unit_price'] === null
        && !str_contains(renderMaterialTestView($sampleWithoutCommercialPermission), '商业报价：'),
    'Sample tracking should remain available without exposing commercial quotation data.'
);
$technicalCoverage = $sampleWithoutCommercialPermission->data['coverage'] ?? null;
materialTestCheck(
    is_array($technicalCoverage)
        && count($technicalCoverage) === count($sampleWithoutCommercialPermission->data['choices']['materials'])
        && !array_key_exists('purchase_unit_price', $technicalCoverage[0])
        && !array_key_exists('quotation_id', $technicalCoverage[0]),
    'Sample coverage must stay available to technical users without exposing commercial quotation fields.'
);

$privacySheetXml = materialTestXlsxSheet($plugin->dispatch('sample.export', []));
materialTestCheck(
    !str_contains($privacySheetXml, '报价单价')
        && !str_contains($privacySheetXml, '报价日期')
        && !str_contains($privacySheetXml, '品牌')
        && !str_contains($privacySheetXml, 'CNY')
        && !str_contains($privacySheetXml, 'EEU'),
    'Sample export must omit commercial quotation columns without quotation permissions.'
);
$fakePngBytes = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    true
);
$drawingWorkbook = XlsxWorkbook::build('样品信息追踪表', ['材料代号', '样品图片'], [['M-001', '']], [
    'title' => '📦 EEU材料样品信息追踪表（测试项目）',
    'meta' => ['导出时间: 2026-01-01 00:00:00', '记录总数: 1'],
    'images' => [[
        'row' => 6,
        'column' => 1,
        'bytes' => (string) $fakePngBytes,
        'extension' => 'png',
        'hyperlink' => 'https://example.com/sample.png?a=1&b=2',
    ]],
    'fixedWidths' => [1 => 15.0],
]);
$drawingPath = (string) tempnam(sys_get_temp_dir(), 'material-drawing-');
file_put_contents($drawingPath, (string) $drawingWorkbook);
$drawingZip = new ZipArchive();
$drawingOpened = $drawingZip->open($drawingPath) === true;
materialTestCheck(
    $drawingOpened
        && $drawingZip->locateName('xl/drawings/drawing1.xml') !== false
        && $drawingZip->locateName('xl/media/image1.png') !== false
        && $drawingZip->locateName('xl/worksheets/_rels/sheet1.xml.rels') !== false,
    'Sample export should embed sample images as drawing parts.'
);
$drawingXml = (string) $drawingZip->getFromName('xl/drawings/drawing1.xml');
$drawingRels = (string) $drawingZip->getFromName('xl/drawings/_rels/drawing1.xml.rels');
$drawingContentTypes = (string) $drawingZip->getFromName('[Content_Types].xml');
$drawingSheetXml = (string) $drawingZip->getFromName('xl/worksheets/sheet1.xml');
$drawingZip->close();
@unlink($drawingPath);
materialTestCheck(
    str_contains($drawingXml, '<xdr:twoCellAnchor editAs="oneCell">')
        && str_contains($drawingXml, 'r:embed="rIdM0"')
        && str_contains($drawingRels, 'Target="../media/image1.png"')
        && str_contains($drawingRels, 'Target="https://example.com/sample.png?a=1&amp;b=2"')
        && str_contains($drawingContentTypes, 'Extension="png" ContentType="image/png"')
        && str_contains($drawingSheetXml, '<drawing r:id="rId1"/>')
        && str_contains($drawingSheetXml, '<mergeCell ref="A1:B1"/>'),
    'Embedded sample images must anchor inside their cell, link to the source, and register their media type.'
);
$fakeImageStorage = new class implements ObjectStorageInterface {
    public function isConfigured(): bool
    {
        return true;
    }

    public function upload(string $objectKey, string $filePath, string $contentType): void
    {
    }

    public function signedReadUrl(string $objectKey, string $contentType): string
    {
        return 'https://signed.example.test/' . $objectKey;
    }

    public function read(string $objectKey): string
    {
        return '';
    }

    public function delete(string $objectKey): void
    {
    }
};
$imageStoragePlugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management', $fakeImageStorage)
);
$db->exec(
    "INSERT INTO Material_Sample_Images (sample_id, project_id, object_key, original_name, content_type, file_size, uploaded_by)
     VALUES ({$linkedSampleId}, 1, 'samples/1/{$linkedSampleId}/photo.png', 'photo.png', 'image/png', 2048, 1)"
);
$sampleImagesPage = $imageStoragePlugin->dispatch('samples', []);
$sampleImagesHtml = renderMaterialTestView($sampleImagesPage);
materialTestCheck(
    str_contains($sampleImagesHtml, 'data-dialog-open="sample-images-' . $linkedSampleId . '"')
        && str_contains($sampleImagesHtml, 'id="sample-images-' . $linkedSampleId . '"')
        && str_contains($sampleImagesHtml, '样品图片 · 地砖')
        && str_contains($sampleImagesHtml, '样品信息')
        && str_contains($sampleImagesHtml, 'page=sample-image'),
    'Sample thumbnails should open a detail dialog with the image and sample information below it.'
);

$unquotedPost = $plugin->dispatch('sample.save', [
    'material_id' => (string) $materialId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location' => 'building:' . $buildingId,
]);
materialTestCheck(
    $unquotedPost->type === 'redirect',
    'A user without quotation access should be able to register an unquoted sample.'
);
$quotationWriteDenied = false;
try {
    $plugin->dispatch('sample.save', [
        'material_id' => (string) $materialId,
        'supplier_id' => (string) $supplierId,
        'quotation_id' => (string) $quoteId,
        'sample_quantity' => '1',
        'location' => 'building:' . $buildingId,
    ]);
} catch (HttpException $exception) {
    $quotationWriteDenied = $exception->statusCode === 403;
}
materialTestCheck($quotationWriteDenied, 'Quotation association must require commercial quotation permissions.');
$quotationPermissionId = (int) $db->query(
    "SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_quotations'"
)->fetchColumn();
$rolePermissionInsert->execute(['permission_id' => $quotationPermissionId]);

$migrationKeys = array_keys($registry->migrations());
$spaceMigrationPosition = array_search('project.foundation/202611010004_project_spaces.sql', $migrationKeys, true);
$archiveMigrationPosition = array_search('project.foundation/202611010006_project_archiving.sql', $migrationKeys, true);
$materialMigrationPosition = array_search('material.management/202611010005_material_management.sql', $migrationKeys, true);
$sampleDecouplingMigrationPosition = array_search(
    'material.management/202611040001_decouple_samples_from_quotations.sql',
    $migrationKeys,
    true
);
$projectMaterialsAndTendersMigrationPosition = array_search(
    'material.management/202611050001_project_materials_and_tenders.sql',
    $migrationKeys,
    true
);
$tenderCurrencyDefaultMigrationPosition = array_search(
    'material.management/202611050002_tender_currency_default_cny.sql',
    $migrationKeys,
    true
);
materialTestCheck(
    $spaceMigrationPosition !== false && $archiveMigrationPosition !== false
        && $materialMigrationPosition !== false
        && $sampleDecouplingMigrationPosition !== false
        && $projectMaterialsAndTendersMigrationPosition !== false
        && $tenderCurrencyDefaultMigrationPosition !== false
        && $projectMaterialsAndTendersMigrationPosition > $sampleDecouplingMigrationPosition
        && $tenderCurrencyDefaultMigrationPosition > $projectMaterialsAndTendersMigrationPosition
        && $spaceMigrationPosition < $archiveMigrationPosition
        && $archiveMigrationPosition < $materialMigrationPosition
        && $materialMigrationPosition < $sampleDecouplingMigrationPosition,
    'Plugin migrations must follow declared dependencies.'
);

materialTestCheck(
    \ProjectO\CurrencyCatalog::supports('cny')
        && \ProjectO\CurrencyCatalog::supports('ETB')
        && !\ProjectO\CurrencyCatalog::supports('ZZZ')
        && count(\ProjectO\CurrencyCatalog::options()) === 181
        && \ProjectO\CurrencyCatalog::options()['CNY'] === 'CNY - 人民币',
    'Currency choices must use the ISO 4217 catalog and include the CNY label.'
);

$previousStorageAdapter = getenv('APP_OBJECT_STORAGE_ADAPTER');
putenv('APP_OBJECT_STORAGE_ADAPTER');
materialTestCheck(StorageFactory::fromEnvironment() === null, 'Object storage must remain optional when no adapter is configured.');
putenv('APP_OBJECT_STORAGE_ADAPTER=ProjectO\\Storage\\R2ObjectStorage');
$storageAdapter = StorageFactory::fromEnvironment();
materialTestCheck(
    $storageAdapter instanceof ObjectStorageInterface,
    'Configured storage adapters must implement the core object-storage interface.'
);
if ($previousStorageAdapter === false) {
    putenv('APP_OBJECT_STORAGE_ADAPTER');
} else {
    putenv('APP_OBJECT_STORAGE_ADAPTER=' . $previousStorageAdapter);
}

// Shared image storage is configured in the document module settings; sample
// tracking only consumes it and links there instead of hosting its own form.
$unconfiguredPlugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management')
);
$unconfiguredHtml = renderMaterialTestView($unconfiguredPlugin->dispatch('samples', []));
materialTestCheck(
    str_contains($unconfiguredHtml, '?page=document-settings')
        && !str_contains($unconfiguredHtml, 'sample-storage-config'),
    'Sample tracking must link to the document settings instead of hosting storage configuration.'
);
putenv('APP_R2_ACCOUNT_ID');
putenv('APP_R2_BUCKET');
putenv('APP_R2_ACCESS_KEY_ID');
putenv('APP_R2_SECRET_ACCESS_KEY');
$storageSettings = new CloudStorageSettings($db);
$storageSettings->save([
    'enabled' => '1',
    'account_id' => 'd8f4d2fa4b3c4d5e8f9012345678abcd',
    'bucket' => 'project-o-samples',
    'access_key_id' => 'r2-access-key-id-example',
    'secret_access_key' => 'r2-secret-access-key-example',
]);
$projectMaterials->addImage(
    1,
    $linkedSampleId,
    1,
    'samples/1/' . $linkedSampleId . '/storage-test.png',
    'storage-test.png',
    'image/png',
    456
);
$storagePlugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management')
);
$storageHtml = renderMaterialTestView($storagePlugin->dispatch('samples', []));
if (class_exists(\Aws\S3\S3Client::class)) {
    materialTestCheck(
        str_contains($storageHtml, 'class="thumb"')
            && str_contains($storageHtml, 'page=sample-image')
            && !str_contains($storageHtml, 'r2.cloudflarestorage.com'),
        'Sample thumbnails must be served through the application instead of direct bucket URLs.'
    );
}
$db->exec("DELETE FROM System_Settings WHERE setting_key LIKE 'cloud_storage.%'");

// Sample thumbnails and fixed-height Excel images (legacy export layout).
$thumbPng = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    true
);
$thumbFile = tempnam(sys_get_temp_dir(), 'sample-thumb-');
materialTestCheck($thumbFile !== false && is_string($thumbPng), 'The thumbnail fixture should be created.');
file_put_contents((string) $thumbFile, (string) $thumbPng);
MaterialTestImageStorage::$fileUrl = 'file://' . $thumbFile;
$fakeImageStorage = new MaterialTestImageStorage();
$imagePlugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management', $fakeImageStorage)
);
$thumbImageId = $projectMaterials->addImage(
    1,
    $linkedSampleId,
    1,
    'samples/1/' . $linkedSampleId . '/thumb.png',
    'thumb.png',
    'image/png',
    68
);
$thumbHtml = renderMaterialTestView($imagePlugin->dispatch('samples', []));
materialTestCheck(
    str_contains($thumbHtml, 'class="thumb"')
        && str_contains($thumbHtml, 'page=sample-image&amp;sample_id=' . $linkedSampleId . '&amp;image_id=' . $thumbImageId),
    'The sample list must render image thumbnails served by the application.'
);
$imageResponse = $imagePlugin->dispatch('sample.image.view', [
    'sample_id' => (string) $linkedSampleId,
    'image_id' => (string) $thumbImageId,
]);
materialTestCheck(
    $imageResponse->type === 'inline'
        && ($imageResponse->data['content_type'] ?? '') === 'image/png'
        && ($imageResponse->data['body'] ?? '') === $thumbPng
        && str_contains(
            (string) ($imageResponse->data['filename'] ?? ''),
            '样品图片-' . $linkedSampleId . '-' . $thumbImageId . '.png'
        ),
    'Sample images must be streamed inline with a sequential file name.'
);
$db->exec(
    "DELETE FROM Role_Permissions
     WHERE permission_id = (SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_samples')"
);
materialTestExpectStatus(
    static fn () => $imagePlugin->dispatch('sample.image.view', [
        'sample_id' => (string) $linkedSampleId,
        'image_id' => (string) $thumbImageId,
    ]),
    403,
    'Sample image delivery must enforce the sample view permission.'
);
$rolePermissionInsert->execute([
    'permission_id' => (int) $db->query(
        "SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_samples'"
    )->fetchColumn(),
]);
$_SESSION['active_project_id'] = 2;
materialTestExpectStatus(
    static fn () => $imagePlugin->dispatch('sample.image.view', [
        'sample_id' => (string) $linkedSampleId,
        'image_id' => (string) $thumbImageId,
    ]),
    404,
    'Sample images must not cross project boundaries.'
);
$_SESSION['active_project_id'] = 1;
materialTestExpectStatus(
    static fn () => $imagePlugin->dispatch('sample.image.view', [
        'sample_id' => (string) $linkedSampleId,
        'image_id' => '999999',
    ]),
    404,
    'Unknown sample image ids must be rejected.'
);
$unconfiguredImagePlugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management')
);
materialTestExpectStatus(
    static fn () => $unconfiguredImagePlugin->dispatch('sample.image.view', [
        'sample_id' => (string) $linkedSampleId,
        'image_id' => (string) $thumbImageId,
    ]),
    503,
    'Sample image delivery must fail clearly when storage is unconfigured.'
);
$previousViewAdapter = getenv('APP_OBJECT_STORAGE_ADAPTER');
putenv('APP_OBJECT_STORAGE_ADAPTER=MaterialTestImageStorage');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [
    'page' => 'sample-image',
    'sample_id' => (string) $linkedSampleId,
    'image_id' => (string) $thumbImageId,
];
ob_start();
(new \ProjectO\Application($db))->run();
$inlineBody = (string) ob_get_clean();
materialTestCheck(
    http_response_code() === 200 && $inlineBody === $thumbPng,
    'The application must stream sample images inline through its image route.'
);
if ($previousViewAdapter === false) {
    putenv('APP_OBJECT_STORAGE_ADAPTER');
} else {
    putenv('APP_OBJECT_STORAGE_ADAPTER=' . $previousViewAdapter);
}
$_GET = [];
$thumbExport = $imagePlugin->dispatch('sample.export', []);
$thumbExportBody = $thumbExport->data['body'] ?? null;
materialTestCheck(
    $thumbExport->type === 'download' && is_string($thumbExportBody),
    'The sample export with images should return an xlsx download.'
);
$thumbExportPath = tempnam(sys_get_temp_dir(), 'sample-export-');
materialTestCheck($thumbExportPath !== false, 'The export fixture path should be created.');
file_put_contents((string) $thumbExportPath, (string) $thumbExportBody);
$thumbZip = new ZipArchive();
materialTestCheck(
    $thumbZip->open((string) $thumbExportPath) === true,
    'The image export should be a readable zip package.'
);
$thumbDrawing = (string) $thumbZip->getFromName('xl/drawings/drawing1.xml');
$thumbSheet = (string) $thumbZip->getFromName('xl/worksheets/sheet1.xml');
$thumbRels = (string) $thumbZip->getFromName('xl/drawings/_rels/drawing1.xml.rels');
$thumbMedia = $thumbZip->locateName('xl/media/image1.png') !== false;
$thumbZip->close();
@unlink((string) $thumbExportPath);
materialTestCheck(
    $thumbMedia
        && str_contains($thumbDrawing, 'cy="714375"')
        && str_contains($thumbSheet, 'ht="85"')
        && str_contains($thumbRels, 'page=sample-image'),
    'Exported sample images must embed at the legacy fixed height and link to the image route.'
);
@unlink((string) $thumbFile);

unset($_SESSION['active_project_id']);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('samples', []),
    409,
    'Sample pages must require a current project.'
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('sample.export', []),
    409,
    'Sample export must require a current project.'
);
$_SESSION['active_project_id'] = 1;
$db->exec(
    "DELETE FROM Role_Permissions
     WHERE permission_id = (SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_samples')"
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('samples', []),
    403,
    'Sample pages must enforce server-side feature permissions.'
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('sample.export', []),
    403,
    'Sample export must enforce server-side feature permissions.'
);

// Estimate record export: columns, search parity, permissions, route, audit.
// Regression: XlsxFormula must autoload standalone from its own PSR-4 file.
// The web export references it before XlsxWorkbook is loaded, so a class
// defined inside XlsxWorkbook.php would fatal there while this suite (which
// loads XlsxWorkbook first) stayed green.
$estimateAutoloadProbe = shell_exec(
    escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
        'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
        . ' echo class_exists(ProjectO\Export\XlsxFormula::class) ? "ok" : "missing";'
    )
);
materialTestCheck(
    trim((string) $estimateAutoloadProbe) === 'ok',
    'XlsxFormula must autoload standalone for the web export path.'
);
// 测算明细导出的汇总行备注也照损耗率写：给地砖→墙砖这条边记 5% 损耗，
// 另有筒灯→墙砖（个 → m2）没填损耗，于是 FL-001 记「含损耗 5%」、DG-001 记「不含损耗」。
$db->exec("UPDATE Material_Compositions SET loss_rate = 0.0500 WHERE parent_material_id = " . (int) $materialId . " AND child_material_id = " . (int) $secondMaterialId);
$estimateExport = $plugin->dispatch('estimate.export', []);materialTestCheck(
    $estimateExport->type === 'download'
        && ($estimateExport->data['content_type'] ?? '') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        && preg_match('/^材料测算明细_Project One_\d{8}_\d+\.xlsx$/u', (string) ($estimateExport->data['filename'] ?? '')) === 1,
    'Estimate export should download an .xlsx named 材料测算明细_项目名_日期_当天序号.'
);
$estimateExportSheet = materialTestXlsxSheet($estimateExport);
$estimateRowCount = count($projectMaterials->estimateData(1));
$estimateExportRecords = $projectMaterials->estimateData(1);
$estimateCodeCount = count(array_unique(array_map(
    static fn (array $record): string => trim((string) ($record['material_code'] ?? '')) === '' ? '-' : trim((string) $record['material_code']),
    $estimateExportRecords
)));
$estimateSummaryRowCount = $estimateRowCount > 0 ? $estimateCodeCount + 1 : 0;
materialTestCheck(
    str_contains($estimateExportSheet, '位置空间')
        && str_contains($estimateExportSheet, '材料编号')
        && str_contains($estimateExportSheet, '规格')
        && str_contains($estimateExportSheet, '600×600')
        && str_contains($estimateExportSheet, '9W 暖光')
        && str_contains($estimateExportSheet, '测算数量')
        && str_contains($estimateExportSheet, 'A栋已更新 · 1F · 首层')
        && str_contains($estimateExportSheet, '12.3456')
        && str_contains($estimateExportSheet, '备注')
        && str_contains($estimateExportSheet, '首层试算')
        && str_contains($estimateExportSheet, '记录总数: ' . $estimateRowCount)
        && substr_count($estimateExportSheet, '<row r=') === $estimateRowCount + 6 + $estimateSummaryRowCount,
    'Estimate export must contain location space, material code, specification, quantity and remarks for every record.'
);
// Per-code summary rows reuse the detail columns (no block title or second
// header): DG-001 appears on two estimate records (3.5 + 2), FL-001 on one
// (12.3456). Records list newest first, so the DG-001 detail rows are F7:F8
// and FL-001 sits on F9. The total quantity must be an Excel SUM formula over
// that code's detail rows, and the remarks column must state the 损耗率 that the
// parent's BOM edges actually carry: 地砖 records 5% so FL-001 says 含损耗 5%;
// 筒灯 records none so DG-001 says 不含损耗.
materialTestCheck(
    !str_contains($estimateExportSheet, '同编号材料汇总')
        && !str_contains($estimateExportSheet, '总数量')
        && !str_contains($estimateExportSheet, '记录条数')
        && substr_count($estimateExportSheet, '>不含损耗<') === 1
        && substr_count($estimateExportSheet, '>含损耗 5%<') === 1
        && substr_count($estimateExportSheet, '>含换算') === 0
        && substr_count($estimateExportSheet, '>汇总<') === $estimateCodeCount,
    'Estimate export must append one untitled summary row per code, reading the BOM 损耗率.'
);
$estimateSummaryDgRow = '';
$estimateSummaryFlRow = '';
foreach (explode('<row ', $estimateExportSheet) as $estimateExportRowChunk) {
    if (str_contains($estimateExportRowChunk, '>DG-001<') && str_contains($estimateExportRowChunk, '不含损耗')) {
        $estimateSummaryDgRow = $estimateExportRowChunk;
    }
    if (str_contains($estimateExportRowChunk, '>FL-001<') && str_contains($estimateExportRowChunk, '含损耗')) {
        $estimateSummaryFlRow = $estimateExportRowChunk;
    }
}
materialTestCheck(
    str_contains($estimateSummaryDgRow, '不含损耗')
        && str_contains($estimateSummaryFlRow, '含损耗 5%'),
    'Estimate summary remarks must follow each parent material\'s own 损耗率.'
);
materialTestCheck(
    str_contains($estimateSummaryDgRow, '<f>SUM(F7:F8)</f>')
        && str_contains($estimateSummaryDgRow, '<v>5.5</v>')
        && str_contains($estimateSummaryDgRow, '>9W 暖光<')
        && str_contains($estimateSummaryDgRow, '>个<')
        && preg_match('/<c r="B\d+"[^>]*t="inlineStr"><is><t[^>]*>汇总<\/t>/', $estimateSummaryDgRow) === 1
        && str_contains($estimateSummaryFlRow, '<f>SUM(F9)</f>')
        && str_contains($estimateSummaryFlRow, '<v>12.3456</v>')
        && str_contains($estimateSummaryFlRow, '>600×600<')
        && str_contains($estimateSummaryFlRow, '>m2<')
        && preg_match('/<c r="B\d+"[^>]*t="inlineStr"><is><t[^>]*>汇总<\/t>/', $estimateSummaryFlRow) === 1,
    'Estimate summary rows must compute the per-code total with a SUM formula and mirror the detail columns.'
);
// Summary rows carry a light highlight background so they stand out from the
// detail rows; the highlight must cover the whole row (including the formula
// cell) and must not leak onto detail or spacer rows.
$estimateStylesXml = materialTestXlsxPart($estimateExport, 'xl/styles.xml');
materialTestCheck(
    str_contains($estimateStylesXml, 'FFF4F1E8')
        && preg_match('/<xf[^>]*fillId="3"[^>]*borderId="1"/', $estimateStylesXml) === 1,
    'Estimate export styles must define the light summary highlight fill.'
);
materialTestCheck(
    preg_match_all('/s="4"/', $estimateSummaryDgRow) === 8
        && preg_match_all('/s="4"/', $estimateSummaryFlRow) === 8
        && str_contains($estimateSummaryDgRow, '<c r="F11" s="4"><f>SUM(F7:F8)</f>')
        && substr_count($estimateExportSheet, 's="4"') === $estimateCodeCount * 8,
    'Estimate summary rows must use the highlight style on every cell while detail rows keep the plain style.'
);
materialTestCheck(
    str_contains($estimateExportSheet, '<col min="2" max="2" width="30"')
        && str_contains($estimateExportSheet, '<col min="5" max="5" width="32"'),
    'Estimate export must keep the narrowed location column and the widened specification column.'
);
$estimateSearchExport = $plugin->dispatch('estimate.export', ['search' => '灯具']);
$estimateSearchSheet = materialTestXlsxSheet($estimateSearchExport);
materialTestCheck(
    preg_match('/^灯具_材料测算明细_Project One_\d{8}_\d+\.xlsx$/u', (string) ($estimateSearchExport->data['filename'] ?? '')) === 1,
    'Estimate export file name must start with the page filter keyword when one is submitted.'
);
materialTestCheck(
    str_contains($estimateSearchSheet, 'DG-001')
        && str_contains($estimateSearchSheet, '筒灯')
        && str_contains($estimateSearchSheet, '9W 暖光')
        && !str_contains($estimateSearchSheet, 'FL-001')
        && !str_contains($estimateSearchSheet, '地砖')
        && str_contains($estimateSearchSheet, '导出范围: 搜索「灯具」匹配的测算记录')
        && str_contains($estimateSearchSheet, '>不含损耗<')
        && str_contains($estimateSearchSheet, '>汇总<')
        && substr_count($estimateSearchSheet, 's="4"') === 8
        && str_contains($estimateSearchSheet, '<f>SUM(F7:F8)</f>')
        && str_contains($estimateSearchSheet, '记录总数: 2')
        && str_contains($estimateSearchSheet, '<v>5.5</v>'),
    'Estimate export must follow the page search keyword and report the filtered scope.'
);
// 复原损耗，后续断言回到 0 损耗的基线。
$db->exec("UPDATE Material_Compositions SET loss_rate = 0.0000 WHERE parent_material_id = " . (int) $materialId . " AND child_material_id = " . (int) $secondMaterialId);
$estimateCaseExport = $plugin->dispatch('estimate.export', ['search' => '  灯具  ']);
materialTestCheck(
    materialTestXlsxSheet($estimateCaseExport) === $estimateSearchSheet,
    'Estimate export search must normalise whitespace/case exactly like the page filter.'
);
$estimateNoMatchExport = $plugin->dispatch('estimate.export', ['search' => '不存在的关键词xyz']);
materialTestCheck(
    substr_count(materialTestXlsxSheet($estimateNoMatchExport), '<row r=') === 6
        && str_contains(materialTestXlsxSheet($estimateNoMatchExport), '记录总数: 0')
        && !str_contains(materialTestXlsxSheet($estimateNoMatchExport), '含损耗'),
    'Estimate export with no matching records must produce an empty, well-formed workbook.'
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('estimate.export', ['search' => str_repeat('测', 201)]),
    422,
    'Estimate export must reject over-long search keywords.'
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('estimate.export', ['search' => ['数组']]),
    422,
    'Estimate export must reject non-string search keywords.'
);
$registryEstimateExport = $registry->dispatch('POST', 'material.estimate.export', []);
materialTestCheck(
    $registryEstimateExport instanceof PluginResponse && $registryEstimateExport->type === 'download',
    'Estimate export must be registered as a plugin route in its manifest.'
);
$estimateAuditCount = (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'material.estimate.export'")->fetchColumn();
materialTestCheck($estimateAuditCount >= 4, 'Estimate exports must write audit entries.');
$estimateExportHtml = renderMaterialTestView($plugin->dispatch('estimates', []));
materialTestCheck(
    str_contains($estimateExportHtml, 'id="estimate-export-form"')
        && str_contains($estimateExportHtml, 'value="material.estimate.export"')
        && str_contains($estimateExportHtml, 'name="search" form="estimate-export-form"')
        && str_contains($estimateExportHtml, '>导出 Excel</button>'),
    'Estimates page must render the export button beside the grouping buttons and bind the search field to it.'
);
$otherProjectEstimateExport = $plugin->dispatch('estimate.export', []);
$_SESSION['active_project_id'] = 2;
$projectTwoEstimateExport = $plugin->dispatch('estimate.export', []);
materialTestCheck(
    !str_contains(materialTestXlsxSheet($projectTwoEstimateExport), '首层试算')
        && str_contains(materialTestXlsxSheet($projectTwoEstimateExport), '记录总数: 0'),
    'Estimate export must only include records of the current project.'
);
$_SESSION['active_project_id'] = 1;
unset($_SESSION['active_project_id']);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('estimate.export', []),
    409,
    'Estimate export must require a current project.'
);
$_SESSION['active_project_id'] = 1;
$db->exec(
    "DELETE FROM Role_Permissions
     WHERE permission_id = (SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_estimates')"
);
materialTestExpectStatus(
    static fn () => $plugin->dispatch('estimate.export', []),
    403,
    'Estimate export must enforce server-side feature permissions.'
);

// Browser-side image caching: an unchanged image must be answerable from the
// object key alone, so a conditional request costs no remote read and no bytes.
// A counting adapter proves the 304 path really short-circuits before read().
final class MaterialCountingImageStorage implements ObjectStorageInterface
{
    public int $reads = 0;

    public function isConfigured(): bool
    {
        return true;
    }

    public function upload(string $objectKey, string $filePath, string $contentType): void
    {
    }

    public function signedReadUrl(string $objectKey, string $contentType): string
    {
        return 'https://example.invalid/' . $objectKey;
    }

    public function read(string $objectKey): string
    {
        $this->reads++;

        return 'counted-image-bytes';
    }

    public function delete(string $objectKey): void
    {
    }
}

$db->exec(
    "INSERT INTO Role_Permissions (role_id, permission_id)
     SELECT 1, permission_id FROM Permissions WHERE permission_name = 'view_material_samples'"
);
$_SESSION['active_project_id'] = 1;
$countingStorage = new MaterialCountingImageStorage();
$countingPlugin = new MaterialManagementPlugin(
    new PluginContext($db, dirname(__DIR__) . '/modules/material-management', $countingStorage)
);
$cacheInput = ['sample_id' => (string) $linkedSampleId, 'image_id' => (string) $thumbImageId];
$cacheKeyRow = $db->query(
    'SELECT object_key FROM Material_Sample_Images WHERE image_id = ' . (int) $thumbImageId
)->fetch();
$cacheEtag = '"' . hash('sha256', (string) $cacheKeyRow['object_key']) . '"';

unset($_SERVER['HTTP_IF_NONE_MATCH']);
$countingStorage->reads = 0;
$freshImage = $countingPlugin->dispatch('sample.image.view', $cacheInput);
materialTestCheck(
    $freshImage->type === 'inline' && ($freshImage->data['etag'] ?? null) === $cacheEtag,
    'A fresh sample image response must publish an ETag derived from its object key.'
);
materialTestCheck(
    $countingStorage->reads === 1,
    'A fresh sample image request must read the remote object exactly once.'
);

$_SERVER['HTTP_IF_NONE_MATCH'] = $cacheEtag;
$countingStorage->reads = 0;
$cachedImage = $countingPlugin->dispatch('sample.image.view', $cacheInput);
materialTestCheck(
    $cachedImage->type === 'not_modified'
        && ($cachedImage->data['headers']['ETag'] ?? null) === $cacheEtag,
    'A matching If-None-Match must yield 304 with the same ETag.'
);
materialTestCheck(
    $countingStorage->reads === 0,
    'A matching If-None-Match must not read the remote object at all.'
);

$_SERVER['HTTP_IF_NONE_MATCH'] = 'W/' . $cacheEtag;
materialTestCheck(
    $countingPlugin->dispatch('sample.image.view', $cacheInput)->type === 'not_modified',
    'A weak validator must still match the cached image.'
);
$_SERVER['HTTP_IF_NONE_MATCH'] = '"unrelated", ' . $cacheEtag;
materialTestCheck(
    $countingPlugin->dispatch('sample.image.view', $cacheInput)->type === 'not_modified',
    'An If-None-Match list containing our ETag must match.'
);

$_SERVER['HTTP_IF_NONE_MATCH'] = '"etag-of-a-previous-photo"';
$countingStorage->reads = 0;
$changedImage = $countingPlugin->dispatch('sample.image.view', $cacheInput);
materialTestCheck(
    $changedImage->type === 'inline' && $countingStorage->reads === 1,
    'A stale ETag must refetch the image so a replaced photo is never served from cache.'
);

// The conditional path must not become an authorization bypass.
$_SERVER['HTTP_IF_NONE_MATCH'] = $cacheEtag;
$db->exec(
    "DELETE FROM Role_Permissions
     WHERE permission_id = (SELECT permission_id FROM Permissions WHERE permission_name = 'view_material_samples')"
);
materialTestExpectStatus(
    static fn () => $countingPlugin->dispatch('sample.image.view', $cacheInput),
    403,
    'A matching ETag must not bypass the sample view permission.'
);
$db->exec(
    "INSERT INTO Role_Permissions (role_id, permission_id)
     SELECT 1, permission_id FROM Permissions WHERE permission_name = 'view_material_samples'"
);
$_SESSION['active_project_id'] = 2;
materialTestExpectStatus(
    static fn () => $countingPlugin->dispatch('sample.image.view', $cacheInput),
    404,
    'A matching ETag must not bypass the project scope of a sample image.'
);
$_SESSION['active_project_id'] = 1;
unset($_SERVER['HTTP_IF_NONE_MATCH']);

// 40 号：结构角色只由组成关系派生；业务性质来自分类，独立条目不等于工序；
// 送样候选、覆盖率与服务端登记共用同一判定。
$processCategoryId = $catalog->saveCategory(1, ['category_name' => '非材料类', 'sort_order' => '90']);
$processMaterialId = $catalog->saveMaterial(1, [
    'material_code' => 'CC-T1',
    'material_name' => '砖砌体拆除',
    'unit' => 'm3',
    'category_id' => (string) $processCategoryId,
    'sample_required' => 'required',
]);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$processMaterialId}")->fetchColumn() === 'exempt'
        && (int) $db->query("SELECT sample_requirement_explicit FROM Materials WHERE material_id = {$processMaterialId}")->fetchColumn() === 1,
    'Process items must be persisted as exempt even if the submitted legacy value is required.'
);
$roleParentId = $catalog->saveMaterial(1, [
    'material_code' => 'RP-T1',
    'material_name' => '角色测试定制门',
    'unit' => '樘',
]);
$roleChildId = $catalog->saveMaterial(1, [
    'material_code' => 'RC-T1',
    'material_name' => '角色测试门芯',
    'unit' => 'm2',
]);
$catalog->saveComposition(1, [
    'parent_material_id' => (string) $roleParentId,
    'child_material_id' => (string) $roleChildId,
    'quantity' => '1',
]);
materialTestCheck(
    (string) $db->query("SELECT sample_required FROM Materials WHERE material_id = {$roleParentId}")->fetchColumn() === 'exempt',
    'The first composition must still flip the parent to exempt (existing contract).'
);
// 人工显式改回 required 后，父项不得被候选查询无条件隐藏。
$catalog->saveMaterial(1, [
    'material_id' => (string) $roleParentId,
    'material_name' => '角色测试定制门',
    'unit' => '樘',
    'sample_required' => 'required',
]);
$standaloneMaterialId = $catalog->saveMaterial(1, [
    'material_code' => 'FL-T9',
    'material_name' => '独立地砖',
    'unit' => 'm2',
    'category_id' => (string) $childCategoryId,
    'sample_required' => 'required',
]);
$unknownNatureId = $catalog->saveMaterial(1, [
    'material_code' => 'UN-T1',
    'material_name' => '未分类条目',
    'unit' => '件',
]);

$roleRows = [];
foreach ($catalog->materialData(1)['materials'] as $roleRow) {
    $roleRows[(int) $roleRow['material_id']] = $roleRow;
}
materialTestCheck(
    $roleRows[$roleParentId]['structure_role'] === 'assembly'
        && $roleRows[$roleChildId]['structure_role'] === 'child'
        && $roleRows[$standaloneMaterialId]['structure_role'] === 'standalone'
        && $roleRows[$processMaterialId]['structure_role'] === 'standalone',
    'Structure roles must come from composition counts only (assembly / child / standalone).'
);
materialTestCheck(
    $roleRows[$processMaterialId]['business_nature'] === 'process'
        && $roleRows[$standaloneMaterialId]['business_nature'] === 'material'
        && $roleRows[$unknownNatureId]['business_nature'] === 'unknown'
        && $roleRows[$unknownNatureId]['structure_role'] === 'standalone'
        && $roleRows[$processMaterialId]['sample_required'] === 'exempt',
    'Business nature must come from the material category, never from the absence of compositions.'
);
$roleHtml = renderMaterialTestView($plugin->dispatch('materials', []));
materialTestCheck(
    str_contains($roleHtml, 'data-kind="standalone"')
        && str_contains($roleHtml, 'data-nature="process"')
        && str_contains($roleHtml, '独立条目')
        && str_contains($roleHtml, '工序/措施项'),
    'The materials page must render standalone and process as separate, filterable concepts.'
);
$ruleChoiceIds = array_map(
    static fn (array $choice): int => (int) $choice['material_id'],
    $projectMaterials->sampleChoices(1, true)['materials']
);
materialTestCheck(
    in_array($standaloneMaterialId, $ruleChoiceIds, true)
        && in_array($roleChildId, $ruleChoiceIds, true)
        && in_array($roleParentId, $ruleChoiceIds, true)
        && !in_array($processMaterialId, $ruleChoiceIds, true),
    'Sample choices must include required standalone materials and composition children (and explicitly required parents), but never process items.'
);
$ruleCoverageIds = array_map(
    static fn (array $row): int => (int) $row['material_id'],
    $projectMaterials->sampleCoverage(1)
);
materialTestCheck(
    in_array($standaloneMaterialId, $ruleCoverageIds, true)
        && !in_array($processMaterialId, $ruleCoverageIds, true),
    'Coverage must follow the same rule as the candidate list.'
);
materialTestExpectStatus(
    fn () => $projectMaterials->saveSample(1, 1, [
        'material_id' => (string) $processMaterialId,
        'supplier_id' => (string) $supplierId,
        'sample_quantity' => '1',
        'location_type' => 'building',
        'location_id' => (string) $buildingId,
    ]),
    422,
    'Registering a sample for a process item must be rejected even when sample_required is required.'
);
$standaloneSampleId = $projectMaterials->saveSample(1, 1, [
    'material_id' => (string) $standaloneMaterialId,
    'supplier_id' => (string) $supplierId,
    'sample_quantity' => '1',
    'location_type' => 'building',
    'location_id' => (string) $buildingId,
]);
materialTestCheck(
    (int) $db->query("SELECT material_id FROM Material_Samples WHERE sample_id = {$standaloneSampleId}")->fetchColumn() === $standaloneMaterialId,
    'A required standalone physical material must be registrable as a sample.'
);

echo "Material management tests passed.\n";
