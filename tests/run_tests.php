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

// Identical content keeps the already assigned copy, even after a rename.
$copy = ['id'=>'copy','fileName'=>'renamed.pdf','assignments'=>[],'includedInJumbo'=>true] + $paper;
assertEq(uniquePapers([$paper,$copy]),[$paper],'Skip renamed copies');
assertEq(uniquePapers([$copy,$paper]),[$paper],'Retain the seated version of a duplicate');
$otherRoster = $copy;
$otherRoster['students'][0]['seatNo'] = 'DIFFERENT';
assertEq(count(uniquePapers([$paper,$otherRoster])),2,'Different rosters keep separate records');
assertEq(count(uniquePapers([$paper,['date'=>'Another date']+$copy])),2,'Separate exam dates stay distinct');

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

// 6. Plan matching and shared halls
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
require_once $root.'/src/plan_reader.php';
require_once $root.'/src/plan.php';
$plan = readPlanSheets(file_get_contents(__DIR__.'/sample-plan.xlsx'))['Sample Science'];
$batch = $input;
foreach ($batch as $i=>$p) $batch[$i]['courseCode'] = 'DSC-1/'.strtoupper($p['id']).'/T/101';
$planned = assignFromPlan(array_reverse($batch),$plan,$halls);
assertEq(array_map('seatedCount',$planned),[125,67,211],'Plan matches course codes independently of upload order');
assertEq(array_column($planned[2]['assignments'],'count'),[65,45,40,35,26],'Merged plan rows preserve allocation order');
assertEq($planned[0]['assignments'][0]['deskOffset'],2,'Shared hall continues desk numbering');
assertEq(hallLabel('84-B','B'),'84-B','Science hall label stays intact');
$extra = $mkPaper('bfs','Forensic Sci.','URWBFS26',70);
$extra['courseCode'] = 'DSC-1/BFS/T/101';
$subset = [$batch[2],$batch[1],$extra];
$partial = assignFromPlan($subset,$plan,$halls);
$coverage = planCoverage($partial,$plan,$halls);
assertEq([$coverage['filled'],$coverage['total'],$coverage['missing']],[192,403,211],'Coverage includes missing PDFs and excludes outside courses');
assertEq($coverage['changes'],[],'No plan action when only a PDF is missing');
assertEq(assignFromPlan($partial,$plan,$halls),$partial,'Reapplying preserves assignment IDs');
$late = [...$partial,$batch[0]];
assertEq(planCoverage($late,$plan,$halls)['changes'],['DSC-1/BCS/T/101'=>211],'Late PDF changes only its own course');
assertEq(array_slice(assignFromPlan($late,$plan,$halls),0,3),$partial,'Late PDF leaves other desks untouched');
$solo = assignFromPlan([$batch[2]],$plan,$halls);
assertEq($solo[0]['assignments'][0]['deskOffset'],2,'Shared desks reserved for absent IT PDF');
$solo[0]['assignments'][0]['side'] = 'B';
assertEq(planCoverage($solo,$plan,$halls)['filled'],72,'Wrong side does not count as a filled plan seat');
assertTrue(!empty(planCoverage([...$partial,$batch[2]],$plan,$halls)['issues']),'Duplicate PDF flagged before applying');
assertEq(planCoverage([],$plan,$halls)['missing'],403,'Plan-first upload lists every missing PDF');
$partial[0]['assignments'][0]['count']--;
assertEq(reportStudentCount($partial[0]),124,'Report inclusion counts only assigned students');
$mixed = assignFromPlan([...$batch,$extra],$plan,$halls);
assertEq(array_map('seatedCount',$mixed),[211,67,125,0],'Extra PDF does not block matching classes');
assertEq(count(iterator_to_array(reportEntries($mixed))),3,'Unassigned PDF stays out of seating reports');
$mixed[3]['assignments'] = [['hallName'=>'32','side'=>'B','count'=>20,'capacity'=>25,'id'=>'manual']];
assertEq(assignFromPlan($mixed,$plan,$halls)[3],$mixed[3],'Unlisted manual assignments remain unchanged');
try { assignFromPlan([$extra],$plan,$halls); assertTrue(false,'No matching courses'); }
catch (RuntimeException $e) { assertTrue(str_contains($e->getMessage(),'No uploaded course'),'No matching courses reported'); }
foreach (['unknown hall'=>['hall'=>'999-A'],'over capacity'=>['count'=>66],'wrong total'=>['count'=>64]] as $reason=>$change) {
    $bad = $plan;
    $bad[0] = $change + $bad[0];
    try { assignFromPlan($batch,$bad,$halls); assertTrue(false,$reason); }
    catch (RuntimeException $e) { assertTrue(true,"Plan rejects $reason"); }
}
$assigned = assignFromPlan($batch,$plan,$halls);
assertEq(array_sum(array_map('seatedCount',$assigned)),403,'All 403 students seated');
$ds = computeHallSlices($assigned[2])[0];
assertEq(attendanceRows($ds['students'],$ds['deskPrefix'],$ds['assignment']['deskOffset'])->current()[4],'A3','Desk numbering continues after IT');

