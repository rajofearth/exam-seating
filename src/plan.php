<?php
declare(strict_types=1);

function planHallKey(string $name): string {
    $key = preg_replace('/[\s.-]+/', '', strtoupper($name));
    return preg_replace(['/^BIOT/', '/^BTSEMINAR/', '/^BTLECT/', '/^JR(?=\d)/'], ['BT','BTSEM','BTLEC',''], $key);
}

function planCourseCode(string $course): string {
    return preg_split('/\s+/u', strtoupper(trim($course)))[0];
}

function planDesks($assignments): Generator {
    foreach ($assignments as $a)
        for ($i=0;$i<$a['count'];$i++) yield [$a['hallName'],$a['side'],($a['deskOffset'] ?? 0)+$i];
}

// Build desk ranges in sheet order, including courses whose PDF has not arrived.
function planCoverage(array $papers, array $rows, array $halls): array {
    $directory = $used = $courses = $uploads = $issues = [];
    $changes = [];
    $total = $filled = $missing = $matched = 0;
    foreach ($halls as $hall) $directory[planHallKey($hall['name'])] = $hall;
    foreach ($papers as $i=>$paper) {
        if (!empty($paper['students'])) $uploads[strtoupper(trim($paper['courseCode']))][] = $i;
    }
    foreach ($rows as $row) {
        $code = planCourseCode($row['course']);
        $name = trim(substr(trim($row['course']),strlen($code))) ?: $code;
        $courses[$code] ??= ['name'=>$name,'count'=>0,'assignments'=>[],'uploads'=>$uploads[$code] ?? [],'filled'=>0];
        $count = $row['count'];
        $courses[$code]['count'] += $count;
        $total += $count;
        $raw = trim($row['hall']);
        $side = 'A';
        $key = planHallKey($raw);
        if ($key === '84B') $side = 'B';
        elseif (!isset($directory[$key]) && preg_match('/^(.+?)[\s-]*([AB])$/i', $raw, $parts)) {
            $side = strtoupper($parts[2]);
            $key = planHallKey($parts[1]);
        }
        if (!isset($directory[$key]) || $count < 1) {
            $courses[$code]['error'] = "Check the hall and seat count for $code ($raw).";
            continue;
        }
        ['name'=>$hallName,'capacity'=>$capacity] = $directory[$key];
        $deskOffset = $used[$key][$side] ?? 0;
        $used[$key][$side] = $deskOffset + $count;
        if ($used[$key][$side] > $capacity) $courses[$code]['error'] = "$raw exceeds its $capacity benches.";
        $courses[$code]['assignments'][] = compact('hallName','side','capacity','count','deskOffset');
    }
    foreach ($courses as $code=>&$course) {
        if (!$course['uploads']) {
            $missing += $course['count'];
            continue;
        }
        $paper = $papers[$course['uploads'][0]];
        $size = count($paper['students']);
        $matched += $size;
        if (count($course['uploads']) > 1) $course['error'] = "Different rosters use $code. Check the files and keep the correct one.";
        elseif ($size !== $course['count']) $course['error'] = "$code has $size students but {$course['count']} planned seats. Check the PDF or sheet.";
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
        if ($course['filled'] !== $size || seatedCount($paper) !== $size) $changes[$code] = $size;
    }
    unset($course);
    foreach ($uploads as $code=>$indices) {
        if (isset($courses[$code])) continue;
        foreach ($indices as $i) foreach ($papers[$i]['assignments'] as $a) {
            $reserved = $used[planHallKey($a['hallName'])][$a['side']] ?? 0;
            if ($a['count'] && $reserved > ($a['deskOffset'] ?? 0))
                $issues[] = "Hall {$a['hallName']}-{$a['side']} already has seats assigned to $code. Review those seats first.";
        }
    }
    return compact('changes','courses','total','filled','missing','matched','issues');
}

function assignFromPlan(array $papers, array $rows, array $halls, &$coverage = null): array {
    $coverage = planCoverage($papers,$rows,$halls);
    if (!$coverage['matched']) throw new RuntimeException('No uploaded course matches this sheet. Assignments unchanged.');
    if ($coverage['issues']) throw new RuntimeException($coverage['issues'][0]);
    foreach ($coverage['changes'] as $code=>$size) {
        $course = $coverage['courses'][$code];
        $i = $course['uploads'][0];
        $papers[$i]['assignments'] = [];
        foreach ($course['assignments'] as $a)
            $papers[$i]['assignments'][] = ['id'=>'hall-'.bin2hex(random_bytes(10))] + $a;
    }
    return $papers;
}
