# TourCompanion (Semmozhi) — React Web Application

## 1. Project Overview
**TourCompanion (Semmozhi)** is a Chennai travel, public-transit, and safety assistant built as a cross-platform companion to the existing Android application. The React + TypeScript web application connects directly to the existing **XAMPP PHP REST APIs** and shared **MySQL (`tour_companion`) database** without duplicating backend logic or transport data.

---

## 2. Technology Stack
- **Frontend:** React 19, Vite 8, TypeScript, Tailwind CSS v4 (`@tailwindcss/vite`), React Router DOM, Axios, Lucide React
- **Backend:** Existing PHP 8 REST APIs (`backend/api/*.php` hosted on XAMPP Apache)
- **Database:** Shared MySQL (`tour_companion`) — 56 active Chennai destinations, MTC GTFS stops/routes, CMRL metro lines (including Yellow Line), travel tips, useful phrases, users, and safety check-ins
- **AI / RAG:** `query.php` (deterministic fact lookup + optional local Gemma synthesis) + deterministic transit routing (`destination-transport.php`, `transport-nearby.php`, `transport-routes.php`)

---

## 3. System Architecture
```text
Android App (Kotlin) ──┐
                       ├──► Existing PHP REST APIs (/tourcompanion/api/*.php) ──► Shared MySQL (tour_companion)
React Web App (Vite) ──┘
```
- During development, Vite proxies `/tourcompanion/api/*` to `http://localhost` (XAMPP Apache).

---

## 4. Folder Structure (`web-app/`)
```text
web-app/
├── .env
├── .env.example
├── index.html
├── package.json
├── vite.config.ts
├── README.md
└── src/
    ├── assets/semmozhi.png
    ├── components/ui/index.tsx      # Button, Input, Card, Badge, Skeleton, Modal
    ├── hooks/useDebounce.ts         # Search input debouncing
    ├── layouts/AppLayout.tsx        # Desktop sidebar + mobile/tablet drawer + bottom nav
    ├── pages/
    │   ├── LoginPage.tsx
    │   ├── RegisterPage.tsx
    │   ├── DashboardPage.tsx
    │   ├── ChatPage.tsx             # Ask Semmozhi (RAG, transport, REMEMBER card)
    │   ├── ExplorePage.tsx          # 56 destinations + detail modal
    │   ├── TravelTipsPage.tsx       # 135 travel tips
    │   ├── UsefulPhrasesPage.tsx    # Tamil / Hindi / English phrases + Speech
    │   ├── PackingPage.tsx          # Packing checklist
    │   ├── BudgetPage.tsx           # INR trip budget calculator
    │   ├── VoiceLabPage.tsx         # Voice & Name pronunciation settings
    │   ├── SafetyPage.tsx           # MySQL safety check-in + helplines + contact
    │   ├── EmergencyPage.tsx        # SOS 112 dialer & guidance
    │   └── ProfilePage.tsx          # User profile & sign out
    ├── routes/
    │   ├── AppRoutes.tsx            # Route-based lazy loading (React.lazy + Suspense)
    │   └── ProtectedRoute.tsx
    ├── services/
    │   ├── apiClient.ts             # Centralized Axios client & 401 handling
    │   ├── authService.ts
    │   ├── destinationService.ts    # Cached destinations & aliases
    │   ├── transportService.ts
    │   ├── contentService.ts        # Cached tips & phrases
    │   ├── safetyService.ts
    │   └── aiService.ts
    ├── store/
    │   ├── AuthContext.tsx
    │   └── ToastContext.tsx
    └── types/api.ts
```

---

## 5. Android and Web Feature Comparison

| Feature | Android App | React Web App (`web-app/`) |
|---|---|---|
| Login / Register / Profile | `AuthActivity`, `MainActivity` | `/login`, `/register`, `/profile` (shared `users` table) |
| Dashboard | `MainActivity` Home | `/` (`DashboardPage`) |
| Ask Semmozhi & `REMEMBER` Card | `AskSemmozhiActivity` | `/chat` (`ChatPage`) |
| 56 Chennai Destinations | `destinations.php` | `/explore` (`ExplorePage`) |
| Travel Tips (135) | `TipsHubActivity` | `/tips` (`TravelTipsPage`) |
| Useful Phrases (EN/TA/HI) | `UsefulPhrasesActivity` | `/phrases` (`UsefulPhrasesPage`) |
| Packing Checklist & Budget | `PackingActivity`, `BudgetActivity` | `/packing`, `/budget` |
| Voice Lab | `VoiceLabActivity` | `/voice-lab` (`VoiceLabPage`, browser `speechSynthesis`) |
| Safety Check-In & Helplines | `SafetyCheckInActivity`, `HelplinesActivity` | `/safety` (shared `safety_checkins` table) |
| Emergency 112 | `EmergencyActivity` | `/emergency` (`tel:112`) |

---

