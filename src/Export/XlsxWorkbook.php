<?php
declare(strict_types=1);

namespace ProjectO\Export;

use RuntimeException;
use ZipArchive;

/**
 * Builds Office Open XML (.xlsx) workbooks without external libraries.
 *
 * Two layouts are supported:
 *  - plain: header on row 1, frozen header row, auto filter;
 *  - report (title/meta options set): merged bold title, metadata lines, a
 *    blank spacer row and the styled header block, mirroring the legacy
 *    "样品信息追踪表" export (white bold header on #4F81BD, thin black grid,
 *    vertical centering). Images are embedded in their cell through a drawing
 *    part and carry an optional hyperlink, like the legacy export.
 */
final class XlsxWorkbook
{
    private const STYLE_DEFAULT = 0;
    private const STYLE_TITLE = 1;
    private const STYLE_HEADER = 2;
    private const STYLE_BODY = 3;
    private const STYLE_SUMMARY = 4;
    private const STYLE_FOOTER = 5;
    private const STYLE_FOOTER_RIGHT = 6;
    // 正负差额着色（2026-12-23）：差额为正（有节余/利润）用绿字，为负（超支）用红字，
    // 与页面 is-pos / is-neg 同一套语义。0 或空值不着色，走普通样式。
    private const STYLE_UP = 7;
    private const STYLE_DOWN = 8;
    private const STYLE_SUMMARY_UP = 9;
    private const STYLE_SUMMARY_DOWN = 10;

    private const TITLE_ROW_HEIGHT = 30;
    private const IMAGE_ROW_HEIGHT = 85;

    private const IMAGE_OFFSET_X_EMU = 142875; // 15 px
    private const IMAGE_OFFSET_Y_EMU = 47625;  // 5 px
    private const IMAGE_END_X_EMU = 1000125;   // 105 px
    private const IMAGE_END_Y_EMU = 762000;    // 80 px
    private const IMAGE_WIDTH_EMU = 857250;    // 90 px
    private const IMAGE_HEIGHT_EMU = 714375;   // 75 px

