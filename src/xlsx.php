<?php
declare(strict_types=1);

require_once __DIR__ . '/allocator.php';
require_once __DIR__ . '/data.php';

/**
 * Pure PHP OOXML (.xlsx) writer & reader using zlib (no ZipArchive extension needed).
 */

/* -------------------------------------------------------------------------- */
/* Minimal pure-PHP ZIP Builder & Reader                                      */
/* -------------------------------------------------------------------------- */

/**
 * Builds a valid ZIP archive string from ['path/in/zip' => 'contents'].
 *
 * @param array<string, string> $files
 */
function pureZipBuild(array $files): string
{
    $data = '';
    $centralDir = '';
    $offset = 0;
    $count = 0;

    foreach ($files as $name => $content) {
        $name = ltrim(str_replace('\\', '/', $name), '/');
        $nameLen = strlen($name);
        $uncompSize = strlen($content);
        $crc = crc32($content) & 0xFFFFFFFF;
        $compressed = gzdeflate($content, 6);
        if ($compressed === false) {
            $method = 0;
            $payload = $content;
        } else {
            $method = 8;
            $payload = $compressed;
        }
        $compSize = strlen($payload);

        // Local file header
        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034B50, // signature
            20,         // version needed
            0,          // general purpose bit flag
            $method,    // compression method (8 = deflate)
            0,          // mod time
            0x5421,     // mod date (arbitrary valid date)
            $crc,
            $compSize,
            $uncompSize,
            $nameLen,
            0           // extra length
        ) . $name;

        $data .= $localHeader . $payload;

        // Central directory header
        $centralDir .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50, // signature
            20,         // version made by
            20,         // version needed
            0,          // flags
            $method,
            0,
            0x5421,
            $crc,
            $compSize,
            $uncompSize,
            $nameLen,
            0,          // extra length
            0,          // comment length
            0,          // disk number
            0,          // internal attrs
            0,          // external attrs
            $offset
        ) . $name;

        $offset += strlen($localHeader) + $compSize;
        $count++;
    }

    $cdSize = strlen($centralDir);
    $endRecord = pack(
        'VvvvvVVv',
        0x06054B50,
        0,
        0,
        $count,
        $count,
        $cdSize,
        $offset,
        0
    );

    return $data . $centralDir . $endRecord;
}

/**
 * Reads entries from a ZIP archive binary string.
 *
 * @return array<string, string>
 */
function pureZipRead(string $binary): array
{
    $entries = [];
    $len = strlen($binary);
    if ($len < 22) {
        return $entries;
    }

    // Find End of Central Directory record
    $eocdPos = strrpos($binary, "\x50\x4b\x05\x06");
    if ($eocdPos === false || $eocdPos + 22 > $len) {
        return $entries;
    }

    $eocd = unpack('vtotalEntries/VcdSize/VcdOffset', substr($binary, $eocdPos + 10, 10));
    if ($eocd === false) {
        return $entries;
    }

    $pos = (int) $eocd['cdOffset'];
    $total = (int) $eocd['totalEntries'];

    for ($i = 0; $i < $total && $pos + 46 <= $len; $i++) {
        $sig = substr($binary, $pos, 4);
        if ($sig !== "\x50\x4b\x01\x02") {
            break;
        }
        $hdr = unpack(
            'vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen',
            substr($binary, $pos + 10, 24)
        );
        $localOffArr = unpack('Voffset', substr($binary, $pos + 42, 4));
        if ($hdr === false || $localOffArr === false) {
            break;
        }

        $name = substr($binary, $pos + 46, $hdr['nameLen']);
        $pos += 46 + $hdr['nameLen'] + $hdr['extraLen'] + $hdr['commentLen'];

        $localOff = (int) $localOffArr['offset'];
        if ($localOff + 30 > $len) {
            continue;
        }
        $lHdr = unpack('vnameLen/vextraLen', substr($binary, $localOff + 26, 4));
        if ($lHdr === false) {
            continue;
        }
        $dataOff = $localOff + 30 + $lHdr['nameLen'] + $lHdr['extraLen'];
        $compData = substr($binary, $dataOff, $hdr['compSize']);

        if ($hdr['method'] === 0) {
            $entries[$name] = $compData;
        } elseif ($hdr['method'] === 8) {
            $inflated = @gzinflate($compData);
            if ($inflated !== false) {
                $entries[$name] = $inflated;
            }
        }
    }

    return $entries;
}

