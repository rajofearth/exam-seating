<?php
declare(strict_types=1);

require_once __DIR__ . '/data.php';
require_once __DIR__ . '/allocator.php';

function h(string|int|float|null $val): string
{
    return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmtIn(int $num): string
{
    $str = (string) abs($num);
    if (strlen($str) > 3) {
        $last3 = substr($str, -3);
        $rest = substr($str, 0, -3);
        $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $str = $rest . ',' . $last3;
    }
    return $num < 0 ? '-' . $str : $str;
}

function iconSvg(string $name, int $size = 15, string $extraClass = ''): string
{
    $cls = $extraClass !== '' ? ' class="' . h($extraClass) . '"' : '';
    $attrs = 'width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"' . $cls . ' aria-hidden="true"';

    return match ($name) {
        'upload' => '<svg ' . $attrs . '><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>',
        'pdf' => '<svg ' . $attrs . '><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/></svg>',
        'xls' => '<svg ' . $attrs . '><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M8 13l4 4"/><path d="M12 13l-4 4"/></svg>',
        'printer' => '<svg ' . $attrs . '><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>',
        'buildings' => '<svg ' . $attrs . '><rect x="4" y="2" width="16" height="20" rx="1"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01M16 6h.01M12 6h.01M8 10h.01M16 10h.01M12 10h.01M8 14h.01M16 14h.01M12 14h.01"/></svg>',
        'shuffle' => '<svg ' . $attrs . '><polyline points="16 3 21 3 21 8"/><line x1="4" y1="20" x2="21" y2="3"/><polyline points="21 16 21 21 16 21"/><line x1="15" y1="15" x2="21" y2="21"/><line x1="4" y1="4" x2="9" y2="9"/></svg>',
        'trash' => '<svg ' . $attrs . '><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>',
        'plus' => '<svg ' . $attrs . '><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>',
        'minus' => '<svg ' . $attrs . '><line x1="5" y1="12" x2="19" y2="12"/></svg>',
        'x' => '<svg ' . $attrs . '><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
        'reset' => '<svg ' . $attrs . '><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>',
        default => '',
    };
}

/**
 * Formats room dropdown option showing live A/B occupancy.
 *
 * @param array{name:string, capacity:int, wing:string} $room
 * @param array<string, array{A:array<int, array<string, mixed>>, B:array<int, array<string, mixed>>}> $occupancyMap
 */
function formatRoomOptionLabel(array $room, array $occupancyMap): string
{
    $occ = $occupancyMap[$room['name']] ?? null;
    if ($occ === null || (empty($occ['A']) && empty($occ['B']))) {
        return $room['name'] . ' (cap ' . $room['capacity'] . ')';
    }
    $shortClass = static function (string $name): string {
        $trimmed = trim((string) preg_replace('/^B\.Sc\.\s+/i', '', $name));
        return $trimmed !== '' ? $trimmed : $name;
    };
    $aText = !empty($occ['A'])
        ? 'A: ' . implode('+', array_map(static fn (array $x): string => $shortClass((string) $x['className']), $occ['A']))
        : 'A: free';
    $bText = !empty($occ['B'])
        ? 'B: ' . implode('+', array_map(static fn (array $x): string => $shortClass((string) $x['className']), $occ['B']))
        : 'B: free';
    return $room['name'] . ' (' . $room['capacity'] . ') - ' . $aText . ', ' . $bText;
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $ctx
 */
function renderHeaderHtml(array $state, array $ctx): string
{
    $mode = (string) $state['mode'];
    $perspective = (string) $state['perspective'];
    $hallsCount = count($ctx['hallsMaster']);
    $hasPapers = !empty($ctx['papers']);
    $exportDisabled = $mode === 'class' ? !$ctx['canExportClass'] : !$hasPapers;

    if ($mode === 'class') {
        $exportLabel = $perspective === 'benches'
            ? 'Export A/B Chart'
            : ($ctx['isAllSelected'] ? 'Export All Excel' : 'Export Excel');
        $exportKind = $perspective === 'benches'
            ? 'benches'
            : ($ctx['isAllSelected'] ? 'all-classes' : 'class');
    } elseif ($mode === 'jumbo') {
        $exportLabel = 'Export Jumbo';
        $exportKind = 'jumbo';
    } else {
        $exportLabel = 'Export Report';
        $exportKind = 'daily';
    }

    $tabs = [
        'class' => '1. Class & rooms',
        'jumbo' => '2. Jumbo plan',
        'daily' => '3. Daily report',
    ];

    ob_start();
    ?>
    <header class="topbar no-print" id="app-header">
        <div class="topbar-left">
            <div class="brand">
                <span class="brand-dot"></span>
                <span class="brand-title">Deogiri Exam Seating</span>
            </div>
            <nav class="mode-nav" aria-label="Sheet mode">
                <?php foreach ($tabs as $id => $label): ?>
                    <button
                        type="button"
                        class="nav-tab<?= $mode === $id ? ' is-active' : '' ?>"
                        data-action="set_mode"
                        data-mode="<?= h($id) ?>"
                    ><?= h($label) ?></button>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="topbar-right">
            <span class="status-msg" id="status-msg"></span>
            <button
                type="button"
                class="btn btn-secondary"
                data-action="toggle_hall_modal"
                data-open="1"
            ><?= iconSvg('buildings', 15) ?>Rooms (<?= $hallsCount ?>)</button>
            <button
                type="button"
                class="btn btn-secondary"
                data-action="print"
                <?= !$hasPapers ? 'disabled' : '' ?>
            ><?= iconSvg('printer', 15) ?>Print</button>
            <button
                type="button"
                class="btn btn-primary btn-export"
                data-action="export"
                data-kind="<?= h($exportKind) ?>"
                <?= $exportDisabled ? 'disabled' : '' ?>
            ><?= iconSvg('xls', 15) ?><span class="export-label"><?= h($exportLabel) ?></span></button>
        </div>
    </header>
    <?php
    return (string) ob_get_clean();
}

/**
 * @param array<string, mixed> $state
 * @param array<string, mixed> $ctx
 */
function renderRailHtml(array $state, array $ctx): string
{
    $mode = (string) $state['mode'];
    $papers = $ctx['papers'];
    $editablePapers = $ctx['editablePapers'];
    $isAllSelected = (bool) $ctx['isAllSelected'];
    $activePaper = $ctx['activePaper'];
    $roomBenchViews = $ctx['roomBenchViews'];
    $occupancyMap = $ctx['occupancyMap'];
    $hallsMaster = $ctx['hallsMaster'];
    $pendingPapersCount = (int) $ctx['pendingPapersCount'];
    $totalStudentsAll = (int) $ctx['totalStudentsAll'];
    $totalSeatedAll = (int) $ctx['totalSeatedAll'];
    $assignedSum = (int) $ctx['assignedSum'];
    $remainingCount = (int) $ctx['remainingCount'];
    $selectedHallFilter = (string) $state['selectedHallFilter'];
    $perspective = (string) $state['perspective'];
    $pickHallName = (string) $state['pickHallName'];
    $pickHallSide = (string) $state['pickHallSide'];
    $editingMeta = (bool) $state['editingMeta'];

    ob_start();
    if ($mode === 'class'): ?>
        <!-- STEP 1: CLASS PDFs -->
        <section class="rail-section">
            <div class="section-head">
                <span class="section-title">1. Class PDFs</span>
                <?php if (count($editablePapers) > 0): ?>
                    <button type="button" class="link-muted" data-action="clear_all">Clear all</button>
                <?php endif; ?>
            </div>

            <button type="button" class="btn btn-surface btn-block" data-trigger-upload="pdf-upload-input">
                <?= iconSvg('upload', 15) ?>Upload class PDF(s)
            </button>

            <?php if (count($editablePapers) > 0): ?>
                <div class="paper-list">
                    <?php if (count($editablePapers) > 1): ?>
                        <button
                            type="button"
                            class="paper-item paper-item-all<?= $isAllSelected ? ' is-selected' : '' ?>"
                            data-action="select_paper"
                            data-id="all"
                        >
                            <div>
                                <div class="paper-all-title">All classes (<?= count($editablePapers) ?>)</div>
                                <div class="paper-sub tabular"><?= $totalSeatedAll ?>/<?= $totalStudentsAll ?> seated across <?= count($roomBenchViews) ?> rooms</div>
                            </div>
                        </button>
                    <?php endif; ?>

                    <?php foreach ($editablePapers as $p):
                        $on = !$isAllSelected && $activePaper !== null && $activePaper['id'] === $p['id'];
                        $seated = 0;
                        $sideSet = [];
                        foreach ($p['assignments'] ?? [] as $a) {
                            $seated += (int) ($a['count'] ?? 0);
                            $sideSet[(string) $a['side']] = true;
                        }
                        $sides = implode('/', array_keys($sideSet));
                    ?>
                        <div
                            class="paper-item<?= $on ? ' is-selected' : '' ?>"
                            data-action="select_paper"
                            data-id="<?= h($p['id']) ?>"
                        >
                            <div class="paper-item-main">
                                <?= iconSvg('pdf', 15, 'icon-accent') ?>
                                <div class="paper-text">
                                    <div class="paper-name"><?= h($p['className']) ?></div>
                                    <div class="paper-sub tabular">
                                        <?= $seated ?>/<?= count($p['students']) ?> seated<?= $sides !== '' ? ' (Side ' . h($sides) . ')' : ' (unassigned)' ?>
                                    </div>
                                </div>
                            </div>
                            <button
                                type="button"
                                class="icon-btn"
                                aria-label="Remove <?= h($p['className']) ?>"
                                data-action="delete_paper"
                                data-id="<?= h($p['id']) ?>"
                            ><?= iconSvg('trash', 14) ?></button>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($activePaper !== null && !empty($activePaper['students'])): ?>
                <div class="meta-toggle-row">
                    <span class="meta-code"><?= h($activePaper['courseCode']) ?></span>
                    <button type="button" class="link-accent" data-action="toggle_meta">
                        <?= $editingMeta ? 'Hide header fields' : 'Edit sheet header' ?>
                    </button>
                </div>
            <?php endif; ?>

            <?php if ($editingMeta && $activePaper !== null): ?>
                <div class="meta-box">
                    <div class="field">
                        <label>Class</label>
                        <input type="text" data-paper-meta="className" data-id="<?= h($activePaper['id']) ?>" value="<?= h($activePaper['className']) ?>">
                    </div>
                    <div class="field-grid-2">
                        <div class="field">
                            <label>Course code</label>
                            <input type="text" data-paper-meta="courseCode" data-id="<?= h($activePaper['id']) ?>" value="<?= h($activePaper['courseCode']) ?>">
                        </div>
                        <div class="field">
                            <label>Date</label>
                            <input type="text" data-paper-meta="date" data-id="<?= h($activePaper['id']) ?>" value="<?= h($activePaper['date']) ?>">
                        </div>
                    </div>
                    <div class="field">
                        <label>Course name</label>
                        <input type="text" data-paper-meta="courseName" data-id="<?= h($activePaper['id']) ?>" value="<?= h($activePaper['courseName']) ?>">
                    </div>
                    <div class="field">
                        <label>Semester heading</label>
                        <input type="text" data-paper-meta="semesterLine" data-id="<?= h($activePaper['id']) ?>" value="<?= h($activePaper['semesterLine']) ?>">
                    </div>
                    <div class="field">
                        <label>Time</label>
                        <input type="text" data-paper-meta="time" data-id="<?= h($activePaper['id']) ?>" value="<?= h($activePaper['time']) ?>">
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <!-- STEP 2: ASSIGN HALLS (A & B) -->
        <section class="rail-section rail-section-grow">
            <div class="section-head">
                <span class="section-title">2. Assign halls (A &amp; B)</span>
                <?php if (count($editablePapers) > 0):
                    if ($isAllSelected) {
                        $ok = ($pendingPapersCount === 0);
                        $badgeText = $ok ? count($roomBenchViews) . ' rooms paired' : ($totalStudentsAll - $totalSeatedAll) . ' left';
                    } elseif ($activePaper !== null) {
                        $ok = ($remainingCount === 0);
                        $badgeText = $ok
                            ? $assignedSum . '/' . count($activePaper['students']) . ' seated'
                            : ($remainingCount > 0 ? $remainingCount . ' left' : abs($remainingCount) . ' over');
                    } else {
                        $ok = true;
                        $badgeText = '';
                    }
                ?>
                    <span class="section-badge tabular<?= !$ok ? ' is-warn' : '' ?>"><?= h($badgeText) ?></span>
                <?php endif; ?>
            </div>

            <?php if (count($editablePapers) > 0): ?>
                <button
                    type="button"
                    class="btn <?= $pendingPapersCount > 0 ? 'btn-primary' : 'btn-surface' ?> btn-block mb-3"
                    data-action="auto_assign_all"
                    data-preserve="0"
                >
                    <?= iconSvg('shuffle', 15) ?>
                    <?= $pendingPapersCount > 0
                        ? 'Auto-assign all ' . count($editablePapers) . ' classes (A & B)'
                        : 'Re-balance A & B rooms' ?>
                </button>
            <?php endif; ?>

            <?php if ($isAllSelected): ?>
                <div class="assign-list">
                    <?php if (empty($roomBenchViews)): ?>
                        <div class="hint-box">
                            Click Auto-assign above to pair different departments onto Side A and Side B of each room automatically.
                        </div>
                    <?php else: ?>
                        <?php foreach ($roomBenchViews as $room):
                            $focused = ($perspective === 'benches' && $selectedHallFilter === $room['hallName']);
                            $aLabel = !empty($room['sideADepts'])
                                ? implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $room['sideADepts']))
                                : 'Empty';
                            $bLabel = !empty($room['sideBDepts'])
                                ? implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $room['sideBDepts']))
                                : 'Empty';
                        ?>
                            <div
                                class="room-summary-item<?= $focused ? ' is-selected' : '' ?>"
                                data-action="focus_room"
                                data-hall="<?= h($focused ? 'all' : $room['hallName']) ?>"
                            >
                                <div class="room-summary-top">
                                    <span class="room-name">Hall <?= h($room['hallName']) ?></span>
                                    <span class="paper-sub tabular"><?= (int) $room['totalStudents'] ?> students (cap <?= (int) $room['capacity'] ?>/side)</span>
                                </div>
                                <div class="room-side-line"><strong>A:</strong> <?= h($aLabel) ?></div>
                                <div class="room-side-line"><strong>B:</strong> <?= h($bLabel) ?></div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="add-hall-bar">
                    <select class="select-hall" aria-label="Select hall" data-action="set_pick_hall">
                        <?php foreach ($hallsMaster as $hall): ?>
                            <option value="<?= h($hall['name']) ?>"<?= $hall['name'] === $pickHallName ? ' selected' : '' ?>>
                                <?= h(formatRoomOptionLabel($hall, $occupancyMap)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="side-toggle">
                        <button type="button" class="side-btn<?= $pickHallSide === 'A' ? ' is-active' : '' ?>" data-action="set_pick_side" data-side="A" title="Seat on Side A">A</button>
                        <button type="button" class="side-btn<?= $pickHallSide === 'B' ? ' is-active' : '' ?>" data-action="set_pick_side" data-side="B" title="Seat on Side B">B</button>
                    </div>
                    <button
                        type="button"
                        class="btn btn-primary btn-sm"
                        data-action="add_hall"
                        <?= ($activePaper === null || empty($activePaper['students'])) ? 'disabled' : '' ?>
                    ><?= iconSvg('plus', 13) ?>Add</button>
                </div>

                <?php if ($remainingCount > 0 && $activePaper !== null && !empty($activePaper['students'])): ?>
                    <button type="button" class="btn btn-soft btn-block mb-3" data-action="auto_fill_single">
                        Auto-fill this class (<?= $remainingCount ?>) on Side <?= h($pickHallSide) ?>
                    </button>
                <?php endif; ?>

                <div class="assign-list">
                    <?php if ($activePaper !== null):
                        foreach ($activePaper['assignments'] ?? [] as $a):
                            $over = ((int) $a['count'] > (int) $a['capacity']);
                            $focused = ($selectedHallFilter === $a['id']);
                            $otherSide = $a['side'] === 'A' ? 'B' : 'A';
                            $oppDepts = $occupancyMap[$a['hallName']][$otherSide] ?? [];
                            $oppText = !empty($oppDepts)
                                ? 'Side ' . $otherSide . ': ' . implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $oppDepts))
                                : 'Side ' . $otherSide . ': empty';
                    ?>
                        <div
                            class="assign-item<?= $over ? ' is-warn' : ($focused ? ' is-selected' : '') ?>"
                            data-action="focus_assignment"
                            data-id="<?= h($focused ? 'all' : $a['id']) ?>"
                        >
                            <div class="assign-info">
                                <div class="assign-top">
                                    <span class="room-name"><?= h($a['hallName']) ?></span>
                                    <button
                                        type="button"
                                        class="side-chip"
                                        data-action="toggle_assignment_side"
                                        data-id="<?= h($a['id']) ?>"
                                        title="Click to switch between Side A and Side B"
                                    >Side <?= h($a['side']) ?></button>
                                    <span class="assign-cap tabular<?= $over ? ' is-warn' : '' ?>">/ <?= (int) $a['capacity'] ?></span>
                                </div>
                                <div class="assign-opp"><?= h($oppText) ?></div>
                            </div>

                            <div class="assign-controls">
                                <div class="stepper">
                                    <button type="button" class="step-btn" aria-label="Decrease count" data-action="step_assignment" data-id="<?= h($a['id']) ?>" data-delta="-1"><?= iconSvg('minus', 11) ?></button>
                                    <input type="number" min="0" max="300" class="step-input tabular" value="<?= (int) $a['count'] ?>" data-action="set_assignment_count" data-id="<?= h($a['id']) ?>">
                                    <button type="button" class="step-btn" aria-label="Increase count" data-action="step_assignment" data-id="<?= h($a['id']) ?>" data-delta="1"><?= iconSvg('plus', 11) ?></button>
                                </div>
                                <button type="button" class="icon-btn" aria-label="Remove <?= h($a['hallName']) ?>" data-action="remove_assignment" data-id="<?= h($a['id']) ?>"><?= iconSvg('trash', 14) ?></button>
                            </div>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <!-- JUMBO / DAILY REPORT RAIL -->
        <section class="rail-section">
            <div class="section-head">
                <span class="section-title">1. Classes in this session</span>
                <span class="section-badge tabular"><?= fmtIn((int) $ctx['jumboSelectedCount']) ?> students</span>
            </div>

            <button type="button" class="btn btn-surface btn-block mb-2" data-trigger-upload="jumbo-upload-input">
                <?= iconSvg('upload', 15) ?>Add class Excel or PDF
            </button>

            <?php if ($pendingPapersCount > 0): ?>
                <button
                    type="button"
                    class="btn btn-warn btn-block mb-3"
                    data-action="auto_assign_all"
                    data-preserve="1"
                >
                    <?= iconSvg('shuffle', 14) ?>
                    Auto-assign A &amp; B halls for <?= $pendingPapersCount ?> pending <?= $pendingPapersCount === 1 ? 'class' : 'classes' ?>
                </button>
            <?php endif; ?>

            <?php if (empty($papers)): ?>
                <p class="empty-hint">No classes added yet. Upload class PDFs in Step 1 or drop finished Excel files here.</p>
            <?php else: ?>
                <div class="jumbo-list">
                    <?php foreach ($papers as $p):
                        $hasStudents = !empty($p['students']);
                        $assigned = 0;
                        foreach ($p['assignments'] ?? [] as $a) {
                            $assigned += (int) ($a['count'] ?? 0);
                        }
                        $isUnassigned = ($hasStudents && $assigned === 0);
                    ?>
                        <div class="jumbo-item">
                            <label class="jumbo-check">
                                <input
                                    type="checkbox"
                                    <?= !empty($p['includedInJumbo']) ? 'checked' : '' ?>
                                    data-action="toggle_jumbo_include"
                                    data-id="<?= h($p['id']) ?>"
                                >
                                <span class="jumbo-name"><?= h($p['className']) ?></span>
                            </label>
                            <?php if ($isUnassigned): ?>
                                <button
                                    type="button"
                                    class="link-warn"
                                    data-action="jump_to_class"
                                    data-id="<?= h($p['id']) ?>"
                                >No halls</button>
                            <?php else: ?>
                                <span class="jumbo-count tabular"><?= getPaperStrength($p) ?></span>
                            <?php endif; ?>
                            <button
                                type="button"
                                class="icon-btn"
                                aria-label="Remove <?= h($p['className']) ?>"
                                data-action="delete_paper"
                                data-id="<?= h($p['id']) ?>"
                            ><?= iconSvg('trash', 13) ?></button>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="rail-section rail-meta">
            <span class="section-title block mb-3">2. Sheet header</span>

            <label class="check-row">
                <input
                    type="checkbox"
                    <?= !empty($state['includeSrNo']) ? 'checked' : '' ?>
                    data-jumbo-meta="includeSrNo"
                >
                <span>Add Sr. No. column (starts from 1)</span>
            </label>

            <div class="field">
                <label>Faculty group</label>
                <select data-jumbo-meta="jumboFaculty">
                    <option value="science"<?= ($state['jumboFaculty'] ?? 'science') === 'science' ? ' selected' : '' ?>>Science &amp; B.Voc. (Science)</option>
                    <option value="arts-comm"<?= ($state['jumboFaculty'] ?? 'science') === 'arts-comm' ? ' selected' : '' ?>>Arts &amp; Commerce</option>
                </select>
            </div>

            <div class="field">
                <label>Semester line</label>
                <input type="text" data-jumbo-meta="jumboSemesterLine" value="<?= h($state['jumboSemesterLine']) ?>">
            </div>

            <div class="field-grid-2">
                <div class="field">
                    <label>Session</label>
                    <select data-jumbo-meta="jumboSessionName">
                        <option value="Morning Session"<?= ($state['jumboSessionName'] ?? '') === 'Morning Session' ? ' selected' : '' ?>>Morning Session</option>
                        <option value="Afternoon Session"<?= ($state['jumboSessionName'] ?? '') === 'Afternoon Session' ? ' selected' : '' ?>>Afternoon Session</option>
                    </select>
                </div>
                <div class="field">
                    <label>Date</label>
                    <input type="text" data-jumbo-meta="jumboDate" value="<?= h($state['jumboDate']) ?>">
                </div>
            </div>

            <div class="field">
                <label>Time</label>
                <input type="text" data-jumbo-meta="jumboTime" value="<?= h($state['jumboTime']) ?>">
            </div>
        </section>
    <?php endif;
    return (string) ob_get_clean();
}

