<?php
declare(strict_types=1);
// Render the actual endpoint in a disposable tree; replace only the OAuth
// boundary. No production config, session, database, or network is accessed.
$root=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/p2k-ms1-'.bin2hex(random_bytes(6));
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
foreach(['api/guides','server/guides/src','server/team-points/src'] as $dir)mkdir($tmp.'/'.$dir,0700,true);
foreach(['api/guides/index.php','server/guides/src/recruitment-alerts.php'] as $p)copy($root.'/'.$p,$tmp.'/'.$p);
file_put_contents($tmp.'/server/team-points/src/bootstrap.php', <<<'STUB'
<?php
namespace P2K\TeamPoints;
final class OAuthSession {public static function authenticatedUsername():string {if(getenv('FIXTURE_USER')==='throw')throw new \RuntimeException('private');return getenv('FIXTURE_USER')?:'';}}
final class PreviewIsolation {public static function active():bool{return getenv('FIXTURE_PREVIEW')==='1';}public static function adminReadAuthorized():bool{return getenv('FIXTURE_ADMIN')==='1';}}
STUB);
file_put_contents($tmp.'/request.php', <<<'RUN'
<?php
parse_str($argv[1],$_GET);
$_SERVER['REQUEST_METHOD']=$argv[2];
register_shutdown_function(static function(){echo "\nSTATUS:".(http_response_code()?:200);});
require __DIR__.'/api/guides/index.php';
RUN);
function renderGuide(string $query='',string $user='',string $method='GET',string $preview='',string $admin=''):string {
    global $tmp;
    $env=['FIXTURE_USER'=>$user,'FIXTURE_PREVIEW'=>$preview,'FIXTURE_ADMIN'=>$admin];
    $proc=proc_open([PHP_BINARY,$tmp.'/request.php',$query,$method],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);check(proc_close($proc)===0&&$err==='','endpoint process: '.$err);return $out;
}
try{
    $guest=renderGuide('guide=recruitment-alerts&oauth=1&username=ximoon');
    check(str_contains($guest,'STATUS:200')&&str_contains($guest,'class="guide-article"'),'guest can read public guide');
    check(str_contains($guest,'href="/guides/"'),'return to public catalogue');
    $member=renderGuide('guide=recruitment-alerts','member');
    check(str_contains($member,'STATUS:200')&&str_contains($member,'Table of contents')&&str_contains($member,'Delivery options'),'authenticated original manual');
    preg_match_all('~src="(/assets/guides/[^"]+\.webp)"~',$member,$images);
    check(count($images[1])===7,'exactly seven guide illustrations');
    foreach($images[1] as $path)check(is_file($root.$path),'image exists: '.$path);
    check(str_contains(renderGuide('guide=../../private','member'),'STATUS:404'),'invalid selector');
    check(str_contains(renderGuide('guide[]=recruitment-alerts','member'),'STATUS:404'),'array selector rejected');
    check(str_contains(renderGuide('guide=recruitment-alerts','member','POST'),'STATUS:405'),'method rejected');
    check(str_contains(renderGuide('','throw'),'STATUS:200'),'public catalogue does not consult OAuth');
    check(str_contains(renderGuide('','','GET','1','1'),'STATUS:200'),'authorized read-only preview');
    check(str_contains(renderGuide('','member','GET','1','0'),'STATUS:200'),'public endpoint independent of identity; preview guard is in PreviewRouter');
    $direct=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tmp.'/server/guides/src/recruitment-alerts.php'));
    check(!str_contains((string)$direct,'Promoters!'),'direct include guarded');
    require_once $root.'/server/release-control/src/ReleaseSlotPolicy.php';
    check(\P2K\ReleaseControl\ReleaseSlotPolicy::isReleaseOwnedPath('api/guides/index.php'),'guide is release-owned');
    echo "PASS MS1 public recruitment guide, catalogue return path, allowlist, assets, preview and direct access guard\n";
}finally{
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($tmp);
}

