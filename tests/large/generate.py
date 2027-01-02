#!/usr/bin/env python3
"""Build deterministic, synthetic Deogiri attendance PDFs and a 3-sitting plan."""
from __future__ import annotations

import argparse
import json
import random
import re
import subprocess
from datetime import date
from pathlib import Path

import pymupdf
from openpyxl import Workbook, load_workbook
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side

ROOT = Path(__file__).resolve().parents[2]
PROGRAMMES_FILE = Path(__file__).with_name("programmes.json")
DEFAULT_OUTPUT = Path.home() / "Downloads" / "Deogiri Load Test"
SHEET_NAMES = ("TEST1", "Sheet2", "Sheet3")
SESSION_COUNTS = (167, 167, 166)
STUDENTS_PER_SESSION = 2000
SEED = 20270102

GIVEN = "Aarav Advait Akash Amruta Aniket Anjali Arjun Ashwini Bhakti Chetan Deepa Devika Gauri Harsh Isha Jayesh Kalyani Kiran Komal Madhav Manasi Nikhil Pooja Pranav Priya Rohan Rohit Sakshi Sameer Sneha Tanvi Tejas Vaishnavi Varun Yash".split()
MIDDLE = "Ajit Anil Arun Ashok Balaji Bharat Bhaskar Dattatray Deepak Ganesh Gopal Govind Jagannath Kailas Madhukar Mahesh Nagesh Narayan Prakash Pramod Rajendra Ramesh Sachin Sanjay Shankar Shivaji Suresh Vijay Vinayak Vishwanath Vithal".split()
SURNAME = "Adhav Bansode Bhalerao Chavan Deshmukh Gaikwad Gawande Jadhav Kale Kamble Kapse Kendre Kharat Kulkarni Mahajan Mane More Patil Pawar Rathod Shinde Sonawane Waghmare".split()

SUBJECT_CODES = {
    "Chemistry in Everyday Life": "CHE", "Office Productivty Skills": "COM",
    "Fundamentals of Enterpreneurship - I": "COMM", "Chemical Aspects of Environment": "ENV",
    "Agricultural Microbiology": "MIC", "Public Health and Hygiene": "ZOO",
    "Psychology of Addictions": "PSY", "Writing Skills": "ENG",
    "Hindi Film Geet - Aswad Aur Samiksha": "HIN", "History of Ideas": "HIS",
    "Indian Culinary Art": "HOM", "Sahityavishkar-1": "MAR",
    "Introduction to Instrumental Studies - I": "MUS",
    "Government & Politics of Maharashtra": "POL", "Kirtan (Varkari Sampraday) - I": "BMU",
    "History of Animation": "BMA",
}
PAPER_FAMILIES = ("GE/OE-1", "SEC", "AEC", "DSC", "DSE", "OE")
SUFFIXES = ("103", "105", "203", "205", "303", "305", "403", "405", "503", "505", "603", "605")
ROMANS = ("I", "II", "III", "IV", "V", "VI")
DATES = (date(2026, 11, 16), date(2026, 11, 16), date(2026, 11, 17))
TIMES = (("10.00 AM", "11.00 AM"), ("02.00 PM", "03.00 PM"), ("10.00 AM", "11.00 AM"))


def load_programmes():
    return json.loads(PROGRAMMES_FILE.read_text(encoding="utf-8-sig"))["programmes"]


def build_subject_codes(programmes):
    by_name, used = {}, {}
    for programme in programmes:
        for subject in programme["subjects"]:
            if subject in by_name:
                continue
            candidate = SUBJECT_CODES.get(subject) or re.sub(r"[^A-Z]", "", subject.upper())[:3].ljust(3, "X")
            owner = used.get(candidate)
            if owner is not None and owner != subject:
                root = candidate[:2]
                suffix = 2
                while f"{root}{suffix}" in used:
                    suffix += 1
                candidate = f"{root}{suffix}"
            used[candidate] = subject
            by_name[subject] = candidate
    return by_name


def course_code(programme, subject_index, variant, subject_codes):
    subject = programme["subjects"][subject_index]
    code = subject_codes[subject]
    family = "DSC-1" if programme["class"].startswith("M") else PAPER_FAMILIES[variant % len(PAPER_FAMILIES)]
    return f"{family}/{code}/{SUFFIXES[variant]}"


