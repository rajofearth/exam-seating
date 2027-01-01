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
function buildOccupancyMap(array $papers): array {
    $map = [];
    foreach ($papers as $p) foreach ($p['assignments'] ?? [] as $a) {
        $map[$a['hallName']] ??= ['A'=>[], 'B'=>[]];
        $map[$a['hallName']][$a['side']][] = ['paperId'=>$p['id'],'className'=>$p['className'],'count'=>$a['count']];
    }
    return $map;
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
function attendanceRows(array $students, ?string $prefix, int $deskOffset = 0): Generator {
    foreach ($students as $i => $student) {
        $number = $i + 1;
        yield [$number, (string)$student['prn'], $student['name'], $student['seatNo'], $prefix === null ? '' : $prefix . ($deskOffset + $number)];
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
