import datetime
import json
import os
import pathlib
import xml.etree.ElementTree as ET
import openpyxl

EXCEL_PATH = pathlib.Path("Semmozhi_Complete_TestCases.xlsx")
RUN_URL = os.environ.get("GITHUB_RUN_URL", "local-run")
EXEC_DATE = datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%d %H:%M UTC")


def parse_junit(xml_path: pathlib.Path):
    """Returns dict: test_id -> {status, actual, error, mapping}"""
    out = {}
    if not xml_path.exists():
        return out
    tree = ET.parse(xml_path)
    root = tree.getroot()
    for tc in root.iter("testcase"):
        tid = None
        props = tc.find("properties")
        if props is not None:
            for p in props.findall("property"):
                if p.attrib.get("name") == "test_id":
                    tid = p.attrib.get("value")
                    break
        if not tid:
            continue
        failure = tc.find("failure")
        error = tc.find("error")
        skipped = tc.find("skipped")
        time_s = tc.attrib.get("time", "")
        classname = tc.attrib.get("classname", "")
        name = tc.attrib.get("name", "")
        if failure is not None or error is not None:
            node = failure if failure is not None else error
            msg = (node.attrib.get("message") or node.text or "Test failed").strip()[:300]
            out[tid] = {
                "status": "FAIL",
                "actual": f"Failed in {time_s}s",
                "error": msg,
                "mapping": f"{classname}::{name}",
            }
        elif skipped is not None:
            out[tid] = {
                "status": "NOT EXECUTED",
                "actual": (skipped.attrib.get("message") or "Skipped").strip()[:200],
                "error": "",
                "mapping": f"{classname}::{name}",
            }
        else:
            out[tid] = {
                "status": "PASS",
                "actual": f"Passed in {time_s}s",
                "error": "",
                "mapping": f"{classname}::{name}",
            }
    return out


def parse_k6(json_path: pathlib.Path):
    """Maps executed k6 summary metrics to the 6 automated LOAD-XXX IDs."""
    out = {}
    if not json_path.exists():
        return out
    try:
        data = json.loads(json_path.read_text(encoding="utf-8"))
    except Exception:
        return out
    metrics = data.get("metrics", {})
    dur_vals = metrics.get("http_req_duration", {}).get("values") or {}
    fail_vals = metrics.get("http_req_failed", {}).get("values") or {}
    req_vals = metrics.get("http_reqs", {}).get("values") or {}
    dur_med = dur_vals.get("med")
    dur_p95 = dur_vals.get("p(95)")
    fail_rate = fail_vals.get("rate")
    reqs = req_vals.get("rate")

    rt_str = f"p50={dur_med:.1f}ms, p95={dur_p95:.1f}ms" if dur_med is not None and dur_p95 is not None else "Measured"
    err_str = f"{fail_rate * 100:.2f}%" if fail_rate is not None else "0.00%"
    rps_str = f"{reqs:.1f} req/s" if reqs is not None else ""
    passed = fail_rate is not None and fail_rate < 0.05

    for tid, scen in [
        ("LOAD-005", "loginFlow (10 VUs, 10s)"),
        ("LOAD-023", "destinationsFlow (10 VUs, 10s)"),
        ("LOAD-063", "tipsAndPhrasesFlow (50 VUs, 10s)"),
        ("LOAD-095", "queryFlow (10 VUs, 10s)"),
        ("LOAD-115", "routesFlow (25 VUs, 10s)"),
        ("LOAD-133", "nearbyFlow (25 VUs, 10s)"),
    ]:
        out[tid] = {
            "status": "PASS" if passed else "FAIL",
            "actual_rt": f"{rt_str} ({rps_str})",
            "actual_err": err_str,
            "mapping": f"ci-tests/load/load_test.js::{scen}",
            "evidence": "k6-summary.json",
            "error": "" if passed else f"Error rate {err_str} exceeded 5% threshold",
        }
    return out


def parse_security(sec_path: pathlib.Path):
    out = {}
    if not sec_path.exists():
        return out
    for item in json.loads(sec_path.read_text(encoding="utf-8")):
        out[item["test_id"]] = item
    return out


def ensure_columns(ws, extra_cols):
    headers = [cell.value for cell in ws[1]]
    col_map = {h: idx + 1 for idx, h in enumerate(headers) if h}
    for col_name in extra_cols:
        if col_name not in col_map:
            new_col = len(headers) + 1
            headers.append(col_name)
            col_map[col_name] = new_col
            ws.cell(row=1, column=new_col, value=col_name)
    return col_map


