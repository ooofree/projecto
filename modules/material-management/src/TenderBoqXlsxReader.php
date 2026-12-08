<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

use RuntimeException;
use ZipArchive;

/**
 * 最小 xlsx 读取器：只做“把单元格读成字符串”这一件事。
 *
 * 为什么不用 PhpSpreadsheet：项目只依赖 aws-sdk，为单一导入功能引入完整表格库
 * 不划算；xlsx 本质是 zip + XML，用既有 ext-zip 即可覆盖本项目所需的
 * 共享字符串、内联字符串、数值三类单元格。
 *
 * 口径：不做公式计算、不做日期格式化、不做合并单元格展开。导入侧只需要原表
 * 已算好的值（data_only），公式单元格若没有缓存值会读成空字符串，由导入层
 * 记为“待人工补录”，不静默补 0。
 */
final class TenderBoqXlsxReader
{
    /** @var array<string,string> sheet 名称 => zip 内路径 */
    private array $sheetFiles = [];

    /** @var list<string> */
    private array $sharedStrings = [];

    private ZipArchive $zip;

    public function __construct(private readonly string $path)
    {
        if (!is_file($path)) {
            throw new RuntimeException('文件不存在：' . $path);
        }
        $this->zip = new ZipArchive();
        if ($this->zip->open($path) !== true) {
            throw new RuntimeException('无法打开 xlsx（仅支持 .xlsx，不支持旧版 .xls）：' . $path);
        }
        $this->loadSharedStrings();
        $this->loadSheetIndex();
    }

    public function __destruct()
    {
        $this->zip->close();
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_keys($this->sheetFiles);
    }

    /**
     * 读取整张表为二维字符串数组（行号从 0 开始，列按字母序铺平）。
     *
     * @return list<list<string>>
     */
    public function rows(string $sheetName): array
    {
        if (!isset($this->sheetFiles[$sheetName])) {
            throw new RuntimeException('工作表不存在：' . $sheetName);
        }
        $xml = $this->zip->getFromName($this->sheetFiles[$sheetName]);
        if ($xml === false) {
            throw new RuntimeException('工作表内容读取失败：' . $sheetName);
        }

        $document = new \DOMDocument();
        if (!@$document->loadXML($xml)) {
            throw new RuntimeException('工作表 XML 解析失败：' . $sheetName);
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $result = [];
        $rowElements = $xpath->query('//m:sheetData/m:row');
        if ($rowElements === false) {
            return [];
        }

        foreach ($rowElements as $rowElement) {
            if (!$rowElement instanceof \DOMElement) {
                continue;
            }
            $rowNumber = (int) $rowElement->getAttribute('r');
            $cells = [];
            foreach ($xpath->query('m:c', $rowElement) ?: [] as $cellElement) {
                if (!$cellElement instanceof \DOMElement) {
                    continue;
                }
                $columnIndex = $this->columnIndex($cellElement->getAttribute('r'));
                $cells[$columnIndex] = $this->cellValue($xpath, $cellElement);
            }
            $maxIndex = $cells === [] ? -1 : max(array_keys($cells));
            $line = [];
            for ($i = 0; $i <= $maxIndex; $i++) {
                $line[] = $cells[$i] ?? '';
            }
            $result[$rowNumber > 0 ? $rowNumber - 1 : count($result)] = $line;
        }

        ksort($result);
        return array_values($result);
    }

    /** 转成制表符文本，交给 TenderBoqService::parse 统一解析，避免两套规则。 */
    public function toTabSeparated(string $sheetName): string
    {
        $lines = [];
        foreach ($this->rows($sheetName) as $row) {
            $lines[] = implode("\t", array_map(
                static fn (string $value): string => str_replace(["\t", "\n", "\r"], ' ', $value),
                $row
            ));
        }
        return implode("\n", $lines);
    }

    private function loadSharedStrings(): void
    {
        $xml = $this->zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return;
        }
        $document = new \DOMDocument();
        if (!@$document->loadXML($xml)) {
            return;
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        foreach ($xpath->query('//m:sst/m:si') ?: [] as $si) {
            if (!$si instanceof \DOMElement) {
                continue;
            }
            $text = '';
            foreach ($xpath->query('.//m:t', $si) ?: [] as $t) {
                $text .= $t->textContent;
            }
            $this->sharedStrings[] = $text;
        }
    }

    private function loadSheetIndex(): void
    {
        $workbook = $this->zip->getFromName('xl/workbook.xml');
        $rels = $this->zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook === false) {
            throw new RuntimeException('xlsx 缺少 xl/workbook.xml。');
        }

        $relationMap = [];
        if ($rels !== false) {
            $relationDocument = new \DOMDocument();
            if (@$relationDocument->loadXML($rels)) {
                foreach ($relationDocument->getElementsByTagName('Relationship') as $relation) {
                    if (!$relation instanceof \DOMElement) {
                        continue;
                    }
                    $target = $relation->getAttribute('Target');
                    $target = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . ltrim($target, './');
                    $relationMap[$relation->getAttribute('Id')] = $target;
                }
            }
        }

        $document = new \DOMDocument();
        if (!@$document->loadXML($workbook)) {
            throw new RuntimeException('xlsx 工作簿索引解析失败。');
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        $index = 1;
        foreach ($xpath->query('//m:sheets/m:sheet') ?: [] as $sheet) {
            if (!$sheet instanceof \DOMElement) {
                continue;
            }
            $name = $sheet->getAttribute('name');
            $relId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $file = $relationMap[$relId] ?? ('xl/worksheets/sheet' . $index . '.xml');
            $this->sheetFiles[$name] = $file;
            $index++;
        }
    }

    private function cellValue(\DOMXPath $xpath, \DOMElement $cell): string
    {
        $type = $cell->getAttribute('t');

        if ($type === 'inlineStr') {
            $text = '';
            foreach ($xpath->query('.//m:is//m:t', $cell) ?: [] as $t) {
                $text .= $t->textContent;
            }
            return trim($text);
        }

        $valueNode = $xpath->query('m:v', $cell)?->item(0);
        $raw = $valueNode instanceof \DOMNode ? $valueNode->textContent : '';

        if ($type === 's') {
            $position = (int) $raw;
            return trim($this->sharedStrings[$position] ?? '');
        }

        return trim($raw);
    }

    private function columnIndex(string $reference): int
    {
        $letters = strtoupper(preg_replace('/\d+/', '', $reference) ?? '');
        if ($letters === '') {
            return 0;
        }
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }
        return $index - 1;
    }
}