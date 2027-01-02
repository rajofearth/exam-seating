<?php
declare(strict_types=1);

function planHallKey(string $name): string {
    $key = preg_replace('/[\s.-]+/', '', strtoupper($name));
    return preg_replace(['/^BIOT/', '/^BTSEMINAR/', '/^BTLECT/', '/^JR(?=\d)/'], ['BT','BTSEM','BTLEC',''], $key);
}

function planCourseCode(string $course): string {
    return preg_split('/\s+/u', strtoupper(trim($course)))[0];
}

function planStartTime(string $time): string {
    return preg_match('/^\s*0?(\d{1,2})[.:](\d\d)\s*([AP]M)/i',$time,$m)
        ? $m[1].':'.$m[2].strtoupper($m[3]) : '';
}

// Only separate sittings that the workbook actually identifies. Keep unrelated
// uploads visible so staff can still inspect them and correct the headers.
function splitSittings(array $state): array {
    $headings = $state['planHeadings'] ?? [];
    $current = $headings[$state['planSheet'] ?? ''] ?? [];
    if (count($headings)<2 || empty($current['date'])) return [$state['papers'],[]];
    $active = $others = [];
    foreach ($state['papers'] as $paper) {
        $start = planStartTime($paper['time'] ?? '');
        $matches = static fn($h) => ($h['date'] ?? '') === $paper['date']
            && (!$start || empty($h['start']) || $h['start'] === $start);
        if (empty($paper['students']) || $matches($current) || !array_filter($headings,$matches)) $active[] = $paper;
        else $others[] = $paper;
    }
    return [$active,$others];
}

function planClassKey(string $name): string {
    $key = preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
    return match ($key) {
        'BSCBIOINFORMATICS' => 'BSCBIOINF',
        'BSCBIOTECHNOLOGY' => 'BSCBIOTECH',
        'BSCCOMPUTERSCI', 'BSCCOMPUTERSCIENCE', 'BCS', 'COMPUTERSCIENCE' => 'BSCCS',
        'BSCDATASCIENCE', 'BSCDS', 'DATASCIENCE' => 'BSCDATASCI',
        'BSCFORENSICSCIENCE' => 'BSCFORENSICSCI',
        'BSCINFORMATIONTECH', 'BSCINFORMATIONTECHNOLOGY', 'INFORMATIONTECHNOLOGY' => 'BSCIT',
        'BVOCMULTIMEDIAANIMATION' => 'BVOCMA',
        default => $key,
    };
}
function planSubjectKey(string $name): string {
    return preg_replace('/[^A-Z0-9]/','',strtoupper($name));
}

function planDesks($assignments): Generator {
    foreach ($assignments as $a)
        for ($i=0;$i<$a['count'];$i++) yield [$a['hallName'],$a['side'],($a['deskOffset'] ?? 0)+$i];
}

