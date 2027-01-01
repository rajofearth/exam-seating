<?php
declare(strict_types=1);
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/allocator.php';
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
    $kind = $mode !== 'class' ? $mode : ($state['perspective']==='benches' ? 'benches' : ($ctx['isAllSelected']?'all-classes':'class'));
    $labels = ['benches'=>'Export A/B Chart','all-classes'=>'Export All Excel','jumbo'=>'Export Jumbo','daily'=>'Export Report','class'=>'Export Excel'];
    $nav = '';
    foreach (['class'=>'1. Class & rooms','jumbo'=>'2. Jumbo plan','daily'=>'3. Daily report'] as $id=>$label)
        $nav .= choiceButton('nav-tab','set_mode','mode',$id,$label,$mode);
    $brand = box('brand',span('brand-dot','').span('brand-title','Deogiri Exam Seating'));
    return '<header class="topbar no-print" id="app-header">'.box('topbar-left',$brand.'<nav class="mode-nav" aria-label="Sheet mode">'.$nav.'</nav>')
        .box('topbar-right','<span class="status-msg" id="status-msg"></span>'
            .actionButton('toggle_hall_modal','btn-secondary','Rooms ('.count($ctx['hallsMaster']).')','buildings',['open'=>1])
            .actionButton('print','btn-secondary','Print','printer',disabled:!$ctx['papers'])
            .actionButton('export','btn-primary btn-export',$labels[$kind],'xls',['kind'=>$kind],$mode==='class'?!$ctx['canExportClass']:!$ctx['papers'])).'</header>';
}
function section($title,$badge,$body,$extra='') {
    return '<section class="rail-section'.$extra.'">'.box('section-head',span('section-title',$title).$badge).$body.'</section>';
}
function renderRailHtml($state,$ctx) {
    extract($ctx+$state);
    $list = $meta = $badge = $auto = '';
    $n = count($editablePapers);
    $rooms = count($roomBenchViews);
    $pending = $pendingPapersCount;
    if ($mode !== 'class') {
        foreach ($papers as $p) {
            $id = ' data-id="'.h($p['id']).'"';
            $check = '<input type="checkbox" '.($p['includedInJumbo']?'checked ':'').'name="checked" data-action="toggle_jumbo_include"'.$id.'>';
            $status = $p['students'] && !seatedCount($p) ? '<button type="button" class="link-warn" data-action="jump_to_class"'.$id.'>No halls</button>' : span('jumbo-count tabular',getPaperStrength($p));
            $list .= box('jumbo-item','<label class="jumbo-check">'.$check.span('jumbo-name',$p['className']).'</label>'.$status.removeButton('delete_paper',$p['id'],$p['className'],13));
        }
        if ($pending) $auto = actionButton('auto_assign_all','btn-warn btn-block mb-3',"Auto-assign A & B halls for $pending pending ".($pending===1?'class':'classes'),'shuffle',['preserve'=>1],size:14);
        $sessions = ['Morning Session','Afternoon Session'];
        $layout = ['jumboFaculty'=>['Faculty group',['science'=>'Science & B.Voc. (Science)','arts-comm'=>'Arts & Commerce']],
            'jumboSemesterLine'=>'Semester line',['jumboSessionName'=>['Session',array_combine($sessions,$sessions)],'jumboDate'=>'Date'],'jumboTime'=>'Time'];
        return section('1. Classes in this session',span('section-badge tabular',fmtIn($jumboSelectedCount).' students'),
            actionButton('upload','btn-surface btn-block mb-2','Add class Excel or PDF','upload',['trigger-upload'=>'jumbo-upload-input']).$auto
            .($list ? box('jumbo-list',$list) : '<p class="empty-hint">No classes added yet. Upload class PDFs in Step 1 or drop finished Excel files here.</p>'))
            .'<section class="rail-section rail-meta">'.span('section-title block mb-3','2. Sheet header')
            .'<label class="check-row"><input type="checkbox" '.($includeSrNo?'checked ':'').'data-jumbo-meta="includeSrNo"><span>Add Sr. No. column (starts from 1)</span></label>'
            .fields($state,$layout,'data-jumbo-meta="%s"').'</section>';
    }
    $selected = ' is-selected';
    if ($n>1) $list = '<button type="button" class="paper-item paper-item-all'.($isAllSelected?$selected:'').'" data-action="select_paper" data-id="all"><div>'
        .box('paper-all-title',"All classes ($n)").box('paper-sub tabular',"$totalSeatedAll/$totalStudentsAll seated across $rooms rooms").'</div></button>';
    foreach ($editablePapers as $p) {
        $sides = implode('/',array_unique(array_column($p['assignments'],'side')));
        $sub = seatedCount($p).'/'.count($p['students']).' seated ('.($sides?'Side '.h($sides):'unassigned').')';
        $text = box('paper-text',box('paper-name',h($p['className'])).box('paper-sub tabular',$sub));
        $on = !$isAllSelected && ($activePaper['id']??null)===$p['id'];
        $list .= box('paper-item'.($on?$selected:''),box('paper-item-main',iconSvg('pdf',15,'icon-accent').$text).removeButton('delete_paper',$p['id'],$p['className']),
            ' data-action="select_paper" data-id="'.h($p['id']).'"');
    }
    if (!empty($activePaper['students'])) $meta = box('meta-toggle-row',span('meta-code',$activePaper['courseCode'])
        .'<button type="button" class="link-accent" data-action="toggle_meta">'.($editingMeta?'Hide header fields':'Edit sheet header').'</button>');
    if ($editingMeta && $activePaper) $meta .= box('meta-box',fields($activePaper,['className'=>'Class',['courseCode'=>'Course code','date'=>'Date'],
        'courseName'=>'Course name','semesterLine'=>'Semester heading','time'=>'Time'],'data-paper-meta="%s" data-id="'.h($activePaper['id']).'"'));
    $first = section('1. Class PDFs',$n?'<button type="button" class="link-muted" data-action="clear_all">Clear all</button>':'',
        actionButton('upload','btn-surface btn-block','Upload class PDF(s)','upload',['trigger-upload'=>'pdf-upload-input']).($n?box('paper-list',$list):'').$meta);
    if ($n) {
        $warn = $isAllSelected ? $pending : $remainingCount;
        $summary = $isAllSelected ? ($pending ? ($totalStudentsAll-$totalSeatedAll).' left' : "$rooms rooms paired")
            : ($warn ? ($warn>0?"$warn left":abs($warn).' over') : "$assignedSum/".count($activePaper['students']??[]).' seated');
        $badge = span('section-badge tabular'.($warn?' is-warn':''),$summary);
        $auto = actionButton('auto_assign_all',($pending?'btn-primary':'btn-surface').' btn-block mb-3',
            $pending?"Auto-assign all $n classes (A & B)":'Re-balance A & B rooms','shuffle',['preserve'=>0]);
    }
    $items = '';
    if ($isAllSelected) {
        foreach ($roomBenchViews as $r) {
            $on = $perspective==='benches' && $selectedHallFilter===$r['hallName'];
            $top = span('room-name','Hall '.$r['hallName']).span('paper-sub tabular',"{$r['totalStudents']} students (cap {$r['capacity']}/side)");
            $body = box('room-summary-top',$top);
            foreach (['A','B'] as $side) $body .= box('room-side-line',"<strong>$side:</strong> ".h(departmentLabel($r["side{$side}Depts"])));
            $items .= box('room-summary-item'.($on?$selected:''),$body,' data-action="focus_room" data-hall="'.($on?'all':h($r['hallName'])).'"');
        }
        if (!$items) $items = box('hint-box','Click Auto-assign above to pair different departments onto Side A and Side B of each room automatically.');
    } else {
        $options = $toggle = '';
        foreach ($hallsMaster as $hall) $options .= option($hall['name'],$pickHallName,formatRoomOptionLabel($hall,$occupancyMap));
        foreach (['A','B'] as $side) $toggle .= '<button type="button" class="side-btn'.($pickHallSide===$side?' is-active':'').'" data-action="set_pick_side" data-side="'.$side.'" title="Seat on Side '.$side.'">'.$side.'</button>';
        $auto .= box('add-hall-bar','<select class="select-hall" aria-label="Select hall" name="hallName" data-action="set_pick_hall">'.$options.'</select>'.box('side-toggle',$toggle)
            .actionButton('add_hall','btn-primary btn-sm','Add','plus',disabled:empty($activePaper['students']),size:13));
        if ($remainingCount>0 && !empty($activePaper['students'])) $auto .= '<button type="button" class="btn btn-soft btn-block mb-3" data-action="auto_fill_single">Auto-fill this class ('.$remainingCount.') on Side '.h($pickHallSide).'</button>';
        foreach ($activePaper['assignments']??[] as $a) {
            $warn = $a['count']>$a['capacity']?' is-warn':'';
            $on = $selectedHallFilter===$a['id'];
            $other = $a['side']==='A'?'B':'A';
            $depts = $occupancyMap[$a['hallName']][$other]??[];
            $opp = $depts ? implode(', ',array_map(fn($d)=>$d['className'].' ('.$d['count'].')',$depts)) : 'empty';
            $id = ' data-id="'.h($a['id']).'"';
            $chip = '<button type="button" class="side-chip" data-action="toggle_assignment_side"'.$id.' title="Click to switch between Side A and Side B">Side '.h($a['side']).'</button>';
            $top = span('room-name',$a['hallName']).$chip.span('assign-cap tabular'.$warn,'/ '.$a['capacity']);
            $step = fn($delta,$label,$icon)=>'<button type="button" class="step-btn" aria-label="'.$label.' count" data-action="step_assignment"'.$id.' data-delta="'.$delta.'">'.iconSvg($icon,11).'</button>';
            $input = '<input type="number" min="0" max="300" class="step-input tabular" value="'.(int)$a['count'].'" name="count" data-action="set_assignment_count"'.$id.'>';
            $items .= box('assign-item'.($warn?:($on?$selected:'')),box('assign-info',box('assign-top',$top).box('assign-opp',"Side $other: ".h($opp)))
                .box('assign-controls',box('stepper',$step(-1,'Decrease','minus').$input.$step(1,'Increase','plus')).removeButton('remove_assignment',$a['id'],$a['hallName'])),
                ' data-action="focus_assignment"'.($on?' data-id="all"':$id));
        }
    }
    return $first.section('2. Assign halls (A & B)',$badge,$auto.box('assign-list',$items),' rail-section-grow');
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
function attendanceTable($students,$prefix=null,$label='') {
    $num = 't-center tabular';
    return grid([7,17,44,20,12],headings(ATTENDANCE_COLUMNS),$students
        ? sheetRows(attendanceRows($students,$prefix),[$num,$num,'t-left t-wrap',$num,$prefix===null?'t-center':$num])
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
    return printPages(computeHallSlices($p),$filter,fn($s)=>box('hall-corner','Hall No. '.h($s['label'])).$head.attendanceTable($s['students'],$s['deskPrefix'],$s['label']));
}
function roomPage($r,$session) {
    $top = box('t-12 t-bold',"Total: {$r['totalStudents']} students (Cap {$r['capacity']}/side)").box('hall-corner no-mb','Hall No. '.h($r['hallName']));
    $head = '<th rowspan="2" class="t-center">Bench</th>';
    foreach (['A','B'] as $side) $head .= '<th colspan="3" class="t-center th-side-'.strtolower($side).'">Side '.$side.': '.h(departmentLabel($r["side{$side}Depts"])).'</th>';
    $desk = 't-center t-bold tabular';
    $cols = [$desk,'t-center tabular','t-left t-wrap'];
    return box('room-sheet-top',$top).sheetHeader($session,'Hall Bench Seating Chart (Side A & Side B)')
        .grid([6,7,16,24,7,16,24],$head.'</tr><tr>'.headings([...BENCH_COLUMNS,...BENCH_COLUMNS]),sheetRows(benchRows($r,"\u{2014}"),[$desk,...$cols,...$cols]),'','t-11');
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
    if (!$body) $body = '<tr><td colspan="'.count($cols).'" class="t-center t-empty-row">No classes with assigned halls yet. Assign halls in Step 1 or add class Excel files on the left.</td></tr>';
    $total = fn($v)=>'<td class="t-center t-bold t-13 tabular th-pad">'.$v.'</td>';
    $foot = '<tfoot><tr>'.str_repeat('<td></td>',1+$sr).'<td class="t-center t-bold t-13 th-pad">TOTAL</td>'.$total($strength).'<td></td>'.($daily?$total($assigned):'<td></td><td></td>').'</tr></tfoot>';
    $title = sheetHeader($opts,'Theory End Semester Examination (UG) OCT. / NOV. 2026','',true);
    return box('sheet sheet-calibri print-only-sheet',box('jumbo-box',$title.grid($cols,$head,$body,$foot)));
}
function renderViewportHtml($state,$ctx) {
    extract($ctx+$state);
    $bar = $sheet = $tabs = $pills = '';
    if ($mode!=='class') $sheet = renderJumboSheetHtml($papers,reportOptions($state,$mode));
    elseif (!$editablePapers) $sheet = box('dropzone',box('dropzone-icon',iconSvg('upload',22)).'<h2>Upload class attendance PDFs</h2>'
        .'<p>Drop one or more Deogiri attendance PDFs here to auto-pair classes on Side A &amp; Side B of each room, generate desk numbers, and export Jumbo seating plans.</p>'
        .box('dropzone-actions',actionButton('upload','btn-primary btn-lg','Choose PDF files','upload',['trigger-upload'=>'pdf-upload-input'])
            .actionButton('load_samples','btn-surface btn-lg','Add 3 sample PDFs (CS, IT, DS)','pdf')),' id="pdf-dropzone"');
    else {
        foreach (['benches'=>'Room A/B benches ('.count($roomBenchViews).')','attendance'=>'Attendance sheets'] as $k=>$label)
            $tabs .= choiceButton('seg-btn','set_perspective','perspective',$k,$label,$perspective);
        $benches = $perspective==='benches';
        $filters = $benches?$roomBenchViews:($activePaper['assignments']??[]);
        $pill = fn($k,$label)=>choiceButton($k==='all'?'pill':'pill tabular','set_hall_filter','filter',$k,$label,$selectedHallFilter);
        if ($filters) $pills = $pill('all',$benches?'All rooms':'All halls ('.count($filters).')');
        foreach ($filters as $r) $pills .= $benches ? $pill($r['hallName'],"{$r['hallName']} ({$r['totalStudents']})") : $pill($r['id'],"{$r['hallName']}-{$r['side']} ({$r['count']})");
        $bar = box('subbar no-print',box('segmented',$tabs).box('filter-pills',$pills));
        if ($benches) {
            $session = ['sessionName'=>$jumboSessionName,'date'=>$jumboDate,'time'=>$jumboTime];
            $sheet = $selectedHallFilter==='all'?$roomBenchViews:array_filter($roomBenchViews,fn($r)=>$r['hallName']===$selectedHallFilter);
            $sheet = $sheet ? printPages($sheet,'all',fn($r)=>roomPage($r,$session)) : box('sheet sheet-times sheet-empty','Click Auto-assign all (A &amp; B) on the left to pair departments side-by-side in each hall.');
        } elseif ($isAllSelected) {
            foreach ($editablePapers as $p) $sheet .= box($sheet?'excel-page-break':'',renderClassSheetHtml($p));
            $sheet = box('stack-sheets',$sheet);
        } elseif ($activePaper) $sheet = renderClassSheetHtml($activePaper,$selectedHallFilter);
    }
    return $bar.box('print-scroll viewport-scroll',$sheet,' id="viewport-scroll"');
}
function renderModalHtml($state,$hallsMaster) {
    if (!$state['showHallModal']) return '';
    $options = $rows = '';
    foreach (array_keys(HALLS) as $w) $options .= option($w,'Biotechnology',$w);
    foreach ($hallsMaster as $i=>$hall) $rows .= '<tr><td class="t-bold-sm">'.h($hall['name']).'</td><td class="t-secondary">'.h($hall['wing']).'</td>'
        .'<td class="t-right"><input type="number" min="1" max="200" value="'.(int)$hall['capacity'].'" class="cap-cell-input tabular" name="capacity" data-action="halls_update" data-index="'.$i.'"></td>'
        .'<td class="t-right">'.removeButton('halls_remove',(string)$i,$hall['name']).'</td></tr>';
    $summary = count($hallsMaster).' rooms, '.fmtIn(array_sum(array_column($hallsMaster,'capacity'))).' seats per side (A and B)';
    $header = box('modal-head','<div><h2 id="hall-modal-title">Hall capacity directory</h2><p class="tabular">'.$summary.'</p></div>'
        .box('modal-head-actions',actionButton('halls_reset','btn-ghost btn-sm','Reset defaults','reset',size:14)
        .'<button type="button" class="icon-btn-lg" aria-label="Close" data-action="toggle_hall_modal" data-open="0">'.iconSvg('x',16).'</button>'));
    $form = '<form class="modal-add-form" id="hall-add-form"><input type="text" name="name" placeholder="Hall name (e.g. 57 or BT LEC 7)" required>'
        .'<select name="wing">'.$options.'</select><input type="number" name="capacity" min="1" max="200" value="40" class="cap-input tabular">'
        .'<button type="submit" class="btn btn-primary btn-sm">'.iconSvg('plus',13).'Add room</button></form>';
    $table = '<table class="dir-table"><thead><tr><th>Hall</th><th>Wing</th><th class="t-right">Capacity / side</th><th class="col-act"></th></tr></thead><tbody>'.$rows.'</tbody></table>';
    return box('modal-backdrop no-print',box('modal-card',$header.$form.box('modal-table-wrap',$table),' role="dialog" aria-modal="true" aria-labelledby="hall-modal-title"'),' id="hall-modal"');
}
