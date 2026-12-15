import { spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { remote } from 'webdriverio';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const repoRoot = path.resolve(__dirname, '..', '..');
const artifactsDir = path.join(__dirname, 'artifacts');
fs.mkdirSync(artifactsDir, { recursive: true });

const APK_PATH = process.env.SEMMOZHI_APK_PATH || path.join(repoRoot, 'app', 'build', 'outputs', 'apk', 'debug', 'app-debug.apk');
const APPIUM_HOST = process.env.APPIUM_HOST || '127.0.0.1';
const APPIUM_PORT = Number(process.env.APPIUM_PORT || 4723);
const PKG = 'com.example.tourcompanion';
const ID = (name) => `id=${PKG}:id/${name}`;

let appiumProc = null;

function isPortOpen(host, port) {
  return new Promise((resolve) => {
    const s = net.createConnection({ host, port });
    s.once('connect', () => { s.destroy(); resolve(true); });
    s.once('error', () => { s.destroy(); resolve(false); });
  });
}

async function ensureAppiumServer() {
  if (await isPortOpen(APPIUM_HOST, APPIUM_PORT)) {
    return;
  }
  const appiumEntry = path.join(__dirname, 'node_modules', 'appium', 'index.js');
  appiumProc = spawn(process.execPath, [appiumEntry, '--address', APPIUM_HOST, '--port', String(APPIUM_PORT)], {
    cwd: __dirname,
    stdio: 'ignore',
  });
  for (let i = 0; i < 40; i++) {
    if (await isPortOpen(APPIUM_HOST, APPIUM_PORT)) return;
    await new Promise((r) => setTimeout(r, 500));
  }
  throw new Error(`Appium server did not start on ${APPIUM_HOST}:${APPIUM_PORT}`);
}

function stopAppiumServer() {
  if (appiumProc && !appiumProc.killed) {
    appiumProc.kill();
    appiumProc = null;
  }
}

const results = [];

function assert(cond, msg) {
  if (!cond) throw new Error(msg);
}

async function saveFailureScreenshot(driver, name) {
  const safe = name.replace(/[^a-zA-Z0-9_-]+/g, '_').toLowerCase();
  const outPath = path.join(artifactsDir, `${safe}_failure.png`);
  try {
    await driver.saveScreenshot(outPath);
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

async function dismissAuthIfShown(driver) {
  try {
    const guest = await driver.$(ID('authGuestButton'));
    if (await guest.waitForDisplayed({ timeout: 6000 })) {
      await guest.click();
    }
  } catch {
    // Already authenticated or skipped straight to MainActivity
  }
}

async function ensureOnHome(driver) {
  await driver.hideKeyboard().catch(() => {});
  for (let i = 0; i < 4; i++) {
    const homeVisible = await driver.$(ID('panelHome')).isDisplayed().catch(() => false);
    if (homeVisible) return;
    const homeTab = await driver.$('~Home');
    if (await homeTab.isDisplayed().catch(() => false)) {
      await homeTab.click();
      await driver.pause(400);
      if (await driver.$(ID('panelHome')).isDisplayed().catch(() => false)) return;
    }
    await driver.back();
    await driver.pause(400);
  }
  await driver.activateApp(PKG);
  await dismissAuthIfShown(driver);
  await driver.$(ID('panelHome')).waitForDisplayed({ timeout: 8000 });
}

async function main() {
  const suiteStart = Date.now();
  if (!fs.existsSync(APK_PATH)) {
    throw new Error(`Debug APK not found at ${APK_PATH}`);
  }
  await ensureAppiumServer();

  const driver = await remote({
    hostname: APPIUM_HOST,
    port: APPIUM_PORT,
    path: '/',
    logLevel: 'error',
    capabilities: {
      platformName: 'Android',
      'appium:automationName': 'UiAutomator2',
      'appium:app': APK_PATH,
      'appium:appPackage': PKG,
      'appium:appActivity': '.SplashActivity',
      'appium:autoGrantPermissions': true,
      'appium:newCommandTimeout': 120,
      'appium:settings[waitForIdleTimeout]': 0,
    },
  });
  await driver.updateSettings({ waitForIdleTimeout: 0 }).catch(() => {});

  try {
    // 1. Startup
    await runTest(driver, 'T4_01_Startup_MainActivity', async () => {
      await dismissAuthIfShown(driver);
      await driver.$(ID('bottomNav')).waitForDisplayed({ timeout: 15000 });
      await driver.$(ID('panelHome')).waitForDisplayed({ timeout: 5000 });
    });

    // 2. Home screen controls
    await runTest(driver, 'T4_02_Home_Controls', async () => {
      await ensureOnHome(driver);
      for (const idName of ['saathiView', 'quickTips', 'quickPacking', 'quickHelplines', 'emergencyButton', 'chatFab', 'bottomNav']) {
        const el = await driver.$(ID(idName));
        assert(await el.isDisplayed(), `Home control ${idName} not displayed`);
      }
    });

    // 3. Chat screen & deterministic query
    await runTest(driver, 'T4_03_Chat_Screen_And_Query', async () => {
      await ensureOnHome(driver);
      await driver.$(ID('chatFab')).click();
      await driver.$(ID('questionInput')).waitForDisplayed({ timeout: 8000 });
      for (const idName of ['semmozhiAvatarView', 'questionInput', 'voiceButton', 'askSemmozhiButton', 'speakerToggleButton']) {
        const el = await driver.$(ID(idName));
        assert(await el.isDisplayed(), `Chat control ${idName} not displayed`);
      }
      const qInput = await driver.$(ID('questionInput'));
      await qInput.setValue('What is Marina Beach?');
      await driver.$(ID('askSemmozhiButton')).click();
      await driver.waitUntil(async () => {
        const texts = await driver.$$(`//androidx.recyclerview.widget.RecyclerView[@resource-id="${PKG}:id/chatRecyclerView"]//android.widget.TextView`);
        return texts.length >= 2;
      }, { timeout: 10000, timeoutMsg: 'Chat response did not render in chatRecyclerView' });
      await driver.hideKeyboard().catch(() => {});
    });

    // 4. Explore & Destination details
    await runTest(driver, 'T4_04_Explore_Search_And_Destination', async () => {
      await ensureOnHome(driver);
      await driver.$('~Explore').click();
      await driver.$(ID('panelExplore')).waitForDisplayed({ timeout: 6000 });
      const search = await driver.$(ID('exploreSearchInput'));
      await search.waitForDisplayed({ timeout: 5000 });
      await search.setValue('Marina Beach');
      await driver.hideKeyboard().catch(() => {});
      await driver.pause(600);
      const marinaEl = await driver.$('android=new UiSelector().textContains("Marina")');
      if (await marinaEl.isDisplayed().catch(() => false)) {
        await marinaEl.click();
        await driver.pause(600);
        await driver.back();
        await driver.$(ID('panelExplore')).waitForDisplayed({ timeout: 5000 });
      } else {
        // Offline mode without cached destinations: verify Explore container remains stable
        assert(await driver.$(ID('exploreDestinationsContainer')).isDisplayed() || await driver.$(ID('exploreErrorBox')).isDisplayed(), 'Explore search state missing');
      }
    });

    // 5. Safety screen (read-only, no SOS/112 call)
    await runTest(driver, 'T4_05_Safety_Screen', async () => {
      await ensureOnHome(driver);
      await driver.$('~Safety').click();
      await driver.$(ID('panelSafety')).waitForDisplayed({ timeout: 6000 });
      assert(await driver.$(ID('safetyContainer')).isDisplayed(), 'safetyContainer not displayed');
    });

    // 6. Profile screen
    await runTest(driver, 'T4_06_Profile_Screen', async () => {
      await ensureOnHome(driver);
      await driver.$('~Profile').click();
      await driver.$(ID('panelProfile')).waitForDisplayed({ timeout: 6000 });
      assert(await driver.$(ID('profileContainer')).isDisplayed(), 'profileContainer not displayed');
    });

    // 7. Travel Tips
    await runTest(driver, 'T4_07_Travel_Tips', async () => {
      await ensureOnHome(driver);
      await driver.$(ID('quickTips')).click();
      await driver.pause(800);
      const act = await driver.getCurrentActivity();
      assert(act && act.includes('TipsHubActivity'), `Expected TipsHubActivity, got ${act}`);
      await driver.back();
      await driver.$(ID('panelHome')).waitForDisplayed({ timeout: 5000 });
    });

    // 8. Navigation / Back behavior
    await runTest(driver, 'T4_08_Navigation_Back_Stack', async () => {
      await ensureOnHome(driver);
      await driver.$(ID('chatFab')).click();
      await driver.$(ID('questionInput')).waitForDisplayed({ timeout: 6000 });
      await driver.back();
      await driver.$(ID('panelHome')).waitForDisplayed({ timeout: 6000 });
    });

    // 9. Rotation / state smoke test
    await runTest(driver, 'T4_09_Rotation_Chat_Stability', async () => {
      await ensureOnHome(driver);
      await driver.$(ID('chatFab')).click();
      await driver.$(ID('questionInput')).waitForDisplayed({ timeout: 6000 });
      await driver.setOrientation('LANDSCAPE');
      await driver.pause(600);
      assert(await driver.$(ID('questionInput')).isDisplayed(), 'questionInput lost after LANDSCAPE rotation');
      await driver.setOrientation('PORTRAIT');
      await driver.pause(600);
      assert(await driver.$(ID('questionInput')).isDisplayed(), 'questionInput lost after PORTRAIT rotation');
    });

    // 10. Background / Foreground smoke test
    await runTest(driver, 'T4_10_Background_Foreground', async () => {
      await driver.background(2);
      await driver.pause(500);
      const act = await driver.getCurrentActivity();
      assert(Boolean(act), 'App did not resume foreground activity');
    });

    // 11. Accessibility smoke check
    await runTest(driver, 'T4_11_Accessibility_Smoke', async () => {
      await ensureOnHome(driver);
      for (const acc of ['Home', 'Explore', 'Safety', 'Profile']) {
        const tab = await driver.$(`~${acc}`);
        assert(await tab.isDisplayed(), `Bottom nav tab '${acc}' missing accessibility label`);
      }
      const fab = await driver.$(ID('chatFab'));
      const fabDesc = await fab.getAttribute('content-desc');
      assert(fabDesc && fabDesc.trim().length > 0, 'chatFab missing contentDescription');
    });
  } finally {
    await driver.deleteSession().catch(() => {});
    stopAppiumServer();
  }

  const runtimeSec = ((Date.now() - suiteStart) / 1000).toFixed(2);
  const passed = results.filter((r) => r.status === 'PASS').length;
  const failed = results.filter((r) => r.status === 'FAIL').length;

  console.log('\n=== T4 APPIUM SUMMARY ===');
  console.log(`Total: ${results.length} | Passed: ${passed} | Failed: ${failed} | Skipped: 0 | Runtime: ${runtimeSec}s`);
  process.exit(failed > 0 ? 1 : 0);
}

main().catch((err) => {
  stopAppiumServer();
  console.error('Appium runner fatal error:', err);
  process.exit(1);
});