/* -------------------------------------------------------------------------- */
/* Minimal OOXML Workbook Builder                                             */
/* -------------------------------------------------------------------------- */

function xlsxEsc(string $text): string
{
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsxColLetter(int $colIndex1): string
{
    $letter = '';
    $n = $colIndex1;
    while ($n > 0) {
        $n--;
        $letter = chr(65 + ($n % 26)) . $letter;
        $n = intdiv($n, 26);
    }
    return $letter;
}

function xlsxColIndexFromRef(string $cellRef): int
{
    if (!preg_match('/^([A-Z]+)/i', $cellRef, $m)) {
        return 1;
    }
    $letters = strtoupper($m[1]);
    $idx = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $idx = $idx * 26 + (ord($letters[$i]) - 64);
    }
    return max(1, $idx);
}

/**
 * Simple styled OOXML worksheet builder.
 */
final class XlsxSheet
{
    public string $name;
    /** @var array<int, float> */
    public array $colWidths = [];
    /** @var array<int, array{height:?float, cells:array<int, array<string, mixed>>}> */
    public array $rows = [];
    /** @var array<int, string> */
    public array $merges = [];
    /** @var array<int, int> */
    public array $rowBreaks = [];

    public function __construct(string $name)
    {
        $clean = (string) preg_replace('/[\\\\\/*?:\[\]]/', '', $name);
        $clean = trim($clean);
        $this->name = $clean !== '' ? substr($clean, 0, 31) : 'Sheet1';
    }

    /**
     * @param array<int, float> $widths 0-indexed list of column widths
     */
    public function setColumns(array $widths): void
    {
        $this->colWidths = array_values($widths);
    }

    public function setRowHeight(int $row, float $height): void
    {
        if (!isset($this->rows[$row])) {
            $this->rows[$row] = ['height' => $height, 'cells' => []];
        } else {
            $this->rows[$row]['height'] = $height;
        }
    }

    /**
     * @param string|int|float|array{formula:string} $value
     */
    public function setCell(int $row, int $col, string|int|float|array $value, int $styleId = 0): void
    {
        if (!isset($this->rows[$row])) {
            $this->rows[$row] = ['height' => null, 'cells' => []];
        }
        $this->rows[$row]['cells'][$col] = [
            'value' => $value,
            'style' => $styleId,
        ];
    }

    public function mergeCells(int $r1, int $c1, int $r2, int $c2): void
    {
        $this->merges[] = xlsxColLetter($c1) . $r1 . ':' . xlsxColLetter($c2) . $r2;
    }

    public function addPageBreakAfter(int $row): void
    {
        if ($row > 0) {
            $this->rowBreaks[] = $row;
        }
    }

    public function toXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $xml .= '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
        $xml .= '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
        $xml .= '<sheetFormatPr defaultRowHeight="16"/>';

