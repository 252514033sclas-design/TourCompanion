# Tour Companion / Semmozhi — Selenium Web UI Baseline (`tests/selenium/`)

Automated Selenium WebDriver baseline suite for the React + TypeScript + Vite web application (`web-app/`).

## Prerequisites
- **Node.js 20+** and `npm`
- **Google Chrome / Chromium** (headless)
- **PHP 8.2+ & MySQL (`tourcompanion_test`)** when running the unified built-in server (`ci-tests/router.php`)
- Built web assets in `web-app/dist/` (`cd web-app && npm run build`)

## Dependencies
Installed locally under `tests/selenium/node_modules/` (gitignored):
- `selenium-webdriver`

Install with:
```bash
cd tests/selenium
npm ci || npm install
```

## Running Locally
```bash
# 1. Build web-app if not already built
cd web-app && npm run build && cd ..

# 2. Run Selenium baseline (auto-starts isolated PHP + Web server on 127.0.0.1:18094 against tourcompanion_test)
node tests/selenium/test_selenium_baseline.mjs
```

Optional environment variables:
- `SEMMOZHI_WEB_URL`: Target an already-running web server (e.g. `http://127.0.0.1:4173/tourcompanion`) instead of auto-starting `ci-tests/router.php`.
- `SEMMOZHI_TEST_EMAIL` / `SEMMOZHI_TEST_PASSWORD`: Credentials for real UI login (otherwise read-only browser session state is used without modifying DB).

## Artifacts
Failure screenshots are saved under `tests/selenium/artifacts/` (gitignored).
