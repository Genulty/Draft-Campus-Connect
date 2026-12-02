// Draft/Published CSV export and Manager behavior in default and class-site (fictional_demo_data) modes.
// Needs two loopback servers on the SAME owned fixture database:
//   bash tests/statdept-demo.sh PORT --local-demo            -> STAT_BASE=http://127.0.0.1:PORT
//   a second `php -S` from this checkout with CAMPUS_CONFIG pointing at a local config file that
//   names that fixture socket and sets 'fictional_demo_data' => true -> CLASS_SITE_BASE
// Also set DB_SOCKET (the fixture socket) and DEMO_PASSWORD (public seed password).
// Changes report definitions through the real Manager route and restores them afterwards.
const { request } = require('playwright');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const sql = q => execFileSync('mysql', ['--no-defaults', '--socket=' + process.env.DB_SOCKET, '-uroot', '-NBr', 'campus_connect', '-e', q], { encoding: 'utf8' }).trim();
const pw = process.env.DEMO_PASSWORD; let checks = 0;
for (const v of ['STAT_BASE', 'CLASS_SITE_BASE']) assert.match(process.env[v] || '', /^http:\/\/(127\.0\.0\.1|localhost):\d+$/, v);
const owner = JSON.parse(require('node:fs').readFileSync(require('node:path').join(require('node:path').dirname(process.env.DB_SOCKET), 'statdept-owner.json')));
assert.equal(owner.worktree, require('node:fs').realpathSync(require('node:path').join(__dirname, '..')), 'owned fixture');
const eq = (a, b, m) => { assert.deepEqual(a, b, m); checks++; };
const login = async (base, id, role) => { const c = await request.newContext({ baseURL: base }); eq((await c.post('/api/login', { data: { email: String(id), role, password: pw } })).status(), 200, `login ${id}`); return c; };
const reportView = async (c, key) => (await c.get(`/api/views/ir-reports?report=${key}&semester=FA26`)).json();
const exportBlock = v => v.blocks.find(b => b.type === 'ir-export');
const form = v => v.blocks.find(b => b.type === 'form' && b.endpoint === 'stat-save-report');
const save = async (c, key, state) => {
  const f = form(await reportView(c, key)); const val = n => f.fields.find(x => x.name === n).value;
  const r = await c.post('/api/actions/stat-save-report', { data: { report_key: key, revision: String(val('revision')), report_title: val('report_title'), description: val('description'), publication_state: state } });
  return r.status();
};
(async () => {
  const start = sql('SELECT GROUP_CONCAT(CONCAT(report_Key,":",publication_State,":",report_Title) ORDER BY report_Key) FROM Stat_Report_Definition');
  try {
    for (const [mode, base] of [['default', process.env.STAT_BASE], ['class-site', process.env.CLASS_SITE_BASE]]) {
      const analyst = await login(base, 400092, 'StatDept'), manager = await login(base, 400091, 'StatDept');
      for (const key of ['courses', 'enrollment', 'outcomes', 'progression', 'faculty']) {
        // Manager sets Draft through the real save route, then Published.
        eq(await save(manager, key, 'Draft'), 200, `${mode} manager saves ${key} Draft`);
        eq(sql(`SELECT publication_State FROM Stat_Report_Definition WHERE report_Key='${key}'`), 'Draft', `${mode} ${key} stored Draft`);
        const ex = (await analyst.get(`/api/stat/export?report=${key}&semester=FA26`)).status();
        const av = await reportView(analyst, key), mv = await reportView(manager, key);
        eq(form(mv).fields.find(f => f.name === 'publication_state').value, 'Draft', `${mode} manager form keeps stored Draft`);
        eq(form(av), undefined, `${mode} analyst has no manager form`);
        if (mode === 'default') {
          eq(ex, 403, `default Draft ${key} export blocked`);
          eq(exportBlock(av), undefined, `default Draft ${key}: analyst sees no export`);
          eq(av.blocks.some(b => b.title === 'Report not published'), true, `default Draft ${key}: not-published message`);
          eq(exportBlock(mv)?.enabled, false, `default Draft ${key}: manager preview, export disabled`);
        } else {
          eq(ex, 200, `class-site Draft ${key} export allowed`);
          eq(exportBlock(av)?.enabled, true, `class-site Draft ${key}: analyst export enabled`);
          eq(av.blocks.some(b => b.title === 'Report not published'), false, `class-site Draft ${key}: no gating message`);
        }
        eq(await save(manager, key, 'Published'), 200, `${mode} manager republishes ${key}`);
        eq((await analyst.get(`/api/stat/export?report=${key}&semester=FA26`)).status(), 200, `${mode} Published ${key} export`);
        eq(exportBlock(await reportView(analyst, key))?.enabled, true, `${mode} Published ${key} export enabled`);
      }
      // Analyst cannot use the Manager route; other roles/anonymous still blocked.
      const f = form(await reportView(manager, 'courses'));
      eq((await analyst.post('/api/actions/stat-save-report', { data: { report_key: 'courses', revision: String(f.fields.find(x => x.name === 'revision').value), report_title: 'x', description: 'x', publication_state: 'Draft' } })).status(), 403, `${mode} analyst cannot save definitions`);
      const student = await login(base, 100001, 'Student');
      eq((await student.get('/api/stat/export?report=courses')).status(), 403, `${mode} student export blocked`);
      const faculty = await login(base, 200029, 'Faculty');
      eq((await faculty.get('/api/stat/export?report=courses')).status(), 403, `${mode} faculty export blocked`);
      eq((await (await request.newContext({ baseURL: base })).get('/api/stat/export?report=courses')).status(), 401, `${mode} anonymous export blocked`);
      const csv = await (await analyst.get('/api/stat/export?report=courses&semester=FA26')).text();
      eq(/withheld/i.test(csv), mode === 'default', `${mode} CSV withheld values ${mode === 'default' ? 'present' : 'absent'}`);
    }
  } finally {
    const end = sql('SELECT GROUP_CONCAT(CONCAT(report_Key,":",publication_State,":",report_Title) ORDER BY report_Key) FROM Stat_Report_Definition');
    assert.equal(end, start, 'definitions restored to starting state');
  }
  console.log(`PASS ${checks} Draft/Published export checks in default and class-site modes; Manager form keeps stored state; role gates unchanged; definitions restored.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
