import React, { useMemo, useRef, useState } from 'react';
import {
  Buildings,
  Check,
  FilePdf,
  FileXls,
  Minus,
  Plus,
  Printer,
  Shuffle,
  Trash,
  UploadSimple,
} from '@phosphor-icons/react';
import type { HallAssignment, HallMaster, HallSide, PaperRecord } from './types';
import {
  ARTS_COMMERCE_FACULTY_LINES,
  SAMPLE_3_DEPT_PDFS,
  SCIENCE_FACULTY_LINES,
  loadSavedHalls,
  saveHalls,
} from './data/deogiriData';
import { parseAttendancePdf } from './lib/pdfParser';
import {
  exportAllClassSheetsXlsx,
  exportClassSheetXlsx,
  exportJumboXlsx,
  exportRoomPairingXlsx,
  getPaperStrength,
  parseClassExcelForJumbo,
} from './lib/excelService';
import {
  autoAssignAllPapersAB,
  buildRoomBenchViews,
  pickBalancedSide,
} from './lib/allocator';
import { ClassSheetView } from './components/ClassSheetView';
import { RoomPairingView } from './components/RoomPairingView';
import { JumboSheetView } from './components/JumboSheetView';
import { HallDirectoryModal } from './components/HallDirectoryModal';

type WorkspaceMode = 'class' | 'jumbo' | 'daily';
type SheetPerspective = 'benches' | 'attendance';

interface SideOccupant {
  paperId: string;
  className: string;
  count: number;
}

