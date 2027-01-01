<?php
declare(strict_types=1);
// ACH-C: offline CLI only. Never include this tool in the public runtime.
namespace P2K\AchievementRepair;

use PDO;
use RuntimeException;
use P2K\TeamPoints\AnalyticsBuilder;
use P2K\TeamPoints\AnalyticsRefreshRuntime;
use P2K\TeamPoints\CareerProgression;
use P2K\TeamPoints\PublicReadDatabase;

const RELEASE='2.17.0-9169785f83cb';
const SOURCE_HEAD='9169785f83cb15ef331be3e360bb01ae8a5b306d';
const SCHEMA=1;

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
function evidence(?array $r):?array{
    if($r===null||!exactDate($r['at']??null)||($r['precision']??null)!=='match-result'||($r['source_type']??null)!=='match'||!is_string($r['source_url']??null)||!is_string($r['source_name']??null))return null;
    $url=\p2k_tp_chess_web_url($r['source_url'],'match');
    if(!preg_match('~^https://www\.chess\.com/club/matches/[0-9]+(?:[/?#].*)?$~D',$url))return null;
    return ['earned_at'=>$r['at'],'earned_at_precision'=>'match-result','source_type'=>'match','source_name'=>$r['source_name'],'source_url'=>$url];
}
function recordedEvidence(?array $row):?array{
    return $row===null?null:array_intersect_key($row,array_flip(['earned_at','earned_at_precision','source_type','source_name','source_url']));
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
        $this->keys=CareerProgression::matchResultAchievementKeys();
        $this->builder=new AnalyticsBuilder($core,$analytics);
        $this->identity=['club_slug'=>$club,'core_database'=>(string)$core->query('SELECT DATABASE()')->fetchColumn(),'analytics_database'=>(string)$analytics->query('SELECT DATABASE()')->fetchColumn(),'release'=>RELEASE,'source_head'=>SOURCE_HEAD];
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

    /** Validate every page and the final full-population summary, not just
     * the 4,645 selected differences. Preserve the audit files untouched. */
    public function audit(string $dir):array{
        $summary=decodeFile(rtrim($dir,'/').'/summary.json');
        insist(($summary['release']??null)===RELEASE&&($summary['read_only']??null)===true&&($summary['scope_complete']??null)===true,'Full matching ACH-B audit required');
        $paths=glob(rtrim($dir,'/').'/page-*.json')?:[];sort($paths,SORT_STRING);
        insist(count($paths)>0&&count($paths)===(int)($summary['batches']??0),'Audit page count mismatch');
        $counts=[];$users=0;$last='';$candidates=[];$excluded=[];$hash=hash_init('sha256');
        foreach($paths as $i=>$path){
            insist(basename($path)===sprintf('page-%06d.json',$i+1),'Non-contiguous audit page sequence');
            $bytes=file_get_contents($path);insist($bytes!==false&&!is_link($path),'Cannot read audit page');
            hash_update($hash,basename($path)."\0".hash('sha256',$bytes));
            $p=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
            $players=$p['players']??null;$differences=$p['differences']??null;
            insist(($p['read_only']??null)===true&&($p['club_slug']??null)===$this->club&&is_array($players)&&count($players)<=20&&is_array($differences)&&is_array($p['counts']??null),'Invalid audit page');
            insist(($p['has_more']??null)===($i<count($paths)-1),'Premature or missing final page');
            $scope=[];
            foreach($players as $u){
                insist(is_string($u)&&$u!==''&&strcmp($u,$last)>0&&\p2k_tp_username_key($u)===$u,'Nonmonotonic audit player scope');
                $last=$u;$scope[$u]=true;$users++;
            }
            if($p['has_more'])insist(count($players)>0&&$p['next_after']===$last,'Invalid page cursor');
            else insist(($p['next_after']??null)===null,'Invalid final cursor');
            $local=[];$seen=[];
            foreach($differences as $d){
                $u=$d['username_key']??null;$key=$d['achievement_key']??null;$status=$d['status']??null;
                insist(is_string($u)&&isset($scope[$u])&&in_array($key,$this->keys,true)&&in_array($status,['date_differs','missing_award','not_reconstructed','date_uncertain','missing_date','evidence_differs'],true),'Invalid audit difference');
                $id=keyOf($u,$key);insist(!isset($seen[$id]),'Duplicate audit difference');$seen[$id]=true;bump($local,$status);
                if(!in_array($status,['date_differs','missing_award'],true))continue;
                $old=$d['stored']??null;$new=evidence($d['replayed']??null);
                insist(($status==='missing_award'&&$old===null)||($status==='date_differs'&&is_array($old)&&($old['username_key']??null)===$u&&($old['achievement_key']??null)===$key&&is_string($old['earned_at']??null)&&($old['earned_at']??null)!==($new['earned_at']??null)),'Invalid audit preimage');
                if($new===null){$excluded[]=['username_key'=>$u,'achievement_key'=>$key,'status'=>'unsupported_evidence','audited'=>$d];continue;}
                $candidates[$u][]=['username_key'=>$u,'achievement_key'=>$key,'original_status'=>$status,'audited_before'=>$old,'expected'=>$new];
            }
            foreach($p['counts'] as $s=>$n){
                insist(is_int($n)&&$n>=0&&($s==='unchanged'||($local[$s]??null)===$n),'Audit counts do not match details');
                bump($counts,$s,$n);
            }
            foreach($local as $s=>$n)insist(($p['counts'][$s]??null)===$n,'Missing audit status count');
        }
        insist($users===($summary['players_checked']??null)&&array_sum($counts)===($summary['achievements_checked']??null)&&same($counts,$summary['counts']??null),'Audit summary totals mismatch');
        hash_update($hash,hash_file('sha256',rtrim($dir,'/').'/summary.json'));
        $batches=[];foreach(array_chunk(array_keys($candidates),20) as $group){$entries=[];foreach($group as $u)array_push($entries,...$candidates[$u]);$batches[]=['users'=>$group,'entries'=>$entries];}
        return ['digest'=>hash_final($hash),'counts'=>$counts,'players'=>$users,'batches'=>$batches,'excluded'=>$excluded];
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
        $report=$this->builder->previewMatchResultAchievementDates($this->club,$users);$out=[];
        foreach($report['differences'] as $d)$out[keyOf($d['username_key'],$d['achievement_key'])]=$d;
        return $out;
    }
    /** An absent diff is an unchanged replay, not proof of an absent award.
     * Already-converged rows are recognized without writing them. */
    private function check(array $e,?array $current,?array $fresh,bool $fromPlan):string{
        $expected=$e['expected'];
        $freshEvidence=$fresh===null?null:evidence($fresh['replayed']??null);
        if(same(recordedEvidence($current),$expected)&&($fresh===null||same($freshEvidence,$expected)))return 'already_converged';
        if($fresh===null||!same($freshEvidence,$expected))return 'replay_changed';
        if(!in_array($fresh['status'],['date_differs','missing_award'],true))return 'ledger_changed';
        if($fromPlan){
            if(!same(semantic($current),$e['planned_before']))return 'ledger_changed';
        }elseif(!same(auditStored($current),$e['audited_before']))return 'ledger_changed';
        if(($e['original_status']==='missing_award')!==($current===null))return 'ledger_changed';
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
            $this->core->exec('START TRANSACTION READ ONLY');
            try{
                $this->analytics->beginTransaction();
                try{$result=$fn();$this->analytics->commit();return $result;}
                catch(\Throwable $e){if($this->analytics->inTransaction())$this->analytics->rollBack();throw $e;}
            }finally{if($this->core->inTransaction())$this->core->rollBack();}
        }finally{flock($handle,LOCK_UN);fclose($handle);}
    }
    public function dryRun(string $auditDir):array{
        if(is_file($this->planPath())){
            $plan=$this->loadPlan();$audit=$this->audit($auditDir);
            insist($plan['audit_digest']===$audit['digest'],'Existing plan belongs to a different audit');
            return $this->planSummary($plan);
        }
        $audit=$this->audit($auditDir);$batches=[];$counts=[];$skips=$audit['excluded'];
        if($skips)$counts['unsupported_evidence']=count($skips);
        foreach($audit['batches'] as $i=>$b){
            $ready=$this->readOnly(function()use($b,&$counts,&$skips){
                $rows=$this->rows($b['users'],false);$fresh=$this->replay($b['users']);$out=[];
                foreach($b['entries'] as $e){
                    $id=keyOf($e['username_key'],$e['achievement_key']);$current=$rows[$id]??null;
                    $state=$this->check($e,$current,$fresh[$id]??null,false);
                    if($state!=='ready'){bump($counts,$state);$skips[]=['username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key'],'status'=>$state,'audited'=>$e,'current'=>$current,'fresh'=>$fresh[$id]??null];continue;}
                    bump($counts,$current===null?'planned_grant':'planned_date');
                    $e['planned_before']=semantic($current);unset($e['audited_before']);$out[]=$e;
                }
                return $out;
            });
            if($ready)$batches[]=['users'=>array_values(array_unique(array_column($ready,'username_key'))),'entries'=>$ready];
            if(($i+1)%10===0)fwrite(STDERR,"Dry-run batches: ".($i+1)."/".count($audit['batches'])."\n");
        }
        $plan=['schema'=>SCHEMA,'identity'=>$this->identity,'created_utc'=>gmdate('Y-m-d H:i:s'),'audit_digest'=>$audit['digest'],'audit_counts'=>$audit['counts'],'audit_players'=>$audit['players'],'counts'=>$counts,'batches'=>$batches,'skipped'=>$skips];
        durableFile($this->planPath(),$plan);return $this->planSummary($plan);
    }
    private function loadPlan():array{
        $p=decodeFile($this->planPath());
        insist(($p['schema']??null)===SCHEMA&&same($p['identity']??null,$this->identity)&&is_array($p['batches']??null),'Plan schema, database or release mismatch');
        return $p;
    }
    private function planSummary(array $p):array{
        $sha=$this->sha();return ['mode'=>'dry-run','read_only'=>true,'release'=>RELEASE,'audit_counts'=>$p['audit_counts'],'counts'=>$p['counts'],'batches'=>count($p['batches']),'plan_sha256'=>$sha,'apply_confirmation'=>'APPLY-'.$sha,'work_directory'=>$this->work];
    }
    private function checkConfirmation(string $mode,string $confirmation):string{
        $sha=$this->sha();insist(hash_equals(strtoupper($mode).'-'.$sha,$confirmation),'Plan confirmation mismatch. Use the exact token printed by dry-run.');return $sha;
    }
    private function after(array $e,?array $before,string $now):array{
        return ['club_slug'=>$this->club,'username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key']]+$e['expected']+['first_recorded_at'=>$before['first_recorded_at']??$now,'last_verified_at'=>$now];
    }
    private function writeRow(?array $from,?array $to):void{
        insist($from!==null||$to!==null,'Empty operation');
        $identity=$from??$to;$id=[$identity['club_slug'],$identity['username_key'],$identity['achievement_key']];
        insist($id[0]===$this->club&&in_array($id[2],$this->keys,true),'Out-of-scope write');
        if($to===null){$q=$this->analytics->prepare('DELETE FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key=? AND achievement_key=?');$q->execute($id);}
        elseif($from===null){
            $q=$this->analytics->prepare('INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
            $q->execute(array_map(static fn($k)=>$to[$k],['club_slug','username_key','achievement_key','earned_at','earned_at_precision','source_type','source_name','source_url','first_recorded_at','last_verified_at']));
        }else{
            $q=$this->analytics->prepare('UPDATE p2k_an_achievement_unlocks SET earned_at=?,earned_at_precision=?,source_type=?,source_name=?,source_url=?,first_recorded_at=?,last_verified_at=? WHERE club_slug=? AND username_key=? AND achievement_key=?');
            $q->execute(array_merge(array_map(static fn($k)=>$to[$k],['earned_at','earned_at_precision','source_type','source_name','source_url','first_recorded_at','last_verified_at']),$id));
        }
        insist($q->rowCount()===1,'Unexpected affected row count; transaction aborted');
    }
    private function readJournal(int $i,string $sha,array $batch):array{
        $j=decodeFile($this->batchPath($i));insist(($j['schema']??null)===SCHEMA&&($j['plan_sha256']??null)===$sha&&($j['batch']??null)===$i&&($j['users']??null)===$batch['users']&&is_array($j['operations']??null)&&is_array($j['counts']??null),'Journal identity mismatch');
        $entries=[];$seen=[];
        foreach($batch['entries'] as $e)$entries[keyOf($e['username_key'],$e['achievement_key'])]=$e;
        foreach($j['operations'] as $op){
            $a=$op['after']??null;$before=$op['before']??null;
            insist(is_array($a)&&is_string($a['username_key']??null)&&is_string($a['achievement_key']??null)&&$a['club_slug']===$this->club&&exactDate($a['last_verified_at']??null),'Invalid journal postimage');
            $id=keyOf($a['username_key'],$a['achievement_key']);$e=$entries[$id]??null;
            insist($e!==null&&!isset($seen[$id])&&same(semantic($before),$e['planned_before'])&&same($a,$this->after($e,$before,$a['last_verified_at'])),'Journal operation does not match sealed plan');
            if($before!==null)insist(array_key_exists('last_verified_at',$before)&&$before['club_slug']===$this->club,'Invalid journal preimage');
            $seen[$id]=true;
        }
        return $j;
    }
    /** Only continue an interrupted batch if every locked row is still
     * precisely before or precisely after the entire intent. */
    private function applyBatch(array $b,int $i,string $sha):array{
        return $this->transaction(function()use($b,$i,$sha){
            $rows=$this->rows($b['users'],true);$fresh=$this->replay($b['users']);
            if(is_file($this->batchPath($i))){
                $j=$this->readJournal($i,$sha,$b);$allBefore=true;$allAfter=true;
                foreach($j['operations'] as $op){$a=$op['after'];$id=keyOf($a['username_key'],$a['achievement_key']);$current=$rows[$id]??null;$allBefore=$allBefore&&same($current,$op['before']);$allAfter=$allAfter&&same($current,$a);}
                if($allAfter)return $j;
                insist($allBefore,'Interrupted batch has mixed or changed rows; inspect journal before resuming');
                // A failed transaction can be retried only after the same
                // evidence is reconstructed again for every journaled op.
                foreach($j['operations'] as $op){
                    $a=$op['after'];$id=keyOf($a['username_key'],$a['achievement_key']);
                    $r=$fresh[$id]??null;insist($r!==null&&same(evidence($r['replayed']??null),recordedEvidence($a)),'Interrupted batch source evidence changed; inspect journal');
                    $this->writeRow($op['before'],$a);
                }
                $written=$this->rows($b['users'],true);
                foreach($j['operations'] as $op){$a=$op['after'];insist(same($written[keyOf($a['username_key'],$a['achievement_key'])]??null,$a),'Persisted retry differs from journal');}
                return $j;
            }
            $ops=[];$counts=[];$skips=[];$now=(string)$this->analytics->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            foreach($b['entries'] as $e){
                $id=keyOf($e['username_key'],$e['achievement_key']);$current=$rows[$id]??null;
                $state=$this->check($e,$current,$fresh[$id]??null,true);
                if($state!=='ready'){bump($counts,$state);$skips[]=['username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key'],'status'=>$state,'planned'=>$e,'current'=>$current,'fresh'=>$fresh[$id]??null];continue;}
                $ops[]=['before'=>$current,'after'=>$this->after($e,$current,$now)];bump($counts,$current===null?'granted':'corrected');
            }
            $j=['schema'=>SCHEMA,'plan_sha256'=>$sha,'batch'=>$i,'users'=>$b['users'],'created_utc'=>$now,'counts'=>$counts,'skipped'=>$skips,'operations'=>$ops];
            durableFile($this->batchPath($i),$j);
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
            $done++;foreach($j['operations'] as $op)bump($counts,$op['before']===null?'insertions_reverted':'original_rows_restored');
        }
        return ['mode'=>'rollback','release'=>RELEASE,'complete'=>$done===$total,'batches_done'=>$done,'batches_total'=>$total,'counts'=>$counts,'work_directory'=>$this->work];
    }
}

