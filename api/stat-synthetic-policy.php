<?php
// Server-only opt-in. Never uses request parameters, role metadata or a database UI switch.
declare(strict_types=1);
function statSyntheticTables():array {
 $ignore=['Stat_Report_Log','Stat_Report_Definition'];$result=[];
 foreach(rows('SHOW TABLES')as$r){$table=array_values($r)[0];if(!in_array($table,$ignore,true))$result[]=$table;}sort($result);return$result;
}
function statSyntheticFingerprint():array {
 $hashes=[];foreach(statSyntheticTables()as$table){$data=rows($table==='Login'?'SELECT user_ID,user_Email,user_Type FROM Login':'SELECT * FROM `'.$table.'`');$serialized=array_map(static fn($r)=>json_encode($r,JSON_THROW_ON_ERROR),$data);sort($serialized,SORT_STRING);$hashes[$table]=hash('sha256',implode("\n",$serialized));}return$hashes;
}
function statCloseSyntheticSnapshot():void {
 if(!empty($GLOBALS['statSyntheticSnapshot'])&&db()->inTransaction())db()->commit();$GLOBALS['statSyntheticSnapshot']=false;
}
function statSyntheticVerified():bool {
 static $verified=null;if($verified!==null)return$verified;$verified=false;
 if(getenv('CAMPUS_SYNTHETIC_AGGREGATES')!=='1'||getenv('CAMPUS_STAT_DEMO')!=='1'||!in_array(PHP_SAPI,['cli','cli-server'],true))return false;
 if(PHP_SAPI==='cli-server'&&!in_array($_SERVER['SERVER_ADDR']??'127.0.0.1',['127.0.0.1','::1'],true))return false;
 $file=getenv('CAMPUS_SYNTHETIC_ATTESTATION')?:'';$config=config();$root=realpath(__DIR__.'/..');
 if($config['host']!=='localhost'||!preg_match('~/campus-student-review-db\.[A-Za-z0-9]+/mysql\.sock$~',$config['socket'])||!is_file($file)||is_link($file))return false;
 if(!function_exists('posix_geteuid'))return false;
 $private=realpath($root.'/../private');$real=realpath($file);if(!$private||!$real||!str_starts_with($real,$private.'/')||(fileperms($real)&0777)!==0600||fileowner($real)!==posix_geteuid())return false;
 try{
  $a=json_decode(file_get_contents($real),true,512,JSON_THROW_ON_ERROR);
  if(($a['version']??null)!==1||($a['exclusively_fictional']??null)!==true||($a['worktree']??null)!==$root||($a['socket']??null)!==$config['socket']||($a['database']??null)!==$config['database']||empty($a['approved_provenance_sha256'])||empty($a['approved_manifest_sha256']))return false;
  $marker=dirname($config['socket']).'/synthetic-report-owner.json';if(!is_file($marker))return false;$owner=json_decode(file_get_contents($marker),true,512,JSON_THROW_ON_ERROR);$source=$a['source_demo']??'3061';
  if(($owner['worktree']??null)!==$root||!in_array($source,['3061','3064'],true)||($owner['baseline']??null)!==$source)return false;
  if($source==='3064'&&empty($a['candidate_manifest_sha256']))return false;
  $id=one('SELECT @@socket socket,@@skip_networking local_only,@@server_id server_id,DATABASE() db');if($id['socket']!==$config['socket']||!(int)$id['local_only']||(int)$id['server_id']!==732156||$id['db']!==$a['database'])return false;
  // Hold the verified read-only snapshot through calculation, preventing a data-change race.
  if(db()->inTransaction())return false;db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');db()->beginTransaction();$GLOBALS['statSyntheticSnapshot']=true;
  if(statSyntheticFingerprint()!==($a['tables']??null)){statCloseSyntheticSnapshot();return false;}
  $verified=true;return true;
 }catch(Throwable $e){if(!empty($GLOBALS['statSyntheticSnapshot']))statCloseSyntheticSnapshot();return false;}
}
