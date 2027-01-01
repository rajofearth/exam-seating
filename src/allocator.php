<?php
declare(strict_types=1);
function hallLabel($name,$side) {
    return $name === '84-B' && $side === 'B' ? $name : $name.'-'.$side;
}
function computeHallSlices(array $paper): array {
    $offset = 0;
    $out = [];
    foreach ($paper['assignments'] ?? [] as $assignment) {
        $count = max(0, (int)$assignment['count']);
        $students = array_slice($paper['students'] ?? [], $offset, $count);
        $offset += $count;
        $deskPrefix = ($assignment['side'] ?? 'A') === 'B' ? 'B' : 'A';
        $label = hallLabel($assignment['hallName'],$deskPrefix);
        $out[] = compact('assignment','students','deskPrefix','label') + seatRange($students);
    }
    return $out;
}
function seatRange($students) {
    return ['fromSeat'=>$students[0]['seatNo'] ?? '', 'toSeat'=>end($students)['seatNo'] ?? ''];
}
function getPaperSummaryRows($paper) {
    $students = $paper['students'] ?? [];
    if (!$students || empty($paper['assignments']))
        return $paper['summaryRows'] ?? ($students ? [seatRange($students) + ['hall'=>'Unassigned','count'=>count($students)]] : []);
    $rows = [];
    foreach (computeHallSlices($paper) as $s) if ($s['students'])
        $rows[] = ['fromSeat'=>$s['fromSeat'], 'toSeat'=>$s['toSeat'], 'hall'=>$s['label'], 'count'=>count($s['students'])];
    return $rows;
}
function getPaperStrength($p) {
    return count($p['students'] ?? []) ?: (int)($p['strengthOverride'] ?? array_sum(array_column($p['summaryRows'] ?? [],'count')));
}
function seatedCount($p) { return array_sum(array_column($p['assignments'] ?? [],'count')); }
function pickBalancedSide($papers, $exclude = null) {
    $balance = 0;
    foreach ($papers as $p) if ($p['id'] !== $exclude)
        foreach ($p['assignments'] as $a) $balance += $a['side'] === 'A' ? $a['count'] : -$a['count'];
    return $balance <= 0 ? 'A' : 'B';
}
function autoAssignAllPapersAB(array $papers, array $hallsMaster, bool $preserveExisting = false): array {
    $occupied = $pending = $remaining = [];
    $load = ['A' => 0, 'B' => 0];
    $working = array_values($papers);
    foreach ($working as $idx => $paper) {
        $assignments = $working[$idx]['assignments'] = $preserveExisting ? ($paper['assignments'] ?? []) : [];
        $size = count($paper['students'] ?? []);
        $remaining[$idx] = $size - seatedCount($working[$idx]);
        foreach ($assignments as $a) {
            $occupied[$a['hallName']][$a['side']][$paper['id']] = true;
            $load[$a['side']] += $a['count'];
        }
        if ($remaining[$idx] > 0) $pending[$idx] = $size;
    }
    // Seat larger papers first. Equal sizes keep their original order.
    arsort($pending, SORT_NUMERIC);
    foreach ($pending as $idx => $size) {
        $left = $remaining[$idx];
        $id = $working[$idx]['id'];
        $next = 0;
        $sides = $load['A'] <= $load['B'] ? ['A', 'B'] : ['B', 'A'];
        foreach ($sides as $side) {
            $opposite = $side === 'A' ? 'B' : 'A';
            foreach ($hallsMaster as ['name'=>$name, 'capacity'=>$capacity]) {
                if (isset($occupied[$name][$side]) || isset($occupied[$name][$opposite][$id])) continue;
                $count = min($capacity,$left);
                $token = 'ab-'.$id.'-'.preg_replace('/\s+/', '_', $name).'-'.$side.'-'.$next++;
                $working[$idx]['assignments'][] = ['id'=>$token,'hallName'=>$name,'side'=>$side,'count'=>$count,'capacity'=>$capacity];
                $occupied[$name][$side][$id] = true;
                $load[$side] += $count;
                $left -= $count;
                if (!$left) break 2;
            }
        }
    }
    return $working;
}
function buildRoomBenchViews(array $papers, array $hallsMaster): array {
    $masterCaps = array_column($hallsMaster, 'capacity', 'name');
    $orderIndex = array_flip(array_column($hallsMaster, 'name'));
    $roomMap = [];
    foreach ($papers as $paper) foreach (computeHallSlices($paper) as $slice) {
        if (!$slice['students']) continue;
        $hallName = $slice['assignment']['hallName'];
        $side = $slice['deskPrefix'];
        $roomMap[$hallName] ??= ['hallName'=>$hallName, 'capacity'=>$masterCaps[$hallName] ?? $slice['assignment']['capacity'] ?? 40,
            'sideADepts'=>[], 'sideBDepts'=>[], 'sideASeats'=>[], 'sideBSeats'=>[]];
        $roomMap[$hallName]["side{$side}Depts"][] = ['className'=>$paper['className'],'courseCode'=>$paper['courseCode'],'count'=>count($slice['students'])];
        array_push($roomMap[$hallName]["side{$side}Seats"], ...$slice['students']);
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
function buildOccupancyMap(array $papers): array {
    $map = [];
    foreach ($papers as $p) foreach ($p['assignments'] ?? [] as $a) {
        $map[$a['hallName']] ??= ['A'=>[], 'B'=>[]];
        $map[$a['hallName']][$a['side']][] = ['paperId'=>$p['id'],'className'=>$p['className'],'count'=>$a['count']];
    }
    return $map;
}
function departmentLabel(array $departments): string {
    return implode(', ', array_map(static fn($d) => "{$d['className']} ({$d['count']})", $departments)) ?: 'Empty';
}
function reportStudentCount($paper) {
    return empty($paper['students']) ? getPaperStrength($paper) : min(seatedCount($paper),count($paper['students']));
}
function reportEntries(array $papers): Generator {
    foreach ($papers as $paper) {
        if (!empty($paper['students']) && !seatedCount($paper)) continue;
        if (empty($paper['includedInJumbo']) || !($rows = getPaperSummaryRows($paper))) continue;
        yield ['paper' => $paper, 'rows' => $rows, 'strength' => getPaperStrength($paper)];
    }
}
function reportHeaders(bool $includeSrNo): array {
    return array_merge($includeSrNo ? ['Sr.'] : [], ['Class','Course Code and Course Name','Strength']);
}
const ATTENDANCE_COLUMNS = ['SR', 'PRN', 'STUDENT NAME', 'SEAT NO.', 'DESK NO.'];
const BENCH_COLUMNS = ['Desk', 'Seat No.', 'Student Name'];
function attendanceRows(array $students, ?string $prefix, int $deskOffset = 0): Generator {
    foreach ($students as $i => $student) {
        $number = $i + 1;
        yield [$number, (string)$student['prn'], $student['name'], $student['seatNo'], $prefix === null ? '' : $prefix . ($deskOffset + $number)];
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

function nextDeskOffset($papers,$hall,$side) {
    $end = 0;
    foreach ($papers as $paper) foreach ($paper['assignments'] ?? [] as $a)
        if ($a['hallName'] === $hall && $a['side'] === $side)
            $end = max($end,($a['deskOffset'] ?? 0)+$a['count']);
    return $end;
}
function assignmentLimit($papers,$row,$capacity,$available) {
    $start = $row['deskOffset'] ?? 0;
    foreach ($papers as $paper) foreach ($paper['assignments'] ?? [] as $a) {
        if ($a['id'] === $row['id'] || $a['hallName'] !== $row['hallName'] || $a['side'] !== $row['side']) continue;
        $other = $a['deskOffset'] ?? 0;
        if ($other >= $start) $capacity = min($capacity,$other);
    }
    return min($available,$capacity-$start);
}
