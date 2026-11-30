<?php
declare(strict_types=1);
require __DIR__.'/../server/team-points/src/bootstrap.php';
require __DIR__.'/../server/widgets/src/WidgetConfigStore.php';
use P2K\TeamPoints\LppmService;
use P2K\Widgets\WidgetConfigStore;
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$dir=sys_get_temp_dir().'/p2k-lppm-'.bin2hex(random_bytes(6));
$svc=new LppmService([], $dir);
$p=$svc->model('90d',strtotime('2026-11-29T21:00:00Z'));
check(count($p['clubs'])===50&&$p['known']===44,'seed coverage');
check(count(array_unique(array_column($p['clubs'],'avatar')))===50&&count(array_filter($p['clubs'],fn($c)=>str_starts_with($c['avatar'],'https://images.chesscomfiles.com/')))===50,'verified initial avatar URLs');
check(abs($p['own']['rate']-409.5)<.1,'seed rate');
check($p['next']['name']==='Team Romania','moving objective');
check($svc->model('30d')['next']['name']==='Let s Be Fair','trend changes objective');
check(WidgetConfigStore::normalize('club-progress',[])['upperReferenceMode']==='manual','manual default');
check(WidgetConfigStore::normalize('club-progress',[])['showTodayLine']===false,'today line off by default');
check(WidgetConfigStore::normalize('club-progress',['showTodayLine'=>true])['showTodayLine']===true,'today line option');
foreach(['showPointsAxis','showMonthlyAxis'] as $field){check(WidgetConfigStore::normalize('club-progress',[])[$field]===false,'axis default');check(WidgetConfigStore::normalize('club-progress',[$field=>true])[$field]===true,'axis option');try{WidgetConfigStore::normalize('club-progress',[$field=>'true']);throw new RuntimeException('invalid axis boolean accepted');}catch(InvalidArgumentException $e){}}
try{WidgetConfigStore::normalize('club-progress',['showTodayLine'=>'true']);throw new RuntimeException('invalid boolean accepted');}catch(InvalidArgumentException $e){}
check(WidgetConfigStore::normalize('club-progress',['upperReferenceMode'=>'lppm','lppmWindow'=>'6m'])['lppmWindow']==='6m','new config');
try{WidgetConfigStore::normalize('club-progress',['lppmWindow'=>'invalid']);throw new RuntimeException('invalid accepted');}catch(InvalidArgumentException $e){}
$html='<table>';foreach($p['clubs'] as $c){$html.='<tr><td>'.$c['rank'].'</td><td><a href="/club/'.$c['slug'].'"><img src="https://images.chesscomfiles.com/club-test.png">'.htmlspecialchars($c['name']).'</a></td><td>'.$c['wins'].' 50%</td><td>'.$c['draws'].' 10%</td><td>'.$c['losses'].' 40%</td><td>60%</td><td>'.($c['points']+100).'</td></tr>';}
$html.='</table>';
$now=strtotime($p['observed_at'])+21601;
try{
 $r=$svc->collect(microtime(true)+6,fn()=>$html,$now);
 check($r['status']==='collected','collect first');
 $q=$svc->model('90d',$now);check($q['snapshot_count']===2&&$q['own']['points']===$p['own']['points']+100,'independent observation');
 check($q['own']['rate_source']==='hybrid','rolling hybrid after first production sample');
 $seed=json_decode(file_get_contents(__DIR__.'/../server/team-points/resources/lppm-seed.json'),true)['seed'];
 $oldest=gmdate('Y-m-d',strtotime($seed['to'].'T00:00:00Z')-89*86400);
 $oldestPoints=0;foreach($seed['rows'] as $row)if($row[0]===$oldest&&$row[1]==='promote-to-king')$oldestPoints=$row[2];
 $fraction=($now-strtotime($p['observed_at']))/86400;
 $expected=($p['own']['rate']*90-$oldestPoints*$fraction+100)/90;
 check(abs($q['own']['rate']-$expected)<1e-8,'exact rolling boundary weight');
 check(abs($q['own']['rate_coverage']['official_days']-$fraction)<.001,'observed elapsed days');
 check($q['health']['last_success']===gmdate('c',$now)&&$q['health']['production_samples']===1,'production health');
 check($q['health']['next_due']===gmdate('c',$now+21600),'next due');
 check($q['own']['avatar']==='https://images.chesscomfiles.com/club-test.png','avatar');
 check($svc->collect(microtime(true)+6,fn()=>throw new RuntimeException('not due'),$now+60)['status']==='not_due','cadence');
 check($svc->collect(microtime(true)+6,fn()=>'<html>partial</html>',$now+21601)['status']==='failed','reject incomplete');
 check($svc->model('90d')['snapshot_count']===2,'last valid retained');
 check($svc->health($now+21601)['consecutive_failures']===1,'failure count');
 check($svc->collect(microtime(true)+6,fn()=>$html,$now+21602)['status']==='not_due','retry hold');
 // One exact six-hour observation every six hours through 7 days.
 for($i=2;$i<=29;$i++){
   $t=$now+21600*$i;
   $r=$svc->collect(microtime(true)+6,fn()=>$html,$t);
   check($r['status']==='collected','subsequent sample '.$i);
 }
 $q=$svc->model('7d',$now+29*21600);
 check($q['own']['rate_source']==='official'&&$q['own']['rate']===0.0,'complete observed window replaces seed');
 $end=$now+29*21600;
 check($q['health']['consecutive_failures']===0,'recovery clears failures');
 $queued=$svc->requestRefresh($end+60);
 check($queued['status']==='queued'&&$queued['health']['next_due']===gmdate('c',$end+1800),'manual queue cooldown');
 check($svc->requestRefresh($end+61)['status']==='already_queued','idempotent manual queue');
 check($svc->collect(microtime(true)+6,fn()=>throw new RuntimeException('unexpected network'),$end+1799)['status']==='not_due','no early network');
 $r=$svc->collect(microtime(true)+6,fn()=>$html,$end+1800);
 check($r['status']==='collected'&&$r['source']==='manual','manual queued sample');
 check($svc->health($end+1800)['pending_refresh_at']===null,'queue consumed');
 // Negative official corrections invalidate the contiguous hybrid rather than
 // being interpreted as sporting losses or zero activity.
 $negative=str_replace((string)($p['own']['points']+100),(string)($p['own']['points']-200),$html);
 $svc->collect(microtime(true)+6,fn()=>$negative,$end+1800+21600);
 check($svc->model('90d')['own']['rate_source']==='dma-seed-fallback','negative correction fallback');
 echo "PASS LPPM seed, rolling hybrid, qualified official rate, production health, queue cooldown and idempotence, failure recovery and correction protection\n";
}finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);if(is_dir($dir))rmdir($dir);}
