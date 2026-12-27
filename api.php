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
function sendUiResponse(array $state, array $hallsMaster, ?string $toast = null, bool $ok = true, int $statusCode = 200): never
{
    http_response_code($statusCode);
    $ctx = deriveViewContext($state, $hallsMaster);
    header('Content-Type: application/json; charset=utf-8');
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

/**
 * Converts PHP ini size strings like "2M", "16M", "512K" to bytes.
 */
function phpIniBytes(string $raw): int
{
    $raw = trim($raw);
    if ($raw === '') {
        return 0;
    }
    $num = (float) $raw;
    $unit = strtolower($raw[strlen($raw) - 1]);
    return match ($unit) {
        'g' => (int) ($num * 1024 * 1024 * 1024),
        'm' => (int) ($num * 1024 * 1024),
        'k' => (int) ($num * 1024),
        default => (int) $num,
    };
}

/**
 * Formats bytes into readable MB string.
 */
function fmtMb(int $bytes): string
{
    return number_format($bytes / (1024 * 1024), 1) . ' MB';
}

/**
 * Returns uploaded files list normalized from $_FILES['files'].
 *
 * @return array<int, array{name:string, tmp_name:string, error:int}>
 */
function collectUploadedFiles(string $field = 'files'): array
{
    if (!isset($_FILES[$field])) {
        return [];
    }
    $f = $_FILES[$field];
    $out = [];
    if (is_array($f['name'])) {
        $count = count($f['name']);
        for ($i = 0; $i < $count; $i++) {
            $out[] = [
                'name' => (string) $f['name'][$i],
                'tmp_name' => (string) $f['tmp_name'][$i],
                'error' => (int) $f['error'][$i],
            ];
        }
    } else {
        $out[] = [
            'name' => (string) $f['name'],
            'tmp_name' => (string) $f['tmp_name'],
            'error' => (int) $f['error'],
        ];
    }
    return $out;
}

/**
 * Finds index of paper by id in $state['papers'].
 *
 * @param array<string, mixed> $state
 */
function findPaperIndex(array $state, string $id): ?int
{
    foreach ($state['papers'] as $idx => $p) {
        if (($p['id'] ?? '') === $id) {
            return $idx;
        }
    }
    return null;
}

/**
 * Finds currently selected single active paper index.
 *
 * @param array<string, mixed> $state
 */
function getActivePaperIndex(array $state): ?int
{
    $papers = $state['papers'];
    $editableCount = 0;
    $firstEditableIdx = null;
    foreach ($papers as $idx => $p) {
        if (!empty($p['students'])) {
            $editableCount++;
            if ($firstEditableIdx === null) {
                $firstEditableIdx = $idx;
            }
        }
    }
    if ($state['activePaperId'] === 'all' && $editableCount > 1) {
        return null;
    }
    $found = findPaperIndex($state, (string) $state['activePaperId']);
    return $found ?? $firstEditableIdx;
}

/* -------------------------------------------------------------------------- */
/* GET Excel Exports                                                          */
/* -------------------------------------------------------------------------- */
if ($method === 'GET' && $action === 'export') {
    $ctx = deriveViewContext($state, $hallsMaster);
    $kind = (string) ($_GET['kind'] ?? 'class');

    if ($kind === 'benches') {
        $rooms = $ctx['roomBenchViews'];
        if (empty($rooms)) {
            http_response_code(400);
            exit('No paired rooms to export.');
        }
        $xlsx = xlsxExportRoomPairing($rooms, [
            'sessionName' => (string) $state['jumboSessionName'],
            'date' => (string) $state['jumboDate'],
            'time' => (string) $state['jumboTime'],
        ]);
        sendXlsxDownload($xlsx, 'ROOM_AB_BENCH_CHART.xlsx');
    }

    if ($kind === 'all-classes') {
        $xlsx = xlsxExportAllClassSheets($ctx['editablePapers']);
        sendXlsxDownload($xlsx, 'ALL_CLASSES_HALL_SHEETS.xlsx');
    }

    if ($kind === 'jumbo' || $kind === 'daily') {
        $sessionLine = $state['jumboSessionName'] . '     Date : ' . $state['jumboDate'] . '          Time : ' . $state['jumboTime'];
        $xlsx = xlsxExportJumbo($state['papers'], [
            'mode' => $kind === 'daily' ? 'daily-report' : 'seating-plan',
            'includeSrNo' => !empty($state['includeSrNo']),
            'sessionLine' => $sessionLine,
            'semesterLine' => (string) $state['jumboSemesterLine'],
            'facultyLines' => getFacultyLines((string) $state['jumboFaculty']),
        ]);
        sendXlsxDownload($xlsx, $kind === 'daily' ? 'Daily_Report_Seating.xlsx' : 'SEATING_PLAN_JUMBO.xlsx');
    }

    // Single class export
    $active = $ctx['activePaper'];
    if ($active === null || empty($active['assignments'])) {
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

if (stripos($contentType, 'application/json') !== false) {
    $rawBody = file_get_contents('php://input');
    $decoded = $rawBody !== false ? json_decode($rawBody, true) : null;
    if (is_array($decoded)) {
        $payload = $decoded;
        if ($action === '' && isset($payload['action'])) {
            $action = (string) $payload['action'];
        }
    }
} else {
    $payload = $_POST;
}

$toast = null;

try {
    switch ($action) {
        case 'set_mode':
            $m = (string) ($payload['mode'] ?? 'class');
            if (in_array($m, ['class', 'jumbo', 'daily'], true)) {
                $state['mode'] = $m;
            }
            break;

        case 'set_perspective':
            $p = (string) ($payload['perspective'] ?? 'attendance');
            if (in_array($p, ['benches', 'attendance'], true)) {
                $state['perspective'] = $p;
                $state['selectedHallFilter'] = 'all';
            }
            break;

        case 'set_hall_filter':
            $state['selectedHallFilter'] = (string) ($payload['filter'] ?? 'all');
            break;

        case 'focus_room':
            $state['perspective'] = 'benches';
            $state['selectedHallFilter'] = (string) ($payload['hall'] ?? 'all');
            break;

        case 'focus_assignment':
            $state['perspective'] = 'attendance';
            $state['selectedHallFilter'] = (string) ($payload['id'] ?? 'all');
            break;

        case 'select_paper':
        case 'jump_to_class':
            $id = (string) ($payload['id'] ?? 'all');
            $state['activePaperId'] = $id;
            $state['selectedHallFilter'] = 'all';
            $state['editingMeta'] = false;
            if ($action === 'jump_to_class') {
                $state['mode'] = 'class';
            }
            if ($id !== 'all') {
                $idx = findPaperIndex($state, $id);
                if ($idx !== null && !empty($state['papers'][$idx]['assignments'])) {
                    $state['pickHallSide'] = (string) ($state['papers'][$idx]['assignments'][0]['side'] ?? 'A');
                } else {
                    $state['pickHallSide'] = pickBalancedSide($state['papers'], $id);
                }
            }
            break;

        case 'toggle_meta':
            $state['editingMeta'] = empty($state['editingMeta']);
            break;

        case 'toggle_hall_modal':
            $state['showHallModal'] = !empty($payload['open']);
            break;

        case 'set_pick_hall':
            $state['pickHallName'] = (string) ($payload['hallName'] ?? '32');
            break;

        case 'set_pick_side':
            $s = (string) ($payload['side'] ?? 'A');
            $state['pickHallSide'] = $s === 'B' ? 'B' : 'A';
            break;

        case 'upload_pdfs':
            $files = collectUploadedFiles('files');
            $added = [];
            foreach ($files as $f) {
                if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
                    $serverMax = min(MAX_UPLOAD_BYTES, phpIniBytes((string) ini_get('upload_max_filesize')) ?: MAX_UPLOAD_BYTES);
                    throw new RuntimeException($f['name'] . ' exceeds upload limit (' . fmtMb($serverMax) . ' max).');
                }
                if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                    continue;
                }
                $size = (int) @filesize($f['tmp_name']);
                if ($size > MAX_UPLOAD_BYTES) {
                    throw new RuntimeException($f['name'] . ' is ' . fmtMb($size) . ' — max is 5.0 MB.');
                }
                if (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'pdf') {
                    throw new RuntimeException($f['name'] . ' is not a PDF file.');
                }
                $bin = file_get_contents($f['tmp_name']);
                if ($bin === false || $bin === '') {
                    continue;
                }
                $added[] = parseAttendancePdf($bin, $f['name']);
            }
            if (empty($added)) {
                throw new RuntimeException('No valid PDF files uploaded.');
            }
            $wasEmpty = empty($state['papers']);
            $state['papers'] = array_merge($state['papers'], $added);
            $state['selectedHallFilter'] = 'all';
            $state['mode'] = 'class';

            $editableCount = count(array_filter($state['papers'], static fn (array $p): bool => !empty($p['students'])));
            $state['activePaperId'] = $editableCount > 1 ? 'all' : $added[0]['id'];
            $state['pickHallSide'] = pickBalancedSide($state['papers'], (string) $added[0]['id']);

            if ($wasEmpty) {
                $state['jumboSessionName'] = $added[0]['sessionName'];
                $state['jumboDate'] = $added[0]['date'];
                $state['jumboTime'] = $added[0]['time'];
                $state['jumboSemesterLine'] = $added[0]['semesterLine'];
            }

            $totalSt = array_reduce($added, static fn (int $c, array $p): int => $c + count($p['students']), 0);
            $toast = count($added) === 1
                ? 'Loaded ' . $added[0]['fileName'] . ' (' . $totalSt . ' students)'
                : 'Loaded ' . count($added) . ' PDFs (' . $totalSt . ' students)';
            break;

        case 'load_samples':
            $sampleList = getSamplePdfFiles();
            if (empty($sampleList)) {
                throw new RuntimeException('Sample PDFs were not found in public/sample/test-pdfs or sample-data/test-pdfs.');
            }
            $loaded = [];
            foreach ($sampleList as $item) {
                $bin = @file_get_contents($item['path']);
                if ($bin === false) {
                    continue;
                }
                $loaded[] = parseAttendancePdf($bin, $item['fileName']);
            }
            if (empty($loaded)) {
                throw new RuntimeException('Could not read sample PDF files.');
            }
            $state['papers'] = array_merge($state['papers'], $loaded);
            $state['activePaperId'] = 'all';
            $state['selectedHallFilter'] = 'all';
            $state['perspective'] = 'attendance';
            $state['mode'] = 'class';
            $state['jumboSessionName'] = $loaded[0]['sessionName'];
            $state['jumboDate'] = $loaded[0]['date'];
            $state['jumboTime'] = $loaded[0]['time'];
            $state['jumboSemesterLine'] = $loaded[0]['semesterLine'];
            $state['jumboFaculty'] = 'science';
            $totalSt = array_reduce($loaded, static fn (int $c, array $p): int => $c + count($p['students']), 0);
            $toast = 'Loaded ' . count($loaded) . ' sample PDFs (' . $totalSt . ' students)';
            break;

        case 'upload_jumbo':
            $files = collectUploadedFiles('files');
            $added = [];
            foreach ($files as $f) {
                if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
                    $serverMax = min(MAX_UPLOAD_BYTES, phpIniBytes((string) ini_get('upload_max_filesize')) ?: MAX_UPLOAD_BYTES);
                    throw new RuntimeException($f['name'] . ' exceeds upload limit (' . fmtMb($serverMax) . ' max).');
                }
                if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                    continue;
                }
                $size = (int) @filesize($f['tmp_name']);
                if ($size > MAX_UPLOAD_BYTES) {
                    throw new RuntimeException($f['name'] . ' is ' . fmtMb($size) . ' — max is 5.0 MB.');
                }
                $bin = file_get_contents($f['tmp_name']);
                if ($bin === false || $bin === '') {
                    continue;
                }
                $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                if ($ext === 'pdf') {
                    $added[] = parseAttendancePdf($bin, $f['name']);
                } elseif ($ext === 'xlsx' || $ext === 'xls') {
                    $added[] = xlsxParseClassFile($bin, $f['name']);
                } else {
                    throw new RuntimeException($f['name'] . ' must be a .pdf or .xlsx file.');
                }
            }
            if (empty($added)) {
                throw new RuntimeException('No valid PDF or Excel files uploaded.');
            }
            $state['papers'] = array_merge($state['papers'], $added);
            $toast = 'Added ' . count($added) . ' file' . (count($added) === 1 ? '' : 's') . ' to Jumbo';
            break;

        case 'delete_paper':
            $id = (string) ($payload['id'] ?? '');
            $state['papers'] = array_values(array_filter(
                $state['papers'],
                static fn (array $p): bool => ($p['id'] ?? '') !== $id
            ));
            $nextEd = array_values(array_filter($state['papers'], static fn (array $p): bool => !empty($p['students'])));
            if ($state['activePaperId'] === $id || ($state['activePaperId'] === 'all' && count($nextEd) <= 1)) {
                $state['activePaperId'] = $nextEd[0]['id'] ?? 'all';
                $state['selectedHallFilter'] = 'all';
            }
            break;

        case 'clear_all':
            $state['papers'] = [];
            $state['activePaperId'] = 'all';
            $state['selectedHallFilter'] = 'all';
            $state['editingMeta'] = false;
            break;

        case 'toggle_jumbo_include':
            $id = (string) ($payload['id'] ?? '');
            $idx = findPaperIndex($state, $id);
            if ($idx !== null) {
                $state['papers'][$idx]['includedInJumbo'] = !empty($payload['checked']);
            }
            break;

        case 'update_paper_meta':
            $id = (string) ($payload['id'] ?? '');
            $field = (string) ($payload['field'] ?? '');
            $allowed = ['className', 'courseCode', 'courseName', 'semesterLine', 'date', 'time'];
            $idx = findPaperIndex($state, $id);
            if ($idx !== null && in_array($field, $allowed, true)) {
                $state['papers'][$idx][$field] = (string) ($payload['value'] ?? '');
            }
            break;

        case 'update_jumbo_meta':
            $field = (string) ($payload['field'] ?? '');
            if ($field === 'includeSrNo') {
                $state['includeSrNo'] = !empty($payload['value']);
            } elseif ($field === 'jumboFaculty') {
                $state['jumboFaculty'] = ($payload['value'] ?? '') === 'arts-comm' ? 'arts-comm' : 'science';
            } elseif (in_array($field, ['jumboSessionName', 'jumboDate', 'jumboTime', 'jumboSemesterLine'], true)) {
                $state[$field] = (string) ($payload['value'] ?? '');
            }
            break;

        case 'auto_assign_all':
            $preserve = !empty($payload['preserve']);
            $state['papers'] = autoAssignAllPapersAB($state['papers'], $hallsMaster, $preserve);
            $state['selectedHallFilter'] = 'all';
            $edCount = count(array_filter($state['papers'], static fn (array $p): bool => !empty($p['students'])));
            if ($state['mode'] === 'class' && $edCount > 1) {
                $state['activePaperId'] = 'all';
                $state['perspective'] = 'benches';
            }
            $roomsUsed = count(buildRoomBenchViews($state['papers'], $hallsMaster));
            $toast = 'Paired all classes on Side A & B across ' . $roomsUsed . ' rooms';
            break;

        case 'add_hall':
            $idx = getActivePaperIndex($state);
            if ($idx === null) {
                break;
            }
            $paper = &$state['papers'][$idx];
            $pickHallName = (string) $state['pickHallName'];
            $pickSide = ((string) $state['pickHallSide'] === 'B') ? 'B' : 'A';
            $cap = 40;
            foreach ($hallsMaster as $h) {
                if ($h['name'] === $pickHallName) {
                    $cap = (int) $h['capacity'];
                    break;
                }
            }
            $assigned = 0;
            foreach ($paper['assignments'] as $a) {
                $assigned += (int) $a['count'];
            }
            $remaining = count($paper['students']) - $assigned;
            $defaultCount = $remaining > 0 ? min($cap, $remaining) : $cap;
            $paper['assignments'][] = [
                'id' => 'hall-' . (int) (microtime(true) * 1000) . '-' . bin2hex(random_bytes(2)),
                'hallName' => $pickHallName,
                'side' => $pickSide,
                'count' => $defaultCount,
                'capacity' => $cap,
            ];
            unset($paper);
            break;

        case 'auto_fill_single':
            $idx = getActivePaperIndex($state);
            if ($idx === null) {
                break;
            }
            $paper = &$state['papers'][$idx];
            $assigned = 0;
            foreach ($paper['assignments'] as $a) {
                $assigned += (int) $a['count'];
            }
            $left = count($paper['students']) - $assigned;
            if ($left <= 0) {
                break;
            }
            $chosenSide = !empty($paper['assignments'])
                ? (((string) $state['pickHallSide'] === 'B') ? 'B' : 'A')
                : pickBalancedSide($state['papers'], (string) $paper['id']);
            $state['pickHallSide'] = $chosenSide;

            $usedByAny = [];
            foreach ($state['papers'] as $p) {
                foreach ($p['assignments'] ?? [] as $a) {
                    $usedByAny[$a['hallName'] . '-' . $a['side']] = true;
                }
            }

            $opp = $chosenSide === 'A' ? 'B' : 'A';
            $toAdd = [];
            foreach ($hallsMaster as $room) {
                if ($left <= 0) {
                    break;
                }
                $key = $room['name'] . '-' . $chosenSide;
                if (isset($usedByAny[$key])) {
                    continue;
                }
                $sameOnOpp = false;
                foreach ($paper['assignments'] as $a) {
                    if ($a['hallName'] === $room['name'] && $a['side'] === $opp) {
                        $sameOnOpp = true;
                        break;
                    }
                }
                if ($sameOnOpp) {
                    continue;
                }
                $take = min((int) $room['capacity'], $left);
                $toAdd[] = [
                    'id' => 'auto-' . preg_replace('/\s+/', '_', $room['name']) . '-' . (int) (microtime(true) * 1000) . '-' . count($toAdd),
                    'hallName' => $room['name'],
                    'side' => $chosenSide,
                    'count' => $take,
                    'capacity' => (int) $room['capacity'],
                ];
                $left -= $take;
            }
            if (!empty($toAdd)) {
                $paper['assignments'] = array_merge($paper['assignments'], $toAdd);
            } else {
                $toast = 'No free Side ' . $chosenSide . ' rooms left';
            }
            unset($paper);
            break;

        case 'step_assignment':
            $idx = getActivePaperIndex($state);
            $aId = (string) ($payload['id'] ?? '');
            $delta = (int) ($payload['delta'] ?? 0);
            if ($idx !== null) {
                foreach ($state['papers'][$idx]['assignments'] as &$a) {
                    if ($a['id'] === $aId) {
                        $a['count'] = max(0, (int) $a['count'] + $delta);
                        break;
                    }
                }
                unset($a);
            }
            break;

        case 'set_assignment_count':
            $idx = getActivePaperIndex($state);
            $aId = (string) ($payload['id'] ?? '');
            $count = max(0, (int) ($payload['count'] ?? 0));
            if ($idx !== null) {
                foreach ($state['papers'][$idx]['assignments'] as &$a) {
                    if ($a['id'] === $aId) {
                        $a['count'] = $count;
                        break;
                    }
                }
                unset($a);
            }
            break;

        case 'toggle_assignment_side':
            $idx = getActivePaperIndex($state);
            $aId = (string) ($payload['id'] ?? '');
            if ($idx !== null) {
                foreach ($state['papers'][$idx]['assignments'] as &$a) {
                    if ($a['id'] === $aId) {
                        $a['side'] = ($a['side'] === 'A') ? 'B' : 'A';
                        break;
                    }
                }
                unset($a);
            }
            break;

        case 'remove_assignment':
            $idx = getActivePaperIndex($state);
            $aId = (string) ($payload['id'] ?? '');
            if ($state['selectedHallFilter'] === $aId) {
                $state['selectedHallFilter'] = 'all';
            }
            if ($idx !== null) {
                $state['papers'][$idx]['assignments'] = array_values(array_filter(
                    $state['papers'][$idx]['assignments'],
                    static fn (array $a): bool => ($a['id'] ?? '') !== $aId
                ));
            }
            break;

        case 'halls_add':
            $name = trim((string) ($payload['name'] ?? ''));
            $cap = max(1, (int) ($payload['capacity'] ?? 30));
            $wing = in_array($payload['wing'] ?? '', HALL_WINGS, true) ? (string) $payload['wing'] : 'Main';
            if ($name !== '') {
                $exists = false;
                foreach ($hallsMaster as $h) {
                    if (strcasecmp($h['name'], $name) === 0) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $hallsMaster[] = ['name' => $name, 'capacity' => $cap, 'wing' => $wing];
                    saveHalls($hallsMaster);
                }
            }
            break;

        case 'halls_update':
            $i = (int) ($payload['index'] ?? -1);
            $cap = max(1, (int) ($payload['capacity'] ?? 1));
            if (isset($hallsMaster[$i])) {
                $hallsMaster[$i]['capacity'] = $cap;
                saveHalls($hallsMaster);
            }
            break;

        case 'halls_remove':
            $i = (int) ($payload['index'] ?? -1);
            if (isset($hallsMaster[$i])) {
                array_splice($hallsMaster, $i, 1);
                saveHalls($hallsMaster);
            }
            break;

        case 'halls_reset':
            $hallsMaster = defaultDeogiriHalls();
            saveHalls($hallsMaster);
            $toast = 'Reset to 39 default Deogiri rooms';
            break;

        default:
            sendUiResponse($state, $hallsMaster, 'Unknown action', false);
    }

    sendUiResponse($state, $hallsMaster, $toast, true);
} catch (Throwable $e) {
    sendUiResponse($state, $hallsMaster, $e->getMessage(), false);
}
