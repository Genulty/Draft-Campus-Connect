// Admin student lookup: View Transcript shows the selected student's own transcript, identical to that student's
// Transcript page, for Read-Only and Read-Write admins; other roles never get it. Read-only apart from sign-ins.
// Usage: DB_SOCKET=<fixture socket> DEMO_PASSWORD=<public seed password> TRANSCRIPT_BASE=http://127.0.0.1:PORT \
//        node tests/admin-student-transcript.cjs
const { request, chromium } = require('playwright');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const base = process.env.TRANSCRIPT_BASE || '';
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):\d+$/, 'TRANSCRIPT_BASE must be a loopback server');
const sql = q => execFileSync('mysql', ['--no-defaults', '--socket=' + process.env.DB_SOCKET, '-uroot', '-NBr', 'campus_connect', '-e', q], { encoding: 'utf8' }).trim();
const pw = process.env.DEMO_PASSWORD;
let checks = 0;
const eq = (a, b, m) => { assert.deepEqual(a, b, m); checks++; };
const login = async (id, role) => { const c = await request.newContext({ baseURL: base }); eq((await c.post('/api/login', { data: { email: String(id), role, password: pw } })).status(), 200, `login ${id}`); return c; };
const view = async (c, path) => { const r = await c.get(path); eq(r.status(), 200, path); return r.json(); };
// The transcript part of a page: the GPA/credits/courses cards and the courses table.
const transcriptOf = blocks => {
  const at = blocks.findIndex(b => b.type === 'stats' && b.items?.some(i => i.label === 'Cumulative GPA'));
  if (at < 0) return null;
  const table = blocks[at + 1], progress = blocks[at + 2];
  return { stats: blocks[at].items, columns: table.columns, rows: table.rows, title: table.title,
    progress: { title: progress.title, columns: progress.columns, rows: progress.rows } };
};
const fingerprint = () => sql("SELECT CONCAT(COUNT(*), ':', BIT_XOR(CRC32(CONCAT_WS('|', student_ID, CRN, semester_ID, IFNULL(grade, '-'))))) FROM Student_History")
  + '/' + sql("SELECT CONCAT(COUNT(*), ':', BIT_XOR(CRC32(CONCAT_WS('|', student_ID, CRN, IFNULL(grade, '-'))))) FROM Enrollment");

