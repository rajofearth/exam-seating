<?php
declare(strict_types=1);

/**
 * Slices a paper's students into hall assignment blocks.
 *
 * @param array<string, mixed> $paper
 * @return array<int, array<string, mixed>>
 */
function computeHallSlices(array $paper): array
{
    $students = $paper['students'] ?? [];
    $assignments = $paper['assignments'] ?? [];
    $cursor = 0;
    $slices = [];

    foreach ($assignments as $assignment) {
        $count = max(0, (int) ($assignment['count'] ?? 0));
        $slice = array_slice($students, $cursor, $count);
        $cursor += $count;
        $side = ($assignment['side'] ?? 'A') === 'B' ? 'B' : 'A';
        $hallName = (string) ($assignment['hallName'] ?? '');
        $first = $slice[0] ?? null;
        $last = count($slice) > 0 ? $slice[count($slice) - 1] : null;

        $slices[] = [
            'assignment' => $assignment,
            'label' => $hallName . '-' . $side,
            'students' => $slice,
            'fromSeat' => $first['seatNo'] ?? '',
            'toSeat' => $last['seatNo'] ?? '',
            'deskPrefix' => $side,
        ];
    }

    return $slices;
}

/**
 * Returns hall summary rows for Jumbo / Daily Report tables.
 * Unassigned PDF classes remain visible with hall = "Unassigned".
 *
 * @param array<string, mixed> $paper
 * @return array<int, array{fromSeat:string, toSeat:string, hall:string, count:int}>
 */
function getPaperSummaryRows(array $paper): array
{
    $students = $paper['students'] ?? [];
    $assignments = $paper['assignments'] ?? [];

    if (count($students) > 0 && count($assignments) > 0) {
        $rows = [];
        foreach (computeHallSlices($paper) as $slice) {
            if (count($slice['students']) === 0) {
                continue;
            }
            $rows[] = [
                'fromSeat' => (string) $slice['fromSeat'],
                'toSeat' => (string) $slice['toSeat'],
                'hall' => (string) $slice['label'],
                'count' => count($slice['students']),
            ];
        }
        return $rows;
    }

    if (!empty($paper['summaryRows']) && is_array($paper['summaryRows'])) {
        return $paper['summaryRows'];
    }

    if (count($students) > 0) {
        return [
            [
                'fromSeat' => (string) ($students[0]['seatNo'] ?? ''),
                'toSeat' => (string) ($students[count($students) - 1]['seatNo'] ?? ''),
                'hall' => 'Unassigned',
                'count' => count($students),
            ],
        ];
    }

    return [];
}

/**
 * @param array<string, mixed> $paper
 */
function getPaperStrength(array $paper): int
{
    $students = $paper['students'] ?? [];
    if (count($students) > 0) {
        return count($students);
    }
    if (isset($paper['strengthOverride']) && $paper['strengthOverride'] !== null) {
        return (int) $paper['strengthOverride'];
    }
    $sum = 0;
    foreach ($paper['summaryRows'] ?? [] as $row) {
        $sum += (int) ($row['count'] ?? 0);
    }
    return $sum;
}

/**
 * Picks the freer side ('A' or 'B') across the session.
 *
 * @param array<int, array<string, mixed>> $papers
 */
function pickBalancedSide(array $papers, ?string $excludePaperId = null): string
{
    $totalA = 0;
    $totalB = 0;
    foreach ($papers as $p) {
        if ($excludePaperId !== null && ($p['id'] ?? '') === $excludePaperId) {
            continue;
        }
        foreach ($p['assignments'] ?? [] as $a) {
            if (($a['side'] ?? 'A') === 'A') {
                $totalA += (int) ($a['count'] ?? 0);
            } else {
                $totalB += (int) ($a['count'] ?? 0);
            }
        }
    }
    return $totalA <= $totalB ? 'A' : 'B';
}

