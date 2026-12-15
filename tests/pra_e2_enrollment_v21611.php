<?php
declare(strict_types=1);
use P2K\EmailAlerts\Registry;
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
function mustEnroll(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL enrollment '.$why);}
function denyEnroll(callable $fn,string $why):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('FAIL enrollment '.$why);}
function cleanEnroll(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanEnroll($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-enrollment-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $web=$tmp.'/web';$s=Registry::initialize($web);$s->planning();$s->setEnrollment(true,'admin');
 $p=['frequency'=>'daily','critical'=>'1','category'=>'league','variants'=>['standard'],'all_times'=>true,'timezone'=>'Europe/Paris','consent'=>'1','email'=>'fixture@example.invalid','revision'=>'0'];
 $now=time();
 // The installed pre-onboarding release had no onboarding column.
 // Recreate that exact shape after populating historical state via the legacy save API.
 foreach(['101','102','103','104','105'] as $id)$s->save('@pid:'.$id,$p,'member'.$id);
 $s->requestVerification('@pid:101',$now-1000);$job=$s->claimVerification('@pid:101',$now-999);$s->finishVerification('@pid:101',$job['attempt'],true,$now-998);$s->confirmVerification('@pid:101',$job['token'],$now-997);
 $active=$s->own('@pid:101');
 $s->requestVerification('@pid:103',$now-1000);$job=$s->claimVerification('@pid:103',$now-999);$s->finishVerification('@pid:103',$job['attempt'],false,$now-998);
 $s->requestVerification('@pid:104',$now-1000);$job=$s->claimVerification('@pid:104',$now-999);$s->finishVerification('@pid:104',$job['attempt'],false,$now-998);
 $s->requestVerification('@pid:105',$now-1000);$sent=$s->claimVerification('@pid:105',$now-999);$s->finishVerification('@pid:105',$sent['attempt'],true,$now-998);
 $db=new PDO('sqlite:'.Registry::privateRoot($web).'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $db->exec("DELETE FROM pra_verification WHERE record_key='@pid:104'; ALTER TABLE subscriptions DROP COLUMN onboarding");
 unset($s);$s=Registry::open($web);
 mustEnroll($s->own('@pid:101')===$active,'existing active unchanged');
 mustEnroll(!$s->own('@pid:102')['configured']&&$s->own('@pid:102')['preferences']['timezone']==='Europe/Paris','pending preferences preserved as draft');
 mustEnroll(!$s->verificationDue($now),'worker still paused');
 $s->setVerificationWorker(true,'admin');
 mustEnroll($s->verificationDue($now),'migration backlog wakes worker');
 $s->initialVerificationBackfill($now);
 mustEnroll($s->verificationStatus('@pid:102')['state']==='queued','legacy unrequested pending queued once');
 mustEnroll($s->verificationStatus('@pid:103')['state']==='failed'&&$s->verificationStatus('@pid:104')===null&&$s->verificationStatus('@pid:105')['state']==='sent','no replay of previous attempts including pruned history');
 $s->initialVerificationBackfill($now+1);
 mustEnroll($s->verificationStatus('@pid:102')['requested']===$now,'no duplicate initial request');
 $s->confirmVerification('@pid:105',$sent['token'],$now);
 mustEnroll($s->own('@pid:105')['status']==='verified_unconfigured','existing sent token valid but explicit preferences required');
 $reg=['revision'=>'0','email'=>'new@example.invalid','consent'=>'1'];
 denyEnroll(fn()=>$s->save('@pid:106',array_replace($reg,['consent'=>'0']),'member106','register'),'explicit initial consent');
 mustEnroll($s->own('@pid:106')===null,'no orphan on rejected enrollment');
 $new=$s->save('@pid:106',$reg,'member106','register');
 mustEnroll($new['status']==='pending_verification'&&!$new['configured']&&$s->verificationStatus('@pid:106')['state']==='queued','atomic registration and initial request');
 denyEnroll(fn()=>$s->save('@pid:106',array_replace($p,['revision'=>'1','email'=>'']),'member106','configure'),'pre-verification configuration denied');
 denyEnroll(fn()=>$s->save('@pid:106',array_replace($reg,['revision'=>'1','email'=>'replacement@example.invalid']),'member106','register'),'cooldown blocks replacement');
 mustEnroll($s->own('@pid:106')===$new&&$s->verificationStatus('@pid:106')['revision']===1,'cooldown rolls back replacement and preserves original queued request');
 mustEnroll(!in_array('@pid:106',array_column($s->planningBatch('',100),'record_key'),true),'pending onboarding excluded from planning');
 $job=$s->claimVerification('@pid:106',$now+2);mustEnroll($job['recipient']===$reg['email'],'original encrypted recipient retained');
 $s->finishVerification('@pid:106',$job['attempt'],true,$now+3);$s->confirmVerification('@pid:106',$job['token'],$now+4);
 $verified=$s->own('@pid:106');
 mustEnroll($verified['status']==='verified_unconfigured'&&!$verified['configured'],'confirmation does not schedule');
 mustEnroll(!in_array('@pid:106',array_column($s->planningBatch('',100),'record_key'),true),'verified unconfigured excluded from planning');
 $s->membership('@pid:106',false);mustEnroll($s->own('@pid:106')['status']==='suspended_membership','suspend verified unconfigured');
 $s->membership('@pid:106',true);$verified=$s->own('@pid:106');mustEnroll($verified['status']==='verified_unconfigured','restore verified unconfigured');
 $input=array_replace($p,['revision'=>(string)$verified['revision'],'email'=>'']);unset($input['consent']);
 $configured=$s->save('@pid:106',$input,'member106','configure');
 mustEnroll($configured['status']==='active'&&$configured['configured']&&$configured['preferences']['frequency']==='daily','explicit configuration activates');
 mustEnroll(in_array('@pid:106',array_column($s->planningBatch('',100),'record_key'),true),'active configured planning eligibility');
 // Existing configured members may replace an address, preserving preferences.
 $replace=$s->save('@pid:101',['revision'=>(string)$active['revision'],'email'=>'changed@example.invalid','consent'=>'1'],'member101','register');
 mustEnroll($replace['status']==='pending_verification'&&$replace['configured']&&$replace['preferences']===$active['preferences'],'address replacement preserves prior explicit configuration');
 $job=$s->claimVerification('@pid:101',$now+5);$s->finishVerification('@pid:101',$job['attempt'],true,$now+6);$s->confirmVerification('@pid:101',$job['token'],$now+7);
 mustEnroll($s->own('@pid:101')['status']==='active','replacement verification restores active configuration');
 $s->unsubscribe('@pid:106');mustEnroll($s->own('@pid:106')['status']==='unsubscribed'&&!$s->own('@pid:106')['email_set'],'withdrawal still available');
 mustEnroll(!Registry::diagnostics($web)['delivery_enabled'],'recruitment disabled');
 echo "PASS E2 enrollment atomic initial queue, migration once-only, existing active/draft preservation, configuration gate, suspension, replacement rollback, planning exclusion and withdrawal\n";
}finally{cleanEnroll($tmp);}
