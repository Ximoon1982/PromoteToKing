<?php
declare(strict_types=1);
define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true);
define('P2K_PREVIEW_ROUTER_HELPER_ONLY',true);
$root=dirname(__DIR__);
require $root.'/PublicRouter.php';
require $root.'/PreviewRouter.php';
function mustRoute(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL G2 route '.$m);}
foreach(['/emailalerts','/emailalerts/','/api/emailalerts/','/api/emailalerts/index.php'] as $path){
    mustRoute(p2k_public_relative_path($path)==='api/emailalerts/index.php','public canonical and legacy mapping');
    mustRoute(p2k_preview_relative_path($path)==='api/emailalerts/index.php','preview canonical and legacy mapping');
}
mustRoute(p2k_public_php_allowed('api/emailalerts/index.php'),'only existing authenticated endpoint');
foreach(['/emailalerts/subpath','/emailalerts/../../server/emailalerts/bin/delivery.php','/server/emailalerts/bin/delivery.php'] as $path){
    mustRoute(p2k_public_relative_path($path)!=='api/emailalerts/index.php'&&p2k_preview_relative_path($path)!=='api/emailalerts/index.php','no broader route');
    mustRoute(!p2k_public_php_allowed(p2k_public_relative_path($path)),'no worker exposure');
}
$ht=file_get_contents($root.'/.htaccess');
$preview=strpos($ht,'RewriteRule ^emailalerts/?$ /PreviewRouter.php [L,QSA]');
$public=strpos($ht,'RewriteRule ^emailalerts/?$ /PublicRouter.php [L,QSA]');
mustRoute($preview!==false&&$public!==false&&$preview<$public,'exact Apache alias and preview precedence');
mustRoute(str_contains(substr($ht,$preview-100,100),'P2KRC_PREVIEW'),'preview cookie gate');
$req=['THE_REQUEST'=>'POST /emailalerts/?pra_admin=1&tab=settings HTTP/1.1','REQUEST_URI'=>'/PublicRouter.php'];
mustRoute(p2k_public_original_uri($req)==='/emailalerts/?pra_admin=1&tab=settings'&&p2k_preview_original_uri($req)==='/emailalerts/?pra_admin=1&tab=settings','original query and method route');
echo "PASS G2 exact public/preview routes, old links, no CLI or subpath exposure, query preservation\n";
