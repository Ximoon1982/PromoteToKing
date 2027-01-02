<?php
declare(strict_types=1);
// ACH-G: read-only historical concurrency replay and dependent-date simulation.
namespace P2K\ConcurrentChronologyAudit;

use PDO;
use RuntimeException;
use P2K\TeamPoints\{CareerProgression as C,PublicReadDatabase};
const BASE='2.17.0-ddf845380743';
const BASE_HEAD='ddf845380743a18d826edb466a6cd0d92958c89b';
const HASHES=[
    'CareerProgression.php'=>'a21ac04cda0a952e0177f197c00ab41bdf7bd973fa62ce08d6e5f857d8ed1a51',
    'AnalyticsBuilder.php'=>'a5d3c6f10808bb4b1be0927a46cae413c4973b113b7744cd4fe9641fdc2b9020',
    'ClubIntelligenceService.php'=>'e593bf64ce5817fde79fe1bd5d27010f1908d70f7973949662f5c29e96a423ca',
];
function must(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function bump(array &$a,string $k,int $n=1):void{$a[$k]=($a[$k]??0)+$n;}
function json(array $a):string{return json_encode($a,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
function writeLine($fh,array $record):void{$s=json($record)."\n";$off=0;while($off<strlen($s)){$n=fwrite($fh,substr($s,$off));must($n!==false&&$n>0,'Report write failed');$off+=$n;}}
function validInstant(mixed $v,string $cutoff):bool{
    if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$v)||$v>$cutoff)return false;
    $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v,new \DateTimeZone('UTC'));
    return $d!==false&&$d->format('Y-m-d H:i:s')===$v&&$v>'1970-01-01 00:00:00';
}
/** Select strict historical correction candidates without replacing the original
 * discovery milestone. Later-than-first-recorded proof is isolated for review,
 * not marked as eligible under the current dependent-achievement guard. */
function baseDecision(?array $stored,array $threshold,?array $award,string $cutoff):array{
    $state=$threshold['state'];
    if($stored===null)return ['status'=>'missing_'.$state.'_award','candidate'=>null];
    if($state!=='exact')return ['status'=>'stored_'.$state,'candidate'=>null];
    must($award!==null&&validInstant($award['at']??null,$cutoff)&&$award['at']===$threshold['earliest']&&$award['at']===$threshold['latest']&&$award['precision']===C::CONCURRENT_PRECISION&&$award['source_type']==='match'&&preg_match('~^https://www\.chess\.com/club/matches/[1-9]\d*$~D',(string)$award['source_url'])===1,'Invalid exact replay proof');
    $candidate=['earned_at'=>$award['at'],'earned_at_precision'=>$award['precision'],'source_type'=>$award['source_type'],'source_name'=>$award['source_name'],'source_url'=>$award['source_url']];
    $today=$stored['first_recorded_at']??null;
    if(!validInstant($today,$cutoff))return ['status'=>'exact_missing_valid_first_recorded','candidate'=>null,'review'=>$candidate];
    if($candidate['earned_at']>$today)return ['status'=>'exact_after_first_recorded','candidate'=>null,'review'=>$candidate];
    $oldPrecision=$stored['earned_at_precision']??'';
    $supported=(in_array($oldPrecision,C::LEGACY_CONCURRENT_PRECISIONS,true)&&($stored['source_type']??null)==='match')
        ||($oldPrecision==='threshold-reconciled'&&($stored['earned_at']??null)===null);
    if(!$supported){
        $same=true;foreach($candidate as $k=>$v)if(($stored[$k]??null)!==$v)$same=false;
        return ['status'=>$same?'already_verified_exact':'exact_other_precision_review','candidate'=>null,'review'=>$same?null:$candidate];
    }
    $status=($stored['earned_at']??null)===null?'candidate_missing_date':($stored['earned_at']===$candidate['earned_at']?'candidate_same_date':($stored['earned_at']<$candidate['earned_at']?'candidate_date_later':'candidate_date_earlier'));
    return ['status'=>$status,'candidate'=>$candidate];
}
function metaStatus(?array $old,?array $new):?string{
    return match(true){$old===null&&$new===null=>null,$new===null=>'not_reconstructed',$new['at']===null=>'date_uncertain',$old===null=>'missing_award',$old['earned_at']===null=>'missing_date',$old['earned_at']!==$new['at']=>'date_differs',$old['earned_at_precision']!==$new['precision']=>'precision_differs',default=>'unchanged'};
}
function proofKind(?array $r,string $cutoff):string{
    if($r===null)return 'not_reconstructed';
    if($r['at']===null)return 'date_uncertain';
    if(!validInstant($r['at'],$cutoff)||!validInstant($r['earliest'],$cutoff)||!validInstant($r['latest'],$cutoff))return 'invalid_proof';
    if($r['at']===$r['earliest']&&$r['at']===$r['latest'])return 'exact';
    if(substr($r['earliest'],0,10)===substr($r['latest'],0,10)&&substr($r['at'],0,10)===substr($r['earliest'],0,10)){
        // A current-day upper bound clipped by replay time is not a sealed day.
        return $r['latest']===$cutoff?'cutoff_sensitive_day':'day';
    }
    return 'invalid_proof';
}
/** Ledger is a copy. Substitute only supported, exactly replayed existing
 * awards, never grants, estimated dates or review-only evidence. */
