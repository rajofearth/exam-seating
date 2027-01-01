<?php
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
const SCIENCE_FACULTY_LINES = [
    'B.Sc./B.Sc. Bioinf./B.Sc. Biotech./B.Sc. Forensic Sci./B.Sc. MLT',
    'B.Sc. Comp. Sci./B.Sc. Data Sci./B.Sc. IT/B.Voc. M & A./B.Voc. J & D',
];
const ARTS_COMMERCE_FACULTY_LINES = ['B.A. / B.Voc. Music / B.Voc. Theatre & Stage Craft',
    'B.Com. / B.Com. Banking, Financial Services & Insurance / BCA Management'];
// Per-side capacities, in the order of the college hall register.
const HALLS = [
    'Arts' => [32=>25,41=>40,42=>45,43=>30,45=>30,46=>25,47=>30,48=>30,50=>25,51=>30,52=>40,53=>40,54=>30,55=>30,56=>30],
    'Commerce' => [105=>35,106=>40,107=>40,108=>30,110=>35,111=>40,112=>40,113=>30],
    'Science' => [127=>25,128=>40,131=>55,132=>40,'84-B'=>30],
    'Biotechnology' => ['Biot Seminar 1'=>45,'Biot Seminar 2'=>40,'Biot Lect 1'=>65,'Biot Lect 2'=>45,'Biot Lect 3'=>40,'Biot Lect 4'=>35,'Biot Lect 5'=>45,'Biot Lect 6'=>44],
    'Junior' => [63=>40,64=>45,65=>45],
];
function defaultDeogiriHalls(): array {
    $halls = [];
    foreach (HALLS as $wing => $rooms) foreach ($rooms as $name => $capacity)
        $halls[] = ['name'=>(string)$name, 'capacity'=>$capacity, 'wing'=>$wing];
    return $halls;
}
function hallEntry(array $row): array {
    return ['name'=>trim((string)($row['name'] ?? '')), 'capacity'=>max(1,(int)($row['capacity'] ?? 30)),
            'wing'=>isset(HALLS[$row['wing'] ?? '']) ? $row['wing'] : 'Arts'];
}
function loadSavedHalls(): array {
    $rows = json_decode(@file_get_contents(APP_ROOT.'/storage/halls.json') ?: '[]', true);
    $valid = is_array($rows) ? array_filter($rows, fn($r) => isset($r['name'], $r['capacity'])) : [];
    return $valid ? array_map('hallEntry', array_values($valid)) : defaultDeogiriHalls();
}
function saveHalls(array $halls): void {
    if (!is_dir(APP_ROOT.'/storage')) @mkdir(APP_ROOT.'/storage', 0775, true);
    if (file_put_contents(APP_ROOT.'/storage/halls.json', json_encode(array_values($halls), JSON_PRETTY_PRINT), LOCK_EX) === false) throw new RuntimeException('Could not save the hall directory.');
}
function getSamplePdfFiles(): array {
    $files = [];
    foreach (['07_BCS_Computer_Science_211.pdf','06_BSC_IT_67.pdf','05_BSC_Data_Science_125.pdf'] as $fileName) {
        foreach (['public/sample','sample-data'] as $dir) {
            $path = APP_ROOT."/$dir/test-pdfs/$fileName";
            if (is_file($path)) { $files[] = compact('fileName','path'); break; }
        }
    }
    return $files;
}

const PAPER_DEFAULTS = ['examTitle'=>'End Semester Examination (UG) October/ November-2026',
    'semesterLine'=>'First Year Semester I (Regular)', 'sessionName'=>'Morning Session', 'facultyLines'=>SCIENCE_FACULTY_LINES,
    'students'=>[], 'assignments'=>[], 'includedInJumbo'=>true];

// A re-export can change PDF bytes while preserving the roster and sitting.
function rosterKey($paper) {
    $source = $paper['_original'] ?? $paper;
    return hash('sha256',serialize([$source['courseCode'],$source['date'],$source['time'],$paper['students']]));
}
function uniquePapers($papers) {
    $kept = $seen = [];
    foreach ($papers as $paper) {
        $key = !empty($paper['students']) ? rosterKey($paper) : ($paper['_source'] ?? $paper['id']);
        if (isset($seen[$key])) {
            $i = $seen[$key];
            if (empty($paper['assignments']) && !empty($paper['includedInJumbo']) && !array_diff_assoc($paper['_original'] ?? [],$paper)) continue;
            if (empty($kept[$i]['assignments']) && !empty($kept[$i]['includedInJumbo']) && !array_diff_assoc($kept[$i]['_original'] ?? [],$kept[$i])) {
                $kept[$i] = $paper;
                continue;
            }
        }
        $seen[$key] = count($kept);
        $kept[] = $paper;
    }
    return $kept;
}
