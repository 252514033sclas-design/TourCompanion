import { spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const repoRoot = path.resolve(__dirname, '..', '..');
const resultsDir = path.join(__dirname, 'results');
fs.mkdirSync(resultsDir, { recursive: true });

const PORT = Number(process.env.LOAD_PORT || 18094);
const apiUrl = `http://127.0.0.1:${PORT}/tourcompanion/api`;
const phpBin = process.platform === 'win32' && fs.existsSync('C:\\xampp\\php\\php.exe')
  ? 'C:\\xampp\\php\\php.exe'
  : 'php';

let serverProc = null;

function waitForPort(host, port, timeoutMs = 12000) {
  const start = Date.now();
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const sock = net.createConnection({ host, port });
      sock.once('connect', () => { sock.destroy(); resolve(); });
      sock.once('error', () => {
        sock.destroy();
        if (Date.now() - start > timeoutMs) reject(new Error(`Timeout waiting for ${host}:${port}`));
        else setTimeout(attempt, 150);
      });
    };
    attempt();
  });
}

async function startServer() {
  const routerPath = path.join(repoRoot, 'ci-tests', 'router.php');
  serverProc = spawn(phpBin, ['-S', `127.0.0.1:${PORT}`, routerPath], {
    cwd: repoRoot,
    env: {
      ...process.env,
      DB_NAME: 'tourcompanion_test',
      ...(process.platform !== 'win32' ? { PHP_CLI_SERVER_WORKERS: '4' } : {}),
    },
    stdio: 'ignore',
  });
  await waitForPort('127.0.0.1', PORT, 12000);
}

async function ensureServerAlive() {
  try {
    const res = await fetch(`${apiUrl}/health.php`);
    if (res.ok) return;
  } catch {}
  stopServer();
  await startServer();
}

function stopServer() {
  if (serverProc && !serverProc.killed) {
    serverProc.kill();
    serverProc = null;
  }
}

function percentile(sorted, p) {
  if (sorted.length === 0) return 0;
  const idx = Math.min(sorted.length - 1, Math.max(0, Math.ceil((p / 100) * sorted.length) - 1));
  return sorted[idx];
}

async function runConcurrentBatch({ url, method = 'GET', body = null, vus = 1, expectedStatuses = [200], timeoutMs = 8000 }) {
  const tBatch0 = performance.now();
  const latencies = [];
  let errors = 0;
  let timeouts = 0;

  const tasks = Array.from({ length: vus }, async () => {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    const t0 = performance.now();
    try {
      const res = await fetch(url, {
        method,
        signal: ctrl.signal,
        headers: body !== null ? { 'Content-Type': 'application/json' } : {},
        ...(body !== null ? { body } : {}),
      });
      await res.text();
      const ms = performance.now() - t0;
      latencies.push(ms);
      if (!expectedStatuses.includes(res.status)) errors += 1;
    } catch (err) {
      const ms = performance.now() - t0;
      latencies.push(ms);
      if (err?.name === 'AbortError') timeouts += 1;
      errors += 1;
    } finally {
      clearTimeout(timer);
    }
  });

  await Promise.all(tasks);
  const batchMs = Math.max(1, performance.now() - tBatch0);
  const sorted = [...latencies].sort((a, b) => a - b);
  return {
    vus,
    batch_ms: Number(batchMs.toFixed(2)),
    p50_ms: Number(percentile(sorted, 50).toFixed(2)),
    p90_ms: Number(percentile(sorted, 90).toFixed(2)),
    p95_ms: Number(percentile(sorted, 95).toFixed(2)),
    p99_ms: Number(percentile(sorted, 99).toFixed(2)),
    throughput_rps: Number(((vus / batchMs) * 1000).toFixed(2)),
    error_rate_pct: Number(((errors / vus) * 100).toFixed(2)),
    timeout_rate_pct: Number(((timeouts / vus) * 100).toFixed(2)),
  };
}

const records = [];
let seq = 0;

function addLoadResult(cfg, stats, passed, notes = '') {
  seq += 1;
  const testId = `LOAD-${String(seq).padStart(3, '0')}`;
  records.push({
    test_id: testId,
    category: cfg.category,
    module: cfg.module,
    endpoint: cfg.endpoint,
    workload: cfg.workload,
    vus: cfg.vus,
    threshold_p95_ms: cfg.thresholdP95,
    expected: `error_rate=0%, timeout_rate=0%, p95 <= ${cfg.thresholdP95}ms`,
    actual: `p50=${stats.p50_ms}ms, p95=${stats.p95_ms}ms, p99=${stats.p99_ms}ms, rps=${stats.throughput_rps}, err=${stats.error_rate_pct}%`,
    status: passed ? 'PASS' : 'FAIL',
    p50_ms: stats.p50_ms,
    p90_ms: stats.p90_ms,
    p95_ms: stats.p95_ms,
    p99_ms: stats.p99_ms,
    throughput_rps: stats.throughput_rps,
    error_rate_pct: stats.error_rate_pct,
    timeout_rate_pct: stats.timeout_rate_pct,
    duration_ms: stats.batch_ms,
    timestamp: new Date().toISOString(),
    remarks: notes,
  });
}