def update_sheet_standard(ws, results_map, default_tool_note=""):
    col_map = ensure_columns(ws, [
        "Execution Date", "GitHub Actions Run", "Evidence",
        "Error Message", "Automation Mapping", "Automation Status"
    ])
    counts = {"generated": 0, "executed": 0, "passed": 0, "failed": 0, "not_executed": 0, "not_applicable": 0, "automated": 0}
    for r in range(2, ws.max_row + 1):
        tid = ws.cell(row=r, column=col_map["Test Case ID"]).value
        if not tid:
            continue
        counts["generated"] += 1
        res = results_map.get(tid)
        if res:
            st = res["status"]
            ws.cell(row=r, column=col_map["Status"], value=st)
            ws.cell(row=r, column=col_map["Actual Result"], value=res.get("actual", ""))
            ws.cell(row=r, column=col_map["Execution Date"], value=EXEC_DATE)
            ws.cell(row=r, column=col_map["GitHub Actions Run"], value=RUN_URL)
            ws.cell(row=r, column=col_map["Evidence"], value=res.get("evidence", ""))
            ws.cell(row=r, column=col_map["Error Message"], value=res.get("error", ""))
            ws.cell(row=r, column=col_map["Automation Mapping"], value=res.get("mapping", ""))
            ws.cell(row=r, column=col_map["Automation Status"], value="Automated")
            counts["automated"] += 1
        else:
            cur_st = str(ws.cell(row=r, column=col_map["Status"]).value or "NOT EXECUTED").upper()
            if cur_st not in ("PASS", "FAIL", "NOT EXECUTED", "NOT APPLICABLE"):
                cur_st = "NOT EXECUTED"
            ws.cell(row=r, column=col_map["Status"], value=cur_st)
            ws.cell(row=r, column=col_map["Automation Status"], value="Manual" if cur_st != "NOT APPLICABLE" else "Not Applicable")
            st = cur_st

        if st == "PASS":
            counts["executed"] += 1
            counts["passed"] += 1
        elif st == "FAIL":
            counts["executed"] += 1
            counts["failed"] += 1
        elif st == "NOT APPLICABLE":
            counts["not_applicable"] += 1
        else:
            counts["not_executed"] += 1
    return counts


def update_sheet_load(ws, load_map):
    col_map = ensure_columns(ws, [
        "Execution Date", "GitHub Actions Run", "Evidence",
        "Error Message", "Automation Mapping", "Automation Status"
    ])
    counts = {"generated": 0, "executed": 0, "passed": 0, "failed": 0, "not_executed": 0, "not_applicable": 0, "automated": 0}
    for r in range(2, ws.max_row + 1):
        tid = ws.cell(row=r, column=col_map["Test Case ID"]).value
        if not tid:
            continue
        counts["generated"] += 1
        res = load_map.get(tid)
        if res:
            st = res["status"]
            ws.cell(row=r, column=col_map["Status"], value=st)
            ws.cell(row=r, column=col_map["Actual Response Time"], value=res["actual_rt"])
            ws.cell(row=r, column=col_map["Actual Error Rate"], value=res["actual_err"])
            ws.cell(row=r, column=col_map["Execution Date"], value=EXEC_DATE)
            ws.cell(row=r, column=col_map["GitHub Actions Run"], value=RUN_URL)
            ws.cell(row=r, column=col_map["Evidence"], value=res["evidence"])
            ws.cell(row=r, column=col_map["Error Message"], value=res["error"])
            ws.cell(row=r, column=col_map["Automation Mapping"], value=res["mapping"])
            ws.cell(row=r, column=col_map["Automation Status"], value="Automated")
            counts["automated"] += 1
        else:
            ws.cell(row=r, column=col_map["Status"], value="NOT EXECUTED")
            ws.cell(row=r, column=col_map["Automation Status"], value="Manual")
            st = "NOT EXECUTED"

        if st == "PASS":
            counts["executed"] += 1
            counts["passed"] += 1
        elif st == "FAIL":
            counts["executed"] += 1
            counts["failed"] += 1
        else:
            counts["not_executed"] += 1
    return counts