/**
 * Smart multi-department A/B auto-allocator.
 * Places different classes onto Side A and Side B of the same physical rooms,
 * never placing the same class on both sides of one room.
 *
 * @param array<int, array<string, mixed>> $papers
 * @param array<int, array{name:string, capacity:int, wing:string}> $hallsMaster
 * @return array<int, array<string, mixed>>
 */
function autoAssignAllPapersAB(array $papers, array $hallsMaster, bool $preserveExisting = false): array
{
    $occupied = [];
    $markUsed = static function (string $hallName, string $side, string $paperId) use (&$occupied): void {
        $key = $hallName . '::' . $side;
        $occupied[$key][$paperId] = true;
    };
    $isSideTaken = static function (string $hallName, string $side) use (&$occupied): bool {
        $key = $hallName . '::' . $side;
        return !empty($occupied[$key]);
    };
    $hasSamePaperOnOpposite = static function (string $hallName, string $side, string $paperId) use (&$occupied): bool {
        $opp = $side === 'A' ? 'B' : 'A';
        $key = $hallName . '::' . $opp;
        return !empty($occupied[$key][$paperId]);
    };

    $loadA = 0;
    $loadB = 0;
    $working = [];

    foreach ($papers as $p) {
        $copy = $p;
        if ($preserveExisting && !empty($p['assignments'])) {
            $kept = [];
            foreach ($p['assignments'] as $a) {
                $kept[] = $a;
                $side = ($a['side'] ?? 'A') === 'B' ? 'B' : 'A';
                $markUsed((string) $a['hallName'], $side, (string) $p['id']);
                if ($side === 'A') {
                    $loadA += (int) ($a['count'] ?? 0);
                } else {
                    $loadB += (int) ($a['count'] ?? 0);
                }
            }
            $copy['assignments'] = $kept;
        } else {
            $copy['assignments'] = [];
        }
        $working[] = $copy;
    }

    $indicesToAssign = [];
    foreach ($working as $idx => $p) {
        $studentCount = count($p['students'] ?? []);
        if ($studentCount === 0) {
            continue;
        }
        $seated = 0;
        foreach ($p['assignments'] as $a) {
            $seated += (int) ($a['count'] ?? 0);
        }
        if ($seated < $studentCount) {
            $indicesToAssign[] = ['idx' => $idx, 'size' => $studentCount];
        }
    }

    // Largest-first so biggest class anchors Side A and smaller classes pack opposite on Side B
    usort($indicesToAssign, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);

    foreach ($indicesToAssign as $entry) {
        $idx = $entry['idx'];
        $p = &$working[$idx];
        $seated = 0;
        foreach ($p['assignments'] as $a) {
            $seated += (int) ($a['count'] ?? 0);
        }
        $left = count($p['students']) - $seated;
        if ($left <= 0) {
            continue;
        }

        $primarySide = $loadA <= $loadB ? 'A' : 'B';
        $secondarySide = $primarySide === 'A' ? 'B' : 'A';
        $newAssignments = [];

        foreach ([$primarySide, $secondarySide] as $side) {
            foreach ($hallsMaster as $room) {
                if ($left <= 0) {
                    break;
                }
                $roomName = (string) $room['name'];
                $cap = max(1, (int) $room['capacity']);
                if ($isSideTaken($roomName, $side)) {
                    continue;
                }
                if ($hasSamePaperOnOpposite($roomName, $side, (string) $p['id'])) {
                    continue;
                }

                $take = min($cap, $left);
                $newAssignments[] = [
                    'id' => 'ab-' . $p['id'] . '-' . preg_replace('/\s+/', '_', $roomName) . '-' . $side . '-' . count($newAssignments),
                    'hallName' => $roomName,
                    'side' => $side,
                    'count' => $take,
                    'capacity' => $cap,
                ];
                $markUsed($roomName, $side, (string) $p['id']);
                if ($side === 'A') {
                    $loadA += $take;
                } else {
                    $loadB += $take;
                }
                $left -= $take;
            }
        }

        $p['assignments'] = array_merge($p['assignments'], $newAssignments);
        unset($p);
    }

    return $working;
}

