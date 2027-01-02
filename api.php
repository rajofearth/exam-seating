<?php
declare(strict_types=1);
require_once __DIR__.'/src/state.php';
require_once __DIR__.'/src/xlsx.php';
require_once __DIR__.'/src/plan_reader.php';
require_once __DIR__.'/src/pdf_parser.php';

function downloadSheet($kind, $state) {
    [$papers] = splitSittings($state);
    $state['papers'] = $papers;
    $active = $papers[activeIndex($state)] ?? [];
    $options = reportOptions($state, $kind);
    $class = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $active['className'] ?? ''), '_') ?: 'CLASS';
    [$name, $binary] = match ($kind) {
        'all-classes' => ['ALL_CLASSES_HALL_SHEETS', xlsxExportAllClassSheets(array_values(editablePapers($papers)))],
        'daily','jumbo' => [$kind === 'daily' ? 'Daily_Report_Seating' : 'SEATING_PLAN_JUMBO', xlsxExportJumbo($papers, $options)],
        default => [null,null],
        'class' => [$class.'_HALL', empty($active['assignments']) ? null : xlsxExportClassSheet($active)],
    };
    if ($binary === null) {
        http_response_code(400);
        exit('No assigned class selected.');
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
        $error = null;
        if (in_array($errors[$i], [UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE], true)) {
            $limit = min(5242880, ini_parse_quantity(ini_get('upload_max_filesize')) ?: 5242880);
            $error = 'Exceeds server upload limit ('.mbSize($limit).' max).';
        } elseif ($errors[$i] || !is_uploaded_file($paths[$i])) $error = 'Upload failed. Try again.';
        elseif (filesize($paths[$i]) > 5242880) $error = 'Exceeds the 5 MB file limit.';
        yield ['fileName'=>$name, 'path'=>$paths[$i], 'error'=>$error];
    }
}
function importPapers(&$state, $action, &$stats) {
    $samples = $action === 'load_samples';
    $jumbo = $action === 'upload_jumbo';
    $files = $samples ? getSamplePdfFiles() : uploads($_FILES['files'] ?? []);
    if (!$files) throw new RuntimeException('Sample PDFs were not found in public/sample/test-pdfs or sample-data/test-pdfs.');
    $added = $repaired = [];
    $duplicates = $failed = 0;
    $seen = [];
    foreach ($state['papers'] as $i=>$existing) {
        if (isset($existing['_source'])) $seen[$existing['_source']] = $i;
    }
    $rosters = array_fill_keys(array_map('rosterKey',editablePapers($state['papers'])),true);
    foreach ((array)($_POST['oversize'] ?? []) as $name) {
        if (!is_string($name) || $name === '') continue;
        $state['failedUploads'][$name] = 'Exceeds the 5 MB file limit.';
        $failed++;
    }
    foreach ($files as $file) {
        ['fileName'=>$name, 'path'=>$path] = $file;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!empty($file['error']) || ($ext !== 'pdf' && (!$jumbo || $ext !== 'xlsx'))) {
            $state['failedUploads'][$name] = $file['error'] ?? ($jumbo ? 'Choose a PDF or XLSX file.' : 'Choose an attendance PDF.');
            $failed++;
            continue;
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            $state['failedUploads'][$name] = 'Empty or unreadable file. Choose a new copy.';
            $failed++;
            continue;
        }
        $key = hash('sha512',$bytes);
        $index = $seen[$key] ?? -1;
        $old = $state['papers'][$index] ?? null;
        // Re-read the same file when an older import saved placeholder headers.
        $repair = $old && $ext === 'pdf' && ($old['_original']['courseCode'] ?? '') === 'DSC-1/COURSE/101';
        if (isset($seen[$key]) && !$repair) { unset($state['failedUploads'][$name]); $duplicates++; continue; }
        try {
            $paper = $ext === 'pdf' ? parseAttendancePdf($bytes, $name) : xlsxParseClassFile($bytes, $name);
        } catch (Throwable $e) {
            $state['failedUploads'][$name] = 'Could not read this file. Check its format and upload a new copy.';
            $failed++;
            continue;
        }
        unset($state['failedUploads'][$name]);
        if ($ext === 'pdf') {
            if (!$paper['students']) {
                $state['failedUploads'][$name] = 'No student rows found. Upload a text PDF with PRNs and seat numbers.';
                $failed++;
                continue;
            }
            $seen[$key] = -1;
            $roster = rosterKey($paper);
            if (isset($rosters[$roster])) { $duplicates++; continue; }
            $rosters[$roster] = true;
            if ($repair && $paper['students'] === $old['students']) {
                foreach (PAPER_FIELDS as $field) {
                    if ($old[$field] === $old['_original'][$field]) $old[$field] = $paper[$field];
                }
                $old['_original'] = $paper['_original'];
                $repaired[$index] = $old;
                continue;
            }
        }
        $seen[$key] = -1;
        $paper['_source'] = $key;
        $added[] = $paper;
    }
    $n = count($added);
    $stats = ['added'=>$n,'students'=>array_sum(array_map('getPaperStrength',$added)),
        'duplicates'=>$duplicates,'repaired'=>count($repaired),'failed'=>$failed];
    foreach ($repaired as $i=>$paper) $state['papers'][$i] = $paper;
    $notice = $duplicates ? ' Skipped '.$duplicates.($duplicates===1?' duplicate.':' duplicates.') : '';
    if ($failed) $notice .= " Could not import $failed files.";
    if (!$n && $failed) return trim($notice);
    if ($repaired) $notice .= ' Updated headers in '.count($repaired).' PDFs.';
    if (!$n && $repaired) return trim($notice);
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
    return "Loaded $label ({$stats['students']} students)".$notice;
}
function selectPlanSheet(&$s, string $sheet): void {
    $s['planSheet'] = $sheet;
    $s = EMPTY_SELECTION + $s;
    [$active] = splitSittings($s);
    $header = $s['planHeadings'][$sheet] ?? [];
    $first = $active[0] ?? [];
    foreach (['date','time','sessionName','semesterLine'] as $field)
        $s['jumbo'.ucfirst($field)] = $header[$field] ?? $first[$field] ?? DEFAULTS['jumbo'.ucfirst($field)];
    $s['planFacultyLines'] = $header['facultyLines'] ?? [];
    if ($s['planFacultyLines']) $s['jumboFaculty'] = 'plan';
    elseif ($s['jumboFaculty'] === 'plan') $s['jumboFaculty'] = 'science';
}
function changeState(&$s, &$halls, $action, $input, &$stats = null) {
    $id = (string)($input['id'] ?? '');
    $field = (string)($input['field'] ?? '');
    $value = $input['value'] ?? '';
    $papers = &$s['papers'];
    $idx = array_search($id, array_column($papers,'id'), true);
    $active = activeIndex($s);
    $filter = &$s['selectedHallFilter'];
    switch ($action) {
        case 'refresh': return;
        case 'upload_pdfs': case 'load_samples': case 'upload_jumbo': return importPapers($s,$action,$stats);
        case 'set_mode':
            if (in_array($input['mode'] ?? 'class', ['class','jumbo','daily'], true)) $s['mode'] = $input['mode'] ?? 'class';
            return;
        case 'focus_assignment': case 'set_hall_filter':
            $filter = (string)($input[$action === 'focus_assignment' ? 'id' : 'filter'] ?? 'all');
            return;
        case 'toggle_meta': $s['editingMeta'] = !$s['editingMeta']; return;
        case 'toggle_hall_modal': $s['showHallModal'] = !empty($input['open']); return;
        case 'set_pick_hall': $s['pickHallName'] = (string)($input['hallName'] ?? '32'); return;
        case 'set_pick_side': $s['pickHallSide'] = ($input['side'] ?? '') === 'B' ? 'B' : 'A'; return;
        case 'clear_all':
            unset($s['failedUploads']);
            unset($s['planSheets'],$s['planSheet'],$s['planName'],$s['planHeadings'],$s['planFacultyLines']);
            if ($s['jumboFaculty'] === 'plan') $s['jumboFaculty'] = 'science';
            $s = EMPTY_SELECTION + ['papers'=>[]] + $s;
            return;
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
        case 'dismiss_failed':
            unset($s['failedUploads'][$id]);
            return;
        case 'correct_header':
            if ($idx === false) throw new RuntimeException('File no longer in this sitting.');
            $fields = [];
            foreach (['className','courseCode','courseName','date','time'] as $key) {
                $fields[$key] = trim((string)($input[$key] ?? ''));
                if ($fields[$key] === '') throw new RuntimeException('Complete all the file details.');
            }
            $fields['courseCode'] = strtoupper(preg_replace('/\s+/','',$fields['courseCode']));
            $fields['date'] = pdfNormalizeDate($fields['date']);
            $fields['sessionName'] = str_ends_with(planStartTime($fields['time']),'PM') ? 'Afternoon Session' : 'Morning Session';
            $papers[$idx] = $fields + $papers[$idx];
            return 'Header updated. Check the plan before applying.';
        case 'update_paper_meta': if ($idx !== false && in_array($field,PAPER_FIELDS,true)) $papers[$idx][$field] = (string)$value; return;
        case 'update_jumbo_meta':
            if ($field === 'includeSrNo') $s[$field] = (bool)$value;
            elseif ($field === 'jumboFaculty') $s[$field] = $value === 'plan' && !empty($s['planFacultyLines'])
                ? 'plan' : ($value === 'arts-comm' ? $value : 'science');
            elseif (in_array($field,['jumboSessionName','jumboDate','jumboTime','jumboSemesterLine'],true)) $s[$field] = (string)$value;
            return;
        case 'upload_plan':
            $file = uploads($_FILES['files'] ?? [])->current();
            if (!empty($file['error'])) throw new RuntimeException($file['error']);
            if (!$file || strtolower(pathinfo($file['fileName'],PATHINFO_EXTENSION)) !== 'xlsx')
                throw new RuntimeException('Choose an Excel plan (.xlsx).');
            $sheets = readPlanSheets(file_get_contents($file['path']),$headings);
            if (!$sheets) throw new RuntimeException('Choose a plan with Hall and Capacity or From/To seat numbers.');
            $s['planSheets'] = $sheets;
            $s['planHeadings'] = $headings;
            $s['planName'] = $file['fileName'];
            selectPlanSheet($s,(string)array_key_first($sheets));
            return 'Plan loaded. Check the selected sheet.';
        case 'select_plan_sheet':
            if (isset($s['planSheets'][$input['sheet']])) selectPlanSheet($s,(string)$input['sheet']);
            return;
        case 'apply_plan':
            $plan = $s['planSheets'][$s['planSheet'] ?? ''] ?? [];
            $heading = $s['planHeadings'][$s['planSheet']] ?? [];
            $papers = assignFromPlan($papers,$plan,$halls,$before,$heading);
            if (!$before['changes']) return 'Seats already match this sheet.';
            // Keep printouts and exports in the same order as the coordinator's sheet.
            $ordered = [];
            foreach ($before['courses'] as $course) {
                if (!$course['uploads']) continue;
                $i = $course['uploads'][0];
                $p = $papers[$i];
                $semester = empty($heading['mixedSemesters']) ? ($heading['semesterLine'] ?? '') : '';
                foreach (['className'=>$course['className'],'semesterLine'=>$semester] as $key=>$value) {
                    if ($value !== '' && $p[$key] === ($p['_original'][$key] ?? null)) $p[$key] = $value;
                }
                if (!empty($heading['facultyLines'])) $p['facultyLines'] = $heading['facultyLines'];
                if (isset($heading['examTitle'])) $p['examTitle'] = $heading['examTitle'];
                $ordered[$i] = $p;
            }
            $papers = array_values($ordered + $papers);
            foreach (['date','time','sessionName'] as $field) $s['jumbo'.ucfirst($field)] = $papers[0][$field];
            if (!empty($heading['facultyLines'])) {
                $s['planFacultyLines'] = $heading['facultyLines'];
                $s['jumboFaculty'] = 'plan';
            }
            if (isset($heading['semesterLine'])) $s['jumboSemesterLine'] = $heading['semesterLine'];
            $filter = 'all';
            $s['activePaperId'] = 'all';
            $assigned = array_sum($before['changes']);
            $skipped = array_sum(array_map('getPaperStrength',editablePapers($papers))) - $before['matched'];
            return "Assigned $assigned students.".($skipped ? " Skipped $skipped outside the plan." : '');
        case 'add_hall':
            if ($active < 0) return;
            $p = &$papers[$active];
            $left = count($p['students']) - seatedCount($p);
            $side = $s['pickHallSide'];
            $hallName = $s['pickHallName'];
            $capacity = array_column($halls,'capacity','name')[$hallName] ?? null;
            if (!$capacity) throw new RuntimeException('Select an available hall.');
            if ($left <= 0) throw new RuntimeException('Every student in this class has a seat.');
            $deskOffset = nextDeskOffset($papers,$hallName,$side);
            if ($deskOffset >= $capacity) throw new RuntimeException("Hall $hallName-$side is full. Choose another hall or side.");
            $count = min($capacity-$deskOffset,$left);
            $p['assignments'][] = ['id'=>'hall-'.bin2hex(random_bytes(10))] + compact('hallName','side','count','capacity','deskOffset');
            return;
        case 'remove_assignment': case 'toggle_assignment_side': case 'step_assignment': case 'set_assignment_count':
            if ($action === 'remove_assignment' && $filter === $id) $filter = 'all';
            if ($active < 0) return;
            $rows = &$papers[$active]['assignments'];
            $i = array_search($id,array_column($rows,'id'),true);
            if ($i === false) return;
            if ($action === 'remove_assignment') array_splice($rows,$i,1);
            else {
                $row = $rows[$i];
                $capacity = array_column($halls,'capacity','name')[$row['hallName']] ?? 0;
                if ($action === 'toggle_assignment_side') {
                    $row['side'] = $row['side'] === 'A' ? 'B' : 'A';
                    $row['deskOffset'] = nextDeskOffset($papers,$row['hallName'],$row['side']);
                } else {
                    $row['count'] = $action === 'step_assignment' ? $row['count'] + (int)($input['delta'] ?? 0) : (int)($input['count'] ?? 0);
                }
                $limit = assignmentLimit($papers,$row,$capacity,count($papers[$active]['students'])-seatedCount($papers[$active])+$rows[$i]['count']);
                if ($row['count'] < 1 || $row['count'] > $limit)
                    throw new RuntimeException($limit>0 ? "Enter a count from 1 to $limit." : 'No seats available on that side.');
                $rows[$i] = $row;
            }
            return;
        case 'halls_add': case 'halls_reset': case 'halls_remove': case 'halls_update':
            $i = (int)($input['index'] ?? -1);
            if (in_array($action,['halls_add','halls_update']) && !filter_var($input['capacity'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>200]]))
                throw new RuntimeException('Enter between 1 and 200 benches.');
            if ($action === 'halls_add') {
                $entry = hallEntry($input);
                if ($entry['name'] === '' || in_array(planHallKey($entry['name']),array_map('planHallKey',array_column($halls,'name')),true)) throw new RuntimeException('Enter a unique hall name.');
                $halls[] = $entry;
            } elseif ($action === 'halls_reset') $halls = defaultDeogiriHalls();
            elseif (!isset($halls[$i])) return;
            elseif ($action === 'halls_remove') array_splice($halls,$i,1);
            else $halls[$i]['capacity'] = max(1,(int)($input['capacity'] ?? 1));
            $capacities = array_column($halls,'capacity','name');
            foreach ($papers as $paper) foreach ($paper['assignments'] ?? [] as $a) {
                if (($a['deskOffset'] ?? 0)+$a['count'] > ($capacities[$a['hallName']] ?? 0))
                    throw new RuntimeException("Hall {$a['hallName']} has assigned seats. Move them before reducing capacity or removing the hall.");
            }
            if (!$halls) throw new RuntimeException('Keep at least one hall in the directory.');
            saveHalls($halls);
            if (!isset($capacities[$s['pickHallName']])) $s['pickHallName'] = $halls[0]['name'];
            foreach ($papers as &$paper) foreach ($paper['assignments'] as &$a) $a['capacity'] = $capacities[$a['hallName']];
            return match ($action) { 'halls_reset'=>'Default halls restored.', 'halls_update'=>'Bench count saved.', 'halls_add'=>'Hall added.', default=>'Hall removed.' };
        default: throw new RuntimeException('Unknown action');
    }
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' && ($_GET['action'] ?? '') === 'export') downloadSheet($_GET['kind'] ?? 'class',$state);
header('Content-Type: application/json; charset=utf-8');
if (PHP_SAPI === 'cli-server' && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
$ok = true;
$toast = null;
$action = '';
$stats = null;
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
        if (isset($_POST['fileCount']) && (int)$_POST['fileCount'] !== count($_FILES['files']['name'] ?? []))
            throw new RuntimeException('The server received an incomplete upload. Check the PHP file limits.');
        // Uploads, directory edits and clearing the workspace span the whole workbook.
        $others = [];
        if (!str_starts_with($action,'halls_') && !str_starts_with($action,'upload_')
            && !in_array($action,['clear_all','load_samples','select_plan_sheet'],true))
            [$state['papers'],$others] = splitSittings($state);
        try {
            $toast = changeState($state,$hallsMaster,$action,$input,$stats);
        } finally {
            if ($others) array_push($state['papers'],...$others);
        }
    }
} catch (Throwable $error) {
    $ok = false;
    $toast = $error->getMessage();
}
// Only the last upload in a selection needs to render the growing list and sheets.
if ($ok && $stats !== null && !empty($_POST['deferRender']))
    exit(json_encode(['ok'=>true,'deferred'=>true,'stats'=>$stats]));
$partial = $ok && isset($_SERVER['HTTP_X_SEATING_FRAGMENTS']);
if ($partial && $action === 'toggle_hall_modal') exit(json_encode(['ok'=>true,'modal'=>renderModalHtml($state,$hallsMaster)]));
$ctx = deriveViewContext($state,$hallsMaster);
$rail = renderRailHtml($state,$ctx);
if ($partial && in_array($action,['toggle_meta','set_pick_side','set_pick_hall'],true)) exit(json_encode(compact('ok','rail')));
echo json_encode(compact('ok','toast','rail','stats') + ['header'=>renderHeaderHtml($state,$ctx),
    'viewport'=>renderViewportHtml($state,$ctx),'modal'=>renderModalHtml($state,$hallsMaster)]);