/**
 * Renders a single class's official Times New Roman attendance sheet.
 *
 * @param array<string, mixed> $paper
 */
function renderClassSheetHtml(array $paper, string $selectedHallId = 'all'): string
{
    $allSlices = computeHallSlices($paper);
    $visibleSlices = $selectedHallId === 'all'
        ? $allSlices
        : array_values(array_filter($allSlices, static fn (array $s): bool => ($s['assignment']['id'] ?? '') === $selectedHallId));

    ob_start();
    if (empty($paper['students'])): ?>
        <div class="sheet sheet-times sheet-empty">
            Upload a student attendance PDF to preview the formatted Excel sheet here.
        </div>
    <?php elseif (empty($allSlices)): ?>
        <div class="sheet sheet-times print-only-sheet">
            <div class="sheet-head-times">
                <div class="t-13 t-bold">Marathwada Shikshan Prasarak Mandal's</div>
                <div class="t-14 t-bold">DEOGIRI COLLEGE</div>
                <div class="t-13">Paper Wise Attendance Sheet <?= h($paper['className']) ?> (<?= count($paper['students']) ?> students)</div>
                <div class="sheet-meta-row t-12">
                    <span>Date: <?= h($paper['date']) ?></span>
                    <span>Time: <?= h($paper['time']) ?></span>
                    <span>Course Code: <?= h($paper['courseCode']) ?></span>
                </div>
                <div class="t-left t-12">Course Name: <?= h($paper['courseName']) ?></div>
            </div>
            <table class="excel-grid t-115">
                <colgroup>
                    <col style="width:7%"><col style="width:17%"><col style="width:44%"><col style="width:20%"><col style="width:12%">
                </colgroup>
                <thead>
                    <tr>
                        <th class="t-center">SR</th>
                        <th class="t-center">PRN</th>
                        <th class="t-left">STUDENT NAME</th>
                        <th class="t-center">SEAT NO.</th>
                        <th class="t-center">DESK NO.</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($paper['students'] as $idx => $st): ?>
                        <tr>
                            <td class="t-center tabular"><?= $idx + 1 ?></td>
                            <td class="t-center tabular"><?= h($st['prn']) ?></td>
                            <td class="t-left t-wrap"><?= h($st['name']) ?></td>
                            <td class="t-center tabular"><?= h($st['seatNo']) ?></td>
                            <td class="t-center"></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="sheet sheet-times print-only-sheet">
            <?php foreach ($visibleSlices as $blockIdx => $slice): ?>
                <div class="<?= $blockIdx > 0 ? 'sheet-block-break excel-page-break' : '' ?>">
                    <div class="hall-corner">Hall No. <?= h($slice['label']) ?></div>
                    <div class="sheet-head-times">
                        <div class="t-12 t-bold">M.S.P. Mandal's</div>
                        <div class="t-135 t-bold">Deogiri College, Chhatrapati Sambhajinagar</div>
                        <div class="t-12 t-bold"><?= h($paper['examTitle']) ?></div>
                        <div class="t-115 t-bold"><?= h($paper['facultyLines'][0] ?? '') ?></div>
                        <div class="t-115 t-bold"><?= h($paper['facultyLines'][1] ?? '') ?></div>
                        <div class="t-12 t-bold"><?= h($paper['semesterLine']) ?></div>
                        <div class="sheet-meta-row t-115 t-bold pad-x">
                            <span><?= h($paper['sessionName']) ?></span>
                            <span>Date : <?= h($paper['date']) ?></span>
                            <span>Time : <?= h($paper['time']) ?></span>
                        </div>
                        <div class="t-115 t-bold">
                            Class: <?= h(strtoupper((string) $paper['className'])) ?>
                            <span class="spacer-sm"></span>
                            Course Code: <?= h($paper['courseCode']) ?>
                            <span class="spacer-sm"></span>
                            Course Name: <?= h(strtoupper((string) $paper['courseName'])) ?>
                        </div>
                    </div>
                    <table class="excel-grid t-115">
                        <colgroup>
                            <col style="width:7%"><col style="width:17%"><col style="width:44%"><col style="width:20%"><col style="width:12%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th class="t-center">SR</th>
                                <th class="t-center">PRN</th>
                                <th class="t-left">STUDENT NAME</th>
                                <th class="t-center">SEAT NO.</th>
                                <th class="t-center">DESK NO.</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($slice['students'])): ?>
                                <tr><td colspan="5" class="t-center t-muted">0 students assigned to <?= h($slice['label']) ?></td></tr>
                            <?php else: foreach ($slice['students'] as $idx => $st): ?>
                                <tr>
                                    <td class="t-center tabular"><?= $idx + 1 ?></td>
                                    <td class="t-center tabular"><?= h($st['prn']) ?></td>
                                    <td class="t-left t-wrap"><?= h($st['name']) ?></td>
                                    <td class="t-center tabular"><?= h($st['seatNo']) ?></td>
                                    <td class="t-center tabular"><?= h($slice['deskPrefix'] . ($idx + 1)) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif;
    return (string) ob_get_clean();
}

