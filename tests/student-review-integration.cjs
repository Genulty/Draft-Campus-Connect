async function revealSection(page, crn) {
  const row = page.locator(`tr[data-crn="${crn}"]`);
  await row.waitFor({state:'attached'});
  const group = page.locator('details.registration-course-group').filter({has:row});
  if (await group.count() && !(await group.evaluate(e=>e.open))) await group.locator(':scope > summary').click();
  return group;
}
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const {writeFileSync}=require('node:fs');
const {chromium}=require('playwright');
const socket=process.argv[2];
assert.match(socket,/\/campus-student-review-db\.[A-Za-z0-9]+\/mysql\.sock$/);
const sql=q=>execFileSync('mysql',['--no-defaults','--protocol=socket','--socket='+socket,'-uroot','-NBr','campus_connect'],{input:q,encoding:'utf8'}).trim();
assert.equal(sql('SELECT @@skip_networking AND @@server_id=732156'),'1');
const base=process.env.REGISTER_BASE || 'http://127.0.0.1:3012';
assert.match(base, /^http:\/\/(localhost|127\.0\.0\.1):\d+$/);
const data=async(r,status=200)=>{assert.equal(r.status(),status,await r.text());return r.json();};
async function run(){
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH});
 try{
 const admin=await browser.newContext();
 await data(await admin.request.post(base+'/api/login',{data:{email:'300001',role:'Admin',password:process.env.DEMO_PASSWORD}}));
 const created=await data(await admin.request.post(base+'/api/actions/create-user',{data:{
 role:'Student',first_Name:'Review',last_Name:'Economics',gender:'Other',DOB:'2008-01-01',
 level:'Undergraduate',load:'Full-time',major_ID:'ECON-BS',password:process.env.DEMO_PASSWORD,confirm:process.env.DEMO_PASSWORD}}));
 const id=Number(created.message.match(/\bID (\d+),/)[1]);
 const c=await browser.newContext();
 await c.route('**/*',r=>r.request().url().startsWith(base+'/')?r.continue():r.abort());
 await data(await c.request.post(base+'/api/login',{data:{email:String(id),role:'Student',password:process.env.DEMO_PASSWORD}}));
 const view=async name=>data(await c.request.get(base+'/api/views/'+name));
 const audit=(await view('degree-audit')).blocks.find(b=>b.type==='degree-audit').audit;
 assert.equal(audit.profile.enrollment_status,'Full-time');
 assert.equal(audit.credits.earned_provisional,0);
 assert.equal(audit.degree_requirements.status,'Rules unavailable');
 const p=await c.newPage();
 await p.goto(base+'/#register?semester=SP27');
 const plans=[];
 const schedule=require('./fixtures/first-term-schedule.cjs');
 let picked;
 try{picked=schedule(sql,{genEd:true});}catch(e){
  // Rebuilt data only: Writing sections can already be full in December. The Admin opens another ENG110
  // section through the real Create Section endpoint (all scheduling validation applies), then the student registers.
  const cand=sql(`SELECT fd.faculty_ID, ts.time_Slot_ID, l.lecture_ID FROM Faculty_Department fd JOIN Faculty f USING (faculty_ID)
    JOIN (SELECT DISTINCT time_Slot_ID FROM Course_Section WHERE semester_ID='SP27' AND time_Slot_ID<=14) ts JOIN Lecture l
    WHERE fd.dept_ID='ENG' AND (SELECT COUNT(*) FROM Course_Section x WHERE x.faculty_ID=fd.faculty_ID AND x.semester_ID='SP27')<IF(f.faculty_Type='Full-time',2,1)
    ORDER BY fd.faculty_ID, ts.time_Slot_ID, l.lecture_ID`).split('\n').map(r=>r.split('\t').map(Number));
  let made=false;
  for(const [fid,slot,room] of cand.map(r=>[r[0],r[1],sql(`SELECT lecture_ID FROM Lecture LIMIT 1 OFFSET 0`)&&r[2]])){
   const roomId=sql(`SELECT lecture_ID FROM Lecture ORDER BY lecture_ID`).split('\n').find(x=>!Number(sql(`SELECT COUNT(*) FROM Course_Section WHERE semester_ID='SP27' AND room_ID='${x}' AND time_Slot_ID=${slot}`)));
   if(!roomId)continue;
   const form={semester_ID:'SP27',course_ID:'ENG110',faculty_ID:fid,time_Slot_ID:slot,room_ID:roomId,max_Seats:10};
   if((await admin.request.post(base+'/api/actions/create-section',{data:{...form,check_only:true}})).status()!==200)continue;
   await data(await admin.request.post(base+'/api/actions/create-section',{data:form}));made=true;
   try{picked=schedule(sql,{genEd:true});break;}catch{continue;}
  }
  assert.ok(made&&picked,'Admin could not open a conflict-free ENG110 section for the first-term schedule: '+e.message);
 }
 const firstTerm=picked.map(([crn,total],i,all)=>[crn,total-(i?all[i-1][1]:0)]);
 await p.reload();   // shows a section the Admin may have just opened
 for(const [crn,credits]of firstTerm){
  const table=p.locator('.table-card').filter({has:p.getByRole('heading',{name:'Sections you can add',exact:true})});
  const courseGroup=await revealSection(p,crn);
  const row=table.locator(`tr[data-crn="${crn}"]`);
  assert.match(await courseGroup.locator(':scope > summary .registration-match-label').textContent(), /Applies to: General Education/);
  const request=p.waitForResponse(r=>r.url().endsWith('/api/actions/add-section'));
  await row.getByRole('button',{name:'Add',exact:true}).click();
  await data(await request);
  const total=plans.reduce((n,c)=>n+c.credits,0)+credits;
  plans.push({crn,credits,total});
  await p.reload();
  await p.getByText(total+' of 16',{exact:true}).waitFor();
 }
 const before=await view('register?semester=SP27');
 for(const dept of['ECON','BIO','ENG','']){
  await p.locator('select[name=dept]').selectOption(dept);
  await p.waitForFunction(d=>document.querySelector('select[name=dept]')?.value===d,dept);
  const after=await view('register?semester=SP27&dept='+dept);
  assert.deepEqual(after.blocks.find(b=>b.type==='stats'),before.blocks.find(b=>b.type==='stats'));
  assert.deepEqual(after.blocks.find(b=>b.title==='My Spring 2027 registration'),before.blocks.find(b=>b.title==='My Spring 2027 registration'));
 }
 await p.locator('select[name=unmet]').selectOption('1');
 await p.waitForURL(/unmet=1/);
 await p.locator('select[name=unmet]').selectOption('');
 await p.waitForFunction(()=>document.querySelector('select[name=unmet]')?.value==='');
 assert.deepEqual((await view('register?semester=SP27')).blocks,before.blocks);
 const final=(await view('degree-audit')).blocks.find(b=>b.type==='degree-audit').audit;
 assert.equal(final.degree_requirements.status,'Rules unavailable');
 assert.equal(final.credits.earned_provisional,0);
 await p.goto(base+'/#degree-audit');
 await p.getByText('Rules unavailable',{exact:true}).first().waitFor();
 const snapshot=sql('SELECT * FROM Student_History WHERE student_ID='+id+';SELECT * FROM Enrollment WHERE student_ID='+id+' ORDER BY CRN');
 await p.reload();
 assert.equal(sql('SELECT * FROM Student_History WHERE student_ID='+id+';SELECT * FROM Enrollment WHERE student_ID='+id+' ORDER BY CRN'),snapshot);
 writeFileSync(process.env.REGISTER_EVIDENCE_DIR ? require('node:path').join(process.env.REGISTER_EVIDENCE_DIR,'missing-rules-fulltime-result.json') : __dirname+'/../../missing-rules-fulltime-result.json',JSON.stringify({id,major:'ECON-BS',target:'Rules unavailable',earned:0,plans},null,2)+'\n');
 console.log('PASS: Admin-created Economics student '+id+' reached 13 credits through labeled Gen Ed options; missing program credit rules remained Rules unavailable after refresh; filters preserved registrations and totals.');
 }finally{await browser.close();}
}
run().catch(e=>{console.error(e);process.exitCode=1;});
