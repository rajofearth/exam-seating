<?php
declare(strict_types=1);
require_once __DIR__.'/plan.php';

function readPlanSheets(string $bytes, ?array &$headings = null): array {
    $zip = pureZipRead($bytes);
    $xml = static fn($path) => @simplexml_load_string($zip[$path] ?? '', SimpleXMLElement::class, LIBXML_NONET);
    $book = $xml('xl/workbook.xml');
    $rels = $xml('xl/_rels/workbook.xml.rels');
    if (!$book || !$rels) throw new RuntimeException('Cannot read this Excel workbook.');
    $paths = $sheets = $headings = [];
    foreach ($rels->Relationship as $rel) {
        $target = (string)$rel['Target'];
        $paths[(string)$rel['Id']] = str_starts_with($target,'/') ? substr($target,1) : 'xl/'.$target;
    }
    $strings = xlsxStrings($zip);
    foreach ($book->sheets->sheet as $sheet) {
        $id = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $ws = $xml($paths[$id] ?? '');
        if (!$ws) continue;
        $title = (string)$sheet['name'];
        $rows = $facultyLines = [];
        $course = $className = '';
        $readingFaculty = false;
        $started = false;
        foreach ($ws->sheetData->row as $row) {
            $cells = xlsxCells($row,$strings,['A','B','C','D','E']);
            $hall = $cells['D'];
            $value = $cells['E'];
            if (strcasecmp($hall,'Hall')===0 && strcasecmp($value,'Capacity')===0) {
                $started = true;
                $course = $className = '';
                continue;
            }
            if (!$started) {
                $line = preg_replace('/\s+/', ' ', $cells['A']);
                if (strcasecmp($line,'SEATING ARRANGEMENT') === 0) $readingFaculty = true;
                elseif (preg_match('/\bYear Semester\b/i',$line)) {
                    $headings[$title] = ['semesterLine'=>$line,'facultyLines'=>$facultyLines];
                    $readingFaculty = false;
                } elseif ($readingFaculty && $line !== '') $facultyLines[] = $line;
                continue;
            }
            if (preg_match('/^TOTAL\b/i',$cells['A']) || preg_match('/^TOTAL\b/i',$cells['B'])) break;
            // A class may span several papers, each of which may span several halls.
            if ($cells['A'] !== '') $className = $cells['A'];
            if ($cells['B'] !== '') $course = $cells['B'];
            elseif ($hall === '' && $value === '') continue;
            if ($course === '') continue;
            $count = ctype_digit($value) ? (int)$value : 0;
            $courseCode = planCourseCode($course);
            $courseName = trim(substr($course,strlen($courseCode)));
            $strength = ctype_digit($cells['C']) ? (int)$cells['C'] : null;
            $rows[] = compact('className','course','courseCode','courseName','strength','hall','count');
        }
        if ($rows) $sheets[$title] = $rows;
    }
    return $sheets;
}
