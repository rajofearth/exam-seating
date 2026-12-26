import type { HallAssignment, HallMaster, HallSide, PaperRecord, Student } from '../types';
import { computeHallSlices } from './excelService';

/**
 * Picks the best side ('A' or 'B') for a new paper based on what other papers
 * already occupy across the session (balances Side A and Side B so two different
 * departments sit in the same physical rooms).
 */
export function pickBalancedSide(papers: PaperRecord[], excludePaperId?: string): HallSide {
  let totalA = 0;
  let totalB = 0;
  for (const p of papers) {
    if (p.id === excludePaperId) continue;
    for (const a of p.assignments) {
      if (a.side === 'A') totalA += a.count;
      else totalB += a.count;
    }
  }
  return totalA <= totalB ? 'A' : 'B';
}

/**
 * Smart multi-department A/B auto-allocator.
 * Places different classes onto Side A and Side B of the SAME physical rooms,
 * never placing the same class on both sides of one room.
 */
export function autoAssignAllPapersAB(
  papers: PaperRecord[],
  hallsMaster: HallMaster[],
  options: { preserveExisting?: boolean } = {}
): PaperRecord[] {
  const preserve = options.preserveExisting ?? false;

  // Track occupied (roomName, side) -> paperIds
  const occupied = new Map<string, Set<string>>();
  const markUsed = (hallName: string, side: HallSide, paperId: string) => {
    const key = `${hallName}::${side}`;
    const set = occupied.get(key) ?? new Set<string>();
    set.add(paperId);
    occupied.set(key, set);
  };
  const isSideTaken = (hallName: string, side: HallSide) =>
    (occupied.get(`${hallName}::${side}`)?.size ?? 0) > 0;
  const hasSamePaperOnOpposite = (hallName: string, side: HallSide, paperId: string) => {
    const opp: HallSide = side === 'A' ? 'B' : 'A';
    return occupied.get(`${hallName}::${opp}`)?.has(paperId) ?? false;
  };

  let loadA = 0;
  let loadB = 0;

  const working: PaperRecord[] = papers.map((p) => {
    if (preserve && p.assignments.length > 0) {
      for (const a of p.assignments) {
        markUsed(a.hallName, a.side, p.id);
        if (a.side === 'A') loadA += a.count;
        else loadB += a.count;
      }
      return { ...p, assignments: p.assignments.map((a) => ({ ...a })) };
    }
    return { ...p, assignments: [] };
  });

  // Sort papers needing seats largest-first so the biggest class anchors Side A
  // and smaller classes pack neatly opposite it on Side B
  const indicesToAssign = working
    .map((p, idx) => ({ p, idx }))
    .filter(({ p }) => {
      if (p.students.length === 0) return false;
      const seated = p.assignments.reduce((s, a) => s + a.count, 0);
      return seated < p.students.length;
    })
    .sort((a, b) => b.p.students.length - a.p.students.length);

  for (const { p } of indicesToAssign) {
    const seated = p.assignments.reduce((s, a) => s + a.count, 0);
    let left = p.students.length - seated;
    if (left <= 0) continue;

    // Pick whichever track currently has fewer students so A and B mirror each other
    const primarySide: HallSide = loadA <= loadB ? 'A' : 'B';
    const secondarySide: HallSide = primarySide === 'A' ? 'B' : 'A';

    const newAssignments: HallAssignment[] = [];

    for (const side of [primarySide, secondarySide]) {
      for (const room of hallsMaster) {
        if (left <= 0) break;
        if (isSideTaken(room.name, side)) continue;
        if (hasSamePaperOnOpposite(room.name, side, p.id)) continue;

        const take = Math.min(room.capacity, left);
        newAssignments.push({
          id: `ab-${p.id}-${room.name}-${side}-${newAssignments.length}`,
          hallName: room.name,
          side,
          count: take,
          capacity: room.capacity,
        });
        markUsed(room.name, side, p.id);
        if (side === 'A') loadA += take;
        else loadB += take;
        left -= take;
      }
    }

    p.assignments = [...p.assignments, ...newAssignments];
  }

  return working;
}

export interface RoomSideSeat {
  className: string;
  courseCode: string;
  deskNo: string;
  student: Student;
}

export interface RoomBenchViewData {
  hallName: string;
  capacity: number;
  sideADepts: { className: string; courseCode: string; count: number }[];
  sideBDepts: { className: string; courseCode: string; count: number }[];
  sideASeats: RoomSideSeat[];
  sideBSeats: RoomSideSeat[];
  totalBenches: number;
  totalStudents: number;
}

/**
 * Builds physical room-by-room bench pairings combining Side A and Side B
 * across all uploaded classes.
 */
export function buildRoomBenchViews(
  papers: PaperRecord[],
  hallsMaster: HallMaster[]
): RoomBenchViewData[] {
  const roomMap = new Map<string, RoomBenchViewData>();

  const ensureRoom = (hallName: string, fallbackCap: number): RoomBenchViewData => {
    const existing = roomMap.get(hallName);
    if (existing) return existing;
    const master = hallsMaster.find((h) => h.name === hallName);
    const created: RoomBenchViewData = {
      hallName,
      capacity: master?.capacity ?? fallbackCap,
      sideADepts: [],
      sideBDepts: [],
      sideASeats: [],
      sideBSeats: [],
      totalBenches: 0,
      totalStudents: 0,
    };
    roomMap.set(hallName, created);
    return created;
  };

  for (const paper of papers) {
    if (paper.students.length === 0 || paper.assignments.length === 0) continue;
    const slices = computeHallSlices(paper);
    for (const slice of slices) {
      if (slice.students.length === 0) continue;
      const room = ensureRoom(slice.assignment.hallName, slice.assignment.capacity);
      const isA = slice.assignment.side === 'A';
      const targetSeats = isA ? room.sideASeats : room.sideBSeats;
      const targetDepts = isA ? room.sideADepts : room.sideBDepts;

      const startDeskOffset = targetSeats.length;
      targetDepts.push({
        className: paper.className,
        courseCode: paper.courseCode,
        count: slice.students.length,
      });

      slice.students.forEach((student, idx) => {
        targetSeats.push({
          className: paper.className,
          courseCode: paper.courseCode,
          deskNo: `${slice.assignment.side}${startDeskOffset + idx + 1}`,
          student,
        });
      });
    }
  }

  // Order rooms according to hallsMaster order (custom rooms at the end)
  const orderIndex = new Map(hallsMaster.map((h, i) => [h.name, i]));
  const result = Array.from(roomMap.values()).map((r) => ({
    ...r,
    totalBenches: Math.max(r.sideASeats.length, r.sideBSeats.length),
    totalStudents: r.sideASeats.length + r.sideBSeats.length,
  }));

  result.sort((a, b) => {
    const ia = orderIndex.get(a.hallName) ?? 9999;
    const ib = orderIndex.get(b.hallName) ?? 9999;
    return ia - ib || a.hallName.localeCompare(b.hallName);
  });

  return result;
}