function evaluate(array $ledger,array $replay,string $cutoff,array $unstarted):array{
    $old=array_column($ledger,null,'achievement_key');$copy=$old;$base=[];$meta=[];
    foreach(C::concurrentAchievementKeys() as $key){
        $stored=$old[$key]??null;$t=$replay['thresholds'][$key];$a=$replay['awards'][$key]??null;
        if($stored===null&&$t['state']==='not_reconstructed')continue;
        $d=baseDecision($stored,$t,$a,$cutoff);
        if($d['candidate']!==null){
            $next=array_replace($stored,$d['candidate']);
            $test=$next;$test['event_at']=$next['earned_at'];
            if(!C::metaEvidenceEligible($test,$cutoff,false,$unstarted)){$d['review']=$d['candidate'];$d['candidate']=null;$d['status']='exact_candidate_eligibility_review';}
            else $copy[$key]=$next;
        }
        $base[$key]=['stored'=>$stored,'threshold'=>$t,'replayed'=>$a]+$d;
    }
    $before=C::replayMetaAwards($old,$cutoff,$unstarted);
    $after=C::replayMetaAwards($copy,$cutoff,$unstarted);
    foreach(C::metaAchievementKeys() as $key){
        $stored=$old[$key]??null;$b=$before[$key]??null;$a=$after[$key]??null;
        $bs=metaStatus($stored,$b);$as=metaStatus($stored,$a);
        if($bs===null&&$as===null)continue;
        $meta[$key]=['stored'=>$stored,'before'=>$b,'after'=>$a,'before_status'=>$bs??'absent','after_status'=>$as??'absent','before_proof'=>proofKind($b,$cutoff),'after_proof'=>proofKind($a,$cutoff),'replay_changed'=>$a!==$b];
    }
    return ['base'=>$base,'meta'=>$meta,'evidence_counts'=>$replay['evidence_counts'],'lower_peak'=>$replay['lower_peak'],'upper_peak'=>$replay['upper_peak']];
}
final class Audit {
    public function __construct(private PDO $core,private PDO $analytics,private string $club){}
    public function read(callable $fn):mixed{
        try{foreach([$this->core,$this->analytics] as $db)$db->exec('START TRANSACTION READ ONLY');return $fn();}
        finally{foreach([$this->core,$this->analytics] as $db)if($db->inTransaction())$db->rollBack();}
    }
    public function roster():array{return $this->read(fn()=>C::currentAchievementUsers($this->core,$this->club));}
    public function batch(array $requested,string $cutoff):array{
        must(count($requested)>0&&count($requested)<=20,'Batch must contain 1–20 canonical usernames');
        return $this->read(function()use($requested,$cutoff){
            $users=C::currentAchievementUsers($this->core,$this->club,$requested);$out=[];$ledger=[];$boards=[];
            if(!$users)return ['players'=>[],'excluded_noncurrent'=>$requested,'details'=>[]];
            $marks=implode(',',array_fill(0,count($users),'?'));
            $q=$this->analytics->prepare("SELECT username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key IN ($marks) ORDER BY username_key,achievement_key");
            $q->execute(array_merge([$this->club],$users));while($r=$q->fetch(PDO::FETCH_ASSOC))$ledger[$r['username_key']][]=$r;
            $q=C::concurrentGameRows($this->core,$this->club,$users,$cutoff);while($r=$q->fetch(PDO::FETCH_ASSOC))$boards[$r['username_key']][]=$r;
            $unstarted=C::unstartedMatchIds($this->core,$this->club);
            foreach($users as $u)$out[$u]=evaluate($ledger[$u]??[],C::concurrentGameReplay($boards[$u]??[],$cutoff),$cutoff,$unstarted);
            return ['players'=>$users,'excluded_noncurrent'=>array_values(array_diff($requested,$users)),'details'=>$out];
        });
    }
}
function summaryTemplate():array{
    return ['base_rows_checked'=>0,'base_current_stored'=>0,'base_legacy_precision_rows'=>0,'base_exact_correction_candidates'=>0,'base_candidate_players'=>0,'base_status'=>[],'base_stored_status'=>[],'base_missing_awards'=>[],'base_by_achievement'=>[],'base_stored_precisions'=>[],'base_candidate_source_changes'=>0,'evidence_counts'=>[],'meta_before_guarded'=>[],'meta_after_simulated'=>[],'meta_transitions'=>[],'meta_after_proof'=>[],'meta_newly_resolved'=>[],'meta_newly_resolved_by_key'=>[],'meta_replay_changed'=>0,'meta_replay_changed_players'=>0,'meta_after_candidate_dates'=>[],'meta_after_candidate_dates_by_key'=>[],'meta_cutoff_sensitive_day_changes'=>0];
}
function aggregate(array &$s,array $detail):void{
    $candidate=false;$changed=false;
    foreach($detail['evidence_counts'] as $k=>$n)bump($s['evidence_counts'],$k,$n);
    foreach($detail['base'] as $k=>$d){
        $s['base_rows_checked']++;bump($s['base_status'],$d['status']);$s['base_by_achievement'][$k]??=[];bump($s['base_by_achievement'][$k],$d['status']);
        if($d['stored']!==null){
            $s['base_current_stored']++;bump($s['base_stored_status'],$d['status']);$p=(string)$d['stored']['earned_at_precision'];bump($s['base_stored_precisions'],$p);
            if(in_array($p,C::LEGACY_CONCURRENT_PRECISIONS,true))$s['base_legacy_precision_rows']++;
        }else bump($s['base_missing_awards'],$d['threshold']['state']);
        if($d['candidate']!==null){
            $candidate=true;$s['base_exact_correction_candidates']++;
            if(($d['stored']['source_url']??null)!==$d['candidate']['source_url'])$s['base_candidate_source_changes']++;
        }
    }
    foreach($detail['meta'] as $k=>$d){
        if($d['before_status']!=='absent')bump($s['meta_before_guarded'],$d['before_status']);
        if($d['after_status']!=='absent')bump($s['meta_after_simulated'],$d['after_status']);
        if($d['after_status']!=='absent')bump($s['meta_after_proof'],$d['after_proof']);
        bump($s['meta_transitions'],$d['before_status'].' -> '.$d['after_status']);
        if($d['replay_changed']){$changed=true;$s['meta_replay_changed']++;}
        if(!in_array($d['before_proof'],['exact','day'],true)&&in_array($d['after_proof'],['exact','day'],true)){
            bump($s['meta_newly_resolved'],$d['after_proof']);$s['meta_newly_resolved_by_key'][$k]??=[];bump($s['meta_newly_resolved_by_key'][$k],$d['after_proof']);
        }
        if($d['replay_changed']&&in_array($d['after_status'],['date_differs','precision_differs','missing_date','missing_award'],true)){
            if(in_array($d['after_proof'],['exact','day'],true)){
                bump($s['meta_after_candidate_dates'],$d['after_status'].'_'.$d['after_proof']);$s['meta_after_candidate_dates_by_key'][$k]??=[];bump($s['meta_after_candidate_dates_by_key'][$k],$d['after_status'].'_'.$d['after_proof']);
            }elseif($d['after_proof']==='cutoff_sensitive_day')$s['meta_cutoff_sensitive_day_changes']++;
        }
    }
    if($candidate)$s['base_candidate_players']++;
    if($changed)$s['meta_replay_changed_players']++;
}
function main(array $args):void{
    umask(0077);
    must(count($args)>=1,'Usage: php achievement-concurrent-chronology-audit.php /path/to/ACH-G/app --all|--users=one,two --report=new.jsonl');
    $runtime=realpath(array_shift($args));must(is_string($runtime)&&basename($runtime)==='app'&&preg_match('/^2\.17\.0-[a-f0-9]{12}$/D',basename(dirname($runtime)))===1,'Expected ACH-G runtime tree path');
    $release=basename(dirname($runtime));
    foreach(HASHES as $name=>$sha){$f=$runtime.'/server/team-points/src/'.$name;must(is_file($f)&&hash_file('sha256',$f)===$sha,'Unqualified ACH-G runtime file: '.$name);}
    $statePath=dirname($runtime,3).'/state.json';must(is_file($statePath),'No Release Control state');
    $state=json_decode((string)file_get_contents($statePath),true,512,JSON_THROW_ON_ERROR);
    $public=$state['public_release']??null;$head=$state['public_source_head']??null;
    must(($state['mode']??null)==='slots'&&(($public===BASE&&$head===BASE_HEAD)||($public===$release&&is_string($head)&&str_starts_with($head,substr($release,7)))),'Expected promoted ACH-D or the exact ACH-G candidate; no deployment performed');
    $all=false;$users=null;$report=null;
    foreach($args as $arg){if($arg==='--all')$all=true;elseif(str_starts_with($arg,'--users='))$users=explode(',',substr($arg,8));elseif(str_starts_with($arg,'--report='))$report=substr($arg,9);else throw new RuntimeException('Unknown option: '.$arg);}
    must($all!==($users!==null)&&is_string($report)&&$report!=='','Specify exactly one scope and a new report');
    must(is_string(getenv('P2K_TP_CONFIG'))&&is_file((string)getenv('P2K_TP_CONFIG')),'Explicit protected configuration required');
    require_once $runtime.'/server/team-points/src/bootstrap.php';
    $club=strtolower((string)(\p2k_tp_config()['app']['club_slug']??''));must($club==='promote-to-king','Unexpected club');
    $core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();foreach([$core,$analytics] as $db)$db->exec('SET SESSION max_statement_time=20');
    $audit=new Audit($core,$analytics,$club);$roster=$audit->roster();$cutoff=gmdate('Y-m-d H:i:s');
    if($users!==null){$users=array_values(array_unique(array_filter(array_map('p2k_tp_username_key',$users))));must(count($users)>0&&count($users)<=20,'Explicit scope 1–20 canonical users');}
    $requested=$all?$roster:$users;
    $fh=fopen($report,'x');must(is_resource($fh),'Report must be a new private file');
    $s=['read_only'=>true,'scope_complete'=>false,'candidate_release'=>$release,'public_release'=>$public,'scope'=>$all?'initial_current_roster':'explicit_current_members','cutoff_utc'=>$cutoff,'initial_current_members'=>count($roster),'players_checked'=>0,'batches'=>0,'excluded_noncurrent'=>[],'simulation'=>'ACH-G guarded eligibility, existing exact concurrent correction candidates only; no simulated grants']+summaryTemplate();
    try{
        writeLine($fh,['type'=>'header']+$s);
        foreach(array_chunk($requested,20) as $batch){
            $r=$audit->batch($batch,$cutoff);$s['players_checked']+=count($r['players']);$s['batches']++;$s['excluded_noncurrent']=array_merge($s['excluded_noncurrent'],$r['excluded_noncurrent']);
            foreach($r['details'] as $u=>$detail){aggregate($s,$detail);if($detail['base']||$detail['meta'])writeLine($fh,['type'=>'player','username_key'=>$u]+$detail);}
            if($s['batches']%20===0)fwrite(STDERR,"Completed batches: ".$s['batches']."\n");
        }
        $end=$audit->roster();$s['joined_during_audit']=array_values(array_diff($end,$roster));$s['left_during_audit']=array_values(array_diff($roster,$end));
        $s['scope_complete']=true;$s['completed_utc']=gmdate('Y-m-d H:i:s');$s['report_file']=$report;
        writeLine($fh,['type'=>'summary']+$s);
        echo json_encode($s,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)."\n";
    }finally{fclose($fh);}
}
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    try{main(array_slice($argv,1));}catch(\Throwable $e){fwrite(STDERR,'ACH-G stopped: '.$e->getMessage()."\n");exit(1);}
}
