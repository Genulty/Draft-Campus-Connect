# Deploying the integrated release to AWS Lightsail (code and academic data)

This release changes both the application and the hosted academic data. Updating the code alone is **not**
enough: the class site must also receive the rebuilt four-year academic records, realistic Fall 2026 /
Spring 2027 schedules, the Senior Capstone cohort and the Faculty 200001 teaching assignments.

Follow the steps in order. Every database step below either works on a copy or runs inside a single
transaction, and nothing is changed before a verified backup exists.

> **Never run** `deploy/reset-db.sh`, `db/initialize-database.sh` or `mysql < db/Database_schema.sql` on the
> hosted server for this release. All three drop the `campus_connect` database and would erase changes your
> teammates made on the hosted site.

## 0. Merge order (GitHub)

| Order | Pull request | Branch | What it brings |
|---|---|---|---|
| 1 | Stat class-site export, attendance-window test, shared docs | `verify/postmerge-85eee40` | Draft-stored Stat reports still export on the class site |
| 2 | One read-only Stat Department role | `fix/stat-uniform-access` | Stacked on 1: after 1 merges, change its base to `main` (GitHub may do this automatically) |
| 3 | Senior Capstone eligibility and synthetic academic records | `fix/capstone-eligibility` | Application rules plus the data builder and the Faculty 200001 step used below |
| 4 | Master Schedule dependent filters | `fix/master-schedule-filters` | Independent of 2 and 3 |

None of the four changes the same files as another (2 builds on 1). After merging all four, deploy `main`.

## 1. Before you start

**Server requirement:** `api/mail.php` loads PHPMailer from `vendor/phpmailer/` (`Exception.php`, `PHPMailer.php`,
`SMTP.php`). That folder is not in the repository. It must already be present in the server checkout, or every
`/api/` request fails. Check with `ls ~/draft-campus-connect/vendor/phpmailer/src/` before updating the code.
The data scripts below do not need it.

1. Agree on a short maintenance window (about 15 minutes) and one person who runs the steps.
2. In the Lightsail console, open the instance → **Snapshots** → **Create instance snapshot**. This is the
   full rollback point for the server, code and database together.
3. Connect with **SSH** and check the tools the data steps need:
   ```bash
   php -v || sudo apt-get install -y php-cli
   mysqldump --version
   cd ~/draft-campus-connect && git rev-parse --short HEAD   # write this down: the revision currently deployed
   FPM="php$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')-fpm"; echo $FPM   # e.g. php8.3-fpm (php8.1-fpm on Ubuntu 22.04)
   ```
   Run all later steps in the same SSH session, so `$FPM` and `$STAMP` stay set.

## 2. Back up the hosted database

```bash
sudo mkdir -p /var/backups/campus-connect
STAMP=$(date +%Y%m%d-%H%M)
sudo sh -c "mysqldump --single-transaction --routines --triggers --events --set-gtid-purged=OFF campus_connect | gzip > /var/backups/campus-connect/campus_connect-$STAMP.sql.gz"
sudo gunzip -t /var/backups/campus-connect/campus_connect-$STAMP.sql.gz && echo "backup OK"
ls -lh /var/backups/campus-connect/
```

Download a copy off the server as well (for example with the Lightsail browser SSH window's download option
or `scp`). Keep it until the release has been accepted.

## 3. Rehearse on a copy (the live site is untouched)

### 3a. Get the new code next to the running site

```bash
cd ~/draft-campus-connect
git fetch origin
git worktree add ~/campus-release origin/main
cd ~/campus-release && git log --oneline -1
```

### 3b. Load the backup into a staging database

```bash
sudo mysql -e "DROP DATABASE IF EXISTS campus_connect_staging; CREATE DATABASE campus_connect_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c /var/backups/campus-connect/campus_connect-$STAMP.sql.gz | sudo mysql campus_connect_staging
sudo tee /root/campus-staging-config.php > /dev/null <<'PHP'
<?php
// Rehearsal only: MySQL root over the local socket, staging database.
return ['host' => 'localhost', 'socket' => '/var/run/mysqld/mysqld.sock', 'user' => 'root', 'password' => '',
        'database' => 'campus_connect_staging', 'fictional_demo_data' => true];
PHP
```