// Shared exam papers have generic headers. Use invented rosters, with equal
// counts and unrelated file names, so neither size nor file order can identify them.
foreach (['cOdE:', 'CoDe', 'COURSE  CODE :', 'Subject Code -', 'Paper Code=', 'code：'] as $label)
    assertEq(pdfCourseFields("$label ge / oe - 1 / psy / 103 SuBjEcT Psychology of Addictions"),
        ['GE/OE-1/PSY/103','Psychology of Addictions'],"Handle $label with mixed case, spacing and punctuation");
assertEq(pdfCourseFields("GE/OE-1/PSY/103\nCourse Name: Psychology"),['GE/OE-1/PSY/103','Psychology'],'Recognize a single unlabelled college code');
assertEq(pdfCourseFields("Code: ABC/101\nCode: ABC/102\nSubject: Writing"),['','Writing'],'Conflicting codes require review');
assertEq(pdfCourseFields("Date: 17/12/2026\nSR PRN STUDENT NAME\n1 1234567890 CODE ABC/101"),['',''],'Ignore dates and student rows');
$sharedPdf = static function (string $programme, string $name): array {
    $lines = [
        'Paper Wise Attendance Sheet B.Com./BCA / BBA Sem I Oct/Nov 2026',
        'Date: Thursday 17/12/2026 DAY-02 Time: 10.00 AM To 11.00 AM Code: GE/OE-1/PSY/103',
        'Subject: Psychology of Addictions',
        "1 0000000001 TEST STUDENT UBW{$programme}260001",
    ];
    $stream = '';
    foreach ($lines as $i=>$text) $stream .= 'BT 1 0 0 1 20 '.(800-20*$i)." Tm ($text) Tj ET\n";
    return parseAttendancePdf("1 0 obj << >> stream\n".$stream."endstream\nendobj", $name);
};
$cs = $sharedPdf('BCS','one.pdf');
$bio = $sharedPdf('BBI','two.pdf');
assertEq([$cs['courseCode'],$cs['courseName'],$cs['date'],$cs['time']],
    ['GE/OE-1/PSY/103','Psychology of Addictions','17 December 2026','10.00 AM to 11.00 AM'],
    'Short PDF labels and a weekday date on a shared header line');
assertEq([$bio['className'],$cs['className']],['B.Sc. Bioinf.','B.Sc. CS'],'Programme comes from the roster on generic PDFs');
assertEq(pdfInferClassName('Attendance Sheet B.Com./BCA Sem I','mixed.pdf',[...$cs['students'],...$bio['students']]),
    'mixed','Mixed seat prefixes do not silently select a programme');
$sharedSheet = new XlsxSheet('Session',[20,36,10,15,11]);
foreach (['SEATING ARRANGEMENT','Under Graduate','First  Year Semester I (Repeater)'] as $line) $sharedSheet->title(18,$line,1);
$sharedSheet->row(18,['Class','Course Code Course Name','Strength','Hall','Capacity'],1);
$sharedSheet->merge(1,1,2);
$sharedSheet->row(18,['B.Sc. Bioinformatics','GE/OE-1/ENG/103 Writing Skills',2,'112-A',2],1);
$sharedSheet->row(18,['','GE/OE-1/PSY/103 Psychology of Addictions',1,'112-A',1],1);
$sharedSheet->row(18,['B.Sc. CS','GE/OE-1/PSY/103 Psychology of Addictions',1,'112-A',1],1);
$sharedRows = readPlanSheets(xlsxBuildWorkbook([$sharedSheet]),$headings)['Session'];
assertEq($headings['Session'],['semesterLine'=>'First Year Semester I (Repeater)','facultyLines'=>['Under Graduate']],
    'Read the semester and faculty from the selected sheet');
assertEq($sharedRows[1]['className'],'B.Sc. Bioinformatics','Merged class continues across different course codes');
$csOnly = assignFromPlan([$cs],$sharedRows,$halls);
assertEq($csOnly[0]['assignments'][0]['deskOffset'],3,'Missing same-code roster reserves its own desk');
$both = assignFromPlan([...$csOnly,$bio],$sharedRows,$halls);
assertEq([$both[0] === $csOnly[0], $both[1]['assignments'][0]['deskOffset']],[true,2],
    'Late equal-size PDF keeps existing desks in reversed upload order');
$sharedCoverage = planCoverage($both,$sharedRows,$halls);
require_once $root.'/src/review.php';
$suggestions = reviewSuggestions(['courseCode'=>'']+$bio,$sharedCoverage['courses']);
assertEq($suggestions[0]['className'],'B.Sc. Bioinformatics','Rank the correct class first for a shared subject');
assertEq(reviewSuggestions(['courseCode'=>'','courseName'=>'Unknown']+$cs,$sharedCoverage['courses']),[],
    'Class and strength alone cannot suggest a paper');
