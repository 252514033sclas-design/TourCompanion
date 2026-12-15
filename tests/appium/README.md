# Tour Companion / Semmozhi — Appium 2 Android UI Baseline (`tests/appium/`)

Automated Appium 2 + UiAutomator2 baseline suite for the Android application (`com.example.tourcompanion`).

## Prerequisites
- **Node.js 20+** and `npm`
- **Java / Android SDK** (`ANDROID_HOME` or `%LOCALAPPDATA%\Android\Sdk`) with `adb` and an emulator/device attached (`adb devices`)
- **Debug APK built:** `./gradlew assembleDebug` -> `app/build/outputs/apk/debug/app-debug.apk`
- **Appium 2 + UiAutomator2 driver** (installed locally under `tests/appium/node_modules/`, gitignored):
  ```bash
  cd tests/appium
  npm install
  npx appium driver install uiautomator2
  ```

## Running Locally
```bash
# 1. Ensure emulator or physical device is connected
adb devices

# 2. Build debug APK
./gradlew assembleDebug --no-daemon

# 3. Start Appium 2 server (in another terminal) or let the runner use an existing server on 127.0.0.1:4723
npx --prefix tests/appium appium --address 127.0.0.1 --port 4723

# 4. Run Appium baseline
node tests/appium/test_appium_baseline.mjs
```

## Artifacts
Failure screenshots are saved under `tests/appium/artifacts/` (gitignored).
