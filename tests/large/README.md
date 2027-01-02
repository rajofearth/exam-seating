# Test a full exam day

The generator writes 500 text PDFs, 6,000 distinct synthetic students and a three-sheet Excel plan. Each sitting has 2,000 students. The first two use the same date with different start times. This fits the default hall register and checks that the app keeps the two sessions apart. The final sitting uses a different date.

The plan follows the college's TEST1 layout, including merged class labels, shared halls and separate A and B desk numbers. The fixtures use 65 class and subject group labels drawn from the [2026–27 Deogiri College prospectus, printed pages 9–12](https://deogiricollege.org/wp-content/uploads/2026/Prospects_2026_2027.pdf#page=11) and the supplied plan formats. Students, exam dates, enrolments and many paper codes and titles are invented. The programme list covers non-engineering streams and selected subject combinations. It is unsuitable for scheduling a real exam.

## Run locally

Use PHP on PATH, Python 3.10 or later and a fresh output directory outside the project. The browser test runs an isolated PHP session on localhost. The app still reads any locally saved hall directory. Use a checkout with the default halls for a reproducible run.

```powershell
python -m pip install pymupdf openpyxl playwright
python -m playwright install chromium
$pack = Join-Path $HOME 'Downloads\Deogiri Exam Demo'
python tests/large/generate.py --output "$pack"
python tests/large/browser.py "$pack" "$pack\Exports"
foreach ($sheet in 'TEST1','Sheet2','Sheet3') {
    python tests/large/verify.py "$pack\$sheet" "$pack\plan.xlsx" $sheet "$pack\Exports\$sheet"
    if ($LASTEXITCODE) { throw "Mismatch on $sheet" }
}
```

To select an existing Chromium executable, add `--browser PATH` to the browser command. The test uploads all 500 files together in reverse order, searches the class list, applies each sheet, checks printed student IDs, downloads nine workbooks, reloads and retries the upload. The verifier uses PyMuPDF and openpyxl independently of PHP to compare each student in PDF order, the assigned desk, hall, daily count and jumbo range. It expects the complete sitting, with no duplicate copies of the source PDFs and no manual seat edits.

For a manual demonstration, upload `plan.xlsx`, choose **Add folder**, select the generated folder and apply each sheet in turn. Check for **2000 of 2000 planned seats filled** on each one. The **Review files** dialog appears when an import needs attention. Check uncertain fields against the originals before saving.
