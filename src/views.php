<?php
declare(strict_types=1);
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/allocator.php';
require_once __DIR__ . '/plan.php';
require_once __DIR__ . '/review.php';
function h(string|int|float|null $val): string {
    return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function fmtIn(int $num): string {
    return preg_replace('/\B(?=(?:\d{2})*\d{3}$)/', ',', (string)$num);
}
function iconSvg(string $name, int $size = 15, string $extraClass = ''): string {
    $cls = $extraClass !== '' ? ' class="' . h($extraClass) . '"' : '';
    $attrs = 'width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"' . $cls . ' aria-hidden="true"';
    $shape = match ($name) {
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
        'pdf' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
        'xls' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M8 13l4 4"/><path d="M12 13l-4 4"/>',
        'printer' => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'buildings' => '<rect x="4" y="2" width="16" height="20" rx="1"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01M16 6h.01M12 6h.01M8 10h.01M16 10h.01M12 10h.01M8 14h.01M16 14h.01M12 14h.01"/>',
        'shuffle' => '<polyline points="16 3 21 3 21 8"/><line x1="4" y1="20" x2="21" y2="3"/><polyline points="21 16 21 21 16 21"/><line x1="15" y1="15" x2="21" y2="21"/><line x1="4" y1="4" x2="9" y2="9"/>',
        'trash' => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
        'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
        'minus' => '<line x1="5" y1="12" x2="19" y2="12"/>',
        'x' => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        'reset' => '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>',
        default => '',
    };
    return $shape === '' ? '' : "<svg $attrs>$shape</svg>";
}
function actionButton(string $action, string $class, string $label, string $icon, array $data = [], bool $disabled = false, int $size = 15): string {
    $attrs = $disabled ? ' disabled' : '';
    if ($action !== 'upload') $data = ['action' => $action] + $data;
    foreach ($data as $key => $value) $attrs .= ' data-' . $key . '="' . h($value) . '"';
    $text = $action === 'export' ? '<span class="export-label">' . h($label) . '</span>' : h($label);
    if (in_array($action,['toggle_hall_modal','print','export'])) $attrs .= ' aria-label="'.h($label).'" title="'.h($label).'"';
    $svg = iconSvg($icon, $size, $icon === 'pdf' ? 'icon-accent' : '');
    return "<button type=\"button\" class=\"btn $class\"$attrs>$svg$text</button>";
}
function formatRoomOptionLabel(array $room, array $occupancyMap): string {
    $occ = $occupancyMap[$room['name']] ?? null;
    if ($occ === null || (empty($occ['A']) && empty($occ['B']))) {
        return $room['name'] . ' (cap ' . $room['capacity'] . ')';
    }
    $shortClass = static function (string $name): string {
        $trimmed = trim((string) preg_replace('/^B\.Sc\.\s+/i', '', $name));
        return $trimmed !== '' ? $trimmed : $name;
    };
    $labels = [];
    foreach (['A', 'B'] as $side) {
        $names = array_column($occ[$side], 'className');
        $labels[] = "$side: " . ($names ? implode('+', array_map($shortClass, $names)) : 'free');
    }
    return "{$room['name']} ({$room['capacity']}) - " . implode(', ', $labels);
}
function removeButton(string $action, string $id, string $label, int $size = 14): string {
    $key = $action === 'halls_remove' ? 'index' : 'id';
    return sprintf('<button type="button" class="icon-btn" aria-label="Remove %s" data-action="%s" data-%s="%s">%s</button>',
        h($label), $action, $key, h($id), iconSvg('trash', $size));
}
function choiceButton(string $class, string $action, string $key, string $value, string $label, string $selected): string {
    if ($selected === $value) $class .= ' is-active';
    return sprintf('<button type="button" class="%s" data-action="%s" data-%s="%s">%s</button>',
        $class, $action, $key, h($value), h($label));
}
function box($class,$body,$attrs='') { return "<div class=\"$class\"$attrs>$body</div>"; }
function span($class,$text) { return '<span class="'.$class.'">'.h($text).'</span>'; }
function option($key,$selected,$label) {
    return '<option value="'.h($key).'"'.($key===$selected?' selected':'').'>'.h($label).'</option>';
}
function fields($record,$layout,$attr) {
    $out = '';
    foreach ($layout as $key=>$label) {
        if (is_int($key)) {
            $out .= box('field-grid-2',fields($record,$label,$attr));
            continue;
        }
        $value = $record[$key];
        $data = sprintf($attr,$key);
        if (is_array($label)) {
            [$label,$options] = $label;
            $choices = '';
            foreach ($options as $k=>$v) $choices .= option($k,$value,$v);
            $input = "<select $data>$choices</select>";
        } else $input = '<input type="text" '.$data.' value="'.h($value).'">';
        $out .= box('field',"<label>$label</label>$input");
    }
    return $out;
}
function renderHeaderHtml($state,$ctx) {
    $mode = $state['mode'];
    $kind = $mode !== 'class' ? $mode : ($ctx['isAllSelected']?'all-classes':'class');
    $labels = ['all-classes'=>'Export seated classes (.xlsx)','jumbo'=>'Export plan (.xlsx)','daily'=>'Export report (.xlsx)','class'=>'Export class (.xlsx)'];
    $nav = '';
    foreach (['class'=>'Classes & halls','jumbo'=>'Jumbo plan','daily'=>'Daily report'] as $id=>$label)
        $nav .= choiceButton('nav-tab','set_mode','mode',$id,$label,$mode);
    $brand = box('brand',span('brand-dot','').span('brand-title','Deogiri Exam Seating'));
    return '<header class="topbar no-print" id="app-header">'.box('topbar-left',$brand.'<nav class="mode-nav" aria-label="Sheet mode">'.$nav.'</nav>')
        .box('topbar-right','<span class="status-msg" id="status-msg" role="status"></span>'
            .actionButton('toggle_hall_modal','btn-secondary','Halls ('.count($ctx['hallsMaster']).')','buildings',['open'=>1])
            .actionButton('print','btn-secondary','Print','printer',disabled:$mode==='class'?!$ctx['editablePapers']:!$ctx['jumboSelectedCount'])
            .actionButton('export','btn-primary btn-export',$labels[$kind],'xls',['kind'=>$kind],$mode==='class'?!$ctx['canExportClass']:!$ctx['jumboSelectedCount'])).'</header>';
}
function section($title,$badge,$body,$extra='') {
    return '<section class="rail-section'.$extra.'">'.box('section-head',span('section-title',$title).$badge).$body.'</section>';
}
function classGroup($title,$rows,$students,$excluded=false) {
    if (!$rows) return '';
    $label = count($rows) === 1 ? '1 class' : count($rows).' classes';
    return box('class-group'.($excluded?' outside':''),
        box('group-title',h($title).span('group-total',"$label · $students students")).implode('',$rows));
}
function paperSearch(array $p): string {
    $halls = array_map(fn($a) => hallLabel($a['hallName'], $a['side']), $p['assignments'] ?? []);
    $terms = [$p['className'], $p['courseCode'], $p['courseName'], $p['fileName'] ?? '', ...$halls];
    return ' data-search="'.h(strtolower(implode(' ', $terms))).'"';
}
function renderRailHtml($state,$ctx) {
    extract($ctx+$state);
    $list = $meta = $badge = $auto = '';
    $n = count($editablePapers);
    $groups = [[],[]];
    $totals = [0,0];
    $coverage = isset($planSheets[$planSheet ?? '']) ? planCoverage($papers,$planSheets[$planSheet],$hallsMaster,$planHeadings[$planSheet] ?? []) : null;
    $listed = $coverage['courses'] ?? null;
    $missingRows = [];
    $progress = '';
    if ($coverage) {
        foreach ($listed as $course) {
            if ($course['uploads']) continue;
            $title = implode(' · ',array_filter([$course['className'],$course['name']]));
            $ms = strtolower($title.' '.$course['code']);
            $missingRows[] = box('missing-course',span('paper-name',$title).span('paper-sub',$course['code'].' / '.$course['count'].' seats'),' data-search="'.h($ms).'"');
        }
        $progress = box('coverage',span('coverage-count',"{$coverage['filled']} of {$coverage['total']} planned seats filled")
            .'<progress value="'.$coverage['filled'].'" max="'.max(1,$coverage['total']).'"></progress>',' role="status"');
    }
    $missingList = classGroup('Missing PDFs',$missingRows,$coverage['missing'] ?? 0,true);
    $classCounts = array_count_values(array_column($papers,'className'));
    $paperTitle = static fn($p) => $p['className'].(($classCounts[$p['className']] ?? 0)>1 ? ' · '.($p['courseName'] ?: $p['courseCode']) : '');
    $classSearch = ($papers || $missingRows)
        ? box('rail-search','<input type="search" id="class-search" placeholder="Search classes, codes, halls or files" aria-label="Search classes">')
        : '';
    $searchEmpty = $classSearch ? '<p class="empty-hint search-empty" id="class-search-empty" hidden>No matching classes.</p>' : '';
    $review = renderFileReview($editablePapers,$coverage,$failedUploads ?? []);
    if ($mode !== 'class') {
        foreach ($papers as $p) {
            $id = ' data-id="'.h($p['id']).'"';
            $ready = empty($p['students']) || seatedCount($p)>0;
            $included = $ready && $p['includedInJumbo'];
            $group = (int)!$included;
            $size = $included ? reportStudentCount($p) : getPaperStrength($p);
            $totals[$group] += $size;
            $check = '<input type="checkbox" '.($included?'checked ':'').(!$ready?'disabled ':'').'name="checked" data-action="toggle_jumbo_include"'.$id.'>';
            $status = $ready ? span('jumbo-count tabular',$size) : '<button type="button" class="link-warn" data-action="jump_to_class"'.$id.'>Assign halls</button>';
            if ($ready && !empty($p['students']) && seatedCount($p)<count($p['students']))
                $status = span('jumbo-count tabular',seatedCount($p).' of '.count($p['students']).' seated');
            $groups[$group][] = box('jumbo-item','<label class="jumbo-check">'.$check.span('jumbo-name',$paperTitle($p)).'</label>'.$status,paperSearch($p));
        }
        $list = classGroup('Included',$groups[0],$totals[0]).classGroup('Excluded',$groups[1],$totals[1],true);
        $sessions = ['Morning Session','Afternoon Session'];
        $facultyOptions = ['science'=>'Science & B.Voc. (Science)','arts-comm'=>'Arts & Commerce'];
        if (!empty($planFacultyLines)) $facultyOptions['plan'] = 'From seating plan';
        $layout = ['jumboFaculty'=>['Faculty group',$facultyOptions],
            'jumboSemesterLine'=>'Semester line',['jumboSessionName'=>['Session',array_combine($sessions,$sessions)],'jumboDate'=>'Date'],'jumboTime'=>'Time'];
        $details = '<details id="report-details" class="rail-section"><summary>Report details</summary>'
            .'<label class="check-row"><input type="checkbox" '.($includeSrNo?'checked ':'').'data-jumbo-meta="includeSrNo"><span>Show serial numbers</span></label>'
            .fields($state,$layout,'data-jumbo-meta="%s"').'</details>';
        return $details.section('Report classes',span('section-badge',"$jumboSelectedCount included"),
            actionButton('upload','btn-surface btn-block mb-2','Add Excel or PDF files','upload',['trigger-upload'=>'jumbo-upload-input']).$auto
            .$review.($list ? box('paper-sub','Selections apply to both reports.') : '')
            .$classSearch.($list || $missingList ? box('jumbo-list',$list.$missingList) : '<p class="empty-hint">Add attendance PDFs or completed Excel files.</p>').$searchEmpty);
    }
    $selected = ' is-selected';
    if ($n>1) $list = '<button type="button" class="paper-item paper-item-all'.($isAllSelected?$selected:'').'" data-action="select_paper" data-id="all">'
        .span('paper-all-title',"All classes ($n)").span('paper-sub tabular',"$totalStudentsAll students").'</button>';
    foreach ($editablePapers as $p) {
        $key = $coverage['paperKeys'][$p['id']] ?? null;
        $outside = $listed !== null && !isset($listed[$key]);
        $group = (int)$outside;
        $size = count($p['students']);
        $totals[$group] += $size;
        $seated = seatedCount($p);

        $sub = $seated ? "$seated of $size seated" : "$size students";
        if ($outside) $sub .= ' · '.$p['courseCode'];
        elseif (isset($listed[$key]['error'])) $sub .= ' / Check plan';
        elseif ($seated && isset($coverage['changes'][$key])) $sub .= ' / Differs from plan';
        elseif (!$seated && $listed !== null) $sub .= ' · Ready to assign';
        $on = !$isAllSelected && ($activePaper['id']??null)===$p['id'];
        $text = '<button type="button" class="class-choice" data-action="select_paper" data-id="'.h($p['id']).'" aria-pressed="'.($on?'true':'false').'">'
            .span('paper-name',$paperTitle($p)).span('paper-sub tabular',$sub).'</button>';
        $groups[$group][] = box('paper-item'.($on?$selected:''),$text.removeButton('delete_paper',$p['id'],$p['className']),paperSearch($p));
    }
    $list .= $listed===null ? implode('',$groups[0]) : classGroup('Matched',$groups[0],$totals[0]).$missingList.classGroup('Outside plan',$groups[1],$totals[1],true);
    if (!empty($activePaper['students'])) $meta = box('meta-toggle-row',span('meta-code',$activePaper['courseCode'])
        .'<button type="button" class="link-accent" data-action="toggle_meta">'.($editingMeta?'Hide header fields':'Edit sheet header').'</button>');
    if ($editingMeta && $activePaper) $meta .= box('meta-box',fields($activePaper,['className'=>'Class',['courseCode'=>'Course code','date'=>'Date'],
        'courseName'=>'Course name','semesterLine'=>'Semester heading','time'=>'Time'],'data-paper-meta="%s" data-id="'.h($activePaper['id']).'"'));
    $upload = box('pdf-actions',actionButton('upload','btn-surface btn-block','Add attendance PDFs','upload',['trigger-upload'=>'pdf-upload-input'])
        .'<button type="button" class="btn btn-secondary" title="Add all PDFs in a folder and its subfolders" data-trigger-upload="pdf-folder-input">Add folder</button>');
    $first = section('Classes',($n || $listed || $review)?'<button type="button" class="link-muted" data-action="clear_all">Clear all</button>':'',
        $progress.$upload.$review.$meta.$classSearch.($list?box('paper-list',$list):'').$searchEmpty);
    $auto = actionButton('upload','btn-surface btn-block mb-2','Upload Excel plan','upload',['trigger-upload'=>'plan-upload-input']);
    if ($listed !== null) {
        $options = '';
        foreach (array_keys($planSheets) as $title) $options .= option((string)$title,$planSheet,(string)$title);
        $auto = box('plan-file',span('paper-name',$planName).'<button type="button" class="link-accent" data-trigger-upload="plan-upload-input">Replace plan</button>')
            .'<label class="sheet-choice">Sheet<select class="select-hall" name="sheet" data-action="select_plan_sheet">'.$options.'</select></label>';
        if ($otherCount) $auto .= box('paper-sub mb-2',"$otherCount files belong to other sittings. Switch sheets to view them.");
        if (in_array('DSC-1/COURSE/101',array_column($editablePapers,'courseCode'),true)) {
            $auto .= box('plan-warning','Add the same PDFs again to read the course codes missing from the old import.');
        }
        if (!isset($planSheets[$planSheet][0]['className'])) {
            $auto .= box('plan-warning','Replace this older plan with the same workbook to read its class names.');
        } elseif ($coverage['issues']) {
            $auto .= box('plan-warning',h($coverage['issues'][0]),' role="alert"');
        } elseif ($coverage['changes']) {
            $changed = array_sum($coverage['changes']);
            $auto .= actionButton('apply_plan','btn-primary btn-block mb-3',"Apply plan to $changed students",'shuffle');
        } elseif (!$groups[0] && $n) {
            $auto .= box('plan-warning','No course codes match. Choose another sheet or add the missing PDFs.');
        }
    }
    $items = '';
    if ($activePaper) {
        $options = $toggle = '';
        foreach ($hallsMaster as $hall) $options .= option($hall['name'],$pickHallName,formatRoomOptionLabel($hall,$occupancyMap));
        foreach (['A','B'] as $side) $toggle .= '<button type="button" class="side-btn'.($pickHallSide===$side?' is-active':'').'" data-action="set_pick_side" data-side="'.$side.'" title="Seat on Side '.$side.'">'.$side.'</button>';
        if ($remainingCount > 0) $auto .= box('add-hall-bar','<select class="select-hall" aria-label="Select hall" name="hallName" data-action="set_pick_hall">'.$options.'</select>'.box('side-toggle',$toggle)
            .actionButton('add_hall','btn-primary btn-sm','Add','plus',disabled:nextDeskOffset($papers,$pickHallName,$pickHallSide)>=(array_column($hallsMaster,'capacity','name')[$pickHallName]??0),size:13));
        foreach ($activePaper['assignments']??[] as $a) {
            $warn = $a['count']>$a['capacity']?' is-warn':'';
            $on = $selectedHallFilter===$a['id'];
            $other = $a['side']==='A'?'B':'A';
            $depts = $occupancyMap[$a['hallName']][$other]??[];
            $opp = $depts ? implode(', ',array_map(fn($d)=>$d['className'].' ('.$d['count'].')',$depts)) : 'empty';
            $id = ' data-id="'.h($a['id']).'"';
            $chip = '<button type="button" class="side-chip" '.(nextDeskOffset($papers,$a['hallName'],$other)+$a['count']>$a['capacity']?'disabled ':'').'data-action="toggle_assignment_side"'.$id.' title="Click to switch between Side A and Side B">Side '.h($a['side']).'</button>';
            $top = span('room-name',$a['hallName']).$chip.span('assign-cap tabular'.$warn,'/ '.$a['capacity']);
            $limit = assignmentLimit($papers,$a,$a['capacity'],$a['count']+$remainingCount);
            $step = fn($delta,$label,$icon)=>'<button type="button" class="step-btn" '.(($delta<0?$a['count']<=1:$a['count']>=$limit)?'disabled ':'').'aria-label="'.$label.' count" data-action="step_assignment"'.$id.' data-delta="'.$delta.'">'.iconSvg($icon,11).'</button>';
            $input = '<input type="number" min="1" max="'.$limit.'" class="step-input tabular" value="'.(int)$a['count'].'" name="count" data-action="set_assignment_count"'.$id.'>';
            $items .= box('assign-item'.($warn?:($on?$selected:'')),box('assign-info',box('assign-top',$top).box('assign-opp',"Side $other: ".h($opp)))
                .box('assign-controls',box('stepper',$step(-1,'Decrease','minus').$input.$step(1,'Increase','plus')).removeButton('remove_assignment',$a['id'],$a['hallName'])),
                ' data-action="focus_assignment"'.($on?' data-id="all"':$id));
        }
    }
    $assignments = $items ? section('Hall assignments',span('section-badge',$activePaper['className']),box('assign-list',$items)) : '';
    return section('Seating plan',$badge,$auto,' plan-section').$assignments.$first;
}
function grid($widths,$head,$body,$foot='',$size='t-115') {
    $cols = implode(array_map(fn($w)=>'<col style="width:'.$w.'%">',$widths));
    return "<table class=\"excel-grid $size\"><colgroup>$cols</colgroup><thead><tr>$head</tr></thead><tbody>$body</tbody>$foot</table>";
}
function headings($titles,$attrs='') {
    $html = '';
    foreach ($titles as $title) $html .= '<th '.($attrs?:'class="t-'.(strtoupper($title)==='STUDENT NAME'?'left':'center').'"').'>'.h($title).'</th>';
    return $html;
}
function sheetRows($rows,$classes) {
    $html = '';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $i=>$value) $html .= '<td class="'.$classes[$i].'">'.h($value).'</td>';
        $html .= '</tr>';
    }
    return $html;
}
function attendanceTable($students,$prefix=null,$label='',$deskOffset=0) {
    $num = 't-center tabular';
    return grid([7,17,44,20,12],headings(ATTENDANCE_COLUMNS),$students
        ? sheetRows(attendanceRows($students,$prefix,$deskOffset),[$num,$num,'t-left t-wrap',$num,$prefix===null?'t-center':$num])
        : '<tr><td colspan="5" class="t-center t-muted">0 students assigned to '.h($label).'</td></tr>');
}
function sheetHeader($p,$title,$extra='',$jumbo=false) {
    $lines = box($jumbo?'t-125':'t-12 t-bold',"M.S.P. Mandal's").box($jumbo?'t-145 t-bold':'t-135 t-bold','Deogiri College, Chhatrapati Sambhajinagar');
    $lines .= box($jumbo?'t-13 t-bold':'t-12 t-bold',h($title));
    if ($jumbo) $lines .= box('t-13 t-bold','SEATING ARRANGEMENT');
    foreach ($p['facultyLines']??[] as $line) $lines .= box($jumbo?'t-12 t-bold pad-x':'t-115 t-bold',h($line));
    if (isset($p['semesterLine'])) $lines .= box($jumbo?'t-14 t-bold my-xs':'t-12 t-bold',h($p['semesterLine']));
    $meta = '<span>'.h($p['sessionName']).'</span><span>Date : '.h($p['date']).'</span><span>Time : '.h($p['time']).'</span>';
    return box($jumbo?'jumbo-head':'sheet-head-times',$lines.box($jumbo?'jumbo-session-bar':'sheet-meta-row t-115 t-bold pad-x',$meta).$extra);
}
function printPages($items,$filter,$render) {
    $pages = '';
    foreach ($items as $item) if ($filter==='all' || ($item['assignment']['id']??$item['hallName'])===$filter)
        $pages .= box($pages?'sheet-block-break excel-page-break':'',$render($item));
    return box('sheet sheet-times print-only-sheet',$pages);
}
function renderClassSheetHtml($p,$filter='all') {
    $name = h($p['className']);
    $code = h($p['courseCode']);
    if (!$p['assignments']) {
        $meta = '<span>Date: '.h($p['date']).'</span><span>Time: '.h($p['time'])."</span><span>Course Code: $code</span>";
        $head = box('t-13 t-bold',"Marathwada Shikshan Prasarak Mandal's").box('t-14 t-bold','DEOGIRI COLLEGE')
            .box('t-13',"Paper Wise Attendance Sheet $name (".count($p['students']).' students)')
            .box('sheet-meta-row t-12',$meta).box('t-left t-12','Course Name: '.h($p['courseName']));
        return box('sheet sheet-times print-only-sheet',box('sheet-head-times',$head).attendanceTable($p['students']));
    }
    $course = implode(' <span class="spacer-sm"></span> ',['Class: '.h(strtoupper($p['className'])),"Course Code: $code",'Course Name: '.h(strtoupper($p['courseName']))]);
    $head = sheetHeader($p,$p['examTitle'],box('t-115 t-bold',$course));
    return printPages(computeHallSlices($p),$filter,fn($s)=>box('hall-corner','Hall No. '.h($s['label'])).$head.attendanceTable($s['students'],$s['deskPrefix'],$s['label'],$s['assignment']['deskOffset']??0));
}
function renderJumboSheetHtml($papers,$opts) {
    $daily = $opts['mode']==='daily-report';
    $sr = $opts['includeSrNo'];
    $cols = $daily ? ($sr?[6,20,36,11,16,11]:[21,40,11,17,11]) : ($sr?[5,17,26,9,15,15,13]:[18,29,9,15.5,15.5,13]);
    $headers = reportHeaders($sr);
    $head = $daily ? headings([...$headers,'Hall','Capacity'],'class="t-center th-pad"') : headings($headers,'rowspan="2" class="t-center"')
        .'<th colspan="2" class="t-center">Seat Numbers</th><th rowspan="2" class="t-center">Hall</th></tr><tr>'.headings(['From','To']);
    $body = '';
    $strength = $assigned = 0;
    foreach (reportEntries($papers) as $i=>['paper'=>$p,'rows'=>$rows,'strength'=>$n]) {
        $strength += $n;
        $cell = fn($style,$v)=>'<td rowspan="'.count($rows).'" class="t-center '.$style.'">'.h($v).'</td>';
        $prefix = ($sr?$cell('tabular',$i+1):'').$cell('t-bold t-wrap',$p['className']).$cell('t-wrap',$p['courseCode'].'  '.$p['courseName']).$cell('t-bold tabular',$n);
        foreach ($rows as $row) {
            $assigned += $row['count'];
            $hall = '<td class="t-center tabular t-nowrap'.($row['hall']==='Unassigned'?' cell-unassigned':'').'">'.h($row['hall']).'</td>';
            $seat = '<td class="t-center tabular t-nowrap t-11">';
            $body .= '<tr>'.$prefix.($daily?$hall.'<td class="t-center tabular">'.(int)$row['count'].'</td>':$seat.h($row['fromSeat']).'</td>'.$seat.h($row['toSeat']).'</td>'.$hall).'</tr>';
            $prefix = '';
        }
    }
    if (!$body) $body = '<tr><td colspan="'.count($cols).'" class="t-center t-empty-row">No classes included. Select a class with assigned halls or add a completed Excel file.</td></tr>';
    $total = fn($v)=>'<td class="t-center t-bold t-13 tabular th-pad">'.$v.'</td>';
    $foot = '<tfoot><tr>'.str_repeat('<td></td>',1+$sr).'<td class="t-center t-bold t-13 th-pad">TOTAL</td>'.$total($strength).'<td></td>'.($daily?$total($assigned):'<td></td><td></td>').'</tr></tfoot>';
    $title = sheetHeader($opts,$opts['examTitle'],'',true);
    return box('sheet sheet-calibri print-only-sheet',box('jumbo-box',$title.grid($cols,$head,$body,$foot)));
}
function renderViewportHtml($state,$ctx) {
    extract($ctx+$state);
    $bar = $sheet = $pills = '';
    if ($mode!=='class') {
        $bar = box('subbar no-print',span('section-title',$mode==='daily'?'Daily report':'Jumbo plan').span('paper-sub',"$jumboSelectedCount students included"));
        $sheet = $jumboSelectedCount ? renderJumboSheetHtml($papers,reportOptions($state,$mode))
            : box('dropzone','<h2>No classes included</h2><p>Select a seated class or add a completed Excel file to preview this report.</p>');
    }
    elseif (!$editablePapers) $sheet = box('dropzone',box('dropzone-icon',iconSvg('upload',22)).'<h2>Upload class attendance PDFs</h2>'
        .'<p>Drop attendance PDFs here, then choose a seating plan in the sidebar.</p>'
        .box('dropzone-actions',actionButton('upload','btn-primary btn-lg','Choose PDF files','upload',['trigger-upload'=>'pdf-upload-input'])
            .(getSamplePdfFiles()?actionButton('load_samples','btn-surface btn-lg','Try sample classes','pdf'):'')),' id="pdf-dropzone"');
    else {
        $filters = $activePaper['assignments'] ?? [];
        if ($filters) {
            $pill = fn($k,$label)=>choiceButton($k==='all'?'pill':'pill tabular','set_hall_filter','filter',$k,$label,$selectedHallFilter);
            $pills = $pill('all','All halls ('.count($filters).')');
            foreach ($filters as $r) $pills .= $pill($r['id'],hallLabel($r['hallName'],$r['side'])." ({$r['count']})");
            $bar = box('subbar no-print',box('filter-pills',$pills));
        }
        if ($isAllSelected) {
            foreach ($editablePapers as $p) if (!$totalSeatedAll || $p['assignments']) $sheet .= box($sheet?'excel-page-break':'',renderClassSheetHtml($p));
            $sheet = box('stack-sheets',$sheet);
        } elseif ($activePaper) $sheet = renderClassSheetHtml($activePaper,$selectedHallFilter);
    }
    return $bar.box('print-scroll viewport-scroll',$sheet,' id="viewport-scroll"');
}
function renderModalHtml($state,$hallsMaster) {
    if (!$state['showHallModal']) return '';
    $options = $rows = '';
    foreach (array_keys(HALLS) as $w) $options .= option($w,'',$w);
    foreach ($hallsMaster as $i=>$hall) {
        $name = h($hall['name']);
        $wing = h($hall['wing']);
        $capacity = (int)$hall['capacity'];
        $rows .= "<tr data-wing='$wing'><td class='t-bold-sm'>$name</td><td>$wing</td>"
            ."<td><input aria-label='Benches in hall $name' type='number' required min='1' max='200' value='$capacity' class='cap-cell-input tabular' name='capacity' data-action='halls_update' data-index='$i'></td>"
            .'<td>'.removeButton('halls_remove',(string)$i,$hall['name']).'</td></tr>';
    }
    $summary = count($hallsMaster).' halls &middot; '.fmtIn(array_sum(array_column($hallsMaster,'capacity'))).' benches';
    $header = box('modal-head','<div><h2 id="hall-modal-title">Halls</h2><p>'.$summary.'</p></div>'
        .'<button type="button" class="icon-btn-lg" aria-label="Close halls" data-action="toggle_hall_modal" data-open="0">'.iconSvg('x',16).'</button>');
    $tools = '<div class="hall-tools"><input id="hall-search" type="search" placeholder="Find a hall" aria-label="Find a hall">'
        .'<select id="hall-wing" aria-label="Filter by building"><option value="">All buildings</option>'.$options.'</select>'
        .'<button class="btn btn-primary btn-sm" aria-expanded="false" aria-controls="hall-add-form" id="new-hall">Add hall</button></div>';
    $form = '<form class="modal-add-form" id="hall-add-form" hidden><label>Hall name<input type="text" name="name" required maxlength="48"></label>'
        .'<label>Building<select name="wing">'.$options.'</select></label><label>Benches<input type="number" name="capacity" required min="1" max="200" value="40" class="cap-input"></label>'
        .'<button type="submit" class="btn btn-primary btn-sm">Save hall</button></form>';
    $table = '<table class="dir-table"><thead><tr><th>Hall</th><th>Building</th><th>Benches</th><th aria-label="Remove"></th></tr></thead><tbody>'.$rows.'</tbody></table>'
        .'<p id="no-halls" hidden>No halls found. Try another name or building.</p>';
    $footer = box('hall-foot','<span id="hall-count" role="status"></span>'.actionButton('halls_reset','btn-ghost btn-sm','Restore defaults','reset',disabled:$hallsMaster===defaultDeogiriHalls(),size:14));
    return box('modal-backdrop no-print',box('modal-card',$header.$tools.$form.box('modal-table-wrap',$table,' id="hall-scroll"').$footer,' role="dialog" aria-modal="true" aria-labelledby="hall-modal-title"'),' id="hall-modal"');
}
