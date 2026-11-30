# CMRL Corridor 4 Yellow Line — Operational Data Provenance

## 1. Line Overview & Authority
- **Authority / Agency**: Chennai Metro Rail Limited (CMRL) (`agency_id = 'CMRL'`)
- **Corridor**: Phase II — Corridor 4 (Orange / Yellow alignment)
- **Operational Section**: Poonamallee Bypass to Vadapalani
- **Commercial Operation Date**: October 12, 2026
- **Status**: Verified Operational (11 stations)

## 2. Background & GTFS Snapshot Context
- The project's unified transit GTFS (`chennai-unified-gtfs.zip`) was compiled and frozen on October 4, 2026 (feed version v0.2.0), approximately 8 days before commercial launch of Corridor 4 operations on October 12, 2026.
- As verified during the Step 10D transit audit, the base GTFS package does not contain Corridor 4 routes or stops.
- Per project rules, the raw historical GTFS archive is preserved unmodified. Verified operational data is imported cleanly and idempotently directly into the relational transport database via migration script `backend/migrations/add_cmrl_yellow_line.php`.

## 3. Verified Stations (11 Total)
Only the 11 officially open and commissioned stations are included. Future/unopened stations along Corridor 4 are omitted.

| Sequence | Station Name | Parent Station ID | Platform Stop ID | Latitude | Longitude | Status |
|:---:|:---|:---:|:---:|:---:|:---:|:---|
| 1 | Poonamallee Bypass Metro | CMRL-401 | CMRL-401_1 | 13.0480000 | 80.0818000 | Operational |
| 2 | Poonamallee Bus Stand Metro | CMRL-402 | CMRL-402_1 | 13.0508200 | 80.0955000 | Operational |
| 3 | Poonamallee Government Hospital Metro | CMRL-403 | CMRL-403_1 | 13.0497800 | 80.1021800 | Operational |
| 4 | Karayanchavadi Metro | CMRL-404 | CMRL-404_1 | 13.0467300 | 80.1107100 | Operational |
| 5 | Kumananchavadi Metro | CMRL-405 | CMRL-405_1 | 13.0447600 | 80.1185400 | Operational |
| 6 | Kattupakkam Metro | CMRL-406 | CMRL-406_1 | 13.0420600 | 80.1251700 | Operational |
| 7 | Iyyappanthangal Metro | CMRL-407 | CMRL-407_1 | 13.0383000 | 80.1347000 | Operational |
| 8 | Thelliyaragaram Metro | CMRL-408 | CMRL-408_1 | 13.0369100 | 80.1417300 | Operational |
| 9 | Porur Bypass Metro | CMRL-409 | CMRL-409_1 | 13.0362800 | 80.1501700 | Operational |
| 10 | Porur Junction Metro | CMRL-410 | CMRL-410_1 | 13.0358700 | 80.1568300 | Operational |
| 11 | Vadapalani Metro (Interchange) | CMRL-213 | CMRL-213_1 | 13.0506972 | 80.2120750 | Existing Phase 1 |

*Note: Station 11 reuses the existing Vadapalani parent station (`CMRL-213`) and platform (`CMRL-213_1`) to preserve seamless interchange with Phase 1 Green Line.*

## 4. Routes Added
- **`CMRL-YELLOW-C4-DN`**:
  - `route_short_name`: `Yellow Line`
  - `route_long_name`: `Poonamallee Bypass - Vadapalani`
  - `route_type`: 1 (Subway)
  - `direction_id`: 0 (Eastbound / Inbound)
  - `route_color`: `FFCC00`, `route_text_color`: `000000`
  - Sequence: CMRL-401_1 (1) -> ... -> CMRL-213_1 (11)

- **`CMRL-YELLOW-C4-UP`**:
  - `route_short_name`: `Yellow Line`
  - `route_long_name`: `Vadapalani - Poonamallee Bypass`
  - `route_type`: 1 (Subway)
  - `direction_id`: 0 (Westbound / Outbound)
  - `route_color`: `FFCC00`, `route_text_color`: `000000`
  - Sequence: CMRL-213_1 (1) -> ... -> CMRL-401_1 (11)

## 5. Transfers & Interchanges
- **Vadapalani Interchange**: Bi-directional transfer records mapped between `CMRL-213_1` and `CMRL-213_2` in `transport_transfers`.
- Enables automated multi-modal and multi-line journey planner routing between Corridor 4 Yellow Line and Phase 1 Green Line (e.g., Poonamallee to Puratchi Thalaivar Dr. M.G. Ramachandran Central Metro via Vadapalani).
