import json
import os
from datetime import datetime, timezone

from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter


def main() -> int:
    repo_root = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
    results_path = os.path.join(repo_root, "tests", "security", "results", "security-300-results.json")
    out_dir = os.path.join(repo_root, "security-artifacts")
    os.makedirs(out_dir, exist_ok=True)
    out_xlsx = os.path.join(out_dir, "TourCompanion_Security_300_Test_Report.xlsx")

    with open(results_path, "r", encoding="utf-8") as f:
        payload = json.load(f)

    records = payload["results"] if isinstance(payload, dict) else payload
    meta = payload.get("meta", {}) if isinstance(payload, dict) else {}

    total = len(records)
    passed = sum(1 for r in records if r.get("status") == "PASS")
    failed = sum(1 for r in records if r.get("status") == "FAIL")
    blocked = sum(1 for r in records if r.get("status") == "BLOCKED")
    not_exec = sum(1 for r in records if r.get("status") == "NOT_EXECUTED")
    info_cnt = sum(1 for r in records if r.get("status") == "INFORMATIONAL")
    pass_rate = (passed / total) if total else 0.0

    wb = Workbook()
    header_fill = PatternFill(start_color="0F766E", end_color="0F766E", fill_type="solid")
    header_font = Font(bold=True, color="FFFFFF")
    bold_font = Font(bold=True)
    pass_fill = PatternFill(start_color="DCFCE7", end_color="DCFCE7", fill_type="solid")
    fail_fill = PatternFill(start_color="FEE2E2", end_color="FEE2E2", fill_type="solid")
    info_fill = PatternFill(start_color="DBEAFE", end_color="DBEAFE", fill_type="solid")
    warn_fill = PatternFill(start_color="FEF9C3", end_color="FEF9C3", fill_type="solid")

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
        ("Informational", info_cnt),
        ("Blocked", blocked),
        ("Not Executed", not_exec),
        ("Pass Percentage", pass_rate),
        ("Runtime", f"{meta.get('runtime_sec', '')}s"),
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

    ws_all = wb.create_sheet("Security_300")
    cols = [
        "Test ID", "Category", "Module", "Target", "Test Name", "Preconditions",
        "Test Data", "Expected Result", "Actual Result", "Status", "Severity",
        "Priority", "Duration (ms)", "Timestamp", "Evidence", "Remarks",
    ]
    ws_all.append(cols)
    for cell in ws_all[1]:
        cell.font = header_font
        cell.fill = header_fill

    for r in records:
        st = r.get("status", "")
        ws_all.append([
            r.get("test_id", ""),
            r.get("category", ""),
            r.get("module", ""),
            r.get("target", ""),
            r.get("test_name", ""),
            r.get("preconditions", ""),
            r.get("test_data", ""),
            r.get("expected", ""),
            r.get("actual", ""),
            st,
            r.get("severity", "Info"),
            r.get("priority", "High"),
            r.get("duration_ms", 0),
            r.get("timestamp", ""),
            r.get("evidence", ""),
            r.get("remarks", ""),
        ])
        sc = ws_all.cell(row=ws_all.max_row, column=10)
        if st == "PASS":
            sc.fill = pass_fill
        elif st == "FAIL":
            sc.fill = fail_fill
        elif st == "INFORMATIONAL":
            sc.fill = info_fill
        else:
            sc.fill = warn_fill

    ws_all.freeze_panes = "A2"
    ws_all.auto_filter.ref = f"A1:{get_column_letter(len(cols))}{ws_all.max_row}"
    widths = [10, 26, 20, 28, 42, 28, 28, 36, 26, 15, 10, 10, 14, 24, 40, 36]
    for idx, w in enumerate(widths, start=1):
        ws_all.column_dimensions[get_column_letter(idx)].width = w
    for row in ws_all.iter_rows(min_row=2):
        for cell in row:
            cell.alignment = Alignment(vertical="top", wrap_text=True)

    wb.save(out_xlsx)
    print(f"Generated {out_xlsx} ({total} rows: {passed} PASS, {failed} FAIL, {info_cnt} INFO, {blocked} BLOCKED)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
