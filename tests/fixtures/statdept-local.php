<?php
// Synthetic staff/privacy fixture only; never an account/policy production seed.
if (($argv[1]??'')!=='--local-demo') throw new RuntimeException('Explicit local fixture opt-in required.');
$socket=getenv('DB_SOCKET')?:'';
if (!str_contains($socket,'/campus-student-review-db.')) throw new RuntimeException('Private demo socket required.');
$db=new PDO('mysql:unix_socket='.$socket.';dbname=campus_connect','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$row=$db->query('SELECT @@socket,@@skip_networking,@@server_id')->fetch(PDO::FETCH_NUM);
if($row!==[$socket,1,732156] && !($row[0]===$socket&&(int)$row[1]===1&&(int)$row[2]===732156))throw new RuntimeException('Owned local server required.');
$owner=dirname($socket).'/statdept-owner.json';$root=realpath(__DIR__.'/../..');
if(!is_file($owner)||json_decode(file_get_contents($owner),true)['worktree']!==$root)throw new RuntimeException('StatDept worktree ownership marker required.');
$db->exec(file_get_contents(__DIR__.'/../../database/migrations/2026-11-28-statdept-analytics-structure.sql'));
$db->beginTransaction();try{
 foreach([400091=>'Institutional Research Manager',400092=>'Aggregate Analyst']as$id=>$level){
  $s=$db->prepare('SELECT user_Type,first_Name,last_Name FROM User WHERE user_ID=?');$s->execute([$id]);$old=$s->fetch(PDO::FETCH_ASSOC);
  if($old!==false&&($old['user_Type']!=='StatDept'||$old['first_Name']!=='IR'||$old['last_Name']!==($id===400091?'ManagerFixture':'AnalystFixture')))throw new RuntimeException('Fixture ID collision; existing accounts are not promoted.');
  $db->prepare("INSERT IGNORE INTO User(user_ID,first_Name,last_Name,gender,DOB,user_Type) VALUES(?,'IR',?,'Other','1990-01-01','StatDept')")->execute([$id,$id===400091?'ManagerFixture':'AnalystFixture']);
  $db->prepare('INSERT INTO Stat_Dept_Member(stat_dept_ID,access_Level) VALUES(?,?) ON DUPLICATE KEY UPDATE access_Level=VALUES(access_Level)')->execute([$id,$level]);
  $db->prepare("INSERT IGNORE INTO Login(user_ID,user_Email,user_Password,user_Type) VALUES(?,?,?,'StatDept')")->execute([$id,'ir-fixture-'.$id.'@example.invalid',password_hash(getenv('DEMO_PASSWORD')?:'Campus123!',PASSWORD_DEFAULT)]);
 }
 $db->exec("INSERT INTO Stat_Analytics_Policy VALUES(1,5,TRUE,'Synthetic local reporting policy: proposed minimum cell size 5; not a universal FERPA number or approved production rule.') ON DUPLICATE KEY UPDATE minimum_Cell_Size=VALUES(minimum_Cell_Size),is_Proposed=TRUE,policy_Note=VALUES(policy_Note)");
 foreach(['enrollment'=>'Student Enrollment','courses'=>'Course Analytics','outcomes'=>'Academic Outcomes','progression'=>'Progression & Retention','faculty'=>'Faculty & Departments']as$key=>$title)$db->prepare("INSERT IGNORE INTO Stat_Report_Definition(report_Key,report_Title,description,publication_State,updated_By) VALUES(?,?,?,'Published',400091)")->execute([$key,$title,'Local synthetic demonstration template. Internal publication only; academic and institutional release approval are separate.']);
 $db->commit();echo "Local proposed policy and Stat Department test accounts 400091 and 400092 ready (identical access). Legacy 400001/400002 unchanged; no academic table changes.\n";
}catch(Throwable$e){$db->rollBack();throw$e;}
