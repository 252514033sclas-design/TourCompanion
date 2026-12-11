# TourCompanion — Live Demo Checklist

## 1. Startup Order
1. **XAMPP MySQL & Apache:** Open XAMPP Control Panel and start **MySQL** (port `3306`) and **Apache** (port `80`). Verify `http://localhost/tourcompanion/api/weather-status.php` returns JSON.
2. **Optional Local AI (`llama-server`):** If demonstrating Gemma response synthesis, start `llama-server.exe` on `127.0.0.1:8080` and verify `http://127.0.0.1:8080/health` returns `{"status":"ok"}`. (If omitted, Semmozhi automatically uses verified deterministic MySQL answers.)
3. **Scheduled IMD Sync:** Run once before the demo (or verify Task Scheduler `TourCompanion_IMD_Sync`):
   ```powershell
   & "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=imd_chennai --publish
   ```
4. **Web App:**
   ```powershell
   cd web-app
   npm run dev -- --port 5173
   ```
   Open `http://localhost:5173`.

---

## 2. Finding Your Laptop IP & Configuring Android
1. Find your laptop's active Wi-Fi / LAN IPv4 address:
   ```powershell
   ipconfig
   ```
   (Look for `IPv4 Address` under your active Wi-Fi adapter, e.g. `172.23.176.210`.)
2. Update `BASE_URL` in [AppConfig.kt](../app/src/main/java/com/example/tourcompanion/AppConfig.kt#L5):
   ```kotlin
   const val BASE_URL = "http://<YOUR-LAN-IP>/tourcompanion/api/"
   ```
   *(For Android Emulator only, `10.0.2.2` also maps to host `127.0.0.1`, while physical devices on the same Wi-Fi require the laptop's LAN IP.)*
3. Rebuild and install on device/emulator:
   ```powershell
   .\gradlew.bat installDebug
   ```

---

## 3. Reliable Demo Queries (Ask Semmozhi)
| Scenario | Query to Type / Speak | Expected Behavior |
|---|---|---|
| **Route with Origin Prompt** | `I want to go to Marina Beach` | Prompts for origin / GPS / hub chips (`T. Nagar`, `Guindy`, etc.), then shows bus + metro transfer |
| **Stop-Name Route** | `Bus from T. Nagar to Guindy` | Returns verified MTC bus routes (e.g., `129C`, `51AX ct1`, `54T`) |
| **Live Bus Timings** | `What are the timings for 5C from Taramani?` | Returns MTC schedule with `as of <date/time>, source: MTC` |
| **IMD Weather** | `Should I carry an umbrella today?` | Answers from stored IMD Chennai observation & warning with `as of <time>, source: IMD` |
| **Destination Info** | `Tell me about Marina Beach` | Returns verified destination details (`DESTINATION_QUERY`) |
| **Emergency** | `SOS` or `I need an ambulance` | Immediate deterministic **112** guidance (works 100% offline) |
| **Travel Tip** | `What should I do if I lose my wallet?` | Returns verified safety guidance from `travel_tips` |

---

## 4. Offline-Mode Demo Steps
1. On the Android device/emulator, turn ON **Airplane Mode** (or disable Wi-Fi & mobile data).
2. Ask `SOS` -> immediate **112** guidance (`Source.LOCAL`).
3. Ask `Bus from Saveetha Medical College to Marina Beach` -> `OfflineTransitGraph` provides the curated offline route.
4. Open **Home** and **Safety** -> displays the last cached IMD Chennai weather/warning values along with their stored `Updated <date/time>` timestamp.
5. Re-enable Wi-Fi/data when done.

---

## 5. Fallbacks If Something Fails During Demo
- **Gemma (`llama-server`) stops or is too slow:** Leave it stopped; `query.php` detects `gemma_available: false` and serves verified deterministic MySQL answers without errors.
- **`mtcbus.tn.gov.in` is unreachable or times out:** `mtc-timing.php` catches the upstream error and returns the last cached schedule JSON with a clear status note instead of crashing.
- **GPS signal is unavailable indoors:** Tap **GPS** or any quick **hub chip** (`T. Nagar`, `Chennai Central`, `Guindy`, `CMBT`) in Ask Semmozhi, or type `"from <origin> to <destination>"`.
- **Android physical phone cannot reach laptop:** Check Windows Firewall allows incoming TCP port `80` (Apache) on the Private/Wi-Fi profile and confirm phone + laptop are on the same subnet.