    private const MEDIA_CONTENT_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'gif' => 'image/gif',
        'bmp' => 'image/bmp',
    ];

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, string|int|float|XlsxFormula|null>> $rows
     * @param array{
     *     title?: string,
     *     meta?: list<string>,
     *     images?: list<array{row: int, column: int, bytes: string, extension: string, hyperlink?: string}>,
     *     fixedWidths?: array<int, float>,
     *     highlightRows?: list<int>,
     *     accentCells?: array<string, 'up'|'down'>,
     *     outlineLevels?: array<int, int>
     * } $options
     */
    public static function build(string $sheetName, array $headers, array $rows, array $options = []): string
    {
        $sheetName = self::sheetName($sheetName);
        return self::package($sheetName, self::renderSheet($headers, $rows, $options), self::images($options['images'] ?? []));
    }

    /**
     * 多工作表工作簿（导入模板用）：每页各自表头与样例行，不支持图片。
     *
     * @param list<array{name: string, headers: array<int, string>, rows: array<int, array<int, mixed>>, options?: array<string, mixed>}> $sheets
     */
    public static function buildSheets(array $sheets): string
    {
        $names = [];
        $xmls = [];
        foreach ($sheets as $sheet) {
            $names[] = self::sheetName((string) ($sheet['name'] ?? 'Sheet'));
            $xmls[] = self::renderSheet(
                (array) ($sheet['headers'] ?? []),
                (array) ($sheet['rows'] ?? []),
                (array) ($sheet['options'] ?? [])
            );
        }
        if ($names === []) {
            throw new RuntimeException('工作簿至少需要一个工作表。');
        }

        return self::packageSheets($names, $xmls);
    }

    private static function renderSheet(array $headers, array $rows, array $options = []): string
    {
        $columnCount = max(1, count($headers));
        $headers = array_pad(array_values($headers), $columnCount, '');
        $lastColumn = self::columnName($columnCount);

        $title = is_string($options['title'] ?? null) && $options['title'] !== '' ? $options['title'] : null;
        $meta = [];
        foreach ($options['meta'] ?? [] as $line) {
            if (is_string($line) && $line !== '') {
                $meta[] = $line;
            }
        }
        $images = self::images($options['images'] ?? []);
        $fixedWidths = self::fixedWidths($options['fixedWidths'] ?? []);
        $highlightRows = [];
        foreach (is_array($options['highlightRows'] ?? null) ? $options['highlightRows'] : [] as $highlightRow) {
            if (is_int($highlightRow)) {
                $highlightRows[$highlightRow] = true;
            }
        }
        // 正负差额着色（2026-12-23）：键为单元格引用（如 "G8"），值为 up（绿）/ down（红）。
        // 只认合法引用与两个方向，其余忽略，避免调用方拼错时静默改颜色。
        $accentByRow = [];
        foreach (is_array($options['accentCells'] ?? null) ? $options['accentCells'] : [] as $reference => $direction) {
            if (!is_string($reference) || !preg_match('/^([A-Z]{1,3})([1-9][0-9]*)$/i', $reference, $match)) {
                continue;
            }
            $direction = strtolower((string) $direction);
            if ($direction !== 'up' && $direction !== 'down') {
                continue;
            }
            $accentByRow[(int) $match[2]][strtoupper($match[1])] = $direction;
        }
        // 行分组（2026-11-23）：Excel 大纲级别，明细行给 1 级、汇总行留 0 级，
        // 用户点左侧 +/- 即可折叠/展开每种材料。只接受 1–7 级与存在的行号。
        $outlineLevels = [];
        $maxOutlineLevel = 0;
        foreach (is_array($options['outlineLevels'] ?? null) ? $options['outlineLevels'] : [] as $outlineRow => $outlineLevel) {
            if (!is_int($outlineRow) || !is_int($outlineLevel) || $outlineLevel < 1 || $outlineLevel > 7) {
                continue;
            }
            $outlineLevels[$outlineRow] = $outlineLevel;
            $maxOutlineLevel = max($maxOutlineLevel, $outlineLevel);
        }

        $reportLayout = $title !== null || $meta !== [];
        $headerRowNumber = $reportLayout ? count($meta) + 3 : 1;
        $firstDataRowNumber = $headerRowNumber + 1;

        $imageRows = [];
        foreach ($images as $image) {
            $imageRows[$image['row']] = true;
        }

        $xmlRows = [];
        if ($reportLayout) {
            $xmlRows[] = '<row r="1" ht="' . self::TITLE_ROW_HEIGHT . '" customHeight="1">'
                . self::cellXml(1, 0, $title, self::STYLE_TITLE)
                . '</row>';
            $metaRowNumber = 1;
            foreach ($meta as $line) {
                $metaRowNumber++;
                $xmlRows[] = '<row r="' . $metaRowNumber . '">'
                    . self::cellXml($metaRowNumber, 0, $line, self::STYLE_DEFAULT)
                    . '</row>';
            }
            $xmlRows[] = '<row r="' . ($metaRowNumber + 1) . '"/>';
        }

        $xmlRows[] = '<row r="' . $headerRowNumber . '">' . self::rowCells($headerRowNumber, $headers, self::STYLE_HEADER) . '</row>';
        $rowNumber = $headerRowNumber;
        foreach ($rows as $row) {
            $rowNumber++;
            $values = array_pad(array_slice(array_values($row), 0, $columnCount), $columnCount, '');
            $height = isset($imageRows[$rowNumber])
                ? ' ht="' . self::IMAGE_ROW_HEIGHT . '" customHeight="1"'
                : '';
            $rowStyle = isset($highlightRows[$rowNumber]) ? self::STYLE_SUMMARY : self::STYLE_BODY;
            $outline = isset($outlineLevels[$rowNumber]) ? ' outlineLevel="' . $outlineLevels[$rowNumber] . '"' : '';
            $rowAccents = $accentByRow[$rowNumber] ?? [];
            $cellsXml = $rowAccents === []
                ? self::rowCells($rowNumber, $values, $rowStyle)
                : self::rowCellsAccented($rowNumber, $values, $rowStyle, $rowAccents);
            $xmlRows[] = '<row r="' . $rowNumber . '"' . $height . $outline . '>'
                . $cellsXml
                . '</row>';
        }
        $lastRowNumber = max($rowNumber, $headerRowNumber);

        // 表尾（2026-12-22）：确认单类表单需要「监理单位 / 审核意见 / 签字盖章 / 日期」这类
        // 无边框的合并行。每行是一组分段，segment = ['text' => string, 'span' => int, 'align' => 'right']。
        $footerMerges = [];
        foreach (self::footerRows($options['footer'] ?? []) as $segments) {
            $rowNumber++;
            if ($segments === []) {
                $xmlRows[] = '<row r="' . $rowNumber . '"/>';
                continue;
            }
            $cells = '';
            $columnIndex = 0;
            foreach ($segments as $segment) {
                $span = min($segment['span'], $columnCount - $columnIndex);
                if ($span < 1) {
                    break;
                }
                $style = $segment['align'] === 'right' ? self::STYLE_FOOTER_RIGHT : self::STYLE_FOOTER;
                $cells .= self::cellXml($rowNumber, $columnIndex, $segment['text'], $style);
                if ($span > 1) {
                    // columnName 是 1 基，这里 index 是 0 基。
                    $footerMerges[] = self::columnName($columnIndex + 1) . $rowNumber
                        . ':' . self::columnName($columnIndex + $span) . $rowNumber;
                }
                $columnIndex += $span;
            }
            $xmlRows[] = '<row r="' . $rowNumber . '">' . $cells . '</row>';
        }
        $lastRowNumber = max($rowNumber, $lastRowNumber);

        $columns = '';
        for ($index = 0; $index < $columnCount; $index++) {
            $width = $fixedWidths[$index] ?? self::columnWidth($index, $headers, $rows);
            $columns .= '<col min="' . ($index + 1) . '" max="' . ($index + 1) . '" width="' . $width . '" customWidth="1"/>';
        }

        $mergeRefs = [];
        if ($reportLayout) {
            $mergeRefs[] = 'A1:' . $lastColumn . '1';
            for ($metaRowNumber = 2; $metaRowNumber <= count($meta) + 1; $metaRowNumber++) {
                $mergeRefs[] = 'A' . $metaRowNumber . ':' . $lastColumn . $metaRowNumber;
            }
        }
        $mergeRefs = array_merge($mergeRefs, $footerMerges);

        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:' . $lastColumn . $lastRowNumber . '"/>'
            . ($reportLayout
                ? ''
                : '<sheetViews><sheetView workbookViewId="0">'
                    . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                    . '</sheetView></sheetViews>')
            . ($maxOutlineLevel > 0
                ? '<sheetFormatPr outlineLevelRow="' . $maxOutlineLevel . '" defaultRowHeight="15"/>'
                : '')
            . '<cols>' . $columns . '</cols>'
            . '<sheetData>' . implode('', $xmlRows) . '</sheetData>'
            . ($reportLayout ? '' : '<autoFilter ref="A1:' . $lastColumn . $lastRowNumber . '"/>')
            . ($mergeRefs === []
                ? ''
                : '<mergeCells count="' . count($mergeRefs) . '">'
                    . implode('', array_map(static fn (string $ref): string => '<mergeCell ref="' . $ref . '"/>', $mergeRefs))
                    . '</mergeCells>')
            . ($images === [] ? '' : '<drawing r:id="rId1"/>')
            . '</worksheet>';

        return $sheet;
    }

    /**
     * @param mixed $footer
     * @return list<list<array{text: string, span: int, align: string}>>
     */
    private static function footerRows(mixed $footer): array
    {
        $rows = [];
        foreach (is_array($footer) ? $footer : [] as $row) {
            $segments = [];
            foreach (is_array($row) ? $row : [] as $segment) {
                if (!is_array($segment)) {
                    continue;
                }
                $text = (string) ($segment['text'] ?? '');
                $span = (int) ($segment['span'] ?? 1);
                $align = (string) ($segment['align'] ?? 'left');
                $segments[] = [
                    'text' => $text,
                    'span' => max(1, $span),
                    'align' => $align === 'right' ? 'right' : 'left',
                ];
            }
            $rows[] = $segments;
        }

        return $rows;
    }

    /**
     * @param mixed $images
     * @return list<array{row: int, column: int, bytes: string, extension: string, hyperlink: ?string}>
     */
    private static function images(mixed $images): array
    {
        $normalized = [];
        foreach (is_array($images) ? $images : [] as $image) {
            if (!is_array($image)) {
                continue;
            }
            $extension = strtolower((string) ($image['extension'] ?? ''));
            if (
                !isset($image['row'], $image['column'], $image['bytes'])
                || !is_int($image['row'])
                || !is_int($image['column'])
                || !is_string($image['bytes'])
                || $image['bytes'] === ''
                || !isset(self::MEDIA_CONTENT_TYPES[$extension])
            ) {
                continue;
            }
            $hyperlink = $image['hyperlink'] ?? null;
            $normalized[] = [
                'row' => $image['row'],
                'column' => $image['column'],
                'bytes' => $image['bytes'],
                'extension' => $extension,
                'hyperlink' => is_string($hyperlink) && $hyperlink !== '' ? $hyperlink : null,
            ];
        }

        return $normalized;
    }

    /**
     * @param mixed $fixedWidths
     * @return array<int, float>
     */
    private static function fixedWidths(mixed $fixedWidths): array
    {
        $normalized = [];
        foreach (is_array($fixedWidths) ? $fixedWidths : [] as $index => $width) {
            if ((!is_int($width) && !is_float($width)) || !is_int($index) || $index < 0) {
                continue;
            }
            $normalized[$index] = (float) $width;
        }

        return $normalized;
    }

    /**
     * @param list<string|int|float|XlsxFormula|null> $values
     */
    private static function rowCells(int $rowNumber, array $values, int $style): string
    {
        $cells = '';
        foreach (array_values($values) as $index => $value) {
            $cells .= self::cellXml($rowNumber, $index, $value, $style);
        }

        return $cells;
    }

    /**
     * 逐格指定绿/红字：只有被点名的列换样式，其余保持原行样式（含合计行底色）。
     *
     * @param list<string|int|float|XlsxFormula|null> $values
     * @param array<string, 'up'|'down'> $accents 列字母 → 方向
     */
    private static function rowCellsAccented(int $rowNumber, array $values, int $style, array $accents): string
    {
        $summary = $style === self::STYLE_SUMMARY;
        $cells = '';
        foreach (array_values($values) as $index => $value) {
            $column = self::columnName($index + 1);
            $direction = $accents[$column] ?? null;
            $cellStyle = $style;
            if ($direction === 'up') {
                $cellStyle = $summary ? self::STYLE_SUMMARY_UP : self::STYLE_UP;
            } elseif ($direction === 'down') {
                $cellStyle = $summary ? self::STYLE_SUMMARY_DOWN : self::STYLE_DOWN;
            }
            $cells .= self::cellXml($rowNumber, $index, $value, $cellStyle);
        }

        return $cells;
    }

    private static function cellXml(int $rowNumber, int $columnIndex, string|int|float|XlsxFormula|null $value, int $style): string
    {
        $reference = self::columnName($columnIndex + 1) . $rowNumber;
        if ($value instanceof XlsxFormula) {
            return '<c r="' . $reference . '" s="' . $style . '"><f>' . self::xml($value->formula) . '</f>'
                . '<v>' . self::number($value->cachedValue) . '</v></c>';
        }
        if (is_int($value) || is_float($value)) {
            return '<c r="' . $reference . '" s="' . $style . '"><v>' . self::number($value) . '</v></c>';
        }

        $text = self::xml((string) ($value ?? ''));
        if ($text === '') {
            // Keep styled empty cells so the bordered grid stays intact.
            return $style === self::STYLE_DEFAULT ? '' : '<c r="' . $reference . '" s="' . $style . '"/>';
        }

        return '<c r="' . $reference . '" s="' . $style . '" t="inlineStr">'
            . '<is><t xml:space="preserve">' . $text . '</t></is></c>';
    }

    /**
     * @param list<array{row: int, column: int, bytes: string, extension: string, hyperlink: ?string}> $images
     */
    private static function package(string $sheetName, string $sheetXml, array $images): string
    {
        $path = tempnam(sys_get_temp_dir(), 'project-o-xlsx-');
        if ($path === false) {
            throw new RuntimeException('无法创建 Excel 导出临时文件。');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new RuntimeException('无法创建 Excel 工作簿。');
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypes($images));
        $zip->addFromString('_rels/.rels', self::rootRelationships());
        $zip->addFromString('xl/workbook.xml', self::workbook($sheetName));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelationships());
        $zip->addFromString('xl/styles.xml', self::styles());
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);

        if ($images !== []) {
            $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', self::sheetRelationships());
            $zip->addFromString('xl/drawings/drawing1.xml', self::drawing($images));
            $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', self::drawingRelationships($images));
            foreach (array_values($images) as $index => $image) {
                $zip->addFromString('xl/media/image' . ($index + 1) . '.' . $image['extension'], $image['bytes']);
            }
        }

        if (!$zip->close()) {
            @unlink($path);
            throw new RuntimeException('无法写入 Excel 工作簿。');
        }

        $contents = file_get_contents($path);
        @unlink($path);
        if (!is_string($contents) || $contents === '') {
            throw new RuntimeException('无法读取生成的 Excel 工作簿。');
        }

        return $contents;
    }

    /**
     * 组装多工作表工作簿（无图片）：sheet1..N + 共享样式。
     *
     * @param list<string> $sheetNames
     * @param list<string> $sheetXmlList
     */
    private static function packageSheets(array $sheetNames, array $sheetXmlList): string
    {
        $path = tempnam(sys_get_temp_dir(), 'project-o-xlsx-');
        if ($path === false) {
            throw new RuntimeException('无法创建 Excel 导出临时文件。');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new RuntimeException('无法创建 Excel 工作簿。');
        }

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $sheetsXml = '';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach (array_values($sheetNames) as $index => $name) {
            $number = $index + 1;
            $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . $number
                . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetsXml .= '<sheet name="' . self::xml($name) . '" sheetId="' . $number . '" r:id="rId' . $number . '"/>';
            $rels .= '<Relationship Id="rId' . $number
                . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'
                . $number . '.xml"/>';
            $zip->addFromString('xl/worksheets/sheet' . $number . '.xml', $sheetXmlList[$index]);
        }
        $contentTypes .= '</Types>';
        $rels .= '<Relationship Id="rId' . (count($sheetNames) + 1)
            . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . '</workbook>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', self::rootRelationships());
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
        $zip->addFromString('xl/styles.xml', self::styles());

        if (!$zip->close()) {
            @unlink($path);
            throw new RuntimeException('无法写入 Excel 工作簿。');
        }

        $contents = file_get_contents($path);
        @unlink($path);
        if (!is_string($contents) || $contents === '') {
            throw new RuntimeException('无法读取生成的 Excel 工作簿。');
        }

        return $contents;
    }

    /**
     * @param list<array{row: int, column: int, bytes: string, extension: string, hyperlink: ?string}> $images
     */
    private static function contentTypes(array $images): string
    {
        $defaults = '';
        foreach (array_keys(self::mediaExtensions($images)) as $extension) {
            $defaults .= '<Default Extension="' . $extension . '" ContentType="' . self::MEDIA_CONTENT_TYPES[$extension] . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . $defaults
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . ($images === []
                ? ''
                : '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>')
            . '</Types>';
    }

    /**
     * @param list<array{row: int, column: int, bytes: string, extension: string, hyperlink: ?string}> $images
     * @return array<string, string>
     */
    private static function mediaExtensions(array $images): array
    {
        $extensions = [];
        foreach ($images as $image) {
            $extensions[$image['extension']] = self::MEDIA_CONTENT_TYPES[$image['extension']];
        }

        return $extensions;
    }

    private static function rootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function workbookRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private static function sheetRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
            . '</Relationships>';
    }

    /**
     * @param list<array{row: int, column: int, bytes: string, extension: string, hyperlink: ?string}> $images
     */
    private static function drawing(array $images): string
    {
        $anchors = '';
        foreach (array_values($images) as $index => $image) {
            $shapeId = $index + 2;
            $hyperlink = $image['hyperlink'] === null
                ? ''
                : '<a:hlinkClick r:id="rIdH' . $index . '"/>';
            $anchors .= '<xdr:twoCellAnchor editAs="oneCell">'
                . '<xdr:from>'
                . '<xdr:col>' . $image['column'] . '</xdr:col>'
                . '<xdr:colOff>' . self::IMAGE_OFFSET_X_EMU . '</xdr:colOff>'
                . '<xdr:row>' . ($image['row'] - 1) . '</xdr:row>'
                . '<xdr:rowOff>' . self::IMAGE_OFFSET_Y_EMU . '</xdr:rowOff>'
                . '</xdr:from>'
                . '<xdr:to>'
                . '<xdr:col>' . $image['column'] . '</xdr:col>'
                . '<xdr:colOff>' . self::IMAGE_END_X_EMU . '</xdr:colOff>'
                . '<xdr:row>' . ($image['row'] - 1) . '</xdr:row>'
                . '<xdr:rowOff>' . self::IMAGE_END_Y_EMU . '</xdr:rowOff>'
                . '</xdr:to>'
                . '<xdr:pic>'
                . '<xdr:nvPicPr>'
                . '<xdr:cNvPr id="' . $shapeId . '" name="Sample Image ' . $index . '" descr="样品图片">' . $hyperlink . '</xdr:cNvPr>'
                . '<xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr>'
                . '</xdr:nvPicPr>'
                . '<xdr:blipFill><a:blip r:embed="rIdM' . $index . '"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                . '<xdr:spPr>'
                . '<a:xfrm><a:off x="0" y="0"/><a:ext cx="' . self::IMAGE_WIDTH_EMU . '" cy="' . self::IMAGE_HEIGHT_EMU . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
                . '</xdr:spPr>'
                . '</xdr:pic>'
                . '<xdr:clientData/>'
                . '</xdr:twoCellAnchor>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . $anchors
            . '</xdr:wsDr>';
    }

    /**
     * @param list<array{row: int, column: int, bytes: string, extension: string, hyperlink: ?string}> $images
     */
    private static function drawingRelationships(array $images): string
    {
        $relationships = '';
        foreach (array_values($images) as $index => $image) {
            $relationships .= '<Relationship Id="rIdM' . $index . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                . ' Target="../media/image' . ($index + 1) . '.' . $image['extension'] . '"/>';
            if ($image['hyperlink'] !== null) {
                $relationships .= '<Relationship Id="rIdH' . $index . '"'
                    . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink"'
                    . ' Target="' . self::xml($image['hyperlink']) . '" TargetMode="External"/>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $relationships
            . '</Relationships>';
    }

    private static function workbook(string $sheetName): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . self::xml($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    /**
     * 汇总行底色（Excel 始终浅色，对应页面浅色主题的柔和暖灰；暗色主题仅页面）。
     */
    private const HIGHLIGHT_FILL = 'FFF4F1E8';

    private static function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="5">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="16"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><sz val="11"/><color rgb="FF0B7A3B"/><name val="Calibri"/></font>'
            . '<font><sz val="11"/><color rgb="FFC00000"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF4F81BD"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="' . self::HIGHLIGHT_FILL . '"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FF000000"/></left>'
            . '<right style="thin"><color rgb="FF000000"/></right>'
            . '<top style="thin"><color rgb="FF000000"/></top>'
            . '<bottom style="thin"><color rgb="FF000000"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="11">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private static function columnWidth(int $index, array $headers, array $rows): float
    {
        $length = mb_strlen((string) ($headers[$index] ?? ''), 'UTF-8');
        foreach ($rows as $row) {
            $value = $row[$index] ?? '';
            if (is_scalar($value)) {
                $length = max($length, mb_strlen((string) $value, 'UTF-8'));
            }
        }

        return round(min(48.0, max(9.0, $length * 1.45 + 3)), 2);
    }

    private static function columnName(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)) . $name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    private static function number(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        // 精度只能到 6 位：再往上 sprintf('%.10F') / number_format 会把二进制近似
        // 展开成 1091655.6299999999（2026-12-23 修）。金额 2 位、数量 4 位都够用。
        if (abs($value) < 1e-9) {
            $value = 0.0;
        }

        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    private static function xml(string $value): string
    {
        $sanitized = preg_replace(
            '/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            $value
        );

        return htmlspecialchars($sanitized ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function sheetName(string $name): string
    {
        $clean = preg_replace('/[\[\]:*?\/\\\\]/u', '', $name) ?? '';
        $clean = mb_substr(trim($clean), 0, 31, 'UTF-8');

        return $clean !== '' ? $clean : 'Sheet1';
    }
}
