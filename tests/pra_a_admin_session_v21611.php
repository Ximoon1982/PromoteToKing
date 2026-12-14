<?php
declare(strict_types=1);
// Actual Auth and OAuthSession, independent file-backed session cookies.
$root=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/pra-admin-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/legacy',0700);mkdir($tmp.'/runtime',0700);
function p2k_tp_config():array{return ['storage'=>['runtime_dir'=>$GLOBALS['tmp'].'/runtime'],'app'=>['allowed_origin'=>'https://www.promotetoking.org','admin_token'=>'fixture-machine-token']];}
foreach(['ApiException','PreviewIsolation','Auth','OAuthSession'] as $name)require $root.'/server/team-points/src/'.$name.'.php';
use P2K\TeamPoints\{Auth,OAuthSession,ApiException};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function reject(callable $fn,string $code):void{try{$fn();}catch(ApiException $e){must($e->errorCode===$code,'wrong code '.$e->errorCode.' expected '.$code);return;}throw new RuntimeException('Unexpected authorization');}
function cleanup(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanup($p.'/'.$n);rmdir($p);}else unlink($p);}
try{
 session_save_path($tmp.'/legacy');ini_set('session.gc_probability','0');$_SERVER['HTTPS']='on';
 $_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='www.promotetoking.org';
 OAuthSession::start();$_SESSION['oauth_access']=['access_token'=>'fixture','expires_at'=>time()+3600];$_SESSION['oauth_user']=['username'=>'Admin'];$oauth=session_id();$_COOKIE['P2KOAUTH']=$oauth;
 must(OAuthSession::authenticatedUsername(true)==='admin','OAuth identity lost');
 session_id('');$csrf=Auth::createAdminSession('admin');$admin=session_id();session_write_close();$_COOKIE['P2KTPSESSID']=$admin;
 must($oauth!==$admin,'session ID reused');
 function readOAuth():string{session_id((string)$_COOKIE['P2KOAUTH']);$u=OAuthSession::authenticatedUsername(true);session_id('');return $u;}
 must(readOAuth()==='admin','separate OAuth cookie lost');
 must(Auth::requireBrowserAdminForUser('admin')===$csrf,'direct no-referrer GET failed');
 must(session_id()===$admin,'incorrect admin cookie');session_write_close();
 session_id('');$_SERVER['HTTP_REFERER']='https://www.promotetoking.org/ui-v2.html';
 must(Auth::requireBrowserAdminForUser('admin')===$csrf,'same-origin embedded GET failed');session_write_close();
 session_id('');reject(fn()=>Auth::requireBrowserAdminForUser('someoneelse'),'ADMIN_AUTH_FAILED');session_write_close();
 session_id('');$_SERVER['HTTP_REFERER']='https://unrelated.example/';reject(fn()=>Auth::requireBrowserAdminForUser('admin'),'ORIGIN_NOT_ALLOWED');unset($_SERVER['HTTP_REFERER']);
 $_SERVER['REQUEST_METHOD']='POST';reject(fn()=>Auth::requireBrowserAdminForUser('admin'),'ORIGIN_REQUIRED');
 $_SERVER['HTTP_ORIGIN']='https://www.promotetoking.org';session_id('');reject(fn()=>Auth::requireBrowserAdminForUser('admin'),'CSRF_VALIDATION_FAILED');session_write_close();
 session_id('');$_SERVER['HTTP_X_P2K_CSRF']=$csrf;must(Auth::requireBrowserAdminForUser('admin')===$csrf,'valid POST rejected');session_write_close();
 session_id('');unset($_COOKIE['P2KTPSESSID']);$_SERVER['HTTP_X_P2K_ADMIN_TOKEN']='fixture-machine-token';$_SERVER['REQUEST_METHOD']='GET';reject(fn()=>Auth::requireBrowserAdminForUser('admin'),'ADMIN_SESSION_REQUIRED');if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 must(readOAuth()==='admin','OAuth session damaged');
 must(is_file($tmp.'/runtime/sessions/oauth/sess_'.$oauth),'OAuth file missing');
 must(is_file($tmp.'/legacy/sess_'.$admin),'Admin file missing');
 echo "PASS real separate OAuth/admin cookies, direct referrerless read, embedded read, identity binding, cross-origin rejection, mandatory POST origin/CSRF, machine token rejection\n";
}finally{if(session_status()===PHP_SESSION_ACTIVE)session_write_close();cleanup($tmp);}
