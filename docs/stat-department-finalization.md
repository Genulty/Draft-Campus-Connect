# Stat Department finalization

This application-only review is based on `origin/main` at `573fc7a1093f65a0e394e2192c058641ee7ca714`. The approved source is the local 3075 candidate, reconciled with main rather than copied as a whole working tree. Main already contains Student registration/cards, earned-credit standing, Transcript summary, audit navigation and Faculty period filtering. Those implementations are preserved and are not duplicated in this PR.

GitHub still reports #15 open against its former foundation branch, but its exact head `55d1d01855e09bf34bd969fcceccf01c11b4a03b` is already an ancestor of main through `1bd4b61`. This PR targets main and does not retarget or modify that review.

## Included application behavior

- Institutional Overview retains original grade average, profile/faculty/section counts, occupied/capacity measures and major/department reporting, including zero rows.
- Student Enrollment distinguishes current profiles/program declarations from selected-semester registrants and course registrations. It retains the six-program preview, all 16 programs, detailed enrollment counts, earned-credit standing and the compact program-membership explanation.
- Course Analytics retains semester/department/course filters, actual section registrations, capacity and utilization; full sections are not presented as proof of excess demand.
- Academic Outcomes shows the six-column departmental summary first. Grade distributions and passed-attempt credits, course comparisons and all-time history remain available in collapsed details. Posted attempt means are not labeled student GPA; missing grades do not become zero performance.
- Faculty & Departments retains departmental memberships and teaching/offering aggregates.
- Reporting Definitions & Methodology is one shared keyboard-accessible reference. Dates distinguish actual generation time, database reporting date and selected semester.
- Ten Stat navigation links are grouped under Analytics, Academic Reference and Account. Course Catalog links to Prerequisite Search. Student Enrollment links to Enrollment Continuation. Legacy direct routes and underlying progression reporting/export remain available.
- Institutional Reports is a compact CSV export center. Four visible choices: Student Enrollment, Course Analytics, Academic Outcomes, Faculty & Departments. Old progression-selected UI links open Student Enrollment and retain the semester; the original progression API/CSV is preserved. Unsupported filters are absent. Clear Filters retains report and semester.
- Every Stat Department member has the same read-only access (see Permissions). Report titles and descriptions are fixed in the application; there is no report management, approval or publication step. No Stat route changes report or academic data.
- Approved homepage/login branding remains main's original design, without demo badges. The existing lockout sentence is corrected to the actual three-attempt limit. Stat branding and asset versions are updated.

Student, Faculty and Admin navigation, registration checks, holds, course prerequisites, caps, transcript/standing calculations, schedules and authorization are retained. One isolated registration-window test adapter now supplies an explicit Student role for the shared renderer; it does not change registration behavior.

## Application versus demonstration data

| Item | Included? | Dependency / behavior |
|---|---|---|
| Analytics, navigation, tables, charts, CSV and definitions | Yes | Existing project schema and actual available records; no 290-student dependency |
| Reporting structure | Structure-only migration | Three tables below; no inserted policy, report, account or academic rows |
| Privacy policy | Not activated | Institution must approve/configure policy; sensitive metrics and CSV exports fail closed until it is configured |
| Existing Aggregate accounts | Compatible | Same access as every other Stat Department member; stored access levels are not changed |
| Stat Department roles | None | One Stat-Dept Member role, as in the SRS; no account designation needed |
| Suppression-free synthetic reporting adapter | Guarded code retained | Disabled by default; requires explicit server flags, private owner-bound attestation, exact data fingerprints and loopback-only disposable server identity. No attestation generator, private configuration or attestation is shipped here. Never enable this against a shared/hosted database |
| 290-student candidate / Junior-Senior records | Excluded | Remain in the existing private local demos; not needed for application functionality |
| Historical reconstruction / graduate and undergraduate overlays | Excluded | No student manifests, transcript records, new registrations or dumps |
| Prerequisite, degree-rule and timetable proposals | Excluded | No new academic policy, mappings, courses, sections or shared seed changes |
| Local staff/report fixture | Explicit test-only | `tests/fixtures/statdept-local.php --local-demo` requires an owned isolated server, creates two collision-checked Stat test accounts and proposed local policy/report rows; no academic tables are changed |

