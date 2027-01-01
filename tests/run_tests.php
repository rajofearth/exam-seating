<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/data.php';
require_once dirname(__DIR__) . '/src/allocator.php';
require_once dirname(__DIR__) . '/src/pdf_parser.php';
require_once dirname(__DIR__) . '/src/xlsx.php';

$passed = 0;
$failed = 0;

function assertEq(mixed $actual, mixed $expected, string $msg): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo "[PASS] $msg\n";
    } else {
        $failed++;
        echo "[FAIL] $msg\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n";
    }
}

function assertTrue(bool $cond, string $msg): void
{
    assertEq($cond, true, $msg);
}

$halls = defaultDeogiriHalls();
$root = dirname(__DIR__);

// 1. Deogiri hall master
$totalCap = array_reduce($halls, static fn (int $s, array $h): int => $s + $h['capacity'], 0);
assertEq(count($halls), 39, 'Exact 39 Deogiri halls');
assertEq($totalCap, 1449, 'Exact 1,449 seats per side');

// 2. Slicing preserves seat-number gaps
$paper = [
    'id' => 'p1',
    'fileName' => 'chem.pdf',
    'className' => 'B.Sc.',
    'courseCode' => 'DSC-1/CHE/T/101',
    'courseName' => 'Chemistry',
    'examTitle' => 'End Semester Examination (UG)',
    'semesterLine' => 'First Year Semester I (Regular)',
    'sessionName' => 'Morning Session',
    'date' => '30 October 2026',
    'time' => '10.00 AM to 11.00 AM',
    'facultyLines' => SCIENCE_FACULTY_LINES,
    'students' => [
        ['sr' => 1, 'prn' => '101', 'name' => 'A', 'seatNo' => 'URWSCI261003'],
        ['sr' => 2, 'prn' => '102', 'name' => 'B', 'seatNo' => 'URWSCI261010'],
        ['sr' => 3, 'prn' => '103', 'name' => 'C', 'seatNo' => 'URWSCI261043'],
        ['sr' => 4, 'prn' => '104', 'name' => 'D', 'seatNo' => 'URWSCI261044'],
        ['sr' => 5, 'prn' => '105', 'name' => 'E', 'seatNo' => 'URWSCI261092'],
    ],
    'assignments' => [
        ['id' => 'h1', 'hallName' => '46', 'side' => 'B', 'count' => 3, 'capacity' => 29],
        ['id' => 'h2', 'hallName' => '47', 'side' => 'B', 'count' => 2, 'capacity' => 28],
    ],
    'includedInJumbo' => true,
];
$slices = computeHallSlices($paper);
assertEq(count($slices), 2, 'Slices count = 2');
assertEq($slices[0]['fromSeat'], 'URWSCI261003', 'Slice 0 fromSeat');
assertEq($slices[0]['toSeat'], 'URWSCI261043', 'Slice 0 toSeat');
assertEq($slices[1]['fromSeat'], 'URWSCI261044', 'Slice 1 fromSeat');
assertEq($slices[1]['toSeat'], 'URWSCI261092', 'Slice 1 toSeat');
assertEq(getPaperSummaryRows($paper), [
    ['fromSeat' => 'URWSCI261003', 'toSeat' => 'URWSCI261043', 'hall' => '46-B', 'count' => 3],
    ['fromSeat' => 'URWSCI261044', 'toSeat' => 'URWSCI261092', 'hall' => '47-B', 'count' => 2],
], 'Summary rows match');
assertEq(getPaperStrength($paper), 5, 'Paper strength = 5');

// 3. Unassigned PDF classes remain visible in Jumbo/Daily summary
$unassigned = [
    'id' => 'u1',
    'students' => [
        ['sr' => 1, 'prn' => '1', 'name' => 'A', 'seatNo' => 'URWBIT261001'],
        ['sr' => 2, 'prn' => '2', 'name' => 'B', 'seatNo' => 'URWBIT261067'],
    ],
    'assignments' => [],
];
assertEq(getPaperSummaryRows($unassigned), [
    ['fromSeat' => 'URWBIT261001', 'toSeat' => 'URWBIT261067', 'hall' => 'Unassigned', 'count' => 2],
], 'Unassigned class stays visible');