(async () => {
  const before = fingerprint();
  const repeated = sql(`SELECT h.student_ID FROM Student_History h JOIN Course_Section cs ON cs.CRN = h.CRN
    GROUP BY h.student_ID, cs.course_ID HAVING COUNT(*) > 1 ORDER BY h.student_ID LIMIT 1`);
  const noHistoryGrad = sql(`SELECT MIN(student_ID) FROM Student s WHERE student_Type = 'Graduate' AND NOT EXISTS (SELECT 1 FROM Student_History h WHERE h.student_ID = s.student_ID)`);
  const gradWithHistory = sql(`SELECT MAX(student_ID) FROM Student s WHERE student_Type = 'Graduate' AND EXISTS (SELECT 1 FROM Student_History h WHERE h.student_ID = s.student_ID)`);
  const noHistoryUndergrad = sql(`SELECT MIN(student_ID) FROM Student s WHERE student_Type = 'Undergraduate' AND NOT EXISTS (SELECT 1 FROM Student_History h WHERE h.student_ID = s.student_ID)`);
  const students = [...new Set(['100001', '100013', '100018', '100005', repeated, noHistoryUndergrad, gradWithHistory, noHistoryGrad])];
  const rw = await login(300001, 'Admin'), ro = await login(300003, 'Admin');
  eq(sql("SELECT GROUP_CONCAT(security_Level ORDER BY admin_ID) FROM Admin WHERE admin_ID IN (300001, 300003)"), 'Read-Write,Read-Only', 'one Read-Write and one Read-Only admin');

  for (const id of students) {
    const own = await login(id, 'Student');
    const mine = transcriptOf((await view(own, '/api/views/transcript')).blocks);
    const history = Number(sql(`SELECT COUNT(*) FROM Student_History WHERE student_ID = ${id}`));
    eq(mine.rows.length, history, `${id}: Student transcript lists every attempt (${history})`);
    const email = sql(`SELECT user_Email FROM Login WHERE user_ID = ${id}`);
    for (const [who, admin] of [['Read-Write', rw], ['Read-Only', ro]]) {
      // Lookup only: the button is offered under Student Account Information, the transcript is not open yet.
      const closed = (await view(admin, `/api/views/account?student=${id}`)).blocks;
      const infoAt = closed.findIndex(b => b.title === 'Student Account Information');
      const button = closed[infoAt + 1];
      eq([button?.type, button?.submit, button?.method], ['form', 'View Transcript', 'view'], `${who} ${id}: View Transcript right under the account information`);
      eq(Object.fromEntries(button.fields.map(f => [f.name, f.value])), { student: id, transcript: '1' }, `${who} ${id}: button targets the selected student`);
      eq(transcriptOf(closed), null, `${who} ${id}: transcript closed until selected`);
      // Opened (by ID, and by campus email through the button's ID).
      for (const q of [`student=${id}&transcript=1`, `student=${encodeURIComponent(email)}&transcript=1`]) {
        const opened = (await view(admin, `/api/views/account?${q}`)).blocks;
        const t = transcriptOf(opened);
        eq(t.stats, mine.stats, `${who} ${id} (${q.split('&')[0]}): GPA, credits and courses match the Student portal`);
        eq([t.columns, t.rows], [mine.columns, mine.rows], `${who} ${id}: every row matches the Student portal`);
        eq([t.progress.columns, t.progress.rows], [mine.progress.columns, mine.progress.rows], `${who} ${id}: in-progress rows match the Student portal`);
        assert.ok(t.progress.title.endsWith(`(${id})`) && t.progress.rows.every(r => r[4] === 'In Progress')); checks++;
        eq(t.columns, ['Semester', 'Course', 'Title', 'Credits', 'Grade'], `${who} ${id}: semester, course, title, credits, grade`);
        assert.ok(t.title.endsWith(`(${id})`)); checks++;
        eq(opened.find(b => b.type === 'form' && b.title === 'Academic transcript').submit, 'Hide Transcript', `${who} ${id}: Hide Transcript offered`);
      }
    }
    await own.dispose();
  }
  // Semester grouping: rows run in semester order, so each semester's courses are together.
  const big = transcriptOf((await view(rw, '/api/views/account?student=100013&transcript=1')).blocks);
  const order = big.rows.map(r => r[0]);
  eq(order.filter((s, i) => i === 0 || s !== order[i - 1]).length, new Set(order).size, 'each semester appears as one contiguous group');

  // Never the administrator's own data, and nothing without a selected student.
  eq(transcriptOf((await view(rw, '/api/views/account?transcript=1')).blocks), null, 'no student selected: no transcript');
  eq(transcriptOf((await view(rw, '/api/views/account?student=999999&transcript=1')).blocks), null, 'unknown student: no transcript');
  // Other roles: the account page never contains the lookup or another student's transcript.
  for (const [id, role] of [[100001, 'Student'], [200001, 'Faculty'], [400092, 'StatDept']]) {
    const c = await login(id, role);
    const blocks = (await view(c, '/api/views/account?student=100013&transcript=1')).blocks;
    eq(blocks.some(b => b.title === 'Student account lookup' || b.title === 'Academic transcript' || transcriptOf([b, blocks[blocks.indexOf(b) + 1] || {}])), false, `${role} gets no lookup or transcript`);
    if (role !== 'Student') eq((await c.get('/api/views/transcript')).status(), 404, `${role} cannot open the Transcript page`);
  }
  eq((await (await request.newContext({ baseURL: base })).get('/api/views/account?student=100013&transcript=1')).status(), 401, 'anonymous refused');

  // Browser: the Admin page shows the button under the account information and expands/collapses the transcript.
  const browser = await chromium.launch(); const page = await browser.newPage();
  const errors = []; page.on('pageerror', e => errors.push(String(e)));
  await page.request.post(base + '/api/login', { data: { email: '300003', role: 'Admin', password: pw } });
  await page.goto(base + '/#account'); await page.reload();
  await page.getByLabel('Student ID or campus email').fill('100001');
  await page.getByRole('button', { name: 'View student' }).click();
  await page.getByRole('button', { name: 'View Transcript' }).waitFor();
  eq(await page.getByText('Cumulative GPA').count(), 0, 'Browser: transcript collapsed at first');
  await page.getByRole('button', { name: 'View Transcript' }).click();
  await page.getByRole('button', { name: 'Hide Transcript' }).waitFor();
  eq(await page.getByText('Completed courses — Julio Larrea (100001)').count(), 1, 'Browser: transcript expanded for the selected student');
  eq(await page.getByText('Cumulative GPA').count(), 1, 'Browser: GPA, credits and courses shown');
  await page.screenshot({ path: process.env.TRANSCRIPT_EVIDENCE || '/dev/null', fullPage: true }).catch(() => {});
  await page.getByRole('button', { name: 'Hide Transcript' }).click();
  await page.getByRole('button', { name: 'View Transcript' }).waitFor();
  eq(await page.getByText('Completed courses — ').count(), 0, 'Browser: transcript collapsed again');
  eq(errors, [], 'Browser: no page errors');
  await browser.close();

  eq(fingerprint(), before, 'no academic records changed');
  console.log(`PASS ${checks} checks: ${students.length} students (undergraduate, graduate, part-time, repeated course, no completed courses) — Admin View Transcript matches each Student portal transcript for Read-Only and Read-Write admins, by ID and email; semester order; other roles and anonymous refused; records unchanged.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
