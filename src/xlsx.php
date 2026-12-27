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
    foreach ($files as $name => $content) {
        $name = ltrim(str_replace('\\', '/', $name), '/');
        $payload = gzdeflate($content, 6);
        $method = $payload === false ? 0 : 8;
        if (!$method) $payload = $content;

        // Both headers share version, flags, compression, timestamp, CRC, sizes and lengths.
        $fields = pack('vvvvvVVVvv', 20, 0, $method, 0, 0x5421,
            crc32($content), strlen($payload), strlen($content), strlen($name), 0);
        $centralDir .= pack('Vv', 0x02014B50, 20) . $fields
            . pack('vvvVV', 0, 0, 0, 0, strlen($data)) . $name;
        $data .= pack('V', 0x04034B50) . $fields . $name . $payload;
    }
    return $data . $centralDir . pack('VvvvvVVv', 0x06054B50, 0, 0,
        count($files), count($files), strlen($centralDir), strlen($data), 0);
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
    $end = strrpos($binary, "PK\x05\x06");
    if ($end === false || $end + 22 > $len) return [];
    $dir = unpack('vcount/x4/Vstart', $binary, $end + 10);
    $pos = $dir['start'];
    for ($i = 0; $i < $dir['count'] && $pos + 46 <= $len; $i++) {
        if (substr($binary, $pos, 4) !== "PK\x01\x02") break;
        $h = unpack('vmethod/x8/Vsize/x4/vname/vextra/vcomment/x8/Vlocal', $binary, $pos + 10);
        $name = substr($binary, $pos + 46, $h['name']);
        $pos += 46 + $h['name'] + $h['extra'] + $h['comment'];
        $offset = $h['local'] + 30;
        if ($offset > $len) continue;
        $offset += array_sum(unpack('v2', $binary, $offset - 4));
        if ($offset + $h['size'] > $len) continue;
        $data = substr($binary, $offset, $h['size']);
        if ($h['method'] === 0) $entries[$name] = $data;
        if ($h['method'] === 8 && ($raw = @gzinflate($data)) !== false) $entries[$name] = $raw;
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
    if ($colIndex1 >= 1 && $colIndex1 <= 26) return chr(64 + $colIndex1);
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
    private string $sheetData = '';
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

    public function row(int $row, int $height, array $values, int|array $styles): void {
        // Writers emit complete rows in order. Keep only XML, no intermediate cell tree.
        $xml = '<row r="' . $row . '" ht="' . $height . '.0" customHeight="1">';
        foreach ($values as $i => $value) {
            $ref = xlsxColLetter($i + 1) . $row;
            $style = is_array($styles) ? $styles[$i] : $styles;
            $cell = '<c r="' . $ref . '"';
            $attr = $style ? ' s="' . $style . '"' : '';
            if (is_array($value)) {
                $xml .= $cell . $attr . '><f>' . xlsxEsc($value['formula']) . '</f></c>';
            } elseif (is_int($value) || is_float($value)) {
                $xml .= $cell . $attr . '><v>' . $value . '</v></c>';
            } else {
                $space = str_starts_with($value, ' ') || str_ends_with($value, ' ') ? ' xml:space="preserve"' : '';
                $xml .= $cell . ' t="inlineStr"' . $attr . '><is><t' . $space . '>' . xlsxEsc($value) . '</t></is></c>';
            }
        }
        $this->sheetData .= $xml . '</row>';
    }

    public function title(int $row, int $height, string $text, int $style): void {
        $this->mergeCells($row, 1, $row, count($this->colWidths));
        $this->row($row, $height, [$text], $style);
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

        $xml .= '<sheetData>' . $this->sheetData . '</sheetData>';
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

        return $xml . '</worksheet>';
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
    // Index is the style ID used by the worksheet writers.
    static $xml;
    if (isset($xml)) return $xml;
    $formats = [
        // font, border, alignment, fill, wrap
        [1,0,'right'], [2,0], [3,0], [4,0], [2,1], [2,1,'left'], [5,1],
        [5,1,'left'], [6,0,'right'], [4,1], [7,1], [8,1], [8,1,'left'],
        [0,0], [9,0], [10,0], [11,0], [11,1,'center',2],
        [11,1,'center',0,true], [0,1,'center',0,true], [10,1],
    ];
    $styles = '';
    foreach ($formats as $format) {
        [$font, $border, $align, $fill, $wrap] = $format + [2 => 'center', 3 => 0, 4 => false];
        $styles .= sprintf('    <xf numFmtId="0" fontId="%d" fillId="%d" borderId="%d" xfId="0" applyFont="1"%s%s applyAlignment="1"><alignment horizontal="%s" vertical="center"%s/></xf>',
            $font, $fill, $border, $fill ? ' applyFill="1"' : '',
            $border ? ' applyBorder="1"' : '', $align, $wrap ? ' wrapText="1"' : '') . "\n";
    }
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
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
' . $styles . '  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>';
    return $xml;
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

        $ws->title($rowIdx++, 24, 'Hall No. ' . $slice['label'], 1);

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

        foreach ($headerLines as [$text, $style]) $ws->title($rowIdx++, 17, $text, $style);
        $ws->row($rowIdx++, 18, ['SR', 'PRN', 'STUDENT NAME', 'SEAT NO.', 'DESK NO.'], [5,5,6,5,5]);
        foreach ($slice['students'] as $idx => $st) {
            $ws->row($rowIdx++, 16, [
                $idx + 1, (string)$st['prn'], $st['name'], $st['seatNo'], $slice['deskPrefix'] . ($idx + 1)
            ], [7,7,8,7,7]);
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

        $ws->title($rowIdx++, 22, "Hall No. {$room['hallName']}  ({$room['totalStudents']} students)", 9);
        $ws->title($rowIdx++, 17, implode('  |  ', [
            'Deogiri College, Chhatrapati Sambhajinagar', $sessionInfo['sessionName'], $sessionInfo['date'], $sessionInfo['time']
        ]), 4);
        $ws->mergeCells($rowIdx, 1, $rowIdx + 1, 1);
        $headers = ['Bench'];
        foreach (['A' => 2, 'B' => 5] as $side => $column) {
            $ws->mergeCells($rowIdx, $column, $rowIdx, $column + 2);
            array_push($headers, "Side $side: " . departmentLabel($room["side{$side}Depts"]), '', '');
        }
        $ws->row($rowIdx++, 18, $headers, 10);
        $labels = ['Desk', 'Seat No.', 'Student Name'];
        $ws->row($rowIdx++, 18, ['', ...$labels, ...$labels], 10);
        for ($i = 0; $i < $room['totalBenches']; $i++) {
            $values = [$i + 1];
            foreach (['sideASeats', 'sideBSeats'] as $key) {
                $seat = $room[$key][$i] ?? [];
                array_push($values, $seat['deskNo'] ?? '', $seat['student']['seatNo'] ?? '', $seat['student']['name'] ?? '');
            }
            $ws->row($rowIdx++, 16, $values, [11,11,12,13,11,12,13]);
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

    $totalCols = ($isDaily ? 5 : 6) + (int)$includeSrNo;

    $cols = $includeSrNo ? [6,20,36,10] : [20,36,10];
    $ws->setColumns(array_merge($cols, $isDaily ? [15,11] : [16,16,14]));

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
    foreach ($topLines as [$text, $style]) $ws->title($rowIdx++, 18, $text, $style);
    $ws->mergeCells($rowIdx, 1, $rowIdx, $totalCols);
    $ws->row($rowIdx++, 20, array_pad([$opts['sessionLine']], $totalCols, ''), 18);

    $head = reportHeaders($includeSrNo);
    $fixed = count($head);
    if ($isDaily) {
        $ws->row($rowIdx++, 22, [...$head, 'Hall', 'Capacity'], 19);
    } else {
        for ($col = 1; $col <= $fixed; $col++) $ws->mergeCells($rowIdx, $col, $rowIdx + 1, $col);
        $ws->mergeCells($rowIdx, $fixed + 1, $rowIdx, $fixed + 2);
        $ws->mergeCells($rowIdx, $totalCols, $rowIdx + 1, $totalCols);
        $ws->row($rowIdx++, 22, [...$head, 'Seat Numbers', '', 'Hall'], 19);
        $ws->row($rowIdx++, 18, [...array_fill(0, $fixed, ''), 'From', 'To', ''], 19);
    }

    $start = $rowIdx;
    $number = 0;
    $styles = array_fill(0, $totalCols, 20);
    $styles[$fixed-3] = $styles[$fixed-1] = 19;
    foreach (reportEntries($papers) as ['paper' => $paper, 'rows' => $rows, 'strength' => $strength]) {
        $first = $rowIdx;
        $prefix = [$paper['className'], $paper['courseCode'] . '  ' . $paper['courseName'], $strength];
        if ($includeSrNo) array_unshift($prefix, ++$number);
        foreach ($rows as $hr) {
            $details = $isDaily ? [$hr['hall'], (int)$hr['count']] : [$hr['fromSeat'], $hr['toSeat'], $hr['hall']];
            $ws->row($rowIdx++, 18, array_merge($prefix, $details), $styles);
            $prefix = array_fill(0, $fixed, '');
        }
        if (count($rows) > 1) {
            for ($col = 1; $col <= $fixed; $col++) $ws->mergeCells($first, $col, $rowIdx - 1, $col);
        }
    }
    $end = max($start, $rowIdx - 1);
    $total = array_fill(0, $totalCols, '');
    $total[$fixed-2] = 'TOTAL';
    foreach ($isDaily ? [$fixed, $totalCols] : [$fixed] as $col) {
        $letter = xlsxColLetter($col);
        $total[$col-1] = ['formula' => "SUM($letter$start:$letter$end)"];
    }
    $ws->row($rowIdx, 22, $total, 21);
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

    $text = static function ($node): string {
        if (isset($node->t)) return (string)$node->t;
        $value = '';
        foreach ($node->r as $run) $value .= $run->t;
        return $value;
    };
    $sharedStrings = [];
    $sst = @simplexml_load_string($zip['xl/sharedStrings.xml'] ?? '');
    if ($sst !== false) foreach ($sst->si as $si) $sharedStrings[] = $text($si);

    $sheets = preg_grep('#^xl/worksheets/sheet\d+\.xml$#', array_keys($zip));
    if (!$sheets) throw new RuntimeException('No worksheet found in Excel file: ' . $fileName);
    $wsXml = @simplexml_load_string($zip['xl/worksheets/sheet1.xml'] ?? $zip[reset($sheets)]);
    if ($wsXml === false) throw new RuntimeException('Invalid worksheet XML in: ' . $fileName);

    $className = (string) preg_replace('/\.xlsx?$/i', '', $fileName);
    $courseCode = '';
    $courseName = '';
    $date = '30 October 2026';
    $time = '10:00 AM to 11.00 AM';

    $summaryRows = [];
    $hall = '';
    $index = -1;
    foreach ($wsXml->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $col = isset($c['r']) ? xlsxColIndexFromRef((string)$c['r']) : count($cells) + 1;
            if ($col !== 1 && $col !== 4) {
                $cells[$col] = '';
                continue;
            }
            $cells[$col] = trim(match ((string)$c['t']) {
                's' => $sharedStrings[(int)$c->v] ?? '',
                'inlineStr' => $text($c->is),
                default => (string)$c->v,
            });
        }
        $first = $cells[1] ?? '';
        $seat = $cells[4] ?? '';
        if (preg_match('/^Hall\s*No\.?\s*(.*)/i', $first, $m)) {
            $hall = trim($m[1]);
            $index = count($summaryRows);
        } elseif (stripos($first, 'Class:') !== false) {
            if (preg_match('/Class:\s*(.+?)\s+Course Code:/i', $first, $m)) $className = trim($m[1]);
            if (preg_match('/Course Code:\s*(\S+)/i', $first, $m)) $courseCode = $m[1];
            if (preg_match('/Course Name:\s*(.+)$/i', $first, $m)) $courseName = trim($m[1]);
        } elseif (preg_match('/Date\s*:/i', $first)) {
            if (preg_match('/Date\s*:\s*(.+?)(?=\s+Time|$)/i', $first, $m)) $date = trim($m[1]);
            if (preg_match('/Time\s*:\s*(.+)$/i', $first, $m)) $time = trim($m[1]);
        } elseif ($hall !== '' && is_numeric($first) && (int)$first > 0 && preg_match('/^[A-Z]{2,}[A-Z0-9]{4,}$/', $seat)) {
            $summaryRows[$index] ??= ['hall'=>$hall, 'fromSeat'=>$seat, 'toSeat'=>$seat, 'count'=>0];
            $summaryRows[$index]['toSeat'] = $seat;
            $summaryRows[$index]['count']++;
        }
    }
    $total = array_sum(array_column($summaryRows, 'count'));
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
