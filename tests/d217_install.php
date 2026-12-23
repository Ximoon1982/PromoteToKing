<?php
declare(strict_types=1);
// Exercise actual C -> D candidate, preview tree, public slot and rollback.
$src=dirname(__DIR__).'/server/release-control/src';
require_once $src.'/bootstrap.php';
use P2K\ReleaseControl\{ReleaseSlotMaterializer,ReleaseRuntimeTree,ReleasePackageUploadInstaller,ReleaseDeploymentManager,ReleasePreviewTree,ReleaseStateStore};
function requireB(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function writeB(string $p,string $v):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);file_put_contents($p,$v);}
function cleanB(string $p):void{if(is_link($p)||is_file($p)){unlink($p);return;}if(!is_dir($p))return;chmod($p,0700);foreach(array_diff(scandir($p),['.','..']) as $n)cleanB($p.'/'.$n);rmdir($p);}
function unpackB(string $archive,string $root):array {
 $z=new ZipArchive();requireB($z->open($archive,ZipArchive::RDONLY)===true,'ZIP open');$metaPath=null;
 for($i=0;$i<$z->numFiles;$i++){$n=$z->getNameIndex($i);if(str_ends_with($n,'/CANDIDATE_RELEASE.json'))$metaPath=$n;}
 requireB(is_string($metaPath),'missing metadata');$prefix=substr($metaPath,0,-strlen('CANDIDATE_RELEASE.json'));$meta=json_decode($z->getFromName($metaPath),true,512,JSON_THROW_ON_ERROR);
 $paths=[];foreach(explode("\n",$z->getFromName($prefix.'CANDIDATE_PAYLOAD.sha256')) as $line){if(!$line)continue;[$sha,$p]=preg_split('/\s+/',trim($line),2);$p=substr($p,2);$v=$z->getFromName($prefix.'payload/'.$p);requireB(hash('sha256',$v)===$sha,'base hash '.$p);writeB($root.'/'.$p,$v);$paths[]=$p;}
 $z->close();return [$meta,$paths];
}
function routeB(string $root,string $uri):string{
 $code='$_SERVER["REQUEST_URI"]=$argv[1]; $_SERVER["REQUEST_METHOD"]="GET"; require $argv[2];';
 $cmd=escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($uri).' '.escapeshellarg($root.'/PublicRouter.php');
 exec($cmd,$lines,$exit);requireB($exit===0,'router process failed');return implode("\n",$lines);
}
$tmp=sys_get_temp_dir().'/p2k-b217-'.bin2hex(random_bytes(5));$root=$tmp.'/root';$runtime=$root.'/data/runtime-v280';
try {
 [$old,$paths]=unpackB($argv[1],$root);
 // Use real release-control implementation as stable physical recovery plane.
 foreach(glob($src.'/*.php') as $f)writeB($root.'/server/release-control/src/'.basename($f),file_get_contents($f));
 writeB($root.'/server/team-points/config/config.local.php',"<?php return ['storage'=>['runtime_dir'=>".var_export($runtime,true)."]];");
 $base=(new ReleaseSlotMaterializer($root,$runtime))->materialize($paths,$old['version'],$old['source_head'],$old['cache_key']);
 requireB(($base['integrity_status']??'')==='valid','base slot invalid');
 $before=(new ReleaseRuntimeTree($root,$runtime))->prepare($base['release_id']);requireB(!empty($before['valid']),'C runtime invalid');
 writeB($runtime.'/release-control/state.json',json_encode(['schema_version'=>1,'mode'=>'slots','public_release'=>$base['release_id'],'public_version'=>$base['version'],'public_source_head'=>$base['source_head'],'public_cache_key'=>$base['cache_key'],'public_manifest_sha256'=>$base['manifest_sha256'],'previous_public_release'=>null,'candidate_release'=>null,'transition_sequence'=>1],JSON_THROW_ON_ERROR));
 $installer=new ReleasePackageUploadInstaller($root,$runtime);
 $result=$installer->installZipPath(realpath($argv[2]),'qualification','d217.zip');
 requireB(!empty($result['ok'])&&!$result['public_changed'],'candidate unexpectedly public');
 $id=$result['release_id'];$preview=(new ReleasePreviewTree($root,$runtime))->describeExisting($id);
 requireB(!empty($preview['valid']),'preview invalid');
 requireB(str_contains(file_get_contents($preview['app_root'].'/app/index.html'),'data-p2k-app-entry="official"'),'preview app missing');
 requireB(str_contains(file_get_contents($preview['app_root'].'/index.html'),'Loading Match Assistant'),'preview root changed');
 requireB(str_contains(routeB($root,'/'),'Loading Match Assistant'),'B public root changed');
 requireB(str_contains(routeB($root,'/app/'),'data-p2k-app-entry="official"'),'B app missing');
 requireB(str_contains(routeB($root,'/matchassistant/'),'data-p2k-assistant-entry="standalone"'),'C public assistant missing');
 requireB(!str_contains(routeB($root,'/matchassistant/'),'aria-label="Website"'),'D assistant navigation leaked before promotion');
 requireB(str_contains(file_get_contents($preview['app_root'].'/matchassistant/index.html'),'href="/app/"'),'D preview assistant return link missing');
 requireB(str_contains(file_get_contents($preview['app_root'].'/server/team-points/public/oauth.php'),"??'/app/'"),'D preview OAuth default missing');
 requireB(str_contains(file_get_contents($preview['app_root'].'/matchassistant/index.html'),'data-p2k-assistant-entry="standalone"'),'preview assistant missing');
 $manager=new ReleaseDeploymentManager($root,$runtime);
 $manager->promote('qualification');
 requireB(str_contains(routeB($root,'/'),'Loading Match Assistant'),'B public root changed');
 requireB(str_contains(routeB($root,'/app/?page=my-space'),'data-p2k-app-entry="official"'),'B public app missing');
 requireB(!str_contains(routeB($root,'/ui-v2.html?ui=v3'),'data-p2k-app-entry="official"'),'legacy shell changed');
 foreach(['/matchassistant','/matchassistant/','/matchassistant/index.html?dashboardAssistant=1'] as $uri) requireB(str_contains(routeB($root,$uri),'data-p2k-assistant-entry="standalone"'),'C assistant route failed '.$uri);
 requireB(str_contains(routeB($root,'/matchassistant/'),'href="/app/"'),'D promoted return link missing');
 requireB(!str_contains(routeB($root,'/FindMatch.htm'),'aria-label="Website"'),'legacy assistant received standalone navigation');
 requireB(!str_contains(routeB($root,'/FindMatch.htm'),'data-p2k-assistant-entry="standalone"'),'legacy assistant changed');
 $manager->rollback('qualification');
 requireB(str_contains(routeB($root,'/'),'Loading Match Assistant'),'rollback root changed');
 requireB(str_contains(routeB($root,'/app/'),'data-p2k-app-entry="official"'),'app lost on rollback to B');
 requireB(str_contains(routeB($root,'/matchassistant/'),'data-p2k-assistant-entry="standalone"'),'C assistant lost on rollback');
 requireB(!str_contains(routeB($root,'/matchassistant/'),'aria-label="Website"'),'D assistant navigation retained after rollback');
 echo "PASS actual C/D slot install, preview tree, pre-promotion isolation, promoted route and rollback\n";
}finally{cleanB($tmp);}
