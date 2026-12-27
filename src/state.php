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
    if (!isset($_SESSION['deogiri_state']) || !is_array($_SESSION['deogiri_state'])) {
        $_SESSION['deogiri_state'] = defaultAppState();
    } else {
        // Ensure any newly introduced keys exist
        foreach (defaultAppState() as $k => $v) {
            if (!array_key_exists($k, $_SESSION['deogiri_state'])) {
                $_SESSION['deogiri_state'][$k] = $v;
            }
        }
    }
    return $_SESSION['deogiri_state'];
}

/**
 * Computes derived view helpers from state + hallsMaster.
 *
 * @param array<string, mixed> $state
 * @param array<int, array{name:string, capacity:int, wing:string}> $hallsMaster
 * @return array<string, mixed>
 */
function deriveViewContext(array $state, array $hallsMaster): array
{
    $papers = $state['papers'];
    $editablePapers = array_values(array_filter(
        $papers,
        static fn (array $p): bool => !empty($p['students'])
    ));

    $activePaperId = (string) ($state['activePaperId'] ?? 'all');
    $isAllSelected = ($activePaperId === 'all' && count($editablePapers) > 1);

    $activePaper = null;
    if (!$isAllSelected) {
        foreach ($papers as $p) {
            if (($p['id'] ?? '') === $activePaperId) {
                $activePaper = $p;
                break;
            }
        }
        if ($activePaper === null && count($editablePapers) > 0) {
            $activePaper = $editablePapers[0];
        }
    }

    $occupancyMap = buildOccupancyMap($papers);
    $roomBenchViews = buildRoomBenchViews($papers, $hallsMaster);

    $totalStudentsAll = 0;
    $totalSeatedAll = 0;
    $pendingPapersCount = 0;
    foreach ($editablePapers as $p) {
        $stCount = count($p['students']);
        $seated = 0;
        foreach ($p['assignments'] ?? [] as $a) {
            $seated += (int) ($a['count'] ?? 0);
        }
        $totalStudentsAll += $stCount;
        $totalSeatedAll += $seated;
        if ($seated < $stCount) {
            $pendingPapersCount++;
        }
    }

    $assignedSum = 0;
    $remainingCount = 0;
    if ($activePaper !== null) {
        foreach ($activePaper['assignments'] ?? [] as $a) {
            $assignedSum += (int) ($a['count'] ?? 0);
        }
        $remainingCount = count($activePaper['students'] ?? []) - $assignedSum;
    }

    $jumboSelectedCount = 0;
    foreach ($papers as $p) {
        if (!empty($p['includedInJumbo'])) {
            $jumboSelectedCount += getPaperStrength($p);
        }
    }

    $perspective = (string) ($state['perspective'] ?? 'attendance');
    $canExportClass = $perspective === 'benches'
        ? count($roomBenchViews) > 0
        : ($isAllSelected
            ? $totalSeatedAll > 0
            : ($activePaper !== null && !empty($activePaper['assignments'])));

    return [
        'papers' => $papers,
        'hallsMaster' => $hallsMaster,
        'editablePapers' => $editablePapers,
        'isAllSelected' => $isAllSelected,
        'activePaper' => $activePaper,
        'occupancyMap' => $occupancyMap,
        'roomBenchViews' => $roomBenchViews,
        'totalStudentsAll' => $totalStudentsAll,
        'totalSeatedAll' => $totalSeatedAll,
        'pendingPapersCount' => $pendingPapersCount,
        'assignedSum' => $assignedSum,
        'remainingCount' => $remainingCount,
        'jumboSelectedCount' => $jumboSelectedCount,
        'canExportClass' => $canExportClass,
    ];
}
