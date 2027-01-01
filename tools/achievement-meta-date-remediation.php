<?php
declare(strict_types=1);
// ACH-E: offline CLI only. Never include this tool in the public runtime.
namespace P2K\MetaAchievementRepair;

use PDO;
use RuntimeException;
use P2K\TeamPoints\AnalyticsBuilder;
use P2K\TeamPoints\AnalyticsRefreshRuntime;
use P2K\TeamPoints\CareerProgression;
use P2K\TeamPoints\PublicReadDatabase;

const RELEASE='2.17.0-ddf845380743';
const SOURCE_HEAD='ddf845380743a18d826edb466a6cd0d92958c89b';
const SCHEMA=1;
const REPAIR_KIND='meta-date-only';

function insist(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException($message);
}
function decodeFile(string $path):array{
    insist(is_file($path)&&!is_link($path),"Missing or unsafe file: $path");
    $bytes=file_get_contents($path);insist($bytes!==false,"Cannot read $path");
    $value=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
    insist(is_array($value),"Invalid JSON: $path");return $value;
}
function encoded(array $value):string{
    return json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}
/** An immutable, fsync'ed file; atomically publish it under its final name.
 * The lock on the work directory serializes all writers. No DB commit
 * may follow a failed journal write. */
function durableFile(string $path,array $value):void{
    insist(!file_exists($path)&&!is_link($path),"Refusing to overwrite $path");
    $tmp=$path.'.tmp-'.bin2hex(random_bytes(6));
    $f=fopen($tmp,'xb');insist($f!==false,"Cannot create $tmp");
    try{
        $data=encoded($value);$offset=0;$len=strlen($data);
        while($offset<$len){$n=fwrite($f,substr($data,$offset));insist(is_int($n)&&$n>0,'Journal write failed');$offset+=$n;}
        insist(fflush($f)&&fsync($f),'Journal flush failed');
    }finally{fclose($f);}
    insist(rename($tmp,$path),"Cannot publish $path");
    // On Linux sync the directory entry too, so a power interruption cannot
    // lose a journal rename after the database has committed.
    $directory=fopen(dirname($path),'r');
    insist($directory!==false,'Cannot open journal directory for sync');
    try{insist(fsync($directory),'Journal directory sync failed');}finally{fclose($directory);}
}
function bump(array &$counts,string $key,int $n=1):void{$counts[$key]=($counts[$key]??0)+$n;}
function keyOf(string $user,string $key):string{return $user."\0".$key;}
function same(?array $a,?array $b):bool{
    if($a===null||$b===null)return $a===$b;
    ksort($a);ksort($b);return $a===$b;
}
function exactDate(mixed $v):bool{
    if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$v))return false;
    $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v,new \DateTimeZone('UTC'));
    return $d!==false&&$d->format('Y-m-d H:i:s')===$v&&$v<=gmdate('Y-m-d H:i:s');
}
/** Qualify only a uniquely reconstructed instant or a single calendar day.
 * A noon placeholder is a day-level representation, not an exact time. */
function proof(string $key,?array $r):?array{
    if($r===null||!exactDate($r['at']??null)||!exactDate($r['earliest']??null)||!exactDate($r['latest']??null))return null;
    $at=$r['at'];$lo=$r['earliest'];$hi=$r['latest'];$p=$r['precision']??null;
    $collector=str_starts_with($key,'collector-');
    if($p===($collector?'collector-threshold':'achievement-threshold')){
        if($at!==$lo||$at!==$hi)return null;
    }elseif($p===($collector?'collector-threshold-day':'breadth-threshold-day')){
        if($lo>=$hi||substr($lo,0,10)!==substr($hi,0,10)||$at!==substr($lo,0,10).' 12:00:00')return null;
    }else return null;
    return ['at'=>$at,'precision'=>$p,'earliest'=>$lo,'latest'=>$hi];
}
function expected(array $p):array{return ['earned_at'=>$p['at'],'earned_at_precision'=>$p['precision']];}
function recordedEvidence(?array $row):?array{
    return $row===null?null:array_intersect_key($row,array_flip(['earned_at','earned_at_precision']));
}
function actionType(array $e):string{
    return $e['original_status']==='precision_differs'?'precision':(str_ends_with($e['expected']['earned_at_precision'],'-day')?'day_date':'exact_date');
}
/** Semantic comparison ignores only last_verified_at, routine maintenance
 * metadata not present in the original audit. Full preimages are journaled. */
