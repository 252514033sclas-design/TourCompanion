import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Builder, By, Key, logging, until } from 'selenium-webdriver';
import chrome from 'selenium-webdriver/chrome.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const repoRoot = path.resolve(__dirname, '..', '..');
const artifactsDir = path.join(__dirname, 'artifacts');
fs.mkdirSync(artifactsDir, { recursive: true });

const PORT = 18094;
const externalWebUrl = process.env.SEMMOZHI_WEB_URL || '';
const baseUrl = externalWebUrl || `http://127.0.0.1:${PORT}/tourcompanion`;

let serverProc = null;

function waitForPort(host, port, timeoutMs = 10000) {
  const start = Date.now();
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const sock = net.createConnection({ host, port });
      sock.once('connect', () => {
        sock.destroy();
        resolve();
      });
      sock.once('error', () => {
        sock.destroy();
        if (Date.now() - start > timeoutMs) {
          reject(new Error(`Server did not listen on ${host}:${port} within ${timeoutMs}ms`));
        } else {
          setTimeout(attempt, 150);
        }
      });
    };
    attempt();
  });
}

async function startLocalServerIfNeeded() {
  if (externalWebUrl) return;
  const distIndex = path.join(repoRoot, 'web-app', 'dist', 'index.html');
  if (!fs.existsSync(distIndex)) {
    throw new Error(`Missing web-app/dist/index.html. Run 'npm run build' in web-app/ first.`);
  }
  const phpBin = process.platform === 'win32' && fs.existsSync('C:\\xampp\\php\\php.exe')
    ? 'C:\\xampp\\php\\php.exe'
    : 'php';
  const routerPath = path.join(repoRoot, 'ci-tests', 'router.php');
  serverProc = spawn(phpBin, ['-S', `127.0.0.1:${PORT}`, routerPath], {
    cwd: repoRoot,
    env: { ...process.env, DB_NAME: 'tourcompanion_test' },
    stdio: 'ignore',
  });
  await waitForPort('127.0.0.1', PORT, 10000);
}

function stopLocalServer() {
  if (serverProc && !serverProc.killed) {
    serverProc.kill();
    serverProc = null;
  }
}

const results = [];
const consoleFindings = { error: [], warning: [], info: [] };

async function saveFailureScreenshot(driver, testName) {
  const safe = testName.replace(/[^a-zA-Z0-9_-]+/g, '_').toLowerCase();
  const outPath = path.join(artifactsDir, `${safe}_failure.png`);
  try {
    const b64 = await driver.takeScreenshot();
    fs.writeFileSync(outPath, Buffer.from(b64, 'base64'));
    return outPath;
  } catch {
    return null;
  }
}

async function runTest(driver, name, fn) {
  const t0 = Date.now();
  try {
    await fn();
    const ms = Date.now() - t0;
    results.push({ name, status: 'PASS', ms, detail: '', screenshot: null });
    console.log(`[PASS] ${name} (${ms} ms)`);
  } catch (err) {
    const ms = Date.now() - t0;
    const shot = await saveFailureScreenshot(driver, name);
    const msg = err && err.message ? err.message : String(err);
    results.push({ name, status: 'FAIL', ms, detail: msg, screenshot: shot });
    console.log(`[FAIL] ${name} (${ms} ms) — ${msg}${shot ? ` [screenshot: ${shot}]` : ''}`);
  }
}

async function collectBrowserLogs(driver) {
  try {
    const entries = await driver.manage().logs().get(logging.Type.BROWSER);
    for (const e of entries) {
      const lvl = e.level?.name || 'INFO';
      if (lvl === 'SEVERE') {
        consoleFindings.error.push(e.message);
      } else if (lvl === 'WARNING') {
        consoleFindings.warning.push(e.message);
      } else {
        consoleFindings.info.push(e.message);
      }
    }
  } catch {
    // Browser log type may not be exposed on all drivers
  }
}

function assert(cond, msg) {
  if (!cond) throw new Error(msg);
}

