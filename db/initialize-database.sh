#!/usr/bin/env bash
# Creates a complete Campus Connect database from the repository, in the documented order:
#   1. db/Database_schema.sql             tables, keys and triggers
#   2. db/Project_data.sql                accounts, catalog, departments, sections and base records
#   3. Degree Audit migrations            General Education, credit targets, Diversity/Proficiency, electives, rules
#   4. db/build-academic-records.php      four-year undergraduate histories, Fall 2026 / Spring 2027 offerings
#                                         and registrations (deterministic; see docs/academic-data-validation.md)
#   5. db/assign-presentation-faculty.php Fall 2026 / Spring 2027 sections for presentation faculty 200001
#
# It REPLACES the campus_connect database. Use it only for a new local or test database.
#   MYSQL="mysql -u root -p" DB_HOST=localhost DB_SOCKET=/tmp/mysql.sock DB_USER=root DB_PASSWORD=... bash db/initialize-database.sh --yes
# MYSQL is the client command used for steps 1-3; DB_* are what the PHP builder (api/db.php) connects with.
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ ${1:-} != --yes ]]; then
    printf 'This replaces the campus_connect database. Re-run with --yes to continue.\n' >&2
    exit 2
fi
mysql_cmd=${MYSQL:-mysql}
$mysql_cmd < db/Database_schema.sql
$mysql_cmd campus_connect < db/Project_data.sql
for migration in 2026-11-11-add-general-education 2026-11-12-add-degree-credit-requirements \
    2026-11-12-add-diversity-and-proficiency 2026-11-12-add-elective-rules 2026-11-17-degree-audit-rules; do
    $mysql_cmd campus_connect < "database/migrations/$migration.sql" > /dev/null
done
php db/build-academic-records.php --apply --approved-database
php db/assign-presentation-faculty.php --apply --approved-database
printf 'campus_connect is ready. Validate with: DB_SOCKET=... php tests/academic-data-report.php\n'
