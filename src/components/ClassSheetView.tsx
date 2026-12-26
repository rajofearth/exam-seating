import React from 'react';
import type { PaperRecord } from '../types';
import { computeHallSlices } from '../lib/excelService';

interface ClassSheetViewProps {
  paper: PaperRecord;
  selectedHallId: string | 'all';
}

export const ClassSheetView: React.FC<ClassSheetViewProps> = ({
  paper,
  selectedHallId,
}) => {
  const allSlices = computeHallSlices(paper);
  const visibleSlices =
    selectedHallId === 'all'
      ? allSlices
      : allSlices.filter((s) => s.assignment.id === selectedHallId);

  if (paper.students.length === 0) {
    return (
      <div className="excel-sheet-times mx-auto max-w-[780px] p-10 text-center stroke">
        <p className="font-sans text-[14px] text-[var(--ink-secondary)]">
          Upload a student attendance PDF to preview the formatted Excel sheet here.
        </p>
      </div>
    );
  }

  const colGroup = (
    <colgroup>
      <col style={{ width: '7%' }} />
      <col style={{ width: '17%' }} />
      <col style={{ width: '44%' }} />
      <col style={{ width: '20%' }} />
      <col style={{ width: '12%' }} />
    </colgroup>
  );

  if (allSlices.length === 0) {
    return (
      <div className="print-only-sheet excel-sheet-times mx-auto max-w-[780px] px-7 py-6 shadow-[0_0_0_1px_rgb(0_0_0/0.14),0_4px_16px_rgb(0_0_0/0.06)]">
        <div className="text-center leading-[1.35] mb-3">
          <div className="text-[13px] font-bold">Marathwada Shikshan Prasarak Mandal&apos;s</div>
          <div className="text-[14px] font-bold">DEOGIRI COLLEGE</div>
          <div className="text-[13px]">
            Paper Wise Attendance Sheet {paper.className} ({paper.students.length} students)
          </div>
          <div className="mt-1 flex justify-between text-[12px]">
            <span>Date: {paper.date}</span>
            <span>Time: {paper.time}</span>
            <span>Course Code: {paper.courseCode}</span>
          </div>
          <div className="text-left text-[12px]">Course Name: {paper.courseName}</div>
        </div>

        <table className="excel-grid table-fixed text-[11.5px] leading-[1.35]">
          {colGroup}
          <thead>
            <tr>
              <th className="px-1.5 py-1 text-center font-bold">SR</th>
              <th className="px-1.5 py-1 text-center font-bold">PRN</th>
              <th className="px-2 py-1 text-left font-bold">STUDENT NAME</th>
              <th className="px-1.5 py-1 text-center font-bold">SEAT NO.</th>
              <th className="px-1.5 py-1 text-center font-bold">DESK NO.</th>
            </tr>
          </thead>
          <tbody>
            {paper.students.map((st, idx) => (
              <tr key={st.seatNo}>
                <td className="px-1.5 py-0.5 text-center tabular">{idx + 1}</td>
                <td className="px-1.5 py-0.5 text-center tabular">{st.prn}</td>
                <td className="px-2 py-0.5 text-left break-words">{st.name}</td>
                <td className="px-1.5 py-0.5 text-center tabular">{st.seatNo}</td>
                <td className="px-1.5 py-0.5 text-center"></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    );
  }

  return (
    <div className="print-only-sheet excel-sheet-times mx-auto max-w-[780px] bg-white px-7 py-6 shadow-[0_0_0_1px_rgb(0_0_0/0.14),0_4px_16px_rgb(0_0_0/0.06)]">
      {visibleSlices.map((slice, blockIdx) => (
        <div
          key={slice.assignment.id}
          className={
            blockIdx > 0
              ? 'excel-page-break mt-8 pt-6 border-t-2 border-dashed border-[#d4d4d4] print:mt-0 print:pt-0 print:border-0'
              : ''
          }
        >
          <div className="text-right text-[19px] font-bold leading-tight mb-1">
            Hall No. {slice.label}
          </div>

          <div className="text-center leading-[1.32] mb-2">
            <div className="text-[12px] font-bold">M.S.P. Mandal&apos;s</div>
            <div className="text-[13.5px] font-bold">
              Deogiri College, Chhatrapati Sambhajinagar
            </div>
            <div className="text-[12px] font-bold">{paper.examTitle}</div>
            <div className="text-[11.5px] font-bold">{paper.facultyLines[0]}</div>
            <div className="text-[11.5px] font-bold">{paper.facultyLines[1]}</div>
            <div className="text-[12px] font-bold">{paper.semesterLine}</div>
            <div className="text-[11.5px] font-bold mt-0.5 flex justify-between px-2">
              <span>{paper.sessionName}</span>
              <span>Date : {paper.date}</span>
              <span>Time : {paper.time}</span>
            </div>
            <div className="text-[11.5px] font-bold">
              Class: {paper.className.toUpperCase()}
              <span className="inline-block w-3" />
              Course Code: {paper.courseCode}
              <span className="inline-block w-3" />
              Course Name: {paper.courseName.toUpperCase()}
            </div>
          </div>

          <table className="excel-grid table-fixed text-[11.5px] leading-[1.32]">
            {colGroup}
            <thead>
              <tr>
                <th className="px-1.5 py-1 text-center font-bold">SR</th>
                <th className="px-1.5 py-1 text-center font-bold">PRN</th>
                <th className="px-2 py-1 text-left font-bold">STUDENT NAME</th>
                <th className="px-1.5 py-1 text-center font-bold">SEAT NO.</th>
                <th className="px-1.5 py-1 text-center font-bold">DESK NO.</th>
              </tr>
            </thead>
            <tbody>
              {slice.students.length === 0 ? (
                <tr>
                  <td colSpan={5} className="px-2 py-4 text-center text-[#666] italic">
                    0 students assigned to {slice.label}
                  </td>
                </tr>
              ) : (
                slice.students.map((st, idx) => (
                  <tr key={`${slice.assignment.id}-${st.seatNo}`}>
                    <td className="px-1.5 py-0.5 text-center tabular">{idx + 1}</td>
                    <td className="px-1.5 py-0.5 text-center tabular">{st.prn}</td>
                    <td className="px-2 py-0.5 text-left break-words">{st.name}</td>
                    <td className="px-1.5 py-0.5 text-center tabular">{st.seatNo}</td>
                    <td className="px-1.5 py-0.5 text-center tabular">
                      {slice.deskPrefix}
                      {idx + 1}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      ))}
    </div>
  );
};