// Build desk ranges in sheet order, including courses whose PDF has not arrived.
function planCoverage(array $papers, array $rows, array $halls, array $heading = []): array {
    $directory = $used = $courses = $uploads = $issues = [];
    $changes = $classes = $paperKeys = $rangeOffsets = $unknown = [];
    $total = $filled = $missing = $matched = 0;
    foreach ($halls as $hall) $directory[planHallKey($hall['name'])] = $hall;
    foreach ($rows as $row)
        $classes[planCourseCode($row['course'])][planClassKey($row['className'] ?? '')] = true;
    // A code alone identifies a paper only if it occurs in one class.
    // Never resolve a shared code by upload order or by roster size.
    $paperKey = static fn($code,$class) => count($classes[$code] ?? []) > 1
        ? $code.'|'.planClassKey($class) : $code;
    foreach ($papers as $i=>$paper) {
        if (empty($paper['students'])) continue;
        $code = strtoupper(trim($paper['courseCode']));
        $id = $paperKey($code,$paper['className']);
        $paperKeys[$paper['id']] = $id;
        $uploads[$id][] = $i;
    }
    foreach ($rows as $row) {
        $code = planCourseCode($row['course']);
        $className = $row['className'] ?? '';
        $id = $paperKey($code,$className);
        $name = trim(substr(trim($row['course']),strlen($code))) ?: $code;
        $courses[$id] ??= compact('name','code','className') +
            ['count'=>0,'assignments'=>[],'uploads'=>$uploads[$id] ?? [],'filled'=>0];
        if (isset($row['strength'])) $courses[$id]['strength'] = ($courses[$id]['strength'] ?? 0) + $row['strength'];
        $count = $row['count'];
        $unresolved = false;
        if (isset($row['fromSeat'])) {
            // Seat numbers have gaps. Count actual students between the printed endpoints.
            $index = $uploads[$id][0] ?? null;
            $offset = $rangeOffsets[$id] ?? 0;
            $count = $row['strength'] ?? 0;
            if ($index === null) {
                $unresolved = true;
            } else {
                $students = $papers[$index]['students'];
                $end = $offset;
                while (isset($students[$end]) && $students[$end]['seatNo'] !== $row['toSeat']) $end++;
                if (($students[$offset]['seatNo'] ?? null) !== $row['fromSeat'] || !isset($students[$end])) {
                    $courses[$id]['error'] = "Check the seat range for $className $code in {$row['hall']}.";
                    $unresolved = true;
                } else {
                    $count = $end - $offset + 1;
                    $rangeOffsets[$id] = $end + 1;
                }
            }
        }
        $courses[$id]['count'] += $count;
        $total += $count;
        $raw = trim($row['hall']);
        $side = 'A';
        $key = planHallKey($raw);
        if ($key === '84B') $side = 'B';
        elseif (!isset($directory[$key]) && preg_match('/^(.+?)[\s-]*([AB])$/i', $raw, $parts)) {
            $side = strtoupper($parts[2]);
            $key = planHallKey($parts[1]);
        }
        if ($unresolved) {
            $unknown[$key][$side] = "$className $code";
            continue;
        }
        if (isset($unknown[$key][$side]))
            $courses[$id]['error'] = "Resolve the earlier range for {$unknown[$key][$side]} before assigning desks in $raw.";
        if (!isset($directory[$key]) || $count < 1) {
            $courses[$id]['error'] = "Check the hall and seat count for $className $code ($raw).";
            continue;
        }
        ['name'=>$hallName,'capacity'=>$capacity] = $directory[$key];
        $deskOffset = $used[$key][$side] ?? 0;
        $used[$key][$side] = $deskOffset + $count;
        if ($used[$key][$side] > $capacity) $courses[$id]['error'] = "$raw exceeds its $capacity benches.";
        $courses[$id]['assignments'][] = compact('hallName','side','capacity','count','deskOffset');
    }
    foreach ($courses as $id=>&$course) {
        if (!$course['uploads']) {
            $missing += $course['count'];
            continue;
        }
        $paper = $papers[$course['uploads'][0]];
        $size = count($paper['students']);
        $matched += $size;
        $label = trim($course['className'].' '.$course['code']);
        $subject = planSubjectKey($paper['courseName']);
        if (isset($course['error'])) {
            $issues[] = $course['error'];
            continue;
        }
        if (count($course['uploads']) > 1) $course['error'] = "Different rosters use $label. Check the files and keep the correct one.";
        elseif (!$subject) $course['error'] = "Missing course name for $label.";
        elseif (!$paper['date'] || !planStartTime($paper['time']))
            $course['error'] = "Check the exam date and time for $label.";
        elseif (isset($heading['date']) && strcasecmp($heading['date'],$paper['date']) !== 0)
            $course['error'] = "Exam date differs from the selected sheet ({$heading['date']}).";
        elseif (!empty($heading['start']) && $heading['start'] !== planStartTime($paper['time']))
            $course['error'] = "Exam start differs from the selected sheet ({$heading['start']}).";
        elseif ($course['className'] && planClassKey($course['className']) !== planClassKey($paper['className']))
            $course['error'] = "Class differs from the plan for $code. Expected {$course['className']}.";
        elseif ($course['name'] !== $course['code'] && planClassKey($subject) !== planClassKey($course['name']))
            $course['error'] = "Course name differs from the plan for $code. Expected {$course['name']}.";
        elseif ($size !== $course['count']) $course['error'] = "$label has $size students but {$course['count']} planned seats. Check the PDF or sheet.";
        elseif (isset($course['strength']) && $course['strength'] !== $size)
            $course['error'] = "$label has $size students but the sheet lists a strength of {$course['strength']}.";
        if (isset($course['error'])) {
            $issues[] = $course['error'];
            continue;
        }
        // Credit only students whose current desk matches their position in the plan.
        $actual = planDesks($paper['assignments']);
        foreach (planDesks($course['assignments']) as $desk) {
            if ($actual->current() === $desk) $course['filled']++;
            $actual->next();
        }
        $filled += $course['filled'];
        if ($course['filled'] !== $size || seatedCount($paper) !== $size) $changes[$id] = $size;
    }
    unset($course);
    foreach ($uploads as $id=>$indices) {
        if (isset($courses[$id])) continue;
        $code = strtoupper(trim($papers[$indices[0]]['courseCode']));
        if (isset($classes[$code])) {
            $issues[] = "Check the class in {$papers[$indices[0]]['fileName']}. Several classes use $code. Edit the sheet header to match the plan.";
        }
        foreach ($indices as $i) foreach ($papers[$i]['assignments'] as $a) {
            $reserved = $used[planHallKey($a['hallName'])][$a['side']] ?? 0;
            if ($a['count'] && $reserved > ($a['deskOffset'] ?? 0))
                $issues[] = "Hall {$a['hallName']}-{$a['side']} already has seats assigned to $code. Review those seats first.";
        }
    }
    return compact('changes','courses','paperKeys','total','filled','missing','matched','issues');
}

function assignFromPlan(array $papers, array $rows, array $halls, &$coverage = null, array $heading = []): array {
    $coverage = planCoverage($papers,$rows,$halls,$heading);
    if (!$coverage['matched']) throw new RuntimeException('No uploaded course matches this sheet. Assignments unchanged.');
    if ($coverage['issues']) throw new RuntimeException($coverage['issues'][0]);
    foreach ($coverage['changes'] as $id=>$size) {
        $course = $coverage['courses'][$id];
        $i = $course['uploads'][0];
        $papers[$i]['assignments'] = [];
        foreach ($course['assignments'] as $a)
            $papers[$i]['assignments'][] = ['id'=>'hall-'.bin2hex(random_bytes(10))] + $a;
    }
    return $papers;
}
