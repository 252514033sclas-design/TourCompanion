import json
import os
import platform
import sys
from datetime import datetime, timezone

from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter


def main() -> int:
    repo_root = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
    results_path = os.path.join(repo_root, "tests", "selenium", "results", "selenium-results.json")
    out_dir = os.path.join(repo_root, "security-artifacts")
    os.makedirs(out_dir, exist_ok=True)
    out_xlsx = os.path.join(out_dir, "TourCompanion_Selenium_300_Test_Report.xlsx")

    with open(results_path, "r", encoding="utf-8") as f:
        payload = json.load(f)

    records = payload["results"] if isinstance(payload, dict) else payload
    meta = payload.get("meta", {}) if isinstance(payload, dict) else {}

    total = len(records)
    passed = sum(1 for r in records if r.get("status") == "PASS")
    failed = sum(1 for r in records if r.get("status") == "FAIL")
    skipped = sum(1 for r in records if r.get("status") == "SKIPPED")
    pass_rate = (passed / total) if total else 0.0

    wb = Workbook()

    header_fill = PatternFill(start_color="0F766E", end_color="0F766E", fill_type="solid")
    header_font = Font(bold=True, color="FFFFFF")
    bold_font = Font(bold=True)
    pass_fill = PatternFill(start_color="DCFCE7", end_color="DCFCE7", fill_type="solid")
    fail_fill = PatternFill(start_color="FEE2E2", end_color="FEE2E2", fill_type="solid")

    # Sheet 1: Summary
    ws_sum = wb.active
    ws_sum.title = "Summary"
    summary_rows = [
        ("Project", "TourCompanion"),
        ("Test Type", "Selenium Web UI"),
        ("Total Tests", total),
        ("Passed", passed),
        ("Failed", failed),
        ("Skipped", skipped),
        ("Pass Rate", pass_rate),
        ("GitHub Actions Run", os.environ.get("GITHUB_RUN_ID", meta.get("github_run", "local"))),
        ("Commit", os.environ.get("GITHUB_SHA", meta.get("commit", "working-tree"))),
        ("Browser", meta.get("browser", "Chrome Headless")),
        ("Runner", os.environ.get("RUNNER_OS", platform.system())),
        ("Runtime", f"{meta.get('runtime_sec', '')}s"),
        ("Date", datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC")),
    ]
    ws_sum.append(["Metric", "Value"])
    for cell in ws_sum[1]:
        cell.font = header_font
        cell.fill = header_fill
    for k, v in summary_rows:
        ws_sum.append([k, v])
        ws_sum.cell(row=ws_sum.max_row, column=1).font = bold_font
        if k == "Pass Rate":
            ws_sum.cell(row=ws_sum.max_row, column=2).number_format = "0.00%"
    ws_sum.column_dimensions["A"].width = 24
    ws_sum.column_dimensions["B"].width = 48
    ws_sum.freeze_panes = "A2"

    # Sheet 2: Selenium_300
    ws_all = wb.create_sheet("Selenium_300")
    cols = ["Test ID", "Test Name", "Category", "Expected", "Actual", "Status", "Duration (ms)", "Timestamp", "Error"]
    ws_all.append(cols)
    for cell in ws_all[1]:
        cell.font = header_font
        cell.fill = header_fill
        cell.alignment = Alignment(horizontal="center", vertical="center")
    for r in records:
        ws_all.append([
            r.get("test_id", ""),
            r.get("test_name", ""),
            r.get("category", ""),
            r.get("expected", ""),
            r.get("actual", ""),
            r.get("status", ""),
            int(r.get("duration_ms", 0)),
            r.get("timestamp", ""),
            r.get("error", ""),
        ])
        st_cell = ws_all.cell(row=ws_all.max_row, column=6)
        if r.get("status") == "PASS":
            st_cell.fill = pass_fill
        elif r.get("status") == "FAIL":
            st_cell.fill = fail_fill
    ws_all.freeze_panes = "A2"
    ws_all.auto_filter.ref = f"A1:I{ws_all.max_row}"
    widths = [12, 42, 28, 36, 36, 10, 14, 24, 48]
    for idx, w in enumerate(widths, start=1):
        ws_all.column_dimensions[get_column_letter(idx)].width = w

    # Sheet 3: Category_Summary
    ws_cat = wb.create_sheet("Category_Summary")
    ws_cat.append(["Category", "Total", "Passed", "Failed", "Skipped", "Pass Rate"])
    for cell in ws_cat[1]:
        cell.font = header_font
        cell.fill = header_fill
    cats = {}
    for r in records:
        c = r.get("category", "Uncategorized")
        cats.setdefault(c, {"total": 0, "pass": 0, "fail": 0, "skip": 0})
        cats[c]["total"] += 1
        st = r.get("status")
        if st == "PASS":
            cats[c]["pass"] += 1
        elif st == "FAIL":
            cats[c]["fail"] += 1
        else:
            cats[c]["skip"] += 1
    for c, st in cats.items():
        rate = (st["pass"] / st["total"]) if st["total"] else 0.0
        ws_cat.append([c, st["total"], st["pass"], st["fail"], st["skip"], rate])
        ws_cat.cell(row=ws_cat.max_row, column=6).number_format = "0.00%"
    ws_cat.append(["TOTAL", total, passed, failed, skipped, pass_rate])
    for col_idx in range(1, 7):
        ws_cat.cell(row=ws_cat.max_row, column=col_idx).font = bold_font
    ws_cat.cell(row=ws_cat.max_row, column=6).number_format = "0.00%"
    ws_cat.freeze_panes = "A2"
    ws_cat.auto_filter.ref = f"A1:F{ws_cat.max_row}"
    for idx, w in enumerate([34, 10, 10, 10, 10, 12], start=1):
        ws_cat.column_dimensions[get_column_letter(idx)].width = w

    # Sheet 4: Failed_Tests
    ws_fail = wb.create_sheet("Failed_Tests")
    ws_fail.append(["Test ID", "Test Name", "Category", "Expected", "Actual", "Error", "Screenshot"])
    for cell in ws_fail[1]:
        cell.font = header_font
        cell.fill = header_fill
    failed_records = [r for r in records if r.get("status") == "FAIL"]
    if not failed_records:
        ws_fail.append(["No failed tests."])
    else:
        for r in failed_records:
            ws_fail.append([
                r.get("test_id", ""),
                r.get("test_name", ""),
                r.get("category", ""),
                r.get("expected", ""),
                r.get("actual", ""),
                r.get("error", ""),
                r.get("screenshot", ""),
            ])
    ws_fail.freeze_panes = "A2"
    for idx, w in enumerate([12, 40, 26, 32, 32, 48, 42], start=1):
        ws_fail.column_dimensions[get_column_letter(idx)].width = w

    # Sheet 5: Environment
    ws_env = wb.create_sheet("Environment")
    ws_env.append(["Property", "Value"])
    for cell in ws_env[1]:
        cell.font = header_font
        cell.fill = header_fill
    env_rows = [
        ("GitHub Runner", os.environ.get("RUNNER_OS", platform.system())),
        ("OS", platform.platform()),
        ("Node Version", meta.get("node_version", "unknown")),
        ("Chrome Version", meta.get("browser", "Chrome Headless")),
        ("Selenium Version", meta.get("selenium_version", "selenium-webdriver")),
        ("Project Commit", os.environ.get("GITHUB_SHA", meta.get("commit", "working-tree"))),
        ("Workflow Run", os.environ.get("GITHUB_RUN_ID", meta.get("github_run", "local"))),
        ("Test Start Time", meta.get("started_at", "")),
        ("Test End Time", meta.get("ended_at", "")),
    ]
    for k, v in env_rows:
        ws_env.append([k, v])
        ws_env.cell(row=ws_env.max_row, column=1).font = bold_font
    ws_env.column_dimensions["A"].width = 24
    ws_env.column_dimensions["B"].width = 60
    ws_env.freeze_panes = "A2"

    wb.save(out_xlsx)
    print(f"Generated Excel report: {out_xlsx} ({total} rows)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
