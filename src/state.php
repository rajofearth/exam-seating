<?php
declare(strict_types=1);
require_once __DIR__.'/views.php';
header('X-Content-Type-Options: nosniff');
session_start(['name'=>'deogiri_exam_seating','cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_path'=>'/']);
const EMPTY_SELECTION = ['activePaperId'=>'all', 'selectedHallFilter'=>'all', 'editingMeta'=>false];
const DEFAULTS = EMPTY_SELECTION + [
    'papers'=>[], 'mode'=>'class', 'perspective'=>'attendance', 'pickHallName'=>'32', 'pickHallSide'=>'A',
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
    $papers = $state['papers'];
    $editablePapers = array_values(editablePapers($papers));
    $activePaper = $papers[activeIndex($state)] ?? null;
    $isAllSelected = $state['activePaperId'] === 'all' && count($editablePapers) > 1;
    $occupancyMap = buildOccupancyMap($papers);
    $roomBenchViews = buildRoomBenchViews($papers, $hallsMaster);
    $totalStudentsAll = $totalSeatedAll = $pendingPapersCount = $jumboSelectedCount = 0;
    foreach ($papers as $p) {
        if (!empty($p['includedInJumbo'])) $jumboSelectedCount += getPaperStrength($p);
        if (empty($p['students'])) continue;
        $totalStudentsAll += count($p['students']);
        $totalSeatedAll += $seated = seatedCount($p);
        if ($seated < count($p['students'])) $pendingPapersCount++;
    }
    $assignedSum = seatedCount($activePaper ?? []);
    $remainingCount = count($activePaper['students'] ?? []) - $assignedSum;
    $canExportClass = $state['perspective'] === 'benches' ? !!$roomBenchViews : ($isAllSelected ? $totalSeatedAll > 0 : !empty($activePaper['assignments']));
    return compact('papers','hallsMaster','editablePapers','activePaper','isAllSelected','occupancyMap','roomBenchViews',
        'totalStudentsAll','totalSeatedAll','pendingPapersCount','jumboSelectedCount','assignedSum','remainingCount','canExportClass');
}
function reportOptions($state, $kind) {
    ['jumboSessionName'=>$sessionName, 'jumboDate'=>$date, 'jumboTime'=>$time] = $state;
    return compact('sessionName','date','time') + ['mode'=>$kind === 'daily' ? 'daily-report' : 'seating-plan',
        'sessionLine'=>"$sessionName     Date : $date          Time : $time", 'includeSrNo'=>$state['includeSrNo'],
        'semesterLine'=>$state['jumboSemesterLine'], 'facultyLines'=>$state['jumboFaculty'] === 'arts-comm' ? ARTS_COMMERCE_FACULTY_LINES : SCIENCE_FACULTY_LINES];
}