/**
 * Renders physical Room A & B bench chart.
 *
 * @param array<int, array<string, mixed>> $rooms
 */
function renderRoomPairingHtml(array $rooms, string $selectedRoomName, string $sessionName, string $date, string $time): string
{
    $visible = $selectedRoomName === 'all'
        ? $rooms
        : array_values(array_filter($rooms, static fn (array $r): bool => $r['hallName'] === $selectedRoomName));

    ob_start();
    if (empty($visible)): ?>
        <div class="sheet sheet-times sheet-empty">
            Click Auto-assign all (A &amp; B) on the left to pair departments side-by-side in each hall.
        </div>
    <?php else: ?>
        <div class="sheet sheet-times print-only-sheet">
            <?php foreach ($visible as $rIdx => $room):
                $sideALabel = !empty($room['sideADepts'])
                    ? implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $room['sideADepts']))
                    : 'Empty';
                $sideBLabel = !empty($room['sideBDepts'])
                    ? implode(', ', array_map(static fn (array $d): string => $d['className'] . ' (' . $d['count'] . ')', $room['sideBDepts']))
                    : 'Empty';
            ?>
                <div class="<?= $rIdx > 0 ? 'sheet-block-break excel-page-break' : '' ?>">
                    <div class="room-sheet-top">
                        <div class="t-12 t-bold">Total: <?= (int) $room['totalStudents'] ?> students (Cap <?= (int) $room['capacity'] ?>/side)</div>
                        <div class="hall-corner no-mb">Hall No. <?= h($room['hallName']) ?></div>
                    </div>
                    <div class="sheet-head-times">
                        <div class="t-12 t-bold">M.S.P. Mandal's</div>
                        <div class="t-135 t-bold">Deogiri College, Chhatrapati Sambhajinagar</div>
                        <div class="t-12 t-bold">Hall Bench Seating Chart (Side A &amp; Side B)</div>
                        <div class="sheet-meta-row t-115 t-bold pad-x">
                            <span><?= h($sessionName) ?></span>
                            <span>Date : <?= h($date) ?></span>
                            <span>Time : <?= h($time) ?></span>
                        </div>
                    </div>
                    <table class="excel-grid t-11">
                        <colgroup>
                            <col style="width:6%">
                            <col style="width:7%"><col style="width:16%"><col style="width:24%">
                            <col style="width:7%"><col style="width:16%"><col style="width:24%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th rowspan="2" class="t-center">Bench</th>
                                <th colspan="3" class="t-center th-side-a">Side A: <?= h($sideALabel) ?></th>
                                <th colspan="3" class="t-center th-side-b">Side B: <?= h($sideBLabel) ?></th>
                            </tr>
                            <tr>
                                <th class="t-center">Desk</th>
                                <th class="t-center">Seat No.</th>
                                <th class="t-left">Student Name</th>
                                <th class="t-center">Desk</th>
                                <th class="t-center">Seat No.</th>
                                <th class="t-left">Student Name</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php for ($idx = 0; $idx < (int) $room['totalBenches']; $idx++):
                                $a = $room['sideASeats'][$idx] ?? null;
                                $b = $room['sideBSeats'][$idx] ?? null;
                            ?>
                                <tr>
                                    <td class="t-center t-bold tabular"><?= $idx + 1 ?></td>
                                    <td class="t-center t-bold tabular"><?= $a ? h($a['deskNo']) : '—' ?></td>
                                    <td class="t-center tabular"><?= $a ? h($a['student']['seatNo']) : '—' ?></td>
                                    <td class="t-left t-wrap"><?= $a ? h($a['student']['name']) : '' ?></td>
                                    <td class="t-center t-bold tabular"><?= $b ? h($b['deskNo']) : '—' ?></td>
                                    <td class="t-center tabular"><?= $b ? h($b['student']['seatNo']) : '—' ?></td>
                                    <td class="t-left t-wrap"><?= $b ? h($b['student']['name']) : '' ?></td>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif;
    return (string) ob_get_clean();
}

