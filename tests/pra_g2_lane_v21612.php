<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,DeliveryLane};
require dirname(__DIR__).'/server/emailalerts/src/DeliveryLane.php';
function mustL(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL G2 '.$m);}
function cleanL(string $p):void{if(is_dir($p)&&!is_link($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanL($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-g2-'.bin2hex(random_bytes(6));mkdir($tmp,0700);$root=$tmp.'/root';mkdir($root,0700);$dir=Registry::privateRoot($root);mkdir($dir,0700);
try{
    $now=time();
    mustL(!DeliveryLane::status($root,$now)['active'],'no heartbeat preserves fallback');
    $old=DeliveryLane::acquire($root,false,$now);mustL($old!==null,'fallback owns lane');
    mustL(DeliveryLane::acquire($root,true,$now)===null,'dedicated cannot overlap fallback');$old->release();
    $new=DeliveryLane::acquire($root,true,$now);mustL($new!==null,'dedicated acquires lane');
    mustL(DeliveryLane::acquire($root,false,$now)===null&&DeliveryLane::acquire($root,true,$now)===null,'mutual exclusion even before heartbeat');
    $new->heartbeat($now,'recruitment','smtp_accepted',true);$new->release();
    mustL(DeliveryLane::status($root,$now+179)['active']&&DeliveryLane::acquire($root,false,$now+179)===null,'fresh heartbeat suppresses fallback');
    $old=DeliveryLane::acquire($root,false,$now+180);mustL($old!==null,'stale heartbeat restores fallback at exact boundary');$old->release();
    $new=DeliveryLane::acquire($root,true,$now+181);$new->heartbeat($now+181,'none','worker_error',false);$new->release();
    $old=DeliveryLane::acquire($root,false,$now+181);mustL($old!==null,'unhealthy tick does not suppress fallback');$old->release();
    $p=$dir.'/smtp-worker-heartbeat.json';$state=json_decode(file_get_contents($p),true);$state['healthy']=true;$state['release']=str_repeat('a',64);file_put_contents($p,json_encode($state));
    mustL(!DeliveryLane::status($root,$now+181)['active'],'old release heartbeat ignored');
    mustL(DeliveryLane::tick($root,static function(){throw new RuntimeException('must not connect');},microtime(true)+15)['status']==='inactive_runtime','nonpromoted worker cannot dispatch');
    $s=Registry::initialize($root);$s->sender();$s->verificationWorkerState();
    $db=new PDO('sqlite:'.$dir.'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    mustL($s->automaticDeliveryDue($now),'fresh state is due');
    $db->exec('UPDATE pra_sender_clock SET last_attempt='.$now);
    mustL(!$s->automaticDeliveryDue($now+299)&&$s->automaticDeliveryDue($now+300),'recruitment clock blocks both automatic lanes for five minutes');
    $db->exec('UPDATE pra_verification_worker SET last_attempt='.($now+301));
    mustL(!$s->automaticDeliveryDue($now+600)&&$s->automaticDeliveryDue($now+601),'verification clock blocks both automatic lanes for five minutes');
    echo "PASS G2 automatic lane mutual exclusion, heartbeat ownership, stale/unhealthy fallback, release isolation and shared automatic cadence\n";
}finally{cleanL($tmp);}
