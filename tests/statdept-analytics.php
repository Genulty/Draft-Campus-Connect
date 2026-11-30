<?php
// Pure disclosure/evidence cases + SELECT-only independent real-data comparisons.
declare(strict_types=1);
$socket=getenv('DB_SOCKET')?:'';$root=realpath(__DIR__.'/..');$owner=json_decode(file_get_contents(dirname($socket).'/statdept-owner.json'),true);
if(($owner['worktree']??'')!==$root)throw new RuntimeException('Owned StatDept fixture required');
putenv('CAMPUS_CONFIG=/private/tmp/statdept-unused.php');putenv('DB_HOST=localhost');putenv('DB_NAME=campus_connect');putenv('DB_USER=root');putenv('DB_PASSWORD=');
require __DIR__.'/../api/db.php';require __DIR__.'/../api/actions.php';require __DIR__.'/../api/views.php';
$server=one('SELECT @@socket s,@@skip_networking n,@@server_id id');if($server['s']!==$socket||!(int)$server['n']||(int)$server['id']!==732156)throw new RuntimeException('Private database mismatch');
$checks=0;function checkIR(bool $ok,string $msg):void{$GLOBALS['checks']++;if(!$ok)throw new RuntimeException($msg);}
$r=statProtect([['name'=>'rare','_n'=>1],['name'=>'other','_n'=>20],['name'=>'zero','_n'=>0]],5);
checkIR($r[0]['_hide']&&$r[1]['_hide']&&!$r[2]['_hide'],'Primary/complementary/zero suppression');
checkIR(count(array_filter(statProtect([['_n'=>1],['_n'=>2],['_n'=>20]],5),fn($r)=>$r['_hide']))===2,'Multiple primary cells');
checkIR(statProtect([['_n'=>20]],null)[0]['_hide'],'Missing privacy configuration fails closed');
foreach(['=SUM(A1:A2)',' +1','-1','@SUM(A1)','\t=1']as$unsafe)checkIR(str_starts_with(statCsvCell(str_replace('\\t',"\t",$unsafe)),"'"),'CSV formula protection');
foreach(['0','12','2.61','Withheld for privacy','BIO110']as$safe)checkIR(statCsvCell($safe)===$safe,'CSV safe values');
$attempt=['student_ID'=>1,'crn'=>1,'code'=>'CS110','title'=>'Introduction to Programming','credits'=>3,'grade'=>'B','semester_id'=>'FA25','semester'=>'Fall 2025','term_start'=>'2025-08-27','section_course'=>'CS110','section_semester'=>'FA25','enrollment_course'=>'CS110','enrollment_grade'=>'B','points'=>3];
$history=[$attempt,array_replace($attempt,['crn'=>2,'semester_id'=>'SP26','section_semester'=>'SP26','term_start'=>'2026-01-20','grade'=>'A','enrollment_grade'=>'A','points'=>4]),array_replace($attempt,['crn'=>3,'code'=>'BIO110','section_course'=>'BIO110','enrollment_course'=>'BIO110','credits'=>4,'grade'=>'F','enrollment_grade'=>'F','points'=>0])];
foreach(['W','IP',null]as$i=>$grade)$history[]=array_replace($attempt,['crn'=>10+$i,'grade'=>$grade,'enrollment_grade'=>$grade]);
$history[]=array_replace($attempt,['crn'=>20,'term_start'=>'2027-01-20']);$history[]=array_replace($attempt,['crn'=>21,'enrollment_grade'=>'C']);
$valid=statValidateHistory($history,'2026-12-17');checkIR(count($valid)===3,'Exclude unsupported/unposted/future/inconsistent attempts');checkIR(array_sum(array_column($valid,'new_credits'))===3,'Once-per-course credits; F awards none');[, $earned]=evaluateTranscriptCredits($history,'2026-12-17');checkIR(array_sum($earned)===array_sum(array_column($valid,'new_credits')),'Same earned-credit principles as standing/transcript');
$policy=statPolicy();$params=statParams(['semester'=>'FA26']);$overview=statOverviewBlocks($params,$policy);$items=[];foreach($overview as$b)foreach($b['items']??[]as$i)$items[$i['label']]=$i['value'];
$raw=one('SELECT ROUND(AVG('.GPA_POINTS.'),2) avg FROM Student_History h');checkIR($items['Overall grade average (all departments)']===number_format((float)$raw['avg'],2).' / 4.00','Original overall grade average retained');
foreach(['Undergraduate students'=>'Undergraduate','Graduate students'=>'Graduate']as$label=>$level)checkIR($items[$label]===(int)one('SELECT COUNT(*) n FROM Student WHERE student_Type=?',[$level])['n'],'Current profile counts');
foreach(['Full-time faculty'=>'Full-time','Part-time faculty'=>'Part-time']as$label=>$type)checkIR($items[$label]===(int)one('SELECT COUNT(*) n FROM Faculty WHERE faculty_Type=?',[$type])['n'],'Faculty counts');
checkIR($items['Fall 2026 sections']===(int)one("SELECT COUNT(*) n FROM Course_Section WHERE semester_ID='FA26'")['n'],'Semester section count');
$counts=one("SELECT SUM(max_Seats) cap,SUM((SELECT COUNT(*) FROM Enrollment e WHERE e.CRN=cs.CRN)) occupied FROM Course_Section cs WHERE semester_ID='FA26'");checkIR($items['Fall 2026 seats filled']===$counts['occupied'].' of '.$counts['cap'],'Original occupied/capacity preserved');
$blocks=statStudentBlocks($params,$policy);$membership=array_values(array_filter($blocks,fn($b)=>($b['title']??'')==='Current program memberships — legacy Students per major'))[0];checkIR(count($membership['rows'])===(int)one('SELECT COUNT(*) n FROM Major')['n'],'Zero-major rows retained');
$ref=array_column(rows('SELECT m.major_Name name,COUNT(sm.student_ID) n FROM Major m LEFT JOIN Student_Major sm USING(major_ID) GROUP BY m.major_ID,m.major_Name'),'n','name');foreach($membership['rows']as$row)checkIR($row[1]==='Withheld for privacy'||$row[1]===(int)$ref[$row[0]],'Legacy memberships agree');
// Trusted test-only unsuppressed calculation comparison; never a configured policy or API release.
$original=viewStats(['id'=>400001,'name'=>'Fixture'],[]);
$unmasked=statOutcomeBlocks($params,['k'=>1]);$newLegacy=array_values(array_filter($unmasked,fn($b)=>str_starts_with($b['title']??'','Grades by department —')))[0];
$oldLegacy=array_values(array_filter($original['blocks'],fn($b)=>($b['title']??'')==='Grades by department'))[0];checkIR($newLegacy['rows']==$oldLegacy['rows'],'Every original legacy grade calculation preserved, including zero departments and total');
foreach(['FA26','SP27']as$term){$old=viewEnrollmentCounts(['id'=>400001],['semester'=>$term,'dept'=>'']);$new=statCourseBlocks(statParams(['semester'=>$term]),['k'=>1],true);$oldTable=array_values(array_filter($old['blocks'],fn($b)=>$b['type']==='table'))[0];$newTable=array_values(array_filter($new,fn($b)=>$b['type']==='table'))[0];checkIR($oldTable['columns']===array_slice($newTable['columns'],0,7),'Original Enrollment Counts columns preserved');checkIR($oldTable['rows']==array_map(fn($r)=>array_slice($r,0,7),$newTable['rows']),'Every original Enrollment Counts value preserved');}
$all=statData();$actualValid=[];foreach($all['valid']as$r){$key=$r['student_ID'];$actualValid[$key]=($actualValid[$key]??0)+$r['new_credits'];}foreach($all['earned']as$id=>$credits)checkIR(($actualValid[$id]??0)===$credits,'Every profile earned-credit reconciliation');
$report=statOutcomeBlocks($params,$policy);$legacy=array_values(array_filter($report,fn($b)=>str_starts_with($b['title']??'','Grades by department —')))[0];checkIR(count($legacy['rows'])===(int)one('SELECT COUNT(*) n FROM Department')['n']+1,'All departments plus total retained');
foreach($legacy['rows']as$row)if($row[0]!=='All departments'&&$row[1]!== 'Withheld for privacy'){$r=one('SELECT COUNT(h.grade) n FROM Department d LEFT JOIN Course c USING(dept_ID) LEFT JOIN Course_Section cs ON cs.course_ID=c.course_ID LEFT JOIN Student_History h ON h.CRN=cs.CRN WHERE d.dept_Name=?',[$row[0]]);checkIR((int)$row[1]===(int)$r['n'],'Legacy grade department count');}
foreach(['Student','Faculty','Admin']as$role){foreach(['stats','student-enrollment','course-analytics','academic-outcomes','ir-progression','ir-faculty','ir-reports','academic-reference']as$v)checkIR(buildView(['id'=>100001,'role'=>$role],$v,[])===null,'Non-Stat route denied');}
checkIR(statAccess(['id'=>400001,'role'=>'StatDept'])==='Aggregate Analyst','Legacy Aggregate compatibility');checkIR(statAccess(['id'=>400091,'role'=>'StatDept'],true)==='Institutional Research Manager','Manager permission');
echo "PASS $checks StatDept disclosure, CSV, validated/repeated credits, raw legacy metrics, every-profile credit reconciliation, zeros and role assertions.\n";
