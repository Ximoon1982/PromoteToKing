<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
require_once __DIR__.'/VerificationWorker.php';
require_once __DIR__.'/SenderStore.php';
require_once __DIR__.'/Planner.php';
require_once __DIR__.'/MessageRenderer.php';
require_once __DIR__.'/MessageAssets.php';
require_once __DIR__.'/MessageImages.php';

/** One live attempt in the existing SMTP maintenance window. Verification
 * retains priority. No new cron or post-claim acquisition/retry. */
final class SenderWorker
{
    public const BUDGET=13.0;
    public static function pending(string $club,bool $fast=false,bool $ignorePacing=false):bool
    {
        if($club!==Registry::CLUB)return false;
        $sender=null;$status='probe_error';
        try{
            $root=VerificationWorker::publicRoot();if(!$root||!is_dir(Registry::privateRoot($root)))return false;
            $registry=Registry::open($root);$sender=$registry->sender();$controls=$sender->controls();
            if(!$controls['critical']['enabled']&&!$controls['digest']['enabled']){$status='paused';return false;}
            $cfg=VerificationTransport::config($root);
            if(!$cfg){$status='smtp_unavailable';return false;}
            $capacity=$registry->capacity($root);$p=$capacity->profile($cfg,time());sodium_memzero($cfg['password']);
            if($fast&&!$p['fast']){$status='capacity_limited';return false;}
            if(!$ignorePacing)$sender->refresh(time());$pending=$sender->next(time(),($fast||$ignorePacing)?0:SenderStore::INTERVAL)!==null;
            if($pending&&!$ignorePacing&&!$capacity->available(time(),$p['limit'],$fast)){$status='capacity_limited';return false;}
            $status=$pending?'eligible_work':'idle_or_rate_limited';return $pending;
        }catch(\Throwable){return false;}
        finally{if($sender)try{$sender->monitor('probe',$status,time());}catch(\Throwable){}}
    }
    /** Fresh Green data; strictly intersect the immutable reviewed plan.
     * No additional recipient or match can be admitted. */
    public static function revalidate(Registry $registry,PDO $green,array $job,int $now,float $deadline,?bool &$clubDeferred=null,?callable $acquire=null,?string &$acquisition=null):?array
    {
        $clubDeferred=false;$acquisition='';
        if(microtime(true)>=$deadline)return null;
        $row=$registry->own($job['record_key']);
        if(!$row||!$registry->sender()->recipientAllowed($job['kind'],$row['record_key'])||$row['status']!=='active'||!$row['configured']||!$row['email_set']||!$row['consent_version']||$row['revision']!==(int)$job['revision'])return [];
        $identity=Identity::resolve($green,$row['player_id'],null,$now);
        if(!$identity['roster_fresh'])return null;
        if(!$identity['current_member'])return [];
        $catalog=(new Planner($registry,$green))->catalogue($now,$job['kind']==='critical'?\P2K\Widgets\RecruitmentRadarGreenReadService::MAX_WINDOW_DAYS:Registry::digestOptions($row['preferences'])['digest_window_days']);
        $ids=array_map('strval',array_column($job['matches'],'matchId'));
        foreach(['matches','details'] as $k)$catalog[$k]=array_values(array_filter($catalog[$k],static fn($m)=>in_array((string)$m['matchId'],$ids,true)));
        if(microtime(true)>=$deadline)return null;
        $memo=null;$result=Simulation::run($row,$green,$now,$catalog,$job['kind']==='critical',$identity,$memo,$acquire,$deadline-7.5);
        $acquisition=$result['membershipAcquisition']??'';
        if(microtime(true)>=$deadline||$result['counts']===null)return null;
        // A previously admitted message may be waiting for a refreshed snapshot.
        // Never cancel its whole receipt merely because club data is transiently
        // absent; never send unresolved matches. Normal expiry still applies.
        if(!$result['matches'])foreach($result['diagnostics'] as $d){
            if(in_array($d['state'],['provisional','withheld'],true)&&in_array('Opposing club membership unverified',$d['reasons'],true)){$clubDeferred=true;return null;}
        }
        return array_values(array_filter($result['matches'],static fn($m)=>in_array((string)$m['matchId'],$ids,true)));
    }
    public static function maintenance(PDO $green,string $club,float $deadline,bool $fast=false,?callable $acquire=null):array
    {
        if($club!==Registry::CLUB||PHP_SAPI!=='cli')return ['status'=>'not_applicable'];
        $job=null;$sender=null;$claimed=false;$accepted=false;$recipient=null;$cfg=null;$capacity=null;$status='deferred';$registry=null;$metrics=[];
        $result=static function(string $value)use(&$status):array{$status=$value;return ['status'=>$value];};
        try{
            if($deadline-microtime(true)<9.0)return $result('deferred');
            $root=VerificationWorker::publicRoot();if(!$root||!is_dir(Registry::privateRoot($root)))return $result('inactive_runtime');
            $registry=Registry::open($root);$sender=$registry->sender();$cfg=VerificationTransport::config($root);
            if(!$cfg)return $result('smtp_unavailable');
            $now=time();$sender->refresh($now);$job=$sender->next($now,$fast?0:SenderStore::INTERVAL);
            if(!$job)return $result('paused_or_idle');
            $clubDeferred=false;$acquisition='';$matches=self::revalidate($registry,$green,$job,$now,$deadline,$clubDeferred,$acquire??MembershipPreparation::boundedGateway(),$acquisition);
            if($matches===null){
                if($clubDeferred){$sender->deferClubMembership((int)$job['plan_id'],time(),$acquisition);return $result('club_membership_deferred');}
                return $result('freshness_deferred');
            }
            $matches=$sender->removeRecent($job['record_key'],$matches,time(),$job['kind']);
            $id=(int)$job['plan_id'];
            if(!$matches){$sender->cancel($id,$job['kind']==='critical'?'No qualifying matches remain, or recently called':'No qualifying matches remain',time());return $result('no_current_matches');}
            // Read only already cached club profile URLs, prior to claiming.
            $generationStart=hrtime(true);
            $logos=MessageAssets::logos($matches,$green,null,$deadline-8.0);
            // Optional static CDN bytes, never profile refresh or API traffic.
            // Keep at least 7.5 seconds for the already bounded SMTP path.
            [$logos,$images]=MessageImages::prepare($root,$logos,min($deadline-7.5,microtime(true)+2.5));
            $imageMs=(hrtime(true)-$generationStart)/1e6;
            if($deadline-microtime(true)<7.0)return $result('budget_deferred');
            $capacity=$registry->capacity($root);
            $p=$capacity->profile($cfg,time());
            if(($fast&&!$p['fast'])||!$capacity->reserve('recruitment',time(),$p['limit'],$fast,$job['kind'],$cfg,$p['policy_key']))return $result('capacity_limited');
            if(!$sender->claim($id,$matches,time(),$fast?0:SenderStore::INTERVAL))return $result('claim_deferred');
            $claimed=true;
            $recipient=$registry->recruitmentAddress($id,$job['record_key'],(int)$job['revision'],time());
            $row=$registry->own($job['record_key']);
            $kind=$job['kind']==='critical'?'critical':$row['preferences']['frequency'];
            $link=$registry->unsubscribeLink($job['record_key'],(int)$job['revision']);
            $renderStart=hrtime(true);
            $message=MessageImages::embed(MessageRenderer::render($kind,$row['username'],$matches,$job['message'],$logos,$link,isset($images[MessageRenderer::LOGO])),$images);
            $metrics[]=['generation_ms',$imageMs+(hrtime(true)-$renderStart)/1e6];
            $metrics[]=['queue_ms',max(0,time()-(int)$job['run_updated'])*1000];
            $ids=array_map('strval',array_column($matches,'matchId'));sort($ids);
            $current=static function()use($root,$sender,$id,$registry,$green,$job,$matches,$ids,$cfg,$deadline,$capacity,$p,$fast):bool{
                if(microtime(true)>=$deadline||VerificationWorker::publicRoot()!==$root||!$sender->stillCurrent($id,time()))return false;
                $live=VerificationTransport::config($root);
                try{if(!$live||$live!==$cfg||!$capacity->policyCurrent($live,$p['policy_key'],$p['limit'],$fast,time()))return false;}
                finally{if(isset($live['password']))sodium_memzero($live['password']);}
                $restricted=$job;$restricted['matches']=$matches;
                $fresh=self::revalidate($registry,$green,$restricted,time(),$deadline);
                if($fresh===null)return false;
                $freshIds=array_map('strval',array_column($fresh,'matchId'));sort($freshIds);
                return $freshIds===$ids&&microtime(true)<$deadline&&$sender->stillCurrent($id,time());
            };
            $smtpStart=hrtime(true);
            VerificationTransport::sendRecruitment($cfg,$recipient,$message,$current,$deadline);
            $accepted=true;$metrics[]=['smtp_ms',(hrtime(true)-$smtpStart)/1e6];$metrics[]=[$job['kind'].'_accepted',1];
            if($job['kind']==='digest')$metrics[]=['latency_ms',max(0,time()-(int)$job['due'])*1000];try{$capacity->outcome(true,time());}catch(\Throwable){}$sender->finish($id,true,time());
            return $result('smtp_accepted');
        }catch(\Throwable $e){
            if($e instanceof SmtpQuotaException&&$capacity)try{$capacity->pause(time());}catch(\Throwable){}
            if($claimed&&$sender&&$job)try{$sender->finish((int)$job['plan_id'],$accepted,time());}catch(\Throwable){}
            return $result($claimed?'transport_not_confirmed':'deferred');
        }finally{
            if($capacity)$capacity->release();
            if($registry&&$metrics)try{$registry->performance()->record($metrics,time(),(int)($job['run_id']??0));}catch(\Throwable){}
            if($sender)try{$sender->monitor('worker',$status,time());}catch(\Throwable){}
            if(is_string($recipient))sodium_memzero($recipient);
            if(isset($cfg['password']))sodium_memzero($cfg['password']);
        }
    }
}