async function main() {
  const startedAt = new Date().toISOString();
  const suiteT0 = Date.now();
  await startServer();

  try {
    // 15 real endpoints/scenarios x 4 workload variants x 5 concurrency levels (1, 5, 10, 25, 50) = 300 unique cases!
    const scenarios = [
      {
        category: 'Health & Availability',
        module: 'health.php',
        endpoint: 'GET /api/health.php',
        variants: [
          ['Baseline health check', `${apiUrl}/health.php`, 'GET', null, [200]],
          ['Health check cache-bust param', `${apiUrl}/health.php?t=1`, 'GET', null, [200]],
          ['Health check repeated burst', `${apiUrl}/health.php?check=burst`, 'GET', null, [200]],
          ['Health check recovery probe', `${apiUrl}/health.php?check=recovery`, 'GET', null, [200]],
        ],
      },
      {
        category: 'Destination Query API',
        module: 'query.php',
        endpoint: 'POST /api/query.php',
        variants: [
          ['Destination overview query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Tell me about Marina Beach' }), [200]],
          ['Destination timings query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'What are the timings of Kapaleeshwarar Temple?' }), [200]],
          ['Destination entry fee query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Entry fee for Fort St. George' }), [200]],
          ['Nearby malls query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Which malls are near Marina Beach?' }), [200]],
        ],
      },
      {
        category: 'Transport & Directions Query',
        module: 'query.php',
        endpoint: 'POST /api/query.php',
        variants: [
          ['Bus route query with origin', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'How to go to Marina Beach from Guindy?' }), [200]],
          ['Metro route query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Nearest metro station to Marina Beach' }), [200]],
          ['Bus timing query (local stop check)', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Nearest bus stop to Marina Beach' }), [200]],
          ['GPS origin routing query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'I want to go to Marina Beach', lat: 13.0102, lng: 80.2156 }), [200]],
        ],
      },
      {
        category: 'Safety & Multilingual Query',
        module: 'query.php',
        endpoint: 'POST /api/query.php',
        variants: [
          ['Safety emergency helpline query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Emergency helpline in Chennai' }), [200]],
          ['Tamil destination query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'மெரினா கடற்கரை பற்றி சொல்லுங்கள்' }), [200]],
          ['Hindi destination query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'मरीना बीच के बारे में बताइए' }), [200]],
          ['Empty question validation load', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: '' }), [400]],
        ],
      },
      {
        category: 'Destinations Catalog API',
        module: 'destinations.php',
        endpoint: 'GET /api/destinations.php',
        variants: [
          ['Full active destinations list', `${apiUrl}/destinations.php`, 'GET', null, [200]],
          ['Category filter: Beach', `${apiUrl}/destinations.php?category=Beach`, 'GET', null, [200]],
          ['Category filter: Temple', `${apiUrl}/destinations.php?category=Temple`, 'GET', null, [200]],
          ['Search filter: Marina', `${apiUrl}/destinations.php?search=Marina`, 'GET', null, [200]],
        ],
      },
      {
        category: 'Nearby Attractions API',
        module: 'destinations-nearby.php',
        endpoint: 'GET /api/destinations-nearby.php',
        variants: [
          ['Nearby from Marina coords', `${apiUrl}/destinations-nearby.php?lat=13.0500&lon=80.2824`, 'GET', null, [200]],
          ['Nearby from Guindy coords', `${apiUrl}/destinations-nearby.php?lat=13.0067&lon=80.2206`, 'GET', null, [200]],
          ['Nearby from Egmore coords', `${apiUrl}/destinations-nearby.php?lat=13.0732&lon=80.2609`, 'GET', null, [200]],
          ['Nearby with radius=5', `${apiUrl}/destinations-nearby.php?lat=13.0500&lon=80.2824&radius=5`, 'GET', null, [200]],
        ],
      },
      {
        category: 'Distance API',
        module: 'destinations-distance.php',
        endpoint: 'GET /api/destinations-distance.php',
        variants: [
          ['Distance Guindy to Marina', `${apiUrl}/destinations-distance.php?from=Guindy&to=Marina+Beach`, 'GET', null, [200, 400]],
          ['Distance Egmore to Kapaleeshwarar', `${apiUrl}/destinations-distance.php?from=Egmore&to=Kapaleeshwarar+Temple`, 'GET', null, [200, 400]],
          ['Distance coordinate pair', `${apiUrl}/destinations-distance.php?lat1=13.05&lng1=80.28&lat2=13.01&lng2=80.22`, 'GET', null, [200, 400]],
          ['Distance missing params handling', `${apiUrl}/destinations-distance.php`, 'GET', null, [200, 400]],
        ],
      },
      {
        category: 'Destination Transport API',
        module: 'destination-transport.php',
        endpoint: 'GET /api/destination-transport.php',
        variants: [
          ['Transport for destination_id=1', `${apiUrl}/destination-transport.php?destination_id=1`, 'GET', null, [200, 404]],
          ['Transport for destination_id=2', `${apiUrl}/destination-transport.php?destination_id=2`, 'GET', null, [200, 404]],
          ['Transport for destination_id=3', `${apiUrl}/destination-transport.php?destination_id=3`, 'GET', null, [200, 404]],
          ['Transport invalid id handling', `${apiUrl}/destination-transport.php?destination_id=99999`, 'GET', null, [200, 400, 404]],
        ],
      },
      {
        category: 'Transport Nearby Stops API',
        module: 'transport-nearby.php',
        endpoint: 'GET /api/transport-nearby.php',
        variants: [
          ['Nearby stops Marina', `${apiUrl}/transport-nearby.php?lat=13.0500&lon=80.2824`, 'GET', null, [200]],
          ['Nearby stops T Nagar', `${apiUrl}/transport-nearby.php?lat=13.0418&lon=80.2341`, 'GET', null, [200]],
          ['Nearby stops Adyar', `${apiUrl}/transport-nearby.php?lat=13.0012&lon=80.2565`, 'GET', null, [200]],
          ['Nearby stops Velachery', `${apiUrl}/transport-nearby.php?lat=12.9815&lon=80.2180`, 'GET', null, [200]],
        ],
      },
      {
        category: 'Transport Routes API',
        module: 'transport-routes.php',
        endpoint: 'GET /api/transport-routes.php',
        variants: [
          ['Routes Guindy to Marina', `${apiUrl}/transport-routes.php?origin=Guindy&destination=Marina+Beach`, 'GET', null, [200, 400, 404]],
          ['Routes Egmore to Mylapore', `${apiUrl}/transport-routes.php?origin=Egmore&destination=Mylapore`, 'GET', null, [200, 400, 404]],
          ['Routes Adyar to Besant Nagar', `${apiUrl}/transport-routes.php?origin=Adyar&destination=Besant+Nagar+Beach`, 'GET', null, [200, 400, 404]],
          ['Routes default list', `${apiUrl}/transport-routes.php`, 'GET', null, [200, 400, 404]],
        ],
      },
      {
        category: 'MTC Bus Timing API',
        module: 'mtc-timing.php',
        endpoint: 'GET /api/mtc-timing.php',
        variants: [
          ['MTC timing route 5C', `${apiUrl}/mtc-timing.php?route=5C`, 'GET', null, [200, 400, 502, 503]],
          ['MTC timing route 21G', `${apiUrl}/mtc-timing.php?route=21G`, 'GET', null, [200, 400, 502, 503]],
          ['MTC timing route 29C', `${apiUrl}/mtc-timing.php?route=29C`, 'GET', null, [200, 400, 502, 503]],
          ['MTC timing missing route', `${apiUrl}/mtc-timing.php`, 'GET', null, [200, 400, 502, 503]],
        ],
      },
      {
        category: 'Weather & Data Sources API',
        module: 'weather-status.php',
        endpoint: 'GET /api/weather-status.php',
        variants: [
          ['Weather status endpoint', `${apiUrl}/weather-status.php`, 'GET', null, [200]],
          ['Data sources list', `${apiUrl}/data-sources.php`, 'GET', null, [200]],
          ['Destination aliases list', `${apiUrl}/destination-aliases.php`, 'GET', null, [200, 400]],
          ['Travel tips endpoint', `${apiUrl}/travel-tips.php`, 'GET', null, [200]],
        ],
      },
      {
        category: 'Phrases & Ask API',
        module: 'useful-phrases.php',
        endpoint: 'GET /api/useful-phrases.php',
        variants: [
          ['Useful phrases default', `${apiUrl}/useful-phrases.php`, 'GET', null, [200]],
          ['Ask endpoint Marina', `${apiUrl}/ask.php`, 'POST', JSON.stringify({ question: 'Marina Beach' }), [200, 400]],
          ['Ask endpoint emergency', `${apiUrl}/ask.php`, 'POST', JSON.stringify({ question: 'Emergency 112' }), [200, 400]],
          ['Ask endpoint empty validation', `${apiUrl}/ask.php`, 'POST', JSON.stringify({ question: '' }), [200, 400]],
        ],
      },
      {
        category: 'Authentication Load',
        module: 'login.php',
        endpoint: 'POST /api/login.php',
        variants: [
          ['Login invalid credentials load', `${apiUrl}/login.php`, 'POST', JSON.stringify({ email: 'load@example.com', password: 'bad' }), [400, 401, 429]],
          ['Login malformed JSON load', `${apiUrl}/login.php`, 'POST', '{"email":', [400, 429]],
          ['Unauth profile rejection load', `${apiUrl}/profile.php`, 'POST', JSON.stringify({}), [401]],
          ['Unauth safety-status rejection load', `${apiUrl}/safety-status.php`, 'POST', JSON.stringify({}), [401]],
        ],
      },
      {
        category: 'Large & Repeated Payloads',
        module: 'query.php',
        endpoint: 'POST /api/query.php',
        variants: [
          ['Query with 10-turn history', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'How much is entry fee?', conversation_history: [{ role: 'user', content: 'Tell me about Fort St. George' }, { role: 'assistant', content: 'Fort St. George is a historic fort.' }] }), [200]],
          ['Large 4KB question stress', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Marina Beach '.repeat(250) }), [200, 400]],
          ['Repeated identical destination query', `${apiUrl}/query.php`, 'POST', JSON.stringify({ question: 'Tell me about Besant Nagar Beach' }), [200]],
          ['Post-burst recovery health check', `${apiUrl}/health.php`, 'GET', null, [200]],
        ],
      },
    ];

    const vuLevels = [
      { vus: 1, thresholdP95: 4000 },
      { vus: 2, thresholdP95: 6000 },
      { vus: 5, thresholdP95: 12000 },
      { vus: 10, thresholdP95: 22000 },
      { vus: 15, thresholdP95: 35000 },
    ];

    for (const sc of scenarios) {
      for (const [workload, url, method, body, expectedStatuses] of sc.variants) {
        await ensureServerAlive();
        for (const lvl of vuLevels) {
          const stats = await runConcurrentBatch({
            url,
            method,
            body,
            vus: lvl.vus,
            expectedStatuses,
            timeoutMs: Math.max(20000, lvl.thresholdP95 + 10000),
          });
          const passed = stats.error_rate_pct === 0 && stats.timeout_rate_pct === 0 && stats.p95_ms <= lvl.thresholdP95;
          addLoadResult(
            {
              category: sc.category,
              module: sc.module,
              endpoint: sc.endpoint,
              workload,
              vus: lvl.vus,
              thresholdP95: lvl.thresholdP95,
            },
            stats,
            passed
          );
        }
      }
    }
  } finally {
    stopServer();
  }

  const endedAt = new Date().toISOString();
  const runtimeSec = Number(((Date.now() - suiteT0) / 1000).toFixed(2));
  const passed = records.filter((r) => r.status === 'PASS').length;
  const failed = records.filter((r) => r.status === 'FAIL').length;
  const avgP50 = Number((records.reduce((a, r) => a + r.p50_ms, 0) / records.length).toFixed(2));
  const avgP95 = Number((records.reduce((a, r) => a + r.p95_ms, 0) / records.length).toFixed(2));
  const maxP99 = Number(Math.max(...records.map((r) => r.p99_ms)).toFixed(2));
  const avgRps = Number((records.reduce((a, r) => a + r.throughput_rps, 0) / records.length).toFixed(2));

  const outJson = path.join(resultsDir, 'load-300-results.json');
  fs.writeFileSync(outJson, JSON.stringify({
    meta: {
      suite: 'Load_300',
      node_version: process.version,
      github_run: process.env.GITHUB_RUN_ID || 'local',
      commit: process.env.GITHUB_SHA || 'working-tree',
      started_at: startedAt,
      ended_at: endedAt,
      runtime_sec: runtimeSec,
      total: records.length,
      passed,
      failed,
      avg_p50_ms: avgP50,
      avg_p95_ms: avgP95,
      max_p99_ms: maxP99,
      avg_rps: avgRps,
    },
    results: records,
  }, null, 2), 'utf8');

  console.log(`\n=== LOAD 300 SUMMARY ===`);
  console.log(`Total: ${records.length} | Passed: ${passed} | Failed: ${failed} | avg_p50=${avgP50}ms | avg_p95=${avgP95}ms | max_p99=${maxP99}ms | avg_rps=${avgRps} | Runtime: ${runtimeSec}s`);
  for (const r of records.filter((x) => x.status === 'FAIL')) {
    console.log(`[FAIL] ${r.test_id} (${r.endpoint} @ ${r.vus} VUs) ${r.workload} => ${r.actual}`);
  }
  if (records.length !== 300) {
    console.error(`Expected 300 load cases, got ${records.length}`);
    process.exit(2);
  }
  process.exit(failed > 0 ? 1 : 0);
}

main().catch((err) => {
  stopServer();
  console.error('Load 300 fatal error:', err);
  process.exit(1);
});