/**
 * Renders Jumbo Seating Plan OR Daily Report sheet.
 *
 * @param array<int, array<string, mixed>> $papers
 * @param array{0:string,1:string} $facultyLines
 */
function renderJumboSheetHtml(
    array $papers,
    string $mode,
    bool $includeSrNo,
    string $sessionName,
    string $date,
    string $time,
    string $semesterLine,
    array $facultyLines
): string {
    $isDaily = ($mode === 'daily-report');
    $activeEntries = [];
    $totalStrength = 0;
    $totalAssigned = 0;

    foreach ($papers as $paper) {
        if (empty($paper['includedInJumbo'])) {
            continue;
        }
        $rows = getPaperSummaryRows($paper);
        if (empty($rows)) {
            continue;
        }
        $strength = getPaperStrength($paper);
        $activeEntries[] = [
            'paper' => $paper,
            'strength' => $strength,
            'rows' => $rows,
        ];
        $totalStrength += $strength;
        foreach ($rows as $r) {
            $totalAssigned += (int) $r['count'];
        }
    }

    if ($isDaily) {
        $cols = $includeSrNo ? [6, 20, 36, 11, 16, 11] : [21, 40, 11, 17, 11];
    } else {
        $cols = $includeSrNo ? [5, 17, 26, 9, 15, 15, 13] : [18, 29, 9, 15.5, 15.5, 13];
    }
    $colSpanEmpty = ($isDaily ? 5 : 6) + ($includeSrNo ? 1 : 0);

    ob_start();
    ?>
    <div class="sheet sheet-calibri print-only-sheet">
        <div class="jumbo-box">
            <div class="jumbo-head">
                <div class="t-125">M.S.P. Mandal's</div>
                <div class="t-145 t-bold">Deogiri College, Chhatrapati Sambhajinagar</div>
                <div class="t-13 t-bold">Theory End Semester Examination (UG) OCT. / NOV. 2026</div>
                <div class="t-13 t-bold">SEATING ARRANGEMENT</div>
                <div class="t-12 t-bold pad-x-sm"><?= h($facultyLines[0]) ?></div>
                <div class="t-12 t-bold pad-x-sm"><?= h($facultyLines[1]) ?></div>
                <div class="t-14 t-bold my-xs"><?= h($semesterLine) ?></div>
                <div class="jumbo-session-bar">
                    <span><?= h($sessionName) ?></span>
                    <span>Date : <?= h($date) ?></span>
                    <span>Time : <?= h($time) ?></span>
                </div>
            </div>

            <table class="excel-grid t-115">
                <colgroup>
                    <?php foreach ($cols as $w): ?>
                        <col style="width:<?= $w ?>%">
                    <?php endforeach; ?>
                </colgroup>
                <thead>
                    <?php if ($isDaily): ?>
                        <tr>
                            <?php if ($includeSrNo): ?><th class="t-center th-pad">Sr.</th><?php endif; ?>
                            <th class="t-center th-pad">Class</th>
                            <th class="t-center th-pad">Course Code and Course Name</th>
                            <th class="t-center th-pad">Strength</th>
                            <th class="t-center th-pad">Hall</th>
                            <th class="t-center th-pad">Capacity</th>
                        </tr>
                    <?php else: ?>
                        <tr>
                            <?php if ($includeSrNo): ?><th rowspan="2" class="t-center">Sr.</th><?php endif; ?>
                            <th rowspan="2" class="t-center">Class</th>
                            <th rowspan="2" class="t-center">Course Code and Course Name</th>
                            <th rowspan="2" class="t-center">Strength</th>
                            <th colspan="2" class="t-center">Seat Numbers</th>
                            <th rowspan="2" class="t-center">Hall</th>
                        </tr>
                        <tr>
                            <th class="t-center">From</th>
                            <th class="t-center">To</th>
                        </tr>
                    <?php endif; ?>
                </thead>
                <tbody>
                    <?php if (empty($activeEntries)): ?>
                        <tr>
                            <td colspan="<?= $colSpanEmpty ?>" class="t-center t-empty-row">
                                No classes with assigned halls yet. Assign halls in Step 1 or add class Excel files on the left.
                            </td>
                        </tr>
                    <?php else:
                        foreach ($activeEntries as $entryIdx => $entry):
                            $paper = $entry['paper'];
                            $rows = $entry['rows'];
                            $rowCount = count($rows);
                            foreach ($rows as $rowIdx => $row):
                                $isUnassigned = ($row['hall'] === 'Unassigned');
                    ?>
                        <tr>
                            <?php if ($rowIdx === 0): ?>
                                <?php if ($includeSrNo): ?>
                                    <td rowspan="<?= $rowCount ?>" class="t-center tabular"><?= $entryIdx + 1 ?></td>
                                <?php endif; ?>
                                <td rowspan="<?= $rowCount ?>" class="t-center t-bold t-wrap"><?= h($paper['className']) ?></td>
                                <td rowspan="<?= $rowCount ?>" class="t-center t-wrap"><?= h($paper['courseCode'] . ' ' . $paper['courseName']) ?></td>
                                <td rowspan="<?= $rowCount ?>" class="t-center t-bold tabular"><?= (int) $entry['strength'] ?></td>
                            <?php endif; ?>

                            <?php if ($isDaily): ?>
                                <td class="t-center tabular t-nowrap<?= $isUnassigned ? ' cell-unassigned' : '' ?>"><?= h($row['hall']) ?></td>
                                <td class="t-center tabular"><?= (int) $row['count'] ?></td>
                            <?php else: ?>
                                <td class="t-center tabular t-nowrap t-11"><?= h($row['fromSeat']) ?></td>
                                <td class="t-center tabular t-nowrap t-11"><?= h($row['toSeat']) ?></td>
                                <td class="t-center tabular t-nowrap<?= $isUnassigned ? ' cell-unassigned' : '' ?>"><?= h($row['hall']) ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endforeach; endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <?php if ($includeSrNo): ?><td></td><?php endif; ?>
                        <td></td>
                        <td class="t-center t-bold t-13 tfoot-pad">TOTAL</td>
                        <td class="t-center t-bold t-13 tabular tfoot-pad"><?= $totalStrength ?></td>
                        <?php if ($isDaily): ?>
                            <td></td>
                            <td class="t-center t-bold t-13 tabular tfoot-pad"><?= $totalAssigned ?></td>
                        <?php else: ?>
                            <td></td>
                            <td></td>
                            <td></td>
                        <?php endif; ?>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
}

