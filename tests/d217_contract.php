<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require_once $root.'/server/team-points/src/OAuthSession.php';
require_once $root.'/server/shared/TrafficAnalytics.php';
function mustD(bool $ok,string $m):void {if(!$ok)throw new RuntimeException($m);}
$oauth=new ReflectionClass(P2K\TeamPoints\OAuthSession::class);
$safe=$oauth->getMethod('safeReturn');$with=$oauth->getMethod('withOAuthResult');
foreach ([
 '/app/?page=hall&hall=live',
 '/app/?page=my-space&tab=guides&guide=dashboard',
 '/app/?view=admin&adminCategory=team',
 '/matchassistant/?variant=chess960',
 '/FindMatch.htm?name=example',
 '/recap2026/ximoon','/emailalerts/?verify=1',
 '/ui-v2.html?ui=v4&page=hall','/?ui=v2','/index.html?ui=v1',
] as $target) {
 mustD($safe->invoke(null,$target)===$target,'Explicit return lost '.$target);
 mustD($with->invoke(null,$target,'success')===$target.(str_contains($target,'?')?'&':'?').'oauth_result=success','Callback return lost '.$target);
}
mustD($safe->invoke(null,'/index.html?oauth=1&oauth_result=error#find')==='/index.html#find','Legacy tab lost');
mustD($with->invoke(null,'/index.html?ui=v1#find','success')==='/index.html?ui=v1&oauth_result=success#find','Fragment not preserved');
foreach(['','//example.org','https://example.org','/\\example.org','/%5Cexample.org','/%2Fexample.org',"/app/\r\nX-Test: hi"] as $bad) {
 mustD($safe->invoke(null,$bad)==='/app/','Unsafe return accepted');
 mustD($with->invoke(null,$bad,'error')==='/app/?oauth_result=error','Unsafe callback accepted');
}
$checks=[
 'api/emailalerts/index.php'=>['href="/app/"','/app/?page=administration','/app/?view=admin'],
 'assets/js/pages/personal-recap.js'=>['href="/app/"'],
 'server/team-points/public/oauth.php'=>["??'/app/'"],
 'server/team-points/public/detailed-match-analysis.php'=>['href="/matchassistant/"'],
 'assets/js/widgets/p2k-competition-v2159.js'=>['https://www.promotetoking.org/matchassistant/'],
 'server/events-showcase/public/embed.php'=>['href="https://www.promotetoking.org/matchassistant/"'],
 'server/events-showcase/public/embed-card.php'=>['href="https://www.promotetoking.org/matchassistant/"'],
 'matchassistant/index.html'=>['href="/app/"','id="p2kAuthHost"'],
 'server/guides/src/dashboard.php'=>['href="/app/"','href="/app/?page=hall"'],
 'assets/admin/club-reports.html'=>['href="/app/?view=admin'],
];
foreach($checks as $path=>$needles)foreach($needles as $needle)mustD(str_contains(file_get_contents($root.'/'.$path),$needle),$path.' missing '.$needle);
mustD(!str_contains(file_get_contents($root.'/FindMatch.htm'),'aria-label="Website"'),'Legacy assistant markup changed');
// Alias rows below the raw top-50 cutoff must still contribute to the combined surface.
$temp=sys_get_temp_dir().'/p2k-d-traffic-'.bin2hex(random_bytes(5));
$dir=$temp.'/data/traffic/aggregates';mkdir($dir,0700,true);
try {
 $paths=['/app'=>4,'/app/'=>5,'/app/index.html'=>6,'/ui-v2.html'=>7,
 '/matchassistant'=>3,'/matchassistant/'=>4,'/matchassistant/index.html'=>5,'/FindMatch.htm'=>6,
 '/'=>11,'/index.html'=>12];
 for($i=0;$i<55;$i++)$paths['/other/'.$i]=15;
 $file=$dir.'/2026-12-01.json';
 $fixture=['date'=>'2026-12-01','pageviews'=>array_sum($paths),'sessions'=>8,'estimated_unique_visitors'=>4,'pages'=>$paths,'widgets'=>['competition'=>3],'widget_views'=>3];
 $raw=json_encode($fixture,JSON_THROW_ON_ERROR);
 file_put_contents($file,$raw);
 $report=P2K\Shared\TrafficAnalytics::report($temp,90);
 $surfaces=array_column($report['surface_pages'],'count','name');
 $top=array_column($report['top_pages'],'count','name');
 mustD($surfaces['/app/']===22&&$surfaces['/matchassistant/']===18,'Alias totals missing or double counted');
 mustD(!isset($top['/app/'])&&!isset($top['/FindMatch.htm']),'Fixture did not test ranking cutoff');
 mustD($report['summary']['pageviews']===array_sum($paths)&&$report['summary']['sessions']===8&&$report['summary']['widget_views']===3,'Raw counts changed');
 mustD(file_get_contents($file)===$raw,'Historical records mutated');
 // Small fixture confirms legacy root and index are not reassigned to the dashboard.
 file_put_contents($file,json_encode(['date'=>'2026-12-01','pages'=>['/'=>11,'/index.html'=>12,'/FindMatch.htm'=>3]]));
 $small=array_column(P2K\Shared\TrafficAnalytics::report($temp,90)['surface_pages'],'count','name');
 mustD($small===['/index.html'=>12,'/'=>11,'/matchassistant/'=>3],'Classic root attribution changed');
}finally{unlink($file);rmdir($dir);rmdir(dirname($dir));rmdir($temp.'/data');rmdir($temp);}
echo "PASS D canonical navigation, explicit and safe OAuth returns, alias grouping before ranking and immutable historic traffic\n";
