<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
require_once __DIR__.'/VerificationWorker.php';
require_once __DIR__.'/SenderStore.php';
require_once __DIR__.'/Planner.php';
require_once __DIR__.'/MessageRenderer.php';

/** One live pilot attempt in the existing SMTP maintenance window. Verification
 * retains priority. No new cron, external acquisition or retry. */
final class SenderWorker
{
    public const BUDGET=13.0;
    public static function pending(string $club):bool
    {
        if($club!==Registry::CLUB)return false;
        try{
            $root=VerificationWorker::publicRoot();if(!$root||!is_dir(Registry::privateRoot($root)))return false;
            $sender=Registry::open($root)->sender();$controls=$sender->controls();
            if(!$controls['critical']['enabled']&&!$controls['digest']['enabled'])return false;
            $cfg=VerificationTransport::config($root);
            if(!$cfg)return false;
            sodium_memzero($cfg['password']);
            $sender->refresh(time());return $sender->next(time())!==null;
        }catch(\Throwable){return false;}
    }
    /** Fresh Green data; strictly intersect the immutable reviewed plan.
     * No additional recipient or match can be admitted. */
    public static function revalidate(Registry $registry,PDO $green,array $job,int $now,float $deadline):?array
    {
        if(microtime(true)>=$deadline)return null;
        $row=$registry->own($job['record_key']);
        if(!$row||$row['record_key']!==SenderStore::PILOT||$row['status']!=='active'||!$row['configured']||!$row['email_set']||!$row['consent_version']||$row['revision']!==(int)$job['revision'])return [];
        $identity=Identity::resolve($green,$row['player_id'],null,$now);
        if(!$identity['roster_fresh'])return null;
        if(!$identity['current_member'])return [];
        $catalog=(new Planner($registry,$green))->catalogue($now);
        $ids=array_map('strval',array_column($job['matches'],'matchId'));
        foreach(['matches','details'] as $k)$catalog[$k]=array_values(array_filter($catalog[$k],static fn($m)=>in_array((string)$m['matchId'],$ids,true)));
        if(microtime(true)>=$deadline)return null;
        $result=Simulation::run($row,$green,$now,$catalog,$job['kind']==='critical',$identity);
        if(microtime(true)>=$deadline||$result['counts']===null)return null;
        return array_values(array_filter($result['matches'],static fn($m)=>in_array((string)$m['matchId'],$ids,true)));
    }
    public static function maintenance(PDO $green,string $club,float $deadline):array
    {
        if($club!==Registry::CLUB||PHP_SAPI!=='cli')return ['status'=>'not_applicable'];
        $job=null;$sender=null;$claimed=false;$accepted=false;$recipient=null;$cfg=null;
        try{
            if($deadline-microtime(true)<9.0)return ['status'=>'deferred'];
            $root=VerificationWorker::publicRoot();if(!$root||!is_dir(Registry::privateRoot($root)))return ['status'=>'inactive_runtime'];
            $registry=Registry::open($root);$sender=$registry->sender();$cfg=VerificationTransport::config($root);
            if(!$cfg)return ['status'=>'smtp_unavailable'];
            $now=time();$sender->refresh($now);$job=$sender->next($now);
            if(!$job)return ['status'=>'paused_or_idle'];
            $matches=self::revalidate($registry,$green,$job,$now,$deadline);
            if($matches===null)return ['status'=>'freshness_deferred'];
            $matches=$sender->removeRecent($job['record_key'],$matches,time());
            $id=(int)$job['plan_id'];
            if(!$matches){$sender->cancel($id,'No qualifying matches remain, or recently attempted',time());return ['status'=>'no_current_matches'];}
            if($deadline-microtime(true)<7.0)return ['status'=>'budget_deferred'];
            if(!$sender->claim($id,$matches,time()))return ['status'=>'claim_deferred'];
            $claimed=true;
            $recipient=$registry->recruitmentAddress($id,$job['record_key'],(int)$job['revision'],time());
            $row=$registry->own($job['record_key']);
            $kind=$job['kind']==='critical'?'critical':$row['preferences']['frequency'];
            $link=$registry->unsubscribeLink($job['record_key'],(int)$job['revision']);
            $message=MessageRenderer::render($kind,$row['username'],$matches,$job['message'],[],$link);
            $ids=array_map('strval',array_column($matches,'matchId'));sort($ids);
            $current=static function()use($root,$sender,$id,$registry,$green,$job,$matches,$ids,$cfg,$deadline):bool{
                if(microtime(true)>=$deadline||VerificationWorker::publicRoot()!==$root||!$sender->stillCurrent($id,time()))return false;
                $live=VerificationTransport::config($root);
                try{if(!$live||$live!==$cfg)return false;}
                finally{if(isset($live['password']))sodium_memzero($live['password']);}
                $restricted=$job;$restricted['matches']=$matches;
                $fresh=self::revalidate($registry,$green,$restricted,time(),$deadline);
                if($fresh===null)return false;
                $freshIds=array_map('strval',array_column($fresh,'matchId'));sort($freshIds);
                return $freshIds===$ids&&microtime(true)<$deadline&&$sender->stillCurrent($id,time());
            };
            VerificationTransport::sendRecruitment($cfg,$recipient,$message,$current,$deadline);
            $accepted=true;$sender->finish($id,true,time());
            return ['status'=>'smtp_accepted'];
        }catch(\Throwable){
            if($claimed&&$sender&&$job)try{$sender->finish((int)$job['plan_id'],$accepted,time());}catch(\Throwable){}
            return ['status'=>$claimed?'transport_not_confirmed':'deferred'];
        }finally{
            if(is_string($recipient))sodium_memzero($recipient);
            if(isset($cfg['password']))sodium_memzero($cfg['password']);
        }
    }
}
