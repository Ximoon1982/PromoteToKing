<?php
declare(strict_types=1);
// Test the shipped routing plane itself, not just the former opt-in patcher.
$root=dirname(__DIR__);
require $root.'/tools/install-pyr4-short-url.php';
function ensureMS2(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$old=[];foreach(['.htaccess','PublicRouter.php','PreviewRouter.php'] as $name)$old[$name]=file_get_contents($root.'/'.$name);
ensureMS2(pyr4_route_changes($old)===$old,'Source must already contain the complete routes.');
define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true);
define('P2K_PREVIEW_ROUTER_HELPER_ONLY',true);
require $root.'/PublicRouter.php';
require $root.'/PreviewRouter.php';
foreach(['p2k_public_relative_path','p2k_preview_relative_path'] as $fn){
    foreach(['/recap2026','/recap2026/','/recap2026/ximoon','/recap2026/Chess_Player-1/','/assets/recap/'] as $uri)
        ensureMS2($fn($uri)==='assets/recap/index.html','Missing recap route: '.$uri);
    foreach(['/recap2026/a/b','/recap2026/../','/recap2026/a.php','/recap2026/a%2Fb','/recap2026/'.str_repeat('x',81)] as $uri)
        ensureMS2($fn($uri)!=='assets/recap/index.html','Unexpected recap alias: '.$uri);
    ensureMS2($fn('/emailalerts/')==='api/emailalerts/index.php','PRA alias changed.');
}
ensureMS2(strpos($old['.htaccess'],'^recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$ /PreviewRouter.php')<
    strpos($old['.htaccess'],'^recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$ /PublicRouter.php'),'Preview route must be first.');
echo "PASS MS2: shipped recap aliases, preview/public parity, narrow matching, PRA retained and old helper idempotent\n";
