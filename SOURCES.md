# TourCompanion Data Sources, Licences & TLS Policy

| Source ID | Name | Owner / Publisher | Licence | `licence_status` | Attribution Text | `robots.txt` & Terms Checked (`2026-12-11`) |
|---|---|---|---|---|---|---|
| `imd_chennai` | IMD Chennai | Regional Meteorological Centre, Chennai (IMD / MoES) | No licence stated - public information, attribution given | `no_open_licence` | `Updated <date/time> - Source: IMD Chennai` | `robots.txt` HTTP 404 (no Disallow directives); public informational disclaimer; polite >=3s delay |
| `wikidata_destinations` | Wikidata | Wikimedia Foundation / Wikidata Contributors | CC0 1.0 | `verified` | `Wikidata (CC0)` | `robots.txt` HTTP 200; single bounded 25km SPARQL JSON query (`query.wikidata.org/sparql`) with honest User-Agent |
| `wikivoyage_chennai` | Wikivoyage (Chennai) | Wikimedia Foundation / Wikivoyage Contributors | CC BY-SA 4.0 License | `cc_by_sa_4_0` | `Wikivoyage contributors (CC BY-SA 4.0)` | `robots.txt` HTTP 200; allows polite MediaWiki API with User-Agent; stored in `destination_notes` separate from CC0/GTFS |
| `mtc_chennai` | MTC Chennai | Metropolitan Transport Corporation (Chennai) Ltd. | No licence stated - public information, attribution given | `no_open_licence` | `Updated <date> - Source: MTC Chennai` | `robots.txt` HTTP 404 (no Disallow directives); strict TLS enforced with `backend/certs/mtcbus-ca-bundle.pem` |
| `tn_tourism_chennai` | Tamil Nadu Tourism (Chennai) | Dept. of Tourism, Govt. of Tamil Nadu | All Rights Reserved | `verified` | `All rights reserved © Tamil Nadu Tourism 2026` | `robots.txt` HTTP 200 (`Disallow:` empty); bulk-copy skipped (`is_allowed=0`) due to All Rights Reserved copyright |

## TLS & CA Bundle Configuration
- All `CURLOPT_SSL_VERIFYPEER => false` and `CURLOPT_SSL_VERIFYHOST => false` flags have been removed from `backend/`.
- `CollectorRunner.php` enforces `CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`, and uses `C:\xampp\php\extras\ssl\cacert.pem` (or system CA bundle).
- `MtcVerificationAdapter.php` and `backend/api/mtc-timing.php` use the project-specific `backend/certs/mtcbus-ca-bundle.pem` (which includes the Sectigo RSA Domain Validation Secure Server CA intermediate certificate missing from `mtcbus.tn.gov.in`'s TLS handshake) while keeping `CURLOPT_SSL_VERIFYPEER => true` and `CURLOPT_SSL_VERIFYHOST => 2`.
- If `mtcbus.tn.gov.in` is unreachable, `mtc-timing.php` returns a graceful JSON fallback with the last cached schedule data.

## Destination Coverage
- **155 destinations (56 verified, 99 collected from Wikidata CC0)**.
- Wikidata CC0 candidate discovery (`backend/expansion/run_expansion.php --discover`) uses one polite cached SPARQL query per category inside the Chennai metropolitan area (`30 km` radius).
- OpenStreetMap bulk import was NOT used (ODbL share-alike not cleared).
