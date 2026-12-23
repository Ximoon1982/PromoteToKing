<?php
declare(strict_types=1);
$root=dirname(__DIR__);
function mustMS5(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function renderMS5(array $query=[],string $method='GET'):array{
    global $root;
    $code='$_GET=json_decode($argv[1],true);$_SERVER["REQUEST_METHOD"]=$argv[2];register_shutdown_function(static function(){echo "\\nSTATUS:".(http_response_code()?:200);});require $argv[3];';
    $proc=proc_open([PHP_BINARY,'-r',$code,json_encode($query),$method,$root.'/api/guides/index.php'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,[]);
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    mustMS5(proc_close($proc)===0&&$err==='','endpoint error: '.$err);
    $i=strrpos($out,"\nSTATUS:");mustMS5($i!==false,'Missing status');
    return [substr($out,0,$i),(int)substr($out,$i+8)];
}
$names=['concept','welcome','dashboard','match-assistant','recruitment-alerts','points-ranks','achievements','team-matches','arenas-tournaments','hall-profile'];
[$index,$status]=renderMS5();mustMS5($status===200,'Guest catalogue must be public');mustMS5(substr_count($index,'class="guide-index-copy"')===10,'Catalogue count');
foreach($names as $name){
    mustMS5(str_contains($index,'/guides/?guide='.$name.'"'),'Missing catalogue link: '.$name);
    [$body,$status]=renderMS5(['guide'=>$name]);mustMS5($status===200&&str_contains($body,'class="guide-article"'),'Guest guide: '.$name);
    mustMS5(!preg_match('/UI v[234]/i',$body),'Visible version wording: '.$name);
    mustMS5(str_contains($body,'href="/guides/"'),'Public catalogue return link');
    $direct=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/server/guides/src/'.$name.'.php'));
    mustMS5(trim((string)$direct)==='','Direct article execution must remain guarded');
    preg_match_all('~src="(/assets/guides/[^"]+\.webp)"~',$body,$matches);
    foreach($matches[1] as $image){$alt=getenv('MS5_SCREENSHOTS')?getenv('MS5_SCREENSHOTS').substr($image,strlen('/assets/guides')):'';mustMS5(is_file($root.$image)||($alt&&is_file($alt)),'Missing guide screenshot: '.$image);}
}
foreach([['guide'=>'../config'],['guide'=>['dashboard']],['guide'=>'missing']] as $query)mustMS5(renderMS5($query)[1]===404,'Invalid selector accepted');
mustMS5(renderMS5(['guide'=>'dashboard'],'POST')[1]===405,'Mutation method accepted');
mustMS5(renderMS5(['guide'=>'dashboard'],'HEAD')[1]===200,'HEAD failed');
require_once $root.'/server/team-points/src/AchievementArtwork.php';
require_once $root.'/server/team-points/src/AchievementCatalog.php';
$catalog=\P2K\TeamPoints\AchievementCatalog::all();
[$achievement,$status]=renderMS5(['guide'=>'achievements']);
mustMS5(substr_count($achievement,'data-achievement="')===count($catalog),'Incomplete guide catalogue');
foreach($catalog as $item){mustMS5(str_contains($achievement,'data-achievement="'.$item['key'].'"'),'Missing achievement '.$item['key']);mustMS5(str_contains($achievement,htmlspecialchars($item['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')),'Missing name');mustMS5(str_contains($achievement,htmlspecialchars($item['description'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')),'Missing criterion');}
mustMS5(substr_count($achievement,'class="guide-achievement-family"')===count(array_unique(array_column($catalog,'family'))),'Family grouping mismatch');
mustMS5(!preg_match('~<details[^>]*\bopen\b~',$achievement),'Families must be folded initially');
[$points,]=renderMS5(['guide'=>'points-ranks']);mustMS5(preg_match('~04-live-points-[a-f0-9]{16}\.webp~',$points)===1&&str_contains($points,'three wins in a row bring you 9 points'),'Live illustration and scoring missing');
define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true);define('P2K_PREVIEW_ROUTER_HELPER_ONLY',true);
require $root.'/PublicRouter.php';require $root.'/PreviewRouter.php';
foreach(['p2k_public_relative_path','p2k_preview_relative_path'] as $map){
 foreach(['/guides','/guides/','/api/guides/'] as $path)mustMS5($map($path)==='api/guides/index.php','Guide alias failed');
 foreach(['/guides/a','/guides/../','/guides/a.php'] as $path)mustMS5($map($path)!=='api/guides/index.php','Overbroad guide alias');
 mustMS5($map('/emailalerts/')==='api/emailalerts/index.php','PRA route changed');
 mustMS5($map('/recap2026/')==='assets/recap/index.html','Recap route changed');
}
mustMS5(p2k_public_php_allowed('api/guides/index.php')&&!p2k_public_php_allowed('server/guides/src/dashboard.php'),'Public PHP allowlist wrong');
echo "PASS MS5: public catalogue, all 10 articles, no sign-in, ".count($catalog)." canonical achievements, folded families, routes and narrow scope\n";
