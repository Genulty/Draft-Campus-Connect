# Synthetic academic data: rebuild and validation

Status: **local only, for review.** Nothing here has been applied to the hosted database.

**Environments**

| Role | Fixture | What it holds |
|---|---|---|
| Before | port 3080 (kept unchanged) | the repository seed loaded by `tests/statdept-demo.sh` |
| After | port 3082 | the same seed, then `db/build-academic-records.php` |
| Acceptance | port 3086, class-site view 3087 | one consolidated checkout: PR #20 (class-site Draft export, attendance-window test) plus this work, with the rebuilt data |
| Regression runs | 3084 (seed), 3085 (`CAMPUS_ACADEMIC_DATA=rebuilt`) | disposable test databases |

- **Numbers:** every figure comes from `tests/academic-data-report.php`.
- **Cross-portal checks:** `tests/academic-data-portals.cjs`, over HTTP.
- **Dates:** database date 2026-12-01. Fall 2026 registration is reconstructed as of its add period (2026-08-24); Spring 2027 is as of now (registration open until 2027-02-01).

## How the data is built (`db/build-academic-records.php`)

The builder is **deterministic**. Two builds and the documented `db/initialize-database.sh` produced identical tables (checked with table checksums).

**1. Earlier terms.** It adds Fall 2022 – Spring 2024, so four-year students exist.

**2. Past sections.** Past terms get offerings like the original generator:
- course lists from Fall/Spring;
- HIST220, the only American Experience course, and foundational gating courses (e.g. CS220) are **offered every fall and spring**; like every section, they run only with at least 5 students (Spring 2027 HIST220 had fewer and was cancelled);
- an instructor from the course's department, appointed by then, within the 2 / 1 teaching limit and free at that time;
- free lecture rooms and slots, and Friday labs for four-credit courses;
- registrar-style balancing, then cancellation of any section under 5.

**3. Students.** Each student's entry term comes from their intended class, so earned credits produce the standing (same thresholds as the app).
- **Planning order:**
  1. retakes of failed courses;
  2. Gen Ed (early);
  3. major courses in prerequisite and level order;
  4. Diversity, Proficiency and Major Electives (from Junior standing);
  5. minor courses;
  6. Liberal Arts and own-department electives;
  7. free electives: lower-level for Freshmen and Sophomores, 2000/3000-level for Juniors and Seniors.
- **Prerequisites:** unmet prerequisites are planned first, but only for requirements.
- **Priority registration:** on-track graduating Seniors register first.

**4. Grades.** Grades come from a per-student ability, the course level and noise. Graduating students get **no boost**.
- Failures, retakes, prerequisite delays and delayed graduation happen naturally: 35 students failed a course and 118 courses were repeated.
- **Retakes:** a failed course is retaken, and so is a passed course whose best grade is below the highest minimum any rule requires of it (a prerequisite, major/minor requirement, Gen Ed or elective minimum). `checkAdd()` applies the same rule: a passed course can be repeated only while its best grade is below that minimum. Earned credit counts once per course.

**5. Fall 2026 and Spring 2027 offerings and registration:**
- **(a) Demand:** each student's planned courses that they are eligible for now.
- **(b) Reassignment:** sections whose seats nobody needs, or optional electives in a department with a short Gen Ed course, are reassigned to short courses **in the same department**. The instructor, room and time stay the same. Sections of courses that Seniors still need are protected.
- **(c) New sections:** added only for a remaining shortfall of at least 5 students. They go through the Admin Create Section checks: department membership, teaching load, two 80-minute meetings for 3-credit courses, faculty and room conflicts, room capacity, and a Friday lab for 4-credit courses.
- **(d) Registration:** every student registers through `checkAdd()`. Holds dated after the Fall add period are hidden during the Fall reconstruction and restored.
- **(e) Cancellation:** sections still under 5 are cancelled and their students re-registered. A Spring 2027 section is kept as **pending** when at least 5 students need it for an open requirement and will qualify once Fall 2026 is graded.
- **(f) Pooled demand:** under-loaded full-time students' remaining options are pooled, and any course at least 5 of them can take gets a section.
- **(g) Capstone:** Senior Capstone (CS480) is offered each term and runs only if at least 5 students qualify through `checkAdd()` (the minimum of 5 and maximum of 10 apply to it like every section).
- **(h) Completed degrees:** students whose degree is complete are not registered.
- **History staffing:** History had 4 full-time instructors, all at the 2-section limit on required History courses. The builder adds two synthetic full-time History faculty (200077 Nora Whitfield, 200078 Marcus Bell; appointed 2022-08-15, offices LIB-218/LIB-219) through the existing User, Login, Faculty, Full_Time_Faculty, Faculty_Department, Room and Office tables, only when History has fewer than 6.
- **Graduating cohort:** full-time CS students intended as Juniors or Seniors (except 100001) enter in Fall 2022, so a realistic cohort is in its eighth semester in Fall 2026. Their grades come from the same model as everyone else's.
- **Net sections:** Fall 2026 has 80 undergraduate sections (67 in the seed); Spring 2027 has 77 (96 in the seed). `--log` lists every reassignment, addition and cancellation.

