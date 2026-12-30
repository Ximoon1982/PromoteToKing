<?php
declare(strict_types=1);
// Exercise actual MAF5 -> F candidate fixture; real recovery activation and slot isolation.
$src=dirname(__DIR__).'/server/release-control/src';
require_once $src.'/bootstrap.php';
use P2K\ReleaseControl\{ReleaseSlotMaterializer,ReleaseRuntimeTree,ReleasePackageUploadInstaller,ReleaseDeploymentManager,ReleasePreviewTree,ReleaseStateStore,ReleaseSlotPolicy};
function requireB(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function writeB(string $p,string $v):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);file_put_contents($p,$v);}
function cleanB(string $p):void{if(is_link($p)||is_file($p)){unlink($p);return;}if(!is_dir($p))return;chmod($p,0700);foreach(array_diff(scandir($p),['.','..']) as $n)cleanB($p.'/'.$n);rmdir($p);}
function unpackB(string $archive,string $root):array {
 $z=new ZipArchive();requireB($z->open($archive,ZipArchive::RDONLY)===true,'ZIP open');$metaPath=null;
 for($i=0;$i<$z->numFiles;$i++){$n=$z->getNameIndex($i);if(str_ends_with($n,'/CANDIDATE_RELEASE.json'))$metaPath=$n;}
 requireB(is_string($metaPath),'missing metadata');$prefix=substr($metaPath,0,-strlen('CANDIDATE_RELEASE.json'));$meta=json_decode($z->getFromName($metaPath),true,512,JSON_THROW_ON_ERROR);
 $paths=[];foreach(['CANDIDATE_PAYLOAD.sha256','RECOVERY_PLANE.sha256'] as $manifest){
  foreach(explode("\n",$z->getFromName($prefix.$manifest)) as $line){
   if(!$line)continue;[$sha,$p]=preg_split('/\s+/',trim($line),2);$p=substr($p,2);
   $v=$z->getFromName($prefix.'payload/'.$p);
   requireB(hash('sha256',$v)===$sha,'base hash '.$p);writeB($root.'/'.$p,$v);
   if($manifest==='CANDIDATE_PAYLOAD.sha256')$paths[]=$p;
  }
 }
 $z->close();return [$meta,$paths];
}
function routeB(string $root,string $uri):string{
 $code='$_SERVER["REQUEST_URI"]=$argv[1]; $_SERVER["REQUEST_METHOD"]="GET"; require $argv[2];';
 $cmd=escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($uri).' '.escapeshellarg($root.'/PublicRouter.php');
 exec($cmd,$lines,$exit);requireB($exit===0,'router process failed');return implode("\n",$lines);
}
$root=$argv[3];$runtime=$root.'/data/runtime-v280';
{
 // Use real stable release-control implementation and overlay exact MAF5 bytes.
 foreach(glob($src.'/*.php') as $f)writeB($root.'/server/release-control/src/'.basename($f),file_get_contents($f));
 [$old,$paths]=unpackB($argv[1],$root);
 // Browser fixture also seeds unchanged assets/config inherited from the real
 // base slot, because the delivered archive is a cumulative overlay.
 if(($argv[4]??'')==='browser') {
  foreach(['assets','config'] as $dir) {
   $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir,FilesystemIterator::SKIP_DOTS));
   foreach($it as $file)if($file->isFile()&&!$file->isLink()){
    $rel=substr($file->getPathname(),strlen($root)+1);
    if(ReleaseSlotPolicy::isReleaseOwnedPath($rel))$paths[]=$rel;
   }
  }
  $paths=array_values(array_unique($paths));
 }
 // The endpoint test needs the unchanged PHP dependencies inherited from a
 // real physical installation. Seed these files into the base release manifest
 // without overwriting any of the exact archived H1 bytes.
 foreach(['server/team-points/src','server/team-points-green/src','server/shared'] as $dir) {
  $physical=dirname(__DIR__).'/'.$dir;
  $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($physical,FilesystemIterator::SKIP_DOTS));
  foreach($it as $file)if($file->isFile()&&!$file->isLink()){
   $rel=$dir.'/'.substr($file->getPathname(),strlen($physical)+1);
   if(!ReleaseSlotPolicy::isReleaseOwnedPath($rel))continue;
   if(!is_file($root.'/'.$rel))writeB($root.'/'.$rel,file_get_contents($file->getPathname()));
   $paths[]=$rel;
  }
 }
 $paths=array_values(array_unique($paths));
 writeB($root.'/server/team-points/config/config.local.php',"<?php return ['storage'=>['runtime_dir'=>".var_export($runtime,true)."]];");
 $base=(new ReleaseSlotMaterializer($root,$runtime))->materialize($paths,$old['version'],$old['source_head'],$old['cache_key']);
 requireB(($base['integrity_status']??'')==='valid','base slot invalid');
 $before=(new ReleaseRuntimeTree($root,$runtime))->prepare($base['release_id']);requireB(!empty($before['valid']),'MAF5 runtime invalid');
 writeB($runtime.'/release-control/state.json',json_encode(['schema_version'=>1,'mode'=>'slots','public_release'=>$base['release_id'],'public_version'=>$base['version'],'public_source_head'=>$base['source_head'],'public_cache_key'=>$base['cache_key'],'public_manifest_sha256'=>$base['manifest_sha256'],'previous_public_release'=>null,'candidate_release'=>null,'transition_sequence'=>1],JSON_THROW_ON_ERROR));
 requireB(str_contains(routeB($root,'/'),'data-p2k-app-entry="official"'),'pre-install F root not official');
 $installer=new ReleasePackageUploadInstaller($root,$runtime);
 $result=$installer->installZipPath(realpath($argv[2]),'qualification','f217.zip');
 requireB(!empty($result['ok'])&&!$result['public_changed'],'candidate unexpectedly public');
 $id=$result['release_id'];$preview=(new ReleasePreviewTree($root,$runtime))->describeExisting($id);
 requireB(!empty($preview['valid']),'preview invalid');
 requireB(file_get_contents($preview['app_root'].'/app/default-homepage.txt')==="official-app-v1\n",'F preview marker missing');
 requireB(str_contains(file_get_contents($root.'/PublicRouter.php'),'default-homepage.txt'),'recovery router not installed');
 // A physical-root marker must never influence a selected public slot.
 writeB($root.'/app/default-homepage.txt',"official-app-v1\n");
 requireB(str_contains(routeB($root,'/'),'data-p2k-app-entry="official"'),'F root changed during G upload');
 // Simulate the emergency direct-root route in this isolated installation.
 $statePath=$runtime.'/release-control/state.json';$saved=file_get_contents($statePath);
 $direct=json_decode($saved,true,512,JSON_THROW_ON_ERROR);$direct['mode']='direct-root';
 writeB($statePath,json_encode($direct,JSON_THROW_ON_ERROR));
 try { requireB(str_contains(routeB($root,'/'),'Loading Match Assistant'),'physical root marker activated F'); }
 finally { writeB($statePath,$saved); }
 if(($argv[4]??'')==='browser'){
  $manager=new ReleaseDeploymentManager($root,$runtime);$manager->promote('qualification');
  requireB(str_contains(routeB($root,'/'),'data-p2k-app-entry="official"'),'promoted root is not official');
 }
 echo json_encode(['public_release'=>$base['release_id'],'candidate_release'=>$id],JSON_THROW_ON_ERROR)."\n";
}