/**
 * Builds physical room-by-room bench pairings combining Side A and Side B
 * across all uploaded classes.
 *
 * @param array<int, array<string, mixed>> $papers
 * @param array<int, array{name:string, capacity:int, wing:string}> $hallsMaster
 * @return array<int, array<string, mixed>>
 */
function buildRoomBenchViews(array $papers, array $hallsMaster): array
{
    $masterCaps = [];
    $orderIndex = [];
    foreach ($hallsMaster as $i => $h) {
        $masterCaps[(string) $h['name']] = (int) $h['capacity'];
        $orderIndex[(string) $h['name']] = $i;
    }

    $roomMap = [];
    foreach ($papers as $paper) {
        if (empty($paper['students']) || empty($paper['assignments'])) {
            continue;
        }
        foreach (computeHallSlices($paper) as $slice) {
            if (empty($slice['students'])) {
                continue;
            }
            $hallName = (string) $slice['assignment']['hallName'];
            if (!isset($roomMap[$hallName])) {
                $roomMap[$hallName] = [
                    'hallName' => $hallName,
                    'capacity' => $masterCaps[$hallName] ?? (int) ($slice['assignment']['capacity'] ?? 40),
                    'sideADepts' => [],
                    'sideBDepts' => [],
                    'sideASeats' => [],
                    'sideBSeats' => [],
                    'totalBenches' => 0,
                    'totalStudents' => 0,
                ];
            }

            $isA = ($slice['assignment']['side'] ?? 'A') === 'A';
            $seatsKey = $isA ? 'sideASeats' : 'sideBSeats';
            $deptsKey = $isA ? 'sideADepts' : 'sideBDepts';
            $side = $isA ? 'A' : 'B';

            $offset = count($roomMap[$hallName][$seatsKey]);
            $roomMap[$hallName][$deptsKey][] = [
                'className' => (string) $paper['className'],
                'courseCode' => (string) $paper['courseCode'],
                'count' => count($slice['students']),
            ];

            foreach ($slice['students'] as $idx => $student) {
                $roomMap[$hallName][$seatsKey][] = [
                    'className' => (string) $paper['className'],
                    'courseCode' => (string) $paper['courseCode'],
                    'deskNo' => $side . ($offset + $idx + 1),
                    'student' => $student,
                ];
            }
        }
    }

    $result = array_values($roomMap);
    foreach ($result as &$room) {
        $room['totalBenches'] = max(count($room['sideASeats']), count($room['sideBSeats']));
        $room['totalStudents'] = count($room['sideASeats']) + count($room['sideBSeats']);
    }
    unset($room);

    usort($result, static function (array $a, array $b) use ($orderIndex): int {
        $ia = $orderIndex[$a['hallName']] ?? 9999;
        $ib = $orderIndex[$b['hallName']] ?? 9999;
        if ($ia !== $ib) {
            return $ia <=> $ib;
        }
        return strcmp($a['hallName'], $b['hallName']);
    });

    return $result;
}

/**
 * Builds live cross-department A/B occupancy map keyed by hall name.
 *
 * @param array<int, array<string, mixed>> $papers
 * @return array<string, array{A:array<int, array<string, mixed>>, B:array<int, array<string, mixed>>}>
 */
function buildOccupancyMap(array $papers): array
{
    $map = [];
    foreach ($papers as $p) {
        foreach ($p['assignments'] ?? [] as $a) {
            $hallName = (string) $a['hallName'];
            $side = ($a['side'] ?? 'A') === 'B' ? 'B' : 'A';
            if (!isset($map[$hallName])) {
                $map[$hallName] = ['A' => [], 'B' => []];
            }
            $map[$hallName][$side][] = [
                'paperId' => (string) $p['id'],
                'className' => (string) $p['className'],
                'count' => (int) ($a['count'] ?? 0),
            ];
        }
    }
    return $map;
}
