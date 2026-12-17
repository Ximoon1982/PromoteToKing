<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
require_once __DIR__.'/Registry.php';
require_once __DIR__.'/Identity.php';
require_once __DIR__.'/VerificationTransport.php';

/** Bounded automatic verification lane in the existing active-release maintenance
 * process. Does not read recruitment plans or send recruitment notifications. */
final class VerificationWorker
{
    public const BUDGET=13.0;
    public static function publicRoot():?string
    {
        if(PHP_SAPI!=='cli')return null;
        return self::activeReleaseRoot();
    }
    /** Read-only release identity check for the authorized HTTP Green cron. */
    public static function activeReleaseRoot():?string
    {
        $config=(string)getenv('P2K_TP_CONFIG');
        if(!str_ends_with($config,'/server/team-points/config/config.local.php')||!is_file($config))return null;
        $root=realpath(dirname($config,4));if(!$root)return null;
        $physical=require $config;
        $runtime=rtrim((string)($physical['storage']['runtime_dir']??''),'/');
        if($runtime==='')$runtime=$root.'/data/runtime-v280';
        $control=$runtime.'/release-control';
        $state=json_decode((string)@file_get_contents($control.'/state.json'),true);$rid=$state['public_release']??'';
        $app=realpath(dirname(__DIR__,3));
        if(($state['mode']??'')!=='slots'||!is_string($rid)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/D',$rid)||!$app||realpath($control.'/runtime-trees/'.$rid.'/app')!==$app)return null;
        return $root;
    }
    /** Only reserve lane time when opted in and useful work is present. */
    public static function pending(string $club,bool $fast=false,bool $ignorePacing=false):bool
    {
        if($club!==Registry::CLUB)return false;
        try{
            $root=self::publicRoot();if(!$root||!is_dir(Registry::privateRoot($root)))return false;
            $store=Registry::open($root);
            if(!$store->verificationDue(time(),($fast||$ignorePacing)?0:300))return false;
            $cfg=VerificationTransport::config($root);
            if(!$cfg)return false;
            try{$capacity=$store->capacity($root);$p=$capacity->profile($cfg,time());return $cfg['verification_enabled']&&(!$fast||$p['fast'])&&($ignorePacing||$capacity->available(time(),$p['limit'],$fast));}
            finally{sodium_memzero($cfg['password']);}
        }catch(\Throwable){return false;}
    }
    public static function maintenance(PDO $green,string $club,float $deadline,bool $fast=false):array
    {
        if($club!==Registry::CLUB||PHP_SAPI!=='cli')return ['status'=>'not_applicable'];
        $claim=null;$cfg=null;$store=null;$reserved=false;$capacity=null;$status='deferred';$metrics=[];
        try{
            if($deadline-microtime(true)<8.0)return ['status'=>'deferred'];
            $root=self::publicRoot();if(!$root||!is_dir(Registry::privateRoot($root)))return ['status'=>'inactive_runtime'];
            $store=Registry::open($root);
            $cfg=VerificationTransport::config($root);
            if(!$cfg||!$cfg['verification_enabled']||!$store->verificationDue(time(),$fast?0:300))return ['status'=>'paused_or_idle'];
            $store->verificationSweep(time());
            if(!Identity::rosterFresh($green,time()))return ['status'=>'roster_deferred'];
            $store->initialVerificationBackfill(time());
            $rows=$store->queuedVerifications(time());
            foreach($rows as $row){
                if($deadline-microtime(true)<8.0)return ['status'=>'deferred'];
                try{$identity=Identity::resolve($green,(string)$row['player_id'],null,time());}
                catch(\Throwable){$store->deferVerification($row['record_key'],(int)$row['revision'],(int)$row['requested'],time());continue;}
                if(!$identity['roster_fresh'])return ['status'=>'roster_deferred'];
                if(!$identity['current_member']){$store->deferVerification($row['record_key'],(int)$row['revision'],(int)$row['requested'],time(),true);continue;}
                $capacity=$store->capacity($root);
                $p=$capacity->profile($cfg,time());
                if(($fast&&!$p['fast'])||!$capacity->reserve('verification',time(),$p['limit'],$fast,'verification',$cfg,$p['policy_key']))return ['status'=>'capacity_limited'];
                if(!$store->reserveVerificationAttempt(time(),$fast?0:300))return ['status'=>'paused_or_rate_limited'];
                $reserved=true;
                $store->bind($identity);$store->membership($row['record_key'],true);
                $claim=$store->claimVerification($row['record_key'],time());
                if(!$claim){$status='no_current_request';break;}
                $current=static function()use($root,$store,$claim,$green,$identity,$cfg,$deadline,$capacity,$p,$fast):bool{
                    if(microtime(true)>=$deadline||self::publicRoot()!==$root||!$store->verificationWorkerState()['enabled']||!$store->verificationStillCurrent($claim['record_key'],$claim['revision'],$claim['attempt'],time()))return false;
                    $live=VerificationTransport::config($root);
                    try{if($live!==$cfg||!$live['verification_enabled']||!$capacity->policyCurrent($live,$p['policy_key'],$p['limit'],$fast,time()))return false;}
                    finally{if(isset($live['password']))sodium_memzero($live['password']);}
                    $i=Identity::resolve($green,$identity['player_id'],null,time());
                    return $i['roster_fresh']&&$i['current_member'];
                };
                if(!$current())throw new \RuntimeException('Request changed.');
                $smtpStart=hrtime(true);
                VerificationTransport::send($cfg,$claim['recipient'],VerificationTransport::message($claim['username'],$claim['token']),$current,$deadline);
                $metrics=[['verification_smtp_ms',(hrtime(true)-$smtpStart)/1e6],['verification_accepted',1]];
                try{$capacity->outcome(true,time());}catch(\Throwable){}
                $store->finishVerification($claim['record_key'],$claim['attempt'],true,time(),'scheduler');
                $status='smtp_accepted';break;
            }
            return ['status'=>$reserved?$status:($rows?'identity_deferred':'idle')];
        }catch(\Throwable $e){
            if($e instanceof SmtpQuotaException&&$capacity)try{$capacity->pause(time());}catch(\Throwable){}
            $status='transport_not_confirmed';
            if($claim&&$store)try{$store->finishVerification($claim['record_key'],$claim['attempt'],false,time(),'scheduler');}catch(\Throwable){}
            return ['status'=>$status];
        }finally{
            if($capacity)$capacity->release();
            if($store&&$metrics)try{$store->performance()->record($metrics,time());}catch(\Throwable){}
            if($reserved&&$store)try{$store->finishVerificationWorker($status,time());}catch(\Throwable){}
            if($claim){sodium_memzero($claim['recipient']);sodium_memzero($claim['token']);}
            if(isset($cfg['password']))sodium_memzero($cfg['password']);
        }
    }
}
