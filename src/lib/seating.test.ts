import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { computeHallSlices, getPaperStrength, getPaperSummaryRows, parseClassExcelForJumbo } from './excelService';
import { autoAssignAllPapersAB, buildRoomBenchViews } from './allocator';
import type { PaperRecord } from '../types';
import { DEOGIRI_HALLS, SCIENCE_FACULTY_LINES } from '../data/deogiriData';

describe('Exam seating core logic & real Deogiri fixtures', () => {
  it('slices students accurately with seat-number gaps preserved', () => {
    const paper: PaperRecord = {
      id: 'p1',
      fileName: 'chem.pdf',
      className: 'B.Sc.',
      courseCode: 'DSC-1/CHE/T/101',
      courseName: 'Chemistry',
      examTitle: 'End Semester Examination (UG)',
      semesterLine: 'First Year Semester I (Regular)',
      sessionName: 'Morning Session',
      date: '30 October 2026',
      time: '10.00 AM to 11.00 AM',
      facultyLines: SCIENCE_FACULTY_LINES,
      students: [
        { sr: 1, prn: '101', name: 'A', seatNo: 'URWSCI261003' },
        { sr: 2, prn: '102', name: 'B', seatNo: 'URWSCI261010' },
        { sr: 3, prn: '103', name: 'C', seatNo: 'URWSCI261043' },
        { sr: 4, prn: '104', name: 'D', seatNo: 'URWSCI261044' },
        { sr: 5, prn: '105', name: 'E', seatNo: 'URWSCI261092' },
      ],
      assignments: [
        { id: 'h1', hallName: '46', side: 'B', count: 3, capacity: 29 },
        { id: 'h2', hallName: '47', side: 'B', count: 2, capacity: 28 },
      ],
      includedInJumbo: true,
    };

    const slices = computeHallSlices(paper);
    expect(slices).toHaveLength(2);
    expect(slices[0].fromSeat).toBe('URWSCI261003');
    expect(slices[0].toSeat).toBe('URWSCI261043');
    expect(slices[0].students).toHaveLength(3);
    expect(slices[1].fromSeat).toBe('URWSCI261044');
    expect(slices[1].toSeat).toBe('URWSCI261092');
    expect(slices[1].students).toHaveLength(2);

    const summary = getPaperSummaryRows(paper);
    expect(summary).toEqual([
      { fromSeat: 'URWSCI261003', toSeat: 'URWSCI261043', hall: '46-B', count: 3 },
      { fromSeat: 'URWSCI261044', toSeat: 'URWSCI261092', hall: '47-B', count: 2 },
    ]);
    expect(getPaperStrength(paper)).toBe(5);
  });

  it('parses the real BCS HALL.xlsx fixture into 5 hall blocks totaling 211 students', async () => {
    const filePath = path.resolve(process.cwd(), 'sample-data', 'BCS HALL.xlsx');
    const buf = fs.readFileSync(filePath);
    const ab = buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength);

    const parsed = await parseClassExcelForJumbo(ab, 'BCS HALL.xlsx');
    expect(getPaperStrength(parsed)).toBe(211);
    const rows = getPaperSummaryRows(parsed);
    expect(rows).toEqual([
      { hall: 'BT LEC 1-B', fromSeat: 'URWBCS261001', toSeat: 'URWBCS261045', count: 45 },
      { hall: 'BT LEC 2-B', fromSeat: 'URWBCS261046', toSeat: 'URWBCS261089', count: 44 },
      { hall: 'BT LEC 3-B', fromSeat: 'URWBCS261090', toSeat: 'URWBCS261129', count: 40 },
      { hall: 'BT LEC 5-B', fromSeat: 'URWBCS261130', toSeat: 'URWBCS261171', count: 42 },
      { hall: 'BT LEC 6-B', fromSeat: 'URWBCS261172', toSeat: 'URWBCS261211', count: 40 },
    ]);
  });

  it('keeps unassigned PDF classes visible in Jumbo/Daily Report summary instead of hiding them', () => {
    const paper: PaperRecord = {
      id: 'p-unassigned',
      fileName: 'it.pdf',
      className: 'B.Sc. Information Tech.',
      courseCode: 'DSC-1/BIT/T/101',
      courseName: 'Computer Fundamental',
      examTitle: 'End Semester Examination (UG)',
      semesterLine: 'First Year Semester I (Regular)',
      sessionName: 'Morning Session',
      date: '30 October 2026',
      time: '10.00 AM to 11.00 AM',
      facultyLines: SCIENCE_FACULTY_LINES,
      students: [
        { sr: 1, prn: '1', name: 'A', seatNo: 'URWBIT261001' },
        { sr: 2, prn: '2', name: 'B', seatNo: 'URWBIT261067' },
      ],
      assignments: [],
      includedInJumbo: true,
    };
    expect(getPaperSummaryRows(paper)).toEqual([
      { fromSeat: 'URWBIT261001', toSeat: 'URWBIT261067', hall: 'Unassigned', count: 2 },
    ]);
  });

  it('auto-pairs 3 classes (CS 211, DS 125, IT 67) onto Side A & Side B of the same 7 rooms with zero same-class overlap', () => {
    const mkPaper = (id: string, cls: string, prefix: string, n: number): PaperRecord => ({
      id,
      fileName: `${id}.pdf`,
      className: cls,
      courseCode: `DSC-1/${id}/101`,
      courseName: cls,
      examTitle: 'End Semester Examination (UG)',
      semesterLine: 'First Year Semester I (Regular)',
      sessionName: 'Morning Session',
      date: '30 October 2026',
      time: '10.00 AM to 11.00 AM',
      facultyLines: SCIENCE_FACULTY_LINES,
      students: Array.from({ length: n }, (_, i) => ({
        sr: i + 1,
        prn: String(100000 + i),
        name: `STUDENT ${i + 1}`,
        seatNo: `${prefix}${1001 + i}`,
      })),
      assignments: [],
      includedInJumbo: true,
    });

    const input = [
      mkPaper('bcs', 'B.Sc. Computer Sci.', 'URWBCS26', 211),
      mkPaper('bit', 'B.Sc. Information Tech.', 'URWBIT26', 67),
      mkPaper('bds', 'B.Sc. Data Sci.', 'URWBDS26', 125),
    ];

    const assigned = autoAssignAllPapersAB(input, DEOGIRI_HALLS);
    const rooms = buildRoomBenchViews(assigned, DEOGIRI_HALLS);

    // CS (211) fills Side A of 7 rooms; DS (125) + IT (67) = 192 fill Side B of those EXACT same 7 rooms!
    expect(rooms).toHaveLength(7);
    const totalSeated = rooms.reduce((s, r) => s + r.totalStudents, 0);
    expect(totalSeated).toBe(403);

    // Every room must have two DIFFERENT departments on Side A vs Side B
    for (const room of rooms) {
      expect(room.sideADepts).toHaveLength(1);
      expect(room.sideBDepts).toHaveLength(1);
      expect(room.sideADepts[0].className).not.toBe(room.sideBDepts[0].className);
    }
  });

  it('keeps the exact 39 Deogiri halls totaling 1,470 seats per side', () => {
    const total = DEOGIRI_HALLS.reduce((sum, h) => sum + h.capacity, 0);
    expect(DEOGIRI_HALLS).toHaveLength(39);
    expect(total).toBe(1470);
  });
});