## Before and after

| Measure | Before (seed) | After (rebuilt) |
|---|---|---|
| Freshman / Sophomore / Junior / Senior | 118 / 59 / 3 / 0 | 59 / 45 / 33 / 43 |
| Earned credits by standing (min–max, avg) | F 0–31 (14.1), So 32–56 (48.6), J 57–59 (58) | F 0–31 (13.8), So 32–53 (44.6), J 57–87 (70), Sr 88–109 (98.1) |
| Gen Ed completed, avg of 7 (F / So / J / Sr) | 1.2 / 3.6 / 3.0 / — | 3.0 / 6.6 / 6.5 / 7.0 |
| All Gen Ed completed (So / J / Sr) | 0% / 0% / — | 60% / 48% / 100% |
| Past courses above standing at the time / without prerequisite | 593 / 0 | **0 / 0** |
| Current/future registrations above standing / without prerequisite | 272 / 0 | **0 / 0** |
| Junior/Senior registrations in 1000-level courses that apply to nothing | 1 | 1 |
| Stored standing ≠ earned credits; audit review items | 144; 1 | **0; 0** |
| Invalid / valid Senior Capstone registrations | 5 / 0 | **0 / 6** (see Capstone) |
| Full-time under 12 credits, Fall 2026 | 12 | **7**, each documented below |
| Full-time under 12 credits, Spring 2027 | 129 (no registrations in seed) | 32 = 24 with holds + 4 graduating in Fall 2026 + 4 documented below |
| Part-time over 8 credits | 0 | 0 |
| Sections under 5: Fall 2026 / Spring 2027 | 0 / 96 (all empty) | **0** / 17 (16 pending Fall grades, 1 low) |
| Sections over 10 (all terms) | 0 | 0 |
| Teaching-load violations; faculty, room, student time conflicts | 0; 0, 0, 0 | **0; 0, 0, 0** |
| 3-credit sections not 2 × 80 min; 4-credit without lab; instructor outside department | 0; 0; 0 | **0; 0; 0** |
| Attendance ↔ registrations, transcript ↔ graded enrollments, rosters, seat counts | consistent | consistent |
| Grades A / A- / B+ / B / B- / C+ / C / C- / D+ / D / F (%) | 12 / 11.7 / 11.9 / 18.6 / 5.9 / 6.4 / 11.2 / 6 / 4.6 / 6.1 / 5.7 | 14 / 9.6 / 12 / 11.9 / 14.2 / 12.9 / 8.8 / 6.5 / 5.7 / 1.8 / 2.6 |
| Fall 2026 seats used, by level (1000 / 2000 / 3000 / 4000) | 237/240, 164/180, 128/150, 68/100 | 288/310, 183/200, 177/210, 61/80 |
| Spring 2027 seats used, by level | 0 of 960 | 238/320, 145/190, 136/180, 31/80 |

The seed's grade spread includes 5.7% F because its short histories never retake courses. The rebuilt 2.6% F is after retakes (118 repeated courses), and the Stat Department figures read these grades directly.

## Remaining full-time students under 12 credits (documented reasons)

None of these is caused by a missing seat in a course the student can take. Each was checked with the real validator.

**Fall 2026 (7):**
- **4000-level requirement wanted by fewer than 5:** 100052, 100094, 100100, 100178 (BUS445/BUS450, demand 4); 100108 (ENG450/455). A section cannot run under the 5-student minimum.
- **Full required sections:** 100157 (CS460/CS470 at the 10-seat maximum).
- **Standing:** 100133 is a Junior whose remaining options are 4000-level (Senior standing).

**Spring 2027 (32):** 24 have a registration hold, 4 graduate in Fall 2026, and 4 (100032, 100038, 100122, 100139) need 4000-level requirements whose prerequisites are Fall 2026 courses still in progress. The app accepts only transcript prerequisites, so they add these after Fall grades post; those sections are among the 16 pending.

**Not exceptions:** no student with a completed degree was registered.

## Senior Capstone

The rule is unchanged: Senior standing, prerequisites met, every remaining requirement completed or registered no later than the Capstone term, nothing registered after it, and projected credits at least 120. The minimum of 5 and maximum of 10 apply. No grade, credit or prerequisite was adjusted.