def make_papers(programmes, subject_codes):
    papers = []
    used_pairs = set()
    # Cycle through programmes to cover each one before repeating a subject.
    for variant in range(len(SUFFIXES)):
        for subject_index in range(4):
            for programme in programmes:
                if subject_index >= len(programme["subjects"]):
                    continue
                code = course_code(programme, subject_index, variant, subject_codes)
                key = programme["class"], code
                if key in used_pairs:
                    continue
                used_pairs.add(key)
                papers.append({
                    "programme": programme,
                    "class": programme["class"],
                    "course_code": code,
                    "course_name": programme["subjects"][subject_index],
                    "subject_key": re.sub(r"\W+", "", programme["subjects"][subject_index]).casefold(),
                })
                if len(papers) == 500:
                    return papers
    raise RuntimeError(f"only built {len(papers)} distinct class/course pairs")


def strengths(count, total, rng):
    # Repeater and small elective rosters coexist with full regular sections.
    vals = []
    for index in range(count):
        if index % 47 == 0:
            vals.append(rng.randint(38, 55))
        elif index % 13 == 0:
            vals.append(rng.randint(2, 6))
        elif index % 11 == 0:
            vals.append(rng.randint(20, 29))
        else:
            vals.append(rng.randint(8, 17))
    delta = total - sum(vals)
    # Spread the correction over multiple files while keeping every roster valid.
    while delta:
        candidates = list(range(count))
        rng.shuffle(candidates)
        moved = False
        for i in candidates:
            room = (30 - vals[i]) if delta > 0 else (vals[i] - 2)
            if room <= 0:
                continue
            step = min(room, abs(delta), rng.randint(1, 7))
            vals[i] += step if delta > 0 else -step
            delta += -step if delta > 0 else step
            moved = True
            if not delta:
                break
        if not moved:
            raise RuntimeError("could not balance sitting strength")
    return vals


def display_name(rng):
    return f"{rng.choice(SURNAME)} {rng.choice(GIVEN)} {rng.choice(MIDDLE)}".upper()


def make_students(paper, strength, session_index, serial, rng):
    students = []
    prefix = paper["programme"]["prefix"]
    for local in range(strength):
        student_number = serial + local
        students.append({
            "sr": local + 1,
            "prn": f"2527{student_number:06d}",
            "name": display_name(rng),
            "seat": f"{'URW' if session_index != 1 else 'UBW'}{prefix}26{student_number:04d}",
        })
    return students


def default_halls():
    # Use the published register, independent of local hall edits or student files.
    raw = subprocess.check_output(
        ["php", "-r", "require 'src/data.php'; echo json_encode(defaultDeogiriHalls());"], cwd=ROOT)
    return json.loads(raw)


def seat_sitting(papers, halls):
    # Pack in workbook order. The index on each side is the actual desk offset.
    occupied = {(h["name"], side): [] for h in halls for side in "AB"}
    totals = {"A": 0, "B": 0}
    for paper in papers:
        size = paper["strength"]
        subject = paper["subject_key"]
        choices = []
        for hall in halls:
            room = hall["name"]
            for side, opposite in (("A", "B"), ("B", "A")):
                start = len(occupied[room, side])
                free = hall["capacity"] - start - size
                if free < 0 or subject in occupied[room, opposite][start:start+size]:
                    continue
                choices.append((totals[side], free, room, side))
        if not choices:
            raise ValueError("No hall can fit this class without seating identical papers together")
        _, _, room, side = min(choices)
        occupied[room, side].extend([subject] * size)
        paper["hall"] = room if room == "84-B" and side == "B" else f"{room}-{side}"
        totals[side] += size
    return totals


