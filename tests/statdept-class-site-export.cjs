// Both Stat Department accounts (400091 and 400092) get identical pages, reports, filters, department
// comparisons and CSV exports, in default and class-site (fictional_demo_data) modes. Per the SRS, Stat
// members are read-only outside their own account settings: no report management, approval or publication
// step, and stored report definitions never block a report. Class-site mode shows all 10 departments in full.
// Needs two loopback servers on the SAME owned fixture database:
//   bash tests/statdept-demo.sh PORT --local-demo            -> STAT_BASE=http://127.0.0.1:PORT
//   a second `php -S` from this checkout with CAMPUS_CONFIG pointing at a local config file that
//   names that fixture socket and sets 'fictional_demo_data' => true -> CLASS_SITE_BASE
// Also set DB_SOCKET (the fixture socket) and DEMO_PASSWORD (public seed password).
// Temporarily marks stored report definitions Draft (direct SQL) to prove they block nothing, then restores them.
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
const form = v => v.blocks.find(b => b.type === 'form');
const userFacing = page => JSON.stringify(page.blocks || []) + ' ' + (page.title || '') + ' ' + (page.subtitle || '');
const departmentTables = { 'ir-faculty': 'Faculty and departmental offerings', 'academic-outcomes': 'Validated academic outcomes', 'student-enrollment': 'Registered students by current primary-major department', 'course-analytics': 'Offered sections by department' };
const views = ['stats', 'student-enrollment', 'course-analytics', 'academic-outcomes', 'ir-progression', 'ir-faculty', 'ir-reports', 'academic-reference', 'enrollment-counts', 'catalog', 'programs', 'prereq-search'];
// Page content minus the generation time and the shared activity log (which grows with every view).
const comparable = page => JSON.stringify({ ...page, reporting_dates: { ...page.reporting_dates, generated_at: null }, blocks: (page.blocks || []).filter(b => b.title !== 'Report audit trail') });
const csvBody = text => text.split('\n').filter(line => !line.includes('Report generated')).join('\n');
(async () => {
  const start = sql('SELECT GROUP_CONCAT(CONCAT(report_Key,":",publication_State,":",report_Title) ORDER BY report_Key) FROM Stat_Report_Definition');
  const states = sql('SELECT GROUP_CONCAT(CONCAT(report_Key,"=",publication_State)) FROM Stat_Report_Definition');
  const levels = sql('SELECT GROUP_CONCAT(CONCAT(stat_dept_ID,"=",access_Level) ORDER BY stat_dept_ID) FROM Stat_Dept_Member WHERE stat_dept_ID IN (400091,400092)');
  try {
    // Stored Draft rows must not block anyone (the class-site fixture data keeps whatever was stored).
    sql(`UPDATE Stat_Report_Definition SET publication_State='Draft' WHERE report_Key IN ('courses','outcomes')`);
    for (const [mode, base] of [['default', process.env.STAT_BASE], ['class-site', process.env.CLASS_SITE_BASE]]) {
      const a = await login(base, 400091, 'StatDept'), b = await login(base, 400092, 'StatDept');
      eq((await (await a.get('/api/views')).json()).views, (await (await b.get('/api/views')).json()).views, `${mode} identical navigation`);
      const departments = Number(sql('SELECT COUNT(*) FROM Department'));
      for (const view of views) for (const q of ['semester=FA26', 'semester=SP26&dept=CS', 'semester=FA26&dept=MATH']) {
        const [ra, rb] = [await a.get(`/api/views/${view}?${q}`), await b.get(`/api/views/${view}?${q}`)];
        eq(ra.status(), rb.status(), `${mode} ${view} ${q} same response for both`);
        const [pa, pb] = [await ra.json(), await rb.json()];
        eq(comparable(pa), comparable(pb), `${mode} ${view} ${q} identical`);
        if (q !== 'semester=FA26') continue;
        eq(ra.status(), 200, `${mode} ${view} opens`);
        eq(/report management|save report details|\b(managers?|analysts?|drafts?|publish(ed|ing)?|publication)\b|approv(al|e) (the )?report|report titles?/i.test(userFacing(pa)), false, `${mode} ${view}: no management/role/approval wording`);
        if (mode === 'class-site') {
          eq(/withheld|suppress/i.test(JSON.stringify(pa.blocks)), false, `class-site ${view}: nothing withheld`);
          if (departmentTables[view]) eq(pa.blocks.find(x => x.title === departmentTables[view])?.rows.length, departments, `class-site ${view}: all ${departments} departments`);
        }
      }
      for (const key of ['courses', 'enrollment', 'outcomes', 'progression', 'faculty']) for (const q of ['courses', 'outcomes'].includes(key) ? ['semester=FA26', 'semester=FA26&dept=CS'] : ['semester=FA26']) {
        const av = await (await a.get(`/api/views/ir-reports?report=${key}&${q}`)).json(), bv = await (await b.get(`/api/views/ir-reports?report=${key}&${q}`)).json();
        for (const [who, v] of [['400091', av], ['400092', bv]]) {
          eq(exportBlock(v)?.enabled, true, `${mode} ${key} ${q}: ${who} export enabled`);
          eq(form(v), undefined, `${mode} ${key}: ${who} has no report management form`);
          eq(v.blocks.some(x => x.title === 'Report audit trail'), false, `${mode} ${key}: no report activity log`);
          eq(/report management|save report details|\b(managers?|analysts?|drafts?|publish(ed|ing)?|publication)\b|approv(al|e) (the )?report|report titles?/i.test(userFacing(v)), false, `${mode} ${key}: no management/role/approval wording`);
        }
        const [ea, eb] = [await a.get(`/api/stat/export?report=${key}&${q}`), await b.get(`/api/stat/export?report=${key}&${q}`)];
        eq([ea.status(), eb.status()], [200, 200], `${mode} ${key} ${q} exports for both`);
        eq(csvBody(await ea.text()), csvBody(await eb.text()), `${mode} ${key} ${q} identical CSV`);
      }
      // Read-only outside account settings: the former report-management route is gone for every account.
      for (const c of [a, b]) eq((await c.post('/api/actions/stat-save-report', { data: { report_key: 'courses', revision: '0', report_title: 'x', description: 'x' } })).status(), 403, `${mode} Stat member cannot change report definitions`);
      // Portal-level security is unchanged: other roles and anonymous users stay out.
      const student = await login(base, 100001, 'Student');
      eq((await student.get('/api/stat/export?report=courses')).status(), 403, `${mode} student export blocked`);
      eq((await student.get('/api/views/ir-reports?report=courses')).status(), 404, `${mode} student Stat page blocked`);
      eq((await student.post('/api/actions/stat-save-report', { data: {} })).status(), 403, `${mode} student cannot save definitions`);
      const faculty = await login(base, 200029, 'Faculty');
      eq((await faculty.get('/api/stat/export?report=courses')).status(), 403, `${mode} faculty export blocked`);
      const admin = await login(base, 300001, 'Admin');
      eq((await admin.post('/api/actions/stat-save-report', { data: {} })).status(), 403, `${mode} admin cannot change Stat definitions`);
      eq((await (await request.newContext({ baseURL: base })).get('/api/stat/export?report=courses')).status(), 401, `${mode} anonymous export blocked`);
      for (const c of [a, b]) {
        for (const route of ['transcript', 'degree-audit', 'admin-register']) eq((await c.get('/api/views/' + route + '?student_ID=100001')).status(), 404, `${mode} Stat member cannot open ${route}`);
        for (const action of ['register-student', 'record-grade', 'create-section', 'place-hold']) eq((await c.post('/api/actions/' + action, { data: {} })).status(), 403, `${mode} Stat member cannot ${action}`);
      }
      const csv = await (await b.get('/api/stat/export?report=courses&semester=FA26')).text();
      eq(/withheld/i.test(csv), mode === 'default', `${mode} CSV withheld values ${mode === 'default' ? 'present' : 'absent'}`);
    }
  } finally {
    for (const pair of states.split(',').filter(Boolean)) { const [k, v] = pair.split('='); sql(`UPDATE Stat_Report_Definition SET publication_State='${v}' WHERE report_Key='${k}'`); }
    const end = sql('SELECT GROUP_CONCAT(CONCAT(report_Key,":",publication_State,":",report_Title) ORDER BY report_Key) FROM Stat_Report_Definition');
    assert.equal(end, start, 'definitions restored to starting state');
    assert.equal(sql('SELECT GROUP_CONCAT(CONCAT(stat_dept_ID,"=",access_Level) ORDER BY stat_dept_ID) FROM Stat_Dept_Member WHERE stat_dept_ID IN (400091,400092)'), levels, 'stored access levels unchanged');
  }
  console.log(`PASS ${checks} checks: Stat accounts 400091 and 400092 have identical read-only pages, filters, department comparisons and CSV exports in default and class-site modes; no report management or approval wording; class-site shows all departments unsuppressed; stored definitions do not block; other roles and anonymous stay blocked; definitions and access levels restored.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
