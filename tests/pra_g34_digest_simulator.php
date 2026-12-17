<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Simulation,DigestSimulator,MessageRenderer};
require __DIR__.'/pra_b3_v21611.php';
require_once dirname(__DIR__).'/server/emailalerts/src/DigestSimulator.php';
function must34(bool $yes,string $why):void{if(!$yes)throw new RuntimeException('FAIL G3.4 '.$why);}
$root=dirname(__DIR__);
$p=array_replace(Registry::defaults(),['frequency'=>'daily','timezone'=>'Europe/Luxembourg']);
$out=DigestSimulator::generate($db,'ALPHA',$p,$root,null,$now);
$registered=Simulation::run(array_replace($row,['preferences'=>$p]),$db,$now);
must34($out['result']['matches']===$registered['matches'],'same eligibility as subscribed member');
must34($out['message']!==null&&$out['message']['subject']==='Promote to King — Your daily recruitment digest','actual renderer');
must34($out['message']['text']===MessageRenderer::render('daily','alpha',$out['result']['matches'])['text'],'exact real body text');
must34(!str_contains($out['message']['html'],'#unsubscribe='),'no live token');
$db->exec("INSERT INTO p2k_g_player_clubs VALUES('123','opponent-201')");
$out=DigestSimulator::generate($db,'alpha',$p,$root,null,$now);
must34(!in_array('201',array_column($out['result']['matches'],'matchId'),true),'opposing member excluded');
$db->exec("UPDATE p2k_g_player_club_snapshots SET checked_at=0 WHERE chess_player_id='123'");
$out=DigestSimulator::generate($db,'alpha',$p,$root,null,$now);
must34(!$out['result']['matches']&&$out['message']===null,'unknown membership no fake email');
try{DigestSimulator::generate($db,'not-a-member',$p,$root,null,$now);throw new RuntimeException('Nonmember accepted');}catch(InvalidArgumentException){}
echo "PASS G3.4 standalone digest simulation, real rendering parity, opposing membership, missing data and no nonmember simulation\n";
