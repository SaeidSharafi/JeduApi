> **Superseded.** The legacy `outcomes_json` column was removed by kuro/Jedu-api#206. This backfill no longer applies; the cutover is a re-seed on the jedu instance and a backup/recreate on the eight instance (kuro/Jedu-api#207).

# PDP outcomes backfill runbook

The companion [`PDP-Outcome-Backfill.sql`](PDP-Outcome-Backfill.sql) copies legacy `outcomes_json` into canonical `outcomes` without changing the legacy column. It supports a bare JSON array, an object containing an `outcomes` array, and numbered `outcome1`…`outcomeN` fields (numeric order). It only updates rows where `outcomes IS NULL`; safe to re-run. At the ticket's schema revision, only `courses` and `seminars` have `outcomes_json`; `digital_assets` has no legacy column and is intentionally not referenced.

## Prerequisites

- Run separately on each site's PostgreSQL database, using an operator-approved maintenance window and a tested/restorable database backup or restored copy.
- Confirm the deployed schema has `outcomes` on `courses`, `seminars`, and `digital_assets`, and `outcomes_json` on `courses` and `seminars`.
- Confirm the SQL file's connection target is the intended site. Do not execute against production until the operator has reviewed the captured response diff and rollback plan.
- Keep an operator record of site identifier, timestamp, backup/snapshot identifier, and output counts. This runbook alone does not assert any remote site was processed.

## Before/after compatibility capture

1. On a restored copy, capture the same representative product detail GET responses before the backfill. Include representative published course and seminar records with legacy outcomes; optionally include a digital-asset detail as an unchanged control where that table has no legacy column. Save raw response bodies plus route and product UUID/ID in a private, access-controlled evidence directory.
2. Save checksums and a copy of the exact request/response artifacts. Do not normalize or discard keys in the raw capture.
3. Run the backfill and capture the identical requests afterward, against the same restored copy and with the same application version/configuration.
4. Diff parsed JSON recursively (ignore object key ordering only). The only expected response change is the additive `outcomes` key. Any change to existing keys, including `outcomes_json`, blocks commit/deployment; investigate before proceeding.
5. Retain the diff and response artifact references in the operator record; do not put customer or production response bodies in this repository.

## Execute per site

1. Record a before-state snapshot (backup/restore point and counts below) and detail-response capture.
2. Start a transaction in that site's database connection/session, then execute the complete companion SQL file in that same session. For `psql`, run `BEGIN;`, `\i /secure/path/PDP-Outcome-Backfill.sql`, inspect every result, then choose `COMMIT;` or `ROLLBACK;` in that session. The SQL reports one `updated_rows` count per productable table; a second run should report zero for both tables.
3. Before committing, confirm counts are plausible against the legacy-column inventory, every migrated value has the expected shape/order, the final verification query returned no rows, and the response diff shows only `outcomes` changing. Recheck that the transaction is still open and targeted at the intended site's database.
4. Commit only after all checks pass. Record post-state counts, result, and operator/time in the site record.

## If verification is non-zero

Do not commit. Capture the returned table and IDs, inspect their legacy JSON and schema/type, and determine whether they contain malformed or unsupported data or were inserted/changed during the run. Correct the reviewed SQL or data mapping through change control, then retry from a clean transaction. If already committed, stop further site runs and use the site's approved restore/rollback procedure; do not overwrite canonical values manually without review. The SQL intentionally leaves canonical non-NULL values untouched.

## Local exercise evidence

The implementation ticket's local exercise must state exactly which local database was used, row counts for the first and second runs, the zero-row verification result, and the before/after response-diff result. Local exercise is not evidence that any site's export or production database was run.
