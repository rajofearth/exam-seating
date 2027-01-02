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
        $rows = $facultyLines = $header = [];
        $course = $className = '';
        $readingFaculty = false;
        $started = $ranges = $serial = false;
        foreach ($ws->sheetData->row as $row) {
            $cells = xlsxCells($row,$strings,['A','B','C','D','E','F','G']);
            if (!$started && preg_match('/^Sr\.?$/i',$cells['A'])) $serial = true;
            if ($serial) $cells = array_combine(range('A','F'),array_slice($cells,1));
            if (strcasecmp($cells['F'],'Hall')===0 && preg_match('/^Seat\s+Numbers?/i',$cells['D'])) {
                $started = $ranges = true;
                continue;
            }
            $hall = $cells['D'];
            $value = $cells['E'];
            if (strcasecmp($hall,'Hall')===0 && strcasecmp($value,'Capacity')===0) {
                $started = true;
                $course = $className = '';
                continue;
            }
            if (!$started) {
                $line = preg_replace('/\s+/', ' ', $cells['A']);
                $header[] = $line;
                if (strcasecmp($line,'SEATING ARRANGEMENT') === 0) $readingFaculty = true;
                elseif (preg_match('/\b(?:Year Semester|Multiple Semesters)\b/i',$line)) {
                    $headings[$title] = ['semesterLine'=>$line,'facultyLines'=>$facultyLines];
                    if (stripos($line,'Multiple Semesters') !== false) $headings[$title]['mixedSemesters'] = true;
                    $readingFaculty = false;
                } elseif ($readingFaculty && $line !== '') $facultyLines[] = $line;
                continue;
            }
            if (preg_match('/^TOTAL\b/i',$cells['A']) || preg_match('/^TOTAL\b/i',$cells['B'])) break;
            if ($ranges && strcasecmp($cells['D'],'From')===0) continue;
            // A class may span several papers, each of which may span several halls.
            if ($cells['A'] !== '') $className = $cells['A'];
            if ($cells['B'] !== '') {
                // Some workbooks paste the PDF labels or extra spaces around slashes.
                $course = preg_replace('/^(?:(?:Course|Paper|Subject)\s*)?Code\b\s*[:=â€“-]?\s*/iu','',$cells['B']);
                if (preg_match('~^([A-Z][A-Z0-9]*(?:\h*[-./_]\h*[A-Z0-9]+)*\h*/\h*\d{3,4})\b(.*)$~is',$course,$m)) {
                    $code = strtoupper(preg_replace('/\s+/','',$m[1]));
                    $titleText = preg_replace('/^(?:Course\s*Name|Subject(?:\s+Name)?|Paper\s*Name)\s*[:=â€“-]\s*/iu','',trim($m[2]));
                    $course = trim("$code $titleText");
                }
            }
            elseif ($hall === '' && $value === '') continue;
            if ($course === '') continue;
            $count = !$ranges && ctype_digit($value) ? (int)$value : 0;
            $courseCode = planCourseCode($course);
            $courseName = trim(substr($course,strlen($courseCode)));
            $strength = ctype_digit($cells['C']) ? (int)$cells['C'] : null;
            $entry = compact('className','course','courseCode','courseName','strength','hall','count');
            if ($ranges) {
                $entry['hall'] = $cells['F'];
                $entry['fromSeat'] = strtoupper($cells['D']);
                $entry['toSeat'] = strtoupper($cells['E']);
            }
            $rows[] = $entry;
        }
        if (!$rows) continue;
        $sheets[$title] = $rows;
        $text = implode("\n",$header);
        if (preg_match('/^.*\b(?:Exam|Examination)\b.*$/im',$text,$m)) $headings[$title]['examTitle'] = $m[0];
        if (preg_match('/\bDate\s*:\s*(\d{1,2}[ .\/-](?:[A-Za-z]+|\d{1,2})[ .\/-]\d{4})/i',$text,$m)) {
            $date = strtotime(str_replace('/','-',$m[1]));
            if ($date !== false) $headings[$title]['date'] = date('j F Y',$date);
        }
        // A sheet with multiple start times must stay together.
        if (preg_match_all('/\b(\d{1,2}[.:]\d\d\s*[AP]M)\s+to\b/i',$text,$m) === 1)
            $headings[$title]['start'] = planStartTime($m[1][0]);
    }
    return $sheets;
}
