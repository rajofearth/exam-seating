<?php
declare(strict_types=1);

function computeHallSlices(array $paper): array {
    $cursor = 0;
    $slices = [];
    foreach ($paper['assignments'] ?? [] as $assignment) {
        $count = max(0, (int)($assignment['count'] ?? 0));
        $students = array_slice($paper['students'] ?? [], $cursor, $count);
        $cursor += $count;
        $deskPrefix = ($assignment['side'] ?? 'A') === 'B' ? 'B' : 'A';
        $label = ($assignment['hallName'] ?? '') . '-' . $deskPrefix;
        $fromSeat = $students[0]['seatNo'] ?? '';
        $toSeat = $students[count($students)-1]['seatNo'] ?? '';
        $slices[] = compact('assignment', 'label', 'students', 'fromSeat', 'toSeat', 'deskPrefix');
    }
    return $slices;
}

function getPaperSummaryRows(array $paper): array {
    $students = $paper['students'] ?? [];
    if (!$students || empty($paper['assignments'])) {
        if (!empty($paper['summaryRows'])) return $paper['summaryRows'];
        if (!$students) return [];
        return [['fromSeat' => $students[0]['seatNo'] ?? '', 'toSeat' => end($students)['seatNo'] ?? '',
                 'hall' => 'Unassigned', 'count' => count($students)]];
    }
    $rows = [];
    foreach (computeHallSlices($paper) as $slice) {
        if ($slice['students']) $rows[] = [
            'fromSeat' => $slice['fromSeat'], 'toSeat' => $slice['toSeat'],
            'hall' => $slice['label'], 'count' => count($slice['students']),
        ];
    }
    return $rows;
}

function getPaperStrength(array $paper): int {
    return count($paper['students'] ?? []) ?: (int)($paper['strengthOverride'] ?? array_sum(array_column($paper['summaryRows'] ?? [], 'count')));
}

function seatedCount(array $paper): int {
    return array_sum(array_column($paper['assignments'] ?? [], 'count'));
}

function pickBalancedSide(array $papers, ?string $excludePaperId = null): string {
    $load = ['A' => 0, 'B' => 0];
    foreach ($papers as $paper) {
        if ($excludePaperId !== null && $paper['id'] === $excludePaperId) continue;
        foreach ($paper['assignments'] ?? [] as $a) $load[$a['side'] ?? 'A'] += $a['count'] ?? 0;
    }
    return $load['A'] <= $load['B'] ? 'A' : 'B';
}