### 3c. Add the Degree Audit tables if the hosted database does not have them yet

The builder uses the Degree Audit rules. Check what exists:

```bash
sudo mysql campus_connect_staging -e "SHOW TABLES LIKE 'Gen_Ed%'; SHOW TABLES LIKE 'Degree_Audit%'; SELECT COUNT(*) AS rule_rows FROM Degree_Audit_Elective_Rule;"
```

* If the tables are missing, apply these in order (they create their tables with `IF NOT EXISTS`):
  ```bash
  cd ~/campus-release
  for m in 2026-11-11-add-general-education 2026-11-12-add-degree-credit-requirements \
           2026-11-12-add-diversity-and-proficiency 2026-11-12-add-elective-rules; do
    sudo mysql campus_connect_staging < database/migrations/$m.sql
  done
  ```
* Apply `database/migrations/2026-11-17-degree-audit-rules.sql` **only if `Degree_Audit_Elective_Rule` is
  empty or missing**. It uses plain `INSERT`s and fails on a second run.
* Optional, and safe to repeat: `database/migrations/2026-11-28-statdept-analytics-structure.sql` (Stat
  report log tables; the class site works without them).

Write down which migrations you applied. Step 4 repeats exactly the same ones on the live database.

### 3d. Check the builder's inputs against the repository seed

The builder is deterministic: it reproduces the tested dataset (Capstone cohort, Faculty 200001, History staffing,
every transcript and registration) **only when the records it reads are the same as the repository seed**. Every
extra undergraduate draws from the same random sequence, so a single added student changes every later grade,
standing, seat and section, and the Capstone cohort can fall below the 5-student minimum. Check first (read-only):

```bash
cd ~/campus-release
sudo CAMPUS_CONFIG=/root/campus-staging-config.php php db/verify-academic-data.php --inputs
```

The check lists every difference by table and key, for example
`Student matches the repository seed — 5 extra (107902, 108480, 120176, 122988, 186183)`.

* **Undergraduates added on the hosted site** (Student, Undergraduate_Student, Student_Major rows that are extra):
  keep them out of the rebuild with `--keep-students=ID,...`. Run the check again with the same list. It should
  print `Inputs match the repository seed`.
* **Any other difference** (changed courses, sections, holds, majors, graduate records): do not continue. Report
  the listed rows so the team can decide whether they are legitimate changes. The rebuild would otherwise produce
  a dataset that was never tested.

### 3e. Rebuild the academic records on the copy

Use the kept list from 3d (here the five students added on the hosted site):

```bash
KEEP=107902,108480,120176,122988,186183
sudo CAMPUS_CONFIG=/root/campus-staging-config.php php -d memory_limit=512M db/build-academic-records.php --apply --approved-database --keep-students=$KEEP --dry-run
sudo CAMPUS_CONFIG=/root/campus-staging-config.php php -d memory_limit=512M db/build-academic-records.php --apply --approved-database --keep-students=$KEEP
sudo CAMPUS_CONFIG=/root/campus-staging-config.php php db/assign-presentation-faculty.php --apply --approved-database
sudo CAMPUS_CONFIG=/root/campus-staging-config.php php db/verify-academic-data.php --keep-students=$KEEP
```

* The dry run changes nothing. It must print `"capstone":6`.
* The builder runs in one transaction. On any error it rolls back and prints `Rolled back: ...`.
* Expected summary: `"rebuilt":180,"history":3216,"fall":750,"spring":550,"capstone":6`, followed by
  `kept_registrations`, which lists any Fall 2026 / Spring 2027 registration of a kept student that could not be
  re-added (for example a section that is now full). Kept students keep their accounts, logins, programs and holds.
  Their own registrations are re-added through the normal registration rules using seats nobody else needed, and
  their standing follows their own transcript.
