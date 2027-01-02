#!/usr/bin/env python3
"""Run the synthetic three-sitting browser integration test."""

from __future__ import annotations

import argparse
import os
import re
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.request
from pathlib import Path

import pymupdf
from playwright.sync_api import expect, sync_playwright


SHEETS = {"TEST1": 167, "Sheet2": 167, "Sheet3": 166}
STUDENTS = 2000
EXPORTS = ("ALL_CLASSES_HALL_SHEETS.xlsx", "Daily_Report_Seating.xlsx", "SEATING_PLAN_JUMBO.xlsx")


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as listener:
        listener.bind(("127.0.0.1", 0))
        return listener.getsockname()[1]


def start_server(root: Path, sessions: Path, log_path: Path):
    php = shutil.which("php")
    if not php:
        raise RuntimeError("php was not found on PATH")
    address = f"127.0.0.1:{free_port()}"
    log = log_path.open("w+b")
    options = {"cwd": root, "stdout": log, "stderr": subprocess.STDOUT}
    if os.name == "nt":
        options["creationflags"] = subprocess.CREATE_NO_WINDOW
    else:
        options["start_new_session"] = True
    process = subprocess.Popen(
        [php, "-d", f"session.save_path={sessions}", "-S", address, "-t", str(root)], **options
    )
    url = f"http://{address}/"
    deadline = time.monotonic() + 20
    while time.monotonic() < deadline:
        if process.poll() is not None:
            log.close()
            raise RuntimeError(f"php server exited early; see {log_path}")
        try:
            with urllib.request.urlopen(url, timeout=1) as response:
                if response.status == 200:
                    return process, log, url
        except Exception:
            time.sleep(0.15)
    stop_server(process)
    log.close()
    raise RuntimeError(f"php server did not start; see {log_path}")


def stop_server(process: subprocess.Popen) -> None:
    if process.poll() is not None:
        return
    process.terminate()
    try:
        process.wait(timeout=5)
    except subprocess.TimeoutExpired:
        process.kill()
        process.wait(timeout=5)


def wait_ready(page) -> None:
    page.wait_for_function("!document.querySelector('.app-shell')?.inert", timeout=180_000)


def action(page, selector: str) -> None:
    with page.expect_response(
        lambda response: response.url.endswith("api.php") and response.request.method == "POST"
    ) as response:
        page.locator(selector).click()
    payload = response.value.json()
    if not payload.get("ok"):
        raise AssertionError(payload.get("toast", "app action failed"))
    wait_ready(page)


def upload(page, selector: str, files: list[Path]) -> None:
    page.locator(selector).set_input_files([str(path) for path in files])
    wait_ready(page)


def check_print(page, mode: str) -> None:
    # A preview can look fine while offscreen classes print as blank pages.
    with pymupdf.open(stream=page.pdf(format="A4", prefer_css_page_size=True), filetype="pdf") as pdf:
        pages = [p.get_text() for p in pdf]
    if not pages or any(not text.strip() for text in pages):
        raise AssertionError(f"{mode} printed a blank page")
    if mode == "all-classes":
        expected = page.locator("#viewport-slot tbody tr td:nth-child(2)").all_text_contents()
        printed = re.findall(r"\b2527\d{6}\b", "\n".join(pages))
        if len(printed) != STUDENTS or sorted(printed) != sorted(expected):
            raise AssertionError("printed student IDs differ from the preview")


