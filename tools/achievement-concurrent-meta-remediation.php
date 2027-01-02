<?php
declare(strict_types=1);
// ACH-H: two-stage, sealed historical remediation. Standalone private CLI.
namespace P2K\ConcurrentMetaRepair;

use PDO;
use RuntimeException;
use P2K\TeamPoints\{CareerProgression as C,AnalyticsRefreshRuntime,PublicReadDatabase};
use P2K\ConcurrentChronologyAudit as G;

const RELEASE='2.17.0-ead41a489c4e';
const SOURCE_HEAD='ead41a489c4ed5c9a72ea81bbbb4a4a5f6e3e61a';
const AUDIT_SHA='7478c7f02bd6a1e8f8e502316addfd0ade3d97be28f95f9d9148c9f593fdaeb5';
const SCHEMA=1;
const ROW_FIELDS=['club_slug','username_key','achievement_key','earned_at','earned_at_precision','source_type','source_name','source_url','first_recorded_at','last_verified_at'];
const BASE_FIELDS=['earned_at','earned_at_precision','source_type','source_name','source_url'];
const META_FIELDS=['earned_at','earned_at_precision'];

function must(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function bump(array &$a,string $k,int $n=1):void{$a[$k]=($a[$k]??0)+$n;}
function encoded(array $v):string{return json_encode($v,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";}
function load(string $p):array{
    must(is_file($p)&&!is_link($p),'Missing or unsafe file: '.$p);
    $s=file_get_contents($p);must($s!==false,'Cannot read '.$p);
    $a=json_decode($s,true,512,JSON_THROW_ON_ERROR);must(is_array($a),'Invalid JSON '.$p);return $a;
}
function canonical(mixed $v):mixed{
    if(!is_array($v))return $v;
    if(!array_is_list($v))ksort($v,SORT_STRING);
    foreach($v as &$x)$x=canonical($x);unset($x);return $v;
}
function same(mixed $a,mixed $b):bool{return canonical($a)===canonical($b);}
function id(string $user,string $key):string{return $user."\0".$key;}
function pick(?array $r,array $fields):?array{
    if($r===null)return null;$a=[];foreach($fields as $k)$a[$k]=$r[$k]??null;return $a;
}
function semantic(?array $r):?array{
    if($r===null)return null;unset($r['last_verified_at']);return $r;
}
function privateDir(string $p):string{
    if(!is_dir($p))must(mkdir($p,0700,true),'Cannot create '.$p);
    must(is_dir($p)&&!is_link($p)&&((fileperms($p)&077)===0),'Work directory must be private: '.$p);
    return (string)realpath($p);
}
function durable(string $path,array $value):void{
    must(!file_exists($path)&&!is_link($path),'Refusing to overwrite '.$path);
    $tmp=$path.'.tmp-'.bin2hex(random_bytes(6));$f=fopen($tmp,'xb');must(is_resource($f),'Cannot create journal');
    try{$s=encoded($value);$off=0;while($off<strlen($s)){$n=fwrite($f,substr($s,$off));must($n!==false&&$n>0,'Journal write failed');$off+=$n;}must(fflush($f)&&fsync($f),'Journal flush failed');}finally{fclose($f);}
    must(rename($tmp,$path),'Journal publication failed');$d=fopen(dirname($path),'r');must(is_resource($d),'Cannot sync work directory');try{must(fsync($d),'Directory sync failed');}finally{fclose($d);}
}
function validUser(mixed $u):bool{return is_string($u)&&$u!==''&&strlen($u)<=80&&\p2k_tp_username_key($u)===$u&&!str_contains($u,"\0");}
function validRow(?array $r,string $club,string $u,string $k):?array{
    if($r===null)return null;
    // The ACH-G report lacks club_slug; every database row includes it.
    if(isset($r['club_slug']))must($r['club_slug']===$club,'Wrong club in ledger preimage');
    $r=['club_slug'=>$club]+$r;
    must(count($r)===count(ROW_FIELDS)&&count(array_diff(ROW_FIELDS,array_keys($r)))===0&&$r['username_key']===$u&&$r['achievement_key']===$k,'Invalid ledger preimage');
    must(is_string($r['earned_at_precision'])&&strlen($r['earned_at_precision'])<=24&&is_string($r['first_recorded_at'])&&is_string($r['last_verified_at']),'Invalid persisted metadata');
    foreach(['earned_at','source_type','source_name','source_url'] as $f)must($r[$f]===null||is_string($r[$f]),'Invalid persisted field '.$f);
    return $r;
}
function baseProof(array $d,string $cutoff):?array{
    $t=$d['threshold']??null;$r=$d['replayed']??null;
    if(!is_array($t)||!is_array($r)||($t['state']??null)!=='exact')return null;
    $at=$r['at']??null;
    if(!G\validInstant($at,$cutoff)||($t['earliest']??null)!==$at||($t['latest']??null)!==$at||($r['precision']??null)!==C::CONCURRENT_PRECISION||
        ($r['source_type']??null)!=='match'||!is_string($r['source_name']??null)||!is_string($r['source_url']??null)||preg_match('~^https://www\.chess\.com/club/matches/[1-9]\d*$~D',$r['source_url'])!==1)return null;
    return ['at'=>$at,'precision'=>$r['precision'],'source_type'=>'match','source_name'=>$r['source_name'],'source_url'=>$r['source_url'],'earliest'=>$at,'latest'=>$at];
}
function metaProof(string $key,?array $r,string $cutoff):?array{
    if($r===null||!in_array(G\proofKind($r,$cutoff),['exact','day'],true))return null;
    $at=$r['at'];$lo=$r['earliest'];$hi=$r['latest'];$p=$r['precision']??null;$collector=str_starts_with($key,'collector-');
    if($p===($collector?'collector-threshold':'achievement-threshold')){
        if($at!==$lo||$at!==$hi)return null;
    }elseif($p===($collector?'collector-threshold-day':'breadth-threshold-day')){
        if($lo>=$hi||substr($lo,0,10)!==substr($hi,0,10)||$at!==substr($lo,0,10).' 12:00:00')return null;
    }else return null;
    return ['at'=>$at,'precision'=>$p,'earliest'=>$lo,'latest'=>$hi];
}
function expected(string $stage,array $proof):array{
    $v=['earned_at'=>$proof['at'],'earned_at_precision'=>$proof['precision']];
    return $stage==='base'?$v+pick($proof,['source_type','source_name','source_url']):$v;
}
function action(string $stage,string $status,array $p):string{
    if($stage==='base')return match($status){'candidate_same_date'=>'same_date','candidate_date_earlier'=>'date_earlier','candidate_date_later'=>'date_later','candidate_missing_date'=>'missing_date',default=>throw new RuntimeException('Invalid base candidate status')};
    return match($status){
        'missing_award'=>'grant_exact',
        'missing_date'=>str_ends_with($p['precision'],'-day')?'fill_day':'fill_exact',
        'precision_differs'=>str_ends_with($p['precision'],'-day')?'precision_day':'precision_exact',
        'date_differs'=>str_ends_with($p['precision'],'-day')?'date_day':'date_exact',
        default=>throw new RuntimeException('Invalid meta candidate status'),
    };
}
/** Stream and reconcile the complete reviewed ACH-G JSONL. It omits detail
 * for players with no base/meta rows. Board evidence totals can therefore
 * exceed the sum in the emitted detail, but candidate and transition totals
 * must match exactly. Every candidate is proved again against live data. */
function readReport(string $path,string $club):array{
    must(is_file($path)&&!is_link($path),'Missing or unsafe ACH-G report');
    $f=fopen($path,'rb');must(is_resource($f),'Cannot open ACH-G report');$ctx=hash_init('sha256');$header=null;$summary=null;$last=null;$players=0;
    $candidates=['base'=>[],'meta'=>[]];$types=['base'=>[],'meta'=>[]];$agg=G\summaryTemplate();
    try{
        while(($line=fgets($f))!==false){
            hash_update($ctx,$line);must(trim($line)!=='','Unexpected blank report record');
            $r=json_decode($line,true,512,JSON_THROW_ON_ERROR);must(is_array($r)&&is_string($r['type']??null)&&$summary===null,'Invalid or trailing report record');
            if($header===null){
                must($r['type']==='header'&&($r['read_only']??null)===true&&($r['scope_complete']??null)===false&&($r['candidate_release']??null)===RELEASE&&in_array($r['public_release']??null,[G\BASE,RELEASE],true)&&($r['scope']??null)==='initial_current_roster'&&($r['simulation']??null)==='ACH-G guarded eligibility, existing exact concurrent correction candidates only; no simulated grants','Exact complete ACH-G audit required');
                must(G\validInstant($r['cutoff_utc']??null,gmdate('Y-m-d H:i:s'))&&is_int($r['initial_current_members']??null)&&$r['initial_current_members']>0,'Invalid audit header');
                $header=$r;continue;
            }
            $cutoff=$header['cutoff_utc'];
            if($r['type']==='summary'){$summary=$r;continue;}
            must($r['type']==='player','Invalid report record type');
            // JSON may encode an all-numeric PHP array key as an integer.
            $u=$r['username_key']??null;if(is_int($u))$u=(string)$u;
            must(validUser($u)&&($last===null||strcmp($u,$last)>0),'Duplicate or unordered report player');$last=$u;$players++;
            must(is_array($r['base']??null)&&is_array($r['meta']??null)&&is_array($r['evidence_counts']??null)&&($r['base']||$r['meta']),'Invalid player report');
            foreach($r['evidence_counts'] as $v)must(is_int($v)&&$v>=0,'Invalid board evidence count');
            foreach($r['base'] as $k=>$d){
                must(in_array($k,C::concurrentAchievementKeys(),true)&&is_array($d)&&array_key_exists('stored',$d)&&array_key_exists('candidate',$d)&&is_array($d['threshold']??null)&&array_key_exists('replayed',$d),'Invalid concurrent record');
                $old=validRow($d['stored'],$club,$u,$k);$t=$d['threshold'];
                must(in_array($t['state']??null,['exact','bounded','possible_only','not_reconstructed'],true),'Invalid concurrent state');
                $decision=G\baseDecision($old,$t,$d['replayed'],$cutoff);
                // The original audit may exclude an otherwise exact candidate
                // through its live unstarted-source guard.
                if(($d['status']??null)==='exact_candidate_eligibility_review')must($d['candidate']===null&&$decision['candidate']!==null&&same($d['review']??null,$decision['candidate']),'Invalid eligibility-review record');
                else must(($d['status']??null)===$decision['status']&&same($d['candidate'],$decision['candidate']),'Concurrent audit decision mismatch');
                if($d['candidate']===null)continue;
                $p=baseProof($d,$cutoff);must($p!==null&&$old!==null&&same(expected('base',$p),$d['candidate']),'Invalid exact concurrent proof');
                $a=action('base',$d['status'],$p);
                $candidates['base'][id($u,$k)]=['username_key'=>$u,'achievement_key'=>$k,'original_status'=>$d['status'],'action'=>$a,'audited_before'=>semantic($old),'expected'=>$d['candidate'],'proof'=>$p];
                bump($types['base'],$a);
            }
            foreach($r['meta'] as $k=>$d){
                must(in_array($k,C::metaAchievementKeys(),true)&&is_array($d)&&array_key_exists('stored',$d)&&array_key_exists('before',$d)&&array_key_exists('after',$d),'Invalid dependent record');
                $old=validRow($d['stored'],$club,$u,$k);
                $before=$d['before'];$after=$d['after'];$bs=G\metaStatus($old,$before)??'absent';$as=G\metaStatus($old,$after)??'absent';
                must($bs===($d['before_status']??null)&&$as===($d['after_status']??null)&&G\proofKind($before,$cutoff)===($d['before_proof']??null)&&G\proofKind($after,$cutoff)===($d['after_proof']??null)&&($after!==$before)===($d['replay_changed']??null),'Dependent audit replay mismatch');
                if(!$d['replay_changed']||!in_array($as,['date_differs','precision_differs','missing_date','missing_award'],true)||!in_array($d['after_proof'],['exact','day'],true))continue;
                $p=metaProof($k,$after,$cutoff);must($p!==null,'Invalid dependent replay proof');
                // The reviewed ACH-G missing award was exact, not a day guess.
                must($as!=='missing_award'||($old===null&&$p['at']===$p['earliest']&&$p['at']===$p['latest']),'Unsupported missing dependent award');
                $a=action('meta',$as,$p);
                $candidates['meta'][id($u,$k)]=['username_key'=>$u,'achievement_key'=>$k,'original_status'=>$as,'action'=>$a,'audited_before'=>semantic($old),'expected'=>expected('meta',$p),'proof'=>$p];
                bump($types['meta'],$a);
            }
            G\aggregate($agg,$r);
        }
        must(feof($f),'Audit read error');
    }finally{fclose($f);}
    must($header!==null&&$summary!==null&&($summary['scope_complete']??null)===true&&($summary['read_only']??null)===true,'Incomplete ACH-G audit');
    foreach(['candidate_release','public_release','scope','cutoff_utc','initial_current_members','simulation'] as $k)must(($summary[$k]??null)===$header[$k],'Audit identity mismatch: '.$k);
    $n=$summary['initial_current_members'];
    must(($summary['players_checked']??null)===$n&&($summary['batches']??null)===(int)ceil($n/20)&&$players<=$n,'Audit population mismatch');
    foreach(['excluded_noncurrent','joined_during_audit','left_during_audit'] as $k)must(($summary[$k]??null)===[],'Audit roster changed: '.$k);
    must(G\validInstant($summary['completed_utc']??null,gmdate('Y-m-d H:i:s'))&&$summary['completed_utc']>=$header['cutoff_utc'],'Audit completion timestamp invalid');
    foreach($agg as $k=>$v){
        if($k==='evidence_counts'){
            foreach($v as $ek=>$ev)must(is_int($summary[$k][$ek]??null)&&$summary[$k][$ek]>=$ev,'Audit board-count subtotal mismatch');
        }else must(same($v,$summary[$k]??null),'Audit subtotal mismatch: '.$k);
    }
    must(count($candidates['base'])===$summary['base_exact_correction_candidates']&&count($candidates['meta'])===array_sum($summary['meta_after_candidate_dates']),'Candidate count mismatch');
    return ['digest'=>hash_final($ctx),'cutoff'=>$header['cutoff_utc'],'players'=>$n,'detail_players'=>$players,'candidates'=>$candidates,'types'=>$types];
}

final class Repair{
    private string $work;
    private $lock;
    private array $identity;
    private array $report;
    private $guard;
    public function __construct(private PDO $core,private PDO $analytics,private string $club,string $work,string $report,?callable $guard=null){
        $this->work=privateDir($work);$this->guard=$guard;
        $lockPath=$this->work.'/operation.lock';must(!is_link($lockPath),'Unsafe remediation lock');
        $this->lock=fopen($lockPath,'c+');must(is_resource($this->lock)&&flock($this->lock,LOCK_EX|LOCK_NB),'Another ACH-H operation is running');
        $this->report=readReport($report,$club);
        $this->identity=['club_slug'=>$club,'core_database'=>(string)$core->query('SELECT DATABASE()')->fetchColumn(),'analytics_database'=>(string)$analytics->query('SELECT DATABASE()')->fetchColumn(),'release'=>RELEASE,'source_head'=>SOURCE_HEAD,'audit_sha256'=>$this->report['digest'],'audit_cutoff'=>$this->report['cutoff'],'repair_kind'=>'concurrent-meta-two-stage'];
        foreach(['base','meta'] as $stage)privateDir($this->work.'/'.$stage);
        // Bind the entire campaign to one report and database identity even
        // before the first plan is written.
        $path=$this->work.'/identity.json';
        if(is_file($path))must(same(load($path),$this->identity),'Work directory belongs to another campaign');
        else durable($path,$this->identity);
    }
    private function path(string $stage,string $file):string{return $this->work.'/'.$stage.'/'.$file;}
    private function planPath(string $stage):string{return $this->path($stage,'plan.json');}
    private function sha(string $stage):string{return (string)hash_file('sha256',$this->planPath($stage));}
    private function journalPath(string $stage,int $i):string{return $this->path($stage,sprintf('batch-%04d.json',$i));}
    private function appliedPath(string $stage,int $i):string{return $this->path($stage,sprintf('batch-%04d.applied.json',$i));}
    private function rolledPath(string $stage,int $i):string{return $this->path($stage,sprintf('batch-%04d.rolledback.json',$i));}
    private function keys(string $stage):array{return $stage==='base'?C::concurrentAchievementKeys():C::metaAchievementKeys();}
    private function checkStage(string $stage):void{must(in_array($stage,['base','meta'],true),'Invalid stage');}
    private function readOnly(callable $fn):mixed{
        try{foreach([$this->core,$this->analytics] as $db)$db->exec('START TRANSACTION READ ONLY');return $fn();}
        finally{foreach([$this->analytics,$this->core] as $db)if($db->inTransaction())$db->rollBack();}
    }
    private function transaction(callable $fn):mixed{
        if($this->guard!==null)($this->guard)();
        [, $path]=AnalyticsRefreshRuntime::paths($this->club,'achievements');
        $h=fopen($path,'c+');must(is_resource($h),'Achievement maintenance lock unavailable');$deadline=microtime(true)+45;
        try{
            while(!flock($h,LOCK_EX|LOCK_NB)){if(microtime(true)>=$deadline)throw new RuntimeException('Achievement maintenance busy; rerun to resume');usleep(250000);}
            if($this->guard!==null)($this->guard)();
            $this->core->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$this->core->exec('START TRANSACTION READ ONLY');
            try{
                $this->analytics->beginTransaction();
                try{$r=$fn();if($this->guard!==null)($this->guard)();$this->analytics->commit();return $r;}
                catch(\Throwable $e){if($this->analytics->inTransaction())$this->analytics->rollBack();throw $e;}
            }finally{if($this->core->inTransaction())$this->core->rollBack();}
        }finally{flock($h,LOCK_UN);fclose($h);}
    }
    /** Fetch the entire eligible player's ledger for dependent chronology;
     * lock it during writes. Never query heavy source history for former users. */
    private function rows(array $users,bool $locked):array{
        if(!$users)return [];
        $m=implode(',',array_fill(0,count($users),'?'));
        $q=$this->analytics->prepare("SELECT ".implode(',',ROW_FIELDS)." FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key IN ($m) ORDER BY username_key,achievement_key".($locked?' FOR UPDATE':''));
        $q->execute(array_merge([$this->club],$users));$out=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC))$out[$r['username_key']][$r['achievement_key']]=$r;
        return $out;
    }
    private function fresh(string $stage,array $requested,bool $locked):array{
        $users=C::currentAchievementUsers($this->core,$this->club,$requested);$rows=$this->rows($users,$locked);$at=gmdate('Y-m-d H:i:s');$proofs=[];
        if(!$users)return ['eligible'=>[],'rows'=>[],'proofs'=>[],'cutoff'=>$at];
        $unstarted=C::unstartedMatchIds($this->core,$this->club);
        if($stage==='base'){
            $boards=[];$q=C::concurrentGameRows($this->core,$this->club,$users,$at);while($r=$q->fetch(PDO::FETCH_ASSOC))$boards[$r['username_key']][]=$r;
            foreach($users as $u){
                $r=C::concurrentGameReplay($boards[$u]??[],$at);
                foreach($r['thresholds'] as $k=>$t){
                    $p=baseProof(['threshold'=>$t,'replayed'=>$r['awards'][$k]??null],$at);
                    if($p!==null){
                        $old=$rows[$u][$k]??null;
                        if($old===null||!G\validInstant($old['first_recorded_at'],$at)||$p['at']>$old['first_recorded_at'])continue;
                        $test=array_replace($old,expected('base',$p));$test['event_at']=$test['earned_at'];
                        if(C::metaEvidenceEligible($test,$at,false,$unstarted))$proofs[$u][$k]=$p;
                    }
                }
            }
        }else foreach($users as $u){
            $r=C::replayMetaAwards($rows[$u]??[],$at,$unstarted);
            foreach($r as $k=>$v){$p=metaProof($k,$v,$at);if($p!==null)$proofs[$u][$k]=$p;}
        }
        return ['eligible'=>array_fill_keys($users,true),'rows'=>$rows,'proofs'=>$proofs,'cutoff'=>$at];
    }
    private function state(string $stage,array $e,array $fresh):string{
        $u=$e['username_key'];$k=$e['achievement_key'];
        if(!isset($fresh['eligible'][$u]))return 'noncurrent';
        $current=$fresh['rows'][$u][$k]??null;$p=$fresh['proofs'][$u][$k]??null;
        if(!same($p,$e['proof']))return 'replay_changed';
        if($current!==null&&same(pick($current,$stage==='base'?BASE_FIELDS:META_FIELDS),$e['expected']))return 'already_converged';
        if(!same(semantic($current),$e['audited_before']))return 'ledger_changed';
        if($stage==='base'){
            if($current===null)return 'ledger_changed';
            $test=G\baseDecision($current,['state'=>'exact','earliest'=>$p['at'],'latest'=>$p['at']],pick($p,['at','precision','source_type','source_name','source_url']),$fresh['cutoff']);
            if(!same($test['candidate'],$e['expected']))return 'ledger_changed';
        }elseif(($e['action']==='grant_exact')!==($current===null))return 'ledger_changed';
        return 'ready';
    }
    private function grouped(string $stage):array{
        $by=[];foreach($this->report['candidates'][$stage] as $e)$by[$e['username_key']][]=$e;
        ksort($by,SORT_STRING);$out=[];foreach(array_chunk(array_keys($by),20) as $us){$users=array_map('strval',$us);$es=[];foreach($users as $u)array_push($es,...$by[$u]);$out[]=['users'=>$users,'entries'=>$es];}return $out;
    }
    public function dryRun(string $stage):array{
        $this->checkStage($stage);$dependency=$stage==='meta'?$this->requireBaseComplete():null;
        must(!is_file($this->path($stage,'rollback-started.json')),'Stage rollback already started');
        if(is_file($this->planPath($stage)))return $this->planSummary($stage,$this->loadPlan($stage));
        $groups=$this->grouped($stage);$counts=[];$batches=[];$skips=[];
        foreach($groups as $i=>$b){
            $ready=$this->readOnly(function()use($stage,$b,&$counts,&$skips){
                $f=$this->fresh($stage,$b['users'],false);$ready=[];
                foreach($b['entries'] as $e){
                    $s=$this->state($stage,$e,$f);
                    if($s!=='ready'){bump($counts,$s);$skips[]=['username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key'],'status'=>$s,'current'=>$f['rows'][$e['username_key']][$e['achievement_key']]??null,'fresh_proof'=>$f['proofs'][$e['username_key']][$e['achievement_key']]??null];continue;}
                    bump($counts,'planned_'.$e['action']);$ready[]=$e;
                }
                return $ready;
            });
            if($ready)$batches[]=['users'=>array_values(array_unique(array_column($ready,'username_key'))),'entries'=>$ready];
            if(($i+1)%10===0||$i+1===count($groups))fwrite(STDERR,"Dry-run $stage batches: ".($i+1)."/".count($groups)."\n");
        }
        $plan=['schema'=>SCHEMA,'identity'=>$this->identity,'stage'=>$stage,'base_plan_sha256'=>$dependency,'created_utc'=>gmdate('Y-m-d H:i:s'),'audit_candidates'=>count($this->report['candidates'][$stage]),'audit_candidate_types'=>$this->report['types'][$stage],'counts'=>$counts,'batches'=>$batches,'skipped'=>$skips];
        durable($this->planPath($stage),$plan);return $this->planSummary($stage,$plan);
    }
    private function loadPlan(string $stage):array{
        $p=load($this->planPath($stage));
        must(($p['schema']??null)===SCHEMA&&same($p['identity']??null,$this->identity)&&($p['stage']??null)===$stage&&is_array($p['batches']??null)&&is_array($p['skipped']??null)&&is_array($p['counts']??null),'Plan identity mismatch');
        must(($p['base_plan_sha256']??null)===($stage==='meta'?$this->sha('base'):null),'Plan dependency mismatch');
        $all=$this->report['candidates'][$stage];$seen=[];$actual=[];
        must(($p['audit_candidates']??null)===count($all)&&same($p['audit_candidate_types']??null,$this->report['types'][$stage]),'Plan audit count mismatch');
        foreach($p['batches'] as $b){
            $us=$b['users']??null;$es=$b['entries']??null;must(is_array($us)&&count($us)>0&&count($us)<=20&&count(array_unique($us))===count($us)&&is_array($es)&&count($es)>0,'Invalid plan batch');
            $used=[];foreach($es as $e){
                $u=$e['username_key']??'';$k=$e['achievement_key']??'';$id=id($u,$k);
                must(in_array($u,$us,true)&&!isset($seen[$id])&&isset($all[$id])&&same($all[$id],$e),'Plan entry differs from reviewed report');
                $seen[$id]=true;$used[$u]=true;bump($actual,'planned_'.$e['action']);
            }must(count($used)===count($us),'Plan has unused users');
        }
        foreach($p['skipped'] as $s){
            $id=id($s['username_key'],$s['achievement_key']);must(isset($all[$id])&&!isset($seen[$id])&&in_array($s['status'],['noncurrent','replay_changed','ledger_changed','already_converged'],true),'Invalid plan exclusion');
            $seen[$id]=true;bump($actual,$s['status']);
        }
        must(count($seen)===count($all)&&same($actual,$p['counts']),'Incomplete or inconsistent plan');
        return $p;
    }
    private function planSummary(string $stage,array $p):array{
        $sha=$this->sha($stage);
        return ['mode'=>'dry-run','stage'=>$stage,'read_only'=>true,'release'=>RELEASE,'audit_sha256'=>$this->report['digest'],'audit_candidates'=>$p['audit_candidates'],'audit_candidate_types'=>$p['audit_candidate_types'],'base_plan_sha256'=>$p['base_plan_sha256'],'counts'=>$p['counts'],'batches'=>count($p['batches']),'plan_sha256'=>$sha,'apply_confirmation'=>'APPLY-'.$sha,'work_directory'=>$this->work];
    }
    private function confirm(string $stage,string $mode,string $token):string{
        $sha=$this->sha($stage);must(hash_equals(strtoupper($mode).'-'.$sha,$token),'Wrong confirmation; use the exact stage token');return $sha;
    }
    private function marker(string $path,string $stage,string $sha,int $batch):void{
        $v=['stage'=>$stage,'plan_sha256'=>$sha,'batch'=>$batch];
        if(is_file($path)){ $a=load($path);must(same(pick($a,array_keys($v)),$v),'Marker identity mismatch');return;}
        durable($path,$v+['utc'=>gmdate('Y-m-d H:i:s')]);
    }
    /** A dependent plan requires a complete, unrolled-back base stage. */
    private function requireBaseComplete():string{
        must(is_file($this->path('base','apply-complete.json'))&&!is_file($this->path('base','rollback-started.json')),'Complete base apply before planning or applying meta stage');
        $p=$this->loadPlan('base');$sha=$this->sha('base');
        $this->marker($this->path('base','apply-complete.json'),'base',$sha,count($p['batches']));
        foreach($p['batches'] as $n=>$b){$i=$n+1;must(is_file($this->appliedPath('base',$i)),'Missing base completion marker');$this->marker($this->appliedPath('base',$i),'base',$sha,$i);$this->readJournal('base',$i,$sha,$b);}
        return $sha;
    }
    private function after(string $stage,array $e,?array $before,string $now):array{
        if($before!==null)return array_replace($before,$e['expected'],['last_verified_at'=>$now]);
        must($stage==='meta'&&$e['action']==='grant_exact','Only reviewed exact missing meta award may be granted');
        return ['club_slug'=>$this->club,'username_key'=>$e['username_key'],'achievement_key'=>$e['achievement_key']]+$e['expected']+['source_type'=>null,'source_name'=>null,'source_url'=>'','first_recorded_at'=>$now,'last_verified_at'=>$now];
    }
    private function writeRow(string $stage,?array $from,?array $to,bool $rollback=false):void{
        must($from!==null||$to!==null,'Empty operation');
        $r=$from??$to;$u=$r['username_key'];$k=$r['achievement_key'];$id=[$this->club,$u,$k];
        must(validUser($u)&&$r['club_slug']===$this->club&&in_array($k,$this->keys($stage),true),'Out-of-scope write');
        if($from===null){
            must($stage==='meta'&&!$rollback,'No base grants or rollback insert');
            $q=$this->analytics->prepare('INSERT INTO p2k_an_achievement_unlocks('.implode(',',ROW_FIELDS).') VALUES('.implode(',',array_fill(0,count(ROW_FIELDS),'?')).')');
            $q->execute(array_values(pick($to,ROW_FIELDS)));
        }elseif($to===null){
            must($stage==='meta'&&$rollback,'No revocation during application');
            $q=$this->analytics->prepare('DELETE FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key=? AND achievement_key=?');$q->execute($id);
        }else{
            $change=array_merge($stage==='base'?BASE_FIELDS:META_FIELDS,['last_verified_at']);
            must(same(array_diff_key($from,array_flip($change)),array_diff_key($to,array_flip($change))),'Immutable award identity/discovery/source changed');
            $q=$this->analytics->prepare('UPDATE p2k_an_achievement_unlocks SET '.implode(',',array_map(static fn($k)=>$k.'=?',$change)).' WHERE club_slug=? AND username_key=? AND achievement_key=?');
            $q->execute(array_merge(array_values(pick($to,$change)),$id));
        }
        must($q->rowCount()===1,'Unexpected affected row count; batch aborted');
    }
    private function ensureCurrent(array $ops):void{
        if(!$ops)return;
        $users=array_values(array_unique(array_map(static fn($op)=>$op['after']['username_key'],$ops)));
        must(count(C::currentAchievementUsers($this->core,$this->club,$users))===count($users),'Roster changed before commit; batch aborted');
    }
    private function readJournal(string $stage,int $i,string $sha,array $batch):array{
        $j=load($this->journalPath($stage,$i));
        must(($j['schema']??null)===SCHEMA&&($j['stage']??null)===$stage&&($j['plan_sha256']??null)===$sha&&($j['batch']??null)===$i&&($j['users']??null)===$batch['users']&&is_array($j['operations']??null)&&is_array($j['skipped']??null)&&is_array($j['counts']??null),'Journal identity mismatch');
        $entries=[];$seen=[];$counts=[];foreach($batch['entries'] as $e)$entries[id($e['username_key'],$e['achievement_key'])]=$e;
        foreach($j['operations'] as $op){
            $a=$op['after']??null;must(is_array($a)&&is_string($a['username_key']??null)&&is_string($a['achievement_key']??null)&&array_key_exists('before',$op),'Invalid operation');
            $u=$a['username_key'];$k=$a['achievement_key'];$id=id($u,$k);$e=$entries[$id]??null;
            $before=validRow($op['before'],$this->club,$u,$k);$a=validRow($a,$this->club,$u,$k);
            must($e!==null&&!isset($seen[$id])&&same(semantic($before),$e['audited_before'])&&G\validInstant($a['last_verified_at'],gmdate('Y-m-d H:i:s'))&&same($a,$this->after($stage,$e,$before,$a['last_verified_at'])),'Journal operation differs from plan');
            $seen[$id]=true;bump($counts,'applied_'.$e['action']);
        }
        foreach($j['skipped'] as $s){$id=id($s['username_key'],$s['achievement_key']);must(isset($entries[$id])&&!isset($seen[$id])&&in_array($s['status'],['noncurrent','already_converged','ledger_changed','replay_changed'],true),'Invalid journal skip');$seen[$id]=true;bump($counts,$s['status']);}
        must(count($seen)===count($entries)&&same($counts,$j['counts']),'Journal counts do not match entries');
        return $j;
    }
    private function applyBatch(string $stage,array $b,int $i,string $sha):array{
        return $this->transaction(function()use($stage,$b,$i,$sha){
            if(is_file($this->journalPath($stage,$i))){
                $j=$this->readJournal($stage,$i,$sha,$b);
                $rows=$this->rows($b['users'],true);$allBefore=true;$allAfter=true;
                foreach($j['operations'] as $op){$a=$op['after'];$cur=$rows[$a['username_key']][$a['achievement_key']]??null;$allBefore=$allBefore&&same($cur,$op['before']);$allAfter=$allAfter&&same($cur,$a);}
                if($allAfter)return $j;
                must($allBefore,'Interrupted batch has mixed/drifted rows; inspect journal before resuming');
                $fresh=$this->fresh($stage,$b['users'],true);$entries=[];foreach($b['entries'] as $e)$entries[id($e['username_key'],$e['achievement_key'])]=$e;
                foreach($j['operations'] as $op){$a=$op['after'];must($this->state($stage,$entries[id($a['username_key'],$a['achievement_key'])],$fresh)==='ready','Interrupted batch no longer eligible or evidence changed');}
                $this->ensureCurrent($j['operations']);
                foreach($j['operations'] as $op)$this->writeRow($stage,$op['before'],$op['after']);
                $this->verifyRows($b['users'],$j['operations'],false);
                $this->ensureCurrent($j['operations']);return $j;
            }
            $f=$this->fresh($stage,$b['users'],true);$ops=[];$counts=[];$skips=[];$now=(string)$this->analytics->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            foreach($b['entries'] as $e){
                $u=$e['username_key'];$k=$e['achievement_key'];$cur=$f['rows'][$u][$k]??null;$s=$this->state($stage,$e,$f);
                if($s!=='ready'){bump($counts,$s);$skips[]=['username_key'=>$u,'achievement_key'=>$k,'status'=>$s,'current'=>$cur,'fresh_proof'=>$f['proofs'][$u][$k]??null];continue;}
                $ops[]=['before'=>$cur,'after'=>$this->after($stage,$e,$cur,$now)];bump($counts,'applied_'.$e['action']);
            }
            $j=['schema'=>SCHEMA,'stage'=>$stage,'plan_sha256'=>$sha,'batch'=>$i,'users'=>$b['users'],'created_utc'=>$now,'counts'=>$counts,'skipped'=>$skips,'operations'=>$ops];
            $this->ensureCurrent($ops);durable($this->journalPath($stage,$i),$j);$this->ensureCurrent($ops);
            foreach($ops as $op)$this->writeRow($stage,$op['before'],$op['after']);
            $this->verifyRows($b['users'],$ops,false);$this->ensureCurrent($ops);return $j;
        });
    }
    private function verifyRows(array $users,array $ops,bool $rollback):void{
        if(!$ops)return;$rows=$this->rows($users,true);
        foreach($ops as $op){$a=$op['after'];$cur=$rows[$a['username_key']][$a['achievement_key']]??null;must(same($cur,$rollback?$op['before']:$a),'Persisted row differs from journal; transaction aborted');}
    }
    public function apply(string $stage,string $token,int $max=0):array{
        $this->checkStage($stage);if($stage==='meta')$this->requireBaseComplete();
        $p=$this->loadPlan($stage);$sha=$this->confirm($stage,'apply',$token);
        must(!is_file($this->path($stage,'rollback-started.json')),'Rollback already started; apply blocked');
        $done=0;$ran=0;$counts=[];
        foreach($p['batches'] as $n=>$b){
            $i=$n+1;$marker=$this->appliedPath($stage,$i);
            if(is_file($marker)){$this->marker($marker,$stage,$sha,$i);$j=$this->readJournal($stage,$i,$sha,$b);}
            else{
                if($max>0&&$ran>=$max)break;
                $j=$this->applyBatch($stage,$b,$i,$sha);$this->marker($marker,$stage,$sha,$i);$ran++;
                if($i%5===0||$i===count($p['batches']))fwrite(STDERR,"Applied $stage batches: $i/".count($p['batches'])."\n");
                usleep(100000);
            }
            $done++;foreach($j['counts'] as $k=>$v)bump($counts,$k,$v);
        }
        $complete=$done===count($p['batches']);
        if($complete)$this->marker($this->path($stage,'apply-complete.json'),$stage,$sha,$done);
        return ['mode'=>'apply','stage'=>$stage,'release'=>RELEASE,'complete'=>$complete,'batches_done'=>$done,'batches_total'=>count($p['batches']),'counts'=>$counts,'plan_sha256'=>$sha,'rollback_confirmation'=>'ROLLBACK-'.$sha,'work_directory'=>$this->work];
    }
    public function rollback(string $stage,string $token,int $max=0):array{
        $this->checkStage($stage);
        if($stage==='base'&&glob($this->path('meta','batch-*.json'))){
            must(is_file($this->path('meta','rollback-complete.json')),'Rollback meta stage completely before base rollback');
            $mp=$this->loadPlan('meta');$msha=$this->sha('meta');$total=0;
            foreach($mp['batches'] as $n=>$b){$i=$n+1;if(!is_file($this->journalPath('meta',$i)))continue;$total++;must(is_file($this->rolledPath('meta',$i)),'Meta rollback incomplete');$this->marker($this->rolledPath('meta',$i),'meta',$msha,$i);$this->readJournal('meta',$i,$msha,$b);}
            $this->marker($this->path('meta','rollback-complete.json'),'meta',$msha,$total);
        }
        $p=$this->loadPlan($stage);$sha=$this->confirm($stage,'rollback',$token);$this->marker($this->path($stage,'rollback-started.json'),$stage,$sha,0);
        $total=0;$done=0;$ran=0;$counts=[];
        for($i=count($p['batches']);$i>=1;$i--){
            if(!is_file($this->journalPath($stage,$i)))continue;$total++;
            $j=$this->readJournal($stage,$i,$sha,$p['batches'][$i-1]);$marker=$this->rolledPath($stage,$i);
            if(!is_file($marker)){
                if($max>0&&$ran>=$max)continue;
                $this->transaction(function()use($stage,$j){
                    $rows=$this->rows($j['users'],true);
                    foreach($j['operations'] as $op){$a=$op['after'];$cur=$rows[$a['username_key']][$a['achievement_key']]??null;must(same($cur,$op['before'])||same($cur,$a),'Rollback conflict: row changed since remediation; no writes in this batch');}
                    foreach($j['operations'] as $op){$a=$op['after'];$cur=$rows[$a['username_key']][$a['achievement_key']]??null;if(!same($cur,$op['before']))$this->writeRow($stage,$a,$op['before'],true);}
                    $this->verifyRows($j['users'],$j['operations'],true);
                });
                $this->marker($marker,$stage,$sha,$i);$ran++;if($ran%5===0)fwrite(STDERR,"Rolled back $stage batches: $ran\n");usleep(100000);
            }else $this->marker($marker,$stage,$sha,$i);
            $done++;foreach($j['operations'] as $op)bump($counts,$op['before']===null?'new_grant_removed':'original_rows_restored');
        }
        $complete=$done===$total;
        if($complete)$this->marker($this->path($stage,'rollback-complete.json'),$stage,$sha,$total);
        return ['mode'=>'rollback','stage'=>$stage,'release'=>RELEASE,'complete'=>$complete,'batches_done'=>$done,'batches_total'=>$total,'counts'=>$counts,'work_directory'=>$this->work];
    }
}
function main(array $args):void{
    umask(0077);
    must(count($args)>=3,'Usage: php achievement-concurrent-meta-remediation.php /path/to/ACH-G/app /path/to/ACH-G-report.jsonl /path/to/private-work --stage=base|meta [--dry-run|--apply|--rollback] [--confirm=TOKEN] [--max-batches=N]');
    [$runtime,$report,$work]=array_slice($args,0,3);$runtime=realpath($runtime);$stage=null;$mode='dry-run';$specified=false;$token='';$max=0;
    foreach(array_slice($args,3) as $arg){
        if(in_array($arg,['--stage=base','--stage=meta'],true)){must($stage===null,'Specify only one stage');$stage=substr($arg,8);}
        elseif(in_array($arg,['--dry-run','--apply','--rollback'],true)){must(!$specified,'Specify only one mode');$specified=true;$mode=substr($arg,2);}
        elseif(str_starts_with($arg,'--confirm='))$token=substr($arg,10);
        elseif(preg_match('/^--max-batches=([0-9]+)$/D',$arg,$m))$max=(int)$m[1];
        else throw new RuntimeException('Unknown option: '.$arg);
    }
    must($stage!==null&&($mode!=='dry-run'||($token===''&&$max===0)),'Explicit stage required; dry run accepts no write confirmation/batch limit');
    must(is_string($runtime)&&basename($runtime)==='app'&&basename(dirname($runtime))===RELEASE&&basename(dirname($runtime,2))==='runtime-trees','Promote ACH-G first and use its public runtime tree');
    $dep=__DIR__.'/achievement-concurrent-chronology-audit.php';
    must(is_file($dep)&&hash_file('sha256',$dep)===AUDIT_SHA,'Place the original qualified ACH-G audit script beside ACH-H');require_once $dep;
    foreach(G\HASHES as $name=>$sha){$f=$runtime.'/server/team-points/src/'.$name;must(is_file($f)&&hash_file('sha256',$f)===$sha,'Unqualified ACH-G runtime file: '.$name);}
    $statePath=dirname($runtime,3).'/state.json';
    $guard=static function()use($statePath){
        $s=load($statePath);must(($s['mode']??null)==='slots'&&($s['public_release']??null)===RELEASE&&($s['public_source_head']??null)===SOURCE_HEAD,'Exact ACH-G release must be publicly promoted');
    };
    $guard();must(is_string(getenv('P2K_TP_CONFIG'))&&is_file((string)getenv('P2K_TP_CONFIG')),'Explicit protected config required');require_once $runtime.'/server/team-points/src/bootstrap.php';
    $club=strtolower((string)(\p2k_tp_config()['app']['club_slug']??''));must($club==='promote-to-king','Unexpected club');
    $core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();
    foreach([$core,$analytics] as $db){$db->exec('SET SESSION max_statement_time=20');$db->exec('SET SESSION innodb_lock_wait_timeout=5');}
    $r=new Repair($core,$analytics,$club,$work,$report,$guard);
    echo encoded(match($mode){'dry-run'=>$r->dryRun($stage),'apply'=>$r->apply($stage,$token,$max),'rollback'=>$r->rollback($stage,$token,$max)});
}
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    try{main(array_slice($argv,1));}catch(\Throwable $e){fwrite(STDERR,'ACH-H stopped: '.$e->getMessage()."\n");exit(1);}
}