/**
 * Renders the right-hand main viewport (sub-toolbar + sheet preview).
 *
 * @param array<string, mixed> $state
 * @param array<string, mixed> $ctx
 */
function renderViewportHtml(array $state, array $ctx): string
{
    $mode = (string) $state['mode'];
    $editablePapers = $ctx['editablePapers'];
    $perspective = (string) $state['perspective'];
    $selectedHallFilter = (string) $state['selectedHallFilter'];
    $roomBenchViews = $ctx['roomBenchViews'];
    $activePaper = $ctx['activePaper'];
    $isAllSelected = (bool) $ctx['isAllSelected'];

    ob_start();
    if ($mode === 'class' && count($editablePapers) > 0): ?>
        <div class="subbar no-print">
            <div class="segmented">
                <button
                    type="button"
                    class="seg-btn<?= $perspective === 'benches' ? ' is-active' : '' ?>"
                    data-action="set_perspective"
                    data-perspective="benches"
                >Room A/B benches (<?= count($roomBenchViews) ?>)</button>
                <button
                    type="button"
                    class="seg-btn<?= $perspective === 'attendance' ? ' is-active' : '' ?>"
                    data-action="set_perspective"
                    data-perspective="attendance"
                >Attendance sheets</button>
            </div>

            <div class="filter-pills">
                <?php if ($perspective === 'benches' && !empty($roomBenchViews)): ?>
                    <button
                        type="button"
                        class="pill<?= $selectedHallFilter === 'all' ? ' is-active' : '' ?>"
                        data-action="set_hall_filter"
                        data-filter="all"
                    >All rooms</button>
                    <?php foreach ($roomBenchViews as $r): ?>
                        <button
                            type="button"
                            class="pill tabular<?= $selectedHallFilter === $r['hallName'] ? ' is-active' : '' ?>"
                            data-action="set_hall_filter"
                            data-filter="<?= h($r['hallName']) ?>"
                        ><?= h($r['hallName']) ?> (<?= (int) $r['totalStudents'] ?>)</button>
                    <?php endforeach; ?>
                <?php elseif ($perspective === 'attendance' && $activePaper !== null && !empty($activePaper['assignments'])): ?>
                    <button
                        type="button"
                        class="pill<?= $selectedHallFilter === 'all' ? ' is-active' : '' ?>"
                        data-action="set_hall_filter"
                        data-filter="all"
                    >All halls (<?= count($activePaper['assignments']) ?>)</button>
                    <?php foreach ($activePaper['assignments'] as $a): ?>
                        <button
                            type="button"
                            class="pill tabular<?= $selectedHallFilter === $a['id'] ? ' is-active' : '' ?>"
                            data-action="set_hall_filter"
                            data-filter="<?= h($a['id']) ?>"
                        ><?= h($a['hallName'] . '-' . $a['side']) ?> (<?= (int) $a['count'] ?>)</button>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="print-scroll viewport-scroll" id="viewport-scroll">
        <?php if ($mode === 'class'): ?>
            <?php if (empty($editablePapers)): ?>
                <div class="dropzone" id="pdf-dropzone">
                    <div class="dropzone-icon"><?= iconSvg('upload', 22) ?></div>
                    <h2>Upload class attendance PDFs</h2>
                    <p>Drop one or more Deogiri attendance PDFs here to auto-pair classes on Side A &amp; Side B of each room, generate desk numbers, and export Jumbo seating plans.</p>
                    <div class="dropzone-actions">
                        <button type="button" class="btn btn-primary btn-lg" data-trigger-upload="pdf-upload-input">
                            <?= iconSvg('upload', 15) ?>Choose PDF files
                        </button>
                        <button type="button" class="btn btn-surface btn-lg" data-action="load_samples">
                            <?= iconSvg('pdf', 15, 'icon-accent') ?>Add 3 sample PDFs (CS, IT, DS)
                        </button>
                    </div>
                </div>
            <?php elseif ($perspective === 'benches'): ?>
                <?= renderRoomPairingHtml($roomBenchViews, $selectedHallFilter, (string) $state['jumboSessionName'], (string) $state['jumboDate'], (string) $state['jumboTime']) ?>
            <?php elseif ($isAllSelected): ?>
                <div class="stack-sheets">
                    <?php foreach ($editablePapers as $idx => $p): ?>
                        <div class="<?= $idx > 0 ? 'excel-page-break' : '' ?>">
                            <?= renderClassSheetHtml($p, 'all') ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($activePaper !== null): ?>
                <?= renderClassSheetHtml($activePaper, $selectedHallFilter) ?>
            <?php endif; ?>
        <?php else: ?>
            <?= renderJumboSheetHtml(
                $ctx['papers'],
                $mode === 'daily' ? 'daily-report' : 'seating-plan',
                !empty($state['includeSrNo']),
                (string) $state['jumboSessionName'],
                (string) $state['jumboDate'],
                (string) $state['jumboTime'],
                (string) $state['jumboSemesterLine'],
                getFacultyLines((string) $state['jumboFaculty'])
            ) ?>
        <?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
}