async function ensureAuthenticated(driver) {
  const testEmail = process.env.SEMMOZHI_TEST_EMAIL || '';
  const testPass = process.env.SEMMOZHI_TEST_PASSWORD || '';
  if (testEmail && testPass) {
    await driver.get(`${baseUrl}/#/login`);
    const emailEl = await driver.wait(until.elementLocated(By.css("input[type='email']")), 8000);
    await emailEl.clear();
    await emailEl.sendKeys(testEmail);
    const passEl = await driver.findElement(By.css("input[type='password']"));
    await passEl.clear();
    await passEl.sendKeys(testPass);
    await driver.findElement(By.css("button[type='submit']")).click();
    await driver.wait(async () => !(await driver.getCurrentUrl()).includes('#/login'), 8000);
    return;
  }
  // Mint a read-only bearer token in memory for user_id=1 in tourcompanion_test (zero DB writes)
  const phpBin = process.platform === 'win32' && fs.existsSync('C:\\xampp\\php\\php.exe')
    ? 'C:\\xampp\\php\\php.exe'
    : 'php';
  const token = execFileSync(phpBin, [
    '-r',
    `require '${path.join(repoRoot, 'backend', 'auth_token.php').replace(/\\/g, '/')}'; echo issue_auth_token(['id' => 1, 'email' => 'testuser@example.com']);`,
  ], { env: { ...process.env, DB_NAME: 'tourcompanion_test' }, encoding: 'utf8' }).trim();

  await driver.get(`${baseUrl}/#/login`);
  await driver.wait(until.elementLocated(By.css("input[type='email']")), 8000);
  await driver.executeScript(`
    localStorage.setItem('tc_token', arguments[0]);
    localStorage.setItem('tc_user', JSON.stringify({
      id: 1,
      name: 'Test User',
      email: 'testuser@example.com',
      language: 'en'
    }));
  `, token);
  await driver.get(`${baseUrl}/#/`);
  await driver.navigate().refresh();
  await driver.wait(until.elementLocated(By.css('aside nav')), 8000);
}

