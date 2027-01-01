<?php
declare(strict_types=1);
require_once __DIR__ . '/allocator.php';
require_once __DIR__ . '/data.php';
function pureZipBuild(array $files): string {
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
function pureZipRead(string $binary): array {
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
function xlsxEsc(string $text): string {
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
const XML_HEADER = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
const OFFICE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const SHEET_NS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="'.OFFICE.'"';
final class XlsxSheet {
    private string $sheetData = '';
    private array $merges = [], $breaks = [];
    public int $next = 1;
    public function __construct(public string $name, private array $widths = []) {}
    public function row(int $height, array $values, int|array $styles): void {
        $row = $this->next++;
        $xml = '<row r="' . $row . '" ht="' . $height . '.0" customHeight="1">';
        foreach ($values as $i => $value) {
            $ref = chr(65 + $i) . $row;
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
    function title($height, $text, $style) {
        $this->merge(1,count($this->widths));
        $this->row($height,[$text],$style);
    }
    function merge($col, $last, $height = 1) {
        $ref = chr(64+$col).$this->next.':'.chr(64+$last).($this->next+$height-1);
        $this->merges[] = '<mergeCell ref="'.$ref.'"/>';
    }
    function page($height, $title, $style) {
        if ($this->next > 1) $this->breaks[] = '<brk id="'.($this->next-1).'" max="16383" man="1"/>';
        $this->title($height,$title,$style);
    }
    function toXml() {
        $cols = '';
        foreach ($this->widths as $i=>$width)
            $cols .= sprintf('<col min="%1$d" max="%1$d" width="%2$.2f" customWidth="1"/>',$i+1,$width);
        $merges = count($this->merges);
        $breaks = count($this->breaks);
        return XML_HEADER."\n<worksheet ".SHEET_NS.'><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<sheetViews><sheetView workbookViewId="0"/></sheetViews><sheetFormatPr defaultRowHeight="16"/>'
            .($cols ? "<cols>$cols</cols>" : '')."<sheetData>{$this->sheetData}</sheetData>"
            .($merges ? '<mergeCells count="'.$merges.'">'.implode($this->merges).'</mergeCells>' : '')
            .'<pageMargins left="0.39" right="0.39" top="0.39" bottom="0.39" header="0.2" footer="0.2"/>'
            .'<pageSetup paperSize="9" orientation="portrait" fitToWidth="1" fitToHeight="0"/>'
            .($breaks ? '<rowBreaks count="'.$breaks.'" manualBreakCount="'.$breaks.'">'.implode($this->breaks).'</rowBreaks>' : '')
            .'</worksheet>';
    }
}
function xlsxStylesXml(): string {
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
    $fonts = '';
    foreach ([11,18,11,12,10,10,15,9.5,9.5,13,12,11] as $id=>$size) {
        $family = $id && $id < 9 ? 'Times New Roman' : 'Calibri';
        $bold = in_array($id,[0,5,8]) ? '' : '<b/>';
        $fonts .= sprintf('    <font>%s<sz val="%s"/><name val="%s"/></font>',$bold,$size,$family)."\n";
    }
    return $xml = XML_HEADER.'
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="12">
'.$fonts.'  </fonts>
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
}
function xlsxBuildWorkbook(array $sheets): string {
    $rel = fn($id,$type,$path) => '<Relationship Id="rId'.$id.'" Type="'.OFFICE.'/'.$type.'" Target="'.$path.'"/>';
    $rels = fn($body) => XML_HEADER.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$body.'</Relationships>';
    $type = fn($path,$kind) => '<Override PartName="/xl/'.$path.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.'.$kind.'+xml"/>';
    $types = $names = $links = '';
    foreach (array_values($sheets) as $idx=>$sheet) {
        $n = $idx+1;
        $path = "worksheets/sheet$n.xml";
        $types .= $type($path,'worksheet');
        $names .= '<sheet name="'.xlsxEsc($sheet->name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
        $links .= $rel($n,'worksheet',$path);
        $files["xl/$path"] = $sheet->toXml();
    }
    $files['[Content_Types].xml'] = XML_HEADER.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        .'<Default Extension="xml" ContentType="application/xml"/>'
        .$type('workbook.xml','sheet.main').$type('styles.xml','styles').$types.'</Types>';
    $files['_rels/.rels'] = $rels($rel(1,'officeDocument','xl/workbook.xml'));
    $files['xl/workbook.xml'] = XML_HEADER.'<workbook '.SHEET_NS."><sheets>$names</sheets></workbook>";
    $files['xl/_rels/workbook.xml.rels'] = $rels($links.$rel(count($sheets)+1,'styles','styles.xml'));
    $files['xl/styles.xml'] = xlsxStylesXml();
    return pureZipBuild($files);
}
function classSheet($paper,$name='Table 1') {
    $ws = new XlsxSheet($name,[6,15,38,18,11]);
    foreach (computeHallSlices($paper) as $slice) {
        if (!$slice['students']) continue;
        $ws->page(24,'Hall No. '.$slice['label'],1);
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
        foreach ($headerLines as [$text, $style]) $ws->title(17, $text, $style);
        $ws->row(18, ATTENDANCE_COLUMNS, [5,5,6,5,5]);
        foreach (attendanceRows($slice['students'], $slice['deskPrefix'], $slice['assignment']['deskOffset'] ?? 0) as $row) {
            $ws->row(16, $row, [7,7,8,7,7]);
        }
    }
    return $ws;
}
function xlsxExportClassSheet($paper) { return xlsxBuildWorkbook([classSheet($paper)]); }
function xlsxExportAllClassSheets($papers) {
    $sheets = [];
    foreach ($papers as $paper) {
        if (!$paper['students'] || !$paper['assignments']) continue;
        $base = substr(trim(str_replace(str_split('\\/*?:[]'),'',$paper['className'])),0,28);
        $name = $base = $base === '' ? 'Class' : $base;
        for ($n=2; isset($sheets[$name]); $n++) $name = substr($base,0,25).' '.$n;
        $sheets[$name] = classSheet($paper,$name);
    }
    return xlsxBuildWorkbook($sheets ?: [new XlsxSheet('Empty')]);
}
function xlsxExportRoomPairing($rooms,$sessionInfo) {
    $ws = new XlsxSheet('Room A-B Benches',[7,7,15,26,7,15,26]);
    foreach ($rooms as $room) {
        $ws->page(22,"Hall No. {$room['hallName']}  ({$room['totalStudents']} students)",9);
        $ws->title(17,implode('  |  ',['Deogiri College, Chhatrapati Sambhajinagar',$sessionInfo['sessionName'],$sessionInfo['date'],$sessionInfo['time']]),4);
        $ws->merge(1,1,2);
        $headers = ['Bench'];
        foreach (['A'=>2,'B'=>5] as $side=>$column) {
            $ws->merge($column,$column+2);
            array_push($headers,"Side $side: ".departmentLabel($room["side{$side}Depts"]),'','');
        }
        $ws->row(18,$headers,10);
        $ws->row(18,['',...BENCH_COLUMNS,...BENCH_COLUMNS],10);
        foreach (benchRows($room) as $row) $ws->row(16,$row,[11,11,12,13,11,12,13]);
    }
    return xlsxBuildWorkbook([$ws]);
}
function xlsxExportJumbo(array $papers, array $opts): string {
    $isDaily = $opts['mode'] === 'daily-report';
    $includeSrNo = (bool) $opts['includeSrNo'];
    $cols = array_merge($includeSrNo ? [6] : [],[20,36,10],$isDaily ? [15,11] : [16,16,14]);
    $ws = new XlsxSheet($isDaily ? 'Daily Report' : 'Seating Plan',$cols);
    $totalCols = count($cols);
    $topLines = [
        ["M.S.P. Mandal's", 14],
        ['Deogiri College, Chhatrapati Sambhajinagar', 15],
        ['Theory End Semester Examination (UG) OCT. / NOV. 2026', 16],
        ['SEATING ARRANGEMENT', 16],
        [$opts['facultyLines'][0], 17],
        [$opts['facultyLines'][1], 17],
        [$opts['semesterLine'], 15],
    ];
    foreach ($topLines as [$text, $style]) $ws->title(18, $text, $style);
    $ws->merge(1,$totalCols);
    $ws->row(20, array_pad([$opts['sessionLine']], $totalCols, ''), 18);
    $head = reportHeaders($includeSrNo);
    $fixed = count($head);
    if ($isDaily) {
        $ws->row(22, [...$head, 'Hall', 'Capacity'], 19);
    } else {
        for ($col = 1; $col <= $fixed; $col++) $ws->merge($col,$col,2);
        $ws->merge($fixed+1,$fixed+2);
        $ws->merge($totalCols,$totalCols,2);
        $ws->row(22, [...$head, 'Seat Numbers', '', 'Hall'], 19);
        $ws->row(18, [...array_fill(0, $fixed, ''), 'From', 'To', ''], 19);
    }
    $start = $ws->next;
    $number = 0;
    $styles = array_fill(0, $totalCols, 20);
    $styles[$fixed-3] = $styles[$fixed-1] = 19;
    foreach (reportEntries($papers) as ['paper' => $paper, 'rows' => $rows, 'strength' => $strength]) {
        if (count($rows)>1) for ($col=1; $col<=$fixed; $col++) $ws->merge($col,$col,count($rows));
        $prefix = [$paper['className'], $paper['courseCode'] . '  ' . $paper['courseName'], $strength];
        if ($includeSrNo) array_unshift($prefix, ++$number);
        foreach ($rows as $hr) {
            $details = $isDaily ? [$hr['hall'], (int)$hr['count']] : [$hr['fromSeat'], $hr['toSeat'], $hr['hall']];
            $ws->row(18, array_merge($prefix, $details), $styles);
            $prefix = array_fill(0, $fixed, '');
        }
    }
    $end = max($start, $ws->next - 1);
    $total = array_fill(0, $totalCols, '');
    $total[$fixed-2] = 'TOTAL';
    foreach ($isDaily ? [$fixed, $totalCols] : [$fixed] as $col) {
        $letter = chr(64+$col);
        $total[$col-1] = ['formula' => "SUM($letter$start:$letter$end)"];
    }
    $ws->row(22, $total, 21);
    return xlsxBuildWorkbook([$ws]);
}
function xlsxText($node): string {
    $text = (string)$node->t;
    foreach ($node->r as $run) $text .= $run->t;
    return $text;
}
function xlsxStrings($zip): array {
    $shared = @simplexml_load_string($zip['xl/sharedStrings.xml'] ?? '', SimpleXMLElement::class, LIBXML_NONET);
    $strings = [];
    if ($shared) foreach ($shared->si as $si) $strings[] = xlsxText($si);
    return $strings;
}
function xlsxCells($row,$strings,$columns): array {
    $cells = array_fill_keys($columns,'');
    $i = 0;
    foreach ($row->c as $cell) {
        $col = isset($cell['r']) ? rtrim(strtoupper((string)$cell['r']),'0123456789') : chr(65+$i);
        $i++;
        if (isset($cells[$col])) $cells[$col] = trim(match ((string)$cell['t']) {
            's' => $strings[(int)$cell->v] ?? '',
            'inlineStr' => xlsxText($cell->is),
            default => (string)$cell->v,
        });
    }
    return $cells;
}
function xlsxParseClassFile(string $binary, string $fileName): array {
    $zip = pureZipRead($binary);
    $strings = xlsxStrings($zip);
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
        ['A'=>$first,'D'=>$seat] = xlsxCells($row,$strings,['A','D']);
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
    $id = 'xlsx-'.(int)(microtime(true)*1000).'-'.bin2hex(random_bytes(3));
    $strengthOverride = array_sum(array_column($summaryRows,'count'));
    return compact('id','fileName','className','date','time','summaryRows','strengthOverride')
        + ['courseCode'=>$courseCode !== '' ? $courseCode : 'IMPORTED','courseName'=>$courseName !== '' ? $courseName : $fileName] + PAPER_DEFAULTS;
}
