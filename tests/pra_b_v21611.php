<?php
declare(strict_types=1);
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
require dirname(__DIR__).'/server/emailalerts/src/Identity.php';
require dirname(__DIR__).'/server/emailalerts/src/Simulation.php';
use P2K\EmailAlerts\{Registry,Identity};
use P2K\Widgets\RecruitmentNeed;
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
function fails(callable $fn):void{try{$fn();}catch(Throwable){return;}throw new RuntimeException('Unexpected success');}
function clean(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)clean($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-b-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $s=Registry::initialize($tmp.'/web');$s->setEnrollment(true,'admin');
 $p=['frequency'=>'weekly','category'=>'league','variants'=>['standard'],'all_times'=>true,'timezone'=>'Europe/Luxembourg','consent'=>'1','email'=>'migrate@example.invalid','revision'=>'0'];
 $old=$s->save('original',$p);$s->save('ambiguous',$p);
 $root=Registry::privateRoot($tmp.'/web');$db=new PDO('sqlite:'.$root.'/registry/subscriptions.sqlite');$key=file_get_contents($root.'/keys/email-v1.key');
 // Reconstruct the actual pre-upgrade schema (v1 ciphertext and history remain).
 unset($s);$db->exec('DROP INDEX subscriptions_identity; ALTER TABLE subscriptions DROP COLUMN resume_status; ALTER TABLE subscriptions DROP COLUMN display_username; ALTER TABLE subscriptions DROP COLUMN player_id');
 $s=Registry::open($tmp.'/web');ok($s->enrollmentEnabled(),'enrollment lost');
 $identity=['player_id'=>'123','username'=>'original','aliases'=>['original'=>time()-86400]];
 $id=$s->bind($identity);ok($id==='@pid:123','wrong key');
 $bound=$s->own($id);ok($bound['player_id']==='123'&&$bound['preferences']===$old['preferences']&&$bound['consented_at']===$old['consented_at']&&$bound['status']==='pending_verification','migration lost preferences');
 ok($s->own('original')===null&&count($s->history($id))===2,'legacy row/history not transferred');
 $cipher=$db->query("SELECT email_cipher FROM subscriptions WHERE player_id='123'")->fetchColumn();
 $bytes=base64_decode(substr($cipher,3),true);
 ok(str_starts_with($cipher,'v2:')&&sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes,24),Registry::CLUB."\0".$id."\0v2",substr($bytes,0,24),$key)===$p['email'],'migration encryption');
 $identity['username']='renamed';$identity['aliases']['renamed']=time();$s->bind($identity);
 ok($s->own($id)['username']==='renamed'&&$db->query("SELECT email_cipher FROM subscriptions WHERE player_id='123'")->fetchColumn()===$cipher,'rename changed recipient cipher');
 $s->membership($id,false);ok($s->own($id)['status']==='suspended_membership','suspension');
 $s->membership($id,true);ok($s->own($id)['status']==='pending_verification','restoration lost pending status');
 $s->unsubscribe($id);$s->membership($id,false);$s->membership($id,true);ok($s->own($id)['status']==='unsubscribed','unsubscribe reversed');
 $s->save('@pid:124',$p,'original');ok($s->own('@pid:124')['username']==='original'&&$s->own($id)['username']==='renamed','name reuse');
 fails(fn()=>$s->bind(['player_id'=>'125','username'=>'ambiguous','aliases'=>['ambiguous'=>null]]));ok($s->own('ambiguous')['email_set'],'ambiguous migration lost address');
 ok(!str_contains(json_encode([$s->list(),$s->history($id)]),$p['email']),'address leak');
 ok(Identity::sessionId(['oauth_claims'=>['user_id'=>123]])==='123','session ID');
 fails(fn()=>Identity::sessionId(['oauth_claims'=>['user_id'=>123],'oauth_profile'=>['player_id'=>124]]));
 $m=['category'=>'league','startTime'=>time()+3600];
 $d=['verified'=>true,'locked'=>false,'rules'=>'chess','minRating'=>0,'maxRating'=>1800,'maximumPlayers'=>2,'minimumPlayers'=>2,'oursCount'=>2,'oursRatings'=>[1400,1300],'opponentRatings'=>[1600,1500]];
 $n=RecruitmentNeed::evaluate($m,$d,1750,time(),true);ok($n['priority']&&$n['full']&&$n['strengthen']&&$n['gain']>0,'full league improvement');
 ok(!RecruitmentNeed::evaluate($m,$d,1200,time(),true)['priority'],'lower reserve recommended');
 ok(!RecruitmentNeed::evaluate($m,$d,1900,time(),true)['eligible'],'rating cap');
 ok(!RecruitmentNeed::evaluate($m,array_replace($d,['locked'=>true]),1750,time(),true)['eligible'],'locked');
 ok(!RecruitmentNeed::evaluate($m,array_replace($d,['alreadyRegistered'=>true]),1750,time(),true)['priority'],'registered');
 ok(RecruitmentNeed::seconds('1/259200')===259200,'time control');
 echo "PASS true legacy schema migration, authenticated ciphertext rebinding, stable rename and history, membership suspend/restore, permanent withdrawal, reused username, ambiguous transfer blocked, ID conflict, full-team recruitment eligibility\n";
}finally{clean($tmp);}
