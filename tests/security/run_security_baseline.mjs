import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const repoRoot = path.resolve(__dirname, '..', '..');
const outDir = path.join(repoRoot, 'security-artifacts');
fs.mkdirSync(outDir, { recursive: true });

const PORT = 18092;
const baseUrl = `http://127.0.0.1:${PORT}/tourcompanion`;
const apiUrl = `${baseUrl}/api`;
const phpBin = process.platform === 'win32' && fs.existsSync('C:\\xampp\\php\\php.exe')
  ? 'C:\\xampp\\php\\php.exe'
  : 'php';

let serverProc = null;

function waitForPort(host, port, timeoutMs = 10000) {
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
    env: { ...process.env, DB_NAME: 'tourcompanion_test' },
    stdio: 'ignore',
  });
  await waitForPort('127.0.0.1', PORT, 10000);
}

function stopServer() {
  if (serverProc && !serverProc.killed) {
    serverProc.kill();
    serverProc = null;
  }
}

const checks = [];
const headerFindings = [];

function record(category, name, passed, detail) {
  checks.push({ category, name, status: passed ? 'PASS' : 'FAIL', detail });
  console.log(`[${passed ? 'PASS' : 'FAIL'}] (${category}) ${name} — ${detail}`);
}

async function main() {
  await startServer();
  try {
    // 1. Health check
    const healthRes = await fetch(`${apiUrl}/health.php`);
    record('Health', 'API health endpoint reachable', healthRes.status === 200, `HTTP ${healthRes.status}`);

    // 2. SQLi, XSS, Command-like strings, Path traversal
    const payloadCategories = [
      ['SQLi', ["'", '"', "' OR '1'='1", '1 OR 1=1', "Marina'--"]],
      ['XSS', ['<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '"><script>alert(1)</script>']],
      ['CommandInput', ['; whoami', '&& whoami', '| whoami', '$(whoami)']],
      ['PathTraversal', ['../', '../../', '../../../', '..\\..\\']],
    ];
    for (const [cat, payloads] of payloadCategories) {
      let okAll = true;
      for (const p of payloads) {
        const res = await fetch(`${apiUrl}/query.php`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ question: p }),
        });
        const text = await res.text();
        if (![200, 400].includes(res.status) || /Fatal error|SQL syntax|mysqli_|Stack trace|<script>alert\(1\)<\/script>/i.test(text)) {
          okAll = false;
        }
      }
      record(cat, `${cat} string inputs handled safely`, okAll, `${payloads.length} payloads tested`);
    }

    // 3. Authentication & Authorization (unauthenticated & malformed token)
    const unauthProfile = await fetch(`${apiUrl}/profile.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ user_id: 1 }),
    });
    const malformedTokenRes = await fetch(`${apiUrl}/profile.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: 'Bearer invalid.malformed.token' },
      body: JSON.stringify({}),
    });
    const invalidLogin = await fetch(`${apiUrl}/login.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email: 'nonexistent@example.com', password: 'wrongpassword' }),
    });
    record(
      'Auth',
      'Unauthenticated / malformed token / invalid login rejected',
      unauthProfile.status === 401 && malformedTokenRes.status === 401 && [400, 401].includes(invalidLogin.status),
      `unauth=${unauthProfile.status}, malformed=${malformedTokenRes.status}, invalidLogin=${invalidLogin.status}`
    );

    // Cross-user authorization check using in-memory CI token for user 1 requesting user 2
    const tok1 = execFileSync(phpBin, [
      '-r',
      `require '${path.join(repoRoot, 'backend', 'auth_token.php').replace(/\\/g, '/')}'; echo issue_auth_token(['id' => 1, 'email' => 'testuser@example.com']);`,
    ], { env: { ...process.env, DB_NAME: 'tourcompanion_test' }, encoding: 'utf8' }).trim();
    const crossUserRes = await fetch(`${apiUrl}/profile.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${tok1}` },
      body: JSON.stringify({ user_id: 2 }),
    });
    const crossBody = await crossUserRes.text();
    const crossSafe = crossUserRes.status === 403 || (crossUserRes.status === 200 && !crossBody.includes('"id":2'));
    record('Authz', 'Cross-user ID tampering blocked or ignored', crossSafe, `HTTP ${crossUserRes.status}`);

    // 4. Security Headers & CORS check (observation-only for missing optional headers)
    const webRes = await fetch(`${baseUrl}/`);
    const apiCorsRes = await fetch(`${apiUrl}/health.php`, {
      headers: { Origin: 'https://evil.example' },
    });
    const headerNames = [
      'content-security-policy',
      'x-content-type-options',
      'x-frame-options',
      'referrer-policy',
      'permissions-policy',
      'cache-control',
      'access-control-allow-origin',
      'server',
      'x-powered-by',
    ];
    for (const h of headerNames) {
      headerFindings.push({
        header: h,
        web: webRes.headers.get(h) || 'MISSING',
        api: apiCorsRes.headers.get(h) || 'MISSING',
      });
    }
    const allowOrigin = apiCorsRes.headers.get('access-control-allow-origin') || '';
    const allowCreds = apiCorsRes.headers.get('access-control-allow-credentials') || '';
    const corsSafe = allowOrigin !== 'https://evil.example' && !(allowOrigin === '*' && allowCreds.toLowerCase() === 'true');
    record('CORS', 'Unauthorized Origin not echoed & no wildcard+credentials', corsSafe, `ACAO='${allowOrigin || 'NONE'}'`);
    record('Headers', 'Security headers baseline captured', true, `${headerFindings.length} headers inspected`);

    // 5. Error leakage on malformed JSON
    const badJson = await fetch(`${apiUrl}/query.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: '{"question":',
    });
    const badJsonText = await badJson.text();
    let parsedBad = null;
    try { parsedBad = JSON.parse(badJsonText); } catch {}
    record(
      'ErrorLeakage',
      'Malformed JSON returns clean 400 JSON without stack/DB leak',
      badJson.status === 400 && parsedBad !== null && !/Fatal error|mysqli|Stack trace|C:\\|\/var\//i.test(badJsonText),
      `HTTP ${badJson.status}`
    );

    // 6. Sensitive files exposure check against local test server
    const sensitivePaths = ['.env', '.git/config', '.git/HEAD', 'composer.json', 'phpinfo.php', 'backup.sql', 'database.sql'];
    const exposed = [];
    for (const sp of sensitivePaths) {
      const r1 = await fetch(`http://127.0.0.1:${PORT}/${sp}`);
      const r2 = await fetch(`${baseUrl}/${sp}`);
      // Note: router.php SPA fallback returns index.html (text/html) for /tourcompanion/* unknown paths; check for actual config/git/sql content
      const b1 = await r1.text();
      const b2 = await r2.text();
      if ((r1.status === 200 && /DB_PASS|\[core\]|ref: refs\/|CREATE TABLE|phpinfo/i.test(b1))
          || (r2.status === 200 && /DB_PASS|\[core\]|ref: refs\/|CREATE TABLE|phpinfo/i.test(b2))) {
        exposed.push(sp);
      }
    }
    record('SensitiveFiles', 'No sensitive config/git/dump files exposed', exposed.length === 0, exposed.length === 0 ? '0 exposed' : `Exposed: ${exposed.join(', ')}`);

    // Write summary markdown & JSON
    const failed = checks.filter((c) => c.status === 'FAIL').length;
    const summaryLines = [
      '# T5 Security Baseline Summary',
      '',
      `Total checks: ${checks.length} | Passed: ${checks.length - failed} | Failed: ${failed}`,
      '',
      '| Category | Check | Status | Detail |',
      '|---|---|---|---|',
      ...checks.map((c) => `| ${c.category} | ${c.name} | ${c.status} | ${c.detail} |`),
      '',
      '## Observed HTTP Response Headers',
      '| Header | Web | API |',
      '|---|---|---|',
      ...headerFindings.map((h) => `| \`${h.header}\` | \`${h.web}\` | \`${h.api}\` |`),
    ];
    fs.writeFileSync(path.join(outDir, 'security-summary.md'), summaryLines.join('\n'), 'utf8');
    fs.writeFileSync(path.join(outDir, 'security-results.json'), JSON.stringify({ checks, headerFindings }, null, 2), 'utf8');

    process.exit(failed > 0 ? 1 : 0);
  } finally {
    stopServer();
  }
}

main().catch((err) => {
  stopServer();
  console.error('Security baseline fatal error:', err);
  process.exit(1);
});
