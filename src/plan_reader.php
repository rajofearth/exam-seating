<?php
declare(strict_types=1);

function readPlanSheets(string $bytes): array {
    $zip = pureZipRead($bytes);
    $xml = static fn($path) => @simplexml_load_string($zip[$path] ?? '', SimpleXMLElement::class, LIBXML_NONET);
    $book = $xml('xl/workbook.xml');
    $rels = $xml('xl/_rels/workbook.xml.rels');
    if (!$book || !$rels) throw new RuntimeException('Cannot read this Excel workbook.');
    $paths = $sheets = [];
    foreach ($rels->Relationship as $rel) {
        $target = (string)$rel['Target'];
        $paths[(string)$rel['Id']] = str_starts_with($target,'/') ? substr($target,1) : 'xl/'.$target;
    }
    $strings = xlsxStrings($zip);
    foreach ($book->sheets->sheet as $sheet) {
        $id = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $ws = $xml($paths[$id] ?? '');
        if (!$ws) continue;
        $rows = [];
        $course = '';
        $started = false;
        foreach ($ws->sheetData->row as $row) {
            $cells = xlsxCells($row,$strings,['A','B','D','E']);
            $hall = $cells['D'];
            $value = $cells['E'];
            if (strcasecmp($hall,'Hall')===0 && strcasecmp($value,'Capacity')===0) {
                $started = true;
                $course = '';
                continue;
            }
            if (!$started) continue;
            if (preg_match('/^TOTAL\b/i',$cells['A']) || preg_match('/^TOTAL\b/i',$cells['B'])) break;
            if ($cells['B'] !== '') $course = $cells['B'];
            elseif ($hall === '' && $value === '') continue;
            if ($course === '') continue;
            $count = ctype_digit($value) ? (int)$value : 0;
            $rows[] = compact('course','hall','count');
        }
        if ($rows) $sheets[(string)$sheet['name']] = $rows;
    }
    return $sheets;
}
