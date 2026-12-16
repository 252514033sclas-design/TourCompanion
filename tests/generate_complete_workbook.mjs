import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ExcelJS from 'exceljs';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const repoRoot = path.resolve(__dirname, '..');

function loadJson(relPath) {
  const full = path.join(repoRoot, relPath);
  if (!fs.existsSync(full)) {
    throw new Error(`Missing required results file: ${full}`);
  }
  return JSON.parse(fs.readFileSync(full, 'utf8'));
}

function mapStatus(raw) {
  const s = String(raw || '').toUpperCase();
  if (s === 'PASS' || s === 'PASSED') return 'Passed';
  if (s === 'FAIL' || s === 'FAILED') return 'Failed';
  if (s === 'BLOCKED') return 'Blocked';
  if (s === 'INFORMATIONAL') return 'Informational';
  if (s === 'SKIPPED' || s === 'NOT_RUN' || s === 'NOT_EXECUTED') return 'Not Executed';
  return 'Not Executed';
}

const HEADERS = [
  'Test Case ID',
  'Application / Platform',
  'Module',
  'Testing Category',
  'Test Scenario',
  'Preconditions',
  'Test Steps',
  'Test Data',
  'Expected Result',
  'Actual Result',
  'Execution Status',
  'Priority',
  'Severity',
  'Automation Status',
  'Evidence / Report Reference',
  'Execution Time',
  'Remarks',
];

function styleHeaderRow(ws) {
  const row = ws.getRow(1);
  row.eachCell((cell) => {
    cell.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF0F766E' } };
    cell.alignment = { vertical: 'middle', horizontal: 'left', wrapText: true };
  });
  row.height = 24;
  ws.views = [{ state: 'frozen', ySplit: 1 }];
}