def write_pdf(path, paper, students, session_index):
    start, end = TIMES[session_index]
    semester = ROMANS[int(paper["course_code"].split("/")[-1][0]) - 1]
    doc = pymupdf.open()
    for offset in range(0, len(students), 25):
        page = doc.new_page(width=595, height=842)
        lines = [
            "TEST DATA ONLY - FULLY SYNTHETIC",
            "Marathwada Shikshan Prasarak Mandal's",
            "DEOGIRI COLLEGE",
            f"Paper Wise Attendance Sheet {paper['class']} Sem {semester} OCT/NOV 2026" + (" (Repeater)" if session_index == 1 else ""),
            f"Date: {DATES[session_index]:%d-%m-%Y}    Time: {start} To {end}",
            ("Code: " if session_index == 1 else "Course Code: ") + paper["course_code"],
            ("Subject: " if session_index == 1 else "Course Name: ") + paper["course_name"],
        ]
        for i, line in enumerate(lines):
            font = "hebo" if i in (0, 2, 3) else "helv"
            width = pymupdf.get_text_length(line, fontsize=10, fontname=font)
            page.insert_text(((595-width)/2 if i < 4 else 32, 39+i*19), line, fontsize=10, fontname=font)
        columns = (32, 65, 151, 364, 493, 563)
        rows = [("SR", "PRN", "STUDENT NAME", "SEAT NO.", "DESK NO.")]
        rows.extend((str(st["sr"]), st["prn"], st["name"], st["seat"], "") for st in students[offset:offset+25])
        grid = page.new_shape()
        for i, values in enumerate(rows):
            y = 174 + 24*i
            grid.draw_line((32,y), (563,y))
            for x, text in zip(columns, values):
                if text:
                    page.insert_text((x+5, y+16), text, fontsize=9, fontname="helv" if i else "hebo")
        bottom = 174 + 24*len(rows)
        grid.draw_line((32,bottom), (563,bottom))
        for x in columns:
            grid.draw_line((x,174), (x,bottom))
        grid.finish(width=0.55)
        grid.commit()
    doc.save(path, garbage=4, deflate=True)
    doc.close()


def write_plan(path, sessions):
    # Recreate the TEST1 layout in a clean workbook, including merged class labels.
    wb = Workbook()
    wb.remove(wb.active)
    edge = Side(style="thin", color="777777")
    for index, (name, papers) in enumerate(zip(SHEET_NAMES, sessions)):
        sheet = wb.create_sheet(name)
        start, end = TIMES[index]
        period = "Afternoon" if index == 1 else "Morning"
        headings = [
            "M.S.P. Mandal's", "Deogiri College, Chhatrapati Sambhajinagar",
            "Theory End Semester Examination OCT. / NOV. 2026 - TEST DATA ONLY",
            "SEATING ARRANGEMENT", "Arts, Commerce, Management, Science and Vocational Programmes",
            "Multiple Semesters (Regular and Repeater)",
            f"{period} Session    Date : {DATES[index]:%d %B %Y}", f"{start} to {end}",
        ]
        for row, title in enumerate(headings, start=1):
            sheet.merge_cells(start_row=row, start_column=1, end_row=row, end_column=5)
            sheet.cell(row,1).value = title
            sheet.cell(row,1).alignment = Alignment(horizontal="center")
            sheet.cell(row,1).font = Font(name="Times New Roman", bold=True, size=14 if row == 2 else 11)
            sheet.row_dimensions[row].height = 20
        sheet.append(["Class", "Course Code Course Name", "Strength", "Hall", "Capacity"])
        for paper in papers:
            sheet.append([paper["class"], f"{paper['course_code']}  {paper['course_name']}",
                          paper["strength"], paper["hall"], paper["strength"]])
        end = sheet.max_row
        sheet.append(["", "TOTAL", f"=SUM(C10:C{end})", "", f"=SUM(E10:E{end})"])
        for col, width in zip("ABCDE", (30, 59, 11, 22, 11)):
            sheet.column_dimensions[col].width = width
        group = 10
        for row in range(9, end+2):
            highlighted = row in (9, end+1)
            sheet.row_dimensions[row].height = 33
            for cell in sheet[row]:
                cell.border = Border(left=edge, right=edge, top=edge, bottom=edge)
                cell.font = Font(name="Times New Roman", size=11, bold=highlighted)
                cell.alignment = Alignment(horizontal="left" if cell.column == 2 else "center",
                                           vertical="center", wrap_text=True)
                if highlighted:
                    cell.fill = PatternFill("solid", fgColor="DAE8F4")
            if row > 10 and sheet.cell(row,1).value != sheet.cell(group,1).value:
                if row-group > 1:
                    sheet.merge_cells(start_row=group, end_row=row-1, start_column=1, end_column=1)
                group = row
        sheet.freeze_panes = "A10"
        sheet.print_title_rows = "1:9"
        sheet.sheet_properties.pageSetUpPr.fitToPage = True
        sheet.page_setup.fitToWidth = 1
        sheet.page_setup.fitToHeight = 0
    wb.save(path)