* The Faculty 200001 step prints `FA26 CS335 CRN 10438: now taught by Pavel Clarke (was 200008)` and the Spring
  2027 CS350 line. If moving a section would leave its instructor with no section, it swaps instead with a
  section 200001 already teaches, but only when department, load and meeting-time checks pass both ways.
* `db/verify-academic-data.php` is read-only. It must end with `All checks passed and the academic tables match
  the tested build.` and exit with code 0. It checks:
  * section sizes;
  * teaching loads;
  * faculty, room and student conflicts;
  * the Senior Capstone;
  * Faculty 200001;
  * History staffing;
  * standing against earned credits;
  * stored class counts;
  * every foreign key;
  * then compares 14 academic tables with the tested build.

  `tests/academic-data-report.php` intentionally runs only against disposable test fixtures; use this script on servers.

### 3f. Review what the rebuild replaces

The rebuild **keeps** every:
* account, login and password;
* department, course, catalog and program row;
* declared major and minor;
* hold;
* graduate student record;
* campus mail and password-reset record;
* Stat Department record.

It **replaces**, for undergraduates only:
* transcripts (`Student_History`);
* registrations (`Enrollment`);
* Fall 2026 attendance (`Attendance`, generated up to 2026-10-02);
* the historical Fall 2022–Spring 2024 terms and their sections;
* derived standing and credit fields.

It also resizes Fall 2026 / Spring 2027 offerings to demand, using the Admin Create Section rules. Undergraduates named in `--keep-students` are not rebuilt (see 3d).

List the hosted records that would be replaced, and decide with the team which ones were legitimate:

```sql
-- Registrations on the live site that the rebuilt copy no longer has (Fall 2026 / Spring 2027).
SELECT p.student_ID, p.CRN, cs.course_ID, cs.semester_ID
FROM campus_connect.Enrollment p
JOIN campus_connect.Course_Section cs ON cs.CRN = p.CRN
LEFT JOIN campus_connect_staging.Enrollment n ON n.student_ID = p.student_ID AND n.CRN = p.CRN
WHERE n.CRN IS NULL AND cs.semester_ID IN ('FA26', 'SP27') ORDER BY p.student_ID;

-- Attendance taken on the live site after the generated period (2026-10-02).
SELECT student_ID, CRN, attendance_Date, attendance_Status FROM campus_connect.Attendance
WHERE attendance_Date > '2026-10-02' ORDER BY attendance_Date;

-- Undergraduates added on the live site (the repository seed's student IDs end at 100240).
SELECT student_ID, student_Year FROM campus_connect.Student WHERE student_Type = 'Undergraduate' AND student_ID > 100240;
```

Attendance from step 3f that should be kept can be carried over after the rebuild. It is kept only where the
student is still registered in that section:

```sql
INSERT IGNORE INTO campus_connect_staging.Attendance (student_ID, CRN, attendance_Date, attendance_Status)
SELECT a.student_ID, a.CRN, a.attendance_Date, a.attendance_Status
FROM campus_connect.Attendance a
JOIN campus_connect_staging.Enrollment e ON e.student_ID = a.student_ID AND e.CRN = a.CRN
WHERE a.attendance_Date > '2026-10-02';
```

If the rehearsal fails or the numbers look wrong, stop here. The live site has not been changed; drop the copy
with `sudo mysql -e "DROP DATABASE campus_connect_staging"` and report the output.

## 4. Deploy (maintenance window)

