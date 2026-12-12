# Semmozhi Permanent Query Test Suite

This directory holds the permanent, repeatable query test suite covering all **127** rows of [semmozhi_queries.csv](semmozhi_queries.csv).

## Harnesses

1. **Backend PHP harness:** [run_backend_suite.php](run_backend_suite.php)
   - Sends every query to `http://127.0.0.1/tourcompanion/api/query.php` (including `conversation_history` for `F01–F09`).
   - Run once: `php tests/query_suite/run_backend_suite.php`
   - Run with stability check (2 passes, intent diff): `php tests/query_suite/run_backend_suite.php --stability`
   - Outputs: [results.csv](results.csv) and [summary.md](summary.md).

2. **Android JVM harness:** `app/src/test/java/com/example/tourcompanion/QuerySuiteJvmTest.kt`
   - Runs representative queries directly through `AnswerRepository` / `QueryProcessor` (follow-ups `F01–F09`, small talk `M01–M06`, routing `R`-series & `L01`/`L07`, emergency `S01–S02`, and offline fallback).
   - Run: `.\gradlew.bat testDebugUnitTest --tests "com.example.tourcompanion.QuerySuiteJvmTest"`
   - Rows that require live device UI/TTS/GPS or `llama-server` are noted in the test output.

3. **Web browser harness:** run against `http://localhost:5173/#/chat` for the representative subset (`F01–F07`, `M01–M05`, `R01–R04`, `W01–W04`, `S01–S03`, `L01–L03`, `E01`, `E02`, `X03`).

## Notes
- `C01`, `C03`, `C04` are marked `NOT_RUN` when no collected rows are approved/active in the live DB.
- When `llama-server` (`127.0.0.1:8080`) is offline, Gemma synthesis is not verified; deterministic responses and `verified_facts` are tested.