**Fall 2026 CS480 (CRN 10902, Carlos Miller, 200003): 6 students**, every one checked through `checkAdd()` and the projected Degree Audit:
100013, 100019, 100031, 100067, 100145, 100175. They are the eighth-semester CS cohort that entered in Fall 2022. Each registered the Capstone with a final 12–13 credit load that completes the program, and none has a later registration. Invalid Capstone registrations: 0.

## Presentation faculty 200001 (`db/assign-presentation-faculty.php`)

Faculty 200001 (Pavel Clarke, Computer Science, specialty Databases) is a primary test and presentation account. The builder left him without Fall 2026 or Spring 2027 sections, so a targeted step after the builder (run by `db/initialize-database.sh` and the rebuilt fixtures) changes only the instructor of two existing sections:
- **Fall 2026:** CS335 Database Systems, CRN 10438 (was 200008, who keeps CS220). It is the only Database course offered in either term.
- **Spring 2027:** CS350 Web Development, CRN 10552 (was 200003, who keeps CS110). No Database course is offered in Spring 2027.

It uses the Admin Reassign Faculty checks: department membership, the full-time limit of 2 sections a term, and meeting conflicts including labs. It never leaves the previous instructor without a section, and it is idempotent. Enrollments, grades, attendance, rooms and times are unchanged (fingerprints identical before and after). The report still shows 0 teaching-load, faculty and room conflicts.

## Representative accounts (consolidated site, port 3086)

| Standing | Student | Notes |
|---|---|---|
| Freshman | 100008 (MATH), 100010 (BUS) | full-time, no hold |
| Sophomore | 100004 (BUS), 100060 (ENG) | full-time |
| Junior | **100001** (CS) | details below |
| Senior in Capstone | 100013 (CS, 105 credits) | Fall 2026 CS480; 100019 also has a hold for testing |

**100001** (CS) is a Junior with 62 earned credits:
- Fall 2026: CS335, ECON330, ENG220, HIST220, MATH360 (15 credits);
- Spring 2027: CS340, CS350, ENG225, HIST225, MATH220 (15 credits);
- no Capstone.

## Tests (latest run)

**Self-contained suites (own databases): 25 pass.** These are the 14 PHP suites, the registration windows browser and API, Section capacity and scheduling browser, dashboard filter restoration, major ordering, Student acceptance, Admin access, Create Section live, Degree Audit major preview, and security.

**Fixture suites, fresh seed (3084): 23 of 23 pass.**

**Same suites, fresh rebuilt data (3085): 22 pass, 1 skipped.**
- The eleven seed-pinned suites now derive their records from the data when Fall 2022 is present, and keep the original constants on the seed. Examples:
  - lab counts;
  - an SQL count of passed courses;
  - open, conflict-free sections chosen by `tests/fixtures/first-term-schedule.cjs`;
  - test-only students created through the Admin route.
- Every assertion is unchanged.
- **Skipped:** `registration-requirements-browser` is seed-only. Its scenario requires the seed's exact Spring composition: student 100072's nine credits, both HIST110 sections in conflict, and no addable section matching an unmet requirement. Constructing that on the rebuilt data would fabricate records for the test, so it prints SKIP there and still runs on the seed.

**Consolidated site (3086/3087):**
- Class-site Draft/Published export: 123 checks.
- Attendance window: 54 checks.
- Capstone eligibility: 44 checks.
- Cross-portal checks: 95 checks for 100001, 100013, 100019, 100008, 100004 and 100060.
- `academic-data-report.php`: the figures above.
- Logins for all four portals pass on both ports.

## Reproduce

```sh
# Documented initialization (replaces campus_connect): schema, seed, Degree Audit migrations, builder
MYSQL="mysql -u root -p" DB_HOST=localhost DB_SOCKET=... DB_USER=root DB_PASSWORD=... bash db/initialize-database.sh --yes
# Disposable fixture with the rebuilt data
CAMPUS_ACADEMIC_DATA=rebuilt bash tests/statdept-demo.sh PORT --local-demo
DB_SOCKET=$(cat ../integration-PORT.socket) php tests/academic-data-report.php
PORTAL_BASE=http://127.0.0.1:PORT DB_SOCKET=... DEMO_PASSWORD=... node tests/academic-data-portals.cjs 100001 100013 100008 ...
```

`db/build-academic-records.php` refuses any database that is not a disposable fixture from the same checkout unless it is given `--approved-database` (the init script and the opt-in launcher pass it for databases they just created). Use `--dry-run` to preview with a rollback, and `--log` to list every offering change.
