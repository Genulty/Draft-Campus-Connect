<?php
// Default/fail-closed guard probes only. No database or synthetic population is loaded.
declare(strict_types=1);
require __DIR__.'/../api/stat-synthetic-policy.php';
function config():array{return ['host'=>'localhost','socket'=>'/private/tmp/campus-student-review-db.GUARD/mysql.sock','database'=>'campus_connect'];}
$checks=0;
foreach([[],['CAMPUS_STAT_DEMO'=>'1'],['CAMPUS_SYNTHETIC_AGGREGATES'=>'1'],['CAMPUS_STAT_DEMO'=>'1','CAMPUS_SYNTHETIC_AGGREGATES'=>'1'],['CAMPUS_STAT_DEMO'=>'1','CAMPUS_SYNTHETIC_AGGREGATES'=>'1','CAMPUS_SYNTHETIC_ATTESTATION'=>'/private/tmp/nonexistent-stat-attestation.json']]as$env){
 $code='require '.var_export(__DIR__.'/../api/stat-synthetic-policy.php',true).'; function config():array{return ["host"=>"localhost","socket"=>"/private/tmp/campus-student-review-db.GUARD/mysql.sock","database"=>"campus_connect"];}; echo statSyntheticVerified()?"unsafe":"closed";';
 $process=proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,array_merge($_ENV,['CAMPUS_STAT_DEMO'=>'0','CAMPUS_SYNTHETIC_AGGREGATES'=>'0','CAMPUS_SYNTHETIC_ATTESTATION'=>''],$env));
 $result=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);foreach($pipes as$p)fclose($p);$status=proc_close($process);
 if($status!==0||$result!=='closed'||$error!=='')throw new RuntimeException('Synthetic reporting did not fail closed');$checks++;
}
echo "PASS $checks synthetic configuration guards: default, partial flags and absent/invalid attestation remain closed; no database access.\n";
