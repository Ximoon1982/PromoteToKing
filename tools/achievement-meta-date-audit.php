<?php
declare(strict_types=1);
// CLI: SELECT-only comparison, never modifies the ledger.
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(!isset($argv[1])||!is_file(rtrim($argv[1],'/').'/server/team-points/src/bootstrap.php')){
    fwrite(STDERR,"Usage: php achievement-meta-date-audit.php /path/to/release/app [--users=one,two | --after=username | --all --report=path.json] [--limit=20]\n");exit(2);
}
require_once rtrim($argv[1],'/').'/server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{AnalyticsBuilder,CareerProgression,PublicReadDatabase};
$after='';$limit=20;$users=[];$all=false;$reportPath=null;
foreach(array_slice($argv,2) as $arg){
    if(str_starts_with($arg,'--after='))$after=p2k_tp_username_key(substr($arg,8));
    elseif(str_starts_with($arg,'--limit='))$limit=(int)substr($arg,8);
    elseif(str_starts_with($arg,'--users='))$users=array_values(array_unique(array_filter(array_map('p2k_tp_username_key',explode(',',substr($arg,8))))));
    elseif($arg==='--all')$all=true;
    elseif(str_starts_with($arg,'--report='))$reportPath=substr($arg,9);
    else throw new InvalidArgumentException('Unknown option: '.$arg);
}
if($limit<1||$limit>20||count($users)>20||($users&&$after!=='')||($all&&($users||$after!==''||!$reportPath))||(!$all&&$reportPath!==null))throw new InvalidArgumentException('Limit 1–20; --all requires a new --report file and cannot combine with --users or --after.');
$cfg=p2k_tp_config();$club=strtolower((string)($cfg['app']['club_slug']??'promote-to-king'));
$core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();$builder=new AnalyticsBuilder($core,$analytics);
foreach([$core,$analytics] as $db)$db->exec('SET SESSION max_statement_time=20');
$read=static function(callable $fn)use($core,$analytics){
    try{
        foreach([$core,$analytics] as $db)$db->exec('START TRANSACTION READ ONLY');
        return $fn();
    }finally{foreach([$core,$analytics] as $db)if($db->inTransaction())$db->rollBack();}
};
$roster=$read(static fn()=>CareerProgression::currentAchievementUsers($core,$club));
if($all){
    $fh=fopen($reportPath,'x');if($fh===false)throw new RuntimeException('Use a new report filename.');
    $counts=[];$diff=[];$by=[];$excluded=[];$checked=0;$batches=0;$cutoff=gmdate('Y-m-d H:i:s');
    try{
        foreach(array_chunk($roster,$limit) as $batch){
            $r=$read(static fn()=>$builder->previewMetaAchievementDates($club,$batch));
            $checked+=count($r['players']);$batches++;
            foreach($r['counts'] as $k=>$n)$counts[$k]=($counts[$k]??0)+$n;
            foreach($r['differences'] as $d){$diff[]=$d;$key=$d['achievement_key'];$status=$d['status'];$by[$key][$status]=($by[$key][$status]??0)+1;}
            $excluded=array_merge($excluded,$r['excluded_noncurrent']);
            if($batches%20===0)fwrite(STDERR,"Completed batches: $batches\n");
        }
        $endingRoster=$read(static fn()=>CareerProgression::currentAchievementUsers($core,$club));
        $summary=['read_only'=>true,'scope_complete'=>true,'scope'=>'initial_current_roster','started_utc'=>$cutoff,'completed_utc'=>gmdate('Y-m-d H:i:s'),'club_slug'=>$club,'initial_current_members'=>count($roster),'players_checked'=>$checked,'batches'=>$batches,'achievements_checked'=>array_sum($counts),'counts'=>$counts,'by_achievement'=>$by,'excluded_noncurrent'=>$excluded,'joined_during_audit'=>array_values(array_diff($endingRoster,$roster)),'left_during_audit'=>array_values(array_diff($roster,$endingRoster)),'report_file'=>$reportPath];
        $json=json_encode($summary+['differences'=>$diff],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        $offset=0;while($offset<strlen($json)){$written=fwrite($fh,substr($json,$offset));if(!$written)throw new RuntimeException('Report write failed');$offset+=$written;}
        echo json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    }finally{fclose($fh);}
}else{
    $hasMore=false;$next=null;
    if(!$users){
        $eligible=array_values(array_filter($roster,static fn($u)=>strcmp($u,$after)>0));
        $hasMore=count($eligible)>$limit;$users=array_slice($eligible,0,$limit);if($hasMore)$next=end($users);
    }
    $r=$users?$read(static fn()=>$builder->previewMetaAchievementDates($club,$users)):['read_only'=>true,'players'=>[],'counts'=>[],'differences'=>[]];
    echo json_encode($r+['club_slug'=>$club,'has_more'=>$hasMore,'next_after'=>$next],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}
