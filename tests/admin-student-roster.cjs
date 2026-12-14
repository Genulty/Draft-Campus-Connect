// Admin Student records roster (read-only): with no student selected the page lists every student with ID, name,
// campus email, major, level, class standing and enrollment status; search by name, ID or campus email; filters by
// major, class standing and enrollment status; each ID opens the existing record view. Both Admin levels see it and
// keep their own permissions; other roles cannot open it; the sidebar is unchanged.
// Usage: DEMO_PASSWORD=<public seed password> ROSTER_BASE=http://127.0.0.1:PORT node tests/admin-student-roster.cjs
const { chromium, request } = require('playwright');
const assert = require('node:assert/strict');
const base = process.env.ROSTER_BASE || '';
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):\d+$/, 'ROSTER_BASE must be a loopback server');
let checks = 0;
const eq = (a, b, m) => { assert.deepEqual(a, b, m); checks++; };
const ok = (v, m) => { assert.ok(v, m); checks++; };
const COLUMNS = ['Student ID', 'Student name', 'Campus email', 'Major', 'Level', 'Class standing', 'Enrollment status'];
const UNDERGRADUATE = ['Freshman', 'Sophomore', 'Junior', 'Senior'];

async function signIn(id, role) {
  const c = await request.newContext({ baseURL: base });
  const r = await c.post('/api/login', { data: { email: String(id), role, password: process.env.DEMO_PASSWORD } });
  assert.equal(r.status(), 200, `${role} ${id} signs in`);
  return c;
}
async function page(c, params = {}) {
  const qs = new URLSearchParams(params).toString();
  const r = await c.get(`/api/views/student-records${qs ? '?' + qs : ''}`);
  return [r.status(), r.status() === 200 ? await r.json() : null];
}
const roster = p => p.blocks.find(b => b.type === 'table' && b.link);
const form = p => p.blocks.find(b => b.type === 'form' && b.title === 'Student roster');
const col = (t, name) => t.rows.map(r => r[t.columns.indexOf(name)]);