// Exercise text operators independently of the private fixtures.
$stream = 'q 1 0 0 1 7 11 cm BT /F1 10 Tf 12 TL 3 5 Td [(one) -200 (two)] TJ T* <4142> Tj ET Q';
$runs = pdfExtractTextItems($stream, []);
assertEq(array_column($runs, 'str'), ['one two', 'AB'], 'Mixed literal and hex text runs');
assertEq(array_column($runs, 'y'), [16.0, 4.0], 'Line spacing and graphics transforms');
assertEq(pdfWidths('/W [1 [300 350] 5 6 400]'), [1=>300.0, 2=>350.0, 5=>400.0, 6=>400.0], 'CID width lists and ranges');
[$map, $wide] = pdfUnicodeMap('2 beginbfrange <0001> <0002> <0041> <0003> <0004> [<0043> <0044>] endbfrange');
assertTrue($wide && array_values($map) === ['A','B','C','D'], 'Unicode ranges and explicit lists');

// 4. Parse ALL 10 real sample PDFs
$expectedCounts = [
    '01_BSC_Chemistry_301.pdf' => 301,
    '02_BSC_Bioinformatics_65.pdf' => 65,
    '03_BSC_Biotechnology_198.pdf' => 198,
    '04_BSC_MLT_37.pdf' => 37,
    '05_BSC_Data_Science_125.pdf' => 125,
    '06_BSC_IT_67.pdf' => 67,
    '07_BCS_Computer_Science_211.pdf' => 211,
    '08_BSC_Forensic_Sci_70.pdf' => 70,
    '09_BVOC_Multimedia_50.pdf' => 50,
    '10_BVOC_Jewellery_6.pdf' => 6,
];
$sampleDir = $root . '/sample-data/test-pdfs';
if (is_dir($sampleDir)) {
    foreach ($expectedCounts as $file => $expectedCount) {
        $full = $sampleDir . '/' . $file;
        if (!is_file($full)) {
            continue;
        }
        $parsed = parseAttendancePdf((string) file_get_contents($full), $file);
        assertEq(count($parsed['students']), $expectedCount, "PDF $file parses $expectedCount students (got class={$parsed['className']}, code={$parsed['courseCode']})");
    }
}

// Reimporting a paper must use the source fields and a fresh identity.
$source = parseAttendancePdf('%PDF-test', 'paper.pdf');
$edited = ['className' => 'Edited', 'assignments' => [['count' => 1]], 'includedInJumbo' => false] + $source;
$again = parseAttendancePdf('%PDF-test', 'paper.pdf', [$edited]);
assertTrue($again['id'] !== $source['id'], 'Reimport creates a new paper');
unset($source['id'], $again['id']);
assertTrue($again == $source, 'Reimport resets edits, assignments and inclusion');
$changed = parseAttendancePdf('%PDF-changed', 'paper.pdf', [$edited]);
assertTrue($changed['_source'] !== $source['_source'], 'Changed file with same name invalidates cache');

// 5. Parse real BCS HALL.xlsx fixture
$bcsXlsxPath = $root . '/sample-data/BCS HALL.xlsx';
if (is_file($bcsXlsxPath)) {
    $parsedXlsx = xlsxParseClassFile((string) file_get_contents($bcsXlsxPath), 'BCS HALL.xlsx');
    assertEq(getPaperStrength($parsedXlsx), 211, 'BCS HALL.xlsx strength = 211');
    assertEq(getPaperSummaryRows($parsedXlsx), [
        ['hall' => 'BT LEC 1-B', 'fromSeat' => 'URWBCS261001', 'toSeat' => 'URWBCS261045', 'count' => 45],
        ['hall' => 'BT LEC 2-B', 'fromSeat' => 'URWBCS261046', 'toSeat' => 'URWBCS261089', 'count' => 44],
        ['hall' => 'BT LEC 3-B', 'fromSeat' => 'URWBCS261090', 'toSeat' => 'URWBCS261129', 'count' => 40],
        ['hall' => 'BT LEC 5-B', 'fromSeat' => 'URWBCS261130', 'toSeat' => 'URWBCS261171', 'count' => 42],
        ['hall' => 'BT LEC 6-B', 'fromSeat' => 'URWBCS261172', 'toSeat' => 'URWBCS261211', 'count' => 40],
    ], 'BCS HALL.xlsx hall blocks match exact counts and ranges');
}

// 6. Auto-pair 3 classes (CS 211, DS 125, IT 67) into 7 rooms with zero same-class overlap
$mkPaper = static function (string $id, string $cls, string $prefix, int $n): array {
    $students = [];
    for ($i = 0; $i < $n; $i++) {
        $students[] = [
            'sr' => $i + 1,
            'prn' => (string) (100000 + $i),
            'name' => 'STUDENT ' . ($i + 1),
            'seatNo' => $prefix . (1001 + $i),
        ];
    }
    return [
        'id' => $id,
        'fileName' => $id . '.pdf',
        'className' => $cls,
        'courseCode' => 'DSC-1/' . $id . '/101',
        'courseName' => $cls,
        'examTitle' => 'End Semester Examination (UG)',
        'semesterLine' => 'First Year Semester I (Regular)',
        'sessionName' => 'Morning Session',
        'date' => '30 October 2026',
        'time' => '10.00 AM to 11.00 AM',
        'facultyLines' => SCIENCE_FACULTY_LINES,
        'students' => $students,
        'assignments' => [],
        'includedInJumbo' => true,
    ];
};

