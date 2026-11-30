<?php
// Structure-only migration, tested twice on a fresh FK-compatible database.
declare(strict_types=1);
$socket=getenv('DB_SOCKET')?:'';$owner=json_decode(file_get_contents(dirname($socket).'/statdept-owner.json'),true);
if(($owner['worktree']??'')!==realpath(__DIR__.'/..'))throw new RuntimeException('Owned local fixture required');
$db=new PDO('mysql:unix_socket='.$socket,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$row=$db->query('SELECT @@socket s,@@skip_networking n,@@server_id id')->fetch(PDO::FETCH_ASSOC);if($row['s']!==$socket||!(int)$row['n']||(int)$row['id']!==732156)throw new RuntimeException('Private local server required');
$name='stat_structure_test_'.getmypid();$db->exec('CREATE DATABASE '.$name);
try{$db->exec('USE '.$name);$db->exec('CREATE TABLE Stat_Dept_Member(stat_dept_ID INT PRIMARY KEY,access_Level VARCHAR(30))');$sql=file_get_contents(__DIR__.'/../database/migrations/2026-11-28-statdept-analytics-structure.sql');$db->exec($sql);$db->exec($sql);foreach(['Stat_Analytics_Policy','Stat_Report_Definition','Stat_Report_Log']as$table)if((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()!==0)throw new RuntimeException('Migration must not insert policy/accounts/report rows');
$rejected=false;try{$db->exec("INSERT INTO Stat_Analytics_Policy VALUES(1,1,TRUE,'invalid')");}catch(PDOException $e){$rejected=true;}if(!$rejected)throw new RuntimeException('Invalid cell policy accepted');echo "PASS clean database migration twice; no inserted rules/accounts/reports; disclosure policy constraint.\n";
}finally{$db->exec('DROP DATABASE '.$name);}
