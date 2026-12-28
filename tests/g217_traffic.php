<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/server/shared/TrafficAnalytics.php';
use P2K\Shared\TrafficAnalytics;
function checkG(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function rmG(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)rmG($p.'/'.$n);rmdir($p);}else unlink($p);}
$root=sys_get_temp_dir().'/p2k-g-'.bin2hex(random_bytes(6));mkdir($root.'/data',0700,true);
file_put_contents($root.'/data/server-config.json','{"trafficAnalyticsSecret":"qualification-only"}');
$server=['REMOTE_ADDR'=>'192.0.2.1','HTTP_USER_AGENT'=>'Mozilla/5.0 Firefox/120','HTTP_HOST'=>'p2k.test'];
$paths=['/','/app/dashboard/daily','/app/dashboard/live','/app/hall/live','/app/insights/matches','/guides/','/guides/concept','/guides/concept','/api/guides/?guide=concept','/emailalerts/?token=secret','/trophies/index.html','/recap2026/private-user','/assets/recap/?member=private-user','/guides/secret-user','/app/private-user'];
try{
 foreach($paths as $i=>$path){
  $payload=['event'=>'pageview','path'=>$path,'visit_key'=>str_repeat('a',32),'view_id'=>str_pad(dechex($i+1),32,'0',STR_PAD_LEFT)];
  checkG(TrafficAnalytics::record($root,$payload,$server)['recorded'],'missing event '.$path);
 }
 checkG(!TrafficAnalytics::record($root,$payload,$server+['HTTP_DNT'=>'1'])['recorded'],'DNT recorded');
 $r=TrafficAnalytics::report($root,7);
 $s=array_column($r['surface_pages'],'count','name');
 $g=array_column($r['guide_pages'],'count','name');
 $d=array_column($r['dashboard_pages'],'count','name');
 checkG($r['summary']['pageviews']===count($paths),'page view totals');
 checkG($s['/']===1&&$s['/app/']===5&&$s['/guides/']===5&&$s['/emailalerts/']===1&&$s['/trophies/']===1&&$s['/recap2026/']===2,'surface grouping');
 checkG($g['/guides/concept']===2&&$g['/guides/']===3&&count($d)===4,'section breakdown');
 checkG(!str_contains(json_encode($r),'private-user')&&!str_contains(json_encode($r),'secret-user'),'private paths retained');
}finally{rmG($root);}
$base=dirname(__DIR__);
foreach(['api/guides/index.php','api/emailalerts/index.php','trophies/index.html','assets/recap/index.html'] as $p)checkG(str_contains(file_get_contents($base.'/'.$p),'data-p2k-traffic-page'),'no collector marker '.$p);
$concept=file_get_contents($base.'/server/guides/src/concept.php');
foreach(['/matchassistant/','/trophies/','/app/?page=hall','https://www.chess.com/clubs/forum/view/list-of-open-matches','two days per move','three days per move'] as $link)checkG(str_contains($concept,$link),'missing concept link or rule '.$link);
foreach(['?ui=v1','?assistant=1','forum/view/p2k-hall-of-fame','announcements/view/team-members-ranking-and-performance-awards','announcements/view/introducing-p2k-top-players-intra-ranks-tournaments'] as $link)checkG(!str_contains($concept,$link),'outdated concept link '.$link);
echo "PASS G traffic classification and privacy, guide links and tournament rules\n";