async function main() {
  const suiteStart = Date.now();
  await startLocalServerIfNeeded();

  const opts = new chrome.Options();
  opts.addArguments('--headless=new', '--no-sandbox', '--disable-dev-shm-usage', '--window-size=1366,768');
  const prefs = new logging.Preferences();
  prefs.setLevel(logging.Type.BROWSER, logging.Level.ALL);
  opts.setLoggingPrefs(prefs);

  const driver = await new Builder().forBrowser('chrome').setChromeOptions(opts).build();

  try {
    // A. Application startup
    await runTest(driver, 'A_Startup_PageLoads', async () => {
      await driver.get(`${baseUrl}/`);
      const title = await driver.getTitle();
      assert(title && title.trim().length > 0, `Expected non-empty title, got '${title}'`);
      await driver.wait(until.elementLocated(By.css('#root')), 8000);
      await driver.wait(async () => {
        const bodyText = await driver.findElement(By.css('body')).getText();
        return bodyText.trim().length > 20;
      }, 8000, 'Main page body rendered empty after Suspense load');
    });

    // Multilingual UI test on AuthShell (EN / TA / HI)
    await runTest(driver, 'D4_Multilingual_LoginUI_EN_TA_HI', async () => {
      await driver.get(`${baseUrl}/#/login`);
      await driver.wait(until.elementLocated(By.css("input[type='email']")), 8000);
      const taBtn = await driver.findElement(By.xpath("//button[contains(., 'தமிழ்')]"));
      await taBtn.click();
      await driver.wait(async () => (await driver.findElement(By.css('body')).getText()).includes('மீண்டும் வருக'), 5000);
      const hiBtn = await driver.findElement(By.xpath("//button[contains(., 'हिन्दी')]"));
      await hiBtn.click();
      await driver.wait(async () => (await driver.findElement(By.css('body')).getText()).includes('वापसी पर स्वागत'), 5000);
      const enBtn = await driver.findElement(By.xpath("//button[contains(., 'English')]"));
      await enBtn.click();
      await driver.wait(async () => (await driver.findElement(By.css('body')).getText()).includes('Welcome back'), 5000);
    });

    // Authenticate read-only session
    await ensureAuthenticated(driver);

    // B. Main navigation
    const navRoutes = [
      ['Home', '#/'],
      ['Ask Semmozhi', '#/chat'],
      ['Explore', '#/explore'],
      ['Travel Tips', '#/tips'],
      ['Packing List', '#/packing'],
      ['Safety & 112', '#/safety'],
      ['Data Sources', '#/data-sources'],
      ['Profile', '#/profile'],
      ['Settings', '#/settings'],
    ];
    await runTest(driver, 'B_Main_Navigation_AllLinks', async () => {
      for (const [label, expectedHash] of navRoutes) {
        const link = await driver.wait(
          until.elementLocated(By.xpath(`//aside//nav//a[contains(., '${label}')]`)),
          5000
        );
        await link.click();
        await driver.wait(async () => (await driver.getCurrentUrl()).includes(expectedHash), 5000);
        const text = await driver.findElement(By.css('main')).getText();
        assert(text.trim().length > 0, `Main content empty after navigating to ${label}`);
      }
    });

    // C & D. Destination search + details
    await runTest(driver, 'C_Explore_Search_MarinaBeach_And_Details', async () => {
      await driver.get(`${baseUrl}/#/explore`);
      const searchInput = await driver.wait(
        until.elementLocated(By.css("input[placeholder*='Search'], input[type='search'], input")),
        8000
      );
      await driver.wait(async () => (await driver.findElement(By.css('main')).getText()).includes('Marina Beach'), 8000);
      await searchInput.clear();
      await searchInput.sendKeys('Marina Beach');
      await driver.sleep(350);
      const marinaBtn = await driver.wait(
        until.elementLocated(By.xpath("//main//*[contains(text(), 'Marina Beach')]")),
        5000
      );
      await marinaBtn.click();
      const modalText = await driver.wait(async () => {
        const t = await driver.findElement(By.css('body')).getText();
        return t.includes('Timings') || t.includes('Overview') ? t : false;
      }, 5000);
      assert(typeof modalText === 'string' && modalText.includes('Marina Beach'), 'Destination details modal did not display Marina Beach');
      // Close modal with Escape
      await driver.actions().sendKeys(Key.ESCAPE).perform();
      await driver.sleep(200);
    });

    await runTest(driver, 'C2_Explore_Search_Empty_Whitespace_Unknown', async () => {
      await driver.get(`${baseUrl}/#/explore`);
      const searchInput = await driver.wait(until.elementLocated(By.css('main input')), 8000);
      await searchInput.clear();
      await searchInput.sendKeys('   ');
      await driver.sleep(300);
      await searchInput.clear();
      await searchInput.sendKeys('AtlantisNonexistent999');
      await driver.sleep(350);
      const text = await driver.findElement(By.css('main')).getText();
      assert(!text.includes('Fatal error') && !text.includes('Uncaught'), 'Error shown on unknown search');
    });

    // E. Query / travel interaction on ChatPage
    await runTest(driver, 'E_Chat_Travel_Queries', async () => {
      await driver.get(`${baseUrl}/#/chat`);
      const input = await driver.wait(
        until.elementLocated(By.css("input[placeholder*='Ask Semmozhi'], textarea[placeholder*='Ask Semmozhi']")),
        8000
      );
      const queries = [
        'What is Marina Beach?',
        'How do I get to Marina Beach?',
        'What is the entry fee at Queens Land?',
        'Is Marina Beach safe?',
      ];
      for (const q of queries) {
        await driver.wait(async () => {
          const el = await driver.findElement(By.css("input[placeholder*='Ask Semmozhi'], textarea[placeholder*='Ask Semmozhi']"));
          return await el.isEnabled();
        }, 5000);
        const freshInput = await driver.findElement(By.css("input[placeholder*='Ask Semmozhi'], textarea[placeholder*='Ask Semmozhi']"));
        await freshInput.clear();
        await freshInput.sendKeys(q);
        const sendBtn = await driver.findElement(By.xpath("//button[contains(., 'Send')]"));
        await driver.wait(async () => await sendBtn.isEnabled(), 5000);
        await sendBtn.click();
        await driver.wait(async () => {
          const body = await driver.findElement(By.css('main')).getText();
          return body.includes(q);
        }, 8000);
        await driver.sleep(600);
        const body = await driver.findElement(By.css('main')).getText();
        assert(!body.includes('Fatal error') && !body.includes('SQL syntax'), `Raw error displayed for query: ${q}`);
      }
    });

    // F. Responsive checks (Desktop 1366x768 & Mobile 390x844)
    await runTest(driver, 'F_Responsive_Desktop_1366x768', async () => {
      await driver.manage().window().setRect({ width: 1366, height: 768 });
      await driver.get(`${baseUrl}/#/explore`);
      await driver.wait(until.elementLocated(By.css('aside nav')), 5000);
      const overflow = await driver.executeScript(
        'return document.documentElement.scrollWidth > document.documentElement.clientWidth + 2;'
      );
      assert(!overflow, 'Horizontal overflow detected at 1366x768');
    });

    await runTest(driver, 'F_Responsive_Mobile_390x844', async () => {
      await driver.manage().window().setRect({ width: 390, height: 844 });
      await driver.get(`${baseUrl}/#/explore`);
      await driver.wait(until.elementLocated(By.css('main')), 5000);
      const overflow = await driver.executeScript(
        'return document.documentElement.scrollWidth > document.documentElement.clientWidth + 2;'
      );
      assert(!overflow, 'Horizontal overflow detected at 390x844');
      await driver.manage().window().setRect({ width: 1366, height: 768 });
    });

    // G. Accessibility smoke checks
    await runTest(driver, 'G_Accessibility_Smoke', async () => {
      await driver.get(`${baseUrl}/#/chat`);
      await driver.wait(until.elementLocated(By.css('main')), 5000);
      const report = await driver.executeScript(`
        const imgs = Array.from(document.querySelectorAll('img'));
        const missingAlt = imgs.filter(i => !i.hasAttribute('alt') || i.getAttribute('alt').trim() === '').length;
        const inputs = Array.from(document.querySelectorAll('input, textarea'));
        const unlabeledInputs = inputs.filter(i => !i.getAttribute('aria-label') && !i.getAttribute('placeholder') && !i.id).length;
        return { missingAlt, unlabeledInputs };
      `);
      assert(report.missingAlt === 0, `${report.missingAlt} image(s) missing alt text`);
      assert(report.unlabeledInputs === 0, `${report.unlabeledInputs} input(s) missing label/placeholder`);
      await driver.actions().sendKeys(Key.TAB).perform();
      const activeTag = await driver.executeScript('return document.activeElement ? document.activeElement.tagName : "";');
      assert(activeTag.length > 0, 'Keyboard Tab did not focus any element');
    });

    await collectBrowserLogs(driver);
  } finally {
    await driver.quit();
    stopLocalServer();
  }

  const runtimeSec = ((Date.now() - suiteStart) / 1000).toFixed(2);
  const passed = results.filter((r) => r.status === 'PASS').length;
  const failed = results.filter((r) => r.status === 'FAIL').length;

  console.log('\n=== T3 SELENIUM SUMMARY ===');
  console.log(`Total: ${results.length} | Passed: ${passed} | Failed: ${failed} | Skipped: 0 | Runtime: ${runtimeSec}s`);
  console.log(`Browser console -> ERROR: ${consoleFindings.error.length}, WARNING: ${consoleFindings.warning.length}, INFO: ${consoleFindings.info.length}`);
  if (consoleFindings.error.length > 0) {
    console.log('Console SEVERE errors:', consoleFindings.error.slice(0, 5));
  }
  process.exit(failed > 0 ? 1 : 0);
}

main().catch((err) => {
  stopLocalServer();
  console.error('Selenium runner fatal error:', err);
  process.exit(1);
});