```bash
# 1. Pause the site so nothing writes during the update.
sudo systemctl stop $FPM

# 2. Fresh backup taken while the site is paused (this is the rollback point for the data).
STAMP=$(date +%Y%m%d-%H%M)
sudo sh -c "mysqldump --single-transaction --routines --triggers --events --set-gtid-purged=OFF campus_connect | gzip > /var/backups/campus-connect/campus_connect-$STAMP-predeploy.sql.gz"
sudo gunzip -t /var/backups/campus-connect/campus_connect-$STAMP-predeploy.sql.gz && echo "backup OK"

# 3. Update the code.
cd ~/draft-campus-connect && git pull origin main && git log --oneline -1

# 4. Repeat exactly the migrations you applied in 3c, now against campus_connect, for example:
#    sudo mysql campus_connect < database/migrations/2026-11-11-add-general-education.sql

# 5. Check the inputs, rebuild with the same kept list as the rehearsal, assign Faculty 200001
#    (the server config file is used automatically). Stop if the input check reports anything new.
KEEP=107902,108480,120176,122988,186183
sudo php db/verify-academic-data.php --inputs --keep-students=$KEEP
sudo php -d memory_limit=512M db/build-academic-records.php --apply --approved-database --keep-students=$KEEP
sudo php db/assign-presentation-faculty.php --apply --approved-database

# 6. Only if the team decided in 3f to keep later attendance: load the predeploy backup as
#    campus_connect_previous and carry the rows over (kept only where the registration still exists).
#    sudo mysql -e "CREATE DATABASE campus_connect_previous"
#    gunzip -c /var/backups/campus-connect/campus_connect-$STAMP-predeploy.sql.gz | sudo mysql campus_connect_previous
#    sudo mysql -e "INSERT IGNORE INTO campus_connect.Attendance (student_ID, CRN, attendance_Date, attendance_Status)
#      SELECT a.student_ID, a.CRN, a.attendance_Date, a.attendance_Status FROM campus_connect_previous.Attendance a
#      JOIN campus_connect.Enrollment e ON e.student_ID = a.student_ID AND e.CRN = a.CRN WHERE a.attendance_Date > '2026-10-02'"

# 7. Validate (must end "All checks passed ..."), then re-run the setup script (keeps the MySQL password
#    and the class-site setting) and reopen.
sudo php db/verify-academic-data.php --keep-students=$KEEP
sudo mysql -t campus_connect < ~/verify-release.sql
sudo bash deploy/lightsail-setup.sh
sudo systemctl start $FPM
```

The setup script keeps `'fictional_demo_data' => true` in `/etc/campus-connect/config.php`. Keep that setting:
the class site holds only fictional students, and the Stat pages show every figure in full because of it.

### Smoke test after deployment

* **Student:** sign in as a Senior in the Capstone (for example 100013) and check Overview, Transcript, Degree Audit and Register. Then sign in as 100001 (Junior, 15 credits each term).
* **Faculty 200001:** My teaching shows Fall 2026 CS335 and Spring 2027 CS350, each with roster, attendance and grade entry. Attendance opens only during class time, and Fall grading opens on the semester's grading start date.
* **Faculty 200003:** teaches Fall 2026 CS480 Senior Capstone with 6 students.
* **Admin:** a Read-Only Admin is refused on any change; a Read-Write Admin can open Create Section and Reassign Faculty.
* **Stat Department:**
  * both Stat accounts see the same pages, filters and CSV downloads;
  * there is no report management;
  * all 10 departments appear with no "Withheld" values.
* **Master Schedule** (Student, Faculty, Admin and the public page): choosing a department limits the Course and Faculty lists to that department. Clear filters keeps the semester.

## 4a. Production sequence for this release (approved corrections included)

The team's approved data decisions are applied by `db/apply-approved-corrections.php`. The script:
* requires `--database=NAME` matching the configured database;
* requires `--admin=ID`, the approving Read-Write admin;
* runs inside one transaction;
* is a dry run unless `--apply` is given;
* records every change in `Audit_Log`;
* is safe to repeat.

The changes it makes:
* **`--corrections`** (before the rebuild):
  * removes section CRN 10625 and graduate course CS600, only while nothing refers to them;
  * restores student 100001's major declaration date to 2024-08-15.
* **`--registrations`** (after the rebuild): registers the four registration exceptions of kept students in the approved sections (HIST110 10931, CS110 10551, MATH110 10555), or in another open, degree-applicable 1000-level section if one fails. Each one goes through `checkAdd()`.

Rehearse on the validated staging copy first, using the config file that points at it. Nothing in it is regenerated:

