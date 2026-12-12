# TourCompanion — Semmozhi

**TourCompanion (Semmozhi)** is a Chennai travel assistant consisting of an Android app (Kotlin), a responsive Web App (React + Vite + TypeScript), a PHP + MySQL/MariaDB backend, an optional local LLM (`llama-server`), and a multi-source verified data-collection pipeline.

## Architecture & Data-Collection Pipeline

```text
Trusted Web Sources (IMD RMC Chennai, Wikidata SPARQL, Wikivoyage API, MTC Chennai)
        │
        ▼
Web Scraper / API Collector  (backend/collector/run_collector.php)
        │  robots.txt & terms check, rate limits, honest User-Agent, raw snapshots
        ▼
Extract, Clean & Normalize   (strip HTML, cap lengths, Unicode/script checks)
        │
        ▼
Validate & Stage             (bounds/drift checks -> *_staging tables)
        │
        ▼
Admin Review & Approval      (Web Data Sources UI + destination-sources.php, HMAC token)
        │
        ▼
MySQL Database               (tour_companion: destinations, weather, warnings, gtfs_*)
        │
        ▼
PHP REST API                 (backend/api/*.php via XAMPP Apache)
        │
        ├───────────────────────────────┐
        ▼                               ▼
Android App (Kotlin)            Web App (React + Vite)
        │                               │
        └───────────────┬───────────────┘
                        ▼
             Semmozhi Assistant (query.php)
```

For full source licences, attribution text, and `robots.txt`/terms status, see [SOURCES.md](SOURCES.md).

---

## Setup & Running Locally (XAMPP)

### 1. Secrets Configuration (`config_secrets.php`)
Never commit real secrets. Copy the example file and set a strong random HMAC signing secret (used for signed auth bearer tokens with 7-day expiry):

```powershell
Copy-Item backend\config_secrets.example.php backend\config_secrets.php
```

Edit `backend/config_secrets.php` and replace the placeholder `AUTH_TOKEN_SECRET` with a random 64-character hex string (or set the `AUTH_TOKEN_SECRET` environment variable).

### 2. TLS & MTC CA Bundle
All backend cURL calls enforce `CURLOPT_SSL_VERIFYPEER = true` and `CURLOPT_SSL_VERIFYHOST = 2`.
- `mtcbus.tn.gov.in` omits its Sectigo intermediate certificate during TLS handshake. The project-specific bundle `backend/certs/mtcbus-ca-bundle.pem` is included and used automatically by `backend/api/mtc-timing.php` and `backend/collector/MtcVerificationAdapter.php`.
- General HTTPS requests use `C:\xampp\php\extras\ssl\cacert.pem` (or the system CA bundle).

### 3. XAMPP (Apache + MySQL) & Backend Deployment
1. Start **Apache** and **MySQL** in XAMPP Control Panel (ports `80` and `3306`).
2. Import the database schema and run migrations:
   ```powershell
   & "C:\xampp\mysql\bin\mysql.exe" -u root -e "CREATE DATABASE IF NOT EXISTS tour_companion;"
   & "C:\xampp\php\php.exe" backend\migrations\add_imd_weather_tables.php
   & "C:\xampp\php\php.exe" backend\migrations\add_data_pipeline_tables.php
   ```
3. Deploy `backend/` files to XAMPP docroot `C:\xampp\htdocs\tourcompanion\`:
   ```powershell
   Copy-Item -Recurse -Force backend\* C:\xampp\htdocs\tourcompanion\
   ```

### 4. Web App (React + Vite)
```powershell
cd web-app
npm install
npm run dev -- --port 5173
```
Open `http://localhost:5173` in your browser.

---

## Data Collector Commands

Run the unified collector CLI (`backend/collector/run_collector.php`):

```powershell
# IMD RMC Chennai weather & district warnings (dry-run vs stage vs publish)
& "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=imd_chennai --dry-run
& "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=imd_chennai --publish

# Wikidata multilingual names & coordinates (stages for manual review; never overwrites destinations)
& "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=wikidata_destinations --dry-run
& "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=wikidata_destinations --stage

# Wikivoyage Chennai travel notes (CC BY-SA 4.0)
& "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=wikivoyage_chennai --publish

# MTC Bus route verification sample (compares against GTFS without overwriting)
& "C:\xampp\php\php.exe" backend\collector\run_collector.php --source=mtc_chennai --publish
```

### Scheduled Task (Windows Task Scheduler)
Register the recurring IMD Chennai weather sync (runs every 3 hours via `backend/scrapers/run_imd_sync.bat`):

```powershell
powershell -ExecutionPolicy Bypass -File backend\scrapers\setup_imd_scheduler.ps1
```

---

## Known Limitations
1. **IMD observations are not a forecast:** The IMD RMC Chennai weather card displays current station observations and district color-coded warnings rather than a multi-day meteorological forecast.
2. **MTC verification covers a sample:** `MtcVerificationAdapter` checks a representative sample of active routes against GTFS rather than every route variant in Chennai, and never auto-overwrites GTFS tables.
3. **Offline routing covers only the curated routes:** When the backend is unreachable, `OfflineTransitGraph` only routes between curated Chennai hubs and stops, not arbitrary stop pairs.
4. **Cleartext HTTP on the LAN:** Local XAMPP development between the Android device/emulator and laptop uses `http://<LAN-IP>/tourcompanion/api/` over the local network (no TLS certificate on LAN).
5. **Voice depends on device TTS:** Spoken responses in Ask Semmozhi rely on the Android device's / browser's installed Text-to-Speech engine and voice packs.

## Destination Coverage
- **155 destinations (56 verified, 99 collected from Wikidata CC0)**.
- Existing 56 verified rows are untouched; new `collected` places keep `timings_status='not_verified'` and `entry_fee_status='not_verified'` until confirmed via `verify_top_places.csv`.
- OpenStreetMap bulk import was intentionally NOT used because ODbL share-alike terms have not been cleared for merging into the CC0/curated database.
- CLI: `php backend/expansion/run_expansion.php --discover|--promote-csv=PATH|--compute-fields|--export-top40|--import-verified=PATH`.

### Human Review Gate & Verification CSV Formats
- **`collected_review.csv`** (`backend/expansion/review_gate_tools.php --audit-and-prepare`):
  Columns: `id, name, name_ta, name_hi, category, area, latitude, longitude, nearest_metro, nearest_bus_stop, nearby_malls, review_status, suspected_duplicate_of, duplicate_reason, decision` (`approve`, `reject`, or `duplicate`).
  Import decisions: `php backend/expansion/review_gate_tools.php --import-decisions=collected_review.csv`.
- **`verify_top_places.csv`** (`--export-top40` / `--import-verified`):
  Columns: `destination_id, name, category, area, verification_level, timings, entry_fee, source_url, verified_on` (`YYYY-MM-DD`).
  Validation enforces time formats, non-negative fees (`Free`, `₹50`, etc.), valid `http(s)://` URL, and `YYYY-MM-DD` date before setting `timings_status`/`entry_fee_status = 'verified'`.

### Manual Place Additions (`manual_places.csv`)
Copy [manual_places_template.csv](manual_places_template.csv) to `manual_places.csv`, fill rows, and run:
```powershell
& "C:\xampp\php\php.exe" backend\expansion\import_manual_places.php --csv=manual_places.csv
```
Imported rows are created as `verification_level='collected'`, `listing_status='hidden'`, `review_status='pending'`, `is_active=0`, with duplicate checks, aliases, and computed stops (with 5 km/2 km thresholds). Approve via `collected_review.csv` (`--import-decisions`).
