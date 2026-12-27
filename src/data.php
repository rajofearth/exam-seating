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
const ROOMS = [
    'Main' => [32=>25, 41=>40, 42=>47, 43=>32, 45=>26, 46=>29, 47=>28, 48=>28, 50=>25, 51=>30, 52=>45, 53=>45, 54=>29, 55=>31, 56=>28],
    'First Floor' => [105=>34, 106=>38, 107=>42, 108=>30, 110=>37, 111=>45, 112=>39, 113=>32],
    'BT Building' => ['BT SEM 1'=>47, 'BT SEM 2'=>40, 'BT LEC 1'=>66, 'BT LEC 2'=>47, 'BT LEC 3'=>37, 'BT LEC 4'=>36, 'BT LEC 5'=>44, 'BT LEC 6'=>43],
    'New Wing' => [127=>25, 128=>40, 131=>56, 132=>42, 84=>30],
    'Junior' => ['JR 63'=>39, 'JR 64'=>45, 'JR 65'=>48],
];
function defaultDeogiriHalls(): array {
    $halls = [];
    foreach (ROOMS as $wing => $rooms) foreach ($rooms as $name => $capacity)
        $halls[] = ['name'=>(string)$name, 'capacity'=>$capacity, 'wing'=>$wing];
    return $halls;
}
function hallEntry(array $row): array {
    return ['name'=>trim((string)($row['name'] ?? '')), 'capacity'=>max(1,(int)($row['capacity'] ?? 30)),
            'wing'=>isset(ROOMS[$row['wing'] ?? '']) ? $row['wing'] : 'Main'];
}
function loadSavedHalls(): array {
    $rows = json_decode(@file_get_contents(APP_ROOT.'/storage/halls.json') ?: '[]', true);
    $valid = is_array($rows) ? array_filter($rows, fn($r) => isset($r['name'], $r['capacity'])) : [];
    return $valid ? array_map('hallEntry', array_values($valid)) : defaultDeogiriHalls();
}
function saveHalls(array $halls): void {
    if (!is_dir(APP_ROOT.'/storage')) @mkdir(APP_ROOT.'/storage', 0775, true);
    file_put_contents(APP_ROOT.'/storage/halls.json', json_encode(array_values($halls), JSON_PRETTY_PRINT), LOCK_EX);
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