## 6. API Integration Documentation
All requests use `apiClient` (`baseURL: import.meta.env.VITE_API_BASE_URL || '/tourcompanion/api'`):
- **Auth:** `POST /login.php`, `POST /register.php`, `POST /profile.php`
- **Destinations:** `GET /destinations.php`, `GET /destination-aliases.php`, `GET /destinations-nearby.php`, `GET /destinations-distance.php`
- **Transport:** `GET /destination-transport.php`, `GET /transport-nearby.php`, `GET /transport-routes.php`, `GET /mtc-timing.php`
- **Content:** `GET /travel-tips.php`, `GET /useful-phrases.php`
- **Safety:** `POST /safety-checkin.php`, `POST /safety-status.php`
- **AI / Health:** `GET /health.php`, `POST /query.php`

---

## 7. Database Integration Overview
Shared MySQL database `tour_companion` on XAMPP:
- `users`: Shared traveler accounts across Android and Web.
- `safety_checkins`: Shared `safe` / `need_help` check-in history.
- `destinations` (56 active places) & `destination_aliases`: Canonical Chennai places and multilingual aliases.
- `transport_stops`, `transport_routes`, `transport_route_stops`, `transport_transfers`: Verified MTC bus and CMRL metro network.
- `travel_tips` (135 rows) & `useful_phrases` (12 rows).

---

## 8. AI, SLM and RAG Integration Details
- **Deterministic Transit RAG:** `ChatPage` resolves destination aliases (`destination-aliases.php`) and fetches verified MTC/CMRL stops (`destination-transport.php`), optional live GPS routing (`transport-nearby.php` + `transport-routes.php`), and displays a compact `REMEMBER` route card.
- **Nearby Filtering:** Nearby queries (`"What malls are near Marina Beach?"`) query `destinations-nearby.php` with category filtering.
- **SLM / Knowledge (`query.php`):** Sends `question`, `user_id`, optional GPS coordinates, and `conversation_history`; renders Gemma `answer` when available or formats deterministic `verified_facts` when Gemma is offline.
- **Scope Guard:** Out-of-scope cities (e.g., Ooty) return an explicit Chennai-only notice.

---

## 9. Installation & Execution Instructions
1. Ensure **XAMPP Apache** and **MySQL** are running with `tourcompanion` hosted at `http://localhost/tourcompanion/`.
2. Install dependencies and start the Vite dev server:
   ```bash
   cd web-app
   npm install
   npm run dev
   ```
   *(On Windows PowerShell with script execution disabled, use `npm.cmd`.)*
3. Open `http://localhost:5173/`.

---

## 10. Environment Variable Configuration
Defined in `web-app/.env` (and `.env.example`):
```env
VITE_API_BASE_URL=/tourcompanion/api
VITE_APP_NAME=TourCompanion
```

---

## 11. Production Deployment Instructions
1. Build the production bundle:
   ```bash
   cd web-app
   npm run build
   ```
2. Deploy the generated `web-app/dist/` static assets to your web server (e.g., `C:\xampp\htdocs\tourcompanion\` or a dedicated virtual host) with `VITE_API_BASE_URL` pointing to your `/tourcompanion/api` path and SPA fallback routing to `index.html`.

---

## 12. Testing & Verification Report
All checks below were executed and observed directly:
- **Production Build (`tsc -b && vite build`):** Passed (`0` TypeScript/compilation errors, route-split chunks).
- **API Proxy Connectivity:** `GET /tourcompanion/api/health.php` (`{"status":"ok","database":"connected"}`) and `GET /tourcompanion/api/destinations.php` (`count: 56`) verified `200 OK`.
- **Auth Flow (Browser):** Protected route redirect (`/ -> /login`), registration (`register.php` `200`), login (`login.php` `200`), profile fetch (`profile.php` `200`), and sign-out all passed with `0` console/HTTP errors.
- **Feature Modules (Browser):** `/`, `/explore` (56 places, search, modal), `/tips` (135 tips), `/phrases` (12 phrases), `/packing`, `/budget`, `/voice-lab`, `/safety`, `/emergency`, `/profile` all passed (`0` console/HTTP errors).
- **AI / RAG Chat (Browser):** Tested 6 queries on `/chat` (`Marina Beach`, `I want to go vr mall` → `VR Chennai`, `Theosophical Society` → `Theosophical Society, Adyar`, `Kapaleeshwarar Temple`, `What malls are near Marina Beach?`, `I want to travel to Ooty`) — `6/6` passed.
- **Cross-Platform DB Sync:** Verified `users` (`id=9`) and bidirectional `safety_checkins` (`need_help` ↔ `safe`) between MySQL and React Web UI.

---

## 13. Known Limitations
- **Speech Synthesis:** Web uses the browser's `window.speechSynthesis` API rather than Android's dual-engine `NameSpeaker` (`res/raw` clip / secondary `ta-IN` TTS instance).
- **Live Origin Routing:** Computing bus/metro routes from the user's current position requires granting browser Geolocation permission via the `GPS` button in `/chat`.
- **Gemma Synthesis:** `query.php` returns deterministic `verified_facts` when local `llama-server` is not running.
