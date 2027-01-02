#!/usr/bin/env python3
"""Reconcile attendance PDFs, a one-sitting plan, and three seating exports."""

from __future__ import annotations

import argparse
import collections
import re
import unicodedata
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Iterable

try:
    import pymupdf
except ImportError:  # PyMuPDF's older import name
    import fitz as pymupdf  # type: ignore[no-redef]

from openpyxl import load_workbook


EXPORTS = (
    "ALL_CLASSES_HALL_SHEETS.xlsx",
    "Daily_Report_Seating.xlsx",
    "SEATING_PLAN_JUMBO.xlsx",
)


def clean(value: Any) -> str:
    """Normalize labels and values while retaining meaningful punctuation."""
    if value is None:
        return ""
    value = unicodedata.normalize("NFKC", str(value))
    return " ".join(value.replace("\xa0", " ").split())


def folded(value: Any) -> str:
    return clean(value).casefold()


def label(value: Any) -> str:
    return re.sub(r"[^a-z0-9]+", "", folded(value))


def course_code(value: Any) -> str:
    text = clean(value)
    # Export labels can prepend descriptive words; source values are a code.
    match = re.search(r"(?i)([A-Z0-9-]+(?:/[A-Z0-9-]+){1,})", text)
    if match:
        return match.group(1).upper()
    return text.split(maxsplit=1)[0].upper() if text else ""


def hall_key(value: Any) -> str:
    """Match the app's hall aliases while preserving room names with spaces."""
    key = re.sub(r"[\s.-]+", "", folded(value)).upper()
    key = re.sub(r"^BIOT", "BT", key)
    key = re.sub(r"^BTSEMINAR", "BTSEM", key)
    key = re.sub(r"^BTLECT", "BTLEC", key)
    key = re.sub(r"^JR(?=\d)", "", key)
    return key


@dataclass(frozen=True)
class Student:
    prn: str
    name: str
    seat: str


def parse_pdf(path: Path) -> tuple[str, list[Student]]:
    doc = pymupdf.open(path)
    try:
        all_text = "\n".join(page.get_text() for page in doc)
        code_match = re.search(r"(?im)^\s*(?:Course\s+)?Code\s*:\s*(\S+)", all_text)
        code = course_code(code_match.group(1)) if code_match else ""
        students: list[Student] = []
        for page in doc:
            words = page.get_text("words")
            header_y = None
            # Locate the table heading to avoid treating titles and page numbers as records.
            for w in words:
                if label(w[4]) == "prn":
                    header_y = w[1]
                    break
            groups: dict[int, list[tuple]] = collections.defaultdict(list)
            for w in words:
                if header_y is None or w[1] > header_y + 5:
                    groups[round(w[1] * 2)].append(w)
            for key in sorted(groups):
                row = sorted(groups[key], key=lambda w: w[0])
                # Column positions vary between exports. The PRN is the long
                # numeric token; the rightmost following token is the seat number.
                prn_ix = next((i for i, w in enumerate(row) if re.fullmatch(r"\d{7,14}", clean(w[4]))), None)
                if prn_ix is None:
                    continue
                prn = clean(row[prn_ix][4])
                tail = [clean(w[4]) for w in row[prn_ix + 1:]]
                if len(tail) < 2 or not re.fullmatch(r"[A-Za-z0-9-]+", tail[-1]):
                    continue
                name = clean(" ".join(tail[:-1]))
                seat = tail[-1]
                if name and seat:
                    students.append(Student(prn, name, seat))
        if not code or not students:
            raise ValueError("attendance table or course code not found")
        return code, students
    finally:
        doc.close()


@dataclass(frozen=True)
class Block:
    program: str
    code: str
    subject: str
    hall: str
    strength: int | None
    count: int | None = None
    first: str = ""
    last: str = ""


def blocks(sheet, exported=False):
    """Carry merged class and subject cells through every hall continuation."""
    result = []
    start = None
    program = detail = ""
    for row in sheet.values:
        if start is None:
            labels = [label(c) for c in row]
            if "class" in labels and "hall" in labels and "strength" in labels:
                start = labels.index("class")
                ranges = "capacity" not in labels
            continue
        cells = row[start:]
        if any(label(c) == "total" for c in cells[:2]):
            total = sum(b.strength or 0 for b in result)
            if not ranges and sum(b.count for b in result) != total:
                raise ValueError("assigned counts and strengths disagree")
            for col in ([2] if ranges else [2, 4]):
                # Input formulas may lack a cached result. Always check export caches.
                if (exported or cells[col] is not None) and cells[col] != total:
                    raise ValueError("incorrect workbook total")
            return result
        if not any(cells) or label(cells[3]) == "from":
            continue
        program = folded(cells[0]) or program
        detail = clean(cells[1]) or detail
        code, subject = detail.split(None, 1)
        strength = int(cells[2]) if cells[2] else None
        values = (program, code.upper(), folded(subject), hall_key(cells[5 if ranges else 3]), strength)
        if ranges:
            result.append(Block(*values, first=clean(cells[3]), last=clean(cells[4])))
        else:
            result.append(Block(*values, count=int(cells[4])))
    raise ValueError("plan header or total missing")


