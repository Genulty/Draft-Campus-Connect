# Campus Connect — Development handoff

Snapshot observed **2026-11-30T23:04:53.206747+00:00**, documentation-only setup. **Latest update: 2026-11-30 ~18:45 EST — class-site CSV export fix, attendance test and these docs committed on `verify/postmerge-85eee40` and opened as a PR (not merged, not deployed). Start with the next section.**

## Latest session (2) — 2026-11-30 18:25–18:45 EST: export fix, tests, PR

**Authorization (user, 2026-11-30):** fix the class-site CSV issue, test, review docs, commit in separate logical commits on `verify/postmerge-85eee40`, push and open a PR; read-only hosted check only; **no merge or deployment until the user approves**; keep port 3077 until testing is complete.

**Commits on `verify/postmerge-85eee40`** (base `85eee40`, worktree `/private/tmp/campus-verify-postmerge-20261130/worktree`):

1. `9d0f96d` — *Stat class site: Draft reports still export when fictional_demo_data is on.* `api/stat-analytics.php`: new `statReportReleased()` (Published, or class-site setting on) used by `statExport()`, analyst generation and the export button in `viewIRReports()`. Stored definition state and the Manager form are unchanged. Plus `tests/statdept-class-site-export.cjs`.
2. `a4559c0` — *Add attendance-window test* (`tests/attendance-window.php`; no app changes).
3. The documentation commit containing this file (its hash is in `git log`; a file cannot contain its own commit hash).

**Results after the fix (all Passed, `9d0f96d` code, disposable 3077 fixture, 2026-11-30 18:30–18:40 EST):**

| Check | Result |
|---|---|
| `tests/statdept-class-site-export.cjs` (3077 default + 3078 class-site, same DB) | **123 checks.** For each of the 5 reports: Manager saves Draft via the real route → default mode: analyst export 403, "Report not published", Manager preview with export disabled; class-site mode: analyst export 200 with export enabled and no gating message; Manager form shows stored Draft in both. Republish → export 200 in both. Analyst cannot save definitions (403); Student/Faculty export 403; anonymous 401; "withheld" appears only in default-mode CSVs. Definitions restored. |
| `tests/attendance-window.php` | 54 checks |
| Stat suites | statdept-analytics 318, statdept-occupancy 82, statdept-grade-disclosure 24, statdept-synthetic-default 5, statdept-schema, statdept-bootstrap-api (`REGISTER_BASE=… node tests/statdept-bootstrap-api.cjs <socket>`), statdept-finalization 422 |
| Faculty/Audit | faculty-schedule-periods, faculty-lab-visibility (+ both browser suites), degree-audit |
| `git diff --check`, `php -l`, `node --check` | clean |

Student acceptance, admin-access, create-section and security were run in session (1) on `85eee40`; the fix touches only Stat code and none of those suites exercise it.

**Hosted read-only check (2026-11-30 ~18:40 EST), `https://3-239-161-185.sslip.io`:** unauthenticated GETs only. Not signed in on purpose: every Stat page view and export writes a `Stat_Report_Log` row, which would modify the production database. `public/index.html` and `public/styles.css` match `85eee40` byte-for-byte and differ from `7a148d1` (before `67ea68e`), so the hosted front end includes `67ea68e`; `login.js`/`statdept.js` are unchanged across recent commits. Anonymous `/api/views` and `/api/stat/export` return 401. **Not verifiable without signing in:** hosted PHP revision, the class-site config flag, Stat output and CSVs. The fix in `9d0f96d` is **not deployed**.

**Port 3077 — purpose and restart.** A disposable database and portal owned by VERIFY-POSTMERGE: standard 240-student seed, main migrations, the local Stat staff/report fixture (Manager 400091, Analyst 400092), launcher-frozen MySQL clock for the app user. It is used by `tests/attendance-window.php`, the Stat/Faculty suites and as the default-mode half of `tests/statdept-class-site-export.cjs`. All test changes to it were restored. It serves live code from the worktree, so it already runs `9d0f96d`. Keep it until the PR is reviewed; then stop it with Ctrl-C/kill of the `tests/statdept-demo.sh` launcher, which discards the database. **To recreate:** from the worktree run `bash tests/statdept-demo.sh 3077 --local-demo` (refuses an occupied port; writes `../integration-3077.socket`). **Class-site half (3078, currently running, stop when done):** write a local config file outside the repo that returns `host => 'localhost'`, `socket => <that socket>`, `user => 'root'`, `password => ''`, `database => 'campus_connect'`, `fictional_demo_data => true`, then from the worktree: `CAMPUS_CONFIG=<file> APP_ENV=production php -d session.save_path=<private dir> -S 127.0.0.1:3078 -t public router.php`. The existing one is `/private/tmp/campus-verify-postmerge-20261130/fictional-config.php`. Run the export test with `STAT_BASE=http://127.0.0.1:3077 CLASS_SITE_BASE=http://127.0.0.1:3078 DB_SOCKET=$(cat ../integration-3077.socket) DEMO_PASSWORD=… node tests/statdept-class-site-export.cjs`.

## User decision — Stat figures on the hosted class site (2026-11-30, binding for all developers)

The user decided to **keep** `fictional_demo_data` on the hosted class site (`deploy/lightsail-setup.sh`, commit `67ea68e`). Do not revert it. The rule is now in the local project rules (Professor Gupta / project requirements → Stat figures on the hosted class site): show all 10 departments; no privacy thresholds, suppression, publication gating or "Withheld" messages there; figures exactly as calculated from the database; never alter data to meet or avoid thresholds; authentication and role access unchanged; synthetic capstone data only, not real confidential records. The older "never enable suppression-free mode on hosted data" wording is superseded. Servers without the setting, including local test fixtures, keep the existing suppression as the default, and the Stat regression suites expect it; removing that fallback code is a separate task only if the user asks.

