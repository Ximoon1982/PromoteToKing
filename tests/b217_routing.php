<?php
declare(strict_types=1);
$root=dirname(__DIR__);
define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true);
define('P2K_PREVIEW_ROUTER_HELPER_ONLY',true);
require $root.'/PublicRouter.php';require $root.'/PreviewRouter.php';
function ensureB(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
foreach(['p2k_public_relative_path','p2k_preview_relative_path'] as $fn){
 foreach(['/app','/app/','/app/index.html'] as $path)ensureB($fn($path)==='app/index.html',"$fn $path");
 foreach(['/app/foo','/app/foo/','/application','/app/../index.html','/app/index.html/','/app.php','/app/secret.php'] as $path)ensureB($fn($path)!=='app/index.html',"$fn unexpected alias $path");
 ensureB($fn('/')==='index.html',"$fn homepage changed");
}
$ht=file_get_contents($root.'/.htaccess');
$pattern='^app(?:/index\\.html|/)?$';
$preview=strpos($ht,$pattern.' /PreviewRouter.php');
$public=strpos($ht,$pattern.' /PublicRouter.php');
ensureB($preview!==false&&$public!==false&&$preview<$public,'Preview must take precedence over public app');
foreach(['app','app/','app/index.html'] as $s)ensureB(preg_match('~'.$pattern.'~D',$s)===1,'Missing narrow Apache alias');
foreach(['app/nope','app/index.html/','app/.env','app/secret.php','application','TGP/app','TeamFrance/app'] as $s)ensureB(preg_match('~'.$pattern.'~D',$s)===0,'Unexpected Apache alias '.$s);
ensureB(!p2k_public_php_allowed('app/secret.php'),'New route must not allow PHP execution');
ensureB(P2K\ReleaseControl\ReleaseSlotPolicy::isReleaseOwnedPath('app/index.html'),'App shell must be release-owned');
echo "PASS B actual public/preview mapping, exact Apache surface, security boundaries and unchanged root\n";