def attendance(sheet):
    """Read each hall section of one exported class, including its own heading."""
    sections = []
    for row in sheet.values:
        first = clean(row[0])
        if first.startswith("Hall No."):
            hall = hall_key(first.removeprefix("Hall No."))
        elif first.startswith("Class:"):
            fields = re.fullmatch(r"Class: (.+?) Course Code: (\S+) Course Name: (.+)", first)
            if not fields:
                raise ValueError("incomplete header")
            program, code, subject = fields.groups()
            sections.append((folded(program), code.upper(), folded(subject), hall, []))
        elif first.isdigit():
            prn, name, seat, desk = map(clean, row[1:5])
            sections[-1][-1].append((Student(prn, name, seat), desk))
    if not sections or any(not section[-1] for section in sections):
        raise ValueError("empty class or hall")
    return sections


def read_book(path, tab=None, exported=False):
    wb = load_workbook(path, data_only=True)
    try:
        return blocks(wb[tab] if tab else wb.active, exported)
    finally:
        wb.close()


def validate(pdf_dir: Path, plan_path: Path, sheet_name: str, export_dir: Path) -> list[str]:
    # Anchor a roster on its first seat. Codes may be shared and PRNs may recur
    # across different classes. Never use the filesystem's sort order as the plan.
    source = {}
    for path in pdf_dir.glob("*.pdf"):
        code, students = parse_pdf(path)
        key = code, students[0].seat
        if key in source:
            return ["duplicate source roster"]
        source[key] = students
    if not source:
        return ["no PDF files found"]
    plan = read_book(plan_path, sheet_name)
    daily = read_book(export_dir / EXPORTS[1], exported=True)
    jumbo = read_book(export_dir / EXPORTS[2], exported=True)
    if not plan or plan != (daily if plan[0].count is not None else jumbo):
        return ["input plan and exported rows differ"]
    wb = load_workbook(export_dir / EXPORTS[0], data_only=True)
    desks = collections.Counter()
    seen = set()
    at = 0
    try:
        for sheet in wb:
            sections = attendance(sheet)
            program, code, subject, _, first_rows = sections[0]
            roster = source.pop((code, first_rows[0][0].seat), None)
            if not roster:
                return ["no matching source PDF for a class"]
            offset = 0
            for i, (cls, paper, title, hall, rows) in enumerate(sections):
                if (cls, paper, title) != (program, code, subject):
                    return ["class heading changes between halls"]
                size = len(rows)
                strength = len(roster) if i == 0 else None
                expected = roster[offset:offset+size]
                if expected != [student for student, _ in rows]:
                    return ["student PRN, name, seat or order differs from PDF"]
                offset += size
                for student, desk in rows:
                    desks[hall] += 1
                    if desk != f"{hall[-1]}{desks[hall]}":
                        return ["desk number or side differs from workbook order"]
                    if student.seat in seen:
                        return ["duplicate seat number"]
                    seen.add(student.seat)
                if at >= min(len(daily), len(jumbo)):
                    return ["missing report row"]
                common = (program, code, subject, hall, strength)
                if daily[at] != Block(*common, count=size):
                    return ["daily report differs from class allocation"]
                if jumbo[at] != Block(*common, first=expected[0].seat, last=expected[-1].seat):
                    return ["jumbo range differs from source PDF"]
                at += 1
            if offset != len(roster):
                return ["missing students from source PDF"]
    finally:
        wb.close()
    if source or at != len(daily) or at != len(jumbo):
        return ["unexpected PDF or report row"]
    return []


def main(argv: Iterable[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("pdf_directory", type=Path)
    parser.add_argument("plan_xlsx", type=Path)
    parser.add_argument("sheet_name")
    parser.add_argument("export_directory", type=Path)
    args = parser.parse_args(argv)
    try:
        errors = validate(args.pdf_directory, args.plan_xlsx, args.sheet_name, args.export_directory)
    except Exception as error:
        # Omit student values from failures.
        errors = [f"invalid input or export ({type(error).__name__})"]
    if errors:
        print(f"FAIL: {len(errors)} validation issue(s)")
        for error in errors:
            print(f"- {error}")
        return 1
    print("PASS: attendance records, plan, hall sheets, report, and jumbo export agree")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