function autoAssignAllPapersAB(array $papers, array $hallsMaster, bool $preserveExisting = false): array
{
    $occupied = $pending = $remaining = [];
    $load = ['A' => 0, 'B' => 0];
    $working = array_values($papers);
    foreach ($working as $idx => &$paper) {
        $paper['assignments'] = $preserveExisting ? array_values($paper['assignments'] ?? []) : [];
        $size = count($paper['students'] ?? []);
        $remaining[$idx] = $size;
        foreach ($paper['assignments'] as $a) {
            $side = ($a['side'] ?? 'A') === 'B' ? 'B' : 'A';
            $occupied[$a['hallName']][$side][$paper['id']] = true;
            $count = (int) ($a['count'] ?? 0);
            $load[$side] += $count;
            $remaining[$idx] -= $count;
        }
        if ($size && $remaining[$idx] > 0) $pending[$idx] = $size;
    }
    unset($paper);

    // Seat larger papers first. Equal sizes keep their original order.
    arsort($pending, SORT_NUMERIC);
    foreach ($pending as $idx => $size) {
        $left = $remaining[$idx];
        $id = $working[$idx]['id'];
        $next = 0;
        $sides = $load['A'] <= $load['B'] ? ['A', 'B'] : ['B', 'A'];
        foreach ($sides as $side) {
            $opposite = $side === 'A' ? 'B' : 'A';
            foreach ($hallsMaster as $room) {
                $name = (string) $room['name'];
                if (isset($occupied[$name][$side]) || isset($occupied[$name][$opposite][$id])) continue;
                $capacity = max(1, (int) $room['capacity']);
                $count = min($capacity, $left);
                $working[$idx]['assignments'][] = [
                    'id' => 'ab-' . $id . '-' . preg_replace('/\s+/', '_', $name) . '-' . $side . '-' . $next++,
                    'hallName' => $name, 'side' => $side, 'count' => $count, 'capacity' => $capacity,
                ];
                $occupied[$name][$side][$id] = true;
                $load[$side] += $count;
                $left -= $count;
                if (!$left) break 2;
            }
        }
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
    $masterCaps = array_column($hallsMaster, 'capacity', 'name');
    $orderIndex = array_flip(array_column($hallsMaster, 'name'));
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
            $roomMap[$hallName] ??= [
                'hallName' => $hallName, 'capacity' => $masterCaps[$hallName] ?? ($slice['assignment']['capacity'] ?? 40),
                'sideADepts' => [], 'sideBDepts' => [], 'sideASeats' => [], 'sideBSeats' => [],
            ];
            $side = $slice['deskPrefix'];
            $roomMap[$hallName]["side{$side}Depts"][] = [
                'className' => $paper['className'], 'courseCode' => $paper['courseCode'], 'count' => count($slice['students']),
            ];
            // Keep the students in desk order. Only the bench chart needs desk numbers.
            array_push($roomMap[$hallName]["side{$side}Seats"], ...$slice['students']);
        }
    }
    $result = array_values($roomMap);
    foreach ($result as &$room) {
        $a = count($room['sideASeats']);
        $b = count($room['sideBSeats']);
        $room['totalBenches'] = max($a, $b);
        $room['totalStudents'] = $a + $b;
    }
    unset($room);
    usort($result, static fn($a, $b) =>
        (($orderIndex[$a['hallName']] ?? PHP_INT_MAX) <=> ($orderIndex[$b['hallName']] ?? PHP_INT_MAX))
        ?: strcmp($a['hallName'], $b['hallName']));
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
            $map[$hallName] ??= ['A' => [], 'B' => []];
            $map[$hallName][$side][] = [
                'paperId' => (string) $p['id'],
                'className' => (string) $p['className'],
                'count' => (int) ($a['count'] ?? 0),
            ];
        }
    }
    return $map;
}

function departmentLabel(array $departments): string {
    return implode(', ', array_map(static fn($d) => "{$d['className']} ({$d['count']})", $departments)) ?: 'Empty';
}

function reportEntries(array $papers): Generator {
    foreach ($papers as $paper) {
        if (empty($paper['includedInJumbo'])) continue;
        $rows = getPaperSummaryRows($paper);
        if (!$rows) continue;
        yield ['paper' => $paper, 'rows' => $rows, 'strength' => getPaperStrength($paper)];
    }
}

function reportHeaders(bool $includeSrNo): array {
    $headers = ['Class', 'Course Code and Course Name', 'Strength'];
    if ($includeSrNo) array_unshift($headers, 'Sr.');
    return $headers;
}

const ATTENDANCE_COLUMNS = ['SR', 'PRN', 'STUDENT NAME', 'SEAT NO.', 'DESK NO.'];
const BENCH_COLUMNS = ['Desk', 'Seat No.', 'Student Name'];

function attendanceRows(array $students, ?string $prefix): Generator {
    foreach ($students as $i => $student) {
        $number = $i + 1;
        yield [$number, (string)$student['prn'], $student['name'], $student['seatNo'], $prefix === null ? '' : $prefix . $number];
    }
}

function benchRows(array $room, string $empty = ''): Generator {
    for ($i = 0; $i < $room['totalBenches']; $i++) {
        $row = [$i + 1];
        foreach (['A', 'B'] as $side) {
            $student = $room["side{$side}Seats"][$i] ?? null;
            array_push($row, $student ? $side . ($i + 1) : $empty, $student['seatNo'] ?? $empty, $student['name'] ?? '');
        }
        yield $row;
    }
}
