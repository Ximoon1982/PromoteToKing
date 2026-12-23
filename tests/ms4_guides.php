<?php
declare(strict_types=1);
// Render all new articles behind the actual public guide selector.
$root=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/p2k-ms4-guides-'.bin2hex(random_bytes(6));
function checkMS4(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
foreach(['api/guides','server/guides/src','server/team-points/src'] as $dir)mkdir($tmp.'/'.$dir,0700,true);
copy($root.'/api/guides/index.php',$tmp.'/api/guides/index.php');
foreach(['recruitment-alerts','match-assistant','welcome','dashboard','concept','points-ranks','achievements','team-matches','arenas-tournaments','hall-profile'] as $g)copy($root.'/server/guides/src/'.$g.'.php',$tmp.'/server/guides/src/'.$g.'.php');
foreach(['AchievementCatalog.php','AchievementArtwork.php'] as $name)copy($root.'/server/team-points/src/'.$name,$tmp.'/server/team-points/src/'.$name);
file_put_contents($tmp.'/server/team-points/src/bootstrap.php', <<<'STUB'
<?php
namespace P2K\TeamPoints;
final class OAuthSession {public static function authenticatedUsername():string {return getenv('FIXTURE_USER')?:'';}}
final class PreviewIsolation {public static function active():bool{return getenv('FIXTURE_PREVIEW')==='1';}public static function adminReadAuthorized():bool{return getenv('FIXTURE_ADMIN')==='1';}}
STUB);
file_put_contents($tmp.'/request.php', <<<'RUN'
<?php
$_GET['guide']=$argv[1];$_SERVER['REQUEST_METHOD']='GET';
register_shutdown_function(static function(){echo "\nSTATUS:".(http_response_code()?:200);});
require __DIR__.'/api/guides/index.php';
RUN);
function renderMS4(string $guide,string $user='',bool $preview=false,bool $admin=false):string{
 global $tmp;
 $p=proc_open([PHP_BINARY,$tmp.'/request.php',$guide],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['FIXTURE_USER'=>$user,'FIXTURE_PREVIEW'=>$preview?'1':'0','FIXTURE_ADMIN'=>$admin?'1':'0']);
 $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);checkMS4(proc_close($p)===0&&$err==='','endpoint process: '.$err);return $out;
}
try{
 foreach(['match-assistant'=>2,'welcome'=>2,'dashboard'=>2,'concept'=>0,'points-ranks'=>2,'achievements'=>1,'team-matches'=>2,'arenas-tournaments'=>2,'hall-profile'=>2] as $guide=>$count){
  $guest=renderMS4($guide);
  checkMS4(str_contains($guest,'STATUS:200')&&str_contains($guest,'class="guide-article"'),'guest can read guide');
  $member=renderMS4($guide,'samplepromoter');
  checkMS4(str_contains($member,'STATUS:200')&&str_contains($member,'Table of contents'),'standalone guide '.$guide);
  preg_match_all('~src="(/assets/guides/[^"]+\.webp)"~',$member,$images);
  checkMS4(count($images[1])===$count,'unexpected illustration count '.$guide);
  foreach($images[1] as $path){
    $alternate=getenv('MS4_SCREENSHOT_ROOT')?rtrim((string)getenv('MS4_SCREENSHOT_ROOT'),'/').substr($path,strlen('/assets/guides')):'';
    checkMS4(is_file($root.$path)||($alternate!==''&&is_file($alternate)),'missing illustration '.$path);
  }
  checkMS4(str_contains(renderMS4($guide,'',true,true),'STATUS:200'),'authorized preview guide');
  checkMS4(str_contains(renderMS4($guide,'member',true,false),'STATUS:200'),'public endpoint independent of identity; actual preview router guards access');
  checkMS4(!str_contains((string)shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tmp.'/server/guides/src/'.$guide.'.php')),'guide-article'),'direct article guarded');
 }
 echo "PASS MS4: public standalone guides, allowlist, direct guard and selected real-layout illustrations\n";
}finally{
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($files as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($tmp);
}