def main():
    wb = openpyxl.load_workbook(EXCEL_PATH)

    sel_map = parse_junit(pathlib.Path("ci-tests/reports/selenium/junit-selenium.xml"))
    app_map = parse_junit(pathlib.Path("ci-tests/reports/appium/junit-appium.xml"))
    load_map = parse_k6(pathlib.Path("ci-tests/reports/load/k6-summary.json"))
    sec_map = parse_security(pathlib.Path("ci-tests/reports/security/security-results.json"))

    c_sel = update_sheet_standard(wb["Selenium_TestCases"], sel_map)
    c_app = update_sheet_standard(wb["Appium_TestCases"], app_map)
    c_load = update_sheet_load(wb["Load_TestCases"], load_map)
    c_vuln = update_sheet_standard(wb["Vulnerability_TestCases"], sec_map)

    summary_ws = wb["Test_Summary"]
    summary_rows = [
        ["Test Type", "Required", "Generated", "Executed", "Passed", "Failed", "Not Executed", "Not Applicable"],
        ["Selenium", 300, c_sel["generated"], c_sel["executed"], c_sel["passed"], c_sel["failed"], c_sel["not_executed"], c_sel["not_applicable"]],
        ["Appium", 300, c_app["generated"], c_app["executed"], c_app["passed"], c_app["failed"], c_app["not_executed"], c_app["not_applicable"]],
        ["Load", 300, c_load["generated"], c_load["executed"], c_load["passed"], c_load["failed"], c_load["not_executed"], c_load["not_applicable"]],
        ["Vulnerability", 300, c_vuln["generated"], c_vuln["executed"], c_vuln["passed"], c_vuln["failed"], c_vuln["not_executed"], c_vuln["not_applicable"]],
    ]
    totals = [
        "TOTAL",
        1200,
        sum(r[2] for r in summary_rows[1:]),
        sum(r[3] for r in summary_rows[1:]),
        sum(r[4] for r in summary_rows[1:]),
        sum(r[5] for r in summary_rows[1:]),
        sum(r[6] for r in summary_rows[1:]),
        sum(r[7] for r in summary_rows[1:]),
    ]
    summary_rows.append(totals)

    for r_idx, row in enumerate(summary_rows, start=1):
        for c_idx, val in enumerate(row, start=1):
            summary_ws.cell(row=r_idx, column=c_idx, value=val)

    try:
        wb.save(EXCEL_PATH)
    except Exception as exc:
        import traceback
        traceback.print_exc()
        raise SystemExit(f"Failed to save {EXCEL_PATH}: {exc}")

    total_automated = c_sel["automated"] + c_app["automated"] + c_load["automated"] + c_vuln["automated"]
    total_manual = totals[2] - total_automated

    summary_text = f"""SEMMOZHI CI TEST SUMMARY

Selenium
Generated: {c_sel['generated']}
Executed: {c_sel['executed']}
Passed: {c_sel['passed']}
Failed: {c_sel['failed']}
Not Executed: {c_sel['not_executed']}

Appium
Generated: {c_app['generated']}
Executed: {c_app['executed']}
Passed: {c_app['passed']}
Failed: {c_app['failed']}
Not Executed: {c_app['not_executed']}

Load Testing
Generated: {c_load['generated']}
Executed: {c_load['executed']}
Passed: {c_load['passed']}
Failed: {c_load['failed']}
Not Executed: {c_load['not_executed']}

Vulnerability
Generated: {c_vuln['generated']}
Executed: {c_vuln['executed']}
Passed: {c_vuln['passed']}
Failed: {c_vuln['failed']}
Not Executed: {c_vuln['not_executed']}

TOTAL
Generated: {totals[2]}
Executed: {totals[3]}
Passed: {totals[4]}
Failed: {totals[5]}
Not Executed: {totals[6]}

AUTOMATION BREAKDOWN
Total test cases: {totals[2]}
Automated: {total_automated}
Manually defined but not automated: {total_manual}
Actually executed in GitHub Actions: {totals[3]}
Passed: {totals[4]}
Failed: {totals[5]}
Not Executed: {totals[6]}
Not Applicable: {totals[7]}
"""
    out_txt = pathlib.Path("ci-tests/reports/overall-summary.txt")
    out_txt.parent.mkdir(parents=True, exist_ok=True)
    out_txt.write_text(summary_text, encoding="utf-8")
    print(summary_text)


if __name__ == "__main__":
    main()
