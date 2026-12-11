# TourCompanion Data Sources, Licences & TLS Policy

| Source ID | Name | Owner / Publisher | Licence | `licence_status` | Attribution Text | `robots.txt` & Terms Checked (`2026-12-11`) |
|---|---|---|---|---|---|---|
| `imd_chennai` | IMD Chennai | Regional Meteorological Centre, Chennai (IMD / MoES) | No licence stated - public information, attribution given | `no_open_licence` | `Updated <date/time> - Source: IMD Chennai` | `robots.txt` HTTP 404; public informational disclaimer (`mausam.imd.gov.in/chennai/disclaimer.php`); polite >=3s delay |
| `wikidata_destinations` | Wikidata | Wikimedia Foundation / Wikidata Contributors | CC0 1.0 | `cc0_public_domain` | `Wikidata (CC0)` | `robots.txt` HTTP 200; single bounded 25km SPARQL JSON query (`query.wikidata.org/sparql`) |
| `wikivoyage_chennai` | Wikivoyage (Chennai & Places) | Wikimedia Foundation / Wikivoyage Contributors | CC BY-SA 4.0 License | `cc_by_sa_4_0` | `Wikivoyage contributors (CC BY-SA 4.0)` | `robots.txt` HTTP 200; MediaWiki API, kept in `destination_notes` separate from CC0/GTFS |
| `mtc_chennai` | MTC Chennai | Metropolitan Transport Corporation (Chennai) Ltd. | No licence stated - public information, attribution given | `no_open_licence` | `Updated <date> - Source: MTC Chennai` | `robots.txt` HTTP 404; strict TLS enforced (no `VERIFYPEER=false` fallback) |
| `tn_tourism_chennai` | Tamil Nadu Tourism (Chennai) | Dept. of Tourism, Govt. of Tamil Nadu | All Rights Reserved | `disallowed_bulk_copy` | `All rights reserved © Tamil Nadu Tourism 2026` | `robots.txt` empty `Disallow`, skipped bulk-copy (`is_allowed=0`) due to All Rights Reserved copyright |

## TLS & CA Bundle Configuration
- All `CURLOPT_SSL_VERIFYPEER => false` and `CURLOPT_SSL_VERIFYHOST => false` flags have been removed from `backend/`.
- `CollectorRunner.php`, `MtcVerificationAdapter.php`, and `backend/api/mtc-timing.php` enforce `CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`, and `CURLOPT_CAINFO => 'C:\xampp\php\extras\ssl\cacert.pem'` (exported from Windows Root/Intermediate CAs).
- If an upstream server (such as `mtcbus.tn.gov.in`) omits an intermediate CA certificate, cURL fails with `SSL certificate problem: unable to get local issuer certificate` rather than bypassing TLS verification.