def run(pack: Path, export_root: Path, browser_path: Path | None) -> None:
    root = Path(__file__).resolve().parents[2]
    plan = pack / "plan.xlsx"
    if not plan.is_file():
        raise FileNotFoundError(f"plan workbook not found: {plan}")
    files_by_sheet = {sheet: sorted((pack / sheet).glob("*.pdf")) for sheet in SHEETS}
    for sheet, expected in SHEETS.items():
        if len(files_by_sheet[sheet]) != expected:
            raise AssertionError(f"{sheet}: expected {expected} PDFs, found {len(files_by_sheet[sheet])}")
    files = [path for sheet in reversed(SHEETS) for path in reversed(files_by_sheet[sheet])]
    if len(files) != 500:
        raise AssertionError(f"expected 500 PDFs, found {len(files)}")
    export_root.mkdir(parents=True, exist_ok=True)

    with tempfile.TemporaryDirectory(prefix="seating-browser-") as temporary:
        private = Path(temporary)
        sessions = private / "sessions"
        sessions.mkdir()
        process, log, url = start_server(root, sessions, private / "php.log")
        try:
            with sync_playwright() as playwright:
                launch = {"headless": True}
                if browser_path:
                    launch["executable_path"] = str(browser_path.resolve())
                browser = playwright.chromium.launch(**launch)
                try:
                    context = browser.new_context(
                        viewport={"width": 1366, "height": 768}, accept_downloads=True
                    )
                    page = context.new_page()
                    page.set_default_timeout(45_000)
                    page.route("https://**/*", lambda route: route.abort())
                    errors: list[str] = []
                    page.on("pageerror", lambda error: errors.append(str(error)))
                    page.goto(url, wait_until="domcontentloaded")
                    if re.search(r"history", page.locator("#rail-slot").inner_text(), re.I):
                        raise AssertionError("history control is visible")

                    upload(page, "#plan-upload-input", [plan])
                    expect(page.locator("[name=sheet]")).to_be_visible()
                    started = time.perf_counter()
                    upload(page, "#pdf-upload-input", files)
                    print(f"selected all 500 PDFs once; import finished in {time.perf_counter() - started:.1f}s", flush=True)

                    for sheet, papers in SHEETS.items():
                        selector = page.locator("[name=sheet]")
                        if selector.input_value() != sheet:
                            with page.expect_response(
                                lambda response: response.url.endswith("api.php")
                                and response.request.method == "POST"
                            ) as response:
                                selector.select_option(sheet)
                            if not response.value.json().get("ok"):
                                raise AssertionError(f"could not select {sheet}")
                        expect(page.locator(".class-choice")).to_have_count(papers)
                        expect(page.locator(".missing-course")).to_have_count(0)
                        expect(page.locator("[data-action=apply_plan]")).to_have_text(
                            f"Apply plan to {STUDENTS} students"
                        )
                        action(page, "[data-action=apply_plan]")
                        expect(page.locator(".coverage-count")).to_have_text(
                            f"{STUDENTS} of {STUDENTS} planned seats filled"
                        )
                        expect(page.locator("#viewport-slot tbody tr")).to_have_count(STUDENTS)

                        search = page.locator("#class-search")
                        item = page.locator(".paper-list .paper-item[data-search]").first
                        term = item.get_attribute("data-search")
                        if not term:
                            raise AssertionError(f"no searchable class entries in {sheet}")
                        search.fill(term.split()[0])
                        if page.locator(".paper-list .paper-item[data-search]:visible").count() < 1:
                            raise AssertionError(f"class search found no result in {sheet}")
                        search.fill("no-such-synthetic-class")
                        expect(page.locator("#class-search-empty")).to_be_visible()
                        search.fill("")

                        folder = export_root / sheet
                        folder.mkdir(parents=True, exist_ok=True)
                        for mode, filename in zip(("all-classes", "daily", "jumbo"), EXPORTS):
                            if mode != "all-classes":
                                action(page, f'[data-mode="{mode}"]')
                            expect(page.locator(f'[data-kind="{mode}"]')).to_be_visible()
                            check_print(page, mode)
                            with page.expect_download() as download_info:
                                page.locator(f'[data-kind="{mode}"]').click()
                            download = download_info.value
                            if download.suggested_filename != filename:
                                raise AssertionError(f"{sheet}: expected {filename}, got {download.suggested_filename}")
                            download.save_as(folder / filename)
                        if any(not (folder / name).is_file() or (folder / name).stat().st_size == 0 for name in EXPORTS):
                            raise AssertionError(f"{sheet}: an export is missing or empty")
                        action(page, '[data-mode="class"]')
                        print(f"{sheet}: {papers} papers, 2000 students, 3 exports", flush=True)

                    page.reload(wait_until="domcontentloaded")
                    expect(page.locator(".coverage-count")).to_have_text(
                        f"{STUDENTS} of {STUDENTS} planned seats filled"
                    )
                    upload(page, "#pdf-upload-input", files)
                    expect(page.locator("#status-msg")).to_contain_text("500 duplicates")
                    expect(page.locator(".coverage-count")).to_have_text(
                        f"{STUDENTS} of {STUDENTS} planned seats filled"
                    )
                    if errors:
                        raise AssertionError(f"browser page errors: {errors}")
                    context.close()
                finally:
                    browser.close()
        finally:
            stop_server(process)
            log.close()
    print(f"PASS: browser flow and exports saved under {export_root}", flush=True)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("pack_dir", type=Path)
    parser.add_argument("export_dir", type=Path)
    parser.add_argument("--browser", type=Path, help="Chromium-compatible browser executable")
    args = parser.parse_args()
    run(args.pack_dir.expanduser().resolve(), args.export_dir.expanduser().resolve(), args.browser)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
