import ExcelJS from 'exceljs';
import type { HallSlice, PaperRecord, SummaryHallRow } from '../types';
import type { RoomBenchViewData } from './allocator';
import { SCIENCE_FACULTY_LINES } from '../data/deogiriData';

export function computeHallSlices(paper: PaperRecord): HallSlice[] {
  let cursor = 0;
  return paper.assignments.map((assignment) => {
    const slice = paper.students.slice(cursor, cursor + assignment.count);
    cursor += assignment.count;
    return {
      assignment,
      label: `${assignment.hallName}-${assignment.side}`,
      students: slice,
      fromSeat: slice[0]?.seatNo ?? '',
      toSeat: slice[slice.length - 1]?.seatNo ?? '',
      deskPrefix: assignment.side,
    };
  });
}

export function getPaperSummaryRows(paper: PaperRecord): SummaryHallRow[] {
  if (paper.students.length > 0 && paper.assignments.length > 0) {
    return computeHallSlices(paper)
      .filter((s) => s.students.length > 0)
      .map((s) => ({
        fromSeat: s.fromSeat,
        toSeat: s.toSeat,
        hall: s.label,
        count: s.students.length,
      }));
  }
  if (paper.summaryRows && paper.summaryRows.length > 0) {
    return paper.summaryRows;
  }
  // If a PDF is uploaded & checked in Jumbo but halls aren't assigned yet, still show it clearly
  if (paper.students.length > 0) {
    return [
      {
        fromSeat: paper.students[0].seatNo,
        toSeat: paper.students[paper.students.length - 1].seatNo,
        hall: 'Unassigned',
        count: paper.students.length,
      },
    ];
  }
  return [];
}

export function getPaperStrength(paper: PaperRecord): number {
  if (paper.students.length > 0) return paper.students.length;
  if (paper.strengthOverride !== undefined) return paper.strengthOverride;
  return (paper.summaryRows ?? []).reduce((sum, r) => sum + r.count, 0);
}

const THIN_BLACK: Partial<ExcelJS.Borders> = {
  top: { style: 'thin', color: { argb: 'FF000000' } },
  left: { style: 'thin', color: { argb: 'FF000000' } },
  bottom: { style: 'thin', color: { argb: 'FF000000' } },
  right: { style: 'thin', color: { argb: 'FF000000' } },
};