def validate_output(root):
    parsed_papers = []
    seen_prns, seen_seats, pairs = set(), set(), set()
    for session_index, sheet_name in enumerate(SHEET_NAMES):
        files = sorted((root / sheet_name).glob("*.pdf"))
        if len(files) != SESSION_COUNTS[session_index]:
            raise AssertionError(f"{sheet_name}: expected {SESSION_COUNTS[session_index]} PDFs, found {len(files)}")
        session_students = 0
        for pdf_path in files:
            doc = pymupdf.open(pdf_path)
            text = "\n".join(page.get_text(sort=True) for page in doc)
            doc.close()
            lines = [line.strip() for line in text.splitlines() if line.strip()]
            header = "\n".join(lines[:8])
            match_code = re.search(r"Code:\s*(.+)", header)
            match_class = re.search(r"Attendance Sheet\s+(.+?)\s+Sem\s", header)
            if not match_code or not match_class:
                raise AssertionError(f"header parse failed for {pdf_path.name}")
            pair = (match_class.group(1).strip(), match_code.group(1).strip())
            if pair in pairs:
                raise AssertionError(f"duplicate class/course pair: {pair}")
            pairs.add(pair)
            roster = []
            for line in lines:
                m = re.match(r"^(\d+)\s+(\d{10})\s+(.+?)\s+([A-Z]{2,}[A-Z0-9]{4,})$", line)
                if m:
                    roster.append((m.group(2), m.group(4)))
            if len(roster) < 2:
                raise AssertionError(f"parser-shaped roster missing in {pdf_path.name}")
            for prn, seat in roster:
                if prn in seen_prns or seat in seen_seats:
                    raise AssertionError(f"duplicate student identifier in {pdf_path.name}")
                seen_prns.add(prn)
                seen_seats.add(seat)
            session_students += len(roster)
            parsed_papers.append((sheet_name, pair, len(roster)))
        if session_students != STUDENTS_PER_SESSION:
            raise AssertionError(f"{sheet_name}: expected 2000 students, found {session_students}")
    if len(seen_prns) != 6000 or len(pairs) != 500:
        raise AssertionError(f"overall count mismatch: {len(seen_prns)} students and {len(pairs)} pairs")
    workbook = load_workbook(root / "plan.xlsx", data_only=False)
    if tuple(workbook.sheetnames) != SHEET_NAMES:
        raise AssertionError(f"unexpected sheet names: {workbook.sheetnames}")
    for sheet, count in zip(workbook.worksheets, SESSION_COUNTS):
        rows = [r for r in range(10, sheet.max_row + 1) if sheet.cell(r, 2).value and sheet.cell(r, 2).value != "TOTAL"]
        if len(rows) != count or sum(sheet.cell(r, 3).value for r in rows) != STUDENTS_PER_SESSION:
            raise AssertionError(f"workbook totals failed in {sheet.title}")
    return {"pdfs": len(parsed_papers), "students": len(seen_prns), "pairs": len(pairs)}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    root = parser.parse_args().output.expanduser().resolve()
    if root.exists() and any(root.iterdir()):
        raise SystemExit(f"Choose an empty output directory with --output: {root}")
    root.mkdir(parents=True, exist_ok=True)
    rng = random.Random(SEED)
    programmes = load_programmes()
    all_papers = make_papers(programmes, build_subject_codes(programmes))
    halls = default_halls()
    sessions = []
    offset, serial = 0, 1
    for index, (name, count) in enumerate(zip(SHEET_NAMES, SESSION_COUNTS)):
        papers = sorted(all_papers[offset:offset+count], key=lambda p: (p["class"], p["course_code"]))
        offset += count
        folder = root / name
        folder.mkdir()
        for number, (paper, size) in enumerate(zip(papers, strengths(count, STUDENTS_PER_SESSION, rng)), 1):
            paper["strength"] = size
            students = make_students(paper, size, index, serial, rng)
            serial += size
            safe_class = re.sub(r"[^A-Za-z0-9]+", "_", paper["class"]).strip("_")
            filename = f"{number:03d}_{safe_class}_{paper['course_code'].replace('/', '_')}.pdf"
            write_pdf(folder / filename, paper, students, index)
        totals = seat_sitting(papers, halls)
        print(name, len(papers), "PDFs", totals)
        sessions.append(papers)
    write_plan(root / "plan.xlsx", sessions)
    print(root, validate_output(root))


if __name__ == "__main__":
    main()
