<?php
declare(strict_types=1);
use P2K\EmailAlerts\{SmtpCapacity,VerificationTransport};
require dirname(__DIR__).'/server/emailalerts/src/SmtpCapacity.php';
require dirname(__DIR__).'/server/emailalerts/src/VerificationTransport.php';
function must3(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL G3 '.$m);}
$dir=sys_get_temp_dir().'/pra-g3-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $db=new PDO('sqlite:'.$dir.'/test.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE pra_smtp_capacity(id INTEGER PRIMARY KEY,paused_until INTEGER NOT NULL);INSERT INTO pra_smtp_capacity VALUES(1,0);CREATE TABLE pra_smtp_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT NOT NULL,attempted INTEGER NOT NULL)");
    $now=strtotime('2026-12-15 00:00:00 UTC');
    $db->prepare("INSERT INTO pra_smtp_attempts(kind,attempted) VALUES('verification',?)")->execute([$now-1]);
    $c=new SmtpCapacity($db,$dir);$cfg=VerificationTransport::validate(['host'=>'smtp.pra.test','port'=>465,'security'=>'tls','username'=>'fixture','password'=>'fixture','from'=>'sender@example.invalid']);
    must3($c->profile($cfg,$now)['limit']===24&&!$c->profile($cfg,$now)['fast'],'G2 fallback unchanged');
    must3($c->performance($now,24)['legacy_unknown']===1&&$c->performance($now,24)['accepted_total']===0,'no fabricated legacy outcomes');
    $day='2026-12-01';$start=strtotime('2026-12-02 00:00:00 UTC');
    foreach([[0,40,50],[8,40,100],[10,80,100],[15,80,400],[17,320,400],[31,320,500],[33,400,500]] as [$age,$safe,$provider]){
        $t=$start+$age*86400;$p=SmtpCapacity::tiers($day,$t);
        must3($p['safe']===$safe&&$p['provider']===$provider,'documented delayed tier '.$age);
        if(in_array($age,[10,17,33],true))must3(SmtpCapacity::tiers($day,$t-1)['safe']<$safe,'exact two-day delayed boundary '.$age);
    }
    $c->configure($cfg,$day,70,$now,'admin');$p=$c->profile($cfg,$now);
    must3($p['fast']&&$p['safe']===80&&$p['limit']===70,'admin ceiling');
    must3(!$c->profile(array_replace($cfg,['username'=>'replacement']),$now)['fast'],'changed mailbox invalidates automatic profile');
    must3($c->reserve('verification',$now,70,false,'verification',$cfg,$p['policy_key']),'manual shares policy cap');
    $c->outcome(true,$now);$c->release();
    must3($c->performance($now,70)['accepted']['verification']===1,'actual accepted outcome count');
    $c->configure($cfg,$day,80,$now,'admin');
    must3(!$c->reserve('verification',$now,70,false,'verification',$cfg,$p['policy_key']),'stale policy rejected atomically');
    $p=$c->profile($cfg,$now);must3($c->reserve('recruitment',$now,$p['limit'],false,'critical',$cfg,$p['policy_key']),'current policy');
    $c->pause($now);$c->release();
    must3(!$c->available($now+3599,80)&&$c->profile($cfg,$now+3600)['limit']===40,'backoff plus capacity reduction');
    must3($c->profile($cfg,$now+86400)['penalty_steps']===1,'idle does not restore quota');
    $p=$c->profile($cfg,$now+86400);must3($c->reserve('verification',$now+86400,$p['limit'],false,'verification',$cfg,$p['policy_key']),'recovery probe');
    $c->outcome(true,$now+86400);$c->release();
    must3($c->profile($cfg,$now+86400)['penalty_steps']===0,'successful acceptance after 24h restores one step');
    $c->disable($now+86401,'admin');must3(!$c->profile($cfg,$now+86401)['fast'],'explicit fallback restored');
    // Accelerated clock; 1200 mixed reservations across three hours at the
    // maximum mature tier. This tests the real durable reservation mechanism,
    // not external SMTP or production hosting throughput.
    $t=$now+40*86400;$c->configure($cfg,$day,400,$t,'admin');$p=$c->profile($cfg,$t);
    must3($p['limit']===400,'mature maximum');
    $n=0;foreach([40,80,320,400] as $limit){$sum=0;for($m=0;$m<60;$m++){$a=SmtpCapacity::minuteAllowance($m*60,$limit);must3($a<=7,'bounded batch');$sum+=$a;}must3($sum===$limit,'distributed hour quota '.$limit);}
    for($m=0;$m<180;$m++){
        $at=$t+$m*60+2;$quota=SmtpCapacity::minuteAllowance($at,400);
        for($i=0;$i<$quota;$i++){
            $kind=$n%11===0?'verification':'recruitment';$msg=$kind==='verification'?'verification':($n%3===0?'critical':'digest');
            must3($c->reserve($kind,$at,400,true,$msg,$cfg,$p['policy_key']),'real paced reservation '.$n);
            if($n%13!==0)$c->outcome(true,$at);
            $c->release();$n++;
        }
        must3(!$c->reserve('recruitment',$at,400,true,'digest',$cfg,$p['policy_key']),'minute quota never exceeded');
        must3($c->status($at,400)['total']<=400,'rolling hour never exceeded');
    }
    must3($n===1200,'1200 mixed reservations');
    $last=$t+179*60+2;$s=$c->performance($last,400);
    must3($s['total']===400&&$s['accepted_reservations']+$s['other']+$s['legacy_unknown']===400&&count($s['hours'])===24,'rolling outcome accounting and hourly buckets');
    $e=$c->estimate($last,40,true,40,1200,21600);
    must3($e['at_risk']>0&&$e['deliverable']<240,'real quota and priority expiry warning');
    must3(!str_contains(json_encode($s),'sender@example.invalid'),'redacted statistics');
    echo "PASS G3 delayed IONOS tiers, conservative migration, mailbox and policy binding, quota penalty/recovery, actual outcome counts, 1200 mixed paced reservations and expiry estimation\n";
}finally{foreach(glob($dir.'/*')?:[] as $p)unlink($p);rmdir($dir);}
