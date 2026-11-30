<?php
// Grade disclosure is planned on complete cohorts, before any reporting filters.
declare(strict_types=1);
function statGradeEvidence(array $history, callable $key): array {
    $groups=[];
    foreach($history as $row) {
        $id=$key($row); if($id===null) continue;
        $groups[$id]??=['_sets'=>array_fill_keys(['people','A','B','C','D','F'],[]),'_codes'=>[],'_unknown'=>false];
        $e=&$groups[$id]; $person=(string)$row['student_ID']; $e['_sets']['people'][$person]=true;
        $grade=strtoupper(trim((string)$row['grade'])); $e['_codes'][$grade]=true;
        if(auditGradeRank($grade)===null) $e['_unknown']=true;
        foreach(['A','B','C','D','F'] as $band) {
            // Database predicates preserve the legacy SQL collation/LIKE semantics.
            $matches=$row['band_'.$band]??($band==='F'?$grade==='F':str_starts_with($grade,$band));
            if($matches) $e['_sets'][$band][$person]=true;
        }
        unset($e);
    }
    return $groups;
}
function statGradePrimaryHidden(array $e, ?int $k): bool {
    $people=count($e['_sets']['people']??[]);
    if(!$people) return false;
    if($k===null) return true;
    if($k<=1) return false; // Trusted calculation tests or verified synthetic aggregate mode only.
    if($people<$k) return true;
    foreach(['A','B','C','D','F'] as $band) {
        $support=count($e['_sets'][$band]??[]);
        if($support>0&&$support<$k) return true;
    }
    // Uniform stored grades, or a uniform recognized grade band, disclose each
    // member's outcome even when the cohort itself is large.
    $bands=0;foreach(['A','B','C','D','F'] as $band) if(!empty($e['_sets'][$band])) $bands++;
    return count($e['_codes']??[])===1||(!($e['_unknown']??false)&&$bands===1);
}
function statHiddenGradeSets(array $records): array {
    $sets=array_fill_keys(['people','A','B','C','D','F'],[]);
    foreach($records as $r) if($r['_hide']&&$r['_n']>0) foreach($sets as $metric=>$_) $sets[$metric]+=$r['_sets'][$metric]??[];
    return $sets;
}
function statGradeRemainderSafe(array $records, ?int $k): bool {
    $hidden=array_filter($records,fn($r)=>$r['_hide']&&$r['_n']>0);
    if(!$hidden) return true;
    if(count($hidden)<2||$k===null) return false;
    foreach(statHiddenGradeSets($records) as $set) if(count($set)>0&&count($set)<$k) return false;
    return true;
}
function statProtectGradeRemainders(array $records, ?int $k): array {
    $records=statProtect($records,$k);
    $partitions=[];foreach($records as $i=>$r) $partitions[$r['_group']??'all'][]=$i;
    foreach($partitions as $indices) {
        for($step=0;$step<count($indices);$step++) {
            $part=array_intersect_key($records,array_flip($indices));$hidden=statHiddenGradeSets($part);$metric=null;
            foreach($hidden as $name=>$set) if(count($set)>0&&($k===null||count($set)<$k)) {$metric=$name;break;}
            if($metric===null) break;
            $candidates=array_filter($indices,fn($i)=>!$records[$i]['_hide']&&count(array_diff_key($records[$i]['_sets'][$metric]??[],$hidden[$metric]))>0);
            if(!$candidates) break;
            // Prefer one complementary row that covers several residual risks, rather than
            // hiding a separate department for every rare grade band.
            $score=static function($i)use($records,$hidden,$k){$covered=0;foreach($hidden as$name=>$set)if(count($set)>0&&count($set)<$k&&count($set+($records[$i]['_sets'][$name]??[]))>=$k)$covered++;return$covered;};
            usort($candidates,fn($a,$b)=>($score($b)<=>$score($a))?:(($records[$a]['n']??$records[$a]['_n'])<=>($records[$b]['n']??$records[$b]['_n'])));
            $records[$candidates[0]]['_hide']=true;
        }
    }
    return $records;
}
function statHistoricalGradePlan(array $raw, array $overall, array $history, array $policy): array {
    $byDepartment=statGradeEvidence($history,fn($r)=>$r['legacy_dept']);
    $whole=statGradeEvidence($history,fn($r)=>'all')['all']??[];
    foreach($raw as &$row) {
        $row+=$byDepartment[$row['dept']]??['_sets'=>[],'_codes'=>[],'_unknown'=>false];
        $row['_n']=count($row['_sets']['people']??[]);$row['_hide']=statGradePrimaryHidden($row,$policy['k']);$row['_group']='institution';
    }unset($row);
    $overall+=$whole;$overall['_n']=count($whole['_sets']['people']??[]);$overall['_hide']=statGradePrimaryHidden($overall,$policy['k']);
    $raw=statProtectGradeRemainders($raw,$policy['k']);
    // If any remaining protected residual is small/unresolved, withhold its margin too.
    if(!statGradeRemainderSafe($raw,$policy['k'])) $overall['_hide']=true;
    return ['departments'=>$raw,'total'=>$overall];
}
function statHistoricalGradeSql(): array {
    $case=GPA_POINTS;
    $raw=rows("SELECT d.dept_ID dept,d.dept_Name label,COUNT(h.grade) n,
        IF(COUNT(h.grade)=0,'—',ROUND(AVG(IF(h.grade IS NULL,NULL,$case)),2)) average,
        COALESCE(SUM(h.grade LIKE 'A%'),0) A,COALESCE(SUM(h.grade LIKE 'B%'),0) B,
        COALESCE(SUM(h.grade LIKE 'C%'),0) C,COALESCE(SUM(h.grade LIKE 'D%'),0) D,COALESCE(SUM(h.grade='F'),0) F
        FROM Department d LEFT JOIN Course c ON c.dept_ID=d.dept_ID
        LEFT JOIN Course_Section cs ON cs.course_ID=c.course_ID LEFT JOIN Student_History h ON h.CRN=cs.CRN
        GROUP BY d.dept_ID,d.dept_Name ORDER BY d.dept_Name");
    $overall=one("SELECT COUNT(*) n,ROUND(AVG($case),2) average,
        SUM(h.grade LIKE 'A%') A,SUM(h.grade LIKE 'B%') B,SUM(h.grade LIKE 'C%') C,SUM(h.grade LIKE 'D%') D,SUM(h.grade='F') F FROM Student_History h");
    return ['departments'=>$raw,'total'=>$overall];
}
function statHistoricalGradeRelease(array $policy): array {
    $data=statData();$sql=$data['historical_grade_sql'];
    return statHistoricalGradePlan($sql['departments'],$sql['total'],$data['history'],$policy);
}
function statOutcomeReleasePlan(array $policy): array {
    if($policy['synthetic_verified']??false)return [statHistoricalGradeRelease($policy),statOutcomeRecords(true,$policy),statCourseOutcomeRecords($policy)];
    static $plans=[];$key=$policy['k']===null?'unconfigured':(string)$policy['k'];
    return $plans[$key]??=statCoordinateGradeMargins(statHistoricalGradeRelease($policy),statOutcomeRecords(true,$policy),statCourseOutcomeRecords($policy),$policy,statExcludedGradeHistory());
}
function statExcludedGradeHistory(): array {
    $d=statData();$valid=[];foreach($d['valid'] as $r) $valid[$r['student_ID'].'/'.$r['crn']]=true;
    return array_values(array_filter($d['history'],fn($r)=>!isset($valid[$r['student_ID'].'/'.$r['crn']])));
}
function statCoordinateGradeMargins(array $legacy, array $canonical, array $courses, array $policy, array $excludedHistory=[]): array {
    $excluded=statGradeEvidence($excludedHistory,fn($r)=>$r['legacy_dept']);
    // A suppressed historical comparison must not be reconstructed from all its child reports.
    for($step=0;$step<=count($legacy['departments']);$step++) {
        $hidden=[];foreach($legacy['departments'] as $r) if($r['_hide']) $hidden[$r['dept']]=true;
        foreach($courses as &$r) if(isset($hidden[$r['dept']])) $r['_hide']=true;unset($r);
        $parents=[];foreach($courses as $r) if($r['_hide']) $parents[$r['semester'].'/'.$r['dept']]=true;
        foreach($canonical as &$r) if(isset($hidden[$r['dept']])||isset($parents[$r['semester'].'/'.$r['dept']])) $r['_hide']=true;unset($r);
        $canonical=statProtectGradeRemainders($canonical,$policy['k']);$changed=false;
        foreach($legacy['departments'] as &$dept) {
            if($dept['_hide']) continue;
            $indices=[];$terms=[];
            foreach($canonical as $i=>$r) if($r['dept']===$dept['dept']&&$r['n']>0) {$indices[]=$i;$r['_group']='all-time-parent';$terms[]=$r;}
            if(!$terms) continue;
            // Raw legacy and validated outcomes are different populations. Excluded attempts
            // are an unreleased residual, never fabricated as a displayed outcome/credit.
            if(isset($excluded[$dept['dept']])) {$e=$excluded[$dept['dept']];$terms[]=$e+['_n'=>count($e['_sets']['people']),'n'=>count($e['_sets']['people']),'_hide'=>true,'_group'=>'all-time-parent'];}
            $terms=statProtectGradeRemainders($terms,$policy['k']);
            foreach($indices as $j=>$i) $canonical[$i]['_hide']=$terms[$j]['_hide'];
            if(!statGradeRemainderSafe($terms,$policy['k'])) {$dept['_hide']=true;$changed=true;}
        }unset($dept);
        $legacy['departments']=statProtectGradeRemainders($legacy['departments'],$policy['k']);
        $now=[];foreach($legacy['departments'] as $r) if($r['_hide']) $now[$r['dept']]=true;
        if($now!==$hidden) $changed=true;
        if(!$changed) break;
    }
    if(!statGradeRemainderSafe($legacy['departments'],$policy['k'])) $legacy['total']['_hide']=true;
    return [$legacy,$canonical,$courses];
}
