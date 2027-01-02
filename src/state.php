<?php
declare(strict_types=1);
require_once __DIR__.'/views.php';
header('X-Content-Type-Options: nosniff');
session_start(['name'=>'deogiri_exam_seating','cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_path'=>'/']);
const EMPTY_SELECTION = ['activePaperId'=>'all', 'selectedHallFilter'=>'all', 'editingMeta'=>false];
const DEFAULTS = EMPTY_SELECTION + [
    'papers'=>[], 'mode'=>'class', 'pickHallName'=>'32', 'pickHallSide'=>'A',
    'showHallModal'=>false, 'includeSrNo'=>false, 'jumboSessionName'=>'Morning Session', 'jumboDate'=>'30 October 2026',
    'jumboTime'=>'10.00 AM to 11.00 AM', 'jumboSemesterLine'=>'First Year Semester I (Regular)', 'jumboFaculty'=>'science'
];
$state = &$_SESSION['deogiri_state'];
$state = (is_array($state) ? $state : []) + DEFAULTS;
if (!isset($state['deduplicated'])) {
    $state['papers'] = uniquePapers($state['papers']);
    $state['deduplicated'] = true;
    if (!in_array($state['activePaperId'],array_column($state['papers'],'id'),true)) $state = EMPTY_SELECTION + $state;
}
$hallsMaster = loadSavedHalls();
function editablePapers($papers) { return array_filter($papers, fn($p) => !empty($p['students'])); }
function activeIndex($state) {
    $editable = editablePapers($state['papers']);
    $id = $state['activePaperId'];
    if ($id === 'all' && count($editable) > 1) return -1;
    $index = array_search($id, array_column($state['papers'],'id'), true);
    return $index === false ? (array_key_first($editable) ?? -1) : $index;
}
function deriveViewContext($state, $hallsMaster) {
    [$papers,$others] = splitSittings($state);
    $state['papers'] = $papers;
    $otherCount = count($others);
    $editablePapers = array_values(editablePapers($papers));
    $activePaper = $papers[activeIndex($state)] ?? null;
    $isAllSelected = $state['activePaperId'] === 'all' && count($editablePapers) > 1;
    $occupancyMap = buildOccupancyMap($papers);
    $totalStudentsAll = $totalSeatedAll = $jumboSelectedCount = 0;
    foreach ($papers as $p) {
        if (!empty($p['includedInJumbo'])) $jumboSelectedCount += reportStudentCount($p);
        if (empty($p['students'])) continue;
        $totalStudentsAll += count($p['students']);
        $totalSeatedAll += seatedCount($p);
    }
    $remainingCount = count($activePaper['students'] ?? []) - seatedCount($activePaper ?? []);
    $canExportClass = ($isAllSelected ? $totalSeatedAll > 0 : !empty($activePaper['assignments']));
    return compact('papers','otherCount','hallsMaster','editablePapers','activePaper','isAllSelected','occupancyMap',
        'totalStudentsAll','totalSeatedAll','jumboSelectedCount','remainingCount','canExportClass');
}
function reportOptions($state, $kind) {
    ['jumboSessionName'=>$sessionName, 'jumboDate'=>$date, 'jumboTime'=>$time] = $state;
    $examTitle = $state['planHeadings'][$state['planSheet'] ?? '']['examTitle'] ?? 'Theory End Semester Examination (UG) OCT. / NOV. 2026';
    return compact('sessionName','date','time','examTitle') + ['mode'=>$kind === 'daily' ? 'daily-report' : 'seating-plan',
        'sessionLine'=>"$sessionName     Date : $date          Time : $time", 'includeSrNo'=>$state['includeSrNo'],
        'semesterLine'=>$state['jumboSemesterLine'], 'facultyLines'=>match ($state['jumboFaculty']) {
            'plan' => $state['planFacultyLines'],
            'arts-comm' => ARTS_COMMERCE_FACULTY_LINES,
            default => SCIENCE_FACULTY_LINES,
        }];
}