(async () => {
  const admins = [[300001, 'Read-Write'], [300003, 'Read-Only']];
  let all = null;
  for (const [id, level] of admins) {
    const c = await signIn(id, 'Admin');
    const views = (await (await c.get('/api/views')).json()).views.map(v => v.id);
    eq(views.filter(v => v === 'student-records').length, 1, `${level}: one Student records page`);
    eq(views.some(v => /roster/.test(v) && v !== 'faculty-roster'), false, `${level}: no new roster page or sidebar item`);
    const [status, p] = await page(c);
    eq(status, 200, `${level}: Student records opens`);
    eq(p.title, 'Student records', `${level}: same page title`);
    eq(p.blocks[0].title, 'Find a student', `${level}: existing Find a student form kept first`);
    const t = roster(p);
    eq(t.columns, COLUMNS, `${level}: roster columns`);
    eq(t.title, 'All students', `${level}: unfiltered title`);
    eq(t.link, { column: 'Student ID', param: 'student', label: 'Open student records for' }, `${level}: Student ID links to the record`);
    eq(form(p).fields.map(f => f.name), ['search', 'major', 'standing', 'status'], `${level}: search and filter fields`);
    if (!all) all = t; else eq(t.rows, all.rows, 'both Admin levels see the same roster');
  }
  const c = await signIn(300001, 'Admin');
  const ro = await signIn(300003, 'Admin');
  const ids = col(all, 'Student ID');
  eq(new Set(ids).size, ids.length, 'each student listed once');
  ok(ids.length >= 200, `complete roster (${ids.length} students)`);
  for (const row of all.rows) {
    ok(row.every(v => v !== null && v !== ''), `student ${row[0]}: every column filled`);
    ok(/^[^@\s]+@[^@\s]+$/.test(row[2]), `student ${row[0]}: campus email`);
    ok(['Undergraduate', 'Graduate'].includes(row[4]), `student ${row[0]}: level`);
    ok(['Full-time', 'Part-time'].includes(row[6]), `student ${row[0]}: enrollment status`);
    ok(row[4] === 'Undergraduate' ? UNDERGRADUATE.includes(row[5]) : !UNDERGRADUATE.includes(row[5]), `student ${row[0]}: standing fits level`);
  }

  // Class standing is the same value the existing Admin Register page shows (shared earned-credit calculation).
  const sample = all.rows.filter((_, i) => i % Math.ceil(all.rows.length / 25) === 0);
  for (const row of sample) {
    const reg = await (await c.get(`/api/views/admin-register?student_ID=${row[0]}`)).json();
    const year = reg.blocks.flatMap(b => b.type === 'stats' ? b.items : []).find(i => i.label === 'Year')?.value;
    eq(row[5], year, `student ${row[0]}: class standing matches Admin Register (${year})`);
  }
  // Major shows the primary major (first) and any second major, matching the record page's Majors table.
  for (const row of sample.slice(0, 10)) {
    const rec = (await page(c, { student: String(row[0]) }))[1];
    const majors = rec.blocks.find(b => b.type === 'table' && b.title === 'Majors').rows;
    eq(row[3].split(', ')[0], majors.find(m => m[2] === 'Primary')?.[1], `student ${row[0]}: primary major first`);
    eq(row[3].split(', ').length, majors.length, `student ${row[0]}: every declared major shown`);
    eq(rec.blocks.find(b => b.type === 'stats').items.find(i => i.label === 'Email').value, row[2], `student ${row[0]}: email matches record`);
  }

  // Search by ID, name fragment and email; case-insensitive; wildcards are literal.
  const [sid, sname, semail] = all.rows[Math.floor(all.rows.length / 3)];
  const search = async term => roster((await page(c, { search: term }))[1]);
  eq(col(await search(String(sid)), 'Student ID').includes(sid), true, 'search by full ID');
  const byPrefix = await search(String(sid).slice(0, 4));
  eq(byPrefix.rows.every(r => String(r[0]).includes(String(sid).slice(0, 4)) || r[1].includes(String(sid).slice(0, 4)) || r[2].includes(String(sid).slice(0, 4))), true, 'partial ID matches only containing rows');
  const last = sname.split(' ').pop();
  const byName = await search(last.toUpperCase());
  eq(byName.title, 'Matching students', 'filtered title');
  ok(col(byName, 'Student ID').includes(sid), 'search by last name (any case)');
  eq(byName.rows.every(r => [String(r[0]), r[1], r[2]].some(v => v.toLowerCase().includes(last.toLowerCase()))), true, 'name search returns only matches');
  eq(col(await search(sname), 'Student ID').includes(sid), true, 'search by full name');
  const byEmail = await search(semail);
  eq(col(byEmail, 'Student ID').includes(sid) && byEmail.rows.every(r => r[2].includes(semail)), true, 'search by campus email');
  eq(col(await search(semail.split('@')[0]), 'Student ID').includes(sid), true, 'search by email prefix');
  eq((await search('%')).rows.length, 0, '% is matched literally');
  eq((await search('_')).rows.length, 0, '_ is matched literally');
  const none = await search('zzzz-no-such-student');
  eq(none.rows.length, 0, 'no matches');
  eq(none.empty, { text: 'No students match this search and these filters.', button: 'Clear filters', params: {} }, 'empty state offers Clear filters');

  // Filters: each option returns exactly its rows; partitions add up; combinations narrow; invalid values ignored.
  const f = form((await page(c))[1]);
  const options = name => f.fields.find(x => x.name === name).options.map(o => o[0]).filter(Boolean);
  let total = 0;
  for (const status of options('status')) {
    const t = roster((await page(c, { status }))[1]);
    eq(col(t, 'Enrollment status').every(v => v === status), true, `status ${status}`);
    eq(t.rows, all.rows.filter(r => r[6] === status), `status ${status}: same rows as the full roster`);
    total += t.rows.length;
  }
  eq(total, all.rows.length, 'Full-time + Part-time = all students');
  total = 0;
  eq(options('standing').slice(0, 4), UNDERGRADUATE, 'undergraduate standings in order');
  for (const standing of options('standing')) {
    const t = roster((await page(c, { standing }))[1]);
    eq(t.rows, all.rows.filter(r => r[5] === standing), `standing ${standing}`);
    total += t.rows.length;
  }
  eq(total, all.rows.length, 'standings partition the roster');
  const majorNames = Object.fromEntries(f.fields.find(x => x.name === 'major').options);
  let majorHits = 0;
  for (const major of options('major')) {
    const t = roster((await page(c, { major }))[1]);
    eq(t.rows.every(r => r[3].split(', ').includes(majorNames[major])), true, `major ${major}: every row has it`);
    eq(t.rows.length, all.rows.filter(r => r[3].split(', ').includes(majorNames[major])).length, `major ${major}: every holder listed`);
    majorHits += t.rows.length;
  }
  ok(majorHits >= all.rows.length, 'every student appears under at least one major');
  const combo = all.rows.find(r => r[4] === 'Undergraduate');
  const majorId = Object.keys(majorNames).find(k => majorNames[k] === combo[3].split(', ')[0]);
  const t = roster((await page(c, { major: majorId, standing: combo[5], status: combo[6], search: combo[1].split(' ')[0] }))[1]);
  ok(col(t, 'Student ID').includes(combo[0]), 'combined filters keep the matching student');
  eq(t.rows.every(r => r[3].split(', ').includes(majorNames[majorId]) && r[5] === combo[5] && r[6] === combo[6]), true, 'combined filters all apply');
  const bad = (await page(c, { major: "CS' OR 1=1", standing: 'Wizard', status: 'Sometimes' }))[1];
  eq(roster(bad).rows, all.rows, 'invalid filter values are ignored');
  eq(form(bad).fields.slice(1).map(x => x.value), ['', '', ''], 'invalid filter values are not echoed');

  // Permissions: other roles cannot open it; Read-Only keeps view-only records, Read-Write keeps its actions.
  for (const [id, role] of [[100001, 'Student'], [200001, 'Faculty'], [400001, 'StatDept']]) {
    const other = await signIn(id, role);
    eq((await page(other))[0], 404, `${role} cannot open Student records (not one of its pages)`);
    eq((await page(other, { search: 'a' }))[0], 404, `${role} cannot search the roster`);
    await other.dispose();
  }
  const roRecord = (await page(ro, { student: String(sid) }))[1];
  const rwRecord = (await page(c, { student: String(sid) }))[1];
  eq(roRecord.blocks.filter(b => b.action || b.endpoint).every(b => (b.action ? b.action.disabled : b.disabled) === true), true, 'Read-Only record: every change control disabled');
  eq(rwRecord.blocks.filter(b => b.type === 'table' && b.action).every(b => b.action.disabled === false), true, 'Read-Write record: row actions enabled');
  const denied = await ro.post('/api/actions/admin-update-grade', { data: { student_ID: sid, CRN: 1, grade: 'A' } });
  eq(denied.status(), 403, 'Read-Only still cannot change a grade');

  // Browser: the roster renders with the shared table, the ID link opens the record, Back returns with filters kept.
  const browser = await chromium.launch();
  for (const [id, level] of admins) {
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const pg = await context.newPage();
    const errors = []; pg.on('pageerror', e => errors.push(String(e)));
    await pg.request.post(base + '/api/login', { data: { email: String(id), role: 'Admin', password: process.env.DEMO_PASSWORD } });
    await pg.goto(base + '/#student-records'); await pg.reload();
    const table = pg.locator('.table-card', { has: pg.locator('h3', { hasText: 'All students' }) });
    await table.locator('tbody tr').first().waitFor();
    eq(await table.locator('thead th').allTextContents(), COLUMNS, `${level}: table headers`);
    eq(await table.locator('tbody tr').count(), all.rows.length, `${level}: every student rendered`);
    eq(await table.locator('.table-head .muted').textContent(), `${all.rows.length} rows`, `${level}: row count shown`);
    eq(await pg.locator('#nav a[data-view="student-records"]').count(), 1, `${level}: sidebar link unchanged`);

    // Filter by status (instant), then search by name with the Search button.
    await pg.locator('form', { hasText: 'Student roster' }).locator('select[name="status"]').selectOption('Part-time');
    await pg.waitForURL(/status=Part-time/);
    const matching = pg.locator('.table-card', { has: pg.locator('h3', { hasText: 'Matching students' }) });
    await matching.waitFor();
    eq(await matching.locator('tbody tr').count(), all.rows.filter(r => r[6] === 'Part-time').length, `${level}: status filter in the page`);
    const pt = all.rows.find(r => r[6] === 'Part-time');
    await pg.locator('input[name="search"]').fill(pt[1]);
    await pg.locator('form', { hasText: 'Student roster' }).locator('button[type="submit"]').click();
    await pg.waitForURL(/search=/);
    await matching.locator('tbody tr').first().waitFor();
    eq(await pg.locator('select[name="status"]').inputValue(), 'Part-time', `${level}: filter kept after search`);
    eq(await pg.locator('input[name="search"]').inputValue(), pt[1], `${level}: search text kept`);
    const link = matching.locator(`a.table-link`, { hasText: String(pt[0]) });
    eq(await link.getAttribute('href'), `#student-records?student=${pt[0]}`, `${level}: ID link target`);
    // Keyboard: focus the link and press Enter.
    await link.focus(); await pg.keyboard.press('Enter');
    await pg.waitForURL(new RegExp(`#student-records\\?student=${pt[0]}$`));
    await pg.locator('#page-title', { hasText: `Student records: ${pt[1]}` }).waitFor();
    eq(await pg.locator('.table-card h3', { hasText: 'Posted grades (transcript)' }).count(), 1, `${level}: existing record view opens`);
    eq(await pg.locator('.table-card h3', { hasText: 'All students' }).count() + await pg.locator('.table-card h3', { hasText: 'Matching students' }).count(), 0, `${level}: no roster on a record`);
    const disabled = await pg.locator('#page-blocks button.row-action').evaluateAll(bs => bs.map(b => b.disabled));
    eq(disabled.every(d => d === (level === 'Read-Only')), true, `${level}: record buttons keep their permission state`);
    await pg.goBack();
    await matching.locator('tbody tr').first().waitFor();
    eq([await pg.locator('input[name="search"]').inputValue(), await pg.locator('select[name="status"]').inputValue()], [pt[1], 'Part-time'], `${level}: Back returns to the filtered roster`);
    // Mouse click on a link and Clear filters from the empty state.
    await pg.locator('input[name="search"]').fill('zzzz-no-such-student');
    await pg.locator('form', { hasText: 'Student roster' }).locator('button[type="submit"]').click();
    await pg.locator('.empty-row', { hasText: 'No students match' }).waitFor();
    await pg.locator('.empty-row button', { hasText: 'Clear filters' }).click();
    await table.locator('tbody tr').first().waitFor();
    eq(await table.locator('tbody tr').count(), all.rows.length, `${level}: Clear filters restores the full roster`);
    await table.locator('a.table-link').first().click();
    await pg.locator('#page-title', { hasText: `Student records: ${all.rows[0][1]}` }).waitFor();
    checks++;
    // Phone width: the page itself does not overflow; the table scrolls inside its card.
    await pg.setViewportSize({ width: 390, height: 844 });
    await pg.goto(base + '/#student-records'); await pg.reload(); await table.locator('tbody tr').first().waitFor();
    eq(await pg.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `${level}: no page overflow on a phone`);
    if (id === 300001) {
      await pg.setViewportSize({ width: 1280, height: 800 }); await pg.reload(); await table.locator('tbody tr').first().waitFor();
      await pg.screenshot({ path: (process.env.ROSTER_EVIDENCE || '/tmp') + '/admin-student-roster.png' });
    }
    eq(errors, [], `${level}: no page errors`);
    await context.close();
  }
  await browser.close();
  console.log(`PASS ${checks} Admin student roster checks: ${all.rows.length} students for Read-Write and Read-Only admins; columns, standing (matches Admin Register), majors, email; search by ID/name/email; major, standing and status filters; ID links open the record (mouse and keyboard), Back keeps filters; permissions unchanged; other roles refused; phone layout.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