        if (!empty($this->colWidths)) {
            $xml .= '<cols>';
            foreach ($this->colWidths as $i => $w) {
                $col = $i + 1;
                $xml .= '<col min="' . $col . '" max="' . $col . '" width="' . sprintf('%.2f', $w) . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }

        ksort($this->rows);
        $xml .= '<sheetData>';
        foreach ($this->rows as $rowNum => $rowData) {
            $htAttr = $rowData['height'] !== null
                ? ' ht="' . sprintf('%.1f', $rowData['height']) . '" customHeight="1"'
                : '';
            $xml .= '<row r="' . $rowNum . '"' . $htAttr . '>';
            ksort($rowData['cells']);
            foreach ($rowData['cells'] as $colNum => $cell) {
                $ref = xlsxColLetter($colNum) . $rowNum;
                $sAttr = $cell['style'] > 0 ? ' s="' . $cell['style'] . '"' : '';
                $val = $cell['value'];

                if (is_array($val) && isset($val['formula'])) {
                    $xml .= '<c r="' . $ref . '"' . $sAttr . '><f>' . xlsxEsc((string) $val['formula']) . '</f></c>';
                } elseif (is_int($val) || is_float($val)) {
                    $xml .= '<c r="' . $ref . '"' . $sAttr . '><v>' . $val . '</v></c>';
                } else {
                    $strVal = (string) $val;
                    $preserve = ($strVal !== '' && (str_starts_with($strVal, ' ') || str_ends_with($strVal, ' ')))
                        ? ' xml:space="preserve"'
                        : '';
                    $xml .= '<c r="' . $ref . '" t="inlineStr"' . $sAttr . '><is><t' . $preserve . '>' . xlsxEsc($strVal) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';

        if (!empty($this->merges)) {
            $xml .= '<mergeCells count="' . count($this->merges) . '">';
            foreach ($this->merges as $ref) {
                $xml .= '<mergeCell ref="' . $ref . '"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '<pageMargins left="0.39" right="0.39" top="0.39" bottom="0.39" header="0.2" footer="0.2"/>';
        $xml .= '<pageSetup paperSize="9" orientation="portrait" fitToWidth="1" fitToHeight="0"/>';

        if (!empty($this->rowBreaks)) {
            $unique = array_values(array_unique($this->rowBreaks));
            sort($unique);
            $xml .= '<rowBreaks count="' . count($unique) . '" manualBreakCount="' . count($unique) . '">';
            foreach ($unique as $br) {
                $xml .= '<brk id="' . $br . '" max="16383" man="1"/>';
            }
            $xml .= '</rowBreaks>';
        }

        $xml .= '</worksheet>';
        return $xml;
    }
}

/**
 * Shared style registry matching Deogiri Times New Roman & Calibri sheets.
 * Style IDs:
 *  0: default
 *  1: Times 18 bold right
 *  2: Times 11 bold center
 *  3: Times 12 bold center
 *  4: Times 10 bold center
 *  5: Times 11 bold center + thin border
 *  6: Times 11 bold left + thin border
 *  7: Times 10 center + thin border
 *  8: Times 10 left + thin border
 *  9: Times 15 bold right
 * 10: Times 10 bold center + thin border
 * 11: Times 9.5 bold center + thin border
 * 12: Times 9.5 center + thin border
 * 13: Times 9.5 left + thin border
 * 14: Calibri 11 center
 * 15: Calibri 13 bold center
 * 16: Calibri 12 bold center
 * 17: Calibri 11 bold center
 * 18: Calibri 11 bold center + grey fill (#A6A6A6) + thin border
 * 19: Calibri 11 bold center + thin border + wrap
 * 20: Calibri 11 center + thin border + wrap
 * 21: Calibri 12 bold center + thin border
 */
function xlsxStylesXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="12">
    <font><sz val="11"/><name val="Calibri"/></font>
    <font><b/><sz val="18"/><name val="Times New Roman"/></font>
    <font><b/><sz val="11"/><name val="Times New Roman"/></font>
    <font><b/><sz val="12"/><name val="Times New Roman"/></font>
    <font><b/><sz val="10"/><name val="Times New Roman"/></font>
    <font><sz val="10"/><name val="Times New Roman"/></font>
    <font><b/><sz val="15"/><name val="Times New Roman"/></font>
    <font><b/><sz val="9.5"/><name val="Times New Roman"/></font>
    <font><sz val="9.5"/><name val="Times New Roman"/></font>
    <font><b/><sz val="13"/><name val="Calibri"/></font>
    <font><b/><sz val="12"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><name val="Calibri"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFA6A6A6"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border>
      <left style="thin"><color rgb="FF000000"/></left>
      <right style="thin"><color rgb="FF000000"/></right>
      <top style="thin"><color rgb="FF000000"/></top>
      <bottom style="thin"><color rgb="FF000000"/></bottom>
      <diagonal/>
    </border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="22">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
    <xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
    <xf numFmtId="0" fontId="6" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
    <xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="7" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="8" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="8" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="9" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="10" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="11" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="11" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="11" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="10" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>';
}

/**
 * Packages one or more XlsxSheet objects into a complete .xlsx binary string.
 *
 * @param array<int, XlsxSheet> $sheets
 */
function xlsxBuildWorkbook(array $sheets): string
{
    $files = [];
    $sheetTypes = '';
    $workbookSheets = '';
    $workbookRels = '';

    foreach ($sheets as $idx => $sheet) {
        $n = $idx + 1;
        $sheetTypes .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $workbookSheets .= '<sheet name="' . xlsxEsc($sheet->name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $workbookRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $files['xl/worksheets/sheet' . $n . '.xml'] = $sheet->toXml();
    }

    $styleRelId = count($sheets) + 1;
    $workbookRels .= '<Relationship Id="rId' . $styleRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

    $files['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . $sheetTypes
        . '</Types>';

    $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets>' . $workbookSheets . '</sheets>'
        . '</workbook>';

    $files['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . $workbookRels
        . '</Relationships>';

    $files['xl/styles.xml'] = xlsxStylesXml();

    return pureZipBuild($files);
}

/* -------------------------------------------------------------------------- */
/* Deogiri Sheet Exporters                                                    */
/* -------------------------------------------------------------------------- */

/**
 * @param array<string, mixed> $paper
 */
function xlsxWriteClassSheetTo(XlsxSheet $ws, array $paper): void
{
    $ws->setColumns([6, 15, 38, 18, 11]);
    $slices = array_values(array_filter(computeHallSlices($paper), static fn (array $s): bool => count($s['students']) > 0));
    $rowIdx = 1;

    foreach ($slices as $blockIdx => $slice) {
        if ($blockIdx > 0) {
            $ws->addPageBreakAfter($rowIdx - 1);
        }

        $ws->mergeCells($rowIdx, 1, $rowIdx, 5);
        $ws->setRowHeight($rowIdx, 24);
        $ws->setCell($rowIdx, 1, 'Hall No. ' . $slice['label'], 1);
        $rowIdx++;

        $faculty = $paper['facultyLines'] ?? SCIENCE_FACULTY_LINES;
        $headerLines = [
            ["M.S.P. Mandal's", 2],
            ['Deogiri College, Chhatrapati Sambhajinagar', 3],
            [(string) ($paper['examTitle'] ?? ''), 2],
            [(string) ($faculty[0] ?? ''), 4],
            [(string) ($faculty[1] ?? ''), 4],
            [(string) ($paper['semesterLine'] ?? ''), 2],
            [$paper['sessionName'] . '          Date : ' . $paper['date'] . '          Time : ' . $paper['time'], 4],
            ['Class: ' . strtoupper((string) $paper['className']) . '   Course Code: ' . $paper['courseCode'] . '   Course Name: ' . strtoupper((string) $paper['courseName']), 4],
        ];

        foreach ($headerLines as [$text, $style]) {
            $ws->mergeCells($rowIdx, 1, $rowIdx, 5);
            $ws->setRowHeight($rowIdx, 17);
            $ws->setCell($rowIdx, 1, $text, $style);
            $rowIdx++;
        }

        $cols = ['SR', 'PRN', 'STUDENT NAME', 'SEAT NO.', 'DESK NO.'];
        $ws->setRowHeight($rowIdx, 18);
        foreach ($cols as $ci => $label) {
            $ws->setCell($rowIdx, $ci + 1, $label, $ci === 2 ? 6 : 5);
        }
        $rowIdx++;

        foreach ($slice['students'] as $idx => $st) {
            $ws->setRowHeight($rowIdx, 16);
            $ws->setCell($rowIdx, 1, $idx + 1, 7);
            $ws->setCell($rowIdx, 2, (string) $st['prn'], 7);
            $ws->setCell($rowIdx, 3, (string) $st['name'], 8);
            $ws->setCell($rowIdx, 4, (string) $st['seatNo'], 7);
            $ws->setCell($rowIdx, 5, $slice['deskPrefix'] . ($idx + 1), 7);
            $rowIdx++;
        }
    }
}

/**
 * @param array<string, mixed> $paper
 */
function xlsxExportClassSheet(array $paper): string
{
    $ws = new XlsxSheet('Table 1');
    xlsxWriteClassSheetTo($ws, $paper);
    return xlsxBuildWorkbook([$ws]);
}

/**
 * @param array<int, array<string, mixed>> $papers
 */
function xlsxExportAllClassSheets(array $papers): string
{
    $valid = array_values(array_filter(
        $papers,
        static fn (array $p): bool => !empty($p['students']) && !empty($p['assignments'])
    ));
    if (empty($valid)) {
        return xlsxBuildWorkbook([new XlsxSheet('Empty')]);
    }

    $usedNames = [];
    $sheets = [];
    foreach ($valid as $paper) {
        $base = trim((string) preg_replace('/[\\\\\/*?:\[\]]/', '', (string) $paper['className']));
        $base = $base !== '' ? substr($base, 0, 28) : 'Class';
        $name = $base;
        $n = 2;
        while (isset($usedNames[$name])) {
            $name = substr($base, 0, 25) . ' ' . $n++;
        }
        $usedNames[$name] = true;
        $ws = new XlsxSheet($name);
        xlsxWriteClassSheetTo($ws, $paper);
        $sheets[] = $ws;
    }

    return xlsxBuildWorkbook($sheets);
}

/**
 * @param array<int, array<string, mixed>> $rooms
 * @param array{sessionName:string, date:string, time:string} $sessionInfo
 */
function xlsxExportRoomPairing(array $rooms, array $sessionInfo): string
{
    $ws = new XlsxSheet('Room A-B Benches');
    $ws->setColumns([7, 7, 15, 26, 7, 15, 26]);
    $rowIdx = 1;

    foreach ($rooms as $rIdx => $room) {
        if ($rIdx > 0) {
            $ws->addPageBreakAfter($rowIdx - 1);
        }

        $ws->mergeCells($rowIdx, 1, $rowIdx, 7);
        $ws->setRowHeight($rowIdx, 22);
        $ws->setCell($rowIdx, 1, 'Hall No. ' . $room['hallName'] . '  (' . $room['totalStudents'] . ' students)', 9);
        $rowIdx++;

        $ws->mergeCells($rowIdx, 1, $rowIdx, 7);
        $ws->setRowHeight($rowIdx, 17);
        $ws->setCell(
            $rowIdx,
            1,
            'Deogiri College, Chhatrapati Sambhajinagar  |  ' . $sessionInfo['sessionName'] . '  |  ' . $sessionInfo['date'] . '  |  ' . $sessionInfo['time'],
            4
        );
        $rowIdx++;

        $sideALabel = !empty($room['sideADepts'])
            ? 'Side A: ' . implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $room['sideADepts']))
            : 'Side A: Empty';
        $sideBLabel = !empty($room['sideBDepts'])
            ? 'Side B: ' . implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $room['sideBDepts']))
            : 'Side B: Empty';

        $ws->setRowHeight($rowIdx, 18);
        $ws->setRowHeight($rowIdx + 1, 18);
        $ws->mergeCells($rowIdx, 1, $rowIdx + 1, 1);
        $ws->mergeCells($rowIdx, 2, $rowIdx, 4);
        $ws->mergeCells($rowIdx, 5, $rowIdx, 7);

        for ($rr = $rowIdx; $rr <= $rowIdx + 1; $rr++) {
            for ($cc = 1; $cc <= 7; $cc++) {
                $ws->setCell($rr, $cc, '', 10);
            }
        }
        $ws->setCell($rowIdx, 1, 'Bench', 10);
        $ws->setCell($rowIdx, 2, $sideALabel, 10);
        $ws->setCell($rowIdx, 5, $sideBLabel, 10);

        $sub = [2 => 'Desk', 3 => 'Seat No.', 4 => 'Student Name', 5 => 'Desk', 6 => 'Seat No.', 7 => 'Student Name'];
        foreach ($sub as $col => $lbl) {
            $ws->setCell($rowIdx + 1, $col, $lbl, 10);
        }
        $rowIdx += 2;

        $totalBenches = (int) $room['totalBenches'];
        for ($i = 0; $i < $totalBenches; $i++) {
            $a = $room['sideASeats'][$i] ?? null;
            $b = $room['sideBSeats'][$i] ?? null;
            $ws->setRowHeight($rowIdx, 16);
            $ws->setCell($rowIdx, 1, $i + 1, 11);
            $ws->setCell($rowIdx, 2, $a ? (string) $a['deskNo'] : '', 11);
            $ws->setCell($rowIdx, 3, $a ? (string) $a['student']['seatNo'] : '', 12);
            $ws->setCell($rowIdx, 4, $a ? (string) $a['student']['name'] : '', 13);
            $ws->setCell($rowIdx, 5, $b ? (string) $b['deskNo'] : '', 11);
            $ws->setCell($rowIdx, 6, $b ? (string) $b['student']['seatNo'] : '', 12);
            $ws->setCell($rowIdx, 7, $b ? (string) $b['student']['name'] : '', 13);
            $rowIdx++;
        }
    }

    return xlsxBuildWorkbook([$ws]);
}

/**
 * Exports Jumbo Seating Plan OR Daily Report with live Excel SUM() formulas.
 *
 * @param array<int, array<string, mixed>> $papers
 * @param array{mode:string, includeSrNo:bool, sessionLine:string, semesterLine:string, facultyLines:array{0:string,1:string}} $opts
 */
function xlsxExportJumbo(array $papers, array $opts): string
{
    $isDaily = $opts['mode'] === 'daily-report';
    $includeSrNo = (bool) $opts['includeSrNo'];
    $ws = new XlsxSheet($isDaily ? 'Daily Report' : 'Seating Plan');

    $srOffset = $includeSrNo ? 1 : 0;
    $totalCols = ($isDaily ? 5 : 6) + $srOffset;

    $cols = [];
    if ($includeSrNo) {
        $cols[] = 6;
    }
    $cols[] = 20;
    $cols[] = 36;
    $cols[] = 10;
    if ($isDaily) {
        $cols[] = 15;
        $cols[] = 11;
    } else {
        $cols[] = 16;
        $cols[] = 16;
        $cols[] = 14;
    }
    $ws->setColumns($cols);

    $topLines = [
        ["M.S.P. Mandal's", 14],
        ['Deogiri College, Chhatrapati Sambhajinagar', 15],
        ['Theory End Semester Examination (UG) OCT. / NOV. 2026', 16],
        ['SEATING ARRANGEMENT', 16],
        [$opts['facultyLines'][0], 17],
        [$opts['facultyLines'][1], 17],
        [$opts['semesterLine'], 15],
    ];

    $rowIdx = 1;
    foreach ($topLines as [$text, $style]) {
        $ws->mergeCells($rowIdx, 1, $rowIdx, $totalCols);
        $ws->setRowHeight($rowIdx, 18);
        $ws->setCell($rowIdx, 1, $text, $style);
        $rowIdx++;
    }

    // Grey session bar (#A6A6A6)
    $ws->mergeCells($rowIdx, 1, $rowIdx, $totalCols);
    $ws->setRowHeight($rowIdx, 20);
    for ($cc = 1; $cc <= $totalCols; $cc++) {
        $ws->setCell($rowIdx, $cc, $cc === 1 ? $opts['sessionLine'] : '', 18);
    }
    $rowIdx++;

    if ($isDaily) {
        $headers = [];
        if ($includeSrNo) {
            $headers[] = 'Sr.';
        }
        array_push($headers, 'Class', 'Course Code and Course Name', 'Strength', 'Hall', 'Capacity');
        $ws->setRowHeight($rowIdx, 22);
        foreach ($headers as $i => $h) {
            $ws->setCell($rowIdx, $i + 1, $h, 19);
        }
        $rowIdx++;
    } else {
        $ws->setRowHeight($rowIdx, 22);
        $ws->setRowHeight($rowIdx + 1, 18);
        for ($rr = $rowIdx; $rr <= $rowIdx + 1; $rr++) {
            for ($cc = 1; $cc <= $totalCols; $cc++) {
                $ws->setCell($rr, $cc, '', 19);
            }
        }
        if ($includeSrNo) {
            $ws->mergeCells($rowIdx, 1, $rowIdx + 1, 1);
            $ws->setCell($rowIdx, 1, 'Sr.', 19);
        }
        $ws->mergeCells($rowIdx, 1 + $srOffset, $rowIdx + 1, 1 + $srOffset);
        $ws->setCell($rowIdx, 1 + $srOffset, 'Class', 19);

        $ws->mergeCells($rowIdx, 2 + $srOffset, $rowIdx + 1, 2 + $srOffset);
        $ws->setCell($rowIdx, 2 + $srOffset, 'Course Code and Course Name', 19);

        $ws->mergeCells($rowIdx, 3 + $srOffset, $rowIdx + 1, 3 + $srOffset);
        $ws->setCell($rowIdx, 3 + $srOffset, 'Strength', 19);

        $ws->mergeCells($rowIdx, 4 + $srOffset, $rowIdx, 5 + $srOffset);
        $ws->setCell($rowIdx, 4 + $srOffset, 'Seat Numbers', 19);
        $ws->setCell($rowIdx + 1, 4 + $srOffset, 'From', 19);
        $ws->setCell($rowIdx + 1, 5 + $srOffset, 'To', 19);

        $ws->mergeCells($rowIdx, 6 + $srOffset, $rowIdx + 1, 6 + $srOffset);
        $ws->setCell($rowIdx, 6 + $srOffset, 'Hall', 19);
        $rowIdx += 2;
    }

    $dataStartRow = $rowIdx;
    $srCounter = 0;

    foreach ($papers as $paper) {
        if (empty($paper['includedInJumbo'])) {
            continue;
        }
        $rows = getPaperSummaryRows($paper);
        if (empty($rows)) {
            continue;
        }

        $srCounter++;
        $startRow = $rowIdx;
        $endRow = $rowIdx + count($rows) - 1;
        $strength = getPaperStrength($paper);

        foreach ($rows as $idx => $hr) {
            $ws->setRowHeight($rowIdx, 18);
            for ($cc = 1; $cc <= $totalCols; $cc++) {
                $isBoldCol = ($cc === 1 + $srOffset || $cc === 3 + $srOffset);
                $ws->setCell($rowIdx, $cc, '', $isBoldCol ? 19 : 20);
            }
            if ($idx === 0) {
                if ($includeSrNo) {
                    $ws->setCell($rowIdx, 1, $srCounter, 20);
                }
                $ws->setCell($rowIdx, 1 + $srOffset, (string) $paper['className'], 19);
                $ws->setCell($rowIdx, 2 + $srOffset, $paper['courseCode'] . '  ' . $paper['courseName'], 20);
                $ws->setCell($rowIdx, 3 + $srOffset, $strength, 19);
            }
            if ($isDaily) {
                $ws->setCell($rowIdx, 4 + $srOffset, (string) $hr['hall'], 20);
                $ws->setCell($rowIdx, 5 + $srOffset, (int) $hr['count'], 20);
            } else {
                $ws->setCell($rowIdx, 4 + $srOffset, (string) $hr['fromSeat'], 20);
                $ws->setCell($rowIdx, 5 + $srOffset, (string) $hr['toSeat'], 20);
                $ws->setCell($rowIdx, 6 + $srOffset, (string) $hr['hall'], 20);
            }
            $rowIdx++;
        }

        if (count($rows) > 1) {
            if ($includeSrNo) {
                $ws->mergeCells($startRow, 1, $endRow, 1);
            }
            $ws->mergeCells($startRow, 1 + $srOffset, $endRow, 1 + $srOffset);
            $ws->mergeCells($startRow, 2 + $srOffset, $endRow, 2 + $srOffset);
            $ws->mergeCells($startRow, 3 + $srOffset, $endRow, 3 + $srOffset);
        }
    }

    $dataEndRow = max($dataStartRow, $rowIdx - 1);
    $strengthCol = xlsxColLetter(3 + $srOffset);
    $capCol = xlsxColLetter(5 + $srOffset);

    $ws->setRowHeight($rowIdx, 22);
    for ($cc = 1; $cc <= $totalCols; $cc++) {
        $ws->setCell($rowIdx, $cc, '', 21);
    }
    $ws->setCell($rowIdx, 2 + $srOffset, 'TOTAL', 21);
    $ws->setCell($rowIdx, 3 + $srOffset, ['formula' => "SUM({$strengthCol}{$dataStartRow}:{$strengthCol}{$dataEndRow})"], 21);
    if ($isDaily) {
        $ws->setCell($rowIdx, 5 + $srOffset, ['formula' => "SUM({$capCol}{$dataStartRow}:{$capCol}{$dataEndRow})"], 21);
    }

    return xlsxBuildWorkbook([$ws]);
}

/* -------------------------------------------------------------------------- */
/* Pure-PHP Class Hall Excel Parser (for dropping BCS HALL.xlsx into Jumbo)   */
/* -------------------------------------------------------------------------- */

/**
 * Parses an already-generated class hall .xlsx file (like BCS HALL.xlsx)
 * into a summary PaperRecord for the Jumbo/Daily Report builder.
 *
 * @return array<string, mixed>
 */
function xlsxParseClassFile(string $binary, string $fileName): array
{
    $zip = pureZipRead($binary);
    if (empty($zip)) {
        throw new RuntimeException('Could not read Excel archive: ' . $fileName);
    }

    // Load shared strings if present
    $sharedStrings = [];
    if (isset($zip['xl/sharedStrings.xml'])) {
        $sstXml = @simplexml_load_string($zip['xl/sharedStrings.xml']);
        if ($sstXml !== false) {
            foreach ($sstXml->si as $si) {
                $parts = [];
                if (isset($si->t)) {
                    $parts[] = (string) $si->t;
                } elseif (isset($si->r)) {
                    foreach ($si->r as $run) {
                        $parts[] = (string) $run->t;
                    }
                }
                $sharedStrings[] = implode('', $parts);
            }
        }
    }

    // Pick first worksheet XML
    $sheetXmlStr = $zip['xl/worksheets/sheet1.xml'] ?? null;
    if ($sheetXmlStr === null) {
        foreach ($zip as $path => $content) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $path)) {
                $sheetXmlStr = $content;
                break;
            }
        }
    }
    if ($sheetXmlStr === null) {
        throw new RuntimeException('No worksheet found in Excel file: ' . $fileName);
    }

