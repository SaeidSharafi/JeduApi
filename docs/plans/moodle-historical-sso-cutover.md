# Moodle historical SSO cutover and shop backfill

**Status:** planned, not executed. This is a record of the agreed migration shape, to be implemented as maintenance tooling when the old site is retired.

## Goal and scope

Make existing historical Moodle course purchases usable through the current Moodle SSO convention and record verified Moodle access in the shop, without turning the migration into a permanent provisioning feature.

Two separate one-shot operations are required:

1. migrate Moodle usernames and idnumbers from the legacy conventions to the current `LearnerKey` convention;
2. backfill normalized Moodle evidence on historical shop enrollments after that migration is verified.

The shop backfill is not the existing `provisioning:backfill` command. That command only handles live-PDO enrollments and the management policy rejects historical enrollments by design.

## Known migration facts

- The last verified isolated import produced 2,980 historical enrollments, of which 821 have `delivery_method = lms_moodle`.
- The Moodle database has approximately 15,000 users.
- Approximately 250–300 Moodle usernames are phone numbers.
- The normal legacy Moodle username is the raw customer national code.
- Fewer than 30 Moodle usernames are staff strings such as `moradi`; these must not be changed.
- No passport (`pp`) accounts are expected at migration time, though the convention remains `pp + canonical civil ID` if one is found.
- Historical Moodle enrollments currently have course metadata in the purchase snapshot but no `providers.moodle` success reference. A course ID alone is not proof that the learner is enrolled.

The new shop database contains only the customers imported for historical purchases. It does not, by itself, account for every user in the 15,000-user Moodle database.

## Identity convention

The new Moodle username is the same value the application derives with `LearnerKey`:

- `nc` + canonical civil ID for `civil_id_type = national_code`;
- `fc` + canonical civil ID for `immigrant_code`;
- `pp` + canonical civil ID for `passport` (expected to have no current rows).

Canonicalization follows the application helper: Persian digits to ASCII, trimmed, hyphens removed from the canonical form, lowercase letters. No `pp` branch is expected to run for the current migration.

The Moodle user ID remains the stable identity. Changing a username or idnumber must not change enrolments, grades, or completion records.

## Phase 1 — Moodle username migration

### Preconditions

- Stop the old site and prevent it from creating or authenticating Moodle users.
- Prevent the new site from creating `nc`/`fc`/`pp` Moodle users until this migration is complete.
- Back up the Moodle database and the shop database.
- Take a private pre-migration snapshot of Moodle user IDs, current usernames, and idnumbers for rollback and audit.
- Confirm the Moodle table prefix and database access path. Do not hardcode a prefix in migration logic.
- Do not import or store legacy `moodle_login_key` values.

This is a direct-database migration for the bulk account rename. Do not make thousands of Moodle API calls for the username changes.

### Phone-username CSV

Generate a private CSV from the shop database with one row per target user that has a usable `LearnerKey` and a phone number:

```csv
phone,civil_id,civil_id_type,learner_key
0912...,0012345678,national_code,nc0012345678
```

`phone` is the phone-format legacy Moodle username candidate. An additional `shop_user_id` column may be included for audit, but must not change the matching rules.

If phone-format Moodle accounts exist outside the imported shop customer set, export their mappings from the legacy customer data before the old database is retired. Do not silently assume the new shop database covers every Moodle phone account. Accounts without a valid `LearnerKey` are excluded and reported.

### CSV application rules

Apply the CSV once after the preflight checks. For each row, look up the phone-username Moodle account and the national-code Moodle account:

1. **Phone account and national-code account both exist:** prefer the national-code account as the surviving account. Update it to `learner_key`, leave the phone account untouched, and log the duplicate pair.
2. **Only the phone account exists:** rename that account to `learner_key`.
3. **The phone account does not exist:** do not change an account in this pass; log that no phone match was found.
4. **The target `learner_key` already exists on another account:** do not overwrite it; log the conflict and leave both accounts unchanged.
5. **Multiple or ambiguous matches:** leave all involved accounts unchanged and report them.

Before ignoring a duplicate phone account, check its course enrolments. If that account holds an enrolment that the preferred national account does not, do not silently discard it; report it for a manual enrolment decision/transfer. The small number of Moodle enrolments makes this check practical.

Update both `username` and `idnumber` to the same new `learner_key`. Do not change passwords, emails, names, user IDs, or enrolments in this pass.

### General numeric pass

After the CSV pass, inspect only remaining unprefixed, all-digit usernames:

- exactly 10 digits → `nc` + the existing username;
- other digit-only lengths → `fc` + the existing username;
- phone-shaped usernames (`^09[0-9]{9}$`) are excluded from this pass; they are either already handled by the CSV or intentionally left as duplicate/skip accounts;
- usernames already starting with `nc`, `fc`, or `pp` are skipped;
- non-numeric strings are skipped so staff accounts remain unchanged;
- explicitly excluded/logged accounts are skipped.

Do not infer `pp` from an arbitrary string username. No `pp` accounts are expected. If a passport-format account is found, add it to the explicit mapping/report rather than letting the staff-safe string rule touch it.

The pass must be scoped to the intended numeric accounts. It must not blanket-prefix every username.

### Preflight and verification

