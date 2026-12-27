<?php
declare(strict_types=1);

require_once __DIR__ . '/src/data.php';
require_once __DIR__ . '/src/allocator.php';
require_once __DIR__ . '/src/pdf_parser.php';
require_once __DIR__ . '/src/xlsx.php';
require_once __DIR__ . '/src/state.php';
require_once __DIR__ . '/src/views.php';

ensureSession();
header('X-Content-Type-Options: nosniff');
$state = &getAppState();
$hallsMaster = loadSavedHalls();

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

/**
 * Helper to stream a binary .xlsx download.
 */
function sendXlsxDownload(string $binary, string $fileName): never
{
    $safe = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $fileName);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safe . '"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: no-store');
    echo $binary;
    exit;
}

const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5 MB

/**
 * Helper to send JSON response with freshly rendered HTML regions.
 *
 * @param array<string, mixed> $state
 * @param array<int, array{name:string, capacity:int, wing:string}> $hallsMaster
 */
function sendUiResponse(array $state, array $hallsMaster, ?string $toast = null, bool $ok = true, int $statusCode = 200, string $action = ''): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    if (PHP_SAPI === 'cli-server' && !ini_get('zlib.output_compression') && !headers_sent()) {
        ob_start('ob_gzhandler');
    }
    if (isset($_SERVER['HTTP_X_SEATING_FRAGMENTS']) && $ok) {
        if ($action === 'toggle_hall_modal') {
            exit(json_encode(['ok' => true, 'modal' => renderModalHtml($state, $hallsMaster)]));
        }
        if (in_array($action, ['toggle_meta', 'set_pick_side', 'set_pick_hall'], true)) {
            exit(json_encode(['ok' => true, 'rail' => renderRailHtml($state, deriveViewContext($state, $hallsMaster))]));
        }
    }
    $ctx = deriveViewContext($state, $hallsMaster);
    if ($action === 'auto_assign_all') {
        $toast = 'Paired all classes on Side A & B across ' . count($ctx['roomBenchViews']) . ' rooms';
    }
    echo json_encode([
        'ok' => $ok,
        'toast' => $toast,
        'header' => renderHeaderHtml($state, $ctx),
        'rail' => renderRailHtml($state, $ctx),
        'viewport' => renderViewportHtml($state, $ctx),
        'modal' => renderModalHtml($state, $hallsMaster),
    ]);
    exit;
}

function phpIniBytes(string $raw): int {
    $unit = strtolower(substr(trim($raw), -1));
    return (int)((float)$raw * (['k'=>1024, 'm'=>1048576, 'g'=>1073741824][$unit] ?? 1));
}

function fmtMb(int $bytes): string
{
    return number_format($bytes / (1024 * 1024), 1) . ' MB';
}

