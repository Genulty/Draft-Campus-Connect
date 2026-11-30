// Run against the explicit standard local fixture: bash tests/statdept-demo.sh PORT --local-demo.
// No reconstructed student population, private dump, suppression bypass or academic writes.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const base = process.env.STAT_BASE;
const socket = process.env.DB_SOCKET;
assert.match(base || '', /^http:\/\/(127\.0\.0\.1|localhost):\d+$/);
assert.ok(socket, 'Set DB_SOCKET to the launcher socket');
const owner = JSON.parse(fs.readFileSync(path.join(path.dirname(socket),'statdept-owner.json')));
assert.equal(owner.worktree,fs.realpathSync(path.join(__dirname,'..')));
const sql = q => execFileSync('mysql',['--no-defaults','--socket='+socket,'-uroot','-NBr','campus_connect'],{input:'SET SESSION group_concat_max_len=16777216;'+q,encoding:'utf8'}).trim();
assert.equal(sql('SELECT @@skip_networking=1 AND @@server_id=732156'),'1');
const originalAcademic = sql("SELECT SHA2(GROUP_CONCAT(CONCAT(student_ID,':',CRN,':',course_ID,':',COALESCE(grade,'NULL')) ORDER BY student_ID,CRN SEPARATOR '|'),256) FROM Enrollment");
const fingerprint = () => sql("SELECT SHA2(GROUP_CONCAT(CONCAT(student_ID,':',CRN,':',course_ID,':',semester_ID,':',COALESCE(grade,'NULL')) ORDER BY student_ID,CRN SEPARATOR '|'),256) FROM Student_History");
const originalHistory = fingerprint();
let checks = 0;
const eq = (a,b,label) => {assert.deepEqual(a,b,label);checks++;};
function parseCSV(text) {
  const rows=[];let row=[],cell='',quoted=false;
  for(let i=0;i<text.length;i++){
    const c=text[i];
    if(c==='"'){if(quoted&&text[i+1]==='"'){cell+='"';i++;}else quoted=!quoted;}
    else if(c===','&&!quoted){row.push(cell);cell='';}
    else if(c==='\n'&&!quoted){row.push(cell.replace(/\r$/,''));if(row[2]==='Report generated')row[3]='<timestamp>';rows.push(row);row=[];cell='';}
    else cell+=c;
  }
  return rows;
}
(async()=>{
  const browser = await chromium.launch({executablePath:process.env.CHROME_PATH});
  try {
    const login = async(id,role)=>{
      const c=await browser.newContext({baseURL:base,acceptDownloads:true});
      eq((await c.request.post('/api/login',{data:{email:String(id),role,password:process.env.DEMO_PASSWORD}})).status(),200);
      return c;
    };
    const analyst=await login(400092,'StatDept'), page=await analyst.newPage(), errors=[];
    page.on('pageerror',e=>errors.push(String(e)));
    const settle=async()=>{
      await page.locator('#nav a.active').waitFor();
      await page.waitForFunction(()=>document.querySelector('.page-heading')?.dataset.view===location.hash.slice(1).split('?')[0]&&!document.querySelector('.view-loading'));
      eq(await page.getByRole('heading',{name:'Page unavailable',exact:true}).count(),0);
    };
    const visit=async hash=>{await page.goto('/#'+hash);await settle();};
    const nav=['stats','student-enrollment','course-analytics','academic-outcomes','ir-faculty','ir-reports','catalog','programs','inbox','account'];
    const labels=['Institutional Overview','Student Enrollment','Course Analytics','Academic Outcomes','Faculty & Departments','Institutional Reports','Course Catalog','Majors & Minors','Inbox','My Account'];
    const api=await(await analyst.request.get('/api/views/stats?semester=FA26')).json();
    eq(api.disclosure_policy.synthetic_verified,false,'Ordinary seed cannot activate unsuppressed reporting');
    eq(api.disclosure_policy.mode,'suppressed');
    const routes=[...nav,'ir-progression','enrollment-counts','academic-reference','prereq-search'];
    for(const width of [1440,390]){
      await page.setViewportSize({width,height:1000});
      await visit('stats?semester=FA26');
      eq(await page.locator('#nav a').allTextContents(),labels);
      eq(await page.locator('.ir-nav-label').allTextContents(),['Analytics','Academic Reference','Account']);
      for(const route of routes){
        const params=['catalog','programs','inbox','account','academic-reference','prereq-search'].includes(route)?'':'?semester=FA26';
        await visit(route+params);
        eq(await page.locator('#nav a.active').count(),1);
        eq(await page.locator('[data-demo-environment]').count(),0);
        eq(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true,'Responsive '+route);
      }
      await visit('student-enrollment?semester=FA26');
      eq(await page.locator('[data-source-title="Current earned-credit standing"]').count(),1);
      await page.getByRole('link',{name:'Enrollment Continuation — compare semesters',exact:true}).focus();await page.keyboard.press('Enter');await settle();
      eq(await page.locator('#nav a.active').getAttribute('data-view'),'student-enrollment');
      eq(await page.getByRole('heading',{name:'Enrollment Continuation',exact:true}).count(),1);
      await page.getByRole('link',{name:'Back to Student Enrollment',exact:true}).click();await settle();
      await visit('prereq-search?course=BIO220');
      eq(await page.locator('[data-source-title=Prerequisites] tbody').innerText().then(s=>s.includes('BIO115')),true);
      await page.getByRole('navigation',{name:'Course reference'}).getByRole('link',{name:'Course Catalog',exact:true}).click();await settle();
      await page.goBack();await settle();eq(page.url().includes('prereq-search'),true);
      await page.goForward();await settle();eq(page.url().includes('#catalog'),true);
      for(const term of ['SP26','SP27']){
        await visit('academic-outcomes?semester='+term);
        for(const label of ['Grade Distribution & Credit Details','Course Outcomes & Comparisons','All-Time Grade History']){
          const d=page.locator('#page-blocks details').filter({has:page.locator('summary',{hasText:label})});
          eq(await d.evaluate(e=>e.open),false);await d.locator(':scope > summary').focus();await page.keyboard.press('Enter');eq(await d.evaluate(e=>e.open),true);
        }
        eq(await page.locator('#page-blocks [data-source-title="Validated academic outcomes"]').count(),0);
      }
    }
    // Both selected-semester and all-time sections reconcile cell-for-cell with exported API tables.
    for(const report of ['enrollment','courses','outcomes','progression','faculty'])for(const semester of ['FA26','SP27']){
      const qs=new URLSearchParams({report,semester,dept:'',course:''});
      const response=await analyst.request.get('/api/views/ir-reports?'+qs);eq(response.status(),200);
      const data=await response.json();eq(data.disclosure_policy.synthetic_verified,false);
      const download=await analyst.request.get('/api/stat/export?'+qs);eq(download.status(),200);
      eq(download.headers()['content-type'].includes('text/csv'),true);
      const csv=parseCSV(await download.text());
      for(const table of data.blocks.filter(b=>b.type==='table')){
        const titleIndex=csv.findIndex(row=>row.length===1&&row[0]===table.title);eq(titleIndex>=0,true,table.title);
        eq(csv[titleIndex+2],table.columns);
        eq(csv.slice(titleIndex+3,titleIndex+3+table.rows.length),table.rows.map(row=>row.map(v=>String(v??''))));
      }
      await visit('ir-reports?'+qs);
      eq(await page.locator('#page-subtitle').innerText(),'Generate and download university reports.');
      eq(await page.locator('#page-blocks table,#page-blocks .ir-kpi-grid,#page-blocks .ir-comparison,#page-blocks form').count(),0);
      eq(await page.getByLabel('Report Type',{exact:true}).locator('option').evaluateAll(xs=>xs.map(x=>x.value)),['enrollment','courses','outcomes','faculty']);
      eq(await page.getByLabel('Report Type',{exact:true}).inputValue(),report==='progression'?'enrollment':report);
      const button=page.getByRole('link',{name:'Download Report (CSV)',exact:true});
      const event=page.waitForEvent('download');await button.click();const file=await event;eq(await file.failure(),null);
      const expected=report==='progression'?parseCSV(await(await analyst.request.get('/api/stat/export?report=enrollment&semester='+semester)).text()):csv;
      eq(parseCSV(fs.readFileSync(await file.path(),'utf8')),expected,'Real CSV download');
    }
    await visit('ir-reports?report=courses&semester=FA26&dept=BIO&course=BIO110');
    eq(await page.getByLabel('Course',{exact:true}).inputValue(),'BIO110');
    await page.getByRole('button',{name:'Clear filters',exact:true}).click();await settle();
    eq(await page.getByLabel('Semester',{exact:true}).inputValue(),'FA26');eq(await page.getByLabel('Course',{exact:true}).inputValue(),'');
    await page.getByLabel('Department',{exact:true}).selectOption('CS');await settle();
    await page.getByLabel('Report Type',{exact:true}).selectOption('outcomes');await settle();eq(await page.locator('select[name=course]').count(),0);
    await page.getByLabel('Report Type',{exact:true}).selectOption('faculty');await settle();eq(await page.locator('select[name=dept]').count(),0);
    const help=page.getByRole('button',{name:'Reporting definitions',exact:true});await help.click();await page.getByRole('dialog').waitFor();await page.keyboard.press('Escape');eq(await help.evaluate(e=>e===document.activeElement),true);
    const manager=await login(400091,'StatDept'), mp=await manager.newPage();await mp.goto('/#ir-reports?report=courses&semester=FA26');await mp.locator('.ir-report-selection').waitFor();
    await mp.getByRole('button',{name:'Reporting definitions',exact:true}).click();
    const manage=mp.getByRole('dialog').locator('details').filter({has:mp.locator('summary',{hasText:'Report management'})});await manage.locator(':scope > summary').click();eq(await manage.getByRole('button',{name:'Save Report Details',exact:true}).isVisible(),true);
    // Only local report metadata is changed, restored through the same authorized API.
    const originalDefinition=JSON.parse(sql("SELECT JSON_OBJECT('report_key',report_Key,'revision',revision,'report_title',report_Title,'description',description,'publication_state',publication_State) FROM Stat_Report_Definition WHERE report_Key='courses'"));
    let definition=originalDefinition;
    try {
      eq((await manager.request.post('/api/actions/stat-save-report',{data:{...definition,sql:'SELECT * FROM Student'}})).status(),422,'Arbitrary SQL rejected');
      eq((await manager.request.post('/api/actions/stat-save-report',{data:{...definition,publication_state:'Draft'}})).status(),200);
      eq((await analyst.request.get('/api/stat/export?report=courses&semester=FA26')).status(),403,'Unpublished exports closed');
      eq((await manager.request.post('/api/actions/stat-save-report',{data:definition})).status(),422,'Stale metadata revision rejected');
    } finally {
      const revision=Number(sql("SELECT revision FROM Stat_Report_Definition WHERE report_Key='courses'"));
      eq((await manager.request.post('/api/actions/stat-save-report',{data:{...originalDefinition,revision}})).status(),200);
    }
    eq((await analyst.request.get('/api/stat/export?report=courses&semester=FA26')).status(),200,'Publication restored');
    eq((await analyst.request.post('/api/actions/stat-save-report',{data:{}})).status(),403);
    for(const route of ['transcript','degree-audit','admin-register'])eq((await analyst.request.get('/api/views/'+route+'?student_ID=100001')).status(),404);
    for(const action of ['register-student','record-grade','create-section','place-hold'])eq((await analyst.request.post('/api/actions/'+action,{data:{}})).status(),403);
    for(const [id,role,view]of [[100001,'Student','register'],[200001,'Faculty','teaching'],[300001,'Admin','admin-register']]){
      const c=await login(id,role);eq((await c.request.get('/api/views/stats')).status(),404);eq((await c.request.get('/api/stat/export?report=courses&semester=FA26')).status(),403);
      const p=await c.newPage();await p.goto('/#'+view);await p.locator('#nav a.active').waitFor();await p.locator('.view-loading').waitFor({state:'detached'});eq(await p.locator('.ir-nav-group').count(),0);eq(await p.locator('#me-role').innerText(),role);
    }
    const anonymous=await browser.newContext({baseURL:base});eq((await anonymous.request.get('/api/stat/export?report=courses&semester=FA26')).status(),401);
    eq((await analyst.request.get('/api/stat/export?report=invalid')).status(),422);
    eq((await analyst.request.get('/api/stat/export?report=enrollment&semester=FA26&dept=CS')).status(),422);
    eq((await analyst.request.get('/api/views?synthetic=1&demo=1').then(r=>r.json())).environment.synthetic_verified,false,'URL parameters cannot enable synthetic reporting');
    eq(fingerprint(),originalHistory,'Historical records untouched');
    eq(sql("SELECT SHA2(GROUP_CONCAT(CONCAT(student_ID,':',CRN,':',course_ID,':',COALESCE(grade,'NULL')) ORDER BY student_ID,CRN SEPARATOR '|'),256) FROM Enrollment"),originalAcademic,'Enrollments untouched');
    eq(errors,[]);
    console.log('PASS '+checks+' standard-seed Stat browser/API/CSV, four report choices, continuation, keyboard/mobile, suppression and cross-role assertions. No 290-student overlay.');
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