**Verified locally 2026-11-30 18:21 EST** (`85eee40`, disposable 3077 database; a temporary second server on 3078 with a local copy of the class-site config, since stopped; local test script):

| Check | Default (3077) | Class-site setting (3078) |
|---|---|---|
| 8 Stat pages (Overview, Student Enrollment, Course Analytics, Enrollment Counts, Academic Outcomes, Progression, Faculty & Departments, Reports), FA26 | 200; 2–30 "withheld" mentions each | 200; **0** withheld/suppress mentions |
| 5 CSV exports | 200; withheld values present | 200; **0** withheld; same line counts |
| Departments shown | 10 | **10** (Department table has 10) |
| Accuracy spot check, FA26 Course Analytics | — | Occupied 638 / Offered 720 = direct SQL counts |
| Access: Student → Stat page / export; anonymous export; analyst → transcript; analyst → admin write | 404 / 403 / 401 / 404 / 403 | **same** |

**Draft-definition edge — fixed in `9d0f96d` (PR, not deployed):** a definition row a Manager set to Draft used to block its CSV export even in class-site mode (403). Now `statReportReleased()` lets analysts generate and export every report in class-site mode; the Manager form still shows the stored state; default servers unchanged. See session (2). Read the local project rules and [TASK_TRACKER.md](TASK_TRACKER.md) before work. All paths/ports below are local-machine inventory, not links a teammate can open remotely. Reinspect before acting.

## Canonical documents and session status

Canonical local checkout: `/Users/vell/Desktop/Campus-Connect-Dev`. The four files are untracked there and mirrored byte-for-byte into `/private/tmp/campus-report-types-20261130/worktree` (3075), `/private/tmp/campus-stat-finalization-20261130` (3076) and `/private/tmp/campus-verify-postmerge-20261130/worktree` (where the handoff and tracker are **committed** on `verify/postmerge-85eee40`; until that PR merges, keep the primary copy canonical and the branch copy identical). No prior instruction file existed at these targets. Existing README, acceptance, planning and evidence files are preserved. The handoff and tracker reach new clones only after the `verify/postmerge-85eee40` PR merges. Read the canonical copy on every startup and refresh mirrors on closeout after checking for concurrent edits.

**Current task complete:** shared documentation setup only. No application edits, Git staging/commit/push/merge/reset, server restart, login/report request, test launcher or database connection/write was performed for this session. Existing local test results below were inspected, not rerun. No runtime credential values are recorded.

**Ownership:** no application task is claimed (tasks released ~18:45 EST 2026-11-30). Developers must select/claim the next user-authorized task in the tracker before implementation. In the primary checkout the four documentation files are untracked; never stage the unrelated first-year proposals with them.

## Earlier session — 2026-11-30 18:00–18:20 EST (VERIFY-POSTMERGE)

**Authorization:** user authorized safe local implementation and testing (no push/merge/deploy/production). The existing handoff docs were complete and identical in all copies, so they were extended, not rewritten.

**Where the work is:** new worktree `/private/tmp/campus-verify-postmerge-20261130/worktree`, branch `verify/postmerge-85eee40` at `85eee40` (= actual remote `main`, rechecked with `git ls-remote`; local `origin/main` is now also `85eee40`). Only change: new untracked `tests/attendance-window.php`. **Not committed.** No application code changed: no defect was found.

**Disposable runtime (still running, owned by this task):** port **3077**, launched with `bash tests/statdept-demo.sh 3077 --local-demo` from that worktree; private socket in `/private/tmp/campus-verify-postmerge-20261130/integration-3077.socket`; standard 240-student seed + main migrations + local Stat staff fixture; MySQL clock frozen by the launcher for the app user, PHP clock real. Stopping it (Ctrl-C/kill of the launcher) discards the fixture. Logs: `/private/tmp/campus-verify-postmerge-20261130/logs/`.

**Newer-than-documented main commits** (the earlier snapshot listed only `85eee40`):

- `7a148d1` — dashboard filter test update only.
- `67ea68e` — **Stat "fictional_demo_data" switch** (user decided to keep it on the class site; see the decision section). When the server config file (`/etc/campus-connect/config.php` or `CAMPUS_CONFIG`) sets `'fictional_demo_data' => true`, Stat pages/CSV show every statistic with no small-cell suppression and reports are treated as Published. Verified: off by default, environment variables cannot enable it, only the config file can. `deploy/lightsail-setup.sh` now **enables it for the hosted class site**. This conflicted with the earlier project rule that suppression-free mode must be attested synthetic-only and never enabled on hosted data. It was merged by a teammate and left unchanged. **The user has since decided to keep it** (see blockers). Hosted state not verified.
- `85eee40` — attendance only while class is in session (America/New_York; lecture or linked lab; server-enforced; Save disabled in the Faculty view outside class).

**Results on `85eee40` (all Passed unless noted):**