Before applying any update, produce a dry-run report with:

- total Moodle users;
- counts by legacy shape: 10-digit national code, other numeric foreign code, phone-shaped, already-prefixed, non-numeric/staff, and unmatched;
- each CSV match category (phone-only, national-only, duplicate pair, target conflict, no match);
- duplicate target usernames and collisions with existing Moodle usernames;
- course-enrolment counts for any duplicate phone accounts;
- explicit confirmation that the staff string accounts are excluded.

After applying:

- total Moodle user IDs and course-enrolment references are unchanged;
- no duplicate usernames exist;
- staff string usernames are unchanged;
- every migrated account has the expected username and idnumber;
- users explicitly skipped remain untouched and are visible in the report.

Purge Moodle caches/restart affected Moodle processes after direct database updates so stale username/session data is not retained. Keep the audit mapping private for rollback.

### Rollback

The rollback source is the Moodle backup plus the private `user_id → old_username/idnumber` audit mapping. An inverse update restores usernames/idnumbers by user ID; it must not change user IDs or enrolments. Restore the backup if direct updates were applied across an unreliable boundary.

## Phase 2 — Shop Moodle evidence backfill

This is a separate one-shot data backfill, run only after Phase 1 has completed and its verification has passed. It does not need a permanent application feature or new provider jobs.

### Candidates

Select historical enrollments where:

- `product_delivery_option_id` is null;
- the purchase snapshot has a `historical_course` array with `delivery_method = lms_moodle`;
- `details_json.moodle_course_id` is a positive integer;
- no complete successful `providers.moodle` reference already exists.

The last verified import had approximately 821 such Moodle enrollments.

### Matching and verification

For each candidate:

1. Resolve the target user’s `LearnerKey`; skip and report users missing a valid civil ID/type.
2. Match the Moodle user by the migrated `username` (and verify idnumber equality). Use the migrated Moodle user ID.
3. Verify Moodle course membership for the snapshot’s `moodle_course_id`. Use a bulk read-only Moodle database query or the existing read-only Moodle membership API for the small set of users. Inactive/suspended memberships must not be recorded as successful.
4. If membership is confirmed, write the normalized reference. If the Moodle user is missing, ambiguous, or not enrolled, leave the shop row unchanged and report it.

The backfill must not create Moodle users or enrollments. Creating access is a separate business/provisioning decision.

### Shop data write

For verified matches, merge only the Moodle provider outcome into the existing `enrollments.provisioning_data` JSON:

```json
{
  "providers": {
    "moodle": {
      "status": "success",
      "data": {
        "moodle_user_id": 123,
        "moodle_username": "nc0012345678",
        "moodle_course_id": 231
      }
    }
  }
}
```

Preserve every other top-level key and all `spotplayer`/`ims` provider data. Do not write `moodle_login_key`, passwords, or secrets.

Use the resolved current `LearnerKey` as `moodle_username`, so the stored reference matches the current `MoodleLearner` convention. `moodle_course_id` comes from the enrollment’s own snapshot, not from the legacy product’s current value.

Do not invent a provider access window. The stored Enrollment access dates remain authoritative. Moodle does not report enrollment dates, so no confirmed window should be asserted from this backfill.

The write must be idempotent:

- skip an already complete successful reference;
- never overwrite a conflicting successful Moodle reference without reporting it;
- preserve other providers on retry;
- run the shop writes in a transaction or resumable chunks with a dry-run first.

No provisioning attempts, provider jobs, queue work, or catalog rows should be created by this backfill.

### Shop verification

Report counts for:

- total Moodle candidate enrollments;
- verified and written;
- already complete;
- missing Moodle user;
- missing `LearnerKey`/civil ID;
- not enrolled in the snapshot course;
- conflicting or malformed provider data;
- Spot/IMS records unchanged.

Verify a sample of historical student detail responses shows the Moodle course as supported/ready when effective access allows, and that requesting the Moodle entry URL succeeds using the migrated username. Confirm no changes to historical access dates, enrollment status, SpotPlayer data, IMS data, or catalog tables.

## Cutover order

1. Stop old site and freeze Moodle writes/new account creation.
2. Back up Moodle and the shop database; capture the private audit snapshot.
3. Generate the private CSV from the shop/legacy customer data and reconcile coverage.
4. Run the Moodle dry-run and review collisions, duplicate accounts, staff exclusions, and enrolment differences.
5. Apply the CSV; apply the general numeric rule to the remaining eligible accounts.
6. Verify total users, usernames/idnumbers, staff accounts, and all course enrolments; purge Moodle caches.
7. Run the shop backfill dry-run, review unmatched rows, then apply the shop evidence write.
8. Verify sample Moodle SSO and the shop count reconciliation.
9. Start the new site only after both migrations are complete.

## Open decisions before execution

- Where to source the phone-username CSV for Moodle accounts that are not among the imported order customers.
- Which account is authoritative when a phone account and a national-code account both exist but only one has course enrolments.
- Whether unmatched historical purchases with no Moodle membership should remain without SSO or receive a separate approved enrollment grant.
- Whether staff string accounts include any numeric usernames that need an explicit exclusion list.
- Whether the existing Moodle integration’s read-only membership API or direct Moodle database reads will be used for the shop verification pass.