assertTrue(!empty(planCoverage([['courseName'=>'Incorrect name']+$cs],$sharedRows,$halls)['issues']),
    'Require review when the code is correct but the subject is not');
assertTrue(!empty(planCoverage([['className'=>'M.A. History']+$batch[0]],$plan,$halls)['issues']),
    'Require review for conflicting class even with unique code and matching strength');
assertEq([$sharedCoverage['filled'],$sharedCoverage['missing'],count($sharedCoverage['courses'])],[2,2,3],
    'Shared-code coverage is per class and course');
assertTrue(!empty(planCoverage([$cs,['className'=>'Unknown']+$bio],$sharedRows,$halls)['issues']),
    'Ambiguous shared code requires a class correction');
$sharedRows[2]['strength'] = 2;
assertTrue(!empty(planCoverage([$cs],$sharedRows,$halls)['issues']),'Check plan strength even when capacity matches');
$afternoon = ['time'=>'2.00 PM to 3.00 PM'] + $bio;
$sessionState = ['planSheet'=>'AM','papers'=>[$afternoon,$cs],
    'planHeadings'=>['AM'=>['date'=>$cs['date'],'start'=>'10:00AM'],'PM'=>['date'=>$cs['date'],'start'=>'2:00PM']]];
assertEq(splitSittings($sessionState),[[$cs],[$afternoon]],'Keep different exams on the same day separate');
$sessionState['planSheet'] = 'PM';
assertEq(splitSittings($sessionState),[[$afternoon],[$cs]],'Changing the sheet brings its roster back');
assertTrue(!empty(planCoverage([$cs],$sharedRows,$halls,$sessionState['planHeadings']['PM'])['issues']),
    'Do not seat a morning paper on an afternoon sheet');
assertTrue(!empty(planCoverage([$cs],$sharedRows,$halls,['date'=>'18 December 2026'])['issues']),
    'Do not seat a matching code on the wrong date');
$oddSheet = new XlsxSheet('Odd labels',[20,50,10,15,11]);
$oddSheet->row(18,['Class','Paper','Strength','Hall','Capacity'],1);
$oddSheet->row(18,['B.Sc. CS','cOdE ge / oe - 1 / psy / 103 Subject: Psychology of Addictions',1,'112-A',1],1);
$oddRows = readPlanSheets(xlsxBuildWorkbook([$oddSheet]))['Odd labels'];
assertEq($oddRows[0]['course'],'GE/OE-1/PSY/103 Psychology of Addictions','Normalize pasted labels and spaced codes in Excel');

// 7. XLSX export round-trip & formula check
$blankRow = simplexml_load_string('<row><c r="A1" t="inlineStr"/><c r="B1" t="inlineStr"><is><r><t>Hall</t></r></is></c></row>');
assertEq(xlsxCells($blankRow,[],['A','B']),['A'=>'','B'=>'Hall'],'Read an empty inline cell next to a rich text cell');
$classXlsx = xlsxExportClassSheet($assigned[0]);
$roundTripped = xlsxParseClassFile($classXlsx, 'test_bcs.xlsx');
assertEq(getPaperStrength($roundTripped), 211, 'Exported class XLSX round-trips cleanly back to 211 students');

$allXlsx = xlsxExportAllClassSheets($assigned);
$allZip = pureZipRead($allXlsx);
assertTrue(isset($allZip['xl/worksheets/sheet1.xml'], $allZip['xl/worksheets/sheet2.xml'], $allZip['xl/worksheets/sheet3.xml']), 'All-classes XLSX has 3 worksheets');

$jumboXlsx = xlsxExportJumbo($assigned, [
    'mode' => 'seating-plan',
    'includeSrNo' => true,
    'sessionLine' => 'Morning Session Date : 30 October 2026 Time : 10.00 AM to 11.00 AM',
    'semesterLine' => 'First Year Semester I (Regular)',
    'facultyLines' => SCIENCE_FACULTY_LINES,
]);
$jumboZip = pureZipRead($jumboXlsx);
assertTrue(isset($jumboZip['xl/worksheets/sheet1.xml']) && str_contains($jumboZip['xl/worksheets/sheet1.xml'], '<f>SUM('), 'Jumbo XLSX contains SUM formula');
$ranges = array_values(readPlanSheets($jumboXlsx))[0];
assertEq(planCoverage($batch,$ranges,$halls)['matched'],403,'Read jumbo ranges with serial numbers');
assertEq(planCoverage($assigned,$ranges,$halls)['filled'],403,'Round-trip all hall ranges including shared desks');
assertEq(planCoverage([],$ranges,$halls)['missing'],403,'Range plan shows declared strength before PDFs arrive');
$ranges[0]['toSeat'] = 'UNKNOWN';
assertTrue(!empty(planCoverage($batch,$ranges,$halls)['issues']),'Reject a seat range with an unknown end');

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