/**
 * Renders the Room capacity directory modal when open.
 *
 * @param array<string, mixed> $state
 * @param array<int, array{name:string, capacity:int, wing:string}> $hallsMaster
 */
function renderModalHtml(array $state, array $hallsMaster): string
{
    if (empty($state['showHallModal'])) {
        return '';
    }
    $totalPerSide = 0;
    foreach ($hallsMaster as $h) {
        $totalPerSide += (int) $h['capacity'];
    }

    ob_start();
    ?>
    <div class="modal-backdrop no-print" id="hall-modal">
        <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="hall-modal-title">
            <div class="modal-head">
                <div>
                    <h2 id="hall-modal-title">Hall capacity directory</h2>
                    <p class="tabular"><?= count($hallsMaster) ?> rooms, <?= fmtIn($totalPerSide) ?> seats per side (A and B)</p>
                </div>
                <div class="modal-head-actions">
                    <button type="button" class="btn btn-ghost btn-sm" data-action="halls_reset">
                        <?= iconSvg('reset', 14) ?>Reset defaults
                    </button>
                    <button type="button" class="icon-btn-lg" aria-label="Close" data-action="toggle_hall_modal" data-open="0">
                        <?= iconSvg('x', 16) ?>
                    </button>
                </div>
            </div>

            <form class="modal-add-form" id="hall-add-form">
                <input type="text" name="name" placeholder="Hall name (e.g. 57 or BT LEC 7)" required>
                <select name="wing">
                    <?php foreach (HALL_WINGS as $w): ?>
                        <option value="<?= h($w) ?>"<?= $w === 'BT Building' ? ' selected' : '' ?>><?= h($w) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="number" name="capacity" min="1" max="200" value="40" class="cap-input tabular">
                <button type="submit" class="btn btn-primary btn-sm"><?= iconSvg('plus', 13) ?>Add room</button>
            </form>

            <div class="modal-table-wrap">
                <table class="dir-table">
                    <thead>
                        <tr>
                            <th>Hall</th>
                            <th>Wing</th>
                            <th class="t-right">Capacity / side</th>
                            <th class="col-act"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($hallsMaster as $idx => $hall): ?>
                            <tr>
                                <td class="t-bold-sm"><?= h($hall['name']) ?></td>
                                <td class="t-secondary"><?= h($hall['wing']) ?></td>
                                <td class="t-right">
                                    <input
                                        type="number"
                                        min="1"
                                        max="200"
                                        value="<?= (int) $hall['capacity'] ?>"
                                        class="cap-cell-input tabular"
                                        data-action="halls_update"
                                        data-index="<?= $idx ?>"
                                    >
                                </td>
                                <td class="t-right">
                                    <button
                                        type="button"
                                        class="icon-btn"
                                        aria-label="Remove <?= h($hall['name']) ?>"
                                        data-action="halls_remove"
                                        data-index="<?= $idx ?>"
                                    ><?= iconSvg('trash', 14) ?></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
}
