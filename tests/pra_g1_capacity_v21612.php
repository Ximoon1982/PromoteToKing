<?php
declare(strict_types=1);
use P2K\EmailAlerts\{SmtpCapacity,Registry,VerificationTransport};
require dirname(__DIR__).'/server/emailalerts/src/SmtpCapacity.php';
require dirname(__DIR__).'/server/emailalerts/src/VerificationTransport.php';
function mustG(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL G1 '.$why);}
$dir=sys_get_temp_dir().'/pra-g1-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $path=$dir.'/test.sqlite';$db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $other=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $a=new SmtpCapacity($db,$dir);$b=new SmtpCapacity($other,$dir);$now=time();
    mustG($a->reserve('verification',$now,2),'verification reservation');
    mustG(!$b->reserve('recruitment',$now,2),'exclusive transport lock across workers');
    $a->release();
    mustG($b->reserve('recruitment',$now+10,2),'recruitment shares same budget');
    $b->release();
    $c=new SmtpCapacity($db,$dir);
    $s=$c->status($now+10,2);mustG($s['verification']===1&&$s['recruitment']===1&&$s['total']===2,'persistent counts for both lanes');
    mustG(!$c->reserve('verification',$now+3599,2),'rolling cap enforced');
    mustG($c->reserve('verification',$now+3600,2),'exact rolling boundary permits new work');
    $c->pause($now+3600);$c->release();
    mustG(!$a->available($now+7199,40)&&!$b->reserve('recruitment',$now+7199,40),'provider backoff persisted across lanes');
    mustG($a->reserve('recruitment',$now+7200,2),'backoff expires');$a->release();
    $cfg=['host'=>'smtp.pra.test','port'=>465,'security'=>'tls','username'=>'fixture','password'=>'fixture','from'=>'sender@example.invalid'];
    mustG(VerificationTransport::validate($cfg)['hourly_attempt_limit']===24,'default limit');
    mustG(VerificationTransport::validate($cfg+['hourly_attempt_limit'=>40])['hourly_attempt_limit']===40,'bounded configuration');
    foreach([0,41,'24',1.5] as $v){$failed=false;try{VerificationTransport::validate($cfg+['hourly_attempt_limit'=>$v]);}catch(RuntimeException){$failed=true;}mustG($failed,'invalid limit rejected');}
    echo "PASS G1 persistent shared rolling budget, exclusion lock, provider backoff and protected configuration\n";
}finally{foreach(glob($dir.'/*')?:[] as $p)unlink($p);rmdir($dir);}
