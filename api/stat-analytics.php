<?php
// Institutional analytics: fixed aggregate templates, no academic write operations.
declare(strict_types=1);
class StatAccessError extends RuntimeException {}
require_once __DIR__.'/stat-grade-disclosure.php';
require_once __DIR__.'/stat-synthetic-policy.php';
const STAT_REPORTS = [
 'enrollment'=>['Student Enrollment','Distinct observed registrations, current profile classifications and current declared-program memberships.'],
 'courses'=>['Course Analytics','Section registrations and capacity, not applications or unmet demand.'],
 'outcomes'=>['Academic Outcomes','Validated posted attempts and distinct earned credits; not cumulative student GPA.'],
 'progression'=>['Progression & Retention','Current earned-credit standing and observed registration continuation, not official retention.'],
 'faculty'=>['Faculty & Departments','Current faculty classifications and recorded departmental affiliations.'],
];
function statAccess(array $user, bool $manager=false): string {
 if (($user['role']??'')!=='StatDept') throw new StatAccessError('Only authorized Stat Department members may use analytics.');
 $row=one('SELECT access_Level FROM Stat_Dept_Member WHERE stat_dept_ID=?',[(int)$user['id']]);
 $mode=match($row['access_Level']??''){'Aggregate','Aggregate Analyst'=>'Aggregate Analyst','Institutional Research Manager'=>'Institutional Research Manager',default=>null};
 if (!$mode || ($manager && $mode!=='Institutional Research Manager')) throw new StatAccessError('Institutional Research Manager access is required for report management.');
 return $mode;
}
// A server whose own config file marks its database as fictional demonstration data shows every
// calculated statistic in full: no small-group suppression and no publication step for reports.
// Off by default, so any other deployment keeps the disclosure policy below. Logins and roles are unchanged.
function statFictionalDemo():bool {return (config()['fictional_demo_data']??false)===true;}
function statPolicy():array {
 if(statFictionalDemo())return ['configured'=>true,'k'=>1,'proposed'=>false,'synthetic_verified'=>true,'mode'=>'fictional-demo-data','note'=>'Fictional demonstration data: every calculated statistic is shown in full.'];
 try{$r=one('SELECT minimum_Cell_Size AS k,is_Proposed AS proposed,policy_Note AS note FROM Stat_Analytics_Policy WHERE policy_ID=1');}
 catch(PDOException $e){if($e->getCode()!=='42S02')throw$e;$r=null;}
 if($r&&(!is_numeric($r['k'])||(int)$r['k']<2))$r=null;
 if($r&&statSyntheticVerified())return ['configured'=>true,'k'=>1,'proposed'=>(bool)$r['proposed'],'synthetic_verified'=>true,'mode'=>'synthetic-demo-aggregate','note'=>'Synthetic demonstration data. Aggregate figures are shown without small-group suppression in this verified local fixture.'];
 return $r?['configured'=>true,'k'=>(int)$r['k'],'proposed'=>(bool)$r['proposed'],'note'=>$r['note']]:['configured'=>false,'k'=>null,'proposed'=>true,'note'=>'Disclosure policy unavailable. Sensitive values and exports remain unavailable until configured.'];
}
function statParams(array $q,bool $department=true,bool $course=false):array {
 foreach($q as$key=>$value)if(!in_array($key,['semester','dept','course','report'],true)||!is_string($value)||strlen($value)>80)fail('Choose valid analytics filters.');
 $terms=rows('SELECT semester_ID,semester_Name,start_Date,end_Date FROM Semester ORDER BY start_Date');
 $semester=$q['semester']??(currentSemester()['id']??($terms[0]['semester_ID']??''));
 if(!in_array($semester,array_column($terms,'semester_ID'),true))fail('Choose a catalog semester.');
 $dept=$q['dept']??'';$code=$q['course']??'';
 if(!$department&&$dept!=='')fail('Student headcounts use institution-wide cohorts; department comparisons are available in the tables without narrow person-level drilldowns.');
 if($dept!==''&&!one('SELECT dept_ID FROM Department WHERE dept_ID=?',[$dept]))fail('Choose a catalog department.');
 if(!$course&&$code!=='')fail('Course filtering is available on Course Analytics only.');
 if($code!==''&&!one('SELECT course_ID FROM Course WHERE course_ID=?',[$code]))fail('Choose a catalog course.');
 return ['semester'=>$semester,'dept'=>$dept,'course'=>$code,'terms'=>$terms];
}
function statFilters(array $p,bool $department=true,bool $course=false):array {
 $f=[['name'=>'semester','label'=>'Semester','value'=>$p['semester'],'options'=>array_map(fn($r)=>[$r['semester_ID'],$r['semester_Name']],$p['terms'])]];
 if($department)$f[]=['name'=>'dept','label'=>'Department','value'=>$p['dept'],'options'=>[['','All departments'],...array_map(fn($r)=>[$r['dept_ID'],$r['dept_Name']],rows('SELECT dept_ID,dept_Name FROM Department ORDER BY dept_Name'))]];
 if($course)$f[]=['name'=>'course','label'=>'Course','value'=>$p['course'],'options'=>[['','All courses'],...array_map(fn($r)=>[$r['course_ID'],$r['course_ID'].' · '.$r['course_Name']],rows('SELECT course_ID,course_Name FROM Course ORDER BY course_ID'))]];
 return ['type'=>'filters','filters'=>$f,'clearParams'=>['semester'=>$p['semester']],'clearDisabled'=>$p['dept']===''&&$p['course']===''];
}
function statTable(string $title,array $columns,array $records,string $note=''):array {return ['type'=>'table','title'=>$title,'columns'=>$columns,'rows'=>array_values($records),'note'=>$note,'sortable'=>true];}
function statMessage(string $title,string $message):array{return ['type'=>'ir-note','title'=>$title,'message'=>$message];}
function statProtect(array $rows,?int $k,string $n='_n',string $group='_group'):array {
 // Mask whole sensitive rows; one additional row per partition prevents single-cell subtraction.
 $groups=[];foreach($rows as$i=>$r){$groups[$r[$group]??'all'][]=$i;$rows[$i]['_hide']=($r['_hide']??false)||($k===null?($r[$n]>0):($r[$n]>0&&$r[$n]<$k));}
 foreach($groups as$indices){$hidden=array_filter($indices,fn($i)=>$rows[$i]['_hide']);if(count($hidden)!==1)continue;
  $others=array_values(array_filter($indices,fn($i)=>!$rows[$i]['_hide']&&$rows[$i][$n]>0));
  usort($others,fn($a,$b)=>$rows[$b][$n]<=>$rows[$a][$n]);if($others)$rows[$others[0]]['_hide']=true;
 }
 return $rows;
}
function statCell(mixed $value,bool $hidden):mixed{return $hidden?'Withheld for privacy':$value;}
function statData():array {
 static $d;if($d!==null)return$d;
 $d=['as_of'=>one('SELECT CURDATE() AS d')['d'],'students'=>rows("SELECT s.student_ID id,s.major_ID major,s.student_Type level,s.student_Year stored_year,CASE s.student_Type WHEN 'Undergraduate' THEN ug.undergraduate_Student_Type ELSE gr.graduate_Student_Type END load_status FROM Student s LEFT JOIN Undergraduate_Student ug USING(student_ID) LEFT JOIN Graduate_Student gr USING(student_ID)"),
 'majors'=>rows('SELECT m.major_ID,m.major_Name,m.dept_ID,(SELECT c.course_Type FROM Major_Course_Requirement r JOIN Course c USING(course_ID) WHERE r.major_ID=m.major_ID LIMIT 1) level FROM Major m ORDER BY m.major_Name'),'departments'=>rows('SELECT dept_ID,dept_Name FROM Department ORDER BY dept_Name'),
 'memberships'=>rows('SELECT student_ID,major_ID FROM Student_Major'),
 'registrations'=>rows('SELECT e.student_ID,cs.CRN,cs.semester_ID,cs.course_ID,c.dept_ID FROM Enrollment e JOIN Course_Section cs USING(CRN) JOIN Course c ON c.course_ID=cs.course_ID'),
 'sections'=>rows('SELECT cs.CRN,cs.course_ID,c.course_Name,c.dept_ID,cs.section_No,cs.semester_ID,cs.max_Seats,cs.available_Seats,(SELECT COUNT(*) FROM Enrollment e WHERE e.CRN=cs.CRN) registered FROM Course_Section cs JOIN Course c USING(course_ID) ORDER BY cs.course_ID,cs.section_No,cs.CRN')];
 $connection=db();$ownsSnapshot=!$connection->inTransaction();
 if($ownsSnapshot){$connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');$connection->beginTransaction();}
 try {
 $history=rows("SELECT h.student_ID,h.CRN crn,h.course_ID code,c.course_Name title,c.course_Credits credits,h.grade,(h.grade LIKE 'A%') band_A,(h.grade LIKE 'B%') band_B,(h.grade LIKE 'C%') band_C,(h.grade LIKE 'D%') band_D,(h.grade='F') band_F,h.semester_ID semester_id,sem.semester_Name semester,sem.start_Date term_start,cs.course_ID section_course,cs.semester_ID section_semester,e.course_ID enrollment_course,e.grade enrollment_grade,c.dept_ID dept_ID,sc.dept_ID legacy_dept,".GPA_POINTS." points FROM Student_History h LEFT JOIN Course c ON c.course_ID=h.course_ID LEFT JOIN Course_Section cs ON cs.CRN=h.CRN LEFT JOIN Course sc ON sc.course_ID=cs.course_ID LEFT JOIN Semester sem ON sem.semester_ID=h.semester_ID LEFT JOIN Enrollment e ON e.CRN=h.CRN AND e.student_ID=h.student_ID ORDER BY sem.start_Date,h.CRN");
 $d['historical_grade_sql']=statHistoricalGradeSql();
 if($ownsSnapshot)$connection->commit();
 }catch(Throwable$e){if($ownsSnapshot&&$connection->inTransaction())$connection->rollBack();throw$e;}
 $d['history']=$history;$byStudent=[];foreach($history as$r)$byStudent[$r['student_ID']][]=$r;
 $d['earned']=[];foreach($d['students']as$s){[, $earned]=evaluateTranscriptCredits($byStudent[$s['id']]??[],$d['as_of']);$d['earned'][$s['id']]=array_sum($earned);}
 $d['valid']=statValidateHistory($history,$d['as_of']);return$d;
}
function statValidateHistory(array $history,string $asOf):array {
 usort($history,fn($a,$b)=>strcmp((string)$a['term_start'],(string)$b['term_start'])?:($a['crn']<=>$b['crn']));
 $valid=$seen=[];foreach($history as$r){$rank=auditGradeRank($r['grade']);if(transcriptCreditIssue($r,$asOf,$rank)!==null)continue;$r['new_credits']=0;if($rank>0&&!isset($seen[$r['student_ID']][$r['code']])){$r['new_credits']=(int)$r['credits'];$seen[$r['student_ID']][$r['code']]=true;}$valid[]=$r;}return$valid;
}
function statSectionRows(array $p,array $policy):array {
 $d=statData();$all=[];foreach($d['sections']as$r)$all[]=$r+['_n'=>(int)$r['registered'],'_group'=>$r['semester_ID'].'/'.$r['dept_ID']];
 $all=statProtect($all,$policy['k']);return array_values(array_filter($all,fn($r)=>$r['semester_ID']===$p['semester']&&($p['dept']===''||$r['dept_ID']===$p['dept'])&&($p['course']===''||$r['course_ID']===$p['course'])));
}
// Shared conservative parent-margin rule: filtered views must retain canonical masks.
function statOccupancyHidden(array $sections):bool {
 return (bool)array_filter($sections,static fn($r)=>$r['_hide']);
}
function statOccupancyNote():array {
 if(statPolicy()['synthetic_verified']??false)return statMessage('Reporting scope','Synthetic demonstration data. Occupied seats count registrations; utilization is registrations divided by offered seats.');
 return statMessage('Seat occupancy and utilization','Under the proposed disclosure policy, occupied seats and utilization remain withheld for privacy when any contributing section is protected, including complementary cells. Capacity stays visible. Registration totals, remaining seats and percentages use the same protection across reports and CSV exports to prevent subtraction from revealing protected enrollments.');
}
function statCourseBlocks(array $p,array $policy,bool $legacy=false):array {
 $rs=statSectionRows($p,$policy);$n=count($rs);$capacity=array_sum(array_column($rs,'max_Seats'));$occupied=array_sum(array_column($rs,'registered'));$hide=statOccupancyHidden($rs);
 $items=[['Sections',$n],['Offered seats',$capacity],['Occupied seats',statCell($occupied,$hide)],['Available seats',statCell($capacity-$occupied,$hide)],['Seat utilization',statCell($capacity?round(100*$occupied/$capacity,1).'%':'No offered seats',$hide)],['Full sections',statCell(count(array_filter($rs,fn($r)=>(int)$r['registered']>=(int)$r['max_Seats'])),$hide)],['Low-enrollment sections (<5)',statCell(count(array_filter($rs,fn($r)=>(int)$r['registered']<5)),$hide)],['Average registrations / section',statCell($n?round($occupied/$n,2):'No sections',$hide)]];
 $rows=[];foreach($rs as$r)$rows[]=[$r['CRN'],$r['course_ID'],$r['course_Name'],$r['section_No'],statCell((int)$r['registered'],$r['_hide']),(int)$r['max_Seats'],statCell((int)$r['available_Seats'],$r['_hide']),statCell($r['max_Seats']?round(100*$r['registered']/$r['max_Seats'],1).'%':'—',$r['_hide'])];
 $depts=[];foreach(statData()['departments']as$dept){$ss=array_filter($rs,fn($r)=>$r['dept_ID']===$dept['dept_ID']);$protected=(bool)array_filter($ss,fn($r)=>$r['_hide']);$depts[]=[$dept['dept_Name'],count($ss),array_sum(array_column($ss,'max_Seats')),statCell(array_sum(array_column($ss,'registered')),$protected)];}
 $blocks=[stats($items),statOccupancyNote(),statTable($legacy?'Enrollment Counts — Sections':'Section enrollment and capacity',['CRN','Course','Title','Section','Registered','Max seats','Available','Utilization'],$rows,'One row per lecture section; linked labs do not create another student or credit award. Registered is Enrollment rows.'.(($policy['synthetic_verified']??false)?' Synthetic aggregate counts are displayed.':' Registered counts, available seats and derived values are withheld together for privacy; capacity remains public.')),statTable('Offered sections by department',['Department','Sections','Capacity','Registrations'],$depts),statChart('Registration comparison by department',$depts,0,3),statMessage('Excess demand unavailable','Observed registrations and full sections do not measure unmet demand. No waitlist or reliable rejected-attempt dataset is available.')];
 if(!$rs)$blocks[]=statMessage('No matching sections','No offered sections match these filters. Clear the department/course filters or choose another semester.');return$blocks;
}
function statChart(string $title,array $rows,int $label,int $value):array{return ['type'=>'ir-chart','title'=>$title,'series'=>array_map(fn($r)=>['label'=>(string)$r[$label],'value'=>$r[$value]],$rows)];}
function statStudentBlocks(array $p,array $policy):array {
 $d=statData();$set=[];foreach($d['registrations']as$r)if($r['semester_ID']===$p['semester'])$set[$r['student_ID']]=true;
 $students=array_values(array_filter($d['students'],fn($s)=>isset($set[$s['id']])));$blocks=[];
 foreach(['Academic level'=>['Undergraduate','Graduate'],'Recorded load classification'=>['Full-time','Part-time','Unknown'],'Current earned-credit standing'=>['Freshman','Sophomore','Junior','Senior','Graduate','Unknown']]as$title=>$categories){
  $counts=array_fill_keys($categories,0);foreach($students as$s){$key=match($title){'Academic level'=>$s['level'],'Recorded load classification'=>$s['load_status']??'Unknown',default=>$s['level']==='Graduate'?'Graduate':undergraduateClassYear($d['earned'][$s['id']])};$counts[$key]=($counts[$key]??0)+1;}
  $records=statProtect(array_map(fn($name,$count)=>['label'=>$name,'_n'=>$count,'_group'=>$title==='Current earned-credit standing'?($name==='Graduate'?'Graduate':'Undergraduate'):'all'],array_keys($counts),$counts),$policy['k']);$table=array_map(fn($r)=>[$r['label'],statCell($r['_n'],$r['_hide'])],$records);
  $blocks[]=statTable($title,['Category','Distinct registered students'],$table,'Distinct students observed in Enrollment for this semester, joined to CURRENT profile/load/major records. Standing uses posted earned credits evaluated at database date '.$d['as_of'].'; not a historical census. Graduate standing is not derived from undergraduate credits.');
  if($title==='Academic level')$blocks[]=statChart('Registered students by level',$table,0,1);
 }
 $primary=$membership=[];foreach($d['majors']as$m){$primary[]=['label'=>$m['major_Name'],'dept'=>$m['dept_ID'],'_group'=>$m['level']??'Unknown','_n'=>count(array_filter($students,fn($s)=>$s['major']===$m['major_ID']))];$membership[]=['label'=>$m['major_Name'],'_n'=>count(array_filter($d['memberships'],fn($r)=>$r['major_ID']===$m['major_ID']))];}
 $primary=statProtect($primary,$policy['k']);$membership=statProtect($membership,$policy['k']);
 $rows=array_map(fn($r)=>[$r['label'],statCell($r['_n'],$r['_hide'])],$primary);$blocks[]=statTable('Registered students by current primary major',['Major','Students'],$rows,'Each student counted once by current Student.major_ID; all catalog majors, including zero, retained. Missing primary majors are reported separately.');$blocks[]=statChart('Primary-major enrollment comparison',$rows,0,1);
 $missing=count(array_filter($students,fn($s)=>!in_array($s['major'],array_column($d['majors'],'major_ID'),true)));if($missing)$blocks[]=statMessage('Unassigned primary program',statCell($missing,$policy['k']===null||$missing<$policy['k']).' registered profiles have no matching primary major.');
 $blocks[]=statTable('Current program memberships — legacy Students per major',['Major','Students'],array_map(fn($r)=>[$r['label'],statCell($r['_n'],$r['_hide'])],$membership),'Preserved legacy COUNT(Student_Major.student_ID), across all current declarations, independent of semester. A double major contributes two program memberships; this column is not additive headcount.');
 $protectedMajorDepartments=[];foreach($primary as$r)if($r['_hide'])$protectedMajorDepartments[$r['dept']]=true;
 $dept=[];$majorIndex=array_column($d['majors'],null,'major_ID');foreach($d['departments']as$r)$dept[]=['label'=>$r['dept_Name'],'_hide'=>isset($protectedMajorDepartments[$r['dept_ID']]),'_n'=>count(array_filter($students,fn($s)=>($majorIndex[$s['major']]['dept_ID']??null)===$r['dept_ID']))];$dept=statProtect($dept,$policy['k']);
 $blocks[]=statTable('Registered students by current primary-major department',['Department','Students'],array_map(fn($r)=>[$r['label'],statCell($r['_n'],$r['_hide'])],$dept),'One primary-major department per student; secondary majors are excluded from this headcount. Declaration memberships remain available above.');
 $total=count($set);$small=$policy['k']===null?($total>0):($total>0&&$total<$policy['k']);
 array_unshift($blocks,stats([['Distinct semester registrants',statCell($total,$small)],['Course registrations',statCell(count(array_filter($d['registrations'],fn($r)=>$r['semester_ID']===$p['semester'])),$small||statOccupancyHidden(statSectionRows($p,$policy)))]]));
 $blocks[]=statOccupancyNote();
 $blocks[]= ['type'=>'ir-links','links'=>[['id'=>'enrollment-counts','label'=>'Enrollment Counts — section-level detail'],['id'=>'ir-progression','label'=>'Observed term comparisons and standing']]];
 return$blocks;
}
function statOutcomeRecords(bool $validated,array $policy):array {
 $d=statData();$source=$validated?$d['valid']:$d['history'];$groups=[];$people=[];
 foreach($source as$r){$dept=$validated?$r['dept_ID']:$r['legacy_dept'];if($dept===null)continue;$key=$r['semester_id'].'/'.$dept;
  $groups[$key]??=['semester'=>$r['semester_id'],'dept'=>$dept,'n'=>0,'points'=>0,'attempted'=>0,'passed'=>0,'earned'=>0,'A'=>0,'B'=>0,'C'=>0,'D'=>0,'F'=>0];$g=&$groups[$key];$g['n']++;$g['points']+=(float)$r['points'];$g['attempted']+=(int)$r['credits'];$rank=auditGradeRank($r['grade']);if($rank!==null&&$rank>0)$g['passed']+=(int)$r['credits'];$g['earned']+=(int)($r['new_credits']??0);$band=substr((string)$r['grade'],0,1);if(isset($g[$band])&&($validated||$band!=='F'||$r['grade']==='F'))$g[$band]++;$people[$key][$r['student_ID']]=true;unset($g);
 }
 $evidence=statGradeEvidence($source,fn($r)=>$r['semester_id'].'/'.($validated?$r['dept_ID']:$r['legacy_dept']));
 $rows=[];foreach($groups as$key=>$r){$e=$evidence[$key];$rows[]=$r+$e+['_n'=>count($people[$key]),'_hide'=>statGradePrimaryHidden($e,$policy['k']),'_group'=>$r['semester']];}
 return statProtectGradeRemainders($rows,$policy['k']);
}
function statCourseOutcomeRecords(array $policy):array {
 $groups=$people=[];foreach(statData()['valid']as$r){$key=$r['semester_id'].'/'.$r['code'];$groups[$key]??=['semester'=>$r['semester_id'],'dept'=>$r['dept_ID'],'code'=>$r['code'],'title'=>$r['title'],'n'=>0,'F'=>0,'points'=>0,'A'=>0,'B'=>0,'C'=>0,'D'=>0];$g=&$groups[$key];$g['n']++;$g['points']+=(float)$r['points'];$band=substr($r['grade'],0,1);if(isset($g[$band]))$g[$band]++;$people[$key][$r['student_ID']]=true;unset($g);}
 $evidence=statGradeEvidence(statData()['valid'],fn($r)=>$r['semester_id'].'/'.$r['code']);
 $records=[];foreach($groups as$key=>$r){$e=$evidence[$key];$records[]=$r+$e+['_n'=>count($people[$key]),'_hide'=>statGradePrimaryHidden($e,$policy['k']),'_group'=>$r['semester'].'/'.$r['dept']];}
 return statProtectGradeRemainders($records,$policy['k']);
}
function statOutcomeBlocks(array $p,array $policy):array {
 $d=statData();[$legacyPlan,$canonical,$courseRecords]=statOutcomeReleasePlan($policy);$rows=[];$distribution=[];
 foreach($d['departments']as$dept){if($p['dept']!==''&&$dept['dept_ID']!==$p['dept'])continue;$part=array_values(array_filter($canonical,fn($r)=>$r['dept']===$dept['dept_ID']&&$r['semester']===$p['semester']));$n=array_sum(array_column($part,'n'));$hidden=(bool)array_filter($part,fn($r)=>$r['_hide']);$sum=fn($key)=>array_sum(array_column($part,$key));$avg=$n?round($sum('points')/$n,2):'—';
  $rows[]=[$dept['dept_Name'],statCell($n,$hidden),statCell($avg,$hidden),...array_map(fn($k)=>statCell($sum($k),$hidden),['A','B','C','D','F']),statCell($sum('attempted'),$hidden),statCell($sum('passed'),$hidden),statCell($sum('earned'),$hidden),statCell($n?round(100*$sum('F')/$n,1).'%':'—',$hidden)];$distribution[]=[$dept['dept_Name'],statCell($sum('F'),$hidden)];
 }
 // Historical totals use their own ALL-TIME disclosure cohort, not inherited fine-grain masks.
 $legacyRows=[];foreach($legacyPlan['departments']as$r){$h=$r['_hide'];$legacyRows[]=[$r['label'],statCell((int)$r['n'],$h),statCell($r['n']?(float)$r['average']:'—',$h),...array_map(fn($band)=>statCell((int)$r[$band],$h),['A','B','C','D','F'])];}
 $r=$legacyPlan['total'];$h=$r['_hide'];$legacyRows[]=['All departments',statCell((int)$r['n'],$h),statCell($r['n']?$r['average']:'—',$h),...array_map(fn($band)=>statCell((int)($r[$band]??0),$h),['A','B','C','D','F'])];

 $courseRows=[];foreach($courseRecords as$r){if($r['semester']!==$p['semester']||($p['dept']!==''&&$r['dept']!==$p['dept']))continue;$h=$r['_hide'];$courseRows[]=[$r['code'],$r['title'],statCell($r['n'],$h),statCell($r['n']-$r['F'],$h),statCell($r['F'],$h),statCell(round(100*$r['F']/$r['n'],1).'%',$h),statCell(round($r['points']/$r['n'],2),$h)];}
 return[statTable('Validated academic outcomes',['Department','Graded attempts','Mean grade points','A','B','C','D','F','Graded attempted credits','Passed attempt credits','New distinct earned credits','Failure rate'],$rows,'Recognized, reconciled posted history evaluated at database date '.$d['as_of'].'. F is an attempted failure; above-F is a passing credit, not necessarily a program minimum. Repeats remain attempts; earned credit belongs once to the earliest valid passing term. Unsupported, inconsistent and future/unposted records are excluded. Not cumulative GPA.'),statChart('Failure attempts by department',$distribution,0,1),statTable('Course failure-rate comparison',['Course','Title','Graded attempts','Pass attempts','Fail attempts','Failure rate','Mean grade points'],$courseRows,'Validated posted attempts only. No approved high-failure cutoff is assumed. This is not unmet demand, cumulative GPA or an instructor evaluation.'),statTable('Grades by department — stored history (legacy)',['Department','Grades','Avg grade points','A','B','C','D','F'],$legacyRows,'Preserved ALL-TIME original calculation, independent of filters; not validated completions or cumulative student GPA. Unsupported grades follow the legacy CASE default of zero; validated measures above exclude them. All catalog departments, including zero, remain.'),statMessage('Withdrawals and exclusions','No documented withdrawal coding exists. A withdrawal rate and high-withdrawal classification are unavailable. Invalid/future/unsupported records are excluded from validated results; no unsupported completion rate is invented.'),statMessage('Cumulative GPA and graduation','An historical attempt mean is not average student cumulative GPA. Degree awards, graduation cohorts and official completion rates are unavailable.')];
}
function statProgressionBlocks(array $p,array $policy):array {
 $d=statData();$terms=$p['terms'];$index=array_search($p['semester'],array_column($terms,'semester_ID'),true);$prior=$index>0?$terms[$index-1]:null;
 $current=$previous=[];foreach($d['registrations']as$r){if($r['semester_ID']===$p['semester'])$current[$r['student_ID']]=true;if($prior&&$r['semester_ID']===$prior['semester_ID'])$previous[$r['student_ID']]=true;}
 $records=[['label'=>'Observed in both terms','_n'=>count(array_intersect_key($current,$previous))],['label'=>'Prior term only (not observed now)','_n'=>count(array_diff_key($previous,$current))],['label'=>'Selected term only (not necessarily new entrants)','_n'=>count(array_diff_key($current,$previous))]];
 $records=statProtect($records,$policy['k']);if(array_filter($records,fn($r)=>$r['_hide']))foreach($records as&$record){if($record['_n']>0)$record['_hide']=true;}unset($record);$rows=array_map(fn($r)=>[$r['label'],statCell($r['_n'],$r['_hide'])],$records);
 $blocks=[statMessage('Official retention and graduation unavailable','No approved entering-cohort definitions, official census snapshots, degree-award records or historical major/load snapshots exist. Absence of registration does not establish dropout or graduation.')];
 if($prior)$blocks[]=statTable('Observed registration continuation: '.$prior['semester_Name'].' → '.$terms[$index]['semester_Name'],['Observation','Distinct students'],$rows,'Any recorded Enrollment row establishes observation. This is a current database observation, not an official retention rate. No names/IDs or unsupported percentages are released.');
 else$blocks[]=statMessage('Earlier term unavailable','No earlier catalog term exists for this comparison.');
 foreach(statStudentBlocks($p,$policy)as$b)if(($b['title']??'')==='Current earned-credit standing')$blocks[]=$b;
 return$blocks;
}
function statFacultyBlocks(array $p):array {
 $rows=[];foreach(rows('SELECT dept_ID,dept_Name FROM Department ORDER BY dept_Name')as$d){$r=one("SELECT COUNT(DISTINCT f.faculty_ID) n,COUNT(DISTINCT CASE WHEN f.faculty_Type='Full-time' THEN f.faculty_ID END) ft,COUNT(DISTINCT CASE WHEN f.faculty_Type='Part-time' THEN f.faculty_ID END) pt FROM Faculty_Department fd JOIN Faculty f USING(faculty_ID) WHERE fd.dept_ID=?",[$d['dept_ID']]);$s=one('SELECT COUNT(*) n FROM Course_Section cs JOIN Course c USING(course_ID) WHERE cs.semester_ID=? AND c.dept_ID=?',[$p['semester'],$d['dept_ID']]);$rows[]=[$d['dept_Name'],(int)$r['n'],(int)$r['ft'],(int)$r['pt'],(int)$s['n']];}
 return[statTable('Faculty and departmental offerings',['Department','Faculty memberships','Full-time','Part-time','Semester sections'],$rows,'Current Faculty_Department memberships, not unique institutional faculty headcount if a person belongs to multiple departments. All catalog departments retained. Department activity means recorded section offerings, not an active/inactive flag.'),statChart('Sections offered by department',$rows,0,4)];
}
function statOverviewBlocks(array $p,array $policy):array {
 $d=statData();$gradePlan=statOutcomeReleasePlan($policy)[0];$legacy=['n'=>$gradePlan['total']['n'],'avg'=>$gradePlan['total']['average']];$hidden=$gradePlan['total']['_hide'];
 $counts=one("SELECT SUM(faculty_Type='Full-time') ft,SUM(faculty_Type='Part-time') pt FROM Faculty");
 $profiles=statProtect([['label'=>'Undergraduate','_n'=>count(array_filter($d['students'],fn($s)=>$s['level']==='Undergraduate'))],['label'=>'Graduate','_n'=>count(array_filter($d['students'],fn($s)=>$s['level']==='Graduate'))]],$policy['k']);
 $loads=[];foreach(['Full-time','Part-time','Unknown']as$l)$loads[]=['label'=>$l,'_n'=>count(array_filter($d['students'],fn($s)=>($s['load_status']??'Unknown')===$l))];$loads=statProtect($loads,$policy['k']);$sections=statSectionRows($p,$policy);$occupied=array_sum(array_column($sections,'registered'));$capacity=array_sum(array_column($sections,'max_Seats'));$hide=statOccupancyHidden($sections);
 $term=array_values(array_filter($d['registrations'],fn($r)=>$r['semester_ID']===$p['semester']));$n=count(array_unique(array_column($term,'student_ID')));$tiny=$n>0&&($policy['k']===null||$n<$policy['k']);$termName=array_column($p['terms'],'semester_Name','semester_ID')[$p['semester']];
 $termIds=array_fill_keys(array_column($term,'student_ID'),true);$level=[];foreach(['Undergraduate','Graduate']as$l)$level[]=['label'=>$l,'_n'=>count(array_filter($d['students'],fn($s)=>$s['level']===$l&&isset($termIds[$s['id']])) )];$level=statProtect($level,$policy['k']);
 $blocks=[statMessage('Metric scope','Institution profile counts and the familiar legacy overall grade average are current/all-time snapshots. Semester activity is separate; no official historical census is implied.'),stats([['Overall grade average (all departments)',statCell($legacy['n']?number_format((float)$legacy['avg'],2).' / 4.00':'—',$hidden)],['Undergraduate students',statCell($profiles[0]['_n'],$profiles[0]['_hide'])],['Graduate students',statCell($profiles[1]['_n'],$profiles[1]['_hide'])],['Full-time faculty',(int)$counts['ft']],['Part-time faculty',(int)$counts['pt']],['Full-time student profiles',statCell($loads[0]['_n'],$loads[0]['_hide'])],['Part-time student profiles',statCell($loads[1]['_n'],$loads[1]['_hide'])],['Unknown load profiles',statCell($loads[2]['_n'],$loads[2]['_hide'])]]),stats([[$termName.' sections',count($sections)],[$termName.' seats filled',statCell($occupied.' of '.$capacity,$hide)],['Seat utilization',statCell($capacity?round(100*$occupied/$capacity,1).'%':'No offered seats',$hide)],['Distinct registered students',statCell($n,$tiny||(bool)array_filter($level,fn($r)=>$r['_hide']))],['Registered undergraduates',statCell($level[0]['_n'],$level[0]['_hide'])],['Registered graduates',statCell($level[1]['_n'],$level[1]['_hide'])],['Catalog majors',count($d['majors'])],['Catalog minors',(int)one('SELECT COUNT(*) n FROM Minor')['n']],['Catalog departments',count($d['departments'])],['Departments offering sections',count(array_unique(array_column($sections,'dept_ID')))]]),statMessage('Grade-average definition','The preserved overall grade average is the original unweighted mean across ALL stored historical attempts. It is not mean student cumulative GPA. Use Academic Outcomes for reconciled posted-attempt and once-per-course credit measures.')];
 foreach(statStudentBlocks($p,$policy)as$b)if(($b['title']??'')==='Primary-major enrollment comparison')$blocks[]=$b;
 $blocks[]=statOccupancyNote();
 $blocks[]=['type'=>'ir-links','links'=>[['id'=>'student-enrollment','label'=>'Students per major and department →'],['id'=>'academic-outcomes','label'=>'Grades by department →'],['id'=>'enrollment-counts','label'=>'Enrollment Counts →']]];return$blocks;
}
function statLog(array $u,string $key,string $action,array $p,int $rows):void {
 statCloseSyntheticSnapshot();
 try{run('INSERT INTO Stat_Report_Log(stat_dept_ID,report_Key,action,filters_JSON,displayed_Rows,suppression_Threshold) VALUES(?,?,?,?,?,?)',[(int)$u['id'],$key,$action,json_encode(array_intersect_key($p,array_flip(['semester','dept','course']))),$rows,statPolicy()['k']]);}
 catch(PDOException $e){if($e->getCode()!=='42S02')throw$e;}
}
function statDefinition(string $key):array {
 if(!isset(STAT_REPORTS[$key]))fail('Choose an authorized report template.');
 try{$r=one('SELECT * FROM Stat_Report_Definition WHERE report_Key=?',[$key]);}catch(PDOException $e){if($e->getCode()!=='42S02')throw$e;$r=null;}
 return$r??['report_Key'=>$key,'report_Title'=>STAT_REPORTS[$key][0],'description'=>STAT_REPORTS[$key][1],'publication_State'=>statFictionalDemo()?'Published':'Draft','revision'=>0];
}
// Whether analysts may generate and export a report. The class site (fictional data) has no publication
// step, so a stored Draft does not block it there; the stored state is unchanged for the Manager's form.
function statReportReleased(array $definition):bool {return $definition['publication_State']==='Published'||statFictionalDemo();}
function statGenerate(string $key,array $p,array $policy):array{return match($key){'enrollment'=>statStudentBlocks($p,$policy),'courses'=>statCourseBlocks($p,$policy),'outcomes'=>statOutcomeBlocks($p,$policy),'progression'=>statProgressionBlocks($p,$policy),'faculty'=>statFacultyBlocks($p),default=>throw new RuleError('Unknown report template.')};}
function statReportingDates():array {
 $socket=getenv('DB_SOCKET')?:'';
 $demo=getenv('CAMPUS_STAT_DEMO')==='1'||(str_contains($socket,'/campus-student-review-db.')&&is_file(dirname($socket).'/statdept-owner.json'));
 return ['evaluation_date'=>statData()['as_of'],'generated_at'=>(new DateTimeImmutable('now',new DateTimeZone('America/New_York')))->format(DATE_ATOM),'demo'=>$demo];
}
function statPage(array $u,array $q,string $key):array {
 $mode=statAccess($u);$p=statParams($q,in_array($key,['courses','outcomes'],true),$key==='courses');$policy=statPolicy();
 $title=$key==='overview'?'Institutional Overview':STAT_REPORTS[$key][0];$blocks=[statFilters($p,in_array($key,['courses','outcomes'],true),$key==='courses'),statMessage(($policy['synthetic_verified']??false)?'Reporting scope':($policy['proposed']?'Proposed disclosure policy':'Disclosure policy'),$policy['note'].(($policy['synthetic_verified']??false)?' Current profiles are not historical census records.':' Values and related totals are withheld for privacy before filters. Current profiles are not historical census records.')) + ['compact'=>true]];
 $content=$key==='overview'?statOverviewBlocks($p,$policy):statGenerate($key,$p,$policy);$blocks=[...$blocks,...$content];statLog($u,$key,'Generate',$p,array_sum(array_map(fn($b)=>count($b['rows']??[]),$content)));
 return['title'=>$title,'subtitle'=>$mode.' · '.array_column($p['terms'],'semester_Name','semester_ID')[$p['semester']],'reporting_dates'=>statReportingDates(),'disclosure_policy'=>['proposed'=>$policy['proposed'],'configured'=>$policy['configured'],'synthetic_verified'=>$policy['synthetic_verified']??false,'mode'=>$policy['mode']??'suppressed'],'blocks'=>$blocks];
}
function viewIROverview(array $u,array $q):array{return statPage($u,$q,'overview');}
function viewIRStudents(array $u,array $q):array{return statPage($u,$q,'enrollment');}
function viewIRCourses(array $u,array $q):array{return statPage($u,$q,'courses');}
function viewIREnrollmentCounts(array $u,array $q):array{$p=statPage($u,$q,'courses');$p['title']='Enrollment Counts';return$p;}
function viewIROutcomes(array $u,array $q):array{return statPage($u,$q,'outcomes');}
function viewIRProgression(array $u,array $q):array{return statPage($u,$q,'progression');}
function viewIRFaculty(array $u,array $q):array{return statPage($u,$q,'faculty');}
function viewIRReference(array $u,array $q):array {statAccess($u);return['title'=>'Academic Reference','subtitle'=>'Existing catalog and academic-reference tools; no record changes.','blocks'=>[['type'=>'ir-links','links'=>[['id'=>'catalog','label'=>'Course Catalog'],['id'=>'programs','label'=>'Majors & Minors'],['id'=>'prereq-search','label'=>'Prerequisite Search']]]]];}
function viewIRReports(array $u,array $q):array {
 $mode=statAccess($u);$key=$q['report']??'courses';if(!is_string($key)||!isset(STAT_REPORTS[$key]))fail('Choose an authorized report.');
 $p=statParams($q,in_array($key,['courses','outcomes'],true),$key==='courses');$policy=statPolicy();$definition=statDefinition($key);$manager=$mode==='Institutional Research Manager';
 $filter=statFilters($p,in_array($key,['courses','outcomes'],true),$key==='courses');array_unshift($filter['filters'],['name'=>'report','label'=>'Report','value'=>$key,'options'=>array_map(fn($k)=>[$k,statDefinition($k)['report_Title']],array_keys(STAT_REPORTS))]);
 $filter['clearParams']['report']=$key;
 $blocks=[$filter,statMessage($definition['report_Title'],$definition['description'].' Publication: '.$definition['publication_State'].'. '.$policy['note'])];
 if(statReportReleased($definition)||$manager){$content=statGenerate($key,$p,$policy);$blocks=[...$blocks,...$content];statLog($u,$key,'Generate',$p,array_sum(array_map(fn($b)=>count($b['rows']??[]),$content)));$blocks[]=['type'=>'ir-export','enabled'=>statReportReleased($definition)&&$policy['configured'],'href'=>'/api/stat/export?'.http_build_query(['report'=>$key,'semester'=>$p['semester'],'dept'=>$p['dept'],'course'=>$p['course']]),'note'=>($policy['synthetic_verified']??false)?'Synthetic aggregate CSV. Publication is internal to authorized Stat Department accounts.':'CSV contains displayed aggregate summaries, tables, definitions and disclosure-protected values. Publication is internal to authorized Stat Department accounts.'];}
 else$blocks[]=statMessage('Report not published','An Institutional Research Manager must approve internal report publication before analyst generation/export. Analytics pages remain accessible.');
 if($manager){$blocks[]=['type'=>'form','title'=>'Manage internal report definition','endpoint'=>'stat-save-report','submit'=>'Save report definition','fields'=>[['name'=>'report_key','type'=>'hidden','value'=>$key],['name'=>'revision','type'=>'hidden','value'=>$definition['revision']],['name'=>'report_title','label'=>'Report title','value'=>$definition['report_Title']],['name'=>'description','label'=>'Description','value'=>$definition['description']],['name'=>'publication_state','label'=>'Internal publication','value'=>$definition['publication_State'],'options'=>[['Draft','Draft'],['Published','Published internally']]]],'note'=>'Fixed calculation template; no SQL, student exports, policy changes or academic writes. Publication does not approve academic rules or authorize a public release.'];
 try{$blocks[]=table('Report audit trail','SELECT report_Key AS Report,action AS Action,displayed_Rows AS `Displayed rows`,created_At AS `Recorded at (database clock)` FROM Stat_Report_Log ORDER BY log_ID DESC LIMIT 20');}catch(PDOException$e){if($e->getCode()!=='42S02')throw$e;}}
 return['title'=>'Reports','subtitle'=>$mode.' · Aggregate reporting','report_definition'=>['title'=>$definition['report_Title'],'publication'=>$definition['publication_State']],'reporting_dates'=>statReportingDates(),'disclosure_policy'=>['proposed'=>$policy['proposed'],'configured'=>$policy['configured'],'synthetic_verified'=>$policy['synthetic_verified']??false,'mode'=>$policy['mode']??'suppressed'],'blocks'=>$blocks];
}
function statSaveReport(array $u,array $b):array {
 statAccess($u,true);if(array_diff(array_keys($b),['report_key','revision','report_title','description','publication_state']))fail('Report definitions accept metadata only, never SQL or data-source instructions.');
 foreach(['report_key','report_title','description','publication_state']as$k)if(!isset($b[$k])||!is_string($b[$k]))fail('Complete the report definition.');
 $key=$b['report_key'];if(!isset(STAT_REPORTS[$key])||!in_array($b['publication_state'],['Draft','Published'],true)||trim($b['report_title'])===''||strlen($b['report_title'])>100||strlen($b['description'])>500)fail('Choose a valid report template, title and publication state.');
 $version=filter_var($b['revision']??null,FILTER_VALIDATE_INT);if($version===false||$version<0)fail('Reload this report before saving.');
 if(!statPolicy()['configured'])fail('Configure an institutional disclosure policy before publishing reports.');
 statCloseSyntheticSnapshot();
 $db=db();$db->beginTransaction();try{$existing=one('SELECT revision FROM Stat_Report_Definition WHERE report_Key=? FOR UPDATE',[$key]);if((int)($existing['revision']??0)!==$version)fail('This definition changed. Reload before saving.');
 run('INSERT INTO Stat_Report_Definition(report_Key,report_Title,description,publication_State,revision,updated_By) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE report_Title=VALUES(report_Title),description=VALUES(description),publication_State=VALUES(publication_State),revision=VALUES(revision),updated_By=VALUES(updated_By)',[$key,trim($b['report_title']),trim($b['description']),$b['publication_state'],$version+1,(int)$u['id']]);statLog($u,$key,$b['publication_state']==='Published'?'Publish':'DefinitionUpdate',[],0);$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}
 return['message'=>'Report definition saved. Only internal reporting metadata changed.'];
}
function statCsvCell(mixed $value):string {$s=(string)($value??'');return preg_match('/^[\x00-\x20]*[=+\-@]/',$s)||preg_match('/^[\t\r\n]/',$s)?"'".$s:$s;}
function statExport(array $u,array $q):never {
 statAccess($u);$key=$q['report']??'';if(!is_string($key)||!isset(STAT_REPORTS[$key]))fail('Choose an authorized report.');$definition=statDefinition($key);if(!statReportReleased($definition))throw new StatAccessError('Only internally published reports may be exported.');
 $policy=statPolicy();if(!$policy['configured'])fail('Disclosure policy is unavailable.');$p=statParams($q,in_array($key,['courses','outcomes'],true),$key==='courses');$blocks=statGenerate($key,$p,$policy);$tables=array_filter($blocks,fn($b)=>$b['type']==='table');statLog($u,$key,'Export',$p,array_sum(array_map(fn($b)=>count($b['rows']),$tables)));
 header('Content-Type: text/csv; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Content-Disposition: attachment; filename="stat-'.$key.'-'.preg_replace('/[^A-Za-z0-9_-]/','_',$p['semester']).'.csv"');$f=fopen('php://output','w');
 $write=static fn(array $r)=>fputcsv($f,array_map('statCsvCell',$r),',','"','');$write(['Report',$definition['report_Title']]);$write(['Definition',$definition['description']]);$write(['Semester',$p['semester'],'Department',$p['dept']?:'All','Policy',$policy['note']]);
 $dates=statReportingDates();$write([$dates['demo']?'Evaluation date (simulated demo clock)':'Evaluation date (database clock)',$dates['evaluation_date'],'Report generated',$dates['generated_at'],'Basis','Current database observations, not an official census or authoritative snapshot']);foreach($blocks as$b){if($b['type']==='ir-note')$write(['Note',$b['title'],$b['message']]);if($b['type']==='stats')foreach($b['items']as$item)$write(['Summary',$item['label'],$item['value']]);}
 foreach($tables as$t){$write([]);$write([$t['title']]);$write([$t['note']??'']);$write($t['columns']);foreach($t['rows']as$r)$write($r);}fclose($f);exit;
}
