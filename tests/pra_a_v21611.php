<?php
declare(strict_types=1);
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
use P2K\EmailAlerts\Registry;
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
function fails(callable $fn,string $why):void{try{$fn();}catch(Throwable){return;}throw new RuntimeException($why);}
function clean(string $p):void{if(is_dir($p)&&!is_link($p)){foreach(array_diff(scandir($p),['.','..']) as $n)clean($p.'/'.$n);rmdir($p);}elseif(file_exists($p)||is_link($p))unlink($p);}
$tmp=sys_get_temp_dir().'/pra-test-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $web=$tmp.'/web';$root=Registry::privateRoot($web);$email='private-test-1@example.invalid';$replacement='private-test-2@example.invalid';
 ok(!Registry::diagnostics($web)['storage_ready']&&!file_exists($root),'read created storage');
 $s=Registry::initialize($web);ok(!$s->enrollmentEnabled(),'enrollment not paused');
 $p=['frequency'=>'weekly','category'=>'league','variants'=>['standard','chess960'],'all_times'=>false,'time_controls'=>['1','3'],'timezone'=>'Europe/Luxembourg','consent'=>'1','email'=>$email,'revision'=>'0'];
 fails(fn()=>$s->save('alpha',$p),'paused save allowed');
 $s->setEnrollment(true,'admin');
 foreach([['consent'=>'0'],['email'=>"x@y.org\r\nBcc: other@y.org"],['timezone'=>'Not/Real'],['variants'=>[]],['time_controls'=>['99']],['time_controls'=>[]],['variants'=>[['bad']]]] as $invalid)fails(fn()=>$s->save('alpha',array_replace($p,$invalid)),'invalid request accepted');
 $row=$s->save('Alpha',$p);ok($row['status']==='pending_verification'&&$row['revision']===1&&$row['email_set'],'incorrect pending status');
 ok($s->own('beta')===null,'identity isolation');
 $dbPath=$root.'/registry/subscriptions.sqlite';$keyPath=$root.'/keys/email-v1.key';
 ok((fileperms($keyPath)&0777)===0600&&(fileperms($dbPath)&0777)===0600,'file permissions');
 $key=file_get_contents($keyPath);$db=new PDO('sqlite:'.$dbPath);
 $cipher=$db->query('SELECT email_cipher FROM subscriptions')->fetchColumn();
 $raw=base64_decode(substr($cipher,3),true);$nonce=substr($raw,0,24);
 ok(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),Registry::CLUB."\0alpha\0v1",$nonce,$key)===$email,'encryption roundtrip');
 ok(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),Registry::CLUB."\0beta\0v1",$nonce,$key)===false,'AAD not bound');
 fails(fn()=>$s->save('alpha',$p),'stale revision accepted');
 $s->save('alpha',array_replace($p,['revision'=>'1','email'=>'','frequency'=>'critical']));
 ok($db->query('SELECT email_cipher FROM subscriptions')->fetchColumn()===$cipher,'blank email replaced existing');
 $row=$s->save('alpha',array_replace($p,['revision'=>'2','email'=>$replacement]));
 ok($row['revision']===3&&$db->query('SELECT email_cipher FROM subscriptions')->fetchColumn()!==$cipher,'replacement not encrypted');
 $s->save('beta',array_replace($p,['email'=>'beta@example.invalid']));
 ok($s->list()['total']===2&&$s->list('alpha')['total']===1,'list/search');
 ok($s->list('',2,1)['rows'][0]['username']==='beta','pagination');
 $history=$s->history('alpha');ok(count($history)===3&&$history[0]['kind']==='email_changed_pending_verification'&&$history[1]['after']['preferences']['frequency']==='critical','history');
 $all=json_encode([$s->list(),$history,$s->own('alpha'),Registry::diagnostics($web)]);
 foreach([$email,$replacement,$cipher,'email_cipher','email-v1.key'] as $secret)ok(!str_contains($all,$secret),'private value leaked');
 ok(!str_contains(file_get_contents($dbPath),$email)&&!str_contains(file_get_contents($dbPath),$replacement),'plaintext stored');
 $s->setEnrollment(false,'admin');$s->unsubscribe('alpha');$s->unsubscribe('alpha');
 ok($s->own('alpha')['status']==='unsubscribed'&&!$s->own('alpha')['email_set']&&count($s->history('alpha'))===4,'withdrawal failed');
 ok($db->query("SELECT email_cipher FROM subscriptions WHERE username='alpha'")->fetchColumn()===null,'cipher retained');
 $s->setEnrollment(true,'admin');$s->save('alpha',array_replace($p,['revision'=>'4','email'=>$email]));
 ok($s->history('alpha')[0]['kind']==='resubscribed_pending_verification','resubscribe history');
 ok(Registry::open($web)->counts()['pending_verification']===2,'persistence');
 ok(!Registry::diagnostics($web)['delivery_enabled'],'delivery enabled');
 rename($keyPath,$keyPath.'.lost');fails(fn()=>Registry::initialize($web),'lost key silently regenerated');rename($keyPath.'.lost',$keyPath);
 ok(hash_equals($key,file_get_contents($keyPath)),'key changed');
 echo "PASS encrypted registry, AAD, permissions, consent, validation, identity isolation, paging, redacted history, revision checks, unsubscribe/resubscribe, disabled delivery and lost-key fail-closed\n";
}finally{clean($tmp);}
