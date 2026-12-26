import type { HallMaster } from '../types';

export const SCIENCE_FACULTY_LINES: [string, string] = [
  'B.Sc./B.Sc. Bioinf./B.Sc. Biotech./B.Sc. Forensic Sci./B.Sc. MLT',
  'B.Sc. Comp. Sci./B.Sc. Data Sci./B.Sc. IT/B.Voc. M & A./B.Voc. J & D',
];

export const ARTS_COMMERCE_FACULTY_LINES: [string, string] = [
  'B.A. / B.Voc. Music / B.Voc. Theatre & Stage Craft',
  'B.Com. / B.Com. Banking, Financial Services & Insurance / BCA Management',
];

/**
 * Master room list and per-side seating capacities directly from
 * Daily Report 26 OCT 2026.xlsx -> "HALL CAPACITY" sheet (Total: 1,470 per side).
 */
export const DEOGIRI_HALLS: HallMaster[] = [
  { name: '32', capacity: 25, wing: 'Main' },
  { name: '41', capacity: 40, wing: 'Main' },
  { name: '42', capacity: 47, wing: 'Main' },
  { name: '43', capacity: 32, wing: 'Main' },
  { name: '45', capacity: 26, wing: 'Main' },
  { name: '46', capacity: 29, wing: 'Main' },
  { name: '47', capacity: 28, wing: 'Main' },
  { name: '48', capacity: 28, wing: 'Main' },
  { name: '50', capacity: 25, wing: 'Main' },
  { name: '51', capacity: 30, wing: 'Main' },
  { name: '52', capacity: 45, wing: 'Main' },
  { name: '53', capacity: 45, wing: 'Main' },
  { name: '54', capacity: 29, wing: 'Main' },
  { name: '55', capacity: 31, wing: 'Main' },
  { name: '56', capacity: 28, wing: 'Main' },

  { name: '105', capacity: 34, wing: 'First Floor' },
  { name: '106', capacity: 38, wing: 'First Floor' },
  { name: '107', capacity: 42, wing: 'First Floor' },
  { name: '108', capacity: 30, wing: 'First Floor' },
  { name: '110', capacity: 37, wing: 'First Floor' },
  { name: '111', capacity: 45, wing: 'First Floor' },
  { name: '112', capacity: 39, wing: 'First Floor' },
  { name: '113', capacity: 32, wing: 'First Floor' },

  { name: 'BT SEM 1', capacity: 47, wing: 'BT Building' },
  { name: 'BT SEM 2', capacity: 40, wing: 'BT Building' },
  { name: 'BT LEC 1', capacity: 66, wing: 'BT Building' },
  { name: 'BT LEC 2', capacity: 47, wing: 'BT Building' },
  { name: 'BT LEC 3', capacity: 37, wing: 'BT Building' },
  { name: 'BT LEC 4', capacity: 36, wing: 'BT Building' },
  { name: 'BT LEC 5', capacity: 44, wing: 'BT Building' },
  { name: 'BT LEC 6', capacity: 43, wing: 'BT Building' },

  { name: '127', capacity: 25, wing: 'New Wing' },
  { name: '128', capacity: 40, wing: 'New Wing' },
  { name: '131', capacity: 56, wing: 'New Wing' },
  { name: '132', capacity: 42, wing: 'New Wing' },
  { name: '84', capacity: 30, wing: 'New Wing' },

  { name: 'JR 63', capacity: 39, wing: 'Junior' },
  { name: 'JR 64', capacity: 45, wing: 'Junior' },
  { name: 'JR 65', capacity: 48, wing: 'Junior' },
];

const HALLS_STORAGE_KEY = 'deogiri_exam_halls_v1';

export function loadSavedHalls(): HallMaster[] {
  try {
    const raw = localStorage.getItem(HALLS_STORAGE_KEY);
    if (!raw) return DEOGIRI_HALLS;
    const parsed = JSON.parse(raw);
    if (Array.isArray(parsed) && parsed.length > 0) return parsed;
  } catch {
    // ignore storage failures
  }
  return DEOGIRI_HALLS;
}

export function saveHalls(halls: HallMaster[]): void {
  try {
    localStorage.setItem(HALLS_STORAGE_KEY, JSON.stringify(halls));
  } catch {
    // ignore storage failures
  }
}

export function getHallCapacity(hallName: string, list: HallMaster[] = DEOGIRI_HALLS): number {
  const norm = hallName.trim().toUpperCase().replace(/\s+/g, ' ');
  const found = list.find((h) => h.name.toUpperCase() === norm);
  return found ? found.capacity : 40;
}

export interface SamplePdfItem {
  fileName: string;
  url: string;
}

/**
 * 3-department embedded sample PDFs (CS, IT, Data Science)
 * loaded unassigned so the user runs the real hall assignment + Jumbo workflow.
 */
export const SAMPLE_3_DEPT_PDFS: SamplePdfItem[] = [
  {
    fileName: '07_BCS_Computer_Science_211.pdf',
    url: '/sample/test-pdfs/07_BCS_Computer_Science_211.pdf',
  },
  {
    fileName: '06_BSC_IT_67.pdf',
    url: '/sample/test-pdfs/06_BSC_IT_67.pdf',
  },
  {
    fileName: '05_BSC_Data_Science_125.pdf',
    url: '/sample/test-pdfs/05_BSC_Data_Science_125.pdf',
  },
];
