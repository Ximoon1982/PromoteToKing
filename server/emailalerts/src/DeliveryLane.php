<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use RuntimeException;
require_once __DIR__.'/VerificationWorker.php';

/** One automatic transport lane across the legacy maintenance worker and
 * the optional dedicated cron. The G1 SMTP lock and channel cooldowns are
 * independent final protections. No recipient data is written here. */
final class DeliveryLane
{
    public const HEARTBEAT_TTL=180;
    private function __construct(private string $dir,private $lock,private bool $dedicated){}
    private static function releaseKey():string
    {return hash('sha256',(string)realpath(dirname(__DIR__,3)));}
    public static function status(string $root,int $now):array
    {
        $empty=['active'=>false,'last'=>0,'channel'=>'none','result'=>'never'];
        try{
            $dir=Registry::privateRoot($root);$p=$dir.'/smtp-worker-heartbeat.json';
            if(is_link($dir)||!is_dir($dir)||(fileperms($dir)&0777)!==0700||is_link($p)||!is_file($p)||(fileperms($p)&0777)!==0600||filesize($p)>1024)return $empty;
            $s=json_decode((string)@file_get_contents($p),true);
            if(!is_array($s)||($s['release']??null)!==self::releaseKey()||!is_int($s['last']??null)||$s['last']>$now||!in_array($s['channel']??null,['none','verification','recruitment'],true)||!is_string($s['result']??null)||!preg_match('/^[a-z_]{1,48}$/D',$s['result']))return $empty;
            return ['active'=>($s['healthy']??false)===true&&$s['last']>$now-self::HEARTBEAT_TTL,'last'=>$s['last'],'channel'=>$s['channel'],'result'=>$s['result']];
        }catch(\Throwable){return $empty;}
    }
    public static function acquire(string $root,bool $dedicated,int $now):?self
    {
        if(PHP_SAPI!=='cli')return null;
        $dir=Registry::privateRoot($root);
        if(is_link($dir)||!is_dir($dir)||(fileperms($dir)&0777)!==0700)return null;
        if(!$dedicated&&self::status($root,$now)['active'])return null;
        $path=$dir.'/smtp-worker-lane.lock';
        if(is_link($path))throw new RuntimeException('Unsafe delivery lane lock.');
        $old=umask(0077);
        try{$lock=@fopen($path,'c+b');}finally{umask($old);}
        if(!is_resource($lock))return null;
        $st=fstat($lock);
        if(!$st||($st['mode']&0170000)!==0100000||($st['mode']&0777)!==0600||!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return null;}
        // Recheck after acquiring the same lock used by dedicated ticks.
        if(!$dedicated&&self::status($root,$now)['active']){flock($lock,LOCK_UN);fclose($lock);return null;}
        return new self($dir,$lock,$dedicated);
    }
    public function heartbeat(int $now,string $channel,string $result,bool $healthy):void
    {
        if(!$this->dedicated||!is_resource($this->lock)||!in_array($channel,['none','verification','recruitment'],true)||!preg_match('/^[a-z_]{1,48}$/D',$result))throw new RuntimeException('Invalid delivery heartbeat.');
        $data=json_encode(['release'=>self::releaseKey(),'last'=>$now,'channel'=>$channel,'result'=>$result,'healthy'=>$healthy],JSON_THROW_ON_ERROR);
        $path=$this->dir.'/smtp-worker-heartbeat.json';$tmp=$path.'.'.bin2hex(random_bytes(6));
        $old=umask(0077);
        try{
            if(is_link($path)||file_put_contents($tmp,$data)!==strlen($data)||!@rename($tmp,$path))throw new RuntimeException('Heartbeat unavailable.');
        }finally{if(is_file($tmp))@unlink($tmp);umask($old);}
    }
    public function release():void
    {
        if(is_resource($this->lock)){flock($this->lock,LOCK_UN);fclose($this->lock);}
        $this->lock=null;
    }
    public function __destruct(){$this->release();}
    /** Bounded sequential dispatch, one SMTP connection and one Green
     * connection at a time. G2 cadence remains until the operator configures
     * a verified mailbox policy. The installed launcher kills at 25 seconds;
     * this tick never deliberately sleeps and stops before its 20s deadline. */
    public static function tick(string $root,callable $connect,float $deadline):array
    {
        if(VerificationWorker::publicRoot()!==$root)return ['status'=>'inactive_runtime','channel'=>'none'];
        $lane=self::acquire($root,true,time());
        if(!$lane)return ['status'=>'busy_or_unavailable','channel'=>'none'];
        $channel='none';$status='worker_error';$healthy=false;$sent=0;$green=null;$cfg=null;
        try{
            $registry=Registry::open($root);$capacity=$registry->capacity($root);
            for($i=0;$i<SmtpCapacity::MAX_BATCH;$i++){
                if(microtime(true)+9.0>=$deadline){if(!$sent)$status='budget_deferred';break;}
                $cfg=VerificationTransport::config($root);
                if(!$cfg){$status='smtp_unavailable';break;}
                $p=$capacity->profile($cfg,time());sodium_memzero($cfg['password']);$cfg=null;
                $capacity->observe($p,time());$fast=$p['fast'];
                // Retain the established shared G2 cooldown semantics.
                if(!$fast&&!$registry->automaticDeliveryDue(time())){if(!$sent)$status='rate_limited';$healthy=true;break;}
                if(!$capacity->available(time(),$p['limit'],$fast)){
                    if(!$sent){
                        $status='capacity_limited';
                        if($fast){
                            require_once __DIR__.'/SenderWorker.php';
                            $waiting=VerificationWorker::pending(Registry::CLUB,true,true)||SenderWorker::pending(Registry::CLUB,true,true);
                            if(!$waiting)$status='idle';
                        }
                    }
                    $healthy=true;break;
                }
                if(VerificationWorker::pending(Registry::CLUB,$fast))$next='verification';
                else{
                    require_once __DIR__.'/SenderWorker.php';
                    $next=SenderWorker::pending(Registry::CLUB,$fast)?'recruitment':'none';
                }
                if($next==='none'){if(!$sent)$status='idle';$healthy=true;break;}
                if(VerificationWorker::publicRoot()!==$root){$status='inactive_runtime';$healthy=false;break;}
                $channel=$next;
                if($green===null){$green=$connect();if(!$green instanceof PDO)throw new RuntimeException('Green connection unavailable.');}
                $end=min($deadline,microtime(true)+11.0);
                $result=$channel==='verification'?VerificationWorker::maintenance($green,Registry::CLUB,$end,$fast):SenderWorker::maintenance($green,Registry::CLUB,$end,$fast);
                $status=(string)($result['status']??'worker_error');
                if(!preg_match('/^[a-z_]{1,48}$/D',$status))$status='worker_error';
                $healthy=!in_array($status,['worker_error','inactive_runtime','deferred','budget_deferred','smtp_unavailable'],true);
                if($status==='smtp_accepted')$sent++;
                // No retry, even for an ambiguous transport. Stop this tick;
                // subsequent ticks may handle different work, subject to quota.
                if(!$fast||$status!=='smtp_accepted')break;
            }
            return ['status'=>$status,'channel'=>$channel,'accepted'=>$sent];
        }catch(\Throwable){$status='worker_error';return ['status'=>$status,'channel'=>$channel,'accepted'=>$sent];}
        finally{
            if(isset($cfg['password']))sodium_memzero($cfg['password']);
            try{if(VerificationWorker::publicRoot()===$root)$lane->heartbeat(time(),$channel,$status,$healthy);}catch(\Throwable){}
            $lane->release();
        }
    }
}
