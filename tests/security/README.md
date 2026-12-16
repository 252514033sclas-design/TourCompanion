# Tour Companion / Semmozhi — Security & Vulnerability Testing (`tests/security/`)

## Scope & Target Policy
- **Target:** Isolated GitHub Actions test environment ONLY (`http://127.0.0.1:18092/tourcompanion/` and `http://127.0.0.1:18092/tourcompanion/api/`) backed by `tourcompanion_test`.
- **Never scan production** or external domains. ZAP context/scope is restricted strictly to `127.0.0.1:18092`.
- **Scan mode:** Non-destructive OWASP ZAP baseline/passive scan (`zap-baseline.py`) + defensive HTTP security checks (`run_security_baseline.mjs`). No DoS, brute-force, or destructive SQLi/command-execution fuzzing.

## Severity Classification
| Severity | Meaning |
|---|---|
| Critical | Severe compromise possible |
| High | Significant exploitable weakness |
| Medium | Meaningful security weakness |
| Low | Minor weakness |
| Informational | Hardening / observation |

## CI Failure Policy (`.github/workflows/security-tests.yml`)
The workflow **FAILS** on:
- Confirmed **Critical** or **High** vulnerabilities
- Security hardening test failures (`backend/tests/test_security_hardening.php`)
- API security/regression test failures (`tests/api/test_query_api.php`, `tests/security/run_security_baseline.mjs`)
- Test database integrity failures (`active destinations != 56`)
- Inability to build or start the isolated test environment

**Medium / Low / Informational** findings (e.g., missing optional HTTP security headers on PHP built-in server) are **reported** in `security-artifacts/security-summary.md` and ZAP reports without failing the baseline workflow.

## Running Locally (Defensive Security Checks)
```bash
# Build web-app first
cd web-app && npm ci && npm run build && cd ..

# Run defensive security baseline against isolated ci-tests/router.php + tourcompanion_test
node tests/security/run_security_baseline.mjs
```
Note: OWASP ZAP (`ghcr.io/zaproxy/zaproxy:stable`) runs inside `.github/workflows/security-tests.yml` on `ubuntu-latest` with Docker.