```bash
cd ~/campus-release            # checkout with this release
KEEP=107902,108480,120176,122988,186183; ADMIN=300001; CFG=/root/campus-staging-v2-config.php; DB=campus_connect_staging_v2
for step in corrections registrations; do
  sudo CAMPUS_CONFIG=$CFG php db/apply-approved-corrections.php --database=$DB --admin=$ADMIN --$step
  sudo CAMPUS_CONFIG=$CFG php db/apply-approved-corrections.php --database=$DB --admin=$ADMIN --$step --apply
done
sudo CAMPUS_CONFIG=$CFG php db/verify-academic-data.php --keep-students=$KEEP; echo "exit=$?"
```

Then production, in one SSH session, during a short maintenance window. Run each command and read its output before running the next:

```bash
FPM="php$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')-fpm"
STAMP=$(date +%Y%m%d-%H%M); KEEP=107902,108480,120176,122988,186183; ADMIN=300001
cd ~/draft-campus-connect && git rev-parse --short HEAD          # write down: the rollback revision
ls vendor/phpmailer/src/                                          # must list Exception.php, PHPMailer.php, SMTP.php

sudo systemctl stop $FPM                                          # 1. pause writes
sudo mkdir -p /var/backups/campus-connect                         # 2. fresh backup, verified
sudo sh -c "mysqldump --single-transaction --routines --triggers --events --set-gtid-purged=OFF campus_connect | gzip > /var/backups/campus-connect/campus_connect-$STAMP-predeploy.sql.gz"
sudo gunzip -t /var/backups/campus-connect/campus_connect-$STAMP-predeploy.sql.gz && echo "backup OK"

git fetch origin && git checkout main && git pull --ff-only origin main && git log --oneline -1   # 3. code

sudo php db/apply-approved-corrections.php --database=campus_connect --admin=$ADMIN --corrections            # 4. dry run
sudo php db/apply-approved-corrections.php --database=campus_connect --admin=$ADMIN --corrections --apply
sudo php db/verify-academic-data.php --inputs --keep-students=$KEEP     # 5. must print "Inputs match the repository seed"

sudo php -d memory_limit=512M db/build-academic-records.php --apply --approved-database --keep-students=$KEEP --dry-run   # 6. "capstone":6
sudo php -d memory_limit=512M db/build-academic-records.php --apply --approved-database --keep-students=$KEEP
sudo php db/assign-presentation-faculty.php --apply --approved-database                                    # 7.

sudo php db/apply-approved-corrections.php --database=campus_connect --admin=$ADMIN --registrations          # 8. dry run
sudo php db/apply-approved-corrections.php --database=campus_connect --admin=$ADMIN --registrations --apply

sudo php db/verify-academic-data.php --keep-students=$KEEP; echo "exit=$?"   # 9. "All checks passed ...", exit=0
sudo bash deploy/lightsail-setup.sh && sudo systemctl start $FPM             # 10. reopen
```

Stop at the first step whose output differs from what is described here. Restore with section 5 if anything was
already applied. Steps 4, 6 and 8 each commit in one transaction, so a failure inside any of them changes nothing.

## 5. Rollback

Code and data (keeps the server as it is; about 5 minutes):

```bash
sudo systemctl stop $FPM
sudo mysql -e "DROP DATABASE campus_connect; CREATE DATABASE campus_connect CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c /var/backups/campus-connect/campus_connect-<STAMP>-predeploy.sql.gz | sudo mysql campus_connect
cd ~/draft-campus-connect && git checkout <revision written down in step 1>
sudo bash deploy/lightsail-setup.sh
sudo systemctl start $FPM
```

The website's MySQL user keeps its permissions, because they are granted on the database name. If anything
else on the server is wrong, restore the instance snapshot from step 1 in the Lightsail console. After a
rollback, `git checkout main` returns the clone to the branch before the next attempt.

## 6. Clean up after acceptance

