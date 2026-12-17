<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Simulation,Planner,MembershipPreparation};
use P2K\Green\PlayerClubMemberships as Clubs;
require __DIR__.'/pra_b3_v21611.php';
require_once dirname(__DIR__).'/server/emailalerts/src/Planner.php';
function must36(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL G3.6 '.$m);}
function clean36(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)clean36($p.'/'.$n);rmdir($p);}else unlink($p);}
function payload36(string ...$slugs):array{return ['clubs'=>array_map(static fn($s)=>['@id'=>'https://api.chess.com/pub/club/'.$s],$slugs)];}
$preferences=array_replace(Registry::defaults(),['frequency'=>'daily','timezone'=>'Asia/Tokyo']);
$old=Simulation::digestForMember($db,'alpha',$preferences,$now);
$calls=0;
$acquire=static function(string $url,?float $deadline)use(&$calls,$now):array{
    $calls++;must36($url==='https://api.chess.com/pub/player/alpha/clubs','exact target');
    return ['status'=>200,'json'=>payload36(Registry::CLUB,'opponent-201'),'observed_epoch'=>$now];
};
$test=Simulation::digestForMember($db,'alpha',$preferences,$now,$acquire);
must36($calls===0&&$test['matches']===$old['matches'],'fresh cache avoids network');
$db->exec("UPDATE p2k_g_player_club_snapshots SET checked_at=0 WHERE chess_player_id='123'");
$test=Simulation::digestForMember($db,'alpha',$preferences,$now,$acquire);
must36($calls===1&&$test['context']['clubMembershipFresh']&&str_contains($test['membershipAcquisition'],'2 clubs'),'stale snapshot refreshed and persisted');
must36(!in_array('201',array_column($test['matches'],'matchId'),true)&&count($test['matches'])>0,'opponent excluded after acquisition');
$memo=null;$auto=Simulation::run(array_replace($row,['preferences'=>$preferences]),$db,$now,null,false,null,$memo,$acquire,microtime(true)+5);
must36($calls===1&&$auto['matches']===$test['matches'],'subscriber and non-subscriber eligibility parity');
$db->exec("UPDATE p2k_g_player_club_snapshots SET checked_at=0 WHERE chess_player_id='123'");
$invalid=Simulation::digestForMember($db,'alpha',$preferences,$now,static fn()=>['status'=>200,'json'=>['clubs'=>[]]]);
must36(!$invalid['matches']&&str_contains($invalid['membershipAcquisition'],'Incomplete or invalid'),'incomplete response remains unresolved');
must36((int)$db->query("SELECT COUNT(*) FROM p2k_g_player_clubs WHERE chess_player_id='123'")->fetchColumn()===2,'invalid response preserves previous observations');
$db->exec("UPDATE p2k_g_player_club_snapshots SET retry_after=0");
$limited=Simulation::digestForMember($db,'alpha',$preferences,$now,static fn()=>['status'=>429,'json'=>null]);
must36(!$limited['matches']&&str_contains($limited['membershipAcquisition'],'HTTP 429'),'rate limit diagnostic');
$blocked=Simulation::digestForMember($db,'alpha',$preferences,$now,$acquire);
must36($calls===1&&str_contains($blocked['membershipAcquisition'],'429 cooldown'),'global cooldown prevents launch');
$db->exec("UPDATE p2k_g_player_club_snapshots SET retry_after=0,last_http_status=0");
$budget=Simulation::digestForMember($db,'alpha',$preferences,$now,$acquire,microtime(true)-1);
must36($calls===1&&str_contains($budget['membershipAcquisition'],'budget'),'deadline avoids launch');
$db->exec("DELETE FROM p2k_g_player_club_snapshots WHERE chess_player_id='123';DELETE FROM p2k_g_player_clubs WHERE chess_player_id='123'");
$tmp=sys_get_temp_dir().'/pra-g36-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
    $reg=Registry::initialize($tmp.'/web');$reg->setEnrollment(true,'admin');
    $reg->save('@pid:123',['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard','chess960'],'all_times'=>true,'timezone'=>'Asia/Tokyo','consent'=>'1','email'=>'member@example.invalid','revision'=>'0'],'alpha');
    $private=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $private->exec("UPDATE subscriptions SET status='active',consented_at='2026-12-01T00:00:00Z'");
    $planner=new Planner($reg,$db,$acquire);$ledger=$planner->ledger();
    $run=$planner->start('digest',[],'','scheduler',$now);
    $planner->step($run,$now,microtime(true)+5);
    must36($calls===2&&($ledger->counts($run)['planned']??0)===1,'actual automatic planner acquires missing membership and plans same slot');
    must36(Clubs::forPlayer($db,'123',$now)['fresh'],'complete acquisition is durable');
}finally{clean36($tmp);}
echo "PASS G3.6 common preparation, cache reuse, missing/stale acquisition, opposing membership, invalid payload, 429 cooldown, budget and automatic planning\n";
