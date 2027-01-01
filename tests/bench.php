<?php
if (PHP_SAPI !== 'cli') exit;
$root = $argv[1] ?? dirname(__DIR__);
require "$root/src/pdf_parser.php";
require "$root/src/xlsx.php";
$files = [];
foreach ([7, 6, 5] as $n) {
    $path = glob(__DIR__ . "/../sample-data/test-pdfs/0{$n}_*.pdf")[0] ?? null;
    if ($path) $files[basename($path)] = file_get_contents($path);
}
if (count($files) !== 3) exit("Requires all three private sample PDFs.\n");
function bench(string $name, callable $fn, int $batch = 1): void {
    $fn();
    for ($i = 0; $i < 15; $i++) {
        $t = hrtime(true);
        for ($j = 0; $j < $batch; $j++) $fn();
        $times[] = (hrtime(true) - $t) / 1e6 / $batch;
    }
    sort($times);
    printf("%-22s %9.4f ms median\n", $name, $times[7]);
}
$read = static function () use ($files) {
    $papers = [];
    foreach ($files as $name => $bytes) $papers[] = parseAttendancePdf($bytes, $name);
    return $papers;
};
$papers = $read();

$halls = defaultDeogiriHalls();
require "$root/src/plan.php";
require "$root/src/plan_reader.php";
$plan = readPlanSheets(file_get_contents(__DIR__.'/sample-plan.xlsx'))['Sample Science'];
$assign = fn() => assignFromPlan($papers,$plan,$halls);
$assigned = $assign();
if (array_sum(array_map('seatedCount',$assigned)) !== 403) throw new RuntimeException('Unexpected seating');
bench('Parse PDFs', $read);
bench('Roster identity', fn() => array_map('rosterKey',$papers));
bench('Assign', $assign, 100);
bench('Plan coverage', fn() => planCoverage($assigned,$plan,$halls), 20);
bench('Class', fn() => xlsxExportClassSheet($assigned[0]));
bench('All classes', fn() => xlsxExportAllClassSheets($assigned));
foreach (['seating-plan', 'daily-report'] as $mode) {
    bench($mode, fn() => xlsxExportJumbo($assigned, ['mode' => $mode] + [
        'includeSrNo'=>true, 'sessionLine'=>'Morning', 'semesterLine'=>'I', 'facultyLines'=>SCIENCE_FACULTY_LINES,
    ]));
}