function collectUploadedFiles(string $field): Generator {
    $files = $_FILES[$field] ?? [];
    $paths = (array)($files['tmp_name'] ?? []);
    $errors = (array)($files['error'] ?? []);
    foreach ((array)($files['name'] ?? []) as $i => $name) {
        if (in_array($errors[$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $limit = min(MAX_UPLOAD_BYTES, phpIniBytes(ini_get('upload_max_filesize')) ?: MAX_UPLOAD_BYTES);
            throw new RuntimeException("$name exceeds upload limit (" . fmtMb($limit) . ' max).');
        }
        if ($errors[$i] !== UPLOAD_ERR_OK || !is_uploaded_file($paths[$i])) continue;
        $size = filesize($paths[$i]);
        if ($size > MAX_UPLOAD_BYTES) throw new RuntimeException("$name is " . fmtMb($size) . ' — max is 5.0 MB.');
        yield ['fileName' => $name, 'path' => $paths[$i]];
    }
}

if ($method === 'GET' && $action === 'export') {
    $papers = $state['papers'];
    $kind = (string)($_GET['kind'] ?? 'class');
    if ($kind === 'benches') {
        $rooms = buildRoomBenchViews($papers, $hallsMaster);
        if (!$rooms) {
            http_response_code(400);
            exit('No paired rooms to export.');
        }
        sendXlsxDownload(xlsxExportRoomPairing($rooms, reportOptions($state, $kind)), 'ROOM_AB_BENCH_CHART.xlsx');
    }
    if ($kind === 'all-classes') {
        sendXlsxDownload(xlsxExportAllClassSheets(array_values(editablePapers($papers))), 'ALL_CLASSES_HALL_SHEETS.xlsx');
    }
    if ($kind === 'jumbo' || $kind === 'daily') {
        $name = $kind === 'daily' ? 'Daily_Report_Seating.xlsx' : 'SEATING_PLAN_JUMBO.xlsx';
        sendXlsxDownload(xlsxExportJumbo($papers, reportOptions($state, $kind)), $name);
    }
    $active = $papers[getActivePaperIndex($state) ?? -1] ?? null;
    if (empty($active['assignments'])) {
        http_response_code(400);
        exit('No assigned class selected.');
    }
    $xlsx = xlsxExportClassSheet($active);
    $safeClass = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', (string) $active['className']), '_');
    sendXlsxDownload($xlsx, ($safeClass !== '' ? $safeClass : 'CLASS') . '_HALL.xlsx');
}

if ($method !== 'POST') {
    sendUiResponse($state, $hallsMaster);
}

/* -------------------------------------------------------------------------- */
/* POST Actions                                                               */
/* -------------------------------------------------------------------------- */
$payload = [];
$contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

// PHP silently empties $_POST and $_FILES when post_max_size is exceeded
if ($contentLength > 0 && empty($_POST) && empty($_FILES) && stripos($contentType, 'multipart/form-data') !== false) {
    $postMax = (string) ini_get('post_max_size');
    sendUiResponse(
        $state,
        $hallsMaster,
        'Upload is ' . fmtMb($contentLength) . ' — exceeds server limit (' . $postMax . ' total / 5 MB per file).',
        false,
        413
    );
}

$payload = $_POST;
if (stripos($contentType, 'application/json') !== false) {
    $json = json_decode(file_get_contents('php://input'), true);
    $payload = is_array($json) ? $json : [];
    if ($action === '') $action = (string)($payload['action'] ?? '');
}

$toast = null;

try {
    // Simple controls only patch the corresponding session fields.
    $patch = match ($action) {
        'set_mode' => ['mode' => $payload['mode'] ?? 'class'],
        'set_perspective' => ['perspective' => $payload['perspective'] ?? 'attendance', 'selectedHallFilter' => 'all'],
        'set_hall_filter' => ['selectedHallFilter' => (string)($payload['filter'] ?? 'all')],
        'focus_room' => ['perspective' => 'benches', 'selectedHallFilter' => (string)($payload['hall'] ?? 'all')],
        'focus_assignment' => ['perspective' => 'attendance', 'selectedHallFilter' => (string)($payload['id'] ?? 'all')],
        'toggle_meta' => ['editingMeta' => !$state['editingMeta']],
        'toggle_hall_modal' => ['showHallModal' => !empty($payload['open'])],
        'set_pick_hall' => ['pickHallName' => (string)($payload['hallName'] ?? '32')],
        'set_pick_side' => ['pickHallSide' => ($payload['side'] ?? '') === 'B' ? 'B' : 'A'],
        'clear_all' => ['papers' => [], 'activePaperId' => 'all', 'selectedHallFilter' => 'all', 'editingMeta' => false],
        default => null,
    };
    if ($patch !== null) {
        if (in_array($patch['mode'] ?? 'class', ['class', 'jumbo', 'daily'], true)
            && in_array($patch['perspective'] ?? 'benches', ['benches', 'attendance'], true)) {
            $state = $patch + $state;
        }
        sendUiResponse($state, $hallsMaster, action: $action);
    }

    switch ($action) {
        case 'select_paper':
        case 'jump_to_class':
            $id = (string)($payload['id'] ?? 'all');
            $state['activePaperId'] = $id;
            $state['selectedHallFilter'] = 'all';
            $state['editingMeta'] = false;
            if ($action === 'jump_to_class') $state['mode'] = 'class';
            if ($id !== 'all') {
                $idx = findPaperIndex($state, $id) ?? -1;
                $state['pickHallSide'] = $state['papers'][$idx]['assignments'][0]['side'] ?? pickBalancedSide($state['papers'], $id);
            }
            break;

        case 'upload_pdfs':
        case 'upload_jumbo':
        case 'load_samples':
            $samples = $action === 'load_samples';
            $jumbo = $action === 'upload_jumbo';
            $files = $samples ? getSamplePdfFiles() : collectUploadedFiles('files');
            if (!$files) throw new RuntimeException('Sample PDFs were not found in public/sample/test-pdfs or sample-data/test-pdfs.');
            $added = [];
            foreach ($files as $file) {
                $name = $file['fileName'];
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (!$jumbo && $ext !== 'pdf') throw new RuntimeException("$name is not a PDF file.");
                $bytes = @file_get_contents($file['path']);
                if ($bytes === '' || $bytes === false) continue;
                $added[] = match ($ext) {
                    'pdf' => parseAttendancePdf($bytes, $name, $state['papers'], $samples),
                    'xls', 'xlsx' => xlsxParseClassFile($bytes, $name),
                    default => throw new RuntimeException("$name must be a .pdf or .xlsx file."),
                };
            }
            if (!$added) throw new RuntimeException(match ($action) {
                'load_samples' => 'Could not read sample PDF files.',
                'upload_jumbo' => 'No valid PDF or Excel files uploaded.',
                default => 'No valid PDF files uploaded.',
            });
            if ($jumbo) {
                array_push($state['papers'], ...$added);
                $toast = 'Added ' . count($added) . ' file' . (count($added) === 1 ? '' : 's') . ' to Jumbo';
                break;
            }
            if ($samples) {
                $state['perspective'] = 'attendance';
                $state['jumboFaculty'] = 'science';
            }
            $first = $added[0];
            if ($samples || !$state['papers']) {
                foreach (['sessionName', 'date', 'time', 'semesterLine'] as $key) {
                    $state['jumbo' . ucfirst($key)] = $first[$key];
                }
            }
            array_push($state['papers'], ...$added);
            $state['mode'] = 'class';
            $state['selectedHallFilter'] = 'all';
            $editable = array_filter(array_column($state['papers'], 'students'));
            $state['activePaperId'] = $samples || count($editable) > 1 ? 'all' : $first['id'];
            if (!$samples) $state['pickHallSide'] = pickBalancedSide($state['papers'], $first['id']);
            $total = array_sum(array_map('count', array_column($added, 'students')));
            $label = $samples ? count($added) . ' sample PDFs'
                : (count($added) === 1 ? $first['fileName'] : count($added) . ' PDFs');
            $toast = "Loaded $label ($total students)";
            break;

        case 'delete_paper':
            $id = (string) ($payload['id'] ?? '');
            $state['papers'] = array_values(array_filter(
                $state['papers'],
                static fn (array $p): bool => ($p['id'] ?? '') !== $id
            ));
            $nextEd = array_values(editablePapers($state['papers']));
            if ($state['activePaperId'] === $id || ($state['activePaperId'] === 'all' && count($nextEd) <= 1)) {
                $state['activePaperId'] = $nextEd[0]['id'] ?? 'all';
                $state['selectedHallFilter'] = 'all';
            }
            break;

        case 'toggle_jumbo_include':
        case 'update_paper_meta':
            $idx = findPaperIndex($state, (string)($payload['id'] ?? ''));
            if ($idx === null) break;
            $field = $payload['field'] ?? '';
            if ($action === 'toggle_jumbo_include') {
                $state['papers'][$idx]['includedInJumbo'] = !empty($payload['checked']);
            } elseif (in_array($field, PAPER_FIELDS, true)) {
                $state['papers'][$idx][$field] = (string)($payload['value'] ?? '');
            }
            break;

        case 'update_jumbo_meta':
            $field = (string)($payload['field'] ?? '');
            $value = $payload['value'] ?? '';
            if ($field === 'includeSrNo') $state[$field] = (bool)$value;
            elseif ($field === 'jumboFaculty') $state[$field] = $value === 'arts-comm' ? $value : 'science';
            elseif (in_array($field, ['jumboSessionName','jumboDate','jumboTime','jumboSemesterLine'], true)) $state[$field] = (string)$value;
            break;

        case 'auto_assign_all':
            $preserve = !empty($payload['preserve']);
            $state['papers'] = autoAssignAllPapersAB($state['papers'], $hallsMaster, $preserve);
            $state['selectedHallFilter'] = 'all';
            $edCount = count(editablePapers($state['papers']));
            if ($state['mode'] === 'class' && $edCount > 1) {
                $state['activePaperId'] = 'all';
                $state['perspective'] = 'benches';
            }
            break;

        case 'add_hall':
        case 'auto_fill_single':
            $idx = getActivePaperIndex($state);
            if ($idx === null) break;
            $paper = $state['papers'][$idx];
            $left = count($paper['students']) - seatedCount($paper);
            $side = $state['pickHallSide'];
            $manual = $action === 'add_hall';
            if ($manual) {
                $name = $state['pickHallName'];
                $capacity = array_column($hallsMaster, 'capacity', 'name')[$name] ?? 40;
                $rooms = [compact('name', 'capacity')];
                if ($left <= 0) $left = $capacity;
            } else {
                if ($left <= 0) break;
                if (!$paper['assignments']) $side = pickBalancedSide($state['papers'], $paper['id']);
                $state['pickHallSide'] = $side;
                $rooms = $hallsMaster;
                $occupied = buildOccupancyMap($state['papers']);
                $ownRooms = array_flip(array_column($paper['assignments'], 'hallName'));
            }
            $added = [];
            foreach ($rooms as ['name' => $hallName, 'capacity' => $capacity]) {
                if (!$manual && (!empty($occupied[$hallName][$side]) || isset($ownRooms[$hallName]))) continue;
                $id = 'hall-' . bin2hex(random_bytes(10));
                $count = min($capacity, $left);
                $added[] = compact('id', 'hallName', 'side', 'count', 'capacity');
                $left -= $count;
                if ($left <= 0) break;
            }
            if (!$added) $toast = "No free Side $side rooms left";
            array_push($state['papers'][$idx]['assignments'], ...$added);
            break;

        case 'step_assignment':
        case 'set_assignment_count':
        case 'toggle_assignment_side':
        case 'remove_assignment':
            $id = (string)($payload['id'] ?? '');
            $idx = getActivePaperIndex($state);
            if ($action === 'remove_assignment' && $state['selectedHallFilter'] === $id) $state['selectedHallFilter'] = 'all';
            if ($idx === null) break;
            $assignments = &$state['papers'][$idx]['assignments'];
            $i = array_search($id, array_column($assignments, 'id'), true);
            if ($i === false) break;
            if ($action === 'remove_assignment') {
                array_splice($assignments, $i, 1);
            } elseif ($action === 'toggle_assignment_side') {
                $assignments[$i]['side'] = $assignments[$i]['side'] === 'A' ? 'B' : 'A';
            } else {
                $assignments[$i]['count'] = max(0, $action === 'step_assignment'
                    ? $assignments[$i]['count'] + (int)($payload['delta'] ?? 0)
                    : (int)($payload['count'] ?? 0));
            }
            break;

        case 'halls_add':
        case 'halls_update':
        case 'halls_remove':
        case 'halls_reset':
            $idx = (int)($payload['index'] ?? -1);
            if ($action === 'halls_add') {
                $entry = hallEntry($payload);
                $names = array_map('strtolower', array_column($hallsMaster, 'name'));
                if ($entry['name'] === '' || in_array(strtolower($entry['name']), $names, true)) break;
                $hallsMaster[] = $entry;
            } elseif ($action === 'halls_reset') {
                $hallsMaster = defaultDeogiriHalls();
                $toast = 'Reset to 39 default Deogiri rooms';
            } elseif (!isset($hallsMaster[$idx])) {
                break;
            } elseif ($action === 'halls_remove') {
                array_splice($hallsMaster, $idx, 1);
            } else {
                $hallsMaster[$idx]['capacity'] = max(1, (int)($payload['capacity'] ?? 1));
            }
            saveHalls($hallsMaster);
            break;

        default:
            sendUiResponse($state, $hallsMaster, 'Unknown action', false);
    }

    sendUiResponse($state, $hallsMaster, $toast, action: $action);
} catch (Throwable $e) {
    sendUiResponse($state, $hallsMaster, $e->getMessage(), false);
}
