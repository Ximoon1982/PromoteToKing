<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use P2K\Widgets\RecruitmentRadarGreenReadService as Radar;
require_once __DIR__.'/Registry.php';
require_once __DIR__.'/Identity.php';
require_once __DIR__.'/Simulation.php';
require_once __DIR__.'/PlanningStore.php';

/** Bounded planning only. No transport, address decryption or message generation. */
final class Planner
{
    private PlanningStore $ledger;
    private array $ratingChanged=[];
    public const DAILY_HOUR=8;
    public const BATCH=50;
    private ?\Closure $acquire;
    public function __construct(private Registry $registry,private PDO $green,?callable $acquire=null)
    {$this->ledger=$registry->planning();$this->acquire=$acquire===null?null:\Closure::fromCallable($acquire);}
    public function ledger():PlanningStore{return $this->ledger;}
    /** Existing daily/weekly presets remain unchanged. Custom schedules use
     * the local calendar date as their identity, not the hour or UTC offset. */
    public static function schedule(array $p):array
    {
        return match($p['frequency']){
            'daily'=>[range(1,7),self::DAILY_HOUR],
            'weekly'=>[[1],self::DAILY_HOUR],
            'custom'=>[$p['digest_days']??[],(int)($p['digest_hour']??8)],
            default=>[[],self::DAILY_HOUR]
        };
    }
    public static function scheduleLabel(array $p):string
    {
        if($p['frequency']==='critical')return 'Critical only';
        [$days,$hour]=self::schedule($p);
        $names=['','Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
        return ($days===range(1,7)?'Daily':implode(', ',array_map(static fn($day)=>$names[$day],$days))).' · '.sprintf('%02d:00',$hour);
    }
    public static function slot(array $row,int $now):?array
    {
        if(($row['status']??'')==='paused')return null;
        $p=$row['preferences'];$freq=$p['frequency'];[$days,$hour]=self::schedule($p);
        if(!$days)return null;
        $local=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($p['timezone']?:'UTC'));
        // Weekly keeps its historical Monday slot; custom never catches up a
        // previous day. PHP normalizes a missing spring-forward hour; the date
        // key prevents a repeated autumn hour from creating a second digest.
        $day=$freq==='weekly'?$local->modify('monday this week'):$local;
        if(!in_array((int)$day->format('N'),$days,true))return null;
        $due=$day->setTime($hour,0,0);
        $consent=strtotime((string)($row['consented_at']??''));
        if(!$consent||$due->getTimestamp()>$now||$due->getTimestamp()<$consent||$due->getTimestamp()<=(int)($row['schedule_after']??0))return null;
        return ['key'=>$freq.':'.$day->format('Y-m-d'),'due'=>$due->getTimestamp()];
    }
    /** Next strictly future local schedule, including DST. */
    public static function nextDue(array $row,int $now):?int
    {
        if(($row['status']??'')==='paused')return null;
        $p=$row['preferences'];[$days,$hour]=self::schedule($p);if(!$days)return null;
        $local=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($p['timezone']?:'UTC'));
        for($i=0;$i<=7;$i++){
            $day=$local->modify('+'.$i.' days');
            if(!in_array((int)$day->format('N'),$days,true))continue;
            $due=$day->setTime($hour,0,0)->getTimestamp();if($due>$now)return $due;
        }
        return null;
    }
    /** Future scheduled time that has not already consumed its local date. */
    public static function nextUnconsumedDue(array $row,int $now,PlanningStore $ledger):?int
    {
        for($i=0;$i<8;$i++){
            $due=self::nextDue($row,$now);if($due===null)return null;
            $slot=self::slot($row,$due);
            if($slot&&!$ledger->hasDigestSlot($row['record_key'],$slot['key'],($row['status']??'')==='pending_verification',$due,(int)$row['revision']))return $due;
            $now=$due;
        }
        return null;
    }
    private static function ratingSignature(int $daily,int $chess960):string{return hash('sha256',$daily.':'.$chess960);}
    private static function blocked(array $row,array $slot,?array $assessment,int $now):bool
    {
        return $assessment&&$assessment['outcome']==='deferred'&&(int)$assessment['revision']===$row['revision']&&$assessment['slot']===$slot['key']&&(int)$assessment['next_check']>$now;
    }
    /** One bounded local Green query per batch, only for due missing-rating
     * assessments. No external API or full match assessment until retry. */
    private function detectRatingChanges(array $rows,array $assessments,int $now,float $deadline):void
    {
        $probe=[];$clubProbe=[];
        foreach($rows as $row){
            $a=$assessments[$row['record_key']]??null;$slot=self::slot($row,$now);
            if($slot&&self::blocked($row,$slot,$a,$now)&&$a['rating_signature']!==''){
                if(str_starts_with($a['rating_signature'],'clubs:'))$clubProbe[$row['player_id']]=[$row['record_key'],$a['rating_signature']];
                else $probe[$row['player_id']]=[$row['record_key'],$a['rating_signature']];
            }
        }
        if($clubProbe&&microtime(true)+.25<$deadline){
            try{
                $q=$this->green->prepare('SELECT chess_player_id,checked_at FROM p2k_g_player_club_snapshots WHERE chess_player_id IN ('.implode(',',array_fill(0,count($clubProbe),'?')).')');
                $q->execute(array_keys($clubProbe));
                foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p){
                    [$key,$previous]=$clubProbe[$p['chess_player_id']];
                    if($p['checked_at']!==null&&$previous!=='clubs:'.(int)$p['checked_at'])$this->ratingChanged[$key]=true;
                }
            }catch(\Throwable){}
        }
        if(!$probe||microtime(true)+.25>=$deadline)return;
        try{
            $q=$this->green->prepare('SELECT chess_player_id,daily_rating,chess960_rating FROM p2k_g_players WHERE chess_player_id IN ('.implode(',',array_fill(0,count($probe),'?')).')');
            $q->execute(array_keys($probe));
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p){
                [$key,$previous]=$probe[$p['chess_player_id']];
                if(!hash_equals($previous,self::ratingSignature((int)$p['daily_rating'],(int)$p['chess960_rating'])))$this->ratingChanged[$key]=true;
            }
        }catch(\Throwable){}
    }
    public function catalogue(int $now,int $windowDays=Radar::MAX_WINDOW_DAYS):array
    {
        $c=Radar::privateCatalog($this->green,Registry::CLUB,$now,$windowDays);
        $c['praFreshnessTarget']=Simulation::freshnessTarget($this->green);
        return $c;
    }
    public function start(string $kind,array $ids,string $message,string $actor,int $now):int
    {
        $names=[];
        if($kind==='critical'){
            $snapshot=$this->catalogue($now);
            $details=array_column($snapshot['details'],null,'matchId');
            $catalogue=array_values(array_filter($snapshot['matches'],static fn($m)=>(($details[$m['matchId']]['locked']??null)!==true)));
            $allowed=array_column($catalogue,'matchId');$byId=array_column($catalogue,'name','matchId');
            $unique=[];
            foreach($ids as $id){
                if(!is_scalar($id)||!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$id)||!in_array((string)$id,$allowed,true))throw new InvalidArgumentException('Choose only current upcoming matches with registrations not confirmed locked.');
                $unique[(string)$id]=(string)$id;
            }
            $ids=array_values($unique);
            foreach($ids as $id)$names[$id]=$byId[$id];
        }
        return $this->ledger->begin($kind,$ids,trim($message),$actor,$now,$names);
    }
    private function identity(array &$row,int $now):?array
    {
        try{
            $i=Identity::resolve($this->green,$row['player_id'],null,$now);
            if(!$i['roster_fresh'])return null;
            $was=$row['status']==='suspended_membership';
            if($was===$i['current_member']){
                $this->registry->membership($row['record_key'],$i['current_member']);
                $row=$this->registry->own($row['record_key'])??$row;
            }
            return $i['current_member']?$i:null;
        }catch(\Throwable){return null;}
    }
    private static function subset(array $catalog,array $ids):array
    {
        $set=array_fill_keys(array_map('strval',$ids),true);
        $catalog['matches']=array_values(array_filter($catalog['matches'],static fn($m)=>isset($set[(string)$m['matchId']])));
        $catalog['details']=array_values(array_filter($catalog['details'],static fn($m)=>isset($set[(string)$m['matchId']])));
        return $catalog;
    }
    /** One shared Green catalogue and bounded rating memo per slice.
     * SQL transactions cover only private state, never Green reads.
     */
    public function step(int $id,int $now,float $deadline,int $limit=self::BATCH):array
    {
        $started=hrtime(true);$r=$this->ledger->run($id);$limit=max(1,min(100,$limit));
        if(!in_array($r['status'],['building','authorizing','reviewing'],true))return $r;
        if(microtime(true)>=$deadline)return $r;
        if(!Identity::rosterFresh($this->green,$now))throw new InvalidArgumentException('Green membership roster is unavailable or stale; planning deferred.');
        $catalog=$this->catalogue($now,$r['kind']==='critical'?Radar::MAX_WINDOW_DAYS:Registry::DIGEST_OPTION_MAX);
        if($r['kind']==='critical')$catalog=self::subset($catalog,$r['selection']);
        $memo=[];
        if($r['status']!=='building'){
            $review=$this->reviewStep($r,$catalog,$memo,$now,$deadline,$limit);
            try{$this->registry->performance()->planning($id,$started,0,false,[],time());}catch(\Throwable){}
            return $review;
        }
        $rows=$this->registry->planningBatch($r['cursor'],$limit);
        $items=[];$diagnostics=[];$assessments=[];$eligibility=[];$cursor=$r['cursor'];$skip=0;$defer=0;$processed=0;
        $previous=$r['kind']==='digest'?$this->ledger->digestAssessments(array_column($rows,'record_key')):[];
        if($r['kind']==='digest')$this->detectRatingChanges($rows,$previous,$now,$deadline);
        foreach($rows as $row){
            if(microtime(true)>=$deadline)break;
            $processed++;$cursor=$row['record_key'];
            $critical=$r['kind']==='critical';
            $record=function(string $reason,array $details=[])use(&$diagnostics,&$row,$critical):void{
                if($critical)$diagnostics[]=['record_key'=>$row['record_key'],'revision'=>$row['revision'],'reason'=>$reason,'details'=>$details];
            };
            $slot=$r['kind']==='digest'?self::slot($row,$now):null;
            if($r['kind']==='digest'&&(!$slot||!$row['email_set']||!$row['consent_version'])){$skip++;continue;}
            if($slot&&self::blocked($row,$slot,$previous[$row['record_key']]??null,$now)&&empty($this->ratingChanged[$row['record_key']])){$defer++;continue;}
            $assess=function(string $outcome,string $reason,int $retry=0,string $signature='')use(&$assessments,&$row,$slot,$now):void{
                if($slot)$assessments[]=['record_key'=>$row['record_key'],'revision'=>$row['revision'],'slot'=>$slot['key'],'due'=>$slot['due'],'outcome'=>$outcome,'reason'=>$reason,'next_check'=>$retry?$now+$retry:0,'rating_signature'=>$signature];
            };
            if($slot&&$row['status']!=='suspended_membership'&&$this->ledger->hasDigestSlot($row['record_key'],$slot['key'],$row['status']==='pending_verification',(int)$slot['due'],$row['revision'])){$skip++;continue;}
            $assessmentStart=hrtime(true);
            $identity=$this->identity($row,$now);
            if(!$identity){$record('Current membership or identity could not be confirmed');$assess('deferred','Current membership or identity could not be confirmed',900);$defer++;continue;}
            if(!$row['email_set']||!in_array($row['status'],['active','pending_verification'],true)||!$row['consent_version']){$record('No eligible subscription or consent');$skip++;continue;}
            if($critical?(!$row['preferences']['critical']&&$row['preferences']['frequency']!=='critical'):($row['preferences']['frequency']==='critical')){$record('Critical calls not selected');$skip++;continue;}
            if($r['kind']==='digest'&&!$slot){$skip++;continue;}
            $pending=$row['status']==='pending_verification';
            // Pending receipts have their own namespace and can never
            // consume a verified subscriber's future due slot.
            $dedupe=$r['kind']==='digest'?($pending?'pending|':'').$row['record_key'].'|'.$slot['key']:null;
            if($dedupe!==null&&$this->ledger->hasDigestSlot($row['record_key'],$slot['key'],$pending,(int)$slot['due'],$row['revision'])){$skip++;continue;}
            $result=Simulation::run($row,$this->green,$now,$catalog,$critical,$identity,$memo,$pending?null:$this->acquire,$deadline-.4);
            $eligibility[]=max(0,(hrtime(true)-$assessmentStart)/1e6);
            if($result['counts']===null){$record($result['reason']);$assess('deferred',$result['reason'],900);$defer++;continue;}
            $matches=$result['matches'];
            if($critical){
                $details=[];$seen=[];
                foreach($result['diagnostics'] as $d){
                    $seen[(string)$d['matchId']]=true;
                    if($d['state']!=='qualifying')$details[]=['matchId'=>(string)$d['matchId'],'name'=>$d['name'],'state'=>$d['state'],'reasons'=>$d['reasons']];
                }
                foreach($r['selection'] as $id)if(!isset($seen[(string)$id]))$details[]=['matchId'=>(string)$id,'name'=>'Match #'.$id,'state'=>'withheld','reasons'=>['Selected match no longer present in upcoming catalogue']];
                if($details)$record(($matches?'Some selected matches did not qualify':'No selected match qualified').(!$result['context']['clubMembershipFresh']&&!empty($result['membershipAcquisition'])?' · '.$result['membershipAcquisition']:''),$details);
            }
            if(!$matches){
                if($result['counts']['provisional']||$result['counts']['withheld']){
                    $why=[];foreach($result['diagnostics'] as $d)if(in_array($d['state'],['provisional','withheld'],true))$why=array_merge($why,$d['reasons']);
                    $why=array_values(array_unique($why));$missing=in_array('Player rating unavailable for this variant',$why,true);
                    $clubsMissing=in_array('Opposing club membership unverified',$why,true)&&empty($result['context']['clubMembershipFresh']);
                    $signature=$clubsMissing?'clubs:'.(int)($result['context']['clubMembershipCheckedAt']??0):($missing?self::ratingSignature((int)$identity['classical'],(int)$identity['chess960']):'');
                    $reason=implode(' · ',array_slice($why,0,5))?:'Match eligibility information unresolved';
                    if($clubsMissing&&!empty($result['membershipAcquisition']))$reason.=' · '.$result['membershipAcquisition'];
                    $assess('deferred',$reason,($clubsMissing||$missing)?3600:900,$signature);
                    $defer++;continue;
                }
                // Empty due periods are recorded as receipts, never digests.
                if($r['kind']!=='digest'||$pending){$skip++;continue;}
                $status='empty';
            }else{
                $status=$pending?'preview_pending':match($r['kind']){'critical'=>'candidate','digest_preview'=>'preview_active',default=>'planned'};
            }
            $assess($status,$status==='empty'?'No qualifying matches — no email':($status==='planned'?count($matches).($result['counts']['qualifying']>count($matches)?' selected of '.$result['counts']['qualifying'].' qualifying match(es)':' qualifying match(es)'):'Awaiting verification'));
            $items[]=['record_key'=>$row['record_key'],'revision'=>$row['revision'],'slot'=>$slot['key']??null,'due'=>$slot['due']??$now,
                'status'=>$status,'matches'=>$matches,'reason'=>$status==='empty'?'No qualifying matches; no digest':($pending?'Pending verification — preview only':'Planning only; separate live authorization required'),'dedupe'=>$dedupe];
        }
        $done=$processed===count($rows)&&count($rows)<$limit;
        $committed=$this->ledger->commitBatch((int)$r['id'],$r['cursor'],$cursor,$items,$skip,$defer,$done,$now,$diagnostics,$assessments);
        if($committed)try{$this->registry->performance()->planning($id,$started,$processed,$done,$eligibility,time());}catch(\Throwable){}
        return $this->ledger->run((int)$r['id']);
    }
    /** Revalidation can only remove matches or cancel an existing plan.
     * It never adds new recipients or matches to an authorized audience.
     * Future delivery must invoke this again immediately before transport.
     */
    private function reviewStep(array $r,array $catalog,array &$memo,int $now,float $deadline,int $limit):array
    {
        $rows=$this->ledger->plans((int)$r['id'],(int)$r['plan_cursor'],$limit);
        $cursor=(int)$r['plan_cursor'];$updates=[];$processed=0;
        foreach($rows as $plan){
            if(microtime(true)>=$deadline)break;
            $processed++;$cursor=(int)$plan['id'];
            if(!in_array($plan['status'],['candidate','planned'],true))continue;
            $row=$this->registry->own($plan['record_key']);
            $matches=[];$reason='Subscription, membership or match relevance changed';
            if($row&&$row['status']==='active'&&$row['revision']===(int)$plan['revision']&&$row['email_set']&&$row['consent_version']){
                $identity=$this->identity($row,$now);
                if($identity&&$row['status']==='active'&&$row['revision']===(int)$plan['revision']){
                    $result=Simulation::run($row,$this->green,$now,$catalog,$r['kind']==='critical',$identity,$memo,$this->acquire,$deadline-.4);
                    $old=array_fill_keys(array_map('strval',array_column($plan['matches'],'matchId')),true);
                    $matches=array_values(array_filter($result['matches'],static fn($m)=>isset($old[(string)$m['matchId']])));
                    if($matches)$reason='Revalidated; separate live authorization required';
                    elseif(!empty($result['membershipAcquisition'])&&empty($result['context']['clubMembershipFresh']))$reason=$result['membershipAcquisition'];
                }
            }
            $updates[]=['id'=>$cursor,'status'=>$matches?'planned':'cancelled','matches'=>$matches?:$plan['matches'],'reason'=>$reason];
        }
        $done=$processed===count($rows)&&count($rows)<$limit;
        $this->ledger->commitReview((int)$r['id'],(int)$r['plan_cursor'],$cursor,$updates,$done,$now);
        return $this->ledger->run((int)$r['id']);
    }
    /** Private bounded due-period preflight. If the bound is reached,
     * fall back to the existing resumable planner; never assert no work
     * from an incomplete scan. Only blocked missing-rating slots may need a
     * bounded local Green change probe; no full catalogue in the no-work path. */
    public function dueScan(int $now,float $deadline):array
    {
        $out=['scanned'=>0,'due'=>0,'complete'=>false,'next_due'=>null];$cursor='';
        for($batch=0;$batch<13;$batch++){
            if(microtime(true)+.25>=$deadline)return $out;
            $rows=$this->registry->planningBatch($cursor,100);
            $assessments=$this->ledger->digestAssessments(array_column($rows,'record_key'));
            $this->detectRatingChanges($rows,$assessments,$now,$deadline);
            foreach($rows as $row){
                if(microtime(true)+.25>=$deadline)return $out;
                $cursor=$row['record_key'];$out['scanned']++;
                if(!$row['email_set']||!$row['consent_version'])continue;
                $next=self::nextUnconsumedDue($row,$now,$this->ledger);
                if($next!==null)$out['next_due']=min($out['next_due']??PHP_INT_MAX,$next);
                $slot=self::slot($row,$now);
                if(!$slot)continue;
                $key=$row['record_key'].'|'.$slot['key'];$pending=$row['status']==='pending_verification';
                $due=!$this->ledger->hasDigestSlot($row['record_key'],$slot['key'],$pending,(int)$slot['due'],$row['revision']);
                if($row['status']==='suspended_membership')$due=$due||!$this->ledger->hasDigestSlot($row['record_key'],$slot['key'],true,(int)$slot['due'],$row['revision']);
                if($due&&(!self::blocked($row,$slot,$assessments[$row['record_key']]??null,$now)||!empty($this->ratingChanged[$row['record_key']])))$out['due']++;
            }
            if(count($rows)<100){$out['complete']=true;return $out;}
        }
        return $out;
    }
    public function scheduled(int $now,float $deadline):array
    {
        if(!$this->ledger->automatic())return ['status'=>'paused'];
        $this->ledger->maintain($now);
        $id=$this->ledger->scheduledActive();
        if($id===null&&$this->ledger->scheduledCooldown($now))return ['status'=>'current'];
        if($id===null){
            $scan=$this->dueScan($now,$deadline);
            if($scan['complete']&&$scan['due']===0){
                $this->ledger->recordDigestCheck($now,'no_due',$scan);
                return ['status'=>'no_due','checked'=>$scan['scanned'],'next_due'=>$scan['next_due']];
            }
            $id=$this->ledger->scheduledRun($now);
            if($id===null)return ['status'=>'current'];
            $this->ledger->recordDigestCheck($now,'planning',$scan,$id);
        }
        $r=$this->step($id,$now,$deadline);
        $check=$this->ledger->digestCheck();
        $scan=['scanned'=>(int)$check['scanned'],'due'=>(int)$check['due'],'complete'=>(bool)$check['complete'],'next_due'=>$check['next_due']];
        $this->ledger->recordDigestCheck($now,$r['status'],$scan,$id);
        return ['status'=>$r['status'],'run_id'=>$id,'checked'=>(int)$r['checked'],'deferred'=>(int)$r['deferred'],'counts'=>$this->ledger->counts($id)];
    }
    /** Reuse release-aware CLI worker's physical config root; never invent a
     * per-slot private registry or initialize storage from CRON. */
    public static function maintenance(PDO $green,string $club,float $deadline):array
    {
        if($club!==Registry::CLUB||PHP_SAPI!=='cli')return ['status'=>'not_applicable'];
        $config=(string)getenv('P2K_TP_CONFIG');
        if($config===''||!str_ends_with($config,'/server/team-points/config/config.local.php')||!is_file($config))return ['status'=>'physical_root_unavailable'];
        $root=realpath(dirname($config,4));
        if(!$root||!is_dir(Registry::privateRoot($root)))return ['status'=>'not_initialized'];
        if(microtime(true)+.5>=$deadline)return ['status'=>'deferred'];
        $registry=Registry::open($root);
        $planner=new self($registry,$green,MembershipPreparation::boundedGateway());$now=time();
        // Live authorized critical revalidation progresses without repeated
        // administrator clicks, independently of the digest planning switch.
        $id=$planner->ledger()->nextLiveReview($now);
        if($id!==null){
            $run=$planner->step($id,$now,$deadline);
            return ['status'=>'critical_'.$run['status'],'run_id'=>$id,'checked'=>(int)$run['checked'],'counts'=>$planner->ledger()->counts($id)];
        }
        return $planner->scheduled($now,$deadline);
    }
}
