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
$read = static function ($previous = [], $sample = true) use ($files) {
    $papers = [];
    foreach ($files as $name => $bytes) $papers[] = parseAttendancePdf($bytes, $name, $previous, $sample);
    return $papers;
};
$papers = $read();
$uploads = $read([], false);
$halls = defaultDeogiriHalls();
$assign = fn() => autoAssignAllPapersAB($papers, $halls);
$assigned = $assign();
$rooms = buildRoomBenchViews($assigned, $halls);
if (count($rooms) !== 7 || array_sum(array_column($rooms, 'totalStudents')) !== 403) throw new RuntimeException('Unexpected seating');
bench('First sample parse', $read);
bench('Repeat sample parse', fn() => $read($papers));
bench('First upload parse', fn() => $read([], false));
bench('Repeat upload parse', fn() => $read($uploads, false));
bench('Assign', $assign, 100);
bench('Room views', fn() => buildRoomBenchViews($assigned, $halls), 20);
bench('Class', fn() => xlsxExportClassSheet($assigned[0]));
bench('All classes', fn() => xlsxExportAllClassSheets($assigned));
$opts = ['sessionName'=>'Morning', 'date'=>'30 October', 'time'=>'10 AM'];
bench('Benches', fn() => xlsxExportRoomPairing($rooms, $opts));
foreach (['seating-plan', 'daily-report'] as $mode) {
    bench($mode, fn() => xlsxExportJumbo($assigned, ['mode' => $mode] + [
        'includeSrNo'=>true, 'sessionLine'=>'Morning', 'semesterLine'=>'I', 'facultyLines'=>SCIENCE_FACULTY_LINES,
    ]));
}