export function App() {
  const [mode, setMode] = useState<WorkspaceMode>('class');
  const [hallsMaster, setHallsMaster] = useState<HallMaster[]>(() => loadSavedHalls());
  const [showHallModal, setShowHallModal] = useState(false);

  const [papers, setPapers] = useState<PaperRecord[]>([]);
  /** 'all' shows all uploaded classes together; otherwise a specific paper.id */
  const [activePaperId, setActivePaperId] = useState<string>('all');
  const [perspective, setPerspective] = useState<SheetPerspective>('attendance');
  const [selectedHallFilter, setSelectedHallFilter] = useState<string>('all');

  // Add-hall selector state (for manual single-class overrides)
  const [pickHallName, setPickHallName] = useState<string>('32');
  const [pickHallSide, setPickHallSide] = useState<HallSide>('A');

  // Header metadata editor toggle
  const [editingMeta, setEditingMeta] = useState(false);

  // Clean 3-field Jumbo session metadata
  const [includeSrNo, setIncludeSrNo] = useState(false);
  const [jumboSessionName, setJumboSessionName] = useState('Morning Session');
  const [jumboDate, setJumboDate] = useState('30 October 2026');
  const [jumboTime, setJumboTime] = useState('10.00 AM to 11.00 AM');
  const [jumboSemesterLine, setJumboSemesterLine] = useState(
    'First Year Semester I (Regular)'
  );
  const [jumboFaculty, setJumboFaculty] = useState<'science' | 'arts-comm'>('science');

  // Status feedback
  const [statusMsg, setStatusMsg] = useState<string | null>(null);
  const [loadingDemo, setLoadingDemo] = useState(false);
  const [exportState, setExportState] = useState<'idle' | 'busy' | 'done'>('idle');

  const pdfInputRef = useRef<HTMLInputElement>(null);
  const jumboInputRef = useRef<HTMLInputElement>(null);

  const handleHallsChange = (next: HallMaster[]) => {
    setHallsMaster(next);
    saveHalls(next);
  };

  const editablePapers = papers.filter((p) => p.students.length > 0);
  const isAllSelected = activePaperId === 'all' && editablePapers.length > 1;
  const activePaper = isAllSelected
    ? null
    : papers.find((p) => p.id === activePaperId) ?? editablePapers[0] ?? null;

  // Build live cross-department A/B occupancy map across all papers
  const occupancyMap = useMemo(() => {
    const map = new Map<string, { A: SideOccupant[]; B: SideOccupant[] }>();
    for (const p of papers) {
      for (const a of p.assignments) {
        const entry = map.get(a.hallName) ?? { A: [], B: [] };
        entry[a.side].push({
          paperId: p.id,
          className: p.className,
          count: a.count,
        });
        map.set(a.hallName, entry);
      }
    }
    return map;
  }, [papers]);

  // Physical room bench pairings (Side A + Side B side-by-side)
  const roomBenchViews = useMemo(
    () => buildRoomBenchViews(papers, hallsMaster),
    [papers, hallsMaster]
  );

  const totalStudentsAll = editablePapers.reduce((s, p) => s + p.students.length, 0);
  const totalSeatedAll = editablePapers.reduce(
    (s, p) => s + p.assignments.reduce((a, b) => a + b.count, 0),
    0
  );
  const pendingPapersCount = editablePapers.filter(
    (p) => p.assignments.reduce((s, a) => s + a.count, 0) < p.students.length
  ).length;

  const updateActivePaper = (updater: (p: PaperRecord) => PaperRecord) => {
    if (!activePaper) return;
    setPapers((prev) => prev.map((p) => (p.id === activePaper.id ? updater(p) : p)));
  };

  const flashStatus = (msg: string) => {
    setStatusMsg(msg);
    setTimeout(() => setStatusMsg(null), 2600);
  };

  const selectPaper = (id: string) => {
    setActivePaperId(id);
    setSelectedHallFilter('all');
    setEditingMeta(false);
    if (id !== 'all') {
      // Automatically default the A/B toggle to the freer side for this class!
      const target = papers.find((p) => p.id === id);
      if (target && target.assignments.length > 0) {
        setPickHallSide(target.assignments[0].side);
      } else {
        setPickHallSide(pickBalancedSide(papers, id));
      }
    }
  };

  // Upload one or more raw student PDFs
  const handlePdfFiles = async (files: FileList | null) => {
    if (!files || files.length === 0) return;
    setStatusMsg('Reading PDF...');
    try {
      const added: PaperRecord[] = [];
      for (const file of Array.from(files)) {
        const buf = await file.arrayBuffer();
        const rec = await parseAttendancePdf(buf, file.name);
        added.push(rec);
      }
      if (added.length > 0) {
        const nextAll = [...papers, ...added];
        setPapers(nextAll);
        setSelectedHallFilter('all');
        setMode('class');
        // If multiple classes exist, default to 'all' view so they see all of them together
        setActivePaperId(nextAll.filter((p) => p.students.length > 0).length > 1 ? 'all' : added[0].id);
        setPickHallSide(pickBalancedSide(nextAll, added[0].id));
        if (papers.length === 0) {
          setJumboSessionName(added[0].sessionName);
          setJumboDate(added[0].date);
          setJumboTime(added[0].time);
          setJumboSemesterLine(added[0].semesterLine);
        }
        const totalSt = added.reduce((s, p) => s + p.students.length, 0);
        flashStatus(
          added.length === 1
            ? `Loaded ${added[0].fileName} (${totalSt} students)`
            : `Loaded ${added.length} PDFs (${totalSt} students)`
        );
      }
    } catch (err) {
      flashStatus(
        err instanceof Error ? `Failed to parse PDF: ${err.message}` : 'Failed to parse PDF'
      );
    }
  };

  // Load 3 embedded sample PDFs (CS, IT, Data Science) UNASSIGNED into Class PDFs
  const handleLoadSamplePdfs = async () => {
    if (loadingDemo) return;
    setLoadingDemo(true);
    setStatusMsg('Loading 3 sample PDFs...');
    try {
      const loaded: PaperRecord[] = [];
      for (const item of SAMPLE_3_DEPT_PDFS) {
        const res = await fetch(item.url);
        if (!res.ok) continue;
        const buf = await res.arrayBuffer();
        const rec = await parseAttendancePdf(buf, item.fileName);
        loaded.push(rec);
      }
      if (loaded.length > 0) {
        setPapers((prev) => [...prev, ...loaded]);
        setActivePaperId('all');
        setSelectedHallFilter('all');
        setPerspective('attendance');
        setMode('class');
        setJumboSessionName(loaded[0].sessionName);
        setJumboDate(loaded[0].date);
        setJumboTime(loaded[0].time);
        setJumboSemesterLine(loaded[0].semesterLine);
        setJumboFaculty('science');
        const totalSt = loaded.reduce((s, p) => s + p.students.length, 0);
        flashStatus(`Loaded 3 sample PDFs (${totalSt} students)`);
      }
    } catch {
      flashStatus('Could not load sample PDFs');
    } finally {
      setLoadingDemo(false);
    }
  };

  // Upload PDFs OR already-formatted Class Excel files into Jumbo
  const handleJumboFiles = async (files: FileList | null) => {
    if (!files || files.length === 0) return;
    setStatusMsg('Importing files...');
    try {
      const added: PaperRecord[] = [];
      for (const file of Array.from(files)) {
        const buf = await file.arrayBuffer();
        if (file.name.toLowerCase().endsWith('.pdf')) {
          added.push(await parseAttendancePdf(buf, file.name));
        } else if (/\.xlsx?$/i.test(file.name)) {
          added.push(await parseClassExcelForJumbo(buf, file.name));
        }
      }
      if (added.length > 0) {
        setPapers((prev) => [...prev, ...added]);
        flashStatus(`Added ${added.length} file${added.length === 1 ? '' : 's'} to Jumbo`);
      }
    } catch (err) {
      flashStatus(err instanceof Error ? `Import error: ${err.message}` : 'Import error');
    }
  };

  const handleDeletePaper = (id: string) => {
    setPapers((prev) => {
      const next = prev.filter((p) => p.id !== id);
      const nextEd = next.filter((p) => p.students.length > 0);
      if (activePaperId === id || (activePaperId === 'all' && nextEd.length <= 1)) {
        setActivePaperId(nextEd[0]?.id ?? 'all');
        setSelectedHallFilter('all');
      }
      return next;
    });
  };

  const handleClearAll = () => {
    setPapers([]);
    setActivePaperId('all');
    setSelectedHallFilter('all');
    setEditingMeta(false);
  };

  // ONE-CLICK smart A/B paired auto-assignment for ALL uploaded classes
  const handleAutoAssignAllAB = (preserveExisting = false) => {
    const next = autoAssignAllPapersAB(papers, hallsMaster, { preserveExisting });
    setPapers(next);
    setSelectedHallFilter('all');
    // Switch to Room A/B benches when viewing All classes so the pairing is immediately visible!
    if (mode === 'class' && next.filter((p) => p.students.length > 0).length > 1) {
      setActivePaperId('all');
      setPerspective('benches');
    }
    const roomsUsed = buildRoomBenchViews(next, hallsMaster).length;
    flashStatus(`Paired all classes on Side A & B across ${roomsUsed} rooms`);
  };

  const assignedSum = activePaper
    ? activePaper.assignments.reduce((sum, a) => sum + a.count, 0)
    : 0;
  const remainingCount = activePaper ? activePaper.students.length - assignedSum : 0;

  const handleAddHall = () => {
    if (!activePaper) return;
    const master = hallsMaster.find((h) => h.name === pickHallName);
    const cap = master?.capacity ?? 40;
    const defaultCount = remainingCount > 0 ? Math.min(cap, remainingCount) : cap;
    const nextItem: HallAssignment = {
      id: `hall-${Date.now()}-${Math.random().toString(36).slice(2, 5)}`,
      hallName: pickHallName,
      side: pickHallSide,
      count: defaultCount,
      capacity: cap,
    };
    updateActivePaper((p) => ({
      ...p,
      assignments: [...p.assignments, nextItem],
    }));
  };

  const handleAutoFillSingle = () => {
    if (!activePaper || remainingCount <= 0) return;
    // Use balanced side automatically if this paper has no assignments yet
    const chosenSide: HallSide =
      activePaper.assignments.length > 0
        ? pickHallSide
        : pickBalancedSide(papers, activePaper.id);
    setPickHallSide(chosenSide);

    let left = remainingCount;
    const usedByAny = new Set<string>();
    for (const p of papers) {
      for (const a of p.assignments) {
        usedByAny.add(`${a.hallName}-${a.side}`);
      }
    }

    const toAdd: HallAssignment[] = [];
    for (const room of hallsMaster) {
      if (left <= 0) break;
      const key = `${room.name}-${chosenSide}`;
      if (usedByAny.has(key)) continue;
      // Never put same class on opposite side of same room
      const opp: HallSide = chosenSide === 'A' ? 'B' : 'A';
      if (activePaper.assignments.some((a) => a.hallName === room.name && a.side === opp)) {
        continue;
      }
      const take = Math.min(room.capacity, left);
      toAdd.push({
        id: `auto-${room.name}-${Date.now()}-${toAdd.length}`,
        hallName: room.name,
        side: chosenSide,
        count: take,
        capacity: room.capacity,
      });
      left -= take;
    }

    if (toAdd.length > 0) {
      updateActivePaper((p) => ({
        ...p,
        assignments: [...p.assignments, ...toAdd],
      }));
    } else {
      flashStatus(`No free Side ${chosenSide} rooms left`);
    }
  };

  const handleStepAssignment = (id: string, delta: number) => {
    updateActivePaper((p) => ({
      ...p,
      assignments: p.assignments.map((a) =>
        a.id === id ? { ...a, count: Math.max(0, a.count + delta) } : a
      ),
    }));
  };

  const handleSetAssignmentCount = (id: string, count: number) => {
    updateActivePaper((p) => ({
      ...p,
      assignments: p.assignments.map((a) =>
        a.id === id ? { ...a, count: Math.max(0, count) } : a
      ),
    }));
  };

  const handleToggleSide = (id: string) => {
    updateActivePaper((p) => ({
      ...p,
      assignments: p.assignments.map((a) =>
        a.id === id ? { ...a, side: a.side === 'A' ? 'B' : 'A' } : a
      ),
    }));
  };

  const handleRemoveAssignment = (id: string) => {
    if (selectedHallFilter === id) setSelectedHallFilter('all');
    updateActivePaper((p) => ({
      ...p,
      assignments: p.assignments.filter((a) => a.id !== id),
    }));
  };

  const handleExport = async () => {
    if (exportState === 'busy') return;
    setExportState('busy');
    try {
      if (mode === 'class') {
        if (perspective === 'benches' && roomBenchViews.length > 0) {
          await exportRoomPairingXlsx(roomBenchViews, {
            sessionName: jumboSessionName,
            date: jumboDate,
            time: jumboTime,
          });
        } else if (isAllSelected) {
          await exportAllClassSheetsXlsx(editablePapers);
        } else if (activePaper) {
          await exportClassSheetXlsx(activePaper);
        }
      } else {
        const sessionLine = `${jumboSessionName}     Date : ${jumboDate}          Time : ${jumboTime}`;
        await exportJumboXlsx(papers, {
          mode: mode === 'daily' ? 'daily-report' : 'seating-plan',
          includeSrNo,
          sessionLine,
          semesterLine: jumboSemesterLine,
          facultyLines:
            jumboFaculty === 'science'
              ? SCIENCE_FACULTY_LINES
              : ARTS_COMMERCE_FACULTY_LINES,
        });
      }
      setExportState('done');
      setTimeout(() => setExportState('idle'), 1600);
    } catch {
      setExportState('idle');
    }
  };

  const jumboSelectedCount = papers
    .filter((p) => p.includedInJumbo)
    .reduce((sum, p) => sum + getPaperStrength(p), 0);

  const formatRoomOption = (room: HallMaster) => {
    const occ = occupancyMap.get(room.name);
    if (!occ || (occ.A.length === 0 && occ.B.length === 0)) {
      return `${room.name} (cap ${room.capacity})`;
    }
    const shortClass = (name: string) => {
      const trimmed = name.replace(/^B\.Sc\.\s+/i, '').trim();
      return trimmed || name;
    };
    const aText =
      occ.A.length > 0 ? `A: ${occ.A.map((x) => shortClass(x.className)).join('+')}` : 'A: free';
    const bText =
      occ.B.length > 0 ? `B: ${occ.B.map((x) => shortClass(x.className)).join('+')}` : 'B: free';
    return `${room.name} (${room.capacity}) - ${aText}, ${bText}`;
  };

  const canExportClass =
    perspective === 'benches'
      ? roomBenchViews.length > 0
      : isAllSelected
        ? totalSeatedAll > 0
        : Boolean(activePaper && activePaper.assignments.length > 0);

  return (
    <div className="print-root flex h-full flex-col bg-[var(--desk)]">
      {/* Top Bar */}
      <header className="no-print flex h-13 shrink-0 items-center justify-between gap-4 bg-white px-5 border-b border-[var(--stroke)]">
        <div className="flex items-center gap-6">
          <div className="flex items-center gap-2.5">
            <span className="h-2.5 w-2.5 rounded-[3px] bg-[var(--accent)]" />
            <span className="text-[14px] font-semibold tracking-[-0.01em] text-[var(--ink)]">
              Deogiri Exam Seating
            </span>
          </div>

          <nav className="flex items-center gap-1" aria-label="Sheet mode">
            {(
              [
                ['class', '1. Class & rooms'],
                ['jumbo', '2. Jumbo plan'],
                ['daily', '3. Daily report'],
              ] as const
            ).map(([id, label]) => {
              const active = mode === id;
              return (
                <button
                  key={id}
                  type="button"
                  onClick={() => setMode(id)}
                  className={`h-8 rounded-md px-3 text-[13px] font-medium transition-colors ${
                    active
                      ? 'bg-[var(--surface-alt)] text-[var(--accent)] stroke'
                      : 'text-[var(--ink-secondary)] hover:bg-[var(--hover)] hover:text-[var(--ink)]'
                  }`}
                >
                  {label}
                </button>
              );
            })}
          </nav>
        </div>

        <div className="flex items-center gap-2">
          {statusMsg && (
            <span className="text-[12px] text-[var(--ink-secondary)] pr-2">
              {statusMsg}
            </span>
          )}
          <button
            type="button"
            onClick={() => setShowHallModal(true)}
            className="inline-flex h-8 items-center gap-1.5 rounded-md bg-white px-3 text-[13px] font-medium text-[var(--ink)] stroke-strong hover:bg-[var(--hover)]"
          >
            <Buildings size={15} />
            Rooms ({hallsMaster.length})
          </button>
          <button
            type="button"
            onClick={() => window.print()}
            disabled={papers.length === 0}
            className="inline-flex h-8 items-center gap-1.5 rounded-md bg-white px-3 text-[13px] font-medium text-[var(--ink)] stroke-strong hover:bg-[var(--hover)] disabled:opacity-40"
          >
            <Printer size={15} />
            Print
          </button>
          <button
            type="button"
            onClick={handleExport}
            disabled={mode === 'class' ? !canExportClass : papers.length === 0}
            className="inline-flex h-8 min-w-[136px] items-center justify-center gap-1.5 rounded-md bg-[var(--accent)] px-3.5 text-[13px] font-medium text-white hover:bg-[var(--accent-hover)] disabled:opacity-40"
          >
            {exportState === 'done' ? (
              <>
                <Check size={15} weight="bold" />
                Downloaded
              </>
            ) : (
              <>
                <FileXls size={15} />
                {exportState === 'busy'
                  ? 'Building...'
                  : mode === 'class'
                    ? perspective === 'benches'
                      ? 'Export A/B Chart'
                      : isAllSelected
                        ? 'Export All Excel'
                        : 'Export Excel'
                    : mode === 'jumbo'
                      ? 'Export Jumbo'
                      : 'Export Report'}
              </>
            )}
          </button>
        </div>
      </header>

      {/* Main Split Workbench */}
      <div className="print-body flex min-h-0 flex-1">
        {/* LEFT CONTROL RAIL */}
        <aside className="no-print flex w-[340px] shrink-0 flex-col overflow-y-auto bg-white border-r border-[var(--stroke)]">
          {mode === 'class' ? (
            <>
              {/* STEP 1: PAPERS */}
              <section className="p-4 border-b border-[var(--stroke)]">
                <div className="mb-2.5 flex items-center justify-between">
                  <span className="text-[13px] font-semibold text-[var(--ink)]">
                    1. Class PDFs
                  </span>
                  {editablePapers.length > 0 && (
                    <button
                      type="button"
                      onClick={handleClearAll}
                      className="text-[12px] text-[var(--ink-muted)] hover:text-[var(--ink)]"
                    >
                      Clear all
                    </button>
                  )}
                </div>

                <input
                  ref={pdfInputRef}
                  type="file"
                  accept=".pdf"
                  multiple
                  className="hidden"
                  onChange={(e) => {
                    handlePdfFiles(e.target.files);
                    e.target.value = '';
                  }}
                />

                <button
                  type="button"
                  onClick={() => pdfInputRef.current?.click()}
                  className="flex h-9 w-full items-center justify-center gap-2 rounded-md bg-[var(--surface-alt)] px-3 text-[13px] font-medium text-[var(--ink)] stroke-strong hover:bg-[var(--hover)]"
                >
                  <UploadSimple size={15} />
                  Upload class PDF(s)
                </button>

                {editablePapers.length > 0 && (
                  <div className="mt-2.5 flex max-h-[230px] flex-col gap-1 overflow-y-auto">
                    {/* All classes combined selector */}
                    {editablePapers.length > 1 && (
                      <button
                        type="button"
                        onClick={() => selectPaper('all')}
                        className={`flex items-center justify-between rounded-md px-2.5 py-2 text-left transition-colors ${
                          isAllSelected
                            ? 'bg-[var(--surface-alt)] stroke'
                            : 'hover:bg-[var(--hover)]'
                        }`}
                      >
                        <div>
                          <div className="text-[13px] font-semibold text-[var(--accent)]">
                            All classes ({editablePapers.length})
                          </div>
                          <div className="text-[11px] text-[var(--ink-secondary)] tabular">
                            {totalSeatedAll}/{totalStudentsAll} seated across {roomBenchViews.length} rooms
                          </div>
                        </div>
                      </button>
                    )}

                    {editablePapers.map((p) => {
                      const on = !isAllSelected && activePaper?.id === p.id;
                      const seated = p.assignments.reduce((s, a) => s + a.count, 0);
                      const sides = Array.from(new Set(p.assignments.map((a) => a.side))).join('/');
                      return (
                        <div
                          key={p.id}
                          onClick={() => selectPaper(p.id)}
                          className={`group flex items-center justify-between gap-2 rounded-md px-2.5 py-2 cursor-pointer transition-colors ${
                            on ? 'bg-[var(--surface-alt)] stroke' : 'hover:bg-[var(--hover)]'
                          }`}
                        >
                          <div className="flex min-w-0 items-center gap-2">
                            <FilePdf size={15} className="shrink-0 text-[var(--accent)]" />
                            <div className="min-w-0">
                              <div className="truncate text-[13px] font-medium text-[var(--ink)]">
                                {p.className}
                              </div>
                              <div className="truncate text-[11px] text-[var(--ink-secondary)] tabular">
                                {seated}/{p.students.length} seated
                                {sides ? ` (Side ${sides})` : ' (unassigned)'}
                              </div>
                            </div>
                          </div>
                          <button
                            type="button"
                            aria-label={`Remove ${p.className}`}
                            onClick={(e) => {
                              e.stopPropagation();
                              handleDeletePaper(p.id);
                            }}
                            className="grid h-6 w-6 shrink-0 place-items-center rounded text-[var(--ink-muted)] hover:bg-white hover:text-[var(--ink)]"
                          >
                            <Trash size={14} />
                          </button>
                        </div>
                      );
                    })}
                  </div>
                )}

                {activePaper && activePaper.students.length > 0 && (
                  <div className="mt-2 flex items-center justify-between">
                    <span className="truncate text-[11px] text-[var(--ink-muted)]">
                      {activePaper.courseCode}
                    </span>
                    <button
                      type="button"
                      onClick={() => setEditingMeta((v) => !v)}
                      className="text-[12px] font-medium text-[var(--accent)] hover:underline"
                    >
                      {editingMeta ? 'Hide header fields' : 'Edit sheet header'}
                    </button>
                  </div>
                )}

                {editingMeta && activePaper && (
                  <div className="mt-2.5 space-y-2 rounded-md bg-[var(--surface-alt)] p-3 stroke">
                    <div>
                      <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                        Class
                      </label>
                      <input
                        type="text"
                        value={activePaper.className}
                        onChange={(e) =>
                          updateActivePaper((p) => ({ ...p, className: e.target.value }))
                        }
                        className="h-7 w-full rounded bg-white px-2 text-[12px] stroke-strong"
                      />
                    </div>
                    <div className="grid grid-cols-2 gap-2">
                      <div>
                        <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                          Course code
                        </label>
                        <input
                          type="text"
                          value={activePaper.courseCode}
                          onChange={(e) =>
                            updateActivePaper((p) => ({ ...p, courseCode: e.target.value }))
                          }
                          className="h-7 w-full rounded bg-white px-2 text-[12px] stroke-strong"
                        />
                      </div>
                      <div>
                        <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                          Date
                        </label>
                        <input
                          type="text"
                          value={activePaper.date}
                          onChange={(e) =>
                            updateActivePaper((p) => ({ ...p, date: e.target.value }))
                          }
                          className="h-7 w-full rounded bg-white px-2 text-[12px] stroke-strong"
                        />
                      </div>
                    </div>
                    <div>
                      <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                        Course name
                      </label>
                      <input
                        type="text"
                        value={activePaper.courseName}
                        onChange={(e) =>
                          updateActivePaper((p) => ({ ...p, courseName: e.target.value }))
                        }
                        className="h-7 w-full rounded bg-white px-2 text-[12px] stroke-strong"
                      />
                    </div>
                    <div>
                      <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                        Semester heading
                      </label>
                      <input
                        type="text"
                        value={activePaper.semesterLine}
                        onChange={(e) =>
                          updateActivePaper((p) => ({ ...p, semesterLine: e.target.value }))
                        }
                        className="h-7 w-full rounded bg-white px-2 text-[12px] stroke-strong"
                      />
                    </div>
                    <div>
                      <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                        Time
                      </label>
                      <input
                        type="text"
                        value={activePaper.time}
                        onChange={(e) =>
                          updateActivePaper((p) => ({ ...p, time: e.target.value }))
                        }
                        className="h-7 w-full rounded bg-white px-2 text-[12px] stroke-strong"
                      />
                    </div>
                  </div>
                )}
              </section>

              {/* STEP 2: ASSIGN HALLS (1-click A/B paired OR single-class manual) */}
              <section className="flex-1 p-4">
                <div className="mb-2.5 flex items-center justify-between">
                  <span className="text-[13px] font-semibold text-[var(--ink)]">
                    2. Assign halls (A &amp; B)
                  </span>
                  {editablePapers.length > 0 && (
                    <span
                      className={`text-[12px] tabular ${
                        (isAllSelected ? pendingPapersCount === 0 : remainingCount === 0)
                          ? 'text-[var(--ink-secondary)]'
                          : 'font-semibold text-[var(--warn)]'
                      }`}
                    >
                      {isAllSelected
                        ? pendingPapersCount === 0
                          ? `${roomBenchViews.length} rooms paired`
                          : `${totalStudentsAll - totalSeatedAll} left`
                        : activePaper
                          ? remainingCount === 0
                            ? `${assignedSum}/${activePaper.students.length} seated`
                            : remainingCount > 0
                              ? `${remainingCount} left`
                              : `${Math.abs(remainingCount)} over`
                          : ''}
                    </span>
                  )}
                </div>

                {/* One-click smart A/B auto-assign across ALL classes */}
                {editablePapers.length > 0 && (
                  <button
                    type="button"
                    onClick={() => handleAutoAssignAllAB(false)}
                    className={`mb-3 flex h-9 w-full items-center justify-center gap-2 rounded-md px-3 text-[13px] font-medium transition-colors ${
                      pendingPapersCount > 0
                        ? 'bg-[var(--accent)] text-white hover:bg-[var(--accent-hover)]'
                        : 'bg-[var(--surface-alt)] text-[var(--ink)] stroke-strong hover:bg-[var(--hover)]'
                    }`}
                  >
                    <Shuffle size={15} />
                    {pendingPapersCount > 0
                      ? `Auto-assign all ${editablePapers.length} classes (A & B)`
                      : 'Re-balance A & B rooms'}
                  </button>
                )}

                {isAllSelected ? (
                  /* ALL CLASSES ROOM SUMMARY LIST */
                  <div className="space-y-1.5">
                    {roomBenchViews.length === 0 ? (
                      <div className="rounded-md bg-[var(--surface-alt)] px-3 py-4 text-center text-[12px] text-[var(--ink-secondary)] stroke">
                        Click Auto-assign above to pair different departments onto Side A and Side B of each room automatically.
                      </div>
                    ) : (
                      roomBenchViews.map((room) => {
                        const focused =
                          perspective === 'benches' && selectedHallFilter === room.hallName;
                        const aLabel =
                          room.sideADepts.length > 0
                            ? room.sideADepts.map((d) => `${d.className} (${d.count})`).join(', ')
                            : 'Empty';
                        const bLabel =
                          room.sideBDepts.length > 0
                            ? room.sideBDepts.map((d) => `${d.className} (${d.count})`).join(', ')
                            : 'Empty';
                        return (
                          <div
                            key={room.hallName}
                            onClick={() => {
                              setPerspective('benches');
                              setSelectedHallFilter(focused ? 'all' : room.hallName);
                            }}
                            className={`rounded-md px-2.5 py-2 cursor-pointer transition-colors ${
                              focused ? 'bg-[var(--surface-alt)] stroke' : 'hover:bg-[var(--hover)]'
                            }`}
                          >
                            <div className="flex items-center justify-between">
                              <span className="text-[13px] font-semibold text-[var(--ink)]">
                                Hall {room.hallName}
                              </span>
                              <span className="text-[11px] text-[var(--ink-secondary)] tabular">
                                {room.totalStudents} students (cap {room.capacity}/side)
                              </span>
                            </div>
                            <div className="mt-1 text-[11px] text-[var(--ink-secondary)] truncate">
                              <span className="font-semibold text-[var(--ink)]">A:</span> {aLabel}
                            </div>
                            <div className="text-[11px] text-[var(--ink-secondary)] truncate">
                              <span className="font-semibold text-[var(--ink)]">B:</span> {bLabel}
                            </div>
                          </div>
                        );
                      })
                    )}
                  </div>
                ) : (
                  /* SINGLE CLASS MANUAL CONTROLS */
                  <>
                    <div className="mb-2.5 flex items-center gap-1.5">
                      <select
                        value={pickHallName}
                        onChange={(e) => setPickHallName(e.target.value)}
                        aria-label="Select hall"
                        className="h-8 min-w-0 flex-1 rounded-md bg-white px-2 text-[12px] stroke-strong"
                      >
                        {hallsMaster.map((h) => (
                          <option key={h.name} value={h.name}>
                            {formatRoomOption(h)}
                          </option>
                        ))}
                      </select>

                      <div className="flex h-8 shrink-0 rounded-md bg-[var(--surface-alt)] p-0.5 stroke">
                        {(['A', 'B'] as const).map((side) => (
                          <button
                            key={side}
                            type="button"
                            onClick={() => setPickHallSide(side)}
                            title={`Seat on Side ${side} (${side}1, ${side}2...)`}
                            className={`w-7 rounded text-[12px] font-semibold ${
                              pickHallSide === side
                                ? 'bg-white text-[var(--accent)] stroke'
                                : 'text-[var(--ink-secondary)]'
                            }`}
                          >
                            {side}
                          </button>
                        ))}
                      </div>

                      <button
                        type="button"
                        onClick={handleAddHall}
                        disabled={!activePaper || activePaper.students.length === 0}
                        className="inline-flex h-8 shrink-0 items-center gap-1 rounded-md bg-[var(--accent)] px-2.5 text-[12px] font-medium text-white hover:bg-[var(--accent-hover)] disabled:opacity-40"
                      >
                        <Plus size={14} weight="bold" />
                        Add
                      </button>
                    </div>

                    {remainingCount > 0 && activePaper && activePaper.students.length > 0 && (
                      <button
                        type="button"
                        onClick={handleAutoFillSingle}
                        className="mb-3 h-8 w-full rounded-md bg-[var(--surface-alt)] text-[12px] font-medium text-[var(--ink)] stroke hover:bg-[var(--hover)]"
                      >
                        Auto-fill this class ({remainingCount}) on Side {pickHallSide}
                      </button>
                    )}

                    <div className="space-y-1.5">
                      {activePaper?.assignments.map((a) => {
                        const over = a.count > a.capacity;
                        const focused = selectedHallFilter === a.id;
                        const occ = occupancyMap.get(a.hallName);
                        const otherSide: HallSide = a.side === 'A' ? 'B' : 'A';
                        const oppositeDepts = occ ? occ[otherSide] : [];

                        return (
                          <div
                            key={a.id}
                            onClick={() => {
                              setPerspective('attendance');
                              setSelectedHallFilter(focused ? 'all' : a.id);
                            }}
                            className={`flex items-center justify-between gap-2 rounded-md px-2.5 py-2 cursor-pointer transition-colors ${
                              over
                                ? 'bg-[var(--warn-bg)]'
                                : focused
                                  ? 'bg-[var(--surface-alt)] stroke'
                                  : 'hover:bg-[var(--hover)]'
                            }`}
                          >
                            <div className="min-w-0">
                              <div className="flex items-center gap-1.5">
                                <span className="text-[13px] font-semibold text-[var(--ink)]">
                                  {a.hallName}
                                </span>
                                <button
                                  type="button"
                                  onClick={(e) => {
                                    e.stopPropagation();
                                    handleToggleSide(a.id);
                                  }}
                                  title="Click to switch between Side A and Side B"
                                  className="rounded bg-white px-1.5 py-0.5 text-[11px] font-semibold text-[var(--accent)] stroke hover:bg-[var(--hover)]"
                                >
                                  Side {a.side}
                                </button>
                                <span
                                  className={`text-[11px] tabular ${
                                    over
                                      ? 'font-semibold text-[var(--warn)]'
                                      : 'text-[var(--ink-muted)]'
                                  }`}
                                >
                                  / {a.capacity}
                                </span>
                              </div>

                              <div className="mt-0.5 truncate text-[11px] text-[var(--ink-secondary)]">
                                {oppositeDepts.length > 0
                                  ? `Side ${otherSide}: ${oppositeDepts.map((d) => `${d.className} (${d.count})`).join(', ')}`
                                  : `Side ${otherSide}: empty`}
                              </div>
                            </div>

                            <div
                              className="flex shrink-0 items-center gap-1"
                              onClick={(e) => e.stopPropagation()}
                            >
                              <div className="inline-flex h-7 items-center overflow-hidden rounded bg-white stroke-strong">
                                <button
                                  type="button"
                                  aria-label="Decrease count"
                                  onClick={() => handleStepAssignment(a.id, -1)}
                                  className="grid h-7 w-6 place-items-center text-[var(--ink-secondary)] hover:bg-[var(--hover)] hover:text-[var(--ink)]"
                                >
                                  <Minus size={12} weight="bold" />
                                </button>
                                <input
                                  type="number"
                                  min={0}
                                  max={300}
                                  value={a.count}
                                  onChange={(e) =>
                                    handleSetAssignmentCount(
                                      a.id,
                                      parseInt(e.target.value, 10) || 0
                                    )
                                  }
                                  className="h-7 w-10 border-x border-[var(--stroke)] text-center text-[12px] font-semibold tabular focus:outline-none"
                                />
                                <button
                                  type="button"
                                  aria-label="Increase count"
                                  onClick={() => handleStepAssignment(a.id, 1)}
                                  className="grid h-7 w-6 place-items-center text-[var(--ink-secondary)] hover:bg-[var(--hover)] hover:text-[var(--ink)]"
                                >
                                  <Plus size={12} weight="bold" />
                                </button>
                              </div>
                              <button
                                type="button"
                                aria-label={`Remove ${a.hallName}`}
                                onClick={() => handleRemoveAssignment(a.id)}
                                className="grid h-7 w-7 place-items-center rounded text-[var(--ink-muted)] hover:bg-white hover:text-[var(--ink)]"
                              >
                                <Trash size={14} />
                              </button>
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  </>
                )}
              </section>
            </>
          ) : (
            /* JUMBO / DAILY REPORT RAIL */
            <>
              <section className="p-4 border-b border-[var(--stroke)]">
                <div className="mb-2.5 flex items-center justify-between">
                  <span className="text-[13px] font-semibold text-[var(--ink)]">
                    1. Classes in this session
                  </span>
                  <span className="text-[12px] text-[var(--ink-secondary)] tabular">
                    {jumboSelectedCount.toLocaleString('en-IN')} students
                  </span>
                </div>

                <input
                  ref={jumboInputRef}
                  type="file"
                  accept=".xlsx,.xls,.pdf"
                  multiple
                  className="hidden"
                  onChange={(e) => {
                    handleJumboFiles(e.target.files);
                    e.target.value = '';
                  }}
                />
                <button
                  type="button"
                  onClick={() => jumboInputRef.current?.click()}
                  className="mb-2.5 flex h-9 w-full items-center justify-center gap-2 rounded-md bg-[var(--surface-alt)] px-3 text-[13px] font-medium text-[var(--ink)] stroke-strong hover:bg-[var(--hover)]"
                >
                  <UploadSimple size={15} />
                  Add class Excel or PDF
                </button>

                {pendingPapersCount > 0 && (
                  <button
                    type="button"
                    onClick={() => handleAutoAssignAllAB(true)}
                    className="mb-3 flex h-8 w-full items-center justify-center gap-1.5 rounded-md bg-[var(--warn-bg)] px-3 text-[12px] font-medium text-[var(--warn)] stroke hover:brightness-95"
                  >
                    <Shuffle size={14} />
                    Auto-assign A &amp; B halls for {pendingPapersCount} pending{' '}
                    {pendingPapersCount === 1 ? 'class' : 'classes'}
                  </button>
                )}

                {papers.length === 0 ? (
                  <p className="text-[12px] text-[var(--ink-secondary)]">
                    No classes added yet. Upload class PDFs in Step 1 or drop finished Excel files here.
                  </p>
                ) : (
                  <div className="max-h-[260px] space-y-1 overflow-y-auto">
                    {papers.map((p) => {
                      const hasStudents = p.students.length > 0;
                      const assigned = p.assignments.reduce((s, a) => s + a.count, 0);
                      const isUnassigned = hasStudents && assigned === 0;
                      return (
                        <div
                          key={p.id}
                          className="flex items-center justify-between gap-2 rounded-md px-2 py-1.5 hover:bg-[var(--hover)]"
                        >
                          <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-2">
                            <input
                              type="checkbox"
                              checked={p.includedInJumbo}
                              onChange={(e) => {
                                const checked = e.target.checked;
                                setPapers((prev) =>
                                  prev.map((item) =>
                                    item.id === p.id
                                      ? { ...item, includedInJumbo: checked }
                                      : item
                                  )
                                );
                              }}
                              className="h-3.5 w-3.5 accent-[var(--accent)]"
                            />
                            <span className="truncate text-[13px] text-[var(--ink)]">
                              {p.className}
                            </span>
                          </label>
                          {isUnassigned ? (
                            <button
                              type="button"
                              onClick={() => {
                                selectPaper(p.id);
                                setMode('class');
                              }}
                              className="shrink-0 text-[11px] font-medium text-[var(--warn)] hover:underline"
                            >
                              No halls
                            </button>
                          ) : (
                            <span className="shrink-0 text-[12px] text-[var(--ink-secondary)] tabular">
                              {getPaperStrength(p)}
                            </span>
                          )}
                          <button
                            type="button"
                            aria-label={`Remove ${p.className}`}
                            onClick={() => handleDeletePaper(p.id)}
                            className="grid h-6 w-6 shrink-0 place-items-center rounded text-[var(--ink-muted)] hover:bg-white hover:text-[var(--ink)]"
                          >
                            <Trash size={13} />
                          </button>
                        </div>
                      );
                    })}
                  </div>
                )}
              </section>

              <section className="p-4 space-y-3">
                <span className="block text-[13px] font-semibold text-[var(--ink)]">
                  2. Sheet header
                </span>

                <label className="flex items-center gap-2 text-[13px] cursor-pointer">
                  <input
                    type="checkbox"
                    checked={includeSrNo}
                    onChange={(e) => setIncludeSrNo(e.target.checked)}
                    className="h-3.5 w-3.5 accent-[var(--accent)]"
                  />
                  <span>Add Sr. No. column (starts from 1)</span>
                </label>

                <div>
                  <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                    Faculty group
                  </label>
                  <select
                    value={jumboFaculty}
                    onChange={(e) =>
                      setJumboFaculty(e.target.value as 'science' | 'arts-comm')
                    }
                    className="h-8 w-full rounded-md bg-white px-2 text-[12px] stroke-strong"
                  >
                    <option value="science">Science &amp; B.Voc. (Science)</option>
                    <option value="arts-comm">Arts &amp; Commerce</option>
                  </select>
                </div>

                <div>
                  <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                    Semester line
                  </label>
                  <input
                    type="text"
                    value={jumboSemesterLine}
                    onChange={(e) => setJumboSemesterLine(e.target.value)}
                    className="h-8 w-full rounded-md bg-white px-2 text-[12px] stroke-strong"
                  />
                </div>

                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                      Session
                    </label>
                    <select
                      value={jumboSessionName}
                      onChange={(e) => setJumboSessionName(e.target.value)}
                      className="h-8 w-full rounded-md bg-white px-2 text-[12px] stroke-strong"
                    >
                      <option value="Morning Session">Morning Session</option>
                      <option value="Afternoon Session">Afternoon Session</option>
                    </select>
                  </div>
                  <div>
                    <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                      Date
                    </label>
                    <input
                      type="text"
                      value={jumboDate}
                      onChange={(e) => setJumboDate(e.target.value)}
                      className="h-8 w-full rounded-md bg-white px-2 text-[12px] stroke-strong"
                    />
                  </div>
                </div>

                <div>
                  <label className="block text-[11px] font-medium text-[var(--ink-secondary)] mb-1">
                    Time
                  </label>
                  <input
                    type="text"
                    value={jumboTime}
                    onChange={(e) => setJumboTime(e.target.value)}
                    className="h-8 w-full rounded-md bg-white px-2 text-[12px] stroke-strong"
                  />
                </div>
              </section>
            </>
          )}
        </aside>

        {/* RIGHT LIVE EXCEL SHEET VIEWPORT */}
        <main className="print-main flex min-w-0 flex-1 flex-col">
          {mode === 'class' && editablePapers.length > 0 && (
            <div className="no-print flex items-center justify-between gap-3 bg-[var(--surface-alt)] px-6 py-2 border-b border-[var(--stroke)] overflow-x-auto">
              {/* View perspective toggle: Room A/B benches vs Official Attendance sheets */}
              <div className="flex shrink-0 items-center gap-1 rounded-md bg-[var(--desk)] p-0.5">
                <button
                  type="button"
                  onClick={() => {
                    setPerspective('benches');
                    setSelectedHallFilter('all');
                  }}
                  className={`h-7 rounded px-2.5 text-[12px] font-medium whitespace-nowrap ${
                    perspective === 'benches'
                      ? 'bg-white text-[var(--accent)] stroke'
                      : 'text-[var(--ink-secondary)] hover:text-[var(--ink)]'
                  }`}
                >
                  Room A/B benches ({roomBenchViews.length})
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setPerspective('attendance');
                    setSelectedHallFilter('all');
                  }}
                  className={`h-7 rounded px-2.5 text-[12px] font-medium whitespace-nowrap ${
                    perspective === 'attendance'
                      ? 'bg-white text-[var(--accent)] stroke'
                      : 'text-[var(--ink-secondary)] hover:text-[var(--ink)]'
                  }`}
                >
                  Attendance sheets
                </button>
              </div>

              {/* Filter pills for rooms or halls */}
              <div className="flex items-center gap-1.5 overflow-x-auto">
                {perspective === 'benches' && roomBenchViews.length > 0 && (
                  <>
                    <button
                      type="button"
                      onClick={() => setSelectedHallFilter('all')}
                      className={`h-7 rounded px-2.5 text-[12px] font-medium whitespace-nowrap ${
                        selectedHallFilter === 'all'
                          ? 'bg-white text-[var(--accent)] stroke'
                          : 'text-[var(--ink-secondary)] hover:bg-[var(--hover)]'
                      }`}
                    >
                      All rooms
                    </button>
                    {roomBenchViews.map((r) => (
                      <button
                        key={r.hallName}
                        type="button"
                        onClick={() => setSelectedHallFilter(r.hallName)}
                        className={`h-7 rounded px-2.5 text-[12px] font-medium whitespace-nowrap tabular ${
                          selectedHallFilter === r.hallName
                            ? 'bg-white text-[var(--accent)] stroke'
                            : 'text-[var(--ink-secondary)] hover:bg-[var(--hover)]'
                        }`}
                      >
                        {r.hallName} ({r.totalStudents})
                      </button>
                    ))}
                  </>
                )}

                {perspective === 'attendance' && activePaper && activePaper.assignments.length > 0 && (
                  <>
                    <button
                      type="button"
                      onClick={() => setSelectedHallFilter('all')}
                      className={`h-7 rounded px-2.5 text-[12px] font-medium whitespace-nowrap ${
                        selectedHallFilter === 'all'
                          ? 'bg-white text-[var(--accent)] stroke'
                          : 'text-[var(--ink-secondary)] hover:bg-[var(--hover)]'
                      }`}
                    >
                      All halls ({activePaper.assignments.length})
                    </button>
                    {activePaper.assignments.map((a) => (
                      <button
                        key={a.id}
                        type="button"
                        onClick={() => setSelectedHallFilter(a.id)}
                        className={`h-7 rounded px-2.5 text-[12px] font-medium whitespace-nowrap tabular ${
                          selectedHallFilter === a.id
                            ? 'bg-white text-[var(--accent)] stroke'
                            : 'text-[var(--ink-secondary)] hover:bg-[var(--hover)]'
                        }`}
                      >
                        {a.hallName}-{a.side} ({a.count})
                      </button>
                    ))}
                  </>
                )}
              </div>
            </div>
          )}

          <div className="print-scroll flex-1 overflow-y-auto p-6">
            {mode === 'class' ? (
              editablePapers.length === 0 ? (
                <div
                  onDragOver={(e) => e.preventDefault()}
                  onDrop={(e) => {
                    e.preventDefault();
                    handlePdfFiles(e.dataTransfer.files);
                  }}
                  className="mx-auto mt-12 max-w-[520px] rounded-xl bg-white p-10 text-center stroke"
                >
                  <div className="mx-auto mb-3 grid h-11 w-11 place-items-center rounded-lg bg-[var(--surface-alt)] text-[var(--accent)] stroke">
                    <UploadSimple size={22} />
                  </div>
                  <h2 className="text-[16px] font-semibold text-[var(--ink)]">
                    Upload class attendance PDFs
                  </h2>
                  <p className="mt-1.5 text-[13px] text-[var(--ink-secondary)]">
                    Drop one or more Deogiri attendance PDFs here to auto-pair classes on Side A &amp; Side B of each room, generate desk numbers, and export Jumbo seating plans.
                  </p>
                  <div className="mt-5 flex flex-wrap items-center justify-center gap-2.5">
                    <button
                      type="button"
                      onClick={() => pdfInputRef.current?.click()}
                      className="inline-flex h-9 items-center gap-2 rounded-md bg-[var(--accent)] px-4 text-[13px] font-medium text-white hover:bg-[var(--accent-hover)]"
                    >
                      <UploadSimple size={15} />
                      Choose PDF files
                    </button>
                    <button
                      type="button"
                      disabled={loadingDemo}
                      onClick={handleLoadSamplePdfs}
                      className="inline-flex h-9 items-center gap-2 rounded-md bg-[var(--surface-alt)] px-4 text-[13px] font-medium text-[var(--ink)] stroke-strong hover:bg-[var(--hover)] disabled:opacity-50"
                    >
                      <FilePdf size={15} className="text-[var(--accent)]" />
                      {loadingDemo ? 'Loading samples...' : 'Add 3 sample PDFs (CS, IT, DS)'}
                    </button>
                  </div>
                </div>
              ) : perspective === 'benches' ? (
                <RoomPairingView
                  rooms={roomBenchViews}
                  selectedRoomName={selectedHallFilter}
                  sessionName={jumboSessionName}
                  date={jumboDate}
                  time={jumboTime}
                />
              ) : isAllSelected ? (
                <div className="space-y-8 print:space-y-0">
                  {editablePapers.map((p, idx) => (
                    <div key={p.id} className={idx > 0 ? 'excel-page-break' : ''}>
                      <ClassSheetView paper={p} selectedHallId="all" />
                    </div>
                  ))}
                </div>
              ) : activePaper ? (
                <ClassSheetView paper={activePaper} selectedHallId={selectedHallFilter} />
              ) : null
            ) : (
              <JumboSheetView
                papers={papers}
                mode={mode === 'daily' ? 'daily-report' : 'seating-plan'}
                includeSrNo={includeSrNo}
                sessionName={jumboSessionName}
                date={jumboDate}
                time={jumboTime}
                semesterLine={jumboSemesterLine}
                facultyLines={
                  jumboFaculty === 'science'
                    ? SCIENCE_FACULTY_LINES
                    : ARTS_COMMERCE_FACULTY_LINES
                }
              />
            )}
          </div>
        </main>
      </div>

      {showHallModal && (
        <HallDirectoryModal
          halls={hallsMaster}
          onChange={handleHallsChange}
          onClose={() => setShowHallModal(false)}
        />
      )}
    </div>
  );
}

export default App;