function main(array $args):void{
    umask(0077);
    insist(count($args)>=3,'Usage: php achievement-match-result-remediation.php /path/to/ACH-B/app /path/to/audit /path/to/private-work [--dry-run|--apply|--rollback] [--confirm=TOKEN] [--max-batches=N]');
    [$runtime,$audit,$work]=array_slice($args,0,3);$runtime=rtrim($runtime,'/');$mode='dry-run';$specified=false;$confirm='';$max=0;
    foreach(array_slice($args,3) as $arg){
        if(in_array($arg,['--dry-run','--apply','--rollback'],true)){insist(!$specified,'Only one mode allowed');$specified=true;$mode=substr($arg,2);}
        elseif(str_starts_with($arg,'--confirm='))$confirm=substr($arg,10);
        elseif(preg_match('/^--max-batches=([0-9]+)$/D',$arg,$m))$max=(int)$m[1];
        else throw new RuntimeException('Unknown option: '.$arg);
    }
    insist($mode!=='dry-run'||$confirm==='','Dry-run does not accept a write confirmation');
    // Seal against the exact qualified runtime, not a mutable checkout.
    $hashes=['AnalyticsBuilder.php'=>'7cf399defdfb39b12ae14caa5d5c8c3bf78fa39019bbe8311e47cc6ae22032be','CareerProgression.php'=>'8c4e15ef962935013e5c2c4811f23a6056126118d4bcb80ee4b813a5be884b85'];
    insist(basename(dirname($runtime))===RELEASE&&basename($runtime)==='app','Expected exact ACH-B runtime tree');
    foreach($hashes as $name=>$sha){$file=$runtime.'/server/team-points/src/'.$name;insist(is_file($file)&&hash_file('sha256',$file)===$sha,"Unqualified runtime file: $name");}
    $statePath=dirname($runtime,3).'/state.json';
    $guard=static function()use($statePath){
        $s=decodeFile($statePath);
        insist(($s['mode']??null)==='slots'&&($s['public_release']??null)===RELEASE&&($s['public_source_head']??null)===SOURCE_HEAD,'Promote the exact ACH-B release before applying or rolling back');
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
    try{main(array_slice($argv,1));}catch(\Throwable $e){fwrite(STDERR,"ACH-C stopped: ".$e->getMessage()."\n");exit(1);}
}