| Check | Result |
|---|---|
| New `tests/attendance-window.php` (owned fixture, 3077) | **54 checks.** Tue/Thu lecture 13:00–14:20 boundaries (12:59:59 closed, 13:00:00 and 14:20:00 open, 14:20:01 closed); Friday linked lab open, lecture time on lab day closed; Monday/Saturday closed; before start/after end closed, first and last semester days open; unknown CRN closed; EDT and EST UTC conversions; Eastern date kept for late-evening UTC; unassigned faculty, non-enrolled student and invalid status rejected with **no Attendance writes**, before and during class; real-clock save via a temporary fixture lab slot covering the current campus time, resave updates one row; Faculty view Save enabled/disabled with the window and shows today's status. Fixture slot/period and rows removed afterwards (Attendance hash restored). |
| Faculty attendance panel in Chromium (scratch script, 3077) | 1440px and 390px: closed-window note shown, all 10 Save buttons disabled, no page errors. |
| Pure PHP suites (14) | registration-windows, -program-access, -requirements, -prerequisites, -course-groups, academic-standing, standing-registration, registration-locking, transcript-credit-repeats, section-capacity, section-scheduling, dashboard-filter-validation, statdept-grade-disclosure (24), statdept-synthetic-default (5). |
| DB-backed on 3077 | degree-audit (240 students), faculty-schedule-periods, faculty-lab-visibility, statdept-occupancy (82), statdept-analytics (318), faculty-lab-visibility-browser (12 pages), faculty-schedule-periods-browser (28 selections), statdept-finalization (422). |
| Own fresh DBs | student-acceptance (all UC lines), admin-access (A-R2/3/4/6/43/44, A-F2 12 routes), create-section-live, security/run.cjs (incl. 38 router checks). |
| Not tested | Docker concurrency; hosted site; password delivery; `fictional_demo_data=true` end-to-end Stat output (only the switch's enablement was checked). |

**Environment notes for the next developer:** Playwright is not installed in the repo. Tests were run with `NODE_PATH` pointing at a separate local install (playwright 1.49.1, Chromium headless shell in `~/Library/Caches/ms-playwright`). `rg` is not on the non-interactive PATH; `tests/admin-access.sh` and `tests/student-acceptance.sh` call `rg -q/-qx`, so a `grep -E` shim was put first on PATH. Browser suites need `DEMO_PASSWORD` set to the public seed password from `db/generate-data.js`/README (never record it here). DB-backed PHP tests use `DB_SOCKET=$(cat ../integration-<port>.socket) DB_USER=root DB_PASSWORD=`.

**Review notes on `85eee40` (not defects):** the end boundary is inclusive to the second and there is no grace period after class; `attendanceWindow()` formats the `$now` it is given in that object's own time zone, so callers must pass campus time (both current callers do). Whether faculty need a grace period is a requirements question for Professor Gupta.

## Version truth — do not confuse these baselines

| Version | Verified state |
|---|---|
| Actual remote `main` | `85eee40f21a248fcdce4ea082e93c1362a745cdc`, read with `git ls-remote`; newest change is **Attendance: only while class is in session** in `api/actions.php`/`api/views.php`, using America/New_York campus time and server-enforced lecture/lab meeting windows. Source inspected through GitHub; not functionally tested here. |
| Cached local `origin/main` | `573fc7a1093f65a0e394e2192c058641ee7ca714` at snapshot. No fetch/reset was done in this documentation session. Do not treat it as latest remote main. |
| Stat finalization | `feature/stat-department-finalization`, `9be5cefd3ff751872048e53ab2d27f67ebc264f4`; [PR #19](https://github.com/Genulty/Draft-Campus-Connect/pull/19) is **merged**, merge commit `e714ea93a985261712126a498a3722c2119baea2`, merged 2026-11-30T22:22:03Z. Older statements that it is awaiting review are superseded. |
| Latest Stat presentation/data reference | Port 3075, detached committed HEAD `a972566` plus extensive local application/data/testing work. Four report choices; progression UI links default to Enrollment. Private attested 290-profile fixture. This entire dirty tree is not a PR-ready patch. |
| Clean reviewed application reference | Port 3076, commit `9be5cef`, standard 240-profile seed, suppression enabled. Now only the four new workflow documents are intentionally uncommitted. It does **not** include the newer remote attendance change. |
| Primary Desktop checkout | `fix/first-year-registration` at `ff411c22fc3a8cdc07320f95c7982b452eb11eba`, older code plus protected proposal work. It is the local documentation anchor, not the newest runnable build. |
| Hosted production | Deployment revision/schema/data **not verified in this session**. A merge is not deployment evidence. No hosted requests or changes were made. |

PRs #8–#11 and the Student/Transcript/audit/period implementations are already part of the reviewed main lineage. The exact #15 cards head `55d1d01855e09bf34bd969fcceccf01c11b4a03b` is an ancestor of cached main through `1bd4b61`, even though GitHub previously still reported that old stacked PR open; do not duplicate or close/retarget it without checking fresh status and authorization.

## Exact next development task

**Updated 2026-11-30 ~18:45 EST.** Next actions, in order:

1. **P1 / PR-REVIEW — user.** Review and approve or request changes on the `verify/postmerge-85eee40` PR (export fix, two tests, shared docs). Do not merge or deploy without the user's approval.
2. **P1 / HOSTED-STAT-CHECK — user, after deployment is approved.** The fix needs a deployment to reach the class site. Afterwards, a signed-in check of the hosted Reports page and one CSV (accepting that it writes `Stat_Report_Log` rows) confirms class-site output; only the user can sign in there.
3. **P2 / after merge:** refresh the primary checkout's untracked handoff and tracker from `main` (or delete them once `main` has them, with the user's OK), and stop ports 3077/3078.
4. Open requirement questions for Professor Gupta (no code until answered): attendance grace period after class; FACULTY-RECORD-ACCESS; DEGREE-PLAN-9.

Earlier steps: ~~STAT-FICTIONAL-POLICY~~ decided and documented; ~~VERIFY-POSTMERGE publication~~ committed in the PR.

**Original text (superseded by the update above):** **P1 / VERIFY-POSTMERGE (pending authorization, not started):** use a new isolated worktree based on actual remote main `85eee40` (or a newer explicitly recorded tip), retaining the 3075/3076 references. Compare the new attendance-window code with the previously tested Stat integration, read the SRS/available Faculty requirements, and add/run focused attendance and cross-role integration verification on a newly owned disposable database. Do not change academic policy, reuse a protected fixture for writes, or deploy.

Acceptance: assigned instructor and enrolled student succeed only in an authorized lecture/lab window; unassigned instructor and off-day/out-of-term/out-of-class-time requests reject without writes; verify campus timezone and exact boundaries against requirements; record the precise simulated clock strategy (PHP DateTime and a frozen MySQL clock may differ). Rerun affected Faculty, Student and Stat smoke/regression checks against the new code. Preserve PR #19 behavior, role permissions and all previous demos. Report failures rather than silently relaxing the rule. The latest user has authorized only documentation setup; do not launch this database-writing test work until a subsequent task authorizes it. No additional feature implementation has been selected.

~~A separately authorized docs-only publication from a clean current-main worktree can make these instructions available to new clones.~~ Done 2026-11-30 via the `verify/postmerge-85eee40` PR (branched from clean `85eee40`). Never commit the dirty primary checkout as a shortcut.

## Recently completed application work

- Shared earned-credit standing (PR #11), transcript once-per-course credit summary (PR #16), read-only major preview and real-major-change/audit consistency, audit checklist navigation (PR #17).
- Student registration foundation/cards (PRs #14/#15 head already in main): All Departments, semester-wide totals, Credit Goal, grouped sections, configured prerequisites with minimum grades/satisfaction, requirement matching/provisional labels, explicit restrictions and no blanket department/course-prefix restriction, precise blocked reasons, confirmed Drop, mobile/keyboard support.
- Faculty Period/Building filters and Clear Filters; used numeric periods per semester (PR #18); linked lecture/lab data remains canonical.
- Admin Read-Only/Read-Write access, all 12 institutional write routes gated; Create Section faculty department filtering, shared preview/save and all conflicts (PRs #9/#10).
- Stat PR #19: Overview, Student Enrollment, Course Analytics, Academic Outcomes summary/distributions/course/history, Faculty & Departments, central definitions, ten-item sidebar, Catalog→Prerequisite Search, Student Enrollment→Enrollment Continuation, clean four-choice CSV export center, preserved legacy progression API/CSV, analyst/manager authorization, suppression and approved branding.
- Branding restoration retained the original university homepage/login/test-account presentation. No prominent demo badges were added. The existing lockout notice accurately says three failed attempts.

## Primary checkout — protected uncommitted proposal work

The pre-setup inventory found three tracked modifications and nine untracked files. All remain intact; add the four new workflow files to this list for the closeout state.

```text
 M api/views.php
 M tests/registration-windows-browser.cjs
 M tests/registration-windows.php
?? docs/first-year-registration-matrix.md
?? docs/first-year-registration.md
?? docs/spring-2027-registration-decisions.md
?? tests/first-year-registration.cjs
?? tests/first-year-registration.sh
?? tests/fixtures/spring-registration-proposal.php
?? tests/registration-major-matrix.cjs
?? tests/registration-major-matrix.php
?? tests/spring-registration-seats.cjs
```

These include the old first-year registration implementation, the Spring matrix/decision packet and disposable schedule fixtures. Their application portions were reviewed separately in newer commits. Do not publish them wholesale, restore over them or treat proposed HIST120/HIST115/BIO115 policy as approved. Preserve staged versus unstaged status exactly.

## Worktrees and dirty state

Counts are individual porcelain file entries with untracked directories expanded, before adding these four docs; they are not feature counts. `detached` plus dirty files is a historical local candidate, not current main. No stale registration was pruned. The three documentation targets gain exactly four new documentation paths each; other statuses are unchanged.

| ID | Branch / HEAD | Dirty file entries (before setup) | Full path |
|---|---|---:|---|
| W01 | `fix/first-year-registration` / `ff411c22` | 12 | `/Users/vell/Desktop/Campus-Connect-Dev` |
| W02 | `detached` / `a9725667` | 237 | `/private/tmp/campus-analytics-label-20261130/worktree` |
| W03 | `review/audit-section-navigation` / `5ed9c8fe` | 0 | `/private/tmp/campus-app-fixes-review/audit-navigation` |
| W04 | `detached` / `a9725667` | 0 | `/private/tmp/campus-app-fixes-review/baseline` |
| W05 | `detached` / `a9725667` | 9 | `/private/tmp/campus-app-fixes-review/combined` |
| W06 | `review/faculty-used-periods` / `87044372` | 0 | `/private/tmp/campus-app-fixes-review/faculty-periods` |
| W07 | `detached` / `55d1d018` | 4 | `/private/tmp/campus-app-fixes-review/student-integration` |
| W08 | `review/transcript-earned-summary` / `6b9d8a0e` | 0 | `/private/tmp/campus-app-fixes-review/transcript` |
| W09 | `detached` / `a9725667` | 230 | `/private/tmp/campus-branding-restore-20261130/worktree` |
| W10 | `detached` / `7eb6afb9` | 237 | `/private/tmp/campus-degree-readiness.iiziydcc/worktree` |
| W11 | `detached` / `a9725667` | 224 | `/private/tmp/campus-enrollment-subtitle-20261130/worktree` |
| W12 | `detached` / `a9725667` | 44 | `/private/tmp/campus-final-integration-20261127/worktree` |
| W13 | `detached` / `a9725667` | 234 | `/private/tmp/campus-outcomes-consolidation-20261130/worktree` |
| W14 | `detached` / `a9725667` | 227 | `/private/tmp/campus-portal-presentation-20261130/worktree` |
| W15 | `detached` / `7eb6afb9` | 184 | `/private/tmp/campus-prerequisite-capacity.v3237_lv/worktree` |
| W16 | `detached` / `a9725667` | 240 | `/private/tmp/campus-report-center-20261130/worktree` |
| W17 | `detached` / `a9725667` | 240 | `/private/tmp/campus-report-types-20261130/worktree` |
| W18 | `feature/stat-department-finalization` / `9be5cefd` | 0 | `/private/tmp/campus-stat-finalization-20261130` |
| W19 | `detached` / `a9725667` | 237 | `/private/tmp/campus-stat-navigation-20261130/worktree` |
| W20 | `feature/statdept-institutional-analytics` / `a9725667` | 70 | `/private/tmp/campus-statdept-20261128/worktree` |
| W21 | `feature/statdept-major-table-privacy` / `a9725667` | 189 | `/private/tmp/campus-statdept-major-table-20261129/worktree` |
| W22 | `review/student-register-cards` / `55d1d018` | 0 | `/private/tmp/campus-student-final-review.jufe4pzc/cards` |
| W23 | `review/student-registration-foundation` / `b430d588` | 0 | `/private/tmp/campus-student-final-review.jufe4pzc/foundation` |
| W24 | `feature/statdept-synthetic-reporting` / `a9725667` | 200 | `/private/tmp/campus-synthetic-reporting-20261130/worktree` |
| W25 | `plan/undergraduate-audit-completeness` / `a9725667` | 38 | `/private/tmp/campus-undergraduate-audit-plan` |
| W26 | `detached` / `7eb6afb9` | 114 | `/private/tmp/campus-university-sequence.xpvhHnd2/worktree` |
| W27 | `integration/latest-main-20261128` / `a9725667` | 44 | `/private/tmp/campus-updated-integration-20261128/worktree` |
| W28 | `detached` / `a9725667` | 211 | `/private/tmp/campus-upper-level-candidate-20261130/worktree` |
| W29 | `detached` / `a9725667` | 220 | `/private/tmp/campus-upper-level-reporting-20261130/worktree` |
| W30 | `verify/postmerge-85eee40` / `85eee40` + 3 commits (2026-11-30) | 0 after the docs commit | `/private/tmp/campus-verify-postmerge-20261130/worktree` |

Dirty legacy Stat candidates combine inherited application edits, local tests and many demo/proposal fixtures; their hundreds of untracked entries must not be treated as one application change. The clean review extraction/evidence is in the finalization worktree. The undergraduate audit plan worktree contains nine unapproved program JSON packets, LAS candidates, sources, completeness matrices and verification; keep those separate from app changes.

The following registered worktrees failed Git resolution at snapshot (some directories or live process CWDs still exist). Preserve their contents/processes; a stale Git registration is not permission to delete or prune:

- `/private/tmp/campus-admin-access.wTyhrs/worktree` — registered `fix/admin-access-levels` at `74e41890`; path missing, Git metadata unusable.
- `/private/tmp/campus-create-section.0WDmje/worktree` — registered `fix/create-section-workflow` at `844b5cee`; path missing, Git metadata unusable.
- `/private/tmp/campus-demo-progression.ew3qb8zq/worktree` — registered `fix/demo-progression-and-audit-navigation` at `b0823f3c`; path exists, Git metadata unusable.
- `/private/tmp/campus-faculty-finalization.JShGuk/worktree` — registered `fix/faculty-finalization` at `c95c0cf2`; path missing, Git metadata unusable.
- `/private/tmp/campus-faculty-schedule-review.kb4gtA/worktree` — registered `review/faculty-master-schedule` at `98b4bdf5`; path missing, Git metadata unusable.
- `/private/tmp/campus-integration.V6fWDp/worktree` — registered `detached` at `17e9e135`; path missing, Git metadata unusable.
- `/private/tmp/campus-major-preview.QyBEE8/worktree` — registered `review/student-acceptance` at `d8a2a3ea`; path missing, Git metadata unusable.
- `/private/tmp/campus-new-fulltime.HBBqHh/worktree` — registered `fix/new-full-time-registration` at `17e9e135`; path missing, Git metadata unusable.
- `/private/tmp/campus-postmerge.foC9ZEQs/main` — registered `detached` at `7eb6afb9`; path exists, Git metadata unusable.
- `/private/tmp/campus-postmerge.foC9ZEQs/student` — registered `detached` at `7eb6afb9`; path exists, Git metadata unusable.
- `/private/tmp/campus-register-layout.mjv3HXn4/worktree` — registered `feature/student-register-layout` at `7eb6afb9`; path exists, Git metadata unusable.
- `/private/tmp/campus-registration-review.TMnXsZ/worktree` — registered `review/first-year-registration-code` at `e933bbd2`; path missing, Git metadata unusable.
- `/private/tmp/campus-requirement-matches.CYphYn/worktree` — registered `feature/registration-requirement-matches` at `17e9e135`; path missing, Git metadata unusable.
- `/private/tmp/campus-school-registration.StDLYP/worktree` — registered `review/spring-school-registration` at `17e9e135`; path missing, Git metadata unusable.
- `/private/tmp/campus-standing-review.sq6jsh84/combined-review` — registered `detached` at `b0823f3c`; path exists, Git metadata unusable.
- `/private/tmp/campus-standing-review.sq6jsh84/worktree` — registered `review/earned-credit-standing` at `646ee785`; path missing, Git metadata unusable.
- `/private/tmp/campus-student-publish.MbhHrwvU/layout` — registered `review/student-register-layout` at `bfd121b1`; path exists, Git metadata unusable.
- `/private/tmp/campus-student-publish.MbhHrwvU/student` — registered `review/student-registration-matches` at `40aa096d`; path exists, Git metadata unusable.
- `/private/tmp/campus-student-review.m7ioGC/worktree` — registered `review/student-registration-plan` at `b0823f3c`; path missing, Git metadata unusable.
- `/private/tmp/cc-program-registration.uiPHeV/worktree` — registered `fix/program-restricted-registration` at `a6d62660`; path missing, Git metadata unusable.
- `/Users/vell/Desktop/Campus-Connect-Create-Section` — registered `fix/create-section-workflow` at `844b5cee`; path missing, Git metadata unusable.

## Local servers — process inventory, not a functional retest

Observed 55 distinct PHP listener ports. No listener was found for historical ports 3003, 3004, 3007, 3008 or 3009; do not report those old demos as currently available or recreate their fixtures automatically. Several older listeners survive missing/unusable worktrees and need owner-directed recovery, not cleanup. A listener does not prove the page or credentials work.

Every source below was identified from process CWD. All reported environment database names are `campus_connect` where available, but each socket is a separate instance. APP_ENV=production is a local test setting, not hosted production. Source/DB can differ even when two ports share a worktree. Ports 3036/3037 intentionally share a socket; 3037 has multiple PHP workers and is not an independent academic dataset.

| Port | PID(s) | Worktree ID or unregistered/unusable source path | Database socket | Synthetic aggregate opt-in flag |
|---:|---|---|---|---|
| 3013 | 17359 | `/private/tmp/campus-standing-review.sq6jsh84/worktree` (CWD missing) | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-standing-review-db.HWNWzj/mysql.sock` | `unset` |
| 3014 | 17416 | `/private/tmp/campus-standing-review.sq6jsh84/baseline-main` (CWD missing) | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-standing-review-db.HWNWzj/mysql.sock` | `unset` |
| 3015 | 17869 | `/private/tmp/campus-standing-review.sq6jsh84/combined-review` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-standing-review-db.5tPOW3/mysql.sock` | `unset` |
| 3017 | 25059 | `/private/tmp/campus-demo-progression.ew3qb8zq/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-standing-review-db.VJ9tbs/mysql.sock` | `unset` |
| 3018 | 32871 | `/private/tmp/campus-postmerge.foC9ZEQs/main` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-standing-review-db.pWXh4Z/mysql.sock` | `unset` |
| 3019 | 33215 | `/private/tmp/campus-postmerge.foC9ZEQs/student` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.NcjZJ3/mysql.sock` | `unset` |
| 3020 | 35597 | `/private/tmp/campus-register-layout.mjv3HXn4/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.w2T5wv/mysql.sock` | `unset` |
| 3021 | 37878 | `/private/tmp/campus-student-publish.MbhHrwvU/student` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.oBq0Pm/mysql.sock` | `unset` |
| 3022 | 37933 | `/private/tmp/campus-student-publish.MbhHrwvU/layout` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.p151Qy/mysql.sock` | `unset` |
| 3023 | 41853 | `/private/tmp/campus-register-layout.mjv3HXn4/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.cJYTKm/mysql.sock` | `unset` |
| 3024 | 49221 | `/private/tmp/campus-register-layout.mjv3HXn4/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.G6hxaT/mysql.sock` | `unset` |
| 3025 | 52446 | `/private/tmp/campus-register-layout.mjv3HXn4/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.X9x5Og/mysql.sock` | `unset` |
| 3030 | 58036 | `/private/tmp/campus-register-layout.mjv3HXn4/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.RPZea0/mysql.sock` | `unset` |
| 3031 | 58615 | `/private/tmp/campus-register-layout.mjv3HXn4/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.Zxpiaw/mysql.sock` | `unset` |
| 3032 | 64428 | `W26` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.EKmypx/mysql.sock` | `unset` |
| 3033 | 65201 | `W26` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.hZZqZX/mysql.sock` | `unset` |
| 3034 | 71774 | `W15` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.CRa3qr/mysql.sock` | `unset` |
| 3035 | 73353 | `W15` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.7obhka/mysql.sock` | `unset` |
| 3036 | 74182 | `W10` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.jaf5c9/mysql.sock` | `unset` |
| 3037 | 74225, 74237, 74238, 74239, 74240, 74241, 74242, 74243, 74244 | `W10` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.jaf5c9/mysql.sock` | `unset` |
| 3040 | 80595 | `W23` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.N2ungP/mysql.sock` | `unset` |
| 3041 | 82251 | `W22` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.Ylq6Jw/mysql.sock` | `unset` |
| 3042 | 84637 | `W05` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.53TVUU/mysql.sock` | `unset` |
| 3043 | 84717 | `W08` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.53TVUU/mysql.sock` | `unset` |
| 3044 | 84732 | `W03` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.53TVUU/mysql.sock` | `unset` |
| 3045 | 84746 | `W06` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.53TVUU/mysql.sock` | `unset` |
| 3046 | 87328 | `W07` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.53TVUU/mysql.sock` | `unset` |
| 3047 | 88883 | `W25` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.l375RG/mysql.sock` | `unset` |
| 3049 | 90039 | `W25` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.l375RG/mysql.sock` | `unset` |
| 3051 | 90677 | `W12` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.mw9x42/mysql.sock` | `unset` |
| 3052 | 93853 | `W27` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.GmHTVT/mysql.sock` | `unset` |
| 3053 | 96142 | `W20` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.p17tKM/mysql.sock` | `unset` |
| 3054 | 98565 | `W20` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.yj2Afq/mysql.sock` | `unset` |
| 3055 | 14271 | `/private/tmp/campus-balanced-cohort-20261129/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.9oiJxO/mysql.sock` | `unset` |
| 3056 | 15291 | `/private/tmp/campus-balanced-cohort-20261129/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.RkQZIm/mysql.sock` | `unset` |
| 3057 | 15916 | `/private/tmp/campus-cohort-fairness-20261129/equal/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.Esqhzz/mysql.sock` | `unset` |
| 3058 | 15914 | `/private/tmp/campus-cohort-fairness-20261129/coverage/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.gSUoiP/mysql.sock` | `unset` |
| 3059 | 17286 | `/private/tmp/campus-cohort-fairness-20261129/permissive/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.LrqIui/mysql.sock` | `unset` |
| 3060 | 20459 | `/private/tmp/campus-graduate-overlay-20261129/worktree` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.ALFkOA/mysql.sock` | `unset` |
| 3061 | 22651 | `W21` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.UNZYd1/mysql.sock` | `unset` |
| 3062 | 26184 | `W24` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.buqiXc/mysql.sock` | `1` |
| 3063 | 26254 | `W24` | `Read protected config path; not inferred` | `0` |
| 3064 | 29543 | `W28` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.SmBNWo/mysql.sock` | `0` |
| 3065 | 31657 | `W29` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.gGjNeI/mysql.sock` | `1` |
| 3066 | 31726 | `W29` | `Read protected config path; not inferred` | `0` |
| 3067 | 33651 | `W11` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.MYX6N5/mysql.sock` | `1` |
| 3068 | 34960 | `W14` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.aO8ZWV/mysql.sock` | `1` |
| 3069 | 35171 | `W14` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.aO8ZWV/mysql.sock` | `1` |
| 3070 | 36733 | `W09` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.ogYWwK/mysql.sock` | `1` |
| 3071 | 37526 | `W13` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.dXBN8H/mysql.sock` | `1` |
| 3072 | 38542 | `W19` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.Ni7Qrm/mysql.sock` | `1` |
| 3073 | 40359 | `W02` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.LtwX6H/mysql.sock` | `1` |
| 3074 | 40784 | `W16` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.B6RUxE/mysql.sock` | `1` |
| 3075 | 41732 | `W17` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.FcCBfc/mysql.sock` | `1` |
| 3076 | 42112 | `W18` | `/private/var/folders/g0/2qpjstd13713b19_kw4bshtm0000gn/T/campus-student-review-db.6VlsFD/mysql.sock` | `unset` |
| 3077 | launcher of `tests/statdept-demo.sh` | `W30` | socket in `/private/tmp/campus-verify-postmerge-20261130/integration-3077.socket` | `CAMPUS_STAT_DEMO=1` launcher; default suppression |
| 3078 | `php -S` | `W30` | same database as 3077 via `/private/tmp/campus-verify-postmerge-20261130/fictional-config.php` | class-site `fictional_demo_data` |

Flags above are inspected configuration, **not** a fresh attestation/fingerprint verification. Port 3069 explicitly has CAMPUS_STAT_DEMO=0 even though another synthetic flag/file is present: do not call it an unsuppressed demo. Some older ports use CAMPUS_CONFIG instead of DB_SOCKET; inspect only safe fields of that protected file and honor configuration precedence. Never dump process environments or config contents.

### Fixtures and setup dependencies

- 3075: last verified 290 profiles (210 undergraduate, 80 graduate), 121 Spring registrants, 246 occupied seats of 1,080 across 108 Spring sections; existing private upper-level/graduate overlays and attestation. Historical counts were not re-queried now. Its safe configuration points to its own private socket above and a protected `../private/synthetic-attestation.json`. Do not copy the private folder into a branch.
- 3076: standard main project seed, last tested 240 students; explicit local Stat test staff/report settings, normal suppression; no 290-profile overlay. Its launcher is `tests/statdept-demo.sh`, which starts a **new** disposable instance and will reject an occupied port. Do not run it against this preserved port during documentation-only work.
- 3062/3064/3065: earlier synthetic population and upper-level candidates; distinct databases. Do not add/rename students or infer their current counts from the latest fixture.
- 3017: protected progression reconstruction (historical claims: 181 profiles, 141 corrected, 1,484 transcript keys/933 substitutions). Its registered checkout is unusable and full evidence was not recovered in this inventory. Preserve the surviving files/socket; these counts are historical chat checkpoint claims requiring evidence revalidation, never production migration authorization.
- 3031/3032/3036/3037: proposed prerequisite/registration-readiness fixtures. BIO110→BIO115/C, twelve prerequisite proposals, additional sections and mappings are not approved shared catalog data. Historical race/capacity results belong to their exact fixture/revision, not latest main.
- Stat rollout: `database/migrations/2026-11-28-statdept-analytics-structure.sql` creates Policy, Report Definition and Report Log structure only. Privacy threshold approval, manager designation and report publication are separate. Missing schema/policy keeps sensitive output protected and exports closed. Do not apply migrations or enable demo flags on shared/hosted data from these notes.
- Ordinary DB schema/seed and migration scripts are available, but the old README's reload commands are not safe instructions for an existing database. Use a new owned fixture only when a future implementation/test task authorizes writes.

## Evidence and test boundaries

No test was run during this documentation session: many test launchers, authentication calls and report GETs write fixtures/counters/logs. The following **previously recorded** results were checked in the actual files and refer to `9be5cef`, base `573fc7a`, standard 240-profile disposable data, not remote `85eee40`:

| Previously verified check | Evidence/result |
|---|---|
| Stat portable browser/API/CSV | 422 assertions; four UI choices, legacy progression API/CSV, desktop/mobile, keyboard, publication/access guards; `tests/statdept-finalization.cjs` |
| Reporting/calculation/role checks | 318; `tests/statdept-analytics.php` |
| Grade disclosure / canonical occupancy | 24 / 82; `tests/statdept-grade-disclosure.php`, `tests/statdept-occupancy.php` |
| Synthetic default guard / schema bootstrap | 5 guard cases; migration twice on empty structure, unsupported role and missing tables fail closed |
| Student acceptance | Recorded suite passed; traceability remains 39/41 with standard delivery UC-3/UC-23 blocked; fixture recovery is not delivery proof |
| Admin access / Create Section | Read-Only denial, authorized persistence, all three conflicts, second/third assignment and back-to-back checks passed |
| Faculty / period | Twelve lecture/lab browser pages; 28 exact period selections, same-meeting filters/clear; pure/SQL checks passed |
| Transcript / audit / preview | 59 Junior and 50 Sophomore agreement; 90 audit destinations; real change and read-only preview preserved transcript/credits/secondary program/minor |
| Standing / registration / security | Boundaries, credit goal, windows, program access, locks and rules passed; security includes 38 credential-bound router cases; no broad concurrency/launch claim |
| Syntax/whitespace | Seventeen PHP/JS/shell files, exact staged/committed diff and Git whitespace passed for that review |

Durable review evidence (available in the finalization checkout, and now merged into GitHub via PR #19):

- `docs/stat-department-finalization.md` — exact 22-file scope, permissions, data exclusions and rollout/setup.
- `docs/evidence/stat-department-finalization.txt` — sanitized commands/results and limitations.
- `docs/student-requirements-traceability.md`, `docs/admin-acceptance.md`, `docs/section-scheduling.md`, `docs/security-recovery-session.md` — historical role requirements and acceptance. Their old port/SHA references are historical.
- `/private/tmp/campus-stat-finalization-evidence/` — supplementary local logs/results/source preservation proof; ephemeral, not the only record. Initial NODE_PATH/CHROME_PATH/DB environment setup failures were resolved; the isolated registration browser adapter was fixed and retested.
- `/private/tmp/campus-undergraduate-audit-plan/docs/undergraduate-audit/README.md`, `VERIFICATION.md`, `completeness.csv`, `sources.json`, `proposals/` — preserved university-wide proposal plan, not activated rules. Current catalog/learning-outcome and policy confirmation still required.
- Primary `docs/first-year-registration-matrix.md` and `docs/spring-2027-registration-decisions.md` — earlier fixture-specific scheduling decisions; do not promote their old readiness counts to current main.

The original System Manual/SRS PDF was **not found** in the inspected repository, Desktop/Documents/attachment filename search or shallow temporary project search. Existing traceability cites manual pages 116–117. Preserve any PDF later found; do not claim fresh original-document verification. Do not alter actor/use-case IDs based only on chat shorthand.

## Known blockers and approval owners

- **Latest-main integration:** ~~unverified~~ **verified locally on `85eee40` on 2026-11-30** (see latest-session section); hosted deployment still not verified. Do not transplant older `api/actions.php`/`api/views.php` over it.
- ~~**Stat suppression on the hosted class site (`67ea68e`)**~~ — **resolved 2026-11-30 by user decision:** keep `fictional_demo_data` on the class site; project rules updated. Hosted front end confirmed at `85eee40` by public-file comparison; hosted Stat output not checked (would need a sign-in, which writes audit rows). The Draft-export fix `9d0f96d` is in the PR, not deployed.
- **Primary checkout registration diff is stale:** the `fix/first-year-registration` working-tree changes to `api/views.php` and the two registration tests are an older version of code already merged and refined in main ("Credit Goal" wording, earned-credit standing). Never commit them as-is.
- **Faculty private-record access:** authorized faculty–student relationship for Transcript/Degree Audit still needs explicit SRS/policy confirmation; owner: Professor Gupta/requirements owner. Leave access closed.
- **Secure delivery:** standard password recovery/change delivery UC-3/UC-23 remains blocked/unverified; owner: deployment/security team. Native/fixture verification does not verify delivery.
- **Academic rules:** nine incomplete undergraduate Degree Audit programs, Diversity/proficiency/major/free-elective targets/mappings, grade thresholds, sharing, supporting courses and degree-level/catalog applicability need approval; owner: Professor Gupta/academic owner. Rules unavailable/draft labels remain correct.
- **Spring registration capacity:** course offerings, approved degree applicability and joint seat demand remain fixture-specific. Some older isolated concurrency scenarios passed; current main/production cohort readiness is Not tested. Owner: scheduling/curriculum team plus QA. Never lower prerequisites, holds, standing or caps to inflate readiness.
- **Candidate data adoption:** 290-profile/senior overlays and large reconstruction remain separate local fixtures; owner: user/academic reviewer. Code merges do not authorize data adoption.
- **Stat deployment configuration:** approve privacy policy, manager and report publication; owner: authorized privacy/database/deployment team. No live migration/configuration has been verified in these sessions.
- **Stale worktree/runtime recovery:** 21 registered entries cannot resolve Git, some listeners have missing CWD. Owner: local environment owner. No cleanup, restart or deletion is authorized by this setup.

## Closeout record / next-developer checklist

(Original closeout, kept for history; the latest state is in the session sections at the top.) Documentation setup: four requested files added in canonical checkout and two mirrors; existing instructions/docs and application/data unchanged. Validate mirror equality, Markdown links, pre-existing file hashes, Git index/staged state and listener identities. No functional test or database operation is warranted for this documentation-only change. Leave files uncommitted.

At next startup read the three shared files, refresh remote status read-only, choose the correct baseline, inspect this snapshot for staleness, and claim only an authorized task. If the next user request is just review/documentation, do not launch VERIFY-POSTMERGE or any database-writing test suite automatically.
