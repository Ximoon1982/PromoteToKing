<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,VerificationTransport as T,MemberReason as M};
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
require dirname(__DIR__).'/server/emailalerts/src/VerificationTransport.php';
require dirname(__DIR__).'/server/emailalerts/src/MessageRenderer.php';
function checkE(bool $v,string $why):void{if(!$v)throw new RuntimeException('FAIL E1 '.$why);}
function rejectE(callable $f,string $why):void{try{$f();}catch(InvalidArgumentException|RuntimeException){return;}throw new RuntimeException('FAIL E1 '.$why);}
function removeE(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)removeE($p.'/'.$n);rmdir($p);}else unlink($p);}
$before=M::odds([1500],[1500],1);checkE(abs($before-0.3125)<1e-12,'four trial win probability');
checkE(M::odds(array_fill(0,65,1500),array_fill(0,65,1500),65)===null,'bounded probability');
$lim=['minRating'=>0,'maxRating'=>0,'minimumPlayers'=>1,'maximumPlayers'=>1];$need=['priority'=>true,'below'=>false,'fitMode'=>'none','projectedOpponent'=>0];
$projection=M::project(['rosterComplete'=>true,'oursCount'=>1,'opponentCount'=>1,'oursRatings'=>[1500],'opponentRatings'=>[1500]],$lim,1800,$need);checkE(abs($projection['before']-.3125)<1e-12&&$projection['after']>$projection['before']+.05,'actual candidate projection');
checkE(M::project(['rosterComplete'=>true,'oursCount'=>1,'opponentCount'=>1,'oursRatings'=>[1500],'opponentRatings'=>[1500]],$lim,1800,array_replace($need,['fitMode'=>'portfolio']))===null,'no hypothetical portfolio odds');
checkE(str_contains(M::describe(['reason'=>'Lineup improvement','winOdds'=>['before'=>.42,'after'=>.51,'evidence'=>'complete-registration-v1']]),'42% to 51%'),'true odds delta');
checkE(!str_contains(M::describe(['reason'=>'Lineup improvement · projected score share +9.6 pp']),'%'),'historic score share not probability');
checkE(!str_contains(M::describe(['winOdds'=>['before'=>.40,'after'=>.45,'evidence'=>'complete-registration-v1']]),'%'),'strict threshold');
checkE(str_contains(M::describe(['reason'=>'Minimum lineup shortage','winOdds'=>['before'=>.1,'after'=>.9]]),'minimum'),'minimum precedence');
$m=['matchId'=>'900','name'=>'Match','reason'=>'Lineup improvement','winOdds'=>['before'=>.42,'after'=>.51,'evidence'=>'complete-registration-v1']];
$r=\P2K\EmailAlerts\MessageRenderer::render('daily','alpha',[$m]);
foreach(['html','text'] as $k)checkE(str_contains($r[$k],'42% to 51%')&&str_contains($r[$k],'https://www.promotetoking.org/'),'member-facing output and footer');
$cfg=['host'=>'smtp.example.invalid','port'=>465,'security'=>'tls','username'=>'sender@example.invalid','password'=>'fake-fixture-only','from'=>'sender@example.invalid','verification_enabled'=>true];
checkE(T::validate($cfg)['verification_enabled'],'TLS config');rejectE(fn()=>T::validate(array_replace($cfg,['port'=>25])),'no plaintext port');
$token=str_repeat('a',64);$r=T::message('alpha',$token);$mime=T::mime($cfg['from'],'private@example.invalid',$r);
checkE(str_contains($r['text'],'https://www.promotetoking.org/emailalerts/?verify=1#verify='.$token)&&str_contains($r['html'],'?verify=1#verify='.$token)&&str_contains($mime,'multipart/alternative'),'canonical fragment code and MIME');
rejectE(fn()=>T::mime($cfg['from'],"x@example.invalid\r\nBcc: other@example.invalid",$r),'envelope injection');
if(in_array('--pure',$argv,true)){echo "PASS E1 presentation and transport pure checks\n";exit;}
$tmp=sys_get_temp_dir().'/pra-e1-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $web=$tmp.'/web';$s=Registry::initialize($web);$s->planning();$s->setEnrollment(true,'admin');
 $root=Registry::privateRoot($web);checkE(T::ready($web)==='Not configured','default disabled');
 mkdir($root.'/transport',0700);file_put_contents($root.'/transport/smtp.json',json_encode($cfg));chmod($root.'/transport/smtp.json',0600);
 checkE(T::ready($web)==='Ready — manual pilot only','protected config');chmod($root.'/transport/smtp.json',0644);checkE(T::ready($web)==='Invalid configuration or permissions','reject public credential file');chmod($root.'/transport/smtp.json',0600);
 $now=time();$p=['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>'private@example.invalid','revision'=>'0'];
 $a='@pid:101';$b='@pid:102';$s->save($a,$p,'alpha');$s->save($b,$p,'beta');
 $s->requestVerification($a,$now);checkE($s->verificationStatus($a)['state']==='queued','request queued');rejectE(fn()=>$s->requestVerification($a,$now+1),'cooldown');
 $job=$s->claimVerification($a,$now+2);checkE($job['recipient']===$p['email']&&strlen($job['token'])===64,'CLI decrypts one address');
 checkE($s->claimVerification($a,$now+2)===null,'atomic single claim');rejectE(fn()=>$s->confirmVerification($a,$job['token'],$now+3),'not SMTP accepted yet');
 checkE($s->verificationStillCurrent($a,$job['revision'],$job['attempt'],$now+3),'current lease');
 $s->finishVerification($a,$job['attempt'],true,$now+4);
 rejectE(fn()=>$s->confirmVerification($b,$job['token'],$now+5),'cross-player token');rejectE(fn()=>$s->confirmVerification($a,$job['token'],$now+86403),'expiry');
 $s->confirmVerification($a,$job['token'],$now+5);checkE($s->own($a)['status']==='active'&&$s->own($a)['revision']===2,'single-use activation');rejectE(fn()=>$s->confirmVerification($a,$job['token'],$now+6),'replay');
 $s->save($a,array_replace($p,['email'=>'','revision'=>'2','frequency'=>'weekly']),'alpha');checkE($s->own($a)['status']==='active','unchanged address remains verified');
 $s->save($a,array_replace($p,['email'=>'replacement@example.invalid','revision'=>'3']),'alpha');checkE($s->own($a)['status']==='pending_verification','replacement requires verification');
 $s->requestVerification($b,$now);$j=$s->claimVerification($b,$now+2);$s->unsubscribe($b);checkE(!$s->verificationStillCurrent($b,$j['revision'],$j['attempt'],$now+3),'withdrawal revokes lease');$s->finishVerification($b,$j['attempt'],true,$now+4);rejectE(fn()=>$s->confirmVerification($b,$j['token'],$now+5),'withdrawal invalidates token');
 $s->requestVerification($a,$now+1000);$j=$s->claimVerification($a,$now+1001);$s->finishVerification($a,$j['attempt'],false,$now+1002);checkE($s->verificationStatus($a)['state']==='failed'&&$s->claimVerification($a,$now+1003)===null,'ambiguous failure never retries');
 $safe=json_encode([$s->list(),$s->history($a),$s->verificationCounts(),$s->verificationStatus($a)]);checkE(!str_contains($safe,$p['email'])&&!str_contains($safe,$job['token'])&&!str_contains($safe,'token_hash'),'safe projections');
 checkE(!Registry::diagnostics($web)['delivery_enabled'],'recruitment disabled');
 echo "PASS E1 request, single claim, receipt, expiry, identity, replay, withdrawal, preferences, private config, failure and privacy\n";
}finally{removeE($tmp);}