function semantic(?array $row):?array{
    if($row===null)return null;
    unset($row['last_verified_at']);return $row;
}
function auditStored(?array $row):?array{
    if($row===null)return null;
    unset($row['club_slug'],$row['last_verified_at']);return $row;
}

final class Repair
{
    private array $keys;
    private AnalyticsBuilder $builder;
    private array $identity;
    private string $work;
    private $guard;
    private $lock;
    public function __construct(private PDO $core,private PDO $analytics,private string $club,string $work,?callable $guard=null){
        $this->keys=CareerProgression::metaAchievementKeys();
        $this->builder=new AnalyticsBuilder($core,$analytics);
        $this->identity=['club_slug'=>$club,'core_database'=>(string)$core->query('SELECT DATABASE()')->fetchColumn(),'analytics_database'=>(string)$analytics->query('SELECT DATABASE()')->fetchColumn(),'release'=>RELEASE,'source_head'=>SOURCE_HEAD,'repair_kind'=>REPAIR_KIND];
        $this->guard=$guard;
        if(!is_dir($work))insist(mkdir($work,0700,true),"Cannot create $work");
        insist(!is_link($work)&&is_dir($work)&&!((fileperms($work)&077)!==0),'Work directory must be private (0700)');
        $this->work=rtrim((string)realpath($work),'/');
        $this->lock=fopen($this->work.'/operation.lock','c+');
        insist(is_resource($this->lock)&&flock($this->lock,LOCK_EX|LOCK_NB),'Another remediation process is running');
    }
    private function planPath():string{return $this->work.'/plan.json';}
    private function sha():string{return (string)hash_file('sha256',$this->planPath());}
    private function batchPath(int $i):string{return $this->work.'/batch-'.sprintf('%04d',$i).'.json';}
    private function donePath(int $i):string{return $this->work.'/batch-'.sprintf('%04d',$i).'.applied.json';}
    private function rolledPath(int $i):string{return $this->work.'/batch-'.sprintf('%04d',$i).'.rolledback.json';}