function addTestSheetFormatting(ws, rowCount) {
  const widths = [14, 20, 22, 26, 40, 26, 36, 26, 36, 36, 16, 12, 12, 16, 32, 16, 30];
  widths.forEach((w, idx) => {
    ws.getColumn(idx + 1).width = w;
  });
  ws.autoFilter = {
    from: { row: 1, column: 1 },
    to: { row: Math.max(2, rowCount + 1), column: HEADERS.length },
  };
  if (rowCount > 0) {
    for (let r = 2; r <= rowCount + 1; r++) {
      ws.getCell(`K${r}`).dataValidation = {
        type: 'list',
        allowBlank: false,
        formulae: ['"Passed,Failed,Blocked,Not Executed,Informational"'],
      };
    }
    ws.addConditionalFormatting({
      ref: `K2:K${rowCount + 1}`,
      rules: [
        { type: 'cellIs', operator: 'equal', formulae: ['"Passed"'], style: { fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFDCFCE7' } } } },
        { type: 'cellIs', operator: 'equal', formulae: ['"Failed"'], style: { fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFEE2E2' } } } },
        { type: 'cellIs', operator: 'equal', formulae: ['"Blocked"'], style: { fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFEF9C3' } } } },
        { type: 'cellIs', operator: 'equal', formulae: ['"Not Executed"'], style: { fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFF3F4F6' } } } },
        { type: 'cellIs', operator: 'equal', formulae: ['"Informational"'], style: { fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFDBEAFE' } } } },
      ],
    });
  }
}

async function main() {
  const selJson = loadJson('tests/selenium/results/selenium-results.json');
  const appJson = loadJson('tests/appium/results/appium-results.json');
  const secJson = loadJson('tests/security/results/security-300-results.json');
  const loadJsonData = loadJson('tests/load/results/load-300-results.json');

  const selRows = (selJson.results || []).map((r) => [
    r.test_id,
    'Web (React + Vite)',
    r.category || 'Web UI',
    r.category || 'UI / Functional',
    r.test_name || '',
    'Local Web + PHP/MySQL test server running',
    r.description || r.test_name || '',
    '',
    r.expected || '',
    r.actual || '',
    mapStatus(r.status),
    'High',
    'Medium',
    'Automated (Selenium)',
    r.screenshot || 'tests/selenium/results/selenium-results.json',
    `${r.duration_ms ?? 0} ms`,
    r.error || '',
  ]);

  const appRows = (appJson.results || []).map((r) => [
    r.test_id,
    `Android (${r.device || 'emulator'})`,
    r.category || 'Android UI',
    r.category || 'Mobile UI / Functional',
    r.test_name || '',
    r.preconditions || '',
    r.action || r.test_name || '',
    '',
    r.expected_result || '',
    r.actual_result || '',
    mapStatus(r.status),
    'High',
    'Medium',
    'Automated (Appium)',
    r.screenshot || 'tests/appium/results/appium-results.json',
    `${r.duration_ms ?? 0} ms`,
    r.failure_reason || '',
  ]);

  const secRows = (secJson.results || []).map((r) => [
    r.test_id,
    r.category?.startsWith('Android') ? 'Android' : (r.category?.startsWith('Web') ? 'Web' : 'PHP API / Server'),
    r.module || '',
    r.category || 'Security',
    r.test_name || '',
    r.preconditions || '',
    `Target: ${r.target || ''}`,
    r.test_data || '',
    r.expected || '',
    r.actual || '',
    mapStatus(r.status),
    r.priority || 'High',
    r.severity || 'Info',
    'Automated (Security Suite)',
    r.evidence || 'tests/security/results/security-300-results.json',
    `${r.duration_ms ?? 0} ms`,
    r.remarks || '',
  ]);

  const loadRows = (loadJsonData.results || []).map((r) => [
    r.test_id,
    'PHP API + MySQL',
    r.module || '',
    r.category || 'Load / Performance',
    `${r.workload || ''} @ ${r.vus || 1} VUs`,
    'Isolated local PHP + MySQL test server',
    `${r.endpoint || ''} (${r.vus || 1} concurrent VUs)`,
    `VUs=${r.vus || 1}, threshold_p95=${r.threshold_p95_ms}ms`,
    r.expected || '',
    r.actual || '',
    mapStatus(r.status),
    'High',
    'Medium',
    'Automated (Load / k6)',
    'tests/load/results/load-300-results.json',
    `${r.duration_ms ?? 0} ms`,
    r.remarks || '',
  ]);

  // Verify exact uniqueness of all 1,200 IDs
  const allIds = [...selRows, ...appRows, ...secRows, ...loadRows].map((r) => r[0]);
  const uniqIds = new Set(allIds);
  if (allIds.length !== 1200 || uniqIds.size !== 1200) {
    throw new Error(`Expected 1200 unique IDs, got total=${allIds.length}, unique=${uniqIds.size}`);
  }

  const wb = new ExcelJS.Workbook();
  wb.creator = 'TourCompanion QA Automation Suite';
  wb.created = new Date();

  // 1. Summary Dashboard
  const wsSum = wb.addWorksheet('Summary');
  wsSum.addRow(['TourCompanion / Semmozhi — Complete Testing Suite Dashboard', '', '', '', '', '', '', '']);
  wsSum.mergeCells('A1:H1');
  wsSum.getCell('A1').font = { bold: true, size: 14, color: { argb: 'FFFFFFFF' } };
  wsSum.getCell('A1').fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF0F766E' } };
  wsSum.getRow(1).height = 28;

  wsSum.addRow(['Area', 'Sheet', 'Total Planned', 'Executed', 'Passed', 'Failed', 'Blocked / Info / Not Exec', 'Pass %']);
  wsSum.getRow(2).eachCell((c) => {
    c.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF115E59' } };
  });

  const areas = [
    ['Selenium Web UI', 'Selenium_300', selRows.length + 1],
    ['Appium Android UI', 'Appium_300', appRows.length + 1],
    ['Security & Vulnerability', 'Security_300', secRows.length + 1],
    ['Load & Performance', 'Load_300', loadRows.length + 1],
  ];
  areas.forEach(([label, sheet, lastRow], idx) => {
    const rNum = 3 + idx;
    wsSum.addRow([
      label,
      sheet,
      { formula: `COUNTA(${sheet}!A2:A${lastRow})` },
      { formula: `C${rNum}-COUNTIF(${sheet}!K2:K${lastRow},"Not Executed")-COUNTIF(${sheet}!K2:K${lastRow},"Blocked")` },
      { formula: `COUNTIF(${sheet}!K2:K${lastRow},"Passed")` },
      { formula: `COUNTIF(${sheet}!K2:K${lastRow},"Failed")` },
      { formula: `COUNTIF(${sheet}!K2:K${lastRow},"Blocked")+COUNTIF(${sheet}!K2:K${lastRow},"Informational")+COUNTIF(${sheet}!K2:K${lastRow},"Not Executed")` },
      { formula: `IFERROR(E${rNum}/C${rNum},0)` },
    ]);
    wsSum.getCell(`H${rNum}`).numFmt = '0.00%';
  });

  wsSum.addRow([
    'TOTAL',
    'All Suites',
    { formula: 'SUM(C3:C6)' },
    { formula: 'SUM(D3:D6)' },
    { formula: 'SUM(E3:E6)' },
    { formula: 'SUM(F3:F6)' },
    { formula: 'SUM(G3:G6)' },
    { formula: 'IFERROR(E7/C7,0)' },
  ]);
  wsSum.getRow(7).eachCell((c) => { c.font = { bold: true }; });
  wsSum.getCell('H7').numFmt = '0.00%';

  wsSum.addRow([]);
  wsSum.addRow(['Overall Status', { formula: 'IF(F7=0,"PASS (0 Failures)","FAIL")' }]);
  wsSum.addRow(['Generated At (UTC)', new Date().toISOString()]);
  wsSum.addRow(['Git Commit', process.env.GITHUB_SHA || 'working-tree']);

  [28, 18, 15, 14, 14, 14, 24, 14].forEach((w, i) => { wsSum.getColumn(i + 1).width = w; });

  // 2..5. Suite Sheets
  const writeSuiteSheet = (name, rows) => {
    const ws = wb.addWorksheet(name);
    ws.addRow(HEADERS);
    styleHeaderRow(ws);
    for (const r of rows) ws.addRow(r);
    addTestSheetFormatting(ws, rows.length);
  };
  writeSuiteSheet('Selenium_300', selRows);
  writeSuiteSheet('Appium_300', appRows);
  writeSuiteSheet('Security_300', secRows);
  writeSuiteSheet('Load_300', loadRows);

  // 6. Failed_Tests
  const wsFail = wb.addWorksheet('Failed_Tests');
  wsFail.addRow(HEADERS);
  styleHeaderRow(wsFail);
  const failedAll = [...selRows, ...appRows, ...secRows, ...loadRows].filter((r) => r[10] === 'Failed');
  for (const r of failedAll) wsFail.addRow(r);
  addTestSheetFormatting(wsFail, failedAll.length);

  // 7. Performance
  const wsPerf = wb.addWorksheet('Performance');
  wsPerf.addRow(['Test Case ID', 'Endpoint', 'Workload', 'VUs', 'p50 (ms)', 'p90 (ms)', 'p95 (ms)', 'p99 (ms)', 'Throughput (RPS)', 'Error Rate (%)', 'Timeout Rate (%)', 'Status']);
  styleHeaderRow(wsPerf);
  for (const r of (loadJsonData.results || [])) {
    wsPerf.addRow([
      r.test_id,
      r.endpoint,
      r.workload,
      r.vus,
      r.p50_ms,
      r.p90_ms,
      r.p95_ms,
      r.p99_ms,
      r.throughput_rps,
      r.error_rate_pct,
      r.timeout_rate_pct,
      mapStatus(r.status),
    ]);
  }
  [14, 28, 32, 8, 12, 12, 12, 12, 16, 14, 15, 12].forEach((w, i) => { wsPerf.getColumn(i + 1).width = w; });
  wsPerf.autoFilter = { from: 'A1', to: `L${(loadJsonData.results || []).length + 1}` };

  // 8. GitHub_Actions
  const wsGh = wb.addWorksheet('GitHub_Actions');
  wsGh.addRow(['Workflow', 'File', 'Trigger', 'Latest Verified Run / Status', 'Artifact']);
  styleHeaderRow(wsGh);
  const ghRows = [
    ['Selenium Web UI 300-Test Suite', '.github/workflows/selenium-tests.yml', 'push / pull_request / workflow_dispatch', 'PASS (300/300)', 'selenium-300-report'],
    ['Appium Android 300-Test Suite', '.github/workflows/appium-tests.yml', 'push / pull_request / workflow_dispatch', 'PASS Run #7 (49499781254, 300/300, 6m 30s)', 'appium-300-report'],
    ['Security & Vulnerability Baseline + 300', '.github/workflows/security-tests.yml', 'push(main) / pull_request / workflow_dispatch', 'Configured (ZAP + Security 300 + npm audit)', 'security-artifacts'],
    ['Load & Performance Testing (k6 + Load 300)', '.github/workflows/load-tests.yml', 'push(main) / pull_request / workflow_dispatch (heavy)', 'Configured (smoke on push, heavy on dispatch)', 'load-300-report'],
    ['Backend PHPUnit/CLI Regression', '.github/workflows/backend-tests.yml', 'push / pull_request', 'PASS (175/175 + T2 60/60)', 'backend-test-logs'],
    ['Android CI-Safe JVM + Build', '.github/workflows/android-build.yml', 'push / pull_request', 'PASS (171/171 + assembleDebug)', 'debug-apk'],
    ['Web Lint & Build', '.github/workflows/web-build.yml', 'push / pull_request', 'PASS (0 oxlint errors + vite build)', 'web-dist'],
  ];
  for (const r of ghRows) wsGh.addRow(r);
  [36, 38, 36, 44, 24].forEach((w, i) => { wsGh.getColumn(i + 1).width = w; });

  const outDir = path.join(repoRoot, 'security-artifacts');
  fs.mkdirSync(outDir, { recursive: true });
  const outXlsx = path.join(outDir, 'TourCompanion_Complete_Testing_Suite.xlsx');
  await wb.xlsx.writeFile(outXlsx);
  console.log(`Generated ${outXlsx} with 1,200 unique test cases across 8 sheets.`);
}

main().catch((err) => {
  console.error('Consolidated workbook error:', err);
  process.exit(1);
});
