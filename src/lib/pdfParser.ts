import * as pdfjsLib from 'pdfjs-dist';
import pdfWorkerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';
import type { PaperRecord, Student } from '../types';
import {
  ARTS_COMMERCE_FACULTY_LINES,
  SCIENCE_FACULTY_LINES,
} from '../data/deogiriData';

pdfjsLib.GlobalWorkerOptions.workerSrc = pdfWorkerUrl;

interface PositionedItem {
  str: string;
  x: number;
  y: number;
  width: number;
}

/**
 * Reconstructs clean horizontal lines from PDF text items.
 * Handles both normal word runs AND per-character split pages (like page 2 of BCS HALL.pdf).
 */
function itemsToLines(items: PositionedItem[]): string[] {
  if (items.length === 0) return [];
  // Sort top-to-bottom (higher y first in PDF coordinates), then left-to-right
  const sorted = [...items].sort((a, b) => {
    if (Math.abs(b.y - a.y) > 3) return b.y - a.y;
    return a.x - b.x;
  });

  const rows: PositionedItem[][] = [];
  for (const item of sorted) {
    const lastRow = rows[rows.length - 1];
    if (!lastRow || Math.abs(lastRow[0].y - item.y) > 3.5) {
      rows.push([item]);
    } else {
      lastRow.push(item);
    }
  }

  return rows
    .map((row) => {
      row.sort((a, b) => a.x - b.x);
      let line = '';
      for (let i = 0; i < row.length; i++) {
        const cur = row[i];
        if (i > 0) {
          const prev = row[i - 1];
          const gap = cur.x - (prev.x + prev.width);
          // Only insert space when there is an actual horizontal gap (prevents splitting per-char letters)
          if (gap > 2.2) {
            line += gap > 14 ? '  ' : ' ';
          }
        }
        line += cur.str;
      }
      return line.replace(/\s+/g, ' ').trim();
    })
    .filter(Boolean);
}

function normalizeDate(raw: string): string {
  const m = raw.match(/(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})/);
  if (!m) return raw.trim();
  const months = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
  ];
  const day = parseInt(m[1], 10);
  const mon = months[parseInt(m[2], 10) - 1] ?? m[2];
  return `${day} ${mon} ${m[3]}`;
}

function inferSemesterLine(headerText: string): string {
  const m = headerText.match(/Sem\.?\s*(I{1,3}|IV|V|VI|[1-6])/i);
  if (!m) return 'First Year Semester I (Regular)';
  const sem = m[1].toUpperCase();
  if (sem === 'I' || sem === '1') return 'First Year Semester I (Regular)';
  if (sem === 'II' || sem === '2') return 'First Year Semester II (Regular)';
  if (sem === 'III' || sem === '3') return 'Second Year Semester III (Regular)';
  if (sem === 'IV' || sem === '4') return 'Second Year Semester IV (Regular)';
  if (sem === 'V' || sem === '5') return 'Third Year Semester V (Regular)';
  if (sem === 'VI' || sem === '6') return 'Third Year Semester VI (Regular)';
  return `Semester ${sem} (Regular)`;
}

function inferClassName(headerText: string, fileName: string): string {
  const m = headerText.match(/Attendance Sheet\s+(.+?)\s+Sem\./i);
  if (m) {
    return m[1]
      .replace(/B\.Sc\.Computer Science/i, 'B.Sc. Computer Sci.')
      .replace(/\s+/g, ' ')
      .trim();
  }
  return fileName.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').trim();
}

export async function parseAttendancePdf(
  source: ArrayBuffer,
  fileName: string
): Promise<PaperRecord> {
  const doc = await pdfjsLib.getDocument({ data: source }).promise;
  const allLines: string[] = [];

  for (let p = 1; p <= doc.numPages; p++) {
    const page = await doc.getPage(p);
    const tc = await page.getTextContent();
    const positioned: PositionedItem[] = [];
    for (const rawItem of tc.items) {
      if (!('str' in rawItem) || !rawItem.str) continue;
      const tr = rawItem.transform;
      positioned.push({
        str: rawItem.str,
        x: tr[4],
        y: tr[5],
        width: rawItem.width || 0,
      });
    }
    allLines.push(...itemsToLines(positioned));
  }

  const headerBlob = allLines.slice(0, 12).join('\n');

  const dateMatch = headerBlob.match(/Date:\s*([0-9A-Za-z\-/. ]+?)(?=\s+Time:|\n|$)/i);
  const timeMatch = headerBlob.match(/Time:\s*([0-9.: ]+(?:AM|PM)\s+To\s+[0-9.: ]+(?:AM|PM))/i);
  const codeMatch = headerBlob.match(/Course Code:\s*([^\n]+?)(?=\s+Course Name:|\n|$)/i);
  const nameMatch = headerBlob.match(/Course Name:\s*([^\n]+)/i);

  const rawDate = dateMatch ? dateMatch[1].trim() : '30-10-2026';
  const rawTime = timeMatch ? timeMatch[1].replace(/\bTo\b/i, 'to').trim() : '10:00 AM to 11.00 AM';
  const courseCode = codeMatch ? codeMatch[1].trim() : 'DSC-1/COURSE/101';
  const courseName = nameMatch ? nameMatch[1].trim() : 'Subject Paper';
  const className = inferClassName(headerBlob, fileName);
  const semesterLine = inferSemesterLine(headerBlob);
  const isAfternoon = /12\.\d+\s*PM|12:\d+\s*PM|[1-5]\.\d+\s*PM|[1-5]:\d+\s*PM/i.test(rawTime);

  // Match student rows: SR (1-4 digits), PRN (8-14 digits), STUDENT NAME, SEAT NO (alphanumeric code)
  const studentRegex = /^(\d{1,4})\s+(\d{7,14})\s+(.+?)\s+([A-Z]{2,}[A-Z0-9]{4,})$/;
  const seenSeats = new Set<string>();
  const students: Student[] = [];

  for (const line of allLines) {
    const m = line.match(studentRegex);
    if (!m) continue;
    const seatNo = m[4].trim();
    if (seenSeats.has(seatNo)) continue;
    seenSeats.add(seatNo);
    students.push({
      sr: parseInt(m[1], 10),
      prn: m[2].trim(),
      name: m[3].trim(),
      seatNo,
    });
  }

  const isArtsOrComm = /\b(B\.A\.|B\.Com|BBA|BCA\s*M|BFSI|Music|Theatre)\b/i.test(className);

  return {
    id: `pdf-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
    fileName,
    className,
    courseCode,
    courseName,
    examTitle: 'End Semester Examination (UG) October/ November-2026',
    semesterLine,
    sessionName: isAfternoon ? 'Afternoon Session' : 'Morning Session',
    date: normalizeDate(rawDate),
    time: rawTime,
    facultyLines: isArtsOrComm ? ARTS_COMMERCE_FACULTY_LINES : SCIENCE_FACULTY_LINES,
    students,
    assignments: [],
    includedInJumbo: true,
  };
}
