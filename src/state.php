<?php
declare(strict_types=1);

require_once __DIR__ . '/data.php';

function ensureSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_name('deogiri_exam_seating');
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'path' => '/',
        ]);
        session_start();
    }
}

/**
 * @return array<string, mixed>
 */
function defaultAppState(): array
{
    return [
        'mode' => 'class',               // 'class' | 'jumbo' | 'daily'
        'papers' => [],
        'activePaperId' => 'all',
        'perspective' => 'attendance',   // 'benches' | 'attendance'
        'selectedHallFilter' => 'all',
        'pickHallName' => '32',
        'pickHallSide' => 'A',
        'editingMeta' => false,
        'showHallModal' => false,
        'includeSrNo' => false,
        'jumboSessionName' => 'Morning Session',
        'jumboDate' => '30 October 2026',
        'jumboTime' => '10.00 AM to 11.00 AM',
        'jumboSemesterLine' => 'First Year Semester I (Regular)',
        'jumboFaculty' => 'science',     // 'science' | 'arts-comm'
    ];
}

/**
 * @return array<string, mixed>
 */
function &getAppState(): array
{
    ensureSession();
    if (!is_array($_SESSION['deogiri_state'] ?? null)) $_SESSION['deogiri_state'] = [];
    $_SESSION['deogiri_state'] += defaultAppState();
    return $_SESSION['deogiri_state'];
}

function editablePapers(array $papers): array {
    return array_filter($papers, static fn($p) => !empty($p['students']));
}

function findPaperIndex(array $state, string $id): ?int {
    foreach ($state['papers'] as $idx => $paper) if ($paper['id'] === $id) return $idx;
    return null;
}

function getActivePaperIndex(array $state, ?array $editable = null): ?int {
    $editable ??= editablePapers($state['papers']);
    $id = $state['activePaperId'];
    if ($id === 'all' && count($editable) > 1) return null;
    return findPaperIndex($state, $id) ?? array_key_first($editable);
}

function deriveViewContext(array $state, array $hallsMaster): array {
    $papers = $state['papers'];
    $editable = editablePapers($papers);
    $activePaper = $papers[getActivePaperIndex($state, $editable) ?? -1] ?? null;
    $editablePapers = array_values($editable);
    $isAllSelected = $state['activePaperId'] === 'all' && count($editable) > 1;
    $occupancyMap = buildOccupancyMap($papers);
    $roomBenchViews = buildRoomBenchViews($papers, $hallsMaster);

    $totalStudentsAll = $totalSeatedAll = $pendingPapersCount = $jumboSelectedCount = 0;
    foreach ($papers as $p) {
        if (!empty($p['includedInJumbo'])) $jumboSelectedCount += getPaperStrength($p);
        if (empty($p['students'])) continue;
        $totalStudentsAll += count($p['students']);
        $seated = seatedCount($p);
        $totalSeatedAll += $seated;
        if ($seated < count($p['students'])) $pendingPapersCount++;
    }
    $assignedSum = seatedCount($activePaper ?? []);
    $remainingCount = count($activePaper['students'] ?? []) - $assignedSum;
    $perspective = (string) ($state['perspective'] ?? 'attendance');
    $canExportClass = $perspective === 'benches'
        ? count($roomBenchViews) > 0
        : ($isAllSelected
            ? $totalSeatedAll > 0
            : ($activePaper !== null && !empty($activePaper['assignments'])));

    return compact(
        'papers', 'hallsMaster', 'editablePapers', 'isAllSelected', 'activePaper',
        'occupancyMap', 'roomBenchViews', 'totalStudentsAll', 'totalSeatedAll',
        'pendingPapersCount', 'assignedSum', 'remainingCount', 'jumboSelectedCount', 'canExportClass'
    );
}

function reportOptions(array $state, string $kind): array {
    $sessionName = $state['jumboSessionName'];
    $date = $state['jumboDate'];
    $time = $state['jumboTime'];
    return compact('sessionName', 'date', 'time') + [
        'mode' => $kind === 'daily' ? 'daily-report' : 'seating-plan',
        'sessionLine' => "$sessionName     Date : $date          Time : $time",
        'includeSrNo' => !empty($state['includeSrNo']),
        'semesterLine' => $state['jumboSemesterLine'],
        'facultyLines' => getFacultyLines($state['jumboFaculty']),
    ];
}
