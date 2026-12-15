<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,MessageRenderer};
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
require dirname(__DIR__).'/server/emailalerts/src/MessageRenderer.php';
function mustQueue(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL queue '.$why);}
function denyQueue(callable $fn,string $why):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('FAIL queue '.$why);}
function cleanQueue(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanQueue($p.'/'.$n);rmdir($p);}else unlink($p);}
$match=['matchId'=>'900','name'=>'Fixture match','reason'=>'Minimum lineup shortage'];
$link='https://www.promotetoking.org/api/emailalerts/?unsubscribe=1#unsubscribe='.str_repeat('a',64);
$render=MessageRenderer::render('daily','alpha',[$match],'',[],$link);
mustQueue(str_contains($render['html'],$link)&&str_contains($render['text'],$link),'both formats have valid link');
$canonical=str_replace('/api/emailalerts/','/emailalerts/',$link);
$render=MessageRenderer::render('daily','alpha',[$match],'',[],$canonical);
mustQueue(str_contains($render['html'],$canonical)&&str_contains($render['text'],$canonical)&&str_contains($render['text'],MessageRenderer::MANAGE),'canonical mail links and legacy compatibility');
mustQueue(!str_contains(MessageRenderer::render('daily','alpha',[$match])['html'],'#unsubscribe='),'previews have no bearer');
denyQueue(fn()=>MessageRenderer::render('daily','alpha',[$match],'',[],'https://evil.invalid/'),'foreign link denied');
if(in_array('--pure',$argv,true)){echo "PASS queue renderer safe links and token-free previews\n";exit;}
$tmp=sys_get_temp_dir().'/pra-queue-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $web=$tmp.'/web';$s=Registry::initialize($web);$s->setEnrollment(true,'admin');$l=$s->planning();$d=$s->delivery();$now=time();
 $p=['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>'member@example.invalid','revision'=>'0'];
 $ids=range(101,116);
 foreach($ids as $id){$key='@pid:'.$id;$s->save($key,$p,'member'.$id);$s->requestVerification($key,$now-1000);$j=$s->claimVerification($key,$now-999);$s->finishVerification($key,$j['attempt'],true,$now-998);$s->confirmVerification($key,$j['token'],$now-997);}
 $s->save('@pid:117',$p,'pending');
 $s->save('@pid:118',['revision'=>'0','email'=>'pending@example.invalid','consent'=>'1'],'unconfigured','register');$j=$s->claimVerification('@pid:118',$now);$s->finishVerification('@pid:118',$j['attempt'],true,$now);$s->confirmVerification('@pid:118',$j['token'],$now);
 $item=static function(int $id,string $slot,int $due,array $matches,string $status='planned')use($s):array{$key='@pid:'.$id;return ['record_key'=>$key,'revision'=>$s->own($key)['revision'],'slot'=>$slot,'due'=>$due,'status'=>$status,'matches'=>$matches,'reason'=>'fixture','dedupe'=>$key.'|'.$slot];};
 $run=$l->begin('digest',[],'','scheduler',$now);$items=[];
 foreach(range(101,113) as $id)$items[]=$item($id,'daily:fixture1',$now-60,[$match]);
 $items[]=$item(114,'daily:fixture1',$now-86401,[$match]);$items[]=$item(115,'daily:fixture1',$now+60,[$match]);$items[]=$item(116,'daily:fixture1',$now-60,[]);
 $items[]=$item(117,'daily:fixture1',$now-60,[$match]);$items[]=$item(118,'daily:fixture1',$now-60,[$match]);
 $l->commitBatch($run,'','@pid:118',$items,0,0,true,$now);
 mustQueue($d->stageRun($run,'admin',$now)===13,'only due current nonempty configured plans staged');
 mustQueue($d->stageRun($run,'admin',$now)===0,'idempotent');
 mustQueue($d->counts($now)['held']===13&&count($d->page(1,$now)['rows'])===10&&count($d->page(2,$now)['rows'])===3,'10-entry pages');
 $preview=$l->begin('digest_preview',[],'','admin',$now);$l->commitBatch($preview,'','@pid:101',[$item(101,'preview',$now,[$match],'preview_active')],0,0,true,$now);
 denyQueue(fn()=>$d->stageRun($preview,'admin',$now),'preview never stages');
 $critical=$l->begin('critical',['900'],'fixture','admin',$now);$ci=$item(102,'critical',$now,[$match],'candidate');$ci['dedupe']=null;$l->commitBatch($critical,'','@pid:102',[$ci],0,0,true,$now);
 denyQueue(fn()=>$d->stageRun($critical,'admin',$now),'unapproved critical denied');
 $l->approve($critical,'admin',$now);denyQueue(fn()=>$d->stageRun($critical,'admin',$now),'unfinished review denied');
 $cp=$l->plans($critical)[0];$l->commitReview($critical,0,(int)$cp['id'],[['id'=>(int)$cp['id'],'status'=>'planned','matches'=>[$match],'reason'=>'fixture']],true,$now);
 mustQueue($d->stageRun($critical,'admin',$now)===1,'authorized critical staged');
 denyQueue(fn()=>$d->stageRun($critical,'admin',$now+3601),'old approval denied');
 mustQueue($d->cancelRun($critical,'admin',$now)===1&&$d->stageRun($critical,'admin',$now)===0,'cancelled entry cannot re-stage');
 $key='@pid:101';$old=$s->own($key);$url=$s->unsubscribeLink($key,$old['revision']);$token=substr($url,-64);
 $updated=$s->save($key,array_replace($p,['revision'=>(string)$old['revision'],'email'=>'','frequency'=>'weekly']),'member101','configure');
 mustQueue($s->unsubscribeLink($key,$updated['revision'])===$url,'preferences do not revoke unsubscribe');
 mustQueue($d->counts($now)['held']===12,'revision cancels held plan');
 $run2=$l->begin('digest',[],'','scheduler',$now);$l->commitBatch($run2,'',$key,[$item(101,'weekly:fixture2',$now-30,[$match])],0,0,true,$now);mustQueue($d->stageRun($run2,'admin',$now)===1,'fresh plan staged');
 mustQueue(!$s->unsubscribeWithToken(str_repeat('b',64)),'invalid token ignored');
 mustQueue($s->unsubscribeWithToken($token)&&$s->own($key)['status']==='unsubscribed'&&!$s->own($key)['email_set'],'anonymous withdrawal clears address');
 mustQueue(!$s->unsubscribeWithToken($token)&&$d->counts($now)['held']===12,'replay harmless and fresh held plan cancelled');
 $key='@pid:102';$old=$s->own($key);$oldToken=substr($s->unsubscribeLink($key,$old['revision']),-64);
 $s->save($key,['revision'=>(string)$old['revision'],'email'=>'replacement@example.invalid','consent'=>'1'],'member102','register');
 mustQueue(!$s->unsubscribeWithToken($oldToken),'replacement revokes old address link');
 $j=$s->claimVerification($key,time());$s->finishVerification($key,$j['attempt'],true,time());$s->confirmVerification($key,$j['token'],time());
 $newToken=substr($s->unsubscribeLink($key,$s->own($key)['revision']),-64);mustQueue($newToken!==$oldToken,'replacement token distinct');
 $l->startReview($run,'admin',$now);mustQueue($d->counts($now)['held']===0,'review invalidates held run');
 $run3=$l->begin('digest',[],'','scheduler',$now);$l->commitBatch($run3,'','@pid:103',[$item(103,'daily:fixture3',$now-30,[$match])],0,0,true,$now);mustQueue($d->stageRun($run3,'admin',$now)===1,'new held plan');
 mustQueue($d->counts($now+86401)['expired']===1&&$d->stageRun($run3,'admin',$now+86401)===0,'expired plan no longer held');
 $safe=json_encode([$d->page(1,$now),$d->page(2,$now),$s->history('@pid:101'),$s->list()]);
 mustQueue(!str_contains($safe,$token)&&!str_contains($safe,$newToken)&&!str_contains($safe,'@example.invalid')&&!str_contains($safe,'token_hash'),'safe projections');
 $db=new PDO('sqlite:'.Registry::privateRoot($web).'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $q=$db->query('SELECT token_hash FROM pra_unsubscribe_tokens');mustQueue($q->fetchColumn()===hash('sha256',$newToken),'digest only');
 mustQueue(!Registry::diagnostics($web)['delivery_enabled'],'sending stays disabled');
 echo "PASS E2 held queue authorization, due window, pagination, dedupe, cancellation, expiry, anonymous unsubscribe, address rotation, privacy and disabled sending\n";
}finally{cleanQueue($tmp);}
