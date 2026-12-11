<?php
declare(strict_types=1);
require __DIR__.'/../tools/install-pyr4-short-url.php';
function checkRoute(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$root=dirname(__DIR__);
$files=['.htaccess','PublicRouter.php','PreviewRouter.php'];
$old=[];foreach($files as $f)$old[$f]=file_get_contents($root.'/'.$f);
$new=pyr4_route_changes($old);
checkRoute(pyr4_route_changes($new)===$new,'route patch must be idempotent');
checkRoute(str_contains($new['.htaccess'],'RewriteRule ^recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$ /PublicRouter.php [L]'),'public route present');
checkRoute(str_contains($new['.htaccess'],'RewriteRule ^recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$ /PreviewRouter.php [L]'),'preview route present');
foreach(['PublicRouter.php'=>'p2k_public_relative_path','PreviewRouter.php'=>'p2k_preview_relative_path'] as $name=>$fn){
    // Exercise the real mapper, without executing authentication or production routing.
    $source=$new[$name];$start=strpos($source,'function '.$fn.'(');$end=strpos($source,"\n}\n",$start);checkRoute($start!==false&&$end!==false,'mapper extraction');
    require_once $root.'/server/release-control/src/ReleaseSlotPolicy.php';
    eval('use P2K\\ReleaseControl\\ReleaseSlotPolicy;'.substr($source,$start,$end+3-$start));
    foreach(['/recap2026','/recap2026/','/recap2026/ximoon','/recap2026/Chess_Player-1/'] as $uri)checkRoute($fn($uri)==='assets/recap/index.html','short path '.$uri);
    foreach(['/recap2026/a/b','/recap2026/../','/recap2026/a.php','/recap2026/a%2Fb','/recap2026/'.str_repeat('x',81)] as $uri)checkRoute($fn($uri)!=='assets/recap/index.html','reject invalid short path '.$uri);
    checkRoute($fn('/assets/recap/')==='assets/recap/index.html','legacy path');
    checkRoute($fn('/assets/js/pages/personal-recap.js')==='assets/js/pages/personal-recap.js','unrelated paths untouched');
}
try{$bad=$old;$bad['.htaccess']=str_replace('  RewriteBase /','  RewriteBase /unexpected',$bad['.htaccess']);pyr4_route_changes($bad);throw new LogicException('unexpected baseline accepted');}catch(RuntimeException $e){checkRoute(str_contains($e->getMessage(),'baseline'),'fail closed');}
echo "PASS PYR4: exact generic/personal URLs, preview/public parity, legacy compatibility, invalid routes, idempotent guarded helper\n";
