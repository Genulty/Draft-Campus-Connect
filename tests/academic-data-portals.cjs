// Cross-portal consistency of rebuilt academic data, through the real HTTP API of a local fixture.
//   PORTAL_BASE=http://127.0.0.1:PORT DB_SOCKET=... DEMO_PASSWORD=... node tests/academic-data-portals.cjs [studentIds...]
// Read-only apart from login sessions and Stat report audit rows on that disposable fixture.
const { request } = require('playwright');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const base = process.env.PORTAL_BASE;
assert.match(base || '', /^http:\/\/(127\.0\.0\.1|localhost):\d+$/);
const sql = q => execFileSync('mysql', ['--no-defaults', '--socket=' + process.env.DB_SOCKET, '-uroot', '-NBr', 'campus_connect', '-e', q], { encoding: 'utf8' }).trim();
const n = q => Number(sql(q));
let checks = 0;
const eq = (a, b, m) => { assert.deepEqual(a, b, m); checks++; };
const login = async (id, role) => { const c = await request.newContext({ baseURL: base }); eq((await c.post('/api/login', { data: { email: String(id), role, password: process.env.DEMO_PASSWORD } })).status(), 200, `login ${role} ${id}`); return c; };
const view = async (c, v) => { const r = await c.get('/api/views/' + v); eq(r.status(), 200, v); return r.json(); };
const table = (page, title) => page.blocks.find(b => b.type === 'table' && (b.title === title || b.title.startsWith(title)));
(async () => {
  const ids = process.argv.slice(2).map(Number);
  for (const id of ids) {
    const s = await login(id, 'Student');
    const year = sql(`SELECT student_Year FROM Student WHERE student_ID=${id}`);
    const credits = n(`SELECT COALESCE((SELECT credits_Earned FROM Full_Time_Undergraduate WHERE student_ID=${id}),(SELECT credits_Earned FROM Part_Time_Undergraduate WHERE student_ID=${id}))`);
    const termCount = t => n(`SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN=e.CRN WHERE e.student_ID=${id} AND cs.semester_ID='${t}'`);
    const sched = await view(s, 'schedule');
    eq(table(sched, 'Fall 2026').rows.length, termCount('FA26'), `${id} schedule Fall 2026`);
    eq((table(sched, 'Spring 2027')?.rows.length) ?? 0, termCount('SP27'), `${id} schedule Spring 2027`);
    const transcript = await view(s, 'transcript');
    eq(table(transcript, 'Completed courses')?.rows.length ?? 0, n(`SELECT COUNT(*) FROM Student_History WHERE student_ID=${id}`), `${id} transcript rows`);
    const audit = (await view(s, 'degree-audit')).blocks.find(b => b.type === 'degree-audit').audit;
    eq(audit.profile.year, year, `${id} audit standing = stored standing`);
    eq(audit.credits.earned_provisional, credits, `${id} audit earned credits = stored credits_Earned`);
    eq(audit.review.length, 0, `${id} audit has no review items`);
    const reg = await view(s, 'register?semester=SP27');
    eq(table(reg, 'My Spring 2027 registration').rows.length, termCount('SP27'), `${id} Register Spring 2027`);
    await s.dispose();
  }
  // Faculty roster and attendance: the Senior Capstone section when one runs, otherwise the largest Fall 2026 section.
  const cap = sql(`SELECT CONCAT(cs.CRN,' ',cs.faculty_ID,' ',cs.course_ID) FROM Course_Section cs LEFT JOIN Enrollment e ON e.CRN=cs.CRN
    WHERE cs.semester_ID='FA26' GROUP BY cs.CRN, cs.faculty_ID, cs.course_ID ORDER BY cs.course_ID='CS480' DESC, COUNT(e.student_ID) DESC, cs.CRN LIMIT 1`).split(' ');
  const [crn, fid, code] = [Number(cap[0]), Number(cap[1]), cap[2]];
  const f = await login(fid, 'Faculty');
  const teaching = await view(f, 'teaching?semester=FA26');
  const roster = teaching.blocks.find(b => b.title === `Roster: ${code} (CRN ${crn})`);
  const rosterIds = roster.rows.map(r => r[roster.columns.indexOf('Student ID')]).sort();
  eq(rosterIds, sql(`SELECT student_ID FROM Enrollment WHERE CRN=${crn} ORDER BY student_ID`).split('\n').map(Number).sort(), `${code} roster = enrollments`);
  const att = teaching.blocks.find(b => b.title === `Take attendance: ${code} (CRN ${crn})`);
  eq(att.rows.length, rosterIds.length, `${code} attendance panel lists the roster`);
  eq(n(`SELECT COUNT(DISTINCT student_ID) FROM Attendance WHERE CRN=${crn}`), rosterIds.length, `${code} attendance records exist for every student`);
  const master = await view(f, 'master-schedule?semester=FA26');
  eq(table(master, 'Course sections').rows.length, n("SELECT COUNT(*) FROM Course_Section WHERE semester_ID='FA26'"), 'Master Schedule lists every Fall 2026 section');
  await f.dispose();
  // Admin student record.
  const admin = await login(300001, 'Admin');
  for (const id of ids) {
    const text = JSON.stringify(await view(admin, `account?student=${id}`));
    assert.ok(text.includes(sql(`SELECT student_Year FROM Student WHERE student_ID=${id}`)), `${id} Admin record shows standing`); checks++;
  }
  await admin.dispose();
  // Stat Department figures come straight from the data.
  const stat = await (async () => { const c = await request.newContext({ baseURL: process.env.STAT_BASE || base }); eq((await c.post('/api/login', { data: { email: '400092', role: 'StatDept', password: process.env.DEMO_PASSWORD } })).status(), 200, 'login StatDept'); return c; })();
  const courses = await view(stat, 'course-analytics?semester=FA26');
  const occupied = courses.blocks.find(b => b.type === 'stats').items.find(i => i.label === 'Occupied seats').value;
  eq(occupied, n("SELECT COUNT(*) FROM Enrollment e JOIN Course_Section cs ON cs.CRN=e.CRN WHERE cs.semester_ID='FA26'"), 'Stat occupied seats = Fall 2026 enrollments');
  await stat.dispose();
  console.log(`PASS ${checks} cross-portal checks for ${ids.length} students: schedules, transcripts, audit standing/credits, Register, roster and attendance, Master Schedule, Admin record, Stat figures.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
