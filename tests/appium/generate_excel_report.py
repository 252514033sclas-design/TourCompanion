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
    results_path = os.path.join(repo_root, "tests", "appium", "results", "appium-results.json")
    out_dir = os.path.join(repo_root, "security-artifacts")
    os.makedirs(out_dir, exist_ok=True)
    out_xlsx = os.path.join(out_dir, "TourCompanion_Appium_300_Test_Report.xlsx")

    with open(results_path, "r", encoding="utf-8") as f:
        payload = json.load(f)

    records = payload["results"] if isinstance(payload, dict) else payload
    meta = payload.get("meta", {}) if isinstance(payload, dict) else {}

    total = len(records)
    passed = sum(1 for r in records if r.get("status") == "PASS")
    failed = sum(1 for r in records if r.get("status") == "FAIL")
    skipped = sum(1 for r in records if r.get("status") == "SKIPPED")
    not_run = sum(1 for r in records if r.get("status") == "NOT_RUN")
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
    ws_sum.append(["Metric", "Value"])
    for cell in ws_sum[1]:
        cell.font = header_font
        cell.fill = header_fill
    summary_rows = [
        ("Total Tests", total),
        ("Passed", passed),
        ("Failed", failed),
        ("Skipped", skipped),
        ("Not Run", not_run),
        ("Pass Percentage", pass_rate),
        ("Runtime", f"{meta.get('runtime_sec', '')}s"),
        ("Android Version", meta.get("android_version", "")),
        ("Emulator / Device", meta.get("device", "")),
        ("App Version", meta.get("app_version", "1.0")),
        ("Git Commit", os.environ.get("GITHUB_SHA", meta.get("commit", "working-tree"))),
        ("GitHub Actions Run", os.environ.get("GITHUB_RUN_ID", meta.get("github_run", "local"))),
        ("Date", datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC")),
    ]
    for k, v in summary_rows:
        ws_sum.append([k, v])
        ws_sum.cell(row=ws_sum.max_row, column=1).font = bold_font
        if k == "Pass Percentage":
            ws_sum.cell(row=ws_sum.max_row, column=2).number_format = "0.00%"
    ws_sum.column_dimensions["A"].width = 24
    ws_sum.column_dimensions["B"].width = 48
    ws_sum.freeze_panes = "A2"

    # Sheet 2: Appium_300
    ws_all = wb.create_sheet("Appium_300")
    cols = [
        "Test ID", "Category", "Test Name", "Preconditions", "Action",
        "Expected Result", "Actual Result", "Status", "Duration",
        "Timestamp", "Android Version", "Device", "App Version", "Failure Reason",
    ]
    ws_all.append(cols)
    for cell in ws_all[1]:
        cell.font = header_font
        cell.fill = header_fill
        cell.alignment = Alignment(horizontal="center", vertical="center")
    for r in records:
        ws_all.append([
            r.get("test_id", ""),
            r.get("category", ""),
            r.get("test_name", ""),
            r.get("preconditions", ""),
            r.get("action", ""),
            r.get("expected_result", ""),
            r.get("actual_result", ""),
            r.get("status", ""),
            int(r.get("duration_ms", 0)),
            r.get("timestamp", ""),
            r.get("android_version", ""),
            r.get("device", ""),
            r.get("app_version", "1.0"),
            r.get("failure_reason", ""),
        ])
        st_cell = ws_all.cell(row=ws_all.max_row, column=8)
        if r.get("status") == "PASS":
            st_cell.fill = pass_fill
        elif r.get("status") == "FAIL":
            st_cell.fill = fail_fill
    ws_all.freeze_panes = "A2"
    ws_all.auto_filter.ref = f"A1:N{ws_all.max_row}"
    widths = [12, 32, 38, 28, 34, 32, 32, 10, 12, 24, 16, 20, 12, 44]
    for idx, w in enumerate(widths, start=1):
        ws_all.column_dimensions[get_column_letter(idx)].width = w

    # Sheet 3: Failed_Tests
    ws_fail = wb.create_sheet("Failed_Tests")
    ws_fail.append(["Test ID", "Category", "Test Name", "Expected Result", "Actual Result", "Failure Reason", "Screenshot"])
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
                r.get("category", ""),
                r.get("test_name", ""),
                r.get("expected_result", ""),
                r.get("actual_result", ""),
                r.get("failure_reason", ""),
                r.get("screenshot", ""),
            ])
    ws_fail.freeze_panes = "A2"
    for idx, w in enumerate([12, 28, 38, 32, 32, 44, 42], start=1):
        ws_fail.column_dimensions[get_column_letter(idx)].width = w

    # Sheet 4: Performance
    ws_perf = wb.create_sheet("Performance")
    durations = [int(r.get("duration_ms", 0)) for r in records]
    avg_ms = round(sum(durations) / len(durations), 2) if durations else 0
    min_ms = min(durations) if durations else 0
    max_ms = max(durations) if durations else 0
    ws_perf.append(["Metric", "Value"])
    for cell in ws_perf[1]:
        cell.font = header_font
        cell.fill = header_fill
    for k, v in [
        ("Total Runtime (s)", meta.get("runtime_sec", 0)),
        ("Average Test Duration (ms)", avg_ms),
        ("Minimum Duration (ms)", min_ms),
        ("Maximum Duration (ms)", max_ms),
    ]:
        ws_perf.append([k, v])
        ws_perf.cell(row=ws_perf.max_row, column=1).font = bold_font
    ws_perf.append([])
    ws_perf.append(["Slowest Tests (Top 10)", "Duration (ms)", "Category"])
    for cell in ws_perf[ws_perf.max_row]:
        cell.font = header_font
        cell.fill = header_fill
    for r in sorted(records, key=lambda x: int(x.get("duration_ms", 0)), reverse=True)[:10]:
        ws_perf.append([f"{r.get('test_id')} - {r.get('test_name')}", int(r.get("duration_ms", 0)), r.get("category", "")])
    ws_perf.column_dimensions["A"].width = 52
    ws_perf.column_dimensions["B"].width = 18
    ws_perf.column_dimensions["C"].width = 30
    ws_perf.freeze_panes = "A2"

    # Sheet 5: GitHub_Actions
    ws_gha = wb.create_sheet("GitHub_Actions")
    ws_gha.append(["Property", "Value"])
    for cell in ws_gha[1]:
        cell.font = header_font
        cell.fill = header_fill
    gha_rows = [
        ("Workflow", os.environ.get("GITHUB_WORKFLOW", "Appium Android 300-Test Suite")),
        ("Run Number", os.environ.get("GITHUB_RUN_NUMBER", "local")),
        ("Commit", os.environ.get("GITHUB_SHA", meta.get("commit", "working-tree"))),
        ("Branch", os.environ.get("GITHUB_REF_NAME", "local")),
        ("Runner", os.environ.get("RUNNER_OS", platform.system())),
        ("Node Version", meta.get("node_version", "")),
        ("Java Version", meta.get("java_version", "")),
        ("Android SDK", meta.get("android_sdk", "")),
        ("Appium Version", meta.get("appium_version", "4.1.0")),
        ("UiAutomator2 Version", meta.get("uiautomator2_version", "10.8.5")),
    ]
    for k, v in gha_rows:
        ws_gha.append([k, v])
        ws_gha.cell(row=ws_gha.max_row, column=1).font = bold_font
    ws_gha.column_dimensions["A"].width = 24
    ws_gha.column_dimensions["B"].width = 56
    ws_gha.freeze_panes = "A2"

    wb.save(out_xlsx)
    print(f"Generated Appium Excel report: {out_xlsx} ({total} rows)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