$input = [
    $mkPaper('bcs', 'B.Sc. Computer Sci.', 'URWBCS26', 211),
    $mkPaper('bit', 'B.Sc. Information Tech.', 'URWBIT26', 67),
    $mkPaper('bds', 'B.Sc. Data Sci.', 'URWBDS26', 125),
];
$assigned = autoAssignAllPapersAB($input, $halls);
$rooms = buildRoomBenchViews($assigned, $halls);
assertEq(count($rooms), 7, '3 classes pair into exactly 7 rooms');
$totalSeated = array_reduce($rooms, static fn (int $s, array $r): int => $s + $r['totalStudents'], 0);
assertEq($totalSeated, 403, 'All 403 students seated');
foreach ($rooms as $r) {
    assertTrue(
        count($r['sideADepts']) === 1 && count($r['sideBDepts']) === 1 && $r['sideADepts'][0]['className'] !== $r['sideBDepts'][0]['className'],
        "Room {$r['hallName']} pairs 2 different classes on Side A and Side B"
    );
}

// Consecutive groups on the same side share one sequence of desk numbers.
$split = $paper;
$split['assignments'][1]['hallName'] = '46';
$oneRoom = buildRoomBenchViews([$split], $halls)[0];
$benchRows = iterator_to_array(benchRows($oneRoom));
assertEq($benchRows[3], [4, '', '', '', 'B4', 'URWSCI261044', 'D'], 'Desk numbering continues across groups');
assertEq(iterator_to_array(benchRows($oneRoom, '-'))[0][1], '-', 'Empty preview desks use the requested marker');

// 7. XLSX export round-trip & formula check
$classXlsx = xlsxExportClassSheet($assigned[0]);
$roundTripped = xlsxParseClassFile($classXlsx, 'test_bcs.xlsx');
assertEq(getPaperStrength($roundTripped), 211, 'Exported class XLSX round-trips cleanly back to 211 students');

$allXlsx = xlsxExportAllClassSheets($assigned);
$allZip = pureZipRead($allXlsx);
assertTrue(isset($allZip['xl/worksheets/sheet1.xml'], $allZip['xl/worksheets/sheet2.xml'], $allZip['xl/worksheets/sheet3.xml']), 'All-classes XLSX has 3 worksheets');

$benchXlsx = xlsxExportRoomPairing($rooms, ['sessionName' => 'Morning Session', 'date' => '30 October 2026', 'time' => '10.00 AM to 11.00 AM']);
$benchZip = pureZipRead($benchXlsx);
assertTrue(isset($benchZip['xl/worksheets/sheet1.xml']) && str_contains($benchZip['xl/worksheets/sheet1.xml'], 'Hall No. 32'), 'Room A/B XLSX contains Hall No. 32');

$jumboXlsx = xlsxExportJumbo($assigned, [
    'mode' => 'seating-plan',
    'includeSrNo' => true,
    'sessionLine' => 'Morning Session Date : 30 October 2026 Time : 10.00 AM to 11.00 AM',
    'semesterLine' => 'First Year Semester I (Regular)',
    'facultyLines' => SCIENCE_FACULTY_LINES,
]);
$jumboZip = pureZipRead($jumboXlsx);
assertTrue(isset($jumboZip['xl/worksheets/sheet1.xml']) && str_contains($jumboZip['xl/worksheets/sheet1.xml'], '<f>SUM('), 'Jumbo XLSX contains SUM formula');

$dailyXlsx = xlsxExportJumbo($assigned, [
    'mode' => 'daily-report',
    'includeSrNo' => false,
    'sessionLine' => 'Morning Session Date : 30 October 2026 Time : 10.00 AM to 11.00 AM',
    'semesterLine' => 'First Year Semester I (Regular)',
    'facultyLines' => SCIENCE_FACULTY_LINES,
]);
$dailyZip = pureZipRead($dailyXlsx);
assertTrue(isset($dailyZip['xl/worksheets/sheet1.xml']) && str_contains($dailyZip['xl/worksheets/sheet1.xml'], '<f>SUM('), 'Daily Report XLSX contains SUM formula');

echo "\nResults: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
