import React from 'react';
import type { PaperRecord } from '../types';
import { getPaperStrength, getPaperSummaryRows } from '../lib/excelService';

interface JumboSheetViewProps {
  papers: PaperRecord[];
  mode: 'seating-plan' | 'daily-report';
  includeSrNo: boolean;
  sessionName: string;
  date: string;
  time: string;
  semesterLine: string;
  facultyLines: [string, string];
}

export const JumboSheetView: React.FC<JumboSheetViewProps> = ({
  papers,
  mode,
  includeSrNo,
  sessionName,
  date,
  time,
  semesterLine,
  facultyLines,
}) => {
  const isDaily = mode === 'daily-report';

  const activeEntries = papers
    .filter((p) => p.includedInJumbo)
    .map((paper) => ({
      paper,
      strength: getPaperStrength(paper),
      rows: getPaperSummaryRows(paper),
    }))
    .filter((e) => e.rows.length > 0);

  const totalStrength = activeEntries.reduce((sum, e) => sum + e.strength, 0);
  const totalAssigned = activeEntries.reduce(
    (sum, e) => sum + e.rows.reduce((s, r) => s + r.count, 0),
    0
  );

  // Percentage widths strictly sum to 100% so A4 print never overflows or clips right border
  const renderColGroup = () => {
    if (isDaily) {
      return includeSrNo ? (
        <colgroup>
          <col style={{ width: '6%' }} />
          <col style={{ width: '20%' }} />
          <col style={{ width: '36%' }} />
          <col style={{ width: '11%' }} />
          <col style={{ width: '16%' }} />
          <col style={{ width: '11%' }} />
        </colgroup>
      ) : (
        <colgroup>
          <col style={{ width: '21%' }} />
          <col style={{ width: '40%' }} />
          <col style={{ width: '11%' }} />
          <col style={{ width: '17%' }} />
          <col style={{ width: '11%' }} />
        </colgroup>
      );
    }
    return includeSrNo ? (
      <colgroup>
        <col style={{ width: '5%' }} />
        <col style={{ width: '17%' }} />
        <col style={{ width: '26%' }} />
        <col style={{ width: '9%' }} />
        <col style={{ width: '15%' }} />
        <col style={{ width: '15%' }} />
        <col style={{ width: '13%' }} />
      </colgroup>
    ) : (
      <colgroup>
        <col style={{ width: '18%' }} />
        <col style={{ width: '29%' }} />
        <col style={{ width: '9%' }} />
        <col style={{ width: '15.5%' }} />
        <col style={{ width: '15.5%' }} />
        <col style={{ width: '13%' }} />
      </colgroup>
    );
  };

  return (
    <div className="print-only-sheet excel-sheet-calibri mx-auto max-w-[780px] bg-white px-7 py-6 shadow-[0_0_0_1px_rgb(0_0_0/0.14),0_4px_16px_rgb(0_0_0/0.06)]">
      {/* Unified outer bordered container so header and table share exact left/right edges on screen & A4 print */}
      <div className="w-full box-border">
        <div className="border border-black border-b-0 text-center leading-[1.35] pt-2">
          <div className="text-[12.5px]">M.S.P. Mandal&apos;s</div>
          <div className="text-[14.5px] font-bold">
            Deogiri College, Chhatrapati Sambhajinagar
          </div>
          <div className="text-[13px] font-bold">
            Theory End Semester Examination (UG) OCT. / NOV. 2026
          </div>
          <div className="text-[13px] font-bold">SEATING ARRANGEMENT</div>
          <div className="text-[12px] font-bold px-2">{facultyLines[0]}</div>
          <div className="text-[12px] font-bold px-2">{facultyLines[1]}</div>
          <div className="text-[14px] font-bold my-0.5">{semesterLine}</div>
          <div className="bg-[#a6a6a6] border-t border-black py-1 px-4 text-[12px] font-bold flex items-center justify-between gap-2">
            <span>{sessionName}</span>
            <span>Date : {date}</span>
            <span>Time : {time}</span>
          </div>
        </div>

        <table className="excel-grid table-fixed text-[11.5px] leading-[1.3]">
          {renderColGroup()}
          <thead>
            {isDaily ? (
              <tr>
                {includeSrNo && <th className="px-1 py-1.5 text-center font-bold">Sr.</th>}
                <th className="px-1.5 py-1.5 text-center font-bold">Class</th>
                <th className="px-1.5 py-1.5 text-center font-bold">
                  Course Code and Course Name
                </th>
                <th className="px-1 py-1.5 text-center font-bold">Strength</th>
                <th className="px-1.5 py-1.5 text-center font-bold">Hall</th>
                <th className="px-1 py-1.5 text-center font-bold">Capacity</th>
              </tr>
            ) : (
              <>
                <tr>
                  {includeSrNo && (
                    <th rowSpan={2} className="px-1 py-1 text-center font-bold">
                      Sr.
                    </th>
                  )}
                  <th rowSpan={2} className="px-1.5 py-1 text-center font-bold">
                    Class
                  </th>
                  <th rowSpan={2} className="px-1.5 py-1 text-center font-bold">
                    Course Code and Course Name
                  </th>
                  <th rowSpan={2} className="px-1 py-1 text-center font-bold">
                    Strength
                  </th>
                  <th colSpan={2} className="px-1 py-1 text-center font-bold">
                    Seat Numbers
                  </th>
                  <th rowSpan={2} className="px-1.5 py-1 text-center font-bold">
                    Hall
                  </th>
                </tr>
                <tr>
                  <th className="px-1 py-1 text-center font-bold">From</th>
                  <th className="px-1 py-1 text-center font-bold">To</th>
                </tr>
              </>
            )}
          </thead>

          <tbody>
            {activeEntries.length === 0 ? (
              <tr>
                <td
                  colSpan={(isDaily ? 5 : 6) + (includeSrNo ? 1 : 0)}
                  className="px-4 py-8 text-center text-[#666]"
                >
                  No classes with assigned halls yet. Assign halls in Step 1 or add class Excel files on the left.
                </td>
              </tr>
            ) : (
              activeEntries.map((entry, entryIdx) =>
                entry.rows.map((row, rowIdx) => (
                  <tr key={`${entry.paper.id}-${rowIdx}`}>
                    {rowIdx === 0 && (
                      <>
                        {includeSrNo && (
                          <td
                            rowSpan={entry.rows.length}
                            className="px-1 py-1 text-center tabular"
                          >
                            {entryIdx + 1}
                          </td>
                        )}
                        <td
                          rowSpan={entry.rows.length}
                          className="px-1.5 py-1 text-center font-bold break-words"
                        >
                          {entry.paper.className}
                        </td>
                        <td
                          rowSpan={entry.rows.length}
                          className="px-1.5 py-1 text-center break-words"
                        >
                          {entry.paper.courseCode} {entry.paper.courseName}
                        </td>
                        <td
                          rowSpan={entry.rows.length}
                          className="px-1 py-1 text-center font-bold tabular"
                        >
                          {entry.strength}
                        </td>
                      </>
                    )}

                    {isDaily ? (
                      <>
                        <td
                          className={`px-1 py-1 text-center tabular whitespace-nowrap ${
                            row.hall === 'Unassigned' ? 'italic text-[#9a5b13] bg-[#fcf4e6]' : ''
                          }`}
                        >
                          {row.hall}
                        </td>
                        <td className="px-1 py-1 text-center tabular">{row.count}</td>
                      </>
                    ) : (
                      <>
                        <td className="px-1 py-1 text-center tabular whitespace-nowrap text-[11px]">
                          {row.fromSeat}
                        </td>
                        <td className="px-1 py-1 text-center tabular whitespace-nowrap text-[11px]">
                          {row.toSeat}
                        </td>
                        <td
                          className={`px-1 py-1 text-center tabular whitespace-nowrap ${
                            row.hall === 'Unassigned' ? 'italic text-[#9a5b13] bg-[#fcf4e6]' : ''
                          }`}
                        >
                          {row.hall}
                        </td>
                      </>
                    )}
                  </tr>
                ))
              )
            )}
          </tbody>

          <tfoot>
            <tr>
              {includeSrNo && <td className="px-1 py-1.5" />}
              <td className="px-1 py-1.5" />
              <td className="px-1.5 py-1.5 text-center font-bold text-[13px]">TOTAL</td>
              <td className="px-1 py-1.5 text-center font-bold text-[13px] tabular">
                {totalStrength}
              </td>
              {isDaily ? (
                <>
                  <td className="px-1 py-1.5" />
                  <td className="px-1 py-1.5 text-center font-bold text-[13px] tabular">
                    {totalAssigned}
                  </td>
                </>
              ) : (
                <>
                  <td className="px-1 py-1.5" />
                  <td className="px-1 py-1.5" />
                  <td className="px-1 py-1.5" />
                </>
              )}
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  );
};