The private 290-student demo shows a different population and intentionally allows attested fictional aggregates without suppression. The reproducible PR tests use the ordinary 240-profile project seed with suppression **enabled**. Different counts or Protected values are expected; this PR does not silently adopt the demo's population or reporting policy.

## Safe migration and rollout order

1. Back up and inspect the intended database using the team's normal approved process. If similarly named reporting tables already exist, compare their columns/constraints first; do not overwrite existing policy or report rows.
2. Apply `database/migrations/2026-11-28-statdept-analytics-structure.sql` before deploying application code. It creates only `Stat_Analytics_Policy`, `Stat_Report_Definition` and `Stat_Report_Log`, with foreign keys to the existing `Stat_Dept_Member`. It does not change existing access levels or academic tables. Repeated application was tested.
3. Deploy the reviewed application through the team's separate approval process. This PR performs no deployment. Missing schema/policy leaves sensitive values protected and exports closed; Read-only legacy pages and other roles remain usable.
4. The institution's authorized privacy/data owner must approve a suppression threshold (the schema accepts 2–50), its scope and note. No threshold is automatically approved by this PR; 5 is only the opt-in local test policy, not a legal or universal institutional standard.
5. There is no report publication, approval or manager designation: once the disclosure policy is configured, every Stat Department member can generate and export every report. Report titles and descriptions are fixed in the application; existing `Stat_Report_Definition` rows are left in place but no longer used. Recheck UI/API/CSV disclosure consistency before enabling live exports.
6. Keep `CAMPUS_SYNTHETIC_AGGREGATES`, `CAMPUS_SYNTHETIC_ATTESTATION` and `CAMPUS_STAT_DEMO` unset in the intended shared/hosted environment. They are server-side local-demo settings and cannot be activated through a normal request.

The migration contains no INSERT/UPDATE/DELETE statements. No existing seed file is changed. This is a configuration-gated application review, not authorization to apply demo policy or data to production.

## Permissions

Every Stat Department member has identical access. The SRS and use cases define a single Stat-Dept Member actor, read-only outside their own account settings, so the stored `access_Level` values (`Aggregate`, `Aggregate Analyst`, `Institutional Research Manager`) are all treated the same; an account with no recognized Stat membership is still refused.

| Capability | Any Stat Department member | Other roles / anonymous |
|---|---|---|
| All Stat pages, filters and department comparisons | Yes, subject to disclosure controls | Denied |
| Generate and export report CSVs | Yes, once a disclosure policy is configured (always on the class site) | Denied |
| Change report definitions, publication or other Stat settings | Denied (read-only per the SRS) | Denied |
| Read individual student transcript/audit/holds through Stat routes | Denied | Existing role permissions unchanged |
| Change academic records, enrollment, schedule or curriculum through Stat routes | Denied | Existing role permissions unchanged |
| Own Inbox/My Account | Existing ownership checks | Existing authentication and ownership checks |

Small-cell, complementary, parent-margin and grade-support masking is applied before filters and reused by UI, charts and CSV. Unknown roles and absent policy/schema fail closed. Accurate zeros are retained. No official retention, graduation, withdrawal or unmet-demand rates are invented.

## Reproduce locally, without private demonstration data

Requirements: the project's PHP extensions (PDO MySQL/SQLite), MySQL 8-compatible server/tools, Node.js, Playwright and Chromium/Chrome. Configure `NODE_PATH` if Playwright is installed outside this checkout, and `CHROME_PATH` if using a system browser. Use the existing public local seed password as `DEMO_PASSWORD`; never substitute production credentials.

From this checkout:

```sh
bash tests/statdept-demo.sh 3076 --local-demo
```

This starts its own socket-only disposable MySQL instance, imports only committed project schema/seed and the already-shipped Student setup migrations, then loads the explicitly local Stat staff/report fixture. It does not import a private dump, reconstructed histories, new prerequisite proposals or the 290-student overlay. Stop its launcher with Ctrl-C to discard that private instance; existing demos are not stopped.

In another terminal in the same checkout:

