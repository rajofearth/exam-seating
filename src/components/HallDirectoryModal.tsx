import React, { useState } from 'react';
import { ArrowCounterClockwise, Plus, Trash, X } from '@phosphor-icons/react';
import type { HallMaster } from '../types';
import { DEOGIRI_HALLS } from '../data/deogiriData';

interface HallDirectoryModalProps {
  halls: HallMaster[];
  onChange: (next: HallMaster[]) => void;
  onClose: () => void;
}

export const HallDirectoryModal: React.FC<HallDirectoryModalProps> = ({
  halls,
  onChange,
  onClose,
}) => {
  const [newName, setNewName] = useState('');
  const [newCap, setNewCap] = useState('40');
  const [newWing, setNewWing] = useState<HallMaster['wing']>('BT Building');

  const totalPerSide = halls.reduce((sum, h) => sum + h.capacity, 0);

  const handleAdd = (e: React.FormEvent) => {
    e.preventDefault();
    const clean = newName.trim();
    const cap = Math.max(1, parseInt(newCap, 10) || 30);
    if (!clean) return;
    if (halls.some((h) => h.name.toUpperCase() === clean.toUpperCase())) return;
    onChange([...halls, { name: clean, capacity: cap, wing: newWing }]);
    setNewName('');
    setNewCap('40');
  };

  const updateCapacity = (index: number, cap: number) => {
    const next = halls.map((h, i) =>
      i === index ? { ...h, capacity: Math.max(1, cap) } : h
    );
    onChange(next);
  };

  const removeHall = (index: number) => {
    onChange(halls.filter((_, i) => i !== index));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4">
      <div className="flex max-h-[85vh] w-full max-w-[640px] flex-col rounded-xl bg-white shadow-[0_0_0_1px_rgb(0_0_0/0.12),0_16px_40px_rgb(0_0_0/0.16)]">
        <div className="flex items-center justify-between px-5 py-4 border-b border-[var(--stroke)]">
          <div>
            <h2 className="text-[16px] font-semibold text-[var(--ink)]">
              Hall capacity directory
            </h2>
            <p className="text-[12px] text-[var(--ink-secondary)] tabular">
              {halls.length} rooms, {totalPerSide.toLocaleString('en-IN')} seats per side (A and B)
            </p>
          </div>
          <div className="flex items-center gap-1.5">
            <button
              type="button"
              onClick={() => onChange(DEOGIRI_HALLS)}
              title="Reset to Deogiri default rooms"
              className="inline-flex h-8 items-center gap-1 rounded-md px-2.5 text-[12px] font-medium text-[var(--ink-secondary)] hover:bg-[var(--hover)] hover:text-[var(--ink)]"
            >
              <ArrowCounterClockwise size={14} />
              Reset defaults
            </button>
            <button
              type="button"
              onClick={onClose}
              aria-label="Close"
              className="grid h-8 w-8 place-items-center rounded-md text-[var(--ink-secondary)] hover:bg-[var(--hover)] hover:text-[var(--ink)]"
            >
              <X size={16} weight="bold" />
            </button>
          </div>
        </div>

        <form
          onSubmit={handleAdd}
          className="flex flex-wrap items-center gap-2 bg-[var(--surface-alt)] px-5 py-3 border-b border-[var(--stroke)]"
        >
          <input
            type="text"
            placeholder="Hall name (e.g. 57 or BT LEC 7)"
            value={newName}
            onChange={(e) => setNewName(e.target.value)}
            className="h-8 flex-1 min-w-[160px] rounded-md bg-white px-2.5 text-[13px] stroke-strong focus:outline-2 focus:outline-[var(--accent)]"
          />
          <select
            value={newWing}
            onChange={(e) => setNewWing(e.target.value as HallMaster['wing'])}
            className="h-8 rounded-md bg-white px-2 text-[13px] stroke-strong focus:outline-2 focus:outline-[var(--accent)]"
          >
            <option value="Main">Main</option>
            <option value="First Floor">First Floor</option>
            <option value="BT Building">BT Building</option>
            <option value="New Wing">New Wing</option>
            <option value="Junior">Junior</option>
          </select>
          <input
            type="number"
            min={1}
            max={200}
            value={newCap}
            onChange={(e) => setNewCap(e.target.value)}
            className="h-8 w-20 rounded-md bg-white px-2.5 text-right text-[13px] tabular stroke-strong focus:outline-2 focus:outline-[var(--accent)]"
          />
          <button
            type="submit"
            className="inline-flex h-8 items-center gap-1.5 rounded-md bg-[var(--accent)] px-3 text-[13px] font-medium text-white hover:bg-[var(--accent-hover)]"
          >
            <Plus size={14} weight="bold" />
            Add room
          </button>
        </form>

        <div className="flex-1 overflow-y-auto">
          <table className="w-full border-collapse text-[13px]">
            <thead className="sticky top-0 bg-[var(--surface-alt)] text-[12px] text-[var(--ink-muted)]">
              <tr className="border-b border-[var(--stroke)]">
                <th className="px-5 py-2 text-left font-medium">Hall</th>
                <th className="px-3 py-2 text-left font-medium">Wing</th>
                <th className="px-3 py-2 text-right font-medium">Capacity / side</th>
                <th className="w-12 px-3 py-2" />
              </tr>
            </thead>
            <tbody>
              {halls.map((h, i) => (
                <tr
                  key={h.name}
                  className="border-b border-[var(--stroke)] last:border-b-0 hover:bg-[var(--surface-alt)]"
                >
                  <td className="px-5 py-2 font-medium">{h.name}</td>
                  <td className="px-3 py-2 text-[var(--ink-secondary)]">{h.wing}</td>
                  <td className="px-3 py-2 text-right">
                    <input
                      type="number"
                      min={1}
                      max={200}
                      value={h.capacity}
                      onChange={(e) => updateCapacity(i, parseInt(e.target.value, 10) || 1)}
                      className="h-7 w-16 rounded bg-white px-2 text-right tabular stroke-strong focus:outline-2 focus:outline-[var(--accent)]"
                    />
                  </td>
                  <td className="px-3 py-2 text-right">
                    <button
                      type="button"
                      onClick={() => removeHall(i)}
                      aria-label={`Remove ${h.name}`}
                      className="grid h-7 w-7 place-items-center rounded text-[var(--ink-muted)] hover:bg-[var(--hover)] hover:text-[var(--ink)]"
                    >
                      <Trash size={14} />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
};
