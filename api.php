<?php
declare(strict_types=1);
require_once __DIR__.'/src/state.php';
require_once __DIR__.'/src/xlsx.php';
require_once __DIR__.'/src/pdf_parser.php';

function downloadSheet($kind, $state, $halls) {
    $papers = $state['papers'];
    $active = $papers[activeIndex($state)] ?? [];
    $options = reportOptions($state, $kind);
    $class = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $active['className'] ?? ''), '_') ?: 'CLASS';
    if ($kind === 'benches') $rooms = buildRoomBenchViews($papers, $halls);
    [$name, $binary] = match ($kind) {
        'benches' => ['ROOM_AB_BENCH_CHART', $rooms ? xlsxExportRoomPairing($rooms, $options) : null],
        'all-classes' => ['ALL_CLASSES_HALL_SHEETS', xlsxExportAllClassSheets(array_values(editablePapers($papers)))],
        'daily','jumbo' => [$kind === 'daily' ? 'Daily_Report_Seating' : 'SEATING_PLAN_JUMBO', xlsxExportJumbo($papers, $options)],
        default => [$class.'_HALL', empty($active['assignments']) ? null : xlsxExportClassSheet($active)],
    };
    if ($binary === null) {
        http_response_code(400);
        exit($kind === 'benches' ? 'No paired rooms to export.' : 'No assigned class selected.');
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"$name.xlsx\"");
    header('Content-Length: '.strlen($binary));
    header('Cache-Control: no-store');
    exit($binary);
}
function mbSize($bytes) { return number_format($bytes/1048576, 1).' MB'; }
function uploads($files) {
    $paths = (array)($files['tmp_name'] ?? []);
    $errors = (array)($files['error'] ?? []);
    foreach ((array)($files['name'] ?? []) as $i => $name) {
        if (in_array($errors[$i], [UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE], true)) {
            $limit = min(5242880, ini_parse_quantity(ini_get('upload_max_filesize')) ?: 5242880);
            throw new RuntimeException("$name exceeds upload limit (".mbSize($limit).' max).');
        }
        if ($errors[$i] || !is_uploaded_file($paths[$i])) continue;
        if (($size = filesize($paths[$i])) > 5242880) throw new RuntimeException("$name is ".mbSize($size).' — max is 5.0 MB.');
        yield ['fileName'=>$name, 'path'=>$paths[$i]];
    }
}
function importPapers(&$state, $action) {
    $samples = $action === 'load_samples';
    $jumbo = $action === 'upload_jumbo';
    $files = $samples ? getSamplePdfFiles() : uploads($_FILES['files'] ?? []);
    if (!$files) throw new RuntimeException('Sample PDFs were not found in public/sample/test-pdfs or sample-data/test-pdfs.');
    $added = [];
    $duplicates = 0;
    $seen = array_fill_keys(array_column($state['papers'],'_source'),true);
    $rosters = array_fill_keys(array_map('rosterKey',editablePapers($state['papers'])),true);
    foreach ($files as ['fileName'=>$name, 'path'=>$path]) {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!$jumbo && $ext !== 'pdf') throw new RuntimeException("$name is not a PDF file.");
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') continue;
        $key = hash('sha512',$bytes);
        if (isset($seen[$key])) { $duplicates++; continue; }
        $seen[$key] = true;
        $paper = match ($ext) {
            'pdf' => parseAttendancePdf($bytes, $name),
            'xls','xlsx' => xlsxParseClassFile($bytes, $name),
            default => throw new RuntimeException("$name must be a .pdf or .xlsx file."),
        };
        if ($ext === 'pdf') {
            if (!$paper['students']) throw new RuntimeException("No attendance rows found in $name.");
            $roster = rosterKey($paper);
            if (isset($rosters[$roster])) { $duplicates++; continue; }
            $rosters[$roster] = true;
        }
        $paper['_source'] = $key;
        $added[] = $paper;
    }
    $n = count($added);
    $notice = $duplicates ? ' Skipped '.$duplicates.($duplicates===1?' duplicate.':' duplicates.') : '';
    if (!$n && $duplicates) return 'Already uploaded.'. $notice;
    if (!$n) throw new RuntimeException($samples ? 'Could not read sample PDF files.' : ($jumbo ? 'No valid PDF or Excel files uploaded.' : 'No valid PDF files uploaded.'));
    $first = $added[0];
    if (!$jumbo && ($samples || !$state['papers']))
        foreach (['sessionName','date','time','semesterLine'] as $field) $state['jumbo'.ucfirst($field)] = $first[$field];
    array_push($state['papers'], ...$added);
    if ($jumbo) return "Added $n ".($n === 1 ? 'file' : 'files').' to Jumbo.'.$notice;
    $state['mode'] = 'class';
    $state['selectedHallFilter'] = 'all';
    $state['activePaperId'] = $samples || count(editablePapers($state['papers'])) > 1 ? 'all' : $first['id'];
    if ($samples) $state = ['jumboFaculty'=>'science'] + $state;
    else $state['pickHallSide'] = pickBalancedSide($state['papers'], $first['id']);
    $label = $samples ? "$n sample PDFs" : ($n === 1 ? $first['fileName'] : "$n PDFs");
    return "Loaded $label (".array_sum(array_map('getPaperStrength',$added)).' students)'.$notice;
}
function changeState(&$s, &$halls, $action, $input) {
    $id = (string)($input['id'] ?? '');
    $field = (string)($input['field'] ?? '');
    $value = $input['value'] ?? '';
    $papers = &$s['papers'];
    $idx = array_search($id, array_column($papers,'id'), true);
    $active = activeIndex($s);
    $filter = &$s['selectedHallFilter'];
    switch ($action) {
        case 'upload_pdfs': case 'load_samples': case 'upload_jumbo': return importPapers($s,$action);
        case 'set_mode':
            if (in_array($input['mode'] ?? 'class', ['class','jumbo','daily'], true)) $s['mode'] = $input['mode'] ?? 'class';
            return;
        case 'set_perspective': case 'focus_room': case 'focus_assignment': case 'set_hall_filter':
            $view = match ($action) {
                'focus_room'=>'benches', 'focus_assignment'=>'attendance', 'set_hall_filter'=>$s['perspective'], default=>$input['perspective'] ?? 'attendance'
            };
            if (!in_array($view, ['benches','attendance'], true)) return;
            $s['perspective'] = $view;
            $filter = (string)($input[match ($action) { 'focus_room'=>'hall', 'focus_assignment'=>'id', 'set_hall_filter'=>'filter', default=>'' }] ?? 'all');
            return;
        case 'toggle_meta': $s['editingMeta'] = !$s['editingMeta']; return;
        case 'toggle_hall_modal': $s['showHallModal'] = !empty($input['open']); return;
        case 'set_pick_hall': $s['pickHallName'] = (string)($input['hallName'] ?? '32'); return;
        case 'set_pick_side': $s['pickHallSide'] = ($input['side'] ?? '') === 'B' ? 'B' : 'A'; return;
        case 'clear_all': $s = EMPTY_SELECTION + ['papers'=>[]] + $s; return;
        case 'select_paper': case 'jump_to_class':
            $s = EMPTY_SELECTION + $s;
            if ($action === 'jump_to_class') $s['mode'] = 'class';
            $s['activePaperId'] = $id ?: 'all';
            if ($id && $id !== 'all') $s['pickHallSide'] = $papers[$idx === false ? -1 : $idx]['assignments'][0]['side'] ?? pickBalancedSide($papers,$id);
            return;
        case 'delete_paper':
            if ($idx !== false) array_splice($papers,$idx,1);
            $next = array_values(editablePapers($papers));
            if ($s['activePaperId'] === $id || ($s['activePaperId'] === 'all' && count($next) <= 1)) {
                $s['activePaperId'] = $next[0]['id'] ?? 'all';
                $filter = 'all';
            }
            return;
        case 'toggle_jumbo_include': if ($idx !== false) $papers[$idx]['includedInJumbo'] = !empty($input['checked']); return;
        case 'update_paper_meta': if ($idx !== false && in_array($field,PAPER_FIELDS,true)) $papers[$idx][$field] = (string)$value; return;
        case 'update_jumbo_meta':
            if ($field === 'includeSrNo') $s[$field] = (bool)$value;
            elseif ($field === 'jumboFaculty') $s[$field] = $value === 'arts-comm' ? $value : 'science';
            elseif (in_array($field,['jumboSessionName','jumboDate','jumboTime','jumboSemesterLine'],true)) $s[$field] = (string)$value;
            return;
        case 'auto_assign_all':
            $papers = autoAssignAllPapersAB($papers,$halls,!empty($input['preserve']));
            $filter = 'all';
            if ($s['mode'] === 'class' && count(editablePapers($papers)) > 1) $s = ['activePaperId'=>'all','perspective'=>'benches'] + $s;
            return;
        case 'add_hall': case 'auto_fill_single':
            if ($active < 0) return;
            $p = &$papers[$active];
            $left = count($p['students']) - seatedCount($p);
            $manual = $action === 'add_hall';
            if (!$manual && $left <= 0) return;
            if (!$manual && !$p['assignments']) $s['pickHallSide'] = pickBalancedSide($papers,$p['id']);
            $side = $s['pickHallSide'];
            $rooms = array_column($halls,'capacity','name');
            $pick = $s['pickHallName'];
            if ($manual) $rooms = [$pick => $rooms[$pick] ?? 40];
            $occupied = buildOccupancyMap($papers);
            $own = array_column($p['assignments'],'hallName');
            $before = count($own);
            foreach ($rooms as $name => $capacity) {
                $hallName = (string)$name;
                if (!$manual && (!empty($occupied[$name][$side]) || in_array($hallName,$own,true))) continue;
                $count = $left > 0 ? min($capacity,$left) : $capacity;
                $p['assignments'][] = ['id'=>'hall-'.bin2hex(random_bytes(10))] + compact('hallName','side','count','capacity');
                if (($left -= $count) <= 0) break;
            }
            return count($p['assignments']) === $before ? "No free Side $side rooms left" : null;
        case 'remove_assignment': case 'toggle_assignment_side': case 'step_assignment': case 'set_assignment_count':
            if ($action === 'remove_assignment' && $filter === $id) $filter = 'all';
            if ($active < 0) return;
            $rows = &$papers[$active]['assignments'];
            $i = array_search($id,array_column($rows,'id'),true);
            if ($i === false) return;
            if ($action === 'remove_assignment') array_splice($rows,$i,1);
            elseif ($action === 'toggle_assignment_side') $rows[$i]['side'] = $rows[$i]['side'] === 'A' ? 'B' : 'A';
            else $rows[$i]['count'] = max(0, $action === 'step_assignment' ? $rows[$i]['count'] + (int)($input['delta'] ?? 0) : (int)($input['count'] ?? 0));
            return;
        case 'halls_add': case 'halls_reset': case 'halls_remove': case 'halls_update':
            $i = (int)($input['index'] ?? -1);
            if ($action === 'halls_add') {
                $entry = hallEntry($input);
                if ($entry['name'] === '' || in_array(strtolower($entry['name']),array_map('strtolower',array_column($halls,'name')),true)) return;
                $halls[] = $entry;
            } elseif ($action === 'halls_reset') $halls = defaultDeogiriHalls();
            elseif (!isset($halls[$i])) return;
            elseif ($action === 'halls_remove') array_splice($halls,$i,1);
            else $halls[$i]['capacity'] = max(1,(int)($input['capacity'] ?? 1));
            saveHalls($halls);
            return $action === 'halls_reset' ? 'Reset to 39 default Deogiri rooms' : null;
        default: throw new RuntimeException('Unknown action');
    }
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' && ($_GET['action'] ?? '') === 'export') downloadSheet($_GET['kind'] ?? 'class',$state,$hallsMaster);
header('Content-Type: application/json; charset=utf-8');
if (PHP_SAPI === 'cli-server' && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
$ok = true;
$toast = null;
$action = '';
try {
    if ($method === 'POST') {
        $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        $length = $_SERVER['CONTENT_LENGTH'] ?? 0;
        if ($length && !$_POST && !$_FILES && str_contains($type,'multipart/form-data')) {
            http_response_code(413);
            throw new RuntimeException('Upload is '.mbSize($length).' — exceeds server limit ('.ini_get('post_max_size').' total / 5 MB per file).');
        }
        $input = str_contains($type,'application/json') ? json_decode(file_get_contents('php://input'),true) : $_POST;
        $action = $_GET['action'] ?? $input['action'] ?? '';
        $toast = changeState($state,$hallsMaster,$action,$input);
    }
} catch (Throwable $error) {
    $ok = false;
    $toast = $error->getMessage();
}
$partial = $ok && isset($_SERVER['HTTP_X_SEATING_FRAGMENTS']);
if ($partial && $action === 'toggle_hall_modal') exit(json_encode(['ok'=>true,'modal'=>renderModalHtml($state,$hallsMaster)]));
$ctx = deriveViewContext($state,$hallsMaster);
$rail = renderRailHtml($state,$ctx);
if ($partial && in_array($action,['toggle_meta','set_pick_side','set_pick_hall'],true)) exit(json_encode(compact('ok','rail')));
if ($ok && $action === 'auto_assign_all') $toast = 'Paired all classes on Side A & B across '.count($ctx['roomBenchViews']).' rooms';
echo json_encode(compact('ok','toast','rail') + ['header'=>renderHeaderHtml($state,$ctx),
    'viewport'=>renderViewportHtml($state,$ctx),'modal'=>renderModalHtml($state,$hallsMaster)]);