```sh
export DB_SOCKET="$(cat ../integration-3076.socket)"
export STAT_BASE=http://127.0.0.1:3076
# Set DEMO_PASSWORD to the existing local seed password.
node tests/statdept-finalization.cjs
php tests/statdept-schema.php
php tests/statdept-analytics.php
php tests/statdept-grade-disclosure.php
php tests/statdept-occupancy.php
php tests/statdept-synthetic-default.php
REGISTER_BASE="$STAT_BASE" node tests/statdept-bootstrap-api.cjs "$DB_SOCKET"
```

The bootstrap test temporarily hides the reporting tables and changes a disposable test role, then restores them. Run it serially with other reporting tests. The two-account test (`tests/statdept-class-site-export.cjs`) temporarily marks stored report definitions Draft by SQL to prove they block nothing, then restores them; it never edits academic records.

On **your own machine**, open localhost:3076 and sign in as an existing Aggregate account or the local Stat test accounts 400091 and 400092 (identical access). These are disposable test identities, not production accounts.

### Short review walkthrough

1. Institutional Overview → Student Enrollment: distinguish profile counts, semester registrants, course registrations and program memberships; open all 16 programs.
2. Use Enrollment Continuation, return to Student Enrollment, and inspect Academic Standing. Course Catalog → Prerequisite Search preserves direct search access.
3. Academic Outcomes: Spring 2026 summary, collapsed distribution/course/history details; Spring 2027 accurately reports no posted grades.
4. Institutional Reports: choose each of four report types, filter only where supported and download CSV. An old `report=progression` UI link defaults to Enrollment, while the existing progression API/CSV remains functional.
5. Compare 400091 with 400092: both see the same pages, filters and exports, neither has report management, and neither can access individual academic records.

## Verification and limits

See `docs/evidence/stat-department-finalization.txt` for exact commands/results. Tests used fresh standard-seed disposable databases, not the 290-profile simulation. They cover reporting/API/CSV, privacy/missing configuration, Student acceptance/registration, Faculty lecture/lab and period filters, Admin access/Create Section, earned-credit standing/transcript, audit navigation/major preview, security and syntax/whitespace.

External password delivery remains unverified/blocked under standard configuration; fixture recovery tests establish only the local verification flow. These tests do not establish school-wide 12-credit readiness, concurrent course-add capacity, official retention/graduation rates or academic-policy approval. Admin read-only integration lacks naturally seeded examples of simultaneous academic+disciplinary holds or unexpected classification; the test reports those data gaps rather than fabricating records.

No production/shared database or live website was modified. Existing worktrees, dirty changes, review branches and local demos were preserved.

## Exact PR file scope

- `api/index.php`
- `api/stat-analytics.php`
- `api/stat-grade-disclosure.php`
- `api/stat-synthetic-policy.php`
- `api/views.php`
- `database/migrations/2026-11-28-statdept-analytics-structure.sql`
- `docs/evidence/stat-department-finalization.txt`
- `docs/stat-department-finalization.md`
- `public/index.html`
- `public/login.js`
- `public/statdept.js`
- `public/styles.css`
- `tests/fixtures/statdept-local.php`
- `tests/registration-windows-browser.cjs`
- `tests/statdept-analytics.php`
- `tests/statdept-bootstrap-api.cjs`
- `tests/statdept-demo.sh`
- `tests/statdept-finalization.cjs`
- `tests/statdept-grade-disclosure.php`
- `tests/statdept-occupancy.php`
- `tests/statdept-schema.php`
- `tests/statdept-synthetic-default.php`

## Class demonstration site (fictional data)

Campus Connect's class site holds only fictional students. Its server config file, `/etc/campus-connect/config.php`, sets `'fictional_demo_data' => true` (written by `deploy/lightsail-setup.sh`). With that setting, the Stat Department pages and CSV exports show every calculated statistic in full: no small-group suppression, no "Withheld for privacy" values, and all 10 departments. Grades and records are not changed; logins, Stat roles (Analyst/Manager) and all other role permissions stay the same.

The setting is off by default. Any server without it keeps the disclosure-policy behavior described above, and the tests in this document run without it.