    /** Validate the complete single-file ACH-D audit, including every detail
     * and every per-achievement subtotal. The audit has no release field;
     * the sealed runtime and exact fresh replay independently qualify writes. */
    public function audit(string $path):array{
        insist(is_file($path)&&!is_link($path),'Missing or unsafe audit file');
        $bytes=file_get_contents($path);insist($bytes!==false,'Cannot read audit');
        $r=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
        insist(is_array($r)&&($r['read_only']??null)===true&&($r['scope_complete']??null)===true&&($r['scope']??null)==='initial_current_roster'&&($r['club_slug']??null)===$this->club,'Complete current-roster ACH-D audit required');
        $users=$r['players_checked']??null;$batches=$r['batches']??null;
        insist(is_int($users)&&$users>0&&$users===($r['initial_current_members']??null)&&is_int($batches)&&$batches>0&&$batches<= $users&&$batches*20>=$users,'Audit population or batch count mismatch');
        insist(($r['excluded_noncurrent']??null)===[]&&($r['joined_during_audit']??null)===[]&&($r['left_during_audit']??null)===[],'Audit roster changed; run a fresh complete audit');
        insist(exactDate($r['started_utc']??null)&&exactDate($r['completed_utc']??null)&&$r['started_utc']<=$r['completed_utc'],'Invalid audit time range');
        insist(is_array($r['counts']??null)&&is_array($r['by_achievement']??null)&&is_array($r['differences']??null),'Missing audit detail');
        $statuses=['unchanged','not_reconstructed','date_uncertain','date_differs','precision_differs','missing_award','missing_date'];
        foreach($r['counts'] as $status=>$n)insist(in_array($status,$statuses,true)&&is_int($n)&&$n>=0,'Invalid audit count');
        insist(array_sum($r['counts'])===($r['achievements_checked']??null)&&$r['achievements_checked']<=$users*count($this->keys),'Audit total mismatch');
        $counts=[];$by=[];$seen=[];$members=[];$candidates=[];$excluded=[];$types=[];
        foreach($r['differences'] as $d){
            insist(is_array($d),'Invalid audit row');
            $u=$d['username_key']??null;$key=$d['achievement_key']??null;$status=$d['status']??null;
            insist(is_string($u)&&$u!==''&&\p2k_tp_username_key($u)===$u&&in_array($key,$this->keys,true)&&in_array($status,array_slice($statuses,1),true),'Invalid audit difference');
            $id=keyOf($u,$key);insist(!isset($seen[$id]),'Duplicate audit difference');$seen[$id]=true;$members[$u]=true;bump($counts,$status);
            if(!isset($by[$key]))$by[$key]=[];bump($by[$key],$status);
            if(!in_array($status,['date_differs','precision_differs'],true))continue;
            $old=$d['stored']??null;
            insist(is_array($old)&&($old['username_key']??null)===$u&&($old['achievement_key']??null)===$key&&is_string($old['earned_at']??null)&&is_string($old['earned_at_precision']??null),'Invalid audit preimage');
            foreach(['source_type','source_name','source_url','first_recorded_at'] as $field)insist(array_key_exists($field,$old),'Incomplete audit preimage');
            $p=proof($key,$d['replayed']??null);
            if($p===null||$p['latest']>$r['completed_utc']){
                $excluded[]=['username_key'=>$u,'achievement_key'=>$key,'status'=>'unsupported_evidence','audited'=>$d];continue;
            }
            $new=expected($p);
            insist(($status==='date_differs'&&$old['earned_at']!==$new['earned_at'])||($status==='precision_differs'&&$old['earned_at']===$new['earned_at']&&$old['earned_at_precision']!==$new['earned_at_precision']),'Audit difference inconsistent with proof');
            $e=['username_key'=>$u,'achievement_key'=>$key,'original_status'=>$status,'audited_before'=>$old,'expected'=>$new,'proof'=>$p];
            $candidates[$u][]=$e;bump($types,actionType($e));
        }
        insist(count($members)<=$users,'More distinct difference players than audited players');
        $expectedCounts=$r['counts'];unset($expectedCounts['unchanged']);
        insist(same($counts,$expectedCounts),'Audit status counts do not match details');
        insist(count($by)===count($r['by_achievement']),'Audit achievement subtotal mismatch');
        foreach($by as $key=>$v)insist(same($v,$r['by_achievement'][$key]??null),'Audit achievement subtotal differs: '.$key);
        ksort($candidates,SORT_STRING);$out=[];
        foreach(array_chunk(array_keys($candidates),20) as $group){$entries=[];foreach($group as $u)array_push($entries,...$candidates[$u]);$out[]=['users'=>$group,'entries'=>$entries];}
        return ['digest'=>hash('sha256',$bytes),'counts'=>$r['counts'],'players'=>$users,'batches'=>$out,'excluded'=>$excluded,'candidate_types'=>$types];
    }
    private function rows(array $users,bool $locked):array{
        if(!$users)return [];
        $marks=implode(',',array_fill(0,count($users),'?'));$km=implode(',',array_fill(0,count($this->keys),'?'));
        $q=$this->analytics->prepare("SELECT club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key IN ($marks) AND achievement_key IN ($km) ORDER BY username_key,achievement_key".($locked?' FOR UPDATE':''));
        $q->execute(array_merge([$this->club],$users,$this->keys));$out=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC))$out[keyOf($r['username_key'],$r['achievement_key'])]=$r;
        return $out;
    }
    private function replay(array $users):array{
        $report=$this->builder->previewMetaAchievementDates($this->club,$users);$out=[];
        foreach($report['differences'] as $d)$out[keyOf($d['username_key'],$d['achievement_key'])]=$d;
        return ['differences'=>$out,'eligible'=>array_fill_keys($report['players'],true)];
    }
    /** An absent diff is an unchanged replay only for an explicitly eligible
     * current member with the matching stored date and precision. */
    private function check(array $e,?array $current,?array $fresh,bool $eligible,bool $fromPlan):string{
        if(!$eligible)return 'noncurrent';
        $expected=$e['expected'];
        $freshProof=$fresh===null?null:proof($e['achievement_key'],$fresh['replayed']??null);
        if(same(recordedEvidence($current),$expected)&&($fresh===null||same($freshProof,$e['proof'])))return 'already_converged';
        if($fresh===null||!same($freshProof,$e['proof']))return 'replay_changed';
        if($current===null||!in_array($fresh['status'],['date_differs','precision_differs'],true))return 'ledger_changed';
        if($fromPlan){
            if(!same(semantic($current),$e['planned_before']))return 'ledger_changed';
        }elseif(!same(auditStored($current),$e['audited_before']))return 'ledger_changed';
        return 'ready';
    }
    private function readOnly(callable $fn):mixed{
        $this->core->exec('START TRANSACTION READ ONLY');try{
            $this->analytics->exec('START TRANSACTION READ ONLY');try{return $fn();}
            finally{if($this->analytics->inTransaction())$this->analytics->rollBack();}
        }finally{if($this->core->inTransaction())$this->core->rollBack();}
    }
    /** The same flock used by the scheduled achievement lane. Acquire and
     * release per batch; do not hold it across the entire campaign. */
    private function transaction(callable $fn):mixed{
        if($this->guard!==null)($this->guard)();
        [, $path]=AnalyticsRefreshRuntime::paths($this->club,'achievements');
        $handle=fopen($path,'c+');insist(is_resource($handle),'Maintenance lock unavailable');
        $deadline=microtime(true)+45;
        try{
            while(!flock($handle,LOCK_EX|LOCK_NB)){if(microtime(true)>=$deadline)throw new RuntimeException('Achievement maintenance busy; rerun to resume');usleep(250000);}
            if($this->guard!==null)($this->guard)();
            $this->core->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->core->exec('START TRANSACTION READ ONLY');
            try{
                $this->analytics->beginTransaction();
                try{$result=$fn();$this->analytics->commit();return $result;}
                catch(\Throwable $e){if($this->analytics->inTransaction())$this->analytics->rollBack();throw $e;}
            }finally{if($this->core->inTransaction())$this->core->rollBack();}
        }finally{flock($handle,LOCK_UN);fclose($handle);}
    }
    public function dryRun(string $auditFile):array{
        if(is_file($this->planPath())){
            $plan=$this->loadPlan();$audit=$this->audit($auditFile);
            insist($plan['audit_digest']===$audit['digest'],'Existing plan belongs to a different audit');
            return $this->planSummary($plan);
        }
        $audit=$this->audit($auditFile);$batches=[];$counts=[];$skips=$audit['excluded'];
        if($skips)$counts['unsupported_evidence']=count($skips);
        foreach($audit['batches'] as $i=>$b){
            $ready=$this->readOnly(function()use($b,&$counts,&$skips){
                $rows=$this->rows($b['users'],false);$replay=$this->replay($b['users']);$fresh=$replay['differences'];$out=[];
                foreach($b['entries'] as $e){
                    $id=keyOf($e['username_key'],$e['achievement_key']);$current=$rows[$id]??null;
                    $state=$this->check($e,$current,$fresh[$id]??null,isset($replay['eligible'][$e['username_key']]),false);
                    if($state!=='ready'){bump($counts,$state);$skips[]=['username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key'],'status'=>$state,'audited'=>$e,'current'=>$current,'fresh'=>$fresh[$id]??null];continue;}
                    bump($counts,'planned_'.actionType($e));
                    $e['planned_before']=semantic($current);unset($e['audited_before']);$out[]=$e;
                }
                return $out;
            });
            if($ready)$batches[]=['users'=>array_values(array_unique(array_column($ready,'username_key'))),'entries'=>$ready];
            if(($i+1)%10===0)fwrite(STDERR,"Dry-run batches: ".($i+1)."/".count($audit['batches'])."\n");
        }
        $plan=['schema'=>SCHEMA,'identity'=>$this->identity,'created_utc'=>gmdate('Y-m-d H:i:s'),'audit_digest'=>$audit['digest'],'audit_counts'=>$audit['counts'],'audit_players'=>$audit['players'],'audit_candidate_types'=>$audit['candidate_types'],'counts'=>$counts,'batches'=>$batches,'skipped'=>$skips];
        durableFile($this->planPath(),$plan);return $this->planSummary($plan);
    }
    private function loadPlan():array{
        $p=decodeFile($this->planPath());
        insist(($p['schema']??null)===SCHEMA&&same($p['identity']??null,$this->identity)&&is_array($p['batches']??null)&&is_array($p['counts']??null),'Plan schema, database or release mismatch');
        $seen=[];$actual=[];
        foreach($p['batches'] as $b){
            $users=$b['users']??null;$entries=$b['entries']??null;
            insist(is_array($users)&&count($users)>=1&&count($users)<=20&&count(array_unique($users))===count($users)&&is_array($entries)&&count($entries)>0,'Invalid plan batch');
            $scope=array_fill_keys($users,true);$used=[];
            foreach($entries as $e){
                $u=$e['username_key']??null;$key=$e['achievement_key']??null;$old=$e['planned_before']??null;
                insist(is_string($u)&&isset($scope[$u])&&\p2k_tp_username_key($u)===$u&&in_array($key,$this->keys,true)&&in_array($e['original_status']??null,['date_differs','precision_differs'],true)&&is_array($old)&&($old['club_slug']??null)===$this->club&&($old['username_key']??null)===$u&&($old['achievement_key']??null)===$key,'Invalid plan entry');
                $pr=proof($key,$e['proof']??null);
                insist($pr!==null&&same($pr,$e['proof'])&&same(expected($pr),$e['expected']??null),'Invalid plan proof');
                insist(($e['original_status']==='date_differs'&&$old['earned_at']!==$pr['at'])||($e['original_status']==='precision_differs'&&$old['earned_at']===$pr['at']&&$old['earned_at_precision']!==$pr['precision']),'Plan action does not match preimage');
                $id=keyOf($u,$key);insist(!isset($seen[$id]),'Duplicate plan row');$seen[$id]=true;$used[$u]=true;bump($actual,'planned_'.actionType($e));
            }
            insist(count($used)===count($scope),'Plan batch has unused users');
        }
        foreach(['planned_exact_date','planned_day_date','planned_precision'] as $k)insist(($p['counts'][$k]??0)===($actual[$k]??0),'Plan count mismatch');
        return $p;
    }
    private function planSummary(array $p):array{
        $sha=$this->sha();return ['mode'=>'dry-run','read_only'=>true,'release'=>RELEASE,'audit_counts'=>$p['audit_counts'],'audit_candidate_types'=>$p['audit_candidate_types'],'counts'=>$p['counts'],'batches'=>count($p['batches']),'plan_sha256'=>$sha,'apply_confirmation'=>'APPLY-'.$sha,'work_directory'=>$this->work];
    }
    private function checkConfirmation(string $mode,string $confirmation):string{
        $sha=$this->sha();insist(hash_equals(strtoupper($mode).'-'.$sha,$confirmation),'Plan confirmation mismatch. Use the exact token printed by dry-run.');return $sha;
    }
    private function after(array $e,array $before,string $now):array{
        return array_replace($before,$e['expected'],['last_verified_at'=>$now]);
    }
    /** Deliberately no INSERT or DELETE path, including during rollback.
     * Date, precision and routine verification metadata are the only fields
     * that can be changed by this tool. */
    private function writeRow(array $from,array $to):void{
        $id=[$from['club_slug'],$from['username_key'],$from['achievement_key']];
        insist($id[0]===$this->club&&in_array($id[2],$this->keys,true),'Out-of-scope write');
        $immutable=static fn(array $r):array=>array_diff_key($r,array_flip(['earned_at','earned_at_precision','last_verified_at']));
        insist(same($immutable($from),$immutable($to)),'Refusing to modify ownership, identity, source or discovery metadata');
        $q=$this->analytics->prepare('UPDATE p2k_an_achievement_unlocks SET earned_at=?,earned_at_precision=?,last_verified_at=? WHERE club_slug=? AND username_key=? AND achievement_key=?');
        $q->execute(array_merge([$to['earned_at'],$to['earned_at_precision'],$to['last_verified_at']],$id));
        insist($q->rowCount()===1,'Unexpected affected row count; transaction aborted');
    }
    private function ensureCurrent(array $ops):void{
        if(!$ops)return;
        $users=array_values(array_unique(array_map(static fn($op)=>$op['after']['username_key'],$ops)));
        $current=CareerProgression::currentAchievementUsers($this->core,$this->club,$users);
        insist(count($current)===count($users),'Membership changed before write; batch not committed');
    }
    private function readJournal(int $i,string $sha,array $batch):array{
        $j=decodeFile($this->batchPath($i));insist(($j['schema']??null)===SCHEMA&&($j['plan_sha256']??null)===$sha&&($j['batch']??null)===$i&&($j['users']??null)===$batch['users']&&is_array($j['operations']??null)&&is_array($j['counts']??null),'Journal identity mismatch');
        $entries=[];$seen=[];
        foreach($batch['entries'] as $e)$entries[keyOf($e['username_key'],$e['achievement_key'])]=$e;
        foreach($j['operations'] as $op){
            $a=$op['after']??null;$before=$op['before']??null;
            insist(is_array($a)&&is_string($a['username_key']??null)&&is_string($a['achievement_key']??null)&&$a['club_slug']===$this->club&&exactDate($a['last_verified_at']??null),'Invalid journal postimage');
            $id=keyOf($a['username_key'],$a['achievement_key']);$e=$entries[$id]??null;
            insist(is_array($before)&&$e!==null&&!isset($seen[$id])&&same(semantic($before),$e['planned_before'])&&same($a,$this->after($e,$before,$a['last_verified_at'])),'Journal operation does not match sealed plan');
            insist(array_key_exists('last_verified_at',$before)&&$before['club_slug']===$this->club,'Invalid journal preimage');
            $seen[$id]=true;
        }
        return $j;
    }
    /** Only continue an interrupted batch if every locked row is still
     * precisely before or precisely after the entire intent. */
    private function applyBatch(array $b,int $i,string $sha):array{
        return $this->transaction(function()use($b,$i,$sha){
            $rows=$this->rows($b['users'],true);$replay=$this->replay($b['users']);$fresh=$replay['differences'];
            if(is_file($this->batchPath($i))){
                $j=$this->readJournal($i,$sha,$b);$allBefore=true;$allAfter=true;
                foreach($j['operations'] as $op){$a=$op['after'];$id=keyOf($a['username_key'],$a['achievement_key']);$current=$rows[$id]??null;$allBefore=$allBefore&&same($current,$op['before']);$allAfter=$allAfter&&same($current,$a);}
                if($allAfter)return $j;
                insist($allBefore,'Interrupted batch has mixed or changed rows; inspect journal before resuming');
                // A failed transaction can be retried only after the same
                // evidence is reconstructed again for every journaled op.
                $entries=[];foreach($b['entries'] as $e)$entries[keyOf($e['username_key'],$e['achievement_key'])]=$e;
                foreach($j['operations'] as $op){
                    $a=$op['after'];$id=keyOf($a['username_key'],$a['achievement_key']);
                    $r=$fresh[$id]??null;
                    insist(isset($replay['eligible'][$a['username_key']])&&$r!==null&&same(proof($a['achievement_key'],$r['replayed']??null),$entries[$id]['proof']),'Interrupted batch membership or source evidence changed; inspect journal');
                }
                $this->ensureCurrent($j['operations']);
                foreach($j['operations'] as $op)$this->writeRow($op['before'],$op['after']);
                $written=$this->rows($b['users'],true);
                foreach($j['operations'] as $op){$a=$op['after'];insist(same($written[keyOf($a['username_key'],$a['achievement_key'])]??null,$a),'Persisted retry differs from journal');}
                return $j;
            }
            $ops=[];$counts=[];$skips=[];$now=(string)$this->analytics->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            foreach($b['entries'] as $e){
                $id=keyOf($e['username_key'],$e['achievement_key']);$current=$rows[$id]??null;
                $state=$this->check($e,$current,$fresh[$id]??null,isset($replay['eligible'][$e['username_key']]),true);
                if($state!=='ready'){bump($counts,$state);$skips[]=['username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key'],'status'=>$state,'planned'=>$e,'current'=>$current,'fresh'=>$fresh[$id]??null];continue;}
                $ops[]=['before'=>$current,'after'=>$this->after($e,$current,$now)];bump($counts,'corrected_'.actionType($e));
            }
            $j=['schema'=>SCHEMA,'plan_sha256'=>$sha,'batch'=>$i,'users'=>$b['users'],'created_utc'=>$now,'counts'=>$counts,'skipped'=>$skips,'operations'=>$ops];
            $this->ensureCurrent($ops);
            durableFile($this->batchPath($i),$j);
            $this->ensureCurrent($ops);
            foreach($ops as $op)$this->writeRow($op['before'],$op['after']);
            // Detect any DB-side coercion/truncation before committing.
            $written=$this->rows($b['users'],true);
            foreach($ops as $op){$a=$op['after'];insist(same($written[keyOf($a['username_key'],$a['achievement_key'])]??null,$a),'Persisted row differs from journal; transaction aborted');}
            return $j;
        });
    }
    private function marker(string $path,string $sha,int $batch):void{
        if(is_file($path)){
            $m=decodeFile($path);insist(($m['plan_sha256']??null)===$sha&&($m['batch']??null)===$batch,'Marker identity mismatch');return;
        }
        durableFile($path,['plan_sha256'=>$sha,'batch'=>$batch,'utc'=>gmdate('Y-m-d H:i:s')]);
    }
    public function apply(string $confirm,int $maxBatches=0):array{
        $p=$this->loadPlan();$sha=$this->checkConfirmation('apply',$confirm);
        insist(!file_exists($this->work.'/rollback-started.json'),'Rollback has been initiated; create a new plan for later repair');
        $counts=[];$done=0;$ran=0;
        foreach($p['batches'] as $n=>$b){
            $i=$n+1;$marker=$this->donePath($i);
            if(is_file($marker)){$this->marker($marker,$sha,$i);$j=$this->readJournal($i,$sha,$b);}
            else{
                if($maxBatches>0&&$ran>=$maxBatches)break;
                $j=$this->applyBatch($b,$i,$sha);$this->marker($marker,$sha,$i);$ran++;
                if($i%5===0||$i===count($p['batches']))fwrite(STDERR,"Applied batches: $i/".count($p['batches'])."\n");
                usleep(100000);
            }
            $done++;foreach($j['counts'] as $k=>$v)bump($counts,$k,$v);
        }
        return ['mode'=>'apply','release'=>RELEASE,'complete'=>$done===count($p['batches']),'batches_done'=>$done,'batches_total'=>count($p['batches']),'counts'=>$counts,'rollback_confirmation'=>'ROLLBACK-'.$sha,'work_directory'=>$this->work];
    }
    public function rollback(string $confirm,int $maxBatches=0):array{
        $p=$this->loadPlan();$sha=$this->checkConfirmation('rollback',$confirm);
        $this->marker($this->work.'/rollback-started.json',$sha,0);$counts=[];$done=0;$ran=0;$total=0;
        for($i=count($p['batches']);$i>=1;$i--){
            if(!is_file($this->batchPath($i)))continue;$total++;
            $j=$this->readJournal($i,$sha,$p['batches'][$i-1]);$marker=$this->rolledPath($i);
            if(!is_file($marker)){
                if($maxBatches>0&&$ran>=$maxBatches)continue;
                $this->transaction(function()use($j){
                    $rows=$this->rows($j['users'],true);
                    // Preflight the entire batch before performing any write.
                    foreach($j['operations'] as $op){$a=$op['after'];$current=$rows[keyOf($a['username_key'],$a['achievement_key'])]??null;insist(same($current,$op['before'])||same($current,$a),'Rollback conflict: row changed since remediation; no writes in this batch');}
                    foreach($j['operations'] as $op){$a=$op['after'];$current=$rows[keyOf($a['username_key'],$a['achievement_key'])]??null;if(!same($current,$op['before']))$this->writeRow($a,$op['before']);}
                    $written=$this->rows($j['users'],true);
                    foreach($j['operations'] as $op){$a=$op['after'];insist(same($written[keyOf($a['username_key'],$a['achievement_key'])]??null,$op['before']),'Rollback verification failed');}
                });
                $this->marker($marker,$sha,$i);$ran++;
                if($ran%5===0)fwrite(STDERR,"Rolled back $ran batches\n");
                usleep(100000);
            }else $this->marker($marker,$sha,$i);
            $done++;foreach($j['operations'] as $op)bump($counts,'original_rows_restored');
        }
        return ['mode'=>'rollback','release'=>RELEASE,'complete'=>$done===$total,'batches_done'=>$done,'batches_total'=>$total,'counts'=>$counts,'work_directory'=>$this->work];
    }
}

