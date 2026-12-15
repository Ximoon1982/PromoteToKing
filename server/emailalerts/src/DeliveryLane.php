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
    /** Connect to Green only for eligible transport work. Verification is
     * considered first, and at most one channel is executed per tick. */
    public static function tick(string $root,callable $connect,float $deadline):array
    {
        if(VerificationWorker::publicRoot()!==$root)return ['status'=>'inactive_runtime','channel'=>'none'];
        $lane=self::acquire($root,true,time());
        if(!$lane)return ['status'=>'busy_or_unavailable','channel'=>'none'];
        $channel='none';$status='worker_error';$healthy=false;
        try{
            if(microtime(true)+9.0>=$deadline){$status='budget_deferred';return ['status'=>$status,'channel'=>$channel];}
            $cfg=VerificationTransport::config($root);
            if(!$cfg){$status='smtp_unavailable';return ['status'=>$status,'channel'=>$channel];}
            sodium_memzero($cfg['password']);
            $registry=Registry::open($root);
            if(!$registry->automaticDeliveryDue(time())){$status='rate_limited';$healthy=true;return ['status'=>$status,'channel'=>$channel];}
            if(VerificationWorker::pending(Registry::CLUB))$channel='verification';
            else{
                require_once __DIR__.'/SenderWorker.php';
                if(SenderWorker::pending(Registry::CLUB))$channel='recruitment';
            }
            if($channel==='none'){$status='idle';$healthy=true;return ['status'=>$status,'channel'=>$channel];}
            if(VerificationWorker::publicRoot()!==$root){$status='inactive_runtime';return ['status'=>$status,'channel'=>$channel];}
            $green=$connect();if(!$green instanceof PDO)throw new RuntimeException('Green connection unavailable.');
            $end=min($deadline,microtime(true)+11.0);
            $result=$channel==='verification'?VerificationWorker::maintenance($green,Registry::CLUB,$end):SenderWorker::maintenance($green,Registry::CLUB,$end);
            $status=(string)($result['status']??'worker_error');
            if(!preg_match('/^[a-z_]{1,48}$/D',$status))$status='worker_error';
            $healthy=!in_array($status,['worker_error','inactive_runtime','deferred','budget_deferred','smtp_unavailable'],true);
            return ['status'=>$status,'channel'=>$channel];
        }catch(\Throwable){$status='worker_error';return ['status'=>$status,'channel'=>$channel];}
        finally{
            try{if(VerificationWorker::publicRoot()===$root)$lane->heartbeat(time(),$channel,$status,$healthy);}catch(\Throwable){}
            $lane->release();
        }
    }
}
