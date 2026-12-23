<?php
declare(strict_types=1);
// Freeze the existing route/auth contract before introducing new aliases.
$root=dirname(__DIR__);
define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true);
define('P2K_PREVIEW_ROUTER_HELPER_ONLY',true);
require $root.'/PublicRouter.php';
require $root.'/PreviewRouter.php';
require_once $root.'/server/team-points/src/OAuthSession.php';
function gate(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$routes=[
 '/' => 'index.html', '/index.html' => 'index.html', '/ui-v2.html' => 'ui-v2.html',
 '/FindMatch.htm' => 'FindMatch.htm', '/emailalerts' => 'api/emailalerts/index.php',
 '/emailalerts/' => 'api/emailalerts/index.php', '/guides' => 'api/guides/index.php',
 '/guides/' => 'api/guides/index.php', '/recap2026/' => 'assets/recap/index.html',
 '/recap2026/ximoon' => 'assets/recap/index.html','/auth/callback.php' => 'auth/callback.php',
 '/server/team-points/public/oauth.php' => 'server/team-points/public/oauth.php',
 '/api/member-preferences/' => 'api/member-preferences/index.php',
 '/TGP/MatchAnalyzer/' => 'TGP/MatchAnalyzer/index.php',
 '/assets/js/pages/ui-version-gate.js' => 'assets/js/pages/ui-version-gate.js',
 '/app' => 'app/index.html','/app/' => 'app/index.html','/app/index.html' => 'app/index.html','/matchassistant' => 'matchassistant/index.html','/matchassistant/' => 'matchassistant/index.html','/matchassistant/index.html' => 'matchassistant/index.html',
];
foreach(['p2k_public_relative_path','p2k_preview_relative_path'] as $fn){
 foreach($routes as $url=>$path)gate($fn($url)===$path,"$fn $url");
 foreach(['/../index.html','/assets/../index.html','/%2e%2e/index.html'] as $url)gate($fn($url)==='',"$fn traversal $url");
}
foreach(['p2k_public_original_uri','p2k_preview_original_uri'] as $fn){
 $uri='/ui-v2.html?ui=v3&page=my-space&tab=preferences';
 gate($fn(['THE_REQUEST'=>"GET $uri HTTP/1.1",'REQUEST_URI'=>'/PublicRouter.php'])===$uri,"$fn original target lost");
}
foreach(['server/team-points/public/oauth.php','auth/callback.php','api/guides/index.php'] as $p)gate(p2k_public_php_allowed($p),"PHP route not allowed $p");
foreach(['server/team-points/src/OAuthSession.php','server/release-control/src/ReleaseStateStore.php','config/oauth.local.php'] as $p)gate(!p2k_public_php_allowed($p),"PHP route improperly allowed $p");
$ht=file_get_contents($root.'/.htaccess');
gate(str_contains($ht,'PreviewRouter.php')&&str_contains($ht,'PublicRouter.php'),'Shared routing missing');
gate(str_contains($ht,'^app(?:/index\.html|/)?$ /PreviewRouter.php') && str_contains($ht,'^app(?:/index\.html|/)?$ /PublicRouter.php'),'Official app alias missing');
gate(str_contains($ht,'^matchassistant(?:/index\.html|/)?$ /PreviewRouter.php') && str_contains($ht,'^matchassistant(?:/index\.html|/)?$ /PublicRouter.php'),'Dedicated assistant alias missing');
gate(is_file($root.'/app/index.html')&&is_file($root.'/matchassistant/index.html'),'Official app and standalone assistant expected');
gate(str_contains($ht,'RedirectMatch 302 ^/auth/callback$ /auth/callback.php'),'Registered OAuth callback changed');
$oauth=new ReflectionClass(P2K\TeamPoints\OAuthSession::class);
$safe=$oauth->getMethod('safeReturn');$with=$oauth->getMethod('withOAuthResult');
foreach(['/','/ui-v2.html?ui=v3&page=my-space&tab=preferences','/FindMatch.htm?variant=chess960','/app/?page=hall','/matchassistant/?variant=standard'] as $dest){
 gate($safe->invoke(null,$dest)===$dest,"OAuth explicit local return lost $dest");
 $q=str_contains($dest,'?')?'&':'?';
 gate($with->invoke(null,$dest,'success')===$dest.$q.'oauth_result=success',"OAuth callback lost return $dest");
}
foreach(['','https://example.com/','//example.com/'] as $bad)gate($safe->invoke(null,$bad)==='/ui-v2.html?ui=v2','OAuth legacy fallback changed');
gate($safe->invoke(null,'/ui-v2.html?ui=v3&oauth=1&oauth_result=success&simulatedOAuth=1')==='/ui-v2.html?ui=v3','Transient auth flags retained');
echo "PASS C public/preview paths, transport, permission boundaries, both aliases, registered callback and explicit/legacy OAuth returns\n";