    $wsXml = @simplexml_load_string($sheetXmlStr);
    if ($wsXml === false) {
        throw new RuntimeException('Invalid worksheet XML in: ' . $fileName);
    }

    $className = (string) preg_replace('/\.xlsx?$/i', '', $fileName);
    $courseCode = '';
    $courseName = '';
    $date = '30 October 2026';
    $time = '10:00 AM to 11.00 AM';

    $currentHall = '';
    $currentSeats = [];
    $summaryRows = [];

    $flushHall = static function () use (&$currentHall, &$currentSeats, &$summaryRows): void {
        if ($currentHall !== '' && count($currentSeats) > 0) {
            $summaryRows[] = [
                'hall' => $currentHall,
                'fromSeat' => $currentSeats[0],
                'toSeat' => $currentSeats[count($currentSeats) - 1],
                'count' => count($currentSeats),
            ];
        }
        $currentSeats = [];
    };

    if (isset($wsXml->sheetData->row)) {
        foreach ($wsXml->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string) ($c['r'] ?? '');
                $colIdx = $ref !== '' ? xlsxColIndexFromRef($ref) : (count($cells) + 1);
                $type = (string) ($c['t'] ?? '');
                $val = '';
                if ($type === 's') {
                    $sIdx = (int) ($c->v ?? 0);
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($c->is->t)) {
                        $val = (string) $c->is->t;
                    } elseif (isset($c->is->r)) {
                        $buf = '';
                        foreach ($c->is->r as $run) {
                            $buf .= (string) $run->t;
                        }
                        $val = $buf;
                    }
                } else {
                    $val = (string) ($c->v ?? '');
                }
                $cells[$colIdx] = trim($val);
            }

            $first = $cells[1] ?? '';
            if (preg_match('/^Hall\s*No\.?/i', $first)) {
                $flushHall();
                $currentHall = trim((string) preg_replace('/^Hall\s*No\.?\s*/i', '', $first));
                continue;
            }
            if (stripos($first, 'Class:') !== false) {
                if (preg_match('/Class:\s*(.+?)\s+Course Code:/i', $first, $cm)) {
                    $className = trim($cm[1]);
                }
                if (preg_match('/Course Code:\s*(\S+)/i', $first, $codeM)) {
                    $courseCode = trim($codeM[1]);
                }
                if (preg_match('/Course Name:\s*(.+)$/i', $first, $nameM)) {
                    $courseName = trim($nameM[1]);
                }
                continue;
            }
            if (preg_match('/Date\s*:/i', $first)) {
                if (preg_match('/Date\s*:\s*(.+?)(?=\s+Time|$)/i', $first, $dm)) {
                    $date = trim($dm[1]);
                }
                if (preg_match('/Time\s*:\s*(.+)$/i', $first, $tm)) {
                    $time = trim($tm[1]);
                }
                continue;
            }

            $seat = $cells[4] ?? '';
            if (is_numeric($first) && (int) $first > 0 && preg_match('/^[A-Z]{2,}[A-Z0-9]{4,}$/', $seat)) {
                $currentSeats[] = $seat;
            }
        }
    }
    $flushHall();

    $total = 0;
    foreach ($summaryRows as $sr) {
        $total += (int) $sr['count'];
    }

    return [
        'id' => 'xlsx-' . (int) (microtime(true) * 1000) . '-' . bin2hex(random_bytes(3)),
        'fileName' => $fileName,
        'className' => $className,
        'courseCode' => $courseCode !== '' ? $courseCode : 'IMPORTED',
        'courseName' => $courseName !== '' ? $courseName : $fileName,
        'examTitle' => 'End Semester Examination (UG) October/ November-2026',
        'semesterLine' => 'First Year Semester I (Regular)',
        'sessionName' => 'Morning Session',
        'date' => $date,
        'time' => $time,
        'facultyLines' => SCIENCE_FACULTY_LINES,
        'students' => [],
        'assignments' => [],
        'includedInJumbo' => true,
        'strengthOverride' => $total,
        'summaryRows' => $summaryRows,
    ];
}
