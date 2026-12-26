export type HallSide = 'A' | 'B';

export interface Student {
  sr: number;
  prn: string;
  name: string;
  seatNo: string;
}

export interface HallMaster {
  name: string;
  capacity: number;
  wing: 'Main' | 'First Floor' | 'BT Building' | 'New Wing' | 'Junior';
}

export interface HallAssignment {
  id: string;
  hallName: string;
  side: HallSide;
  count: number;
  capacity: number;
}

export interface HallSlice {
  assignment: HallAssignment;
  label: string; // e.g. "BT LEC 1-B"
  students: Student[];
  fromSeat: string;
  toSeat: string;
  deskPrefix: HallSide;
}

export interface SummaryHallRow {
  fromSeat: string;
  toSeat: string;
  hall: string;
  count: number;
}

export interface PaperRecord {
  id: string;
  fileName: string;
  className: string;
  courseCode: string;
  courseName: string;
  examTitle: string;
  semesterLine: string;
  sessionName: string;
  date: string;
  time: string;
  facultyLines: [string, string];
  students: Student[];
  assignments: HallAssignment[];
  includedInJumbo: boolean;
  /** Used when a paper is loaded as a summary-only record (e.g. from sample session or imported Excel) */
  summaryRows?: SummaryHallRow[];
  strengthOverride?: number;
}
