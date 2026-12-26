import React from 'react';
import type { RoomBenchViewData } from '../lib/allocator';

interface RoomPairingViewProps {
  rooms: RoomBenchViewData[];
  selectedRoomName: string | 'all';
  sessionName: string;
  date: string;
  time: string;
}

export const RoomPairingView: React.FC<RoomPairingViewProps> = ({
  rooms,
  selectedRoomName,
  sessionName,
  date,
  time,
}) => {
  const visible =
    selectedRoomName === 'all'
      ? rooms
      : rooms.filter((r) => r.hallName === selectedRoomName);

  if (visible.length === 0) {
    return (
      <div className="excel-sheet-times mx-auto max-w-[780px] p-10 text-center stroke">
        <p className="font-sans text-[14px] text-[var(--ink-secondary)]">
          Click Auto-assign all (A &amp; B) on the left to pair departments side-by-side in each hall.
        </p>
      </div>
    );
  }

  return (
    <div className="print-only-sheet excel-sheet-times mx-auto max-w-[780px] bg-white px-7 py-6 shadow-[0_0_0_1px_rgb(0_0_0/0.14),0_4px_16px_rgb(0_0_0/0.06)]">
      {visible.map((room, rIdx) => {
        const sideALabel =
          room.sideADepts.length > 0
            ? room.sideADepts.map((d) => `${d.className} (${d.count})`).join(', ')
            : 'Empty';
        const sideBLabel =
          room.sideBDepts.length > 0
            ? room.sideBDepts.map((d) => `${d.className} (${d.count})`).join(', ')
            : 'Empty';

        return (
          <div
            key={room.hallName}
            className={
              rIdx > 0
                ? 'excel-page-break mt-8 pt-6 border-t-2 border-dashed border-[#d4d4d4] print:mt-0 print:pt-0 print:border-0'
                : ''
            }
          >
            <div className="flex items-baseline justify-between mb-1">
              <div className="text-[12px] font-bold">
                Total: {room.totalStudents} students (Cap {room.capacity}/side)
              </div>
              <div className="text-[19px] font-bold">Hall No. {room.hallName}</div>
            </div>

            <div className="text-center leading-[1.3] mb-2">
              <div className="text-[12px] font-bold">M.S.P. Mandal&apos;s</div>
              <div className="text-[13.5px] font-bold">
                Deogiri College, Chhatrapati Sambhajinagar
              </div>
              <div className="text-[12px] font-bold">
                Hall Bench Seating Chart (Side A &amp; Side B)
              </div>
              <div className="text-[11.5px] font-bold mt-0.5 flex justify-between px-2">
                <span>{sessionName}</span>
                <span>Date : {date}</span>
                <span>Time : {time}</span>
              </div>
            </div>

            <table className="excel-grid table-fixed text-[11px] leading-[1.3]">
              <colgroup>
                <col style={{ width: '6%' }} />
                <col style={{ width: '7%' }} />
                <col style={{ width: '16%' }} />
                <col style={{ width: '24%' }} />
                <col style={{ width: '7%' }} />
                <col style={{ width: '16%' }} />
                <col style={{ width: '24%' }} />
              </colgroup>
              <thead>
                <tr>
                  <th rowSpan={2} className="px-1 py-1 text-center font-bold">
                    Bench
                  </th>
                  <th colSpan={3} className="px-1.5 py-1 text-center font-bold bg-[#f5f5f5]">
                    Side A: {sideALabel}
                  </th>
                  <th colSpan={3} className="px-1.5 py-1 text-center font-bold bg-[#efefef]">
                    Side B: {sideBLabel}
                  </th>
                </tr>
                <tr>
                  <th className="px-1 py-1 text-center font-bold">Desk</th>
                  <th className="px-1 py-1 text-center font-bold">Seat No.</th>
                  <th className="px-1.5 py-1 text-left font-bold">Student Name</th>
                  <th className="px-1 py-1 text-center font-bold">Desk</th>
                  <th className="px-1 py-1 text-center font-bold">Seat No.</th>
                  <th className="px-1.5 py-1 text-left font-bold">Student Name</th>
                </tr>
              </thead>
              <tbody>
                {Array.from({ length: room.totalBenches }, (_, idx) => {
                  const a = room.sideASeats[idx];
                  const b = room.sideBSeats[idx];
                  return (
                    <tr key={`${room.hallName}-bench-${idx}`}>
                      <td className="px-1 py-0.5 text-center font-bold tabular">{idx + 1}</td>
                      <td className="px-1 py-0.5 text-center font-bold tabular">
                        {a ? a.deskNo : '—'}
                      </td>
                      <td className="px-1 py-0.5 text-center tabular">
                        {a ? a.student.seatNo : '—'}
                      </td>
                      <td className="px-1.5 py-0.5 text-left break-words">
                        {a ? a.student.name : ''}
                      </td>
                      <td className="px-1 py-0.5 text-center font-bold tabular">
                        {b ? b.deskNo : '—'}
                      </td>
                      <td className="px-1 py-0.5 text-center tabular">
                        {b ? b.student.seatNo : '—'}
                      </td>
                      <td className="px-1.5 py-0.5 text-left break-words">
                        {b ? b.student.name : ''}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        );
      })}
    </div>
  );
};
