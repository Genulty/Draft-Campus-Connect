// Master Schedule dependent filters on a running local server (read-only apart from sign-ins):
// Course and Faculty choices follow the selected semester and department, invalid choices reset,
// valid ones are kept, and Clear filters keeps the semester. Expected values come from SQL on the
// same database, never from hard-coded lists. Student, Faculty, Admin and the public schedule.
// Usage: DB_SOCKET=<socket> DEMO_PASSWORD=<public seed password> SCHEDULE_BASE=http://127.0.0.1:PORT \
//        node tests/master-schedule-dependent-filters.cjs
const { request, chromium } = require('playwright');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const base = process.env.SCHEDULE_BASE || '';
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):\d+$/, 'SCHEDULE_BASE must be a loopback server');
const sql = q => execFileSync('mysql', ['--no-defaults', '--socket=' + process.env.DB_SOCKET, '-uroot', '-NBr', 'campus_connect', '-e', q], { encoding: 'utf8' }).trim();
const list = q => sql(q).split('\n').filter(Boolean);
let checks = 0;
const eq = (a, b, m) => { assert.deepEqual(a, b, m); checks++; };
const expectedCourses = (sem, dept) => list(`SELECT DISTINCT cs.course_ID FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
  WHERE cs.semester_ID = '${sem}' ${dept ? `AND c.dept_ID = '${dept}'` : ''} ORDER BY cs.course_ID`);
const expectedFaculty = (sem, dept) => list(`SELECT DISTINCT cs.faculty_ID FROM Course_Section cs JOIN Course c ON c.course_ID = cs.course_ID
  WHERE cs.faculty_ID IS NOT NULL AND cs.semester_ID = '${sem}' ${dept ? `AND c.dept_ID = '${dept}'` : ''}`).sort();
const filtersOf = page => Object.fromEntries((page.blocks.find(b => b.type === 'filters')?.filters || []).map(f => [f.name, f]));
const optionValues = f => f.options.map(o => o[0]).filter(v => v !== '');

(async () => {
  const semesters = list("SELECT semester_ID FROM Semester WHERE semester_ID IN ('FA26','SP27','SP26') ORDER BY start_Date");
  const depts = list('SELECT dept_ID FROM Department ORDER BY dept_ID');
  const clients = [['public', await request.newContext({ baseURL: base }), q => `/api/master-schedule?${q}`]];
  for (const [id, role] of [[100001, 'Student'], [200001, 'Faculty'], [300001, 'Admin']]) {
    const c = await request.newContext({ baseURL: base });
    eq((await c.post('/api/login', { data: { email: String(id), role, password: process.env.DEMO_PASSWORD } })).status(), 200, `${role} signs in`);
    clients.push([role, c, q => `/api/views/master-schedule?${q}`]);
  }
  const get = async (c, url, q) => { const r = await c.get(url(new URLSearchParams(q))); eq(r.status(), 200, url(new URLSearchParams(q))); return filtersOf(await r.json()); };

  for (const [who, c, url] of clients) {
    for (const sem of semesters) for (const dept of ['', ...depts]) {
      const f = await get(c, url, { semester: sem, dept });
      eq(f.semester.value, sem, `${who} ${sem} ${dept}: semester kept`);
      eq(optionValues(f.course), expectedCourses(sem, dept), `${who} ${sem} ${dept || 'all'}: course options`);
      eq(optionValues(f.faculty).sort(), expectedFaculty(sem, dept), `${who} ${sem} ${dept || 'all'}: faculty options`);
      eq(f.course.options[0], ['', 'All courses'], `${who}: All courses first`);
      eq(f.faculty.options[0], ['', 'All faculty'], `${who}: All faculty first`);
    }
    // Reset invalid choices, keep valid ones, across department and semester changes.
    const sem = 'FA26';
    const [dA, dB] = depts.filter(d => expectedCourses(sem, d).length).slice(0, 2);
    const course = expectedCourses(sem, dA)[0], faculty = expectedFaculty(sem, dA).find(f => !expectedFaculty(sem, dB).includes(f));
    let f = await get(c, url, { semester: sem, dept: dA, course, faculty });
    eq([f.course.value, f.faculty.value], [course, faculty], `${who}: valid course and faculty kept in ${dA}`);
    f = await get(c, url, { semester: sem, dept: '', course, faculty });
    eq([f.course.value, f.faculty.value], [course, faculty], `${who}: valid choices kept with All departments`);
    f = await get(c, url, { semester: sem, dept: dB, course, faculty });
    eq([f.course.value, f.faculty.value], ['', ''], `${who}: ${dA} course and faculty reset when ${dB} is selected`);
    const notInSpring = expectedCourses(sem, '').find(x => !expectedCourses('SP27', '').includes(x));
    if (notInSpring) {
      f = await get(c, url, { semester: 'SP27', dept: '', course: notInSpring });
      eq(f.course.value, '', `${who}: ${notInSpring} (not offered in Spring 2027) reset on semester change`);
    }
  }

  // Browser: the real Admin page reacts to department, semester and Clear filters with server-provided options.
  const browser = await chromium.launch(); const page = await browser.newPage();
  const errors = []; page.on('pageerror', e => errors.push(String(e)));
  await page.request.post(base + '/api/login', { data: { email: '300001', role: 'Admin', password: process.env.DEMO_PASSWORD } });
  await page.goto(base + '/#master-schedule?semester=FA26'); await page.reload();
  const select = n => page.locator(`.filters select[name="${n}"]`);
  const options = async n => (await select(n).locator('option').evaluateAll(os => os.map(o => o.value))).filter(Boolean);
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(250); };
  await select('course').waitFor(); await settle();
  eq(await options('course'), expectedCourses('FA26', ''), 'Browser: all FA26 courses with All departments');
  const [dA, dB] = depts.filter(d => expectedCourses('FA26', d).length).slice(0, 2);
  await select('dept').selectOption(dA); await settle();
  eq(await options('course'), expectedCourses('FA26', dA), `Browser: only ${dA} courses`);
  eq((await options('faculty')).sort(), expectedFaculty('FA26', dA), `Browser: only ${dA} faculty`);
  const course = expectedCourses('FA26', dA)[0];
  await select('course').selectOption(course); await settle();
  eq(await select('course').inputValue(), course, 'Browser: course selected');
  await select('dept').selectOption(''); await settle();
  eq(await select('course').inputValue(), course, 'Browser: course kept with All departments');
  await select('dept').selectOption(dB); await settle();
  eq(await select('course').inputValue(), '', `Browser: ${dA} course reset in ${dB}`);
  eq(await options('course'), expectedCourses('FA26', dB), `Browser: only ${dB} courses`);
  await select('semester').selectOption('SP27'); await settle();
  eq(await options('course'), expectedCourses('SP27', dB), `Browser: ${dB} courses refreshed for Spring 2027`);
  await page.getByRole('button', { name: 'Clear filters' }).click(); await settle();
  eq([await select('semester').inputValue(), await select('dept').inputValue(), await select('course').inputValue()], ['SP27', '', ''], 'Browser: Clear filters keeps Spring 2027');
  eq(await options('course'), expectedCourses('SP27', ''), 'Browser: all Spring 2027 courses after Clear filters');
  eq(errors, [], 'Browser: no page errors');
  await browser.close();
  console.log(`PASS ${checks} Master Schedule dependent-filter checks: course/faculty options match SQL for every department in ${semesters.join(', ')} for public, Student, Faculty and Admin; invalid choices reset, valid kept; semester refresh; Clear filters keeps the semester.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