```bash
sudo mysql -e "DROP DATABASE IF EXISTS campus_connect_staging; DROP DATABASE IF EXISTS campus_connect_previous;"
sudo rm -f /root/campus-staging-config.php
cd ~/draft-campus-connect && git worktree remove ~/campus-release
```

Keep the backups in `/var/backups/campus-connect/` (and the off-server copy) until the team agrees they are no
longer needed.

## Validation queries

Run against the rebuilt database. Expected values below are for hosted data that still matched the repository
seed. Other values are not necessarily wrong; compare them with the builder's printed summary and step 3f.

```sql
SELECT 'Historical terms present (FA22)' AS check_name, COUNT(*) AS value FROM Semester WHERE semester_ID = 'FA22'
UNION ALL SELECT 'Undergraduate standing: Freshman', COUNT(*) FROM Student WHERE student_Type = 'Undergraduate' AND student_Year = 'Freshman'
UNION ALL SELECT 'Undergraduate standing: Sophomore', COUNT(*) FROM Student WHERE student_Type = 'Undergraduate' AND student_Year = 'Sophomore'
UNION ALL SELECT 'Undergraduate standing: Junior', COUNT(*) FROM Student WHERE student_Type = 'Undergraduate' AND student_Year = 'Junior'
UNION ALL SELECT 'Undergraduate standing: Senior', COUNT(*) FROM Student WHERE student_Type = 'Undergraduate' AND student_Year = 'Senior'
UNION ALL SELECT 'Transcript rows (Student_History)', COUNT(*) FROM Student_History
UNION ALL SELECT 'Fall 2026 registrations', COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = 'FA26'
UNION ALL SELECT 'Spring 2027 registrations', COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.semester_ID = 'SP27'
UNION ALL SELECT 'Senior Capstone (CS480) students', COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN = e.CRN WHERE cs.course_ID = 'CS480'
UNION ALL SELECT 'Faculty 200001 sections in FA26 + SP27', COUNT(*) FROM Course_Section WHERE faculty_ID = 200001 AND semester_ID IN ('FA26', 'SP27')
UNION ALL SELECT 'FA26/SP27 sections over 10 students', COUNT(*) FROM Course_Section cs WHERE cs.semester_ID IN ('FA26', 'SP27') AND (SELECT COUNT(*) FROM Enrollment e WHERE e.CRN = cs.CRN) > 10
UNION ALL SELECT 'Faculty over the teaching load (FA26/SP27)', COUNT(*) FROM (SELECT cs.faculty_ID FROM Course_Section cs JOIN Faculty f ON f.faculty_ID = cs.faculty_ID WHERE cs.semester_ID IN ('FA26', 'SP27') GROUP BY cs.faculty_ID, cs.semester_ID, f.faculty_Type HAVING COUNT(*) > IF(f.faculty_Type = 'Full-time', 2, 1)) x
UNION ALL SELECT 'Stored Fall 2026 class counts out of step', COUNT(*) FROM Full_Time_Faculty f WHERE f.no_Of_Classes <> (SELECT COUNT(*) FROM Course_Section cs WHERE cs.faculty_ID = f.faculty_ID AND cs.semester_ID = 'FA26');
```

| Check | Expected |
|---|---|
| Historical terms present (FA22) | 1 |
| Freshman / Sophomore / Junior / Senior | 59 / 45 / 33 / 43 |
| Transcript rows | 3216 |
| Fall 2026 / Spring 2027 registrations | 750 / 550 |
| Senior Capstone (CS480) students | 6 |
| Faculty 200001 sections in FA26 + SP27 | 2 |
| Sections over 10, faculty over load, class counts out of step | 0, 0, 0 |

Students kept with `--keep-students` are counted on top of these values. For example, five kept Freshmen with no
transcript make the Freshman count 64. Registrations of kept students that were re-added add to the Fall/Spring
totals. `db/verify-academic-data.php` excludes them when it compares with the tested build.

`db/validate.sql` (the existing SRS rule checks) can be run as well:
`sudo mysql -t campus_connect < db/validate.sql`.
