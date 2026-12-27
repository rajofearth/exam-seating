# Deogiri College, Chhatrapati Sambhajinagar
## Examination Seating Arrangement System

*An account of the design, construction and working of a PHP application for the conduct of college examinations*

**Project manual and laboratory guide** · PHP edition · Reference revision [8d1473a](https://github.com/rajofearth/exam-seating/commit/8d1473a)

> **Abstract.** An examination clerk must answer three questions from the same register. Where shall a particular candidate sit? Who shall occupy a particular bench? How many candidates shall attend a particular session? This application reads the college attendance sheets, divides each class among the available halls and prepares the records required by the candidate, the invigilator and the examination office. The following chapters trace a candidate from the original register to the printed sheet.

### Contents

I. [The problem and the records](#i-the-problem-and-the-records)

II. [Installation and operation](#ii-installation-and-operation)

III. [Organisation of the program](#iii-organisation-of-the-program)

IV. [Reading an attendance sheet](#iv-reading-an-attendance-sheet)

V. [The allotment of seats](#v-the-allotment-of-seats)

VI. [Preparation of registers and workbooks](#vi-preparation-of-registers-and-workbooks)

VII. [Economy of time and storage](#vii-economy-of-time-and-storage)

VIII. [Laboratory exercises and verification](#viii-laboratory-exercises-and-verification)

IX. [Care of records and limitations](#ix-care-of-records-and-limitations)

## I. The problem and the records

### 1.1 Object of the work

Suppose a class of 50 candidates is divided between two rooms. The clerk enters the last seat number of the first room in the seating plan, copies the names into two attendance registers and prepares a bench chart for each invigilator. If five candidates are transferred to the second room, each of these documents requires correction.

The program keeps the candidates in their original order. For each allotment it records the hall, the side and the number of candidates required. Each register is then drawn from these particulars. A change to the first allotment also changes the starting point of the second. This simple observation governs the design of the system.

### 1.2 Terminology

| Term | Meaning in this manual |
|---|---|
| Paper | One examination record, usually obtained from one attendance PDF. Two papers may bear the same class name. |
| PRN | Permanent Registration Number. It is kept as text so that leading zeroes survive export. |
| Seat number | The candidate’s examination identifier as printed in the source register. |
| Desk number | A local position such as A1 or B1. A1 and B1 occupy opposite sides of bench 1 in the same hall. |
| Strength | The number of candidates belonging to a paper. |
| Capacity | The number of places available **on one side** of a hall. |
| Allotment | A direction to seat a given number of candidates from a paper on one side of a named hall. The program calls this an assignment. |
| Jumbo plan | A consolidated statement of classes, course particulars, strengths, seat ranges and halls for one session. |

The original directory contains 39 halls in five groups. Their capacities total 1,470 places on each side. The theoretical accommodation is therefore 2,940 candidates. The actual number depends upon class sizes and the pairing rules described in Chapter V.

## II. Installation and operation

### 2.1 Apparatus required

Use PHP 8.2 or later with sessions, zlib, SimpleXML and iconv enabled. The reference tests ran on PHP 8.5.0. A current browser with JavaScript enabled is required. A spreadsheet program is useful for examining the exported workbooks. The application requires no database server, Composer packages, Node.js installation or front-end build.

From the project directory, issue the following commands.

```sh
php -v
php -m
php -d upload_max_filesize=5M -d post_max_size=16M -S 127.0.0.1:8000
```

Open [the local application](http://127.0.0.1:8000/). Keep the terminal open during the exercise. Press Ctrl+C to stop the server. The PHP process needs permission to write its session files and to create or update `storage/halls.json`.

The command supplies the upload settings explicitly for the development server. [.user.ini](.user.ini) supplies them to compatible CGI/FastCGI installations and [.htaccess](.htaccess) contains directives for Apache with mod_php. The browser requests Inter from Google Fonts. Where the font is unavailable, the stylesheet supplies local alternatives.

### 2.2 Procedure for one sitting

1. **Examine the directory.** Open **Rooms**. Check the hall names, wings and places per side. Add or remove rooms as required. Reset defaults restores the college register for all users of this installation.
2. **Enter the papers.** In **Class & rooms**, choose or drop the attendance PDFs for one sitting. Compare each imported strength with the printed total. Select a paper and use **Edit sheet header** to correct the class, course code, course name, semester, date or time.
3. **Allot the rooms.** Select **Auto-assign all**. Inspect the number left over. In the room view, compare the classes on sides A and B. Select an individual paper to add a hall, switch sides, alter a count, remove an allotment or fill the balance automatically.
4. **Inspect the registers.** Switch between **Room A/B benches** and **Attendance sheets**. Select a room or hall to inspect it. Compare the first and last candidates with the original register, particularly where a class changes rooms.
5. **Prepare the consolidated plan.** Open **Jumbo plan**. Include the required papers, add any completed class workbooks and select the faculty, semester, session, date and time. The serial-number column is optional.
6. **Reconcile the figures.** Open **Daily report**. Check the hall counts against the class strengths. Investigate every unassigned entry and every warning before printing.
7. **Preserve the result.** Print the required view or export the workbook. Save the files before clearing the session. Changing an allotment later requires a fresh export.

The browser skips individual files exceeding 5 MiB and reports their names. A mixed selection can still submit the smaller files. PHP also limits the entire request to 16 MiB under the settings above. Multipart form data contributes to that total. Split a large selection into smaller batches.

**A note on samples.** The public checkout omits student records. The sample button requires the three local PDFs named in [getSamplePdfFiles](src/data.php). A missing-samples message on a fresh checkout is expected. Ordinary uploads work independently of these files.

## III. Organisation of the program

### 3.1 Division of duties

The PHP edition places the working register and the rules of allotment on the server. PHP prepares ordinary HTML for the initial page and for subsequent changes. A small JavaScript module handles input, requests and replacement of the affected parts of the page.

| Source | Principal duty |
|---|---|
| [index.php](index.php) | Opens the application and assembles the header, control panel, preview and room dialogue. |
| [api.php](api.php) | Receives commands and uploads, alters the register and returns either page fragments or a workbook. |
| [src/state.php](src/state.php) | Opens the session, supplies defaults, identifies the selected paper and calculates the figures required by the screen. |
| [src/data.php](src/data.php) | Defines the original rooms, faculty headings, paper defaults and local sample locations. Reads and writes the hall directory. |
| [src/pdf_parser.php](src/pdf_parser.php) | Reads PDF objects, deciphers printed characters, reconstructs lines and recognises candidate records. |
| [src/allocator.php](src/allocator.php) | Assigns halls, determines seat ranges, pairs benches and supplies rows for the reports. |
| [src/views.php](src/views.php) | Builds the controls, inline SVG symbols, tables, headings and print previews. Escapes text inserted into HTML. |
| [src/xlsx.php](src/xlsx.php) | Reads class summaries and prepares the XML and ZIP records of Excel workbooks. |
| [assets/app.js](assets/app.js) | Handles file selection, drag and drop, editing, downloads, status messages and keyboard actions. |
| [assets/style.css](assets/style.css) | Specifies screen layout, type, transition effects, reduced motion and A4 print rules. |

### 3.2 Course of the data

```mermaid
flowchart TD
    PDF[Attendance PDF] --> P[Extract ordered student records]
    XLS[Completed class workbook] --> X[Read hall summaries]
    P --> S[PHP session]
    X --> S
    D[Hall directory] --> A[Allotment of seats]
    S -->|Papers with student lists| A
    A -->|Hall, side and count| S
    S --> H[Divide student lists into hall groups]
    H --> C[Class registers]
    H --> B[Bench charts]
    H --> R[Consolidated statements]
    S -->|Imported summaries| R
    C --> O[HTML preview, print or Excel]
    B --> O
    R --> O
```

*Fig. 1. Passage of information from the original documents to the examination office.*

### 3.3 The working register

The session cookie is named `deogiri_exam_seating`. PHP stores the working state under `$_SESSION['deogiri_state']`. The browser carries the session identifier. The class lists remain in server-side session storage between requests.

| Record | Important fields | Purpose |
|---|---|---|
| Student | `sr`, `prn`, `name`, `seatNo` | Preserves identity and order. |
| Paper | `id`, `fileName`, `className`, `courseCode`, `courseName`, `students`, `assignments` | Joins the examination heading to its candidates and allotments. |
| Assignment | `id`, `hallName`, `side`, `count`, `capacity` | Records the intended use of a hall at the time of assignment. |
| Imported summary | `summaryRows`, `strengthOverride` | Supplies hall totals and seat ranges when individual names are unavailable. |
| Hall | `name`, `wing`, `capacity` | Describes a room in the shared directory. |
| Screen selection | `mode`, `perspective`, `activePaperId`, `selectedHallFilter` | Determines the sheet and portion under inspection. |

The hall directory has a longer life than the working register. PHP reads the saved JSON file when available and otherwise uses the original register. A file lock protects each write. Separate sessions may still overwrite one another’s directory changes. The office should appoint one person to maintain the directory.

### 3.4 A request followed through the program

Consider a clerk increasing a hall count by one. The button carries an action, an assignment identifier and a change of one. The document click handler sends these values to `api.php` as JSON. The function `changeState` finds the selected paper and the specified assignment. It changes the count, keeping it at or above zero.

Next, `deriveViewContext` calculates the remaining strength, occupied sides and room charts. The view functions construct the new HTML. The browser replaces the returned sections and restores the scroll position. For editable fields it also attempts to restore focus and the text selection.

| Request | Examples | Result |
|---|---|---|
| Multipart POST | `upload_pdfs`, `upload_jumbo` | Reads uploaded files and adds papers. |
| JSON POST | `select_paper`, `set_mode`, `set_perspective`, `set_hall_filter` | Changes the selection. |
| JSON POST | `auto_assign_all`, `add_hall`, `auto_fill_single`, `step_assignment` | Changes the allotments. |
| JSON POST | `halls_add`, `halls_update`, `halls_remove`, `halls_reset` | Updates the common directory. |
| GET | `api.php?action=export&kind=benches` | Downloads an XLSX workbook from the current session. |

The other export kinds are `class`, `all-classes`, `jumbo` and `daily`. A hall filter narrows the screen and printed preview. Workbook generation uses the selected export kind and its full underlying records. A single visible hall does not imply a single-hall download.

## IV. Reading an attendance sheet

### 4.1 Why a special reader was written

A printed table appears to have rows and columns. A PDF may describe that same table as hundreds of instructions to draw individual characters at particular points on a page. The principal difficulty is to recover the order of reading. The reader in [pdf_parser.php](src/pdf_parser.php) was written for the attendance sheets used in this project.

### 4.2 Stages of extraction

1. **Objects and streams.** The reader indexes numbered objects and separates their dictionaries from their data streams. It uses the declared stream length where possible. PHP’s zlib functions expand Flate-compressed data.
2. **Order of pages.** The reader starts at the document catalogue and follows the page tree. A list of visited objects prevents repeated traversal. Where the tree is incomplete, the reader can use the page objects it found directly.
3. **Fonts.** A character code in a PDF may identify a shape in a particular font. The reader consults the font’s ToUnicode table to obtain the corresponding text. It reads individual mappings and ranges, together with width lists, width ranges and the default width. It keeps the decoded font information for reuse on later pages.
4. **Position.** The operators `q` and `Q` save and restore the drawing transformation. The operator `cm` changes it. Between `BT` and `ET`, the reader follows instructions such as `Tf` for font selection, `Tm` for the text matrix and `Td` for movement. The operators `Tj` and `TJ` supply text and spacing.
5. **Lines.** The program combines the text and page transformations to obtain horizontal and vertical positions. It groups items within 3.5 vertical coordinate units of the row’s first item. A gap exceeding 2.2 units beyond the previous item’s right edge introduces a space. These tolerances suit the observed forms and may require adjustment for another layout.
6. **Recognition.** The first fifteen reconstructed lines supply the heading. The reader examines the complete list for candidate rows and keeps the first occurrence of each seat number within the paper.

For a character of width 500 in a font whose width unit is one thousandth of the text size, a size of 10 gives a width of 5 before page scaling. A character beginning at position 100 therefore ends at 105. If the next begins at 109, the gap of 4 exceeds the tolerance and the reader inserts a space. This calculation explains how separate drawing instructions become words.

### 4.3 Specimen entry

```text
12  0012345678  SAMPLE CANDIDATE  URWSCI261012
```

The four particulars are the serial number, PRN, name and seat number. The current pattern expects one to four serial digits, seven to fourteen PRN digits, a name and an uppercase seat identifier beginning with at least two letters followed by at least four letters or digits.

The reader infers the class from the heading or filename, derives the year from the semester and selects a session from the time. Missing particulars can acquire preset values, including 30 October 2026 and the course code `DSC-1/COURSE/101`. **Compare every heading and strength with the source.** A readable heading alone gives no assurance that all rows were recognised.

## V. The allotment of seats

### 5.1 Rule of distribution

The function `autoAssignAllPapersAB` follows a greedy method. At each step it accepts the first suitable hall in directory order. It does not return to an earlier decision to try every possible arrangement.

```text
Retain existing allotments when requested. Otherwise begin afresh.
Record the occupied sides and the total load on A and B.
Arrange pending papers in descending order of original strength.
For each paper
    Begin on the less heavily loaded side. Choose A on a tie.
    Examine halls in directory order.
        Pass over an occupied side.
        Pass over a hall holding this paper on the opposite side.
        Allot the lesser of the remaining strength and the side capacity.
        Update the remaining strength, occupancy and side load.
        Stop when the paper is fully seated.
    If candidates remain, examine the other side by the same rule.
```

Equal strengths retain their input order. The preferred side is chosen once per paper. A partly filled side is occupied for subsequent automatic allotments. Two distinct paper records may represent the same department, since the test uses paper identity. The method therefore cannot certify separation by department.

### 5.2 Worked example

Let two halls, H1 and H2, each provide 40 places per side. Let Paper P have 50 candidates and Paper Q have 30. Both sides are initially vacant.

| Step | Decision | Load on A | Load on B |
|---|---|---:|---:|
| 1 | P is larger. Place its first 40 candidates in H1-A. | 40 | 0 |
| 2 | Continue on A. Place the remaining 10 in H2-A. | 50 | 0 |
| 3 | B now has the smaller load. Place all 30 candidates of Q in H1-B. | 50 | 30 |

H1 contains 70 candidates on 40 occupied benches. H2 contains 10 candidates on 10 occupied benches. To see why the number of benches differs from the number of candidates, examine the following portion of the chart.

| Hall | Bench | Side A | Side B |
|---|---:|---|---|
| H1 | 1 | P, candidate 1 | Q, candidate 1 |
| H1 | 30 | P, candidate 30 | Q, candidate 30 |
| H1 | 31 | P, candidate 31 | Vacant |
| H1 | 40 | P, candidate 40 | Vacant |
| H2 | 1 | P, candidate 41 | Vacant |

For side counts *a* and *b*, the number of candidates is *a + b*. The number of occupied benches is *max(a, b)*. Thus 50 benches accommodate 80 candidates in this example.

### 5.3 From counts to names

`computeHallSlices` starts at offset zero in the ordered student list. For each assignment it takes the requested number of entries and advances the offset. The first and last actual entries furnish the printed seat range. The program never calculates a candidate’s seat number by adding one to the previous identifier.

Suppose the three seat numbers in a group end in 003, 011 and 043. Its range ends in 003 and 043, but its strength is three. Subtracting the endpoints would give a false result. The same principle applies when a candidate is absent from the source list.

`buildRoomBenchViews` gathers these groups by hall and side. `benchRows` pairs the entries at corresponding positions. If one side ends first, the remaining positions on that side are blank in Excel and marked with a dash in the preview.

### 5.4 Manual corrections

The room selector shows existing occupants. The clerk can add a hall manually, switch sides, use the count controls or request automatic filling for a single class. Manual changes allow exceptions to the automatic rules. A warning indicates a count above the recorded capacity. Verify that no two papers have been placed inadvertently on the same side.

The sum of requested counts can exceed the student list. Conversely, a partly assigned paper may have candidates beyond its final group. An entirely unassigned paper can appear as **Unassigned**, while a partly assigned paper supplies only the groups already formed. Compare strength, requested counts and actual rows before issuing the register.

## VI. Preparation of registers and workbooks

### 6.1 The five forms of output

| Export | Contents | Principal use |
|---|---|---|
| Class | Serial number, PRN, name, seat number and desk number, grouped by hall | Attendance register |
| All classes | A separate worksheet for each eligible class with assignments | Office copy of class registers |
| Room A/B chart | Bench number and the two sets of desk numbers, seat numbers and names | Invigilator’s chart |
| Jumbo plan | Class, course, strength, first and last seat numbers and hall | Consolidated seating notice |
| Daily report | Class, course, strength, hall and number allotted | Reconciliation of the sitting |

The daily form uses the heading **Capacity** for the number allotted to the group. The room directory uses the same word for the maximum places per side. A group of 30 in a side of 40 therefore contributes 30 to the daily total.

### 6.2 Construction of an Excel file

An XLSX file is a ZIP archive containing related XML documents. The project supplies its own worksheet writer and ZIP record handling in [xlsx.php](src/xlsx.php). PHP supplies byte packing, checksums, compression and XML reading. No third-party spreadsheet package or ZipArchive extension is required.

| Part in the archive | Office performed |
|---|---|
| `[Content_Types].xml` | Identifies the kinds of documents in the package. |
| `_rels/.rels` | Points to the workbook. |
| `xl/workbook.xml` | Lists the worksheet names and identifiers. |
| `xl/_rels/workbook.xml.rels` | Connects those identifiers to worksheets and styles. |
| `xl/styles.xml` | Defines fonts, borders, fills, alignment and wrapping. |
| `xl/worksheets/sheet1.xml` and succeeding sheets | Hold the cells, column widths, merged ranges, margins and print breaks. |

The object `XlsxSheet` assigns row numbers as the writer proceeds. It writes text as inline strings, quantities as numbers and totals as formulas. A heading may extend across several columns. A class occupying several halls has its common particulars merged vertically in the consolidated statement. This places its strength in one cell, so a SUM formula counts the class once.

The function `pureZipBuild` compresses each part, calculates its CRC-32 checksum and records its sizes and position. It writes a local header for each entry, a central directory and an end record. The spreadsheet application uses this directory to locate the XML documents. The formulas have no precomputed result, so a viewer without recalculation may show an empty total.

### 6.3 Reading a completed workbook

The reverse operation serves a narrower purpose. `pureZipRead` locates the directory and reads stored or Deflate-compressed entries. The importer opens the first worksheet, resolves shared or inline text and examines columns A and D. A hall heading begins a group. A numbered row with a recognised seat number extends it.

The resulting record contains a count and two endpoints for each hall. It can enter the consolidated statements. It cannot supply the missing names and PRNs required for an individual attendance register. For reassignment, obtain the original PDF.

The file chooser permits the older `.xls` suffix. The reader requires an OOXML archive. Save a genuine binary XLS workbook as XLSX before import. Renaming the extension alone does not convert the file.

### 6.4 Printing

Class and room sheets use Times New Roman styling. Consolidated reports use Calibri styling. The print stylesheet hides the controls, removes scrolling restrictions, requests portrait A4 paper with 10 mm margins and inserts sheet breaks. Use the browser print preview to check scaling and pagination. Saving as PDF uses the browser’s print facility. The handwritten PDF component reads incoming attendance sheets.

## VII. Economy of time and storage

### 7.1 Measures adopted

| Work formerly repeated or avoided | Method employed | Effect |
|---|---|---|
| Decoding the same attendance file again | Compare the filename and a digest of its contents against papers in the current session. Use SHA-512 for ordinary uploads and xxh128 for local samples. | A match reuses the original records, assigns a fresh identity and clears previous allotments and edits. Reading and hashing the bytes still takes time. |
| Interpreting every character by the general PDF routine | Recognise a common single-character drawing sequence directly. Use the general interpreter for other sequences. | Reduces work on forms containing many small text instructions. |
| Sorting every page | Check reading order before sorting. | An ordered page passes through a linear check. Disordered material still receives a sort. |
| Searching all earlier allotments for every hall | Keep an occupancy table indexed by room and side. | A proposed position can be checked directly. |
| Maintaining separate versions of the same report | Share attendance, bench and report row generators between HTML and Excel. | Fewer independent calculations can disagree. Generators supply rows as requested. |
| Building a separate object for every spreadsheet cell | Append each completed row directly to worksheet XML. | Avoids retaining a second tree of cell objects. The XML and finished archive still occupy memory. |
| Rebuilding a large preview for a small control change | Send the `X-Seating-Fragments` request header. Return only the dialogue for a modal toggle or the control panel for selected editing actions. | Reduces server rendering, response size and browser work for these actions. |

Let *P* denote the number of pending papers and *H* the number of halls. Sorting the papers normally costs order *P log P*. A paper may examine each hall on both sides, giving at most *2PH* hall examinations in the distribution stage. Constructing candidate rows requires work proportional to the number of entries produced. These estimates exclude PDF decoding and ZIP compression.

### 7.2 Observations from the laboratory

Three class PDFs contained 211, 67 and 125 candidates respectively. The trial seated all 403 candidates in seven rooms. The table records local medians from a five-run comparison against the earlier PHP implementation. Each time is in milliseconds. The factor is the earlier time divided by the revised time, calculated before rounding.

| Operation | Earlier PHP | Revised PHP | Speed factor |
|---|---:|---:|---:|
| First reading of local samples | 78.8881 | 53.2097 | 1.48× |
| Repeated reading of local samples | 77.8266 | 0.0320 | 2,432× |
| First reading through the upload parser | 78.8378 | 55.1570 | 1.43× |
| Repeated reading through the upload parser | 77.9584 | 1.4565 | 53.52× |
| Automatic allotment | 0.0239 | 0.0133 | 1.80× |
| Construction of room views | 0.1342 | 0.0311 | 4.32× |
| One class workbook | 3.6602 | 2.8759 | 1.27× |
| All classes workbook | 6.6008 | 5.2943 | 1.25× |
| Bench workbook | 4.6718 | 4.1130 | 1.14× |
| Jumbo workbook | 0.5787 | 0.5174 | 1.12× |
| Daily workbook | 0.5261 | 0.4289 | 1.23× |

**Interpretation.** The exceptionally short second reading measures a successful lookup with the original records available. The first reading still has to decipher the document. The benchmark loads file bytes before timing and excludes network transfer, session-file operations, browser layout and printing. These figures describe particular PHP routines on one machine. They do not establish a hundredfold improvement in the complete application.

The measured runtime source fell from 6,288 to 1,723 lines and from 217,254 to 108,351 bytes. The line count fell by 72.6% and the byte count by 50.1%. The line count includes changes in CSS layout and formatting. Neither measure represents the memory consumed by a running examination session.

## VIII. Laboratory exercises and verification

### 8.1 Automated examination

Run the following from the project directory.

```sh
php tests/run_tests.php
php tests/bench.php
```

The [test program](tests/run_tests.php) checks the original room register, hall ranges, text interpretation, assignment, desk numbering, workbook structure and totals. The public checkout passed 33 checks at the reference revision. With the private documents available, 45 checks passed. The additional checks depend on local files.

The [timing program](tests/bench.php) requires the following three files under `sample-data/test-pdfs/`.

- `07_BCS_Computer_Science_211.pdf`
- `06_BSC_IT_67.pdf`
- `05_BSC_Data_Science_125.pdf`

The checked-in program warms each operation, takes 15 measurements and prints the median. It repeats short operations within each measurement. It checks the expected 403 candidates and seven rooms. To compare with another compatible PHP source tree, pass its directory as the first argument to the same script. The five-run figures in Chapter VII came from a shorter comparison run. Timings will vary.

At the reference revision, a separate browser comparison matched 11 screen and print captures. The ten local attendance PDFs yielded the same candidate records as before. The unpacked contents of all five workbook exports also matched. The browser comparison was a separate development check and is not run by the two commands above.

### 8.2 Practical exercises

**Exercise 1.** Follow the example in Chapter V. Reduce the first allotment of P from 40 to 35 without altering the second. Determine where candidate 36 appears.

*Answer.* Candidate 36 becomes the first member of the second group. The two groups now contain 45 candidates. Five remain to be allotted.

**Exercise 2.** Import a paper, correct its heading and allot a room. Import the identical file again under the same filename. Compare the two entries.

*Answer.* The second entry receives a new identity, the original heading and an empty list of assignments. Both entries can contribute to the Jumbo plan. Remove unintended duplicates.

**Exercise 3.** Export a class workbook and import it into an empty session through the Jumbo panel. Compare its strength and hall ranges with the original. Explain why the bench chart cannot be reconstructed from the imported summary.

*Answer.* The importer retains the endpoints and counts. These particulars do not identify every candidate between the endpoints.

### 8.3 Common difficulties

| Observation | Examination and remedy |
|---|---|
| A PDF gives too few candidates | Try selecting text in the PDF. Check the PRN length, seat format, line order and duplicate seat numbers. Obtain a text-based original for scanned pages. |
| The upload fails below 5 MiB | Check the PHP settings used by the web server and the total size of the batch. |
| A class is absent from the all-class workbook | Verify that it has individual student records and at least one assignment. |
| The total strength differs from the hall total | Inspect partially assigned papers, repeated imports, excluded classes and excessive manual counts. |
| A workbook opens but the imported summary is empty | Check the first worksheet, hall headings and columns A and D against an exported class register. |
| A room alteration disappears | Check write permissions on the storage directory and whether another operator changed the shared register. |
| The benchmark asks for samples | The private fixtures are absent. Run the ordinary tests or use authorised local copies of the expected files. |

## IX. Care of records and limitations

1. **Confidentiality.** Attendance sheets contain names and registration numbers. Use authorised records on a trusted machine. Keep private PDFs, workbooks and session data out of version control. The development server can serve files beneath its document root, including local sample directories. Keep it bound to loopback for laboratory use.
2. **Duration of records.** PHP sessions can expire. Two tabs sharing a session also share the working register. Export completed statements before clearing the list or ending work. The application supplies no permanent examination archive or revision history.
3. **Scope of the readers.** The PDF reader is specialised for the observed attendance forms. It performs no optical character recognition. The Excel reader expects the class layout described in Chapter VI. The writer uses single-letter column addresses, which cover the present forms.
4. **Scope of the allotment.** The method follows the directory order and makes no exhaustive search for a minimum-room solution. It does not arrange examination dates, appoint invigilators or independently verify subject clashes. Review room capacities again after changing the directory.
5. **Conditions of use.** The application has no built-in user accounts or role-based approval procedure. Wider institutional use would require access controls, protection of stored documents, resource limits for decompressed uploads and an agreed retention procedure.

### Concluding observation

The final test of a seating arrangement is the agreement of its registers. Select a candidate in the original attendance sheet, trace the seat number to a hall and desk, and locate the same entry on the invigilator’s chart. Then reconcile the hall totals with the strength of the sitting. The program prepares the statements. The examination office verifies and authorises their issue.

