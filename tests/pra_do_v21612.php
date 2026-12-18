<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Simulation,Planner,DigestSimulator,SenderWorker};
use P2K\Widgets\RecruitmentRadarGreenReadService as Radar;
require __DIR__.'/pra_b3_v21611.php';
require_once dirname(__DIR__).'/server/emailalerts/src/Planner.php';
require_once dirname(__DIR__).'/server/emailalerts/src/DigestSimulator.php';
require_once dirname(__DIR__).'/server/emailalerts/src/SenderWorker.php';
function doCheck(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL PRA-DO '.$m);}
function doClean(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)doClean($p.'/'.$n);rmdir($p);}else unlink($p);}
$p=Registry::defaults();$p['frequency']='daily';$p['timezone']='Asia/Tokyo';$p['critical']=true;
$legacy=$p;unset($legacy['digest_max_matches'],$legacy['digest_window_days']);
doCheck(Registry::preferences($legacy)===$p,'legacy fields default on save');
doCheck(Registry::digestOptions($legacy)===['digest_max_matches'=>10,'digest_window_days'=>7],'legacy read fallback');
foreach(['digest_max_matches','digest_window_days'] as $key){foreach([4,11,'5.0',5.5,[],null,true,'06','6x'] as $bad){try{Registry::preferences(array_replace($p,[$key=>$bad]));throw new RuntimeException('invalid option accepted');}catch(InvalidArgumentException){}}}
foreach(range(5,10) as $n)doCheck(Registry::preferences(array_replace($p,['digest_max_matches'=>(string)$n,'digest_window_days'=>(string)$n]))['digest_window_days']===$n,'integer preference roundtrip');
$db->exec('DELETE FROM p2k_g_matches; DELETE FROM p2k_g_match_players');
foreach(range(301,312) as $id)$put($id,['start_epoch'=>$now+3600+($id-301)*60]);
$put(320,['start_epoch'=>$now+5*86400]);$put(321,['start_epoch'=>$now+5*86400+1]);$put(322,['start_epoch'=>$now+7*86400]);$put(323,['start_epoch'=>$now+8*86400,'min_team_players'=>3]);$put(324,['start_epoch'=>$now+10*86400]);$put(325,['start_epoch'=>$now+10*86400+1]);$put(326,['start_epoch'=>$now]);
$shared=Radar::privateCatalog($db,Registry::CLUB,$now,10);
$ids=static fn(array $r)=>array_map('intval',array_column($r['matches'],'matchId'));
$short=array_replace($p,['digest_max_matches'=>5,'digest_window_days'=>5]);
$long=array_replace($p,['digest_max_matches'=>10,'digest_window_days'=>10]);
$run=static fn(array $pref,?array $catalog=null,bool $critical=false)=>Simulation::run(array_replace($row,['preferences'=>$pref]),$db,$now,$catalog,$critical);
$a=$run($short,$shared);$b=$run($long,$shared);$c=$run($legacy,$shared);
doCheck($a['counts']['total']===13&&$a['counts']['qualifying']===13&&$a['counts']['included']===5,'short window and cap');
doCheck($ids($a)===range(301,305),'equal priority earlier start wins');
doCheck($b['counts']['total']===17&&$b['counts']['included']===10&&in_array(323,$ids($b),true),'10-day shared catalogue and ranking before limit');
doCheck($c['counts']['total']===15&&count($c['matches'])===10,'default 7 days and 10 cap');
doCheck($a['context']['untilUtc']===gmdate(DATE_ATOM,$now+5*86400),'context real window');
doCheck($run($short)['matches']===$a['matches']&&$run($long)['matches']===$b['matches'],'shared planner and direct read parity');
$diag=array_column($b['diagnostics'],null,'matchId');doCheck($diag[324]['state']==='qualifying'&&!$diag[324]['included']&&!isset($diag[325]),'overflow stays qualifying, out of window not evaluated');
$critical=$run($short,$shared,true);doCheck($critical['counts']['total']===15&&count($critical['matches'])===15,'critical retains seven days and ignores digest cap');
$public=Radar::catalog($db,Registry::CLUB,'alpha',$now);doCheck(count($public['matches'])===15,'public radar remains seven days');
$sim=DigestSimulator::generate($db,'alpha',$long,dirname(__DIR__),null,$now);doCheck($sim['result']['matches']===$b['matches']&&$sim['message']!==null,'simulator uses real selection');
$tmp=sys_get_temp_dir().'/pra-do-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $reg=Registry::initialize($tmp.'/web');$reg->setEnrollment(true,'admin');
 $reg->save('@pid:123',$long+['consent'=>'1','email'=>'member@example.invalid','revision'=>'0'],'alpha');
 $private=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $private->exec("UPDATE subscriptions SET status='active',consented_at='2026-12-01T00:00:00Z'");
 $saved=$reg->own('@pid:123');doCheck($saved['preferences']['digest_window_days']===10&&$saved['preferences']['digest_max_matches']===10,'persisted options');
 $planner=new Planner($reg,$db);$ledger=$planner->ledger();$id=$planner->start('digest',[],'','scheduler',$now);$planner->step($id,$now,microtime(true)+20);
 $plans=$ledger->plans($id);doCheck(count($plans)===1&&$plans[0]['matches']===$b['matches'],'actual due planner applies custom selection');
 $reg->sender()->setMode('digest','production',[],'admin',$now);
 $plan=$plans[0];$plan['kind']='digest';$result=SenderWorker::revalidate($reg,$db,$plan,$now,microtime(true)+20);doCheck($result===$b['matches'],'day 8 match survives pre-send revalidation');
 $db->exec('UPDATE p2k_g_matches SET registration_locked=1 WHERE match_id=323');
 $result=SenderWorker::revalidate($reg,$db,$plan,$now,microtime(true)+20);doCheck(count($result)===9&&!in_array(323,array_map('intval',array_column($result,'matchId')),true),'revalidation only removes; no refill');
 $private->exec('UPDATE subscriptions SET revision=revision+1');doCheck(SenderWorker::revalidate($reg,$db,$plan,$now,microtime(true)+20)===[],'changed preference revision revokes old plan');
}finally{doClean($tmp);}
echo "PASS PRA-DO: validated defaults and six steps, per-recipient catalogue, exact boundaries, ranking/caps, critical and public isolation, simulator, persistence, scheduler and pre-send revision checks\n";