function main(array $args):void{
    umask(0077);
    insist(count($args)>=3,'Usage: php achievement-meta-date-remediation.php /path/to/ACH-D/app /path/to/complete-audit.json /path/to/private-work [--dry-run|--apply|--rollback] [--confirm=TOKEN] [--max-batches=N]');
    [$runtime,$audit,$work]=array_slice($args,0,3);$runtime=rtrim($runtime,'/');$mode='dry-run';$specified=false;$confirm='';$max=0;
    foreach(array_slice($args,3) as $arg){
        if(in_array($arg,['--dry-run','--apply','--rollback'],true)){insist(!$specified,'Only one mode allowed');$specified=true;$mode=substr($arg,2);}
        elseif(str_starts_with($arg,'--confirm='))$confirm=substr($arg,10);
        elseif(preg_match('/^--max-batches=([0-9]+)$/D',$arg,$m))$max=(int)$m[1];
        else throw new RuntimeException('Unknown option: '.$arg);
    }
    insist($mode!=='dry-run'||$confirm==='','Dry-run does not accept a write confirmation');
    // Seal against the exact qualified runtime, not a mutable checkout.
    $hashes=['AnalyticsBuilder.php'=>'5b32e8844908787dbacaccb0961a9af6d7b0858b6adc484c0b6b2777d99ab80d','CareerProgression.php'=>'b952f937c305c1a075f5e8bdb59a1e34eb265245d46130d0617e5c280aa7bc9b'];
    insist(basename(dirname($runtime))===RELEASE&&basename($runtime)==='app','Expected exact ACH-D runtime tree');
    foreach($hashes as $name=>$sha){$file=$runtime.'/server/team-points/src/'.$name;insist(is_file($file)&&hash_file('sha256',$file)===$sha,"Unqualified runtime file: $name");}
    $statePath=dirname($runtime,3).'/state.json';
    $guard=static function()use($statePath){
        $s=decodeFile($statePath);
        insist(($s['mode']??null)==='slots'&&($s['public_release']??null)===RELEASE&&($s['public_source_head']??null)===SOURCE_HEAD,'Promote the exact ACH-D release before applying or rolling back');
    };
    if($mode!=='dry-run')$guard();
    insist(is_string(getenv('P2K_TP_CONFIG'))&&is_file((string)getenv('P2K_TP_CONFIG')),'Explicit protected production configuration required');
    require_once $runtime.'/server/team-points/src/bootstrap.php';
    $club=strtolower((string)(\p2k_tp_config()['app']['club_slug']??''));
    insist($club==='promote-to-king','Unexpected club slug');
    $core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();
    foreach([$core,$analytics] as $db){$db->exec('SET SESSION max_statement_time=20');$db->exec('SET SESSION innodb_lock_wait_timeout=5');}
    $repair=new Repair($core,$analytics,$club,$work,$guard);
    $report=match($mode){'dry-run'=>$repair->dryRun($audit),'apply'=>$repair->apply($confirm,$max),'rollback'=>$repair->rollback($confirm,$max)};
    echo encoded($report);
}

if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    try{main(array_slice($argv,1));}catch(\Throwable $e){fwrite(STDERR,"ACH-E stopped: ".$e->getMessage()."\n");exit(1);}
}
