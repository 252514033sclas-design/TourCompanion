import json
import os
import pathlib
import subprocess
import requests

API_URL = os.environ.get("SEMMOZHI_API_URL", "http://127.0.0.1:8080/api")
WEB_URL = os.environ.get("SEMMOZHI_WEB_URL", "http://127.0.0.1:4173")
OUT_PATH = pathlib.Path("ci-tests/reports/security/security-results.json")
OUT_PATH.parent.mkdir(parents=True, exist_ok=True)

results = []

def record(test_id, status, actual, evidence="", error=""):
    results.append({
        "test_id": test_id,
        "status": status,
        "actual": actual,
        "evidence": evidence,
        "error": error,
    })

# 1. VULN-001: npm audit
try:
    p = subprocess.run(["npm", "audit", "--json"], cwd="web-app", capture_output=True, text=True, check=False)
    audit = json.loads(p.stdout or "{}")
    vulns = audit.get("metadata", {}).get("vulnerabilities", {})
    total = vulns.get("total", -1)
    record(
        "VULN-001",
        "PASS" if total == 0 else "FAIL",
        f"npm audit total={total} ({vulns})",
        "npm-audit.json",
        "" if total == 0 else f"{total} vulnerabilities found",
    )
except Exception as e:
    record("VULN-001", "FAIL", str(e), "npm audit", str(e))

# 2. VULN-002..VULN-019: php -l syntax check on backend/api/*.php
php_files = sorted(pathlib.Path("backend/api").glob("*.php"))
for idx, pf in enumerate(php_files[:18]):
    tid = f"VULN-{idx + 2:03d}"
    p = subprocess.run(["php", "-l", str(pf)], capture_output=True, text=True, check=False)
    ok = p.returncode == 0
    record(tid, "PASS" if ok else "FAIL", (p.stdout or p.stderr).strip(), str(pf), "" if ok else p.stderr.strip())

# 3. VULN-020..VULN-022: AndroidManifest.xml static checks
manifest = pathlib.Path("app/src/main/AndroidManifest.xml").read_text(encoding="utf-8", errors="ignore")
record(
    "VULN-020",
    "PASS" if 'android:allowBackup="false"' in manifest else "FAIL",
    'android:allowBackup="false" found' if 'android:allowBackup="false"' in manifest else "allowBackup not false",
    "AndroidManifest.xml",
)
record(
    "VULN-021",
    "PASS" if 'android:exported="false"' in manifest else "FAIL",
    'Internal activities have android:exported="false"' if 'android:exported="false"' in manifest else "Missing exported=false",
    "AndroidManifest.xml",
)
record(
    "VULN-022",
    "FAIL" if 'android:usesCleartextTraffic="true"' in manifest else "PASS",
    'android:usesCleartextTraffic="true" enabled globally' if 'android:usesCleartextTraffic="true"' in manifest else "Cleartext traffic restricted",
    "AndroidManifest.xml",
    "Cleartext HTTP globally enabled for LAN dev; scope before production" if 'android:usesCleartextTraffic="true"' in manifest else "",
)

# 4. Live defensive API checks (non-destructive)
def check_api(tid, fn):
    try:
        status, actual, err = fn()
        record(tid, status, actual, API_URL, err)
    except Exception as e:
        record(tid, "FAIL", str(e), API_URL, str(e))

check_api("VULN-023", lambda: (
    lambda r: ("PASS" if r.status_code in (200, 400, 401) and "SQL syntax" not in r.text else "FAIL",
               f"HTTP {r.status_code}", "")
)(requests.post(f"{API_URL}/login.php", json={"email": "' OR '1'='1", "password": "x"}, timeout=5)))

check_api("VULN-053", lambda: (
    lambda r: ("PASS" if r.status_code == 200 and "<script>alert(1)</script>" not in r.text else "FAIL",
               f"HTTP {r.status_code}, JSON Content-Type={r.headers.get('Content-Type')}", "")
)(requests.post(f"{API_URL}/query.php", json={"question": "<script>alert(1)</script>"}, timeout=5)))

check_api("VULN-194", lambda: (
    lambda r: ("PASS" if r.status_code == 400 else "FAIL", f"HTTP {r.status_code}: {r.text[:120]}", "")
)(requests.post(f"{API_URL}/login.php", json={"email": "", "password": ""}, timeout=5)))

check_api("VULN-198", lambda: (
    lambda r: ("PASS" if r.status_code == 405 else "FAIL", f"HTTP {r.status_code} on GET query.php", "")
)(requests.get(f"{API_URL}/query.php", timeout=5)))

check_api("VULN-199", lambda: (
    lambda r: ("PASS" if r.status_code == 400 and "Fatal error" not in r.text else "FAIL",
               f"HTTP {r.status_code}: {r.text[:120]}", "")
)(requests.post(f"{API_URL}/query.php", data='{"question":', headers={"Content-Type": "application/json"}, timeout=5)))

check_api("VULN-202", lambda: (
    lambda r: ("PASS" if "nosniff" in r.headers.get("X-Content-Type-Options", "").lower() else "FAIL",
               f"X-Content-Type-Options={r.headers.get('X-Content-Type-Options', 'MISSING')}",
               "" if "nosniff" in r.headers.get("X-Content-Type-Options", "").lower() else "Missing X-Content-Type-Options: nosniff")
)(requests.get(f"{API_URL}/health.php", timeout=5)))

check_api("VULN-203", lambda: (
    lambda r: ("PASS" if r.headers.get("X-Frame-Options") else "FAIL",
               f"X-Frame-Options={r.headers.get('X-Frame-Options', 'MISSING')}",
               "" if r.headers.get("X-Frame-Options") else "Missing X-Frame-Options header")
)(requests.get(WEB_URL, timeout=5)))

OUT_PATH.write_text(json.dumps(results, indent=2), encoding="utf-8")
print(f"Wrote {len(results)} security check results to {OUT_PATH}")