function triggerDownload(buffer: ArrayBuffer, fileName: string) {
  const blob = new Blob([buffer], {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = fileName;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function writeClassSheetToWorksheet(ws: ExcelJS.Worksheet, paper: PaperRecord) {
  ws.columns = [
    { width: 6 },
    { width: 15 },
    { width: 38 },
    { width: 18 },
    { width: 11 },
  ];

  const slices = computeHallSlices(paper).filter((s) => s.students.length > 0);
  let rowIdx = 1;

  slices.forEach((slice, blockIdx) => {
    if (blockIdx > 0) {
      ws.getRow(rowIdx - 1).addPageBreak();
    }

    ws.mergeCells(rowIdx, 1, rowIdx, 5);
    const hallCell = ws.getCell(rowIdx, 1);
    hallCell.value = `Hall No. ${slice.label}`;
    hallCell.font = { name: 'Times New Roman', size: 18, bold: true };
    hallCell.alignment = { horizontal: 'right', vertical: 'middle' };
    ws.getRow(rowIdx).height = 24;
    rowIdx++;

    const headerLines = [
      { text: "M.S.P. Mandal's", size: 11 },
      { text: 'Deogiri College, Chhatrapati Sambhajinagar', size: 12 },
      { text: paper.examTitle, size: 11 },
      { text: paper.facultyLines[0], size: 10 },
      { text: paper.facultyLines[1], size: 10 },
      { text: paper.semesterLine, size: 11 },
      {
        text: `${paper.sessionName}          Date : ${paper.date}          Time : ${paper.time}`,
        size: 10,
      },
      {
        text: `Class: ${paper.className.toUpperCase()}   Course Code: ${paper.courseCode}   Course Name: ${paper.courseName.toUpperCase()}`,
        size: 10,
      },
    ];

    for (const h of headerLines) {
      ws.mergeCells(rowIdx, 1, rowIdx, 5);
      const c = ws.getCell(rowIdx, 1);
      c.value = h.text;
      c.font = { name: 'Times New Roman', size: h.size, bold: true };
      c.alignment = { horizontal: 'center', vertical: 'middle' };
      ws.getRow(rowIdx).height = 17;
      rowIdx++;
    }

    const cols = ['SR', 'PRN', 'STUDENT NAME', 'SEAT NO.', 'DESK NO.'];
    const hdrRow = ws.getRow(rowIdx);
    hdrRow.height = 18;
    cols.forEach((label, ci) => {
      const cell = hdrRow.getCell(ci + 1);
      cell.value = label;
      cell.font = { name: 'Times New Roman', size: 11, bold: true };
      cell.alignment = { horizontal: ci === 2 ? 'left' : 'center', vertical: 'middle' };
      cell.border = THIN_BLACK;
    });
    rowIdx++;

    slice.students.forEach((st, idx) => {
      const r = ws.getRow(rowIdx);
      r.height = 16;
      const values = [idx + 1, st.prn, st.name, st.seatNo, `${slice.deskPrefix}${idx + 1}`];
      values.forEach((v, ci) => {
        const cell = r.getCell(ci + 1);
        cell.value = v;
        cell.font = { name: 'Times New Roman', size: 10 };
        cell.alignment = { horizontal: ci === 2 ? 'left' : 'center', vertical: 'middle' };
        cell.border = THIN_BLACK;
      });
      rowIdx++;
    });
  });
}

/**
 * Exports a single paper's hall-wise desk attendance sheet matching BCS HALL.xlsx.
 */
export async function exportClassSheetXlsx(paper: PaperRecord): Promise<void> {
  const wb = new ExcelJS.Workbook();
  const ws = wb.addWorksheet('Table 1', {
    pageSetup: { paperSize: 9, orientation: 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });
  writeClassSheetToWorksheet(ws, paper);
  const buffer = await wb.xlsx.writeBuffer();
  const safeName = `${paper.className.replace(/[^A-Za-z0-9]+/g, '_').replace(/^_|_$/g, '')}_HALL.xlsx`;
  triggerDownload(buffer as ArrayBuffer, safeName);
}

/**
 * Exports ALL classes' hall-wise desk attendance sheets into one multi-sheet Excel workbook.
 */
export async function exportAllClassSheetsXlsx(papers: PaperRecord[]): Promise<void> {
  const wb = new ExcelJS.Workbook();
  const usedNames = new Set<string>();
  const valid = papers.filter((p) => p.students.length > 0 && p.assignments.length > 0);
  if (valid.length === 0) return;

  for (const paper of valid) {
    let base = paper.className.replace(/[\\/*?:[\]]/g, '').trim().slice(0, 28) || 'Class';
    let name = base;
    let n = 2;
    while (usedNames.has(name)) {
      name = `${base.slice(0, 25)} ${n++}`;
    }
    usedNames.add(name);
    const ws = wb.addWorksheet(name, {
      pageSetup: { paperSize: 9, orientation: 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
    });
    writeClassSheetToWorksheet(ws, paper);
  }

  const buffer = await wb.xlsx.writeBuffer();
  triggerDownload(buffer as ArrayBuffer, 'ALL_CLASSES_HALL_SHEETS.xlsx');
}

/**
 * Exports physical Room-by-Room Side A & Side B bench chart as Excel.
 */
export async function exportRoomPairingXlsx(
  rooms: RoomBenchViewData[],
  sessionInfo: { sessionName: string; date: string; time: string }
): Promise<void> {
  if (rooms.length === 0) return;
  const wb = new ExcelJS.Workbook();
  const ws = wb.addWorksheet('Room A-B Benches', {
    pageSetup: { paperSize: 9, orientation: 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });

  ws.columns = [
    { width: 7 },
    { width: 7 },
    { width: 15 },
    { width: 26 },
    { width: 7 },
    { width: 15 },
    { width: 26 },
  ];

  let rowIdx = 1;
  rooms.forEach((room, rIdx) => {
    if (rIdx > 0) ws.getRow(rowIdx - 1).addPageBreak();

    ws.mergeCells(rowIdx, 1, rowIdx, 7);
    const title = ws.getCell(rowIdx, 1);
    title.value = `Hall No. ${room.hallName}  (${room.totalStudents} students)`;
    title.font = { name: 'Times New Roman', size: 15, bold: true };
    title.alignment = { horizontal: 'right', vertical: 'middle' };
    ws.getRow(rowIdx).height = 22;
    rowIdx++;

    ws.mergeCells(rowIdx, 1, rowIdx, 7);
    const meta = ws.getCell(rowIdx, 1);
    meta.value = `Deogiri College, Chhatrapati Sambhajinagar  |  ${sessionInfo.sessionName}  |  ${sessionInfo.date}  |  ${sessionInfo.time}`;
    meta.font = { name: 'Times New Roman', size: 10, bold: true };
    meta.alignment = { horizontal: 'center', vertical: 'middle' };
    ws.getRow(rowIdx).height = 17;
    rowIdx++;

    const sideALabel =
      room.sideADepts.length > 0
        ? `Side A: ${room.sideADepts.map((d) => `${d.className} (${d.count})`).join(', ')}`
        : 'Side A: Empty';
    const sideBLabel =
      room.sideBDepts.length > 0
        ? `Side B: ${room.sideBDepts.map((d) => `${d.className} (${d.count})`).join(', ')}`
        : 'Side B: Empty';

    ws.mergeCells(rowIdx, 1, rowIdx + 1, 1);
    ws.getCell(rowIdx, 1).value = 'Bench';
    ws.mergeCells(rowIdx, 2, rowIdx, 4);
    ws.getCell(rowIdx, 2).value = sideALabel;
    ws.mergeCells(rowIdx, 5, rowIdx, 7);
    ws.getCell(rowIdx, 5).value = sideBLabel;

    const sub = ['', 'Desk', 'Seat No.', 'Student Name', 'Desk', 'Seat No.', 'Student Name'];
    sub.forEach((label, i) => {
      if (i > 0) ws.getCell(rowIdx + 1, i + 1).value = label;
    });

    for (let rr = rowIdx; rr <= rowIdx + 1; rr++) {
      ws.getRow(rr).height = 18;
      for (let cc = 1; cc <= 7; cc++) {
        const c = ws.getCell(rr, cc);
        c.font = { name: 'Times New Roman', size: 10, bold: true };
        c.alignment = { horizontal: 'center', vertical: 'middle' };
        c.border = THIN_BLACK;
      }
    }
    rowIdx += 2;

    for (let i = 0; i < room.totalBenches; i++) {
      const a = room.sideASeats[i];
      const b = room.sideBSeats[i];
      const r = ws.getRow(rowIdx);
      r.height = 16;
      const vals = [
        i + 1,
        a ? a.deskNo : '',
        a ? a.student.seatNo : '',
        a ? a.student.name : '',
        b ? b.deskNo : '',
        b ? b.student.seatNo : '',
        b ? b.student.name : '',
      ];
      vals.forEach((v, ci) => {
        const cell = r.getCell(ci + 1);
        cell.value = v;
        cell.font = { name: 'Times New Roman', size: 9.5, bold: ci === 0 || ci === 1 || ci === 4 };
        cell.alignment = {
          horizontal: ci === 3 || ci === 6 ? 'left' : 'center',
          vertical: 'middle',
        };
        cell.border = THIN_BLACK;
      });
      rowIdx++;
    }
  });

  const buffer = await wb.xlsx.writeBuffer();
  triggerDownload(buffer as ArrayBuffer, 'ROOM_AB_BENCH_CHART.xlsx');
}

export interface JumboExportOptions {
  mode: 'seating-plan' | 'daily-report';
  includeSrNo: boolean;
  sessionLine: string;
  semesterLine: string;
  facultyLines: [string, string];
}

/**
 * Exports the Jumbo Seating Plan (matching SEATING PLAN_30.10.2026_10 TO 12-15_Science.xlsx)
 * OR the Daily Report (matching Daily Report 26 OCT 2026.xlsx).
 */
export async function exportJumboXlsx(
  papers: PaperRecord[],
  opts: JumboExportOptions
): Promise<void> {
  const wb = new ExcelJS.Workbook();
  const isDaily = opts.mode === 'daily-report';
  const ws = wb.addWorksheet(isDaily ? 'Daily Report' : 'Seating Plan', {
    pageSetup: { paperSize: 9, orientation: 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });

  const srOffset = opts.includeSrNo ? 1 : 0;
  const totalCols = (isDaily ? 5 : 6) + srOffset;

  ws.columns = [
    ...(opts.includeSrNo ? [{ width: 6 }] : []),
    { width: 20 },
    { width: 36 },
    { width: 10 },
    ...(isDaily
      ? [{ width: 15 }, { width: 11 }]
      : [{ width: 16 }, { width: 16 }, { width: 14 }]),
  ];

  const topLines = [
    { text: "M.S.P. Mandal's", size: 11, bold: false },
    { text: 'Deogiri College, Chhatrapati Sambhajinagar', size: 13, bold: true },
    { text: 'Theory End Semester Examination (UG) OCT. / NOV. 2026', size: 12, bold: true },
    { text: 'SEATING ARRANGEMENT', size: 12, bold: true },
    { text: opts.facultyLines[0], size: 11, bold: true },
    { text: opts.facultyLines[1], size: 11, bold: true },
    { text: opts.semesterLine, size: 13, bold: true },
  ];

  let rowIdx = 1;
  for (const line of topLines) {
    ws.mergeCells(rowIdx, 1, rowIdx, totalCols);
    const c = ws.getCell(rowIdx, 1);
    c.value = line.text;
    c.font = { name: 'Calibri', size: line.size, bold: line.bold };
    c.alignment = { horizontal: 'center', vertical: 'middle' };
    ws.getRow(rowIdx).height = 18;
    rowIdx++;
  }

  // Row 8: Grey session bar (#A6A6A6)
  ws.mergeCells(rowIdx, 1, rowIdx, totalCols);
  const sessCell = ws.getCell(rowIdx, 1);
  sessCell.value = opts.sessionLine;
  sessCell.font = { name: 'Calibri', size: 11, bold: true };
  sessCell.alignment = { horizontal: 'center', vertical: 'middle' };
  sessCell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFA6A6A6' } };
  sessCell.border = THIN_BLACK;
  ws.getRow(rowIdx).height = 20;
  rowIdx++;

  // Table headers
  if (isDaily) {
    const headers = [
      ...(opts.includeSrNo ? ['Sr.'] : []),
      'Class',
      'Course Code and Course Name',
      'Strength',
      'Hall',
      'Capacity',
    ];
    const r = ws.getRow(rowIdx);
    r.height = 22;
    headers.forEach((h, i) => {
      const c = r.getCell(i + 1);
      c.value = h;
      c.font = { name: 'Calibri', size: 11, bold: true };
      c.alignment = { horizontal: 'center', vertical: 'middle', wrapText: true };
      c.border = THIN_BLACK;
    });
    rowIdx++;
  } else {
    const r1 = ws.getRow(rowIdx);
    const r2 = ws.getRow(rowIdx + 1);
    r1.height = 22;
    r2.height = 18;

    if (opts.includeSrNo) {
      ws.mergeCells(rowIdx, 1, rowIdx + 1, 1);
      r1.getCell(1).value = 'Sr.';
    }
    ws.mergeCells(rowIdx, 1 + srOffset, rowIdx + 1, 1 + srOffset);
    r1.getCell(1 + srOffset).value = 'Class';

    ws.mergeCells(rowIdx, 2 + srOffset, rowIdx + 1, 2 + srOffset);
    r1.getCell(2 + srOffset).value = 'Course Code and Course Name';

    ws.mergeCells(rowIdx, 3 + srOffset, rowIdx + 1, 3 + srOffset);
    r1.getCell(3 + srOffset).value = 'Strength';

    ws.mergeCells(rowIdx, 4 + srOffset, rowIdx, 5 + srOffset);
    r1.getCell(4 + srOffset).value = 'Seat Numbers';
    r2.getCell(4 + srOffset).value = 'From';
    r2.getCell(5 + srOffset).value = 'To';

    ws.mergeCells(rowIdx, 6 + srOffset, rowIdx + 1, 6 + srOffset);
    r1.getCell(6 + srOffset).value = 'Hall';

    for (let rr = rowIdx; rr <= rowIdx + 1; rr++) {
      for (let cc = 1; cc <= totalCols; cc++) {
        const cell = ws.getCell(rr, cc);
        cell.font = { name: 'Calibri', size: 11, bold: true };
        cell.alignment = { horizontal: 'center', vertical: 'middle', wrapText: true };
        cell.border = THIN_BLACK;
      }
    }
    rowIdx += 2;
  }

  const dataStartRow = rowIdx;
  let srCounter = 0;

  for (const paper of papers) {
    if (!paper.includedInJumbo) continue;
    const rows = getPaperSummaryRows(paper);
    if (rows.length === 0) continue;

    srCounter++;
    const startRow = rowIdx;
    const endRow = rowIdx + rows.length - 1;
    const strength = getPaperStrength(paper);

    rows.forEach((hr, idx) => {
      const r = ws.getRow(rowIdx);
      r.height = 18;
      if (idx === 0) {
        if (opts.includeSrNo) r.getCell(1).value = srCounter;
        r.getCell(1 + srOffset).value = paper.className;
        r.getCell(2 + srOffset).value = `${paper.courseCode}  ${paper.courseName}`;
        r.getCell(3 + srOffset).value = strength;
      }
      if (isDaily) {
        r.getCell(4 + srOffset).value = hr.hall;
        r.getCell(5 + srOffset).value = hr.count;
      } else {
        r.getCell(4 + srOffset).value = hr.fromSeat;
        r.getCell(5 + srOffset).value = hr.toSeat;
        r.getCell(6 + srOffset).value = hr.hall;
      }

      for (let cc = 1; cc <= totalCols; cc++) {
        const cell = r.getCell(cc);
        const isBoldCol = cc === 1 + srOffset || cc === 3 + srOffset;
        cell.font = { name: 'Calibri', size: 11, bold: isBoldCol };
        cell.alignment = { horizontal: 'center', vertical: 'middle', wrapText: true };
        cell.border = THIN_BLACK;
      }
      rowIdx++;
    });

    if (rows.length > 1) {
      if (opts.includeSrNo) ws.mergeCells(startRow, 1, endRow, 1);
      ws.mergeCells(startRow, 1 + srOffset, endRow, 1 + srOffset);
      ws.mergeCells(startRow, 2 + srOffset, endRow, 2 + srOffset);
      ws.mergeCells(startRow, 3 + srOffset, endRow, 3 + srOffset);
    }
  }

  const dataEndRow = Math.max(dataStartRow, rowIdx - 1);
  const strengthColLetter = String.fromCharCode(64 + 3 + srOffset);
  const capColLetter = String.fromCharCode(64 + 5 + srOffset);

  const totalRow = ws.getRow(rowIdx);
  totalRow.height = 22;
  totalRow.getCell(2 + srOffset).value = 'TOTAL';
  totalRow.getCell(3 + srOffset).value = {
    formula: `SUM(${strengthColLetter}${dataStartRow}:${strengthColLetter}${dataEndRow})`,
  };
  if (isDaily) {
    totalRow.getCell(5 + srOffset).value = {
      formula: `SUM(${capColLetter}${dataStartRow}:${capColLetter}${dataEndRow})`,
    };
  }
  for (let cc = 1; cc <= totalCols; cc++) {
    const cell = totalRow.getCell(cc);
    cell.font = { name: 'Calibri', size: 12, bold: true };
    cell.alignment = { horizontal: 'center', vertical: 'middle' };
    cell.border = THIN_BLACK;
  }

  const buffer = await wb.xlsx.writeBuffer();
  const outName = isDaily
    ? 'Daily_Report_Seating.xlsx'
    : 'SEATING_PLAN_JUMBO.xlsx';
  triggerDownload(buffer as ArrayBuffer, outName);
}

function cellToText(val: unknown): string {
  if (val === null || val === undefined) return '';
  if (typeof val === 'string' || typeof val === 'number' || typeof val === 'boolean') {
    return String(val).trim();
  }
  if (typeof val === 'object') {
    const obj = val as Record<string, unknown>;
    if (Array.isArray(obj.richText)) {
      return obj.richText.map((part: { text?: string }) => part.text ?? '').join('').trim();
    }
    if (typeof obj.text === 'string') return obj.text.trim();
    if (obj.result !== undefined) return cellToText(obj.result);
  }
  return '';
}

/**
 * Parses an already-generated class hall Excel file (like BCS HALL.xlsx)
 * so users can drop existing Excel files straight into the Jumbo builder!
 */
export async function parseClassExcelForJumbo(
  buffer: ArrayBuffer,
  fileName: string
): Promise<PaperRecord> {
  const wb = new ExcelJS.Workbook();
  await wb.xlsx.load(buffer);
  const ws = wb.worksheets[0];

  let className = fileName.replace(/\.xlsx?$/i, '');
  let courseCode = '';
  let courseName = '';
  let date = '30 October 2026';
  let time = '10:00 AM to 11.00 AM';

  let currentHall = '';
  let currentSeats: string[] = [];
  const summaryRows: SummaryHallRow[] = [];

  const flushHall = () => {
    if (currentHall && currentSeats.length > 0) {
      summaryRows.push({
        hall: currentHall,
        fromSeat: currentSeats[0],
        toSeat: currentSeats[currentSeats.length - 1],
        count: currentSeats.length,
      });
    }
    currentSeats = [];
  };

  ws.eachRow((row) => {
    const first = cellToText(row.getCell(1).value);
    if (/^Hall\s*No\.?/i.test(first)) {
      flushHall();
      currentHall = first.replace(/^Hall\s*No\.?\s*/i, '').trim();
      return;
    }
    if (/Class:/i.test(first)) {
      const cm = first.match(/Class:\s*(.+?)\s+Course Code:/i);
      const codeM = first.match(/Course Code:\s*(\S+)/i);
      const nameM = first.match(/Course Name:\s*(.+)$/i);
      if (cm) className = cm[1].trim();
      if (codeM) courseCode = codeM[1].trim();
      if (nameM) courseName = nameM[1].trim();
      return;
    }
    if (/Date\s*:/i.test(first)) {
      const dm = first.match(/Date\s*:\s*(.+?)(?=\s+Time|$)/i);
      const tm = first.match(/Time\s*:\s*(.+)$/i);
      if (dm) date = dm[1].trim();
      if (tm) time = tm[1].trim();
      return;
    }
    const srNum = Number(first);
    const seat = cellToText(row.getCell(4).value);
    if (!Number.isNaN(srNum) && srNum > 0 && /^[A-Z]{2,}[A-Z0-9]{4,}$/.test(seat)) {
      currentSeats.push(seat);
    }
  });
  flushHall();

  const total = summaryRows.reduce((s, r) => s + r.count, 0);

  return {
    id: `xlsx-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
    fileName,
    className,
    courseCode: courseCode || 'IMPORTED',
    courseName: courseName || fileName,
    examTitle: 'End Semester Examination (UG) October/ November-2026',
    semesterLine: 'First Year Semester I (Regular)',
    sessionName: 'Morning Session',
    date,
    time,
    facultyLines: SCIENCE_FACULTY_LINES,
    students: [],
    assignments: [],
    includedInJumbo: true,
    strengthOverride: total,
    summaryRows,
  };
}
