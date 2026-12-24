<?php
declare(strict_types=1);
// Exercise actual E1 -> E2 candidate, preview tree, public slot and rollback.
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
 $code='$_SERVER["REQUEST_URI"]=$argv[1]; $_SERVER["REQUEST_METHOD"]="GET"; parse_str((string)parse_url($argv[1], PHP_URL_QUERY), $_GET); require $argv[2];';
 $cmd=escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($uri).' '.escapeshellarg($root.'/PublicRouter.php');
 exec($cmd,$lines,$exit);requireB($exit===0,'router process failed');return implode("\n",$lines);
}
$tmp=sys_get_temp_dir().'/p2k-e2217-'.bin2hex(random_bytes(5));$root=$tmp.'/root';$runtime=$root.'/data/runtime-v280';
try {
 [$old,$paths]=unpackB($argv[1],$root);
 // Use real release-control implementation as stable physical recovery plane.
 foreach(glob($src.'/*.php') as $f)writeB($root.'/server/release-control/src/'.basename($f),file_get_contents($f));
 writeB($root.'/server/team-points/config/config.local.php',"<?php return ['storage'=>['runtime_dir'=>".var_export($runtime,true)."]];");
 $base=(new ReleaseSlotMaterializer($root,$runtime))->materialize($paths,$old['version'],$old['source_head'],$old['cache_key']);
 requireB(($base['integrity_status']??'')==='valid','base slot invalid');
 $before=(new ReleaseRuntimeTree($root,$runtime))->prepare($base['release_id']);requireB(!empty($before['valid']),'E1 runtime invalid');
 writeB($runtime.'/release-control/state.json',json_encode(['schema_version'=>1,'mode'=>'slots','public_release'=>$base['release_id'],'public_version'=>$base['version'],'public_source_head'=>$base['source_head'],'public_cache_key'=>$base['cache_key'],'public_manifest_sha256'=>$base['manifest_sha256'],'previous_public_release'=>null,'candidate_release'=>null,'transition_sequence'=>1],JSON_THROW_ON_ERROR));
 $installer=new ReleasePackageUploadInstaller($root,$runtime);
 $result=$installer->installZipPath(realpath($argv[2]),'qualification','e2217.zip');
 requireB(!empty($result['ok'])&&!$result['public_changed'],'candidate unexpectedly public');
 $id=$result['release_id'];$preview=(new ReleasePreviewTree($root,$runtime))->describeExisting($id);
 requireB(!empty($preview['valid']),'preview invalid');
 $checks=[
 'concept'=>['one-on-one knock-out tournament, with two days per move and no vacation.','one-on-one knock-out tournament, with three days per move and no vacation.','The same one-on-one knock-out format applies, with three days per move and no vacation.'],
 'arenas-tournaments'=>['two days per move for the Monthly Top 32, and three days per move for the quarterly intra-rank tournaments.','Both are one-on-one knock-out competitions, three days per move, no vacation.','three days per move for the quarterly intra-rank tournaments.'],
 ];
 foreach($checks as $guide=>[$correct,$oldText,$quarterly]){
  $path=$preview['app_root'].'/server/guides/src/'.$guide.'.php';
  $html=file_get_contents($path);
  requireB(str_contains($html,$correct)&&!str_contains($html,$oldText)&&str_contains($html,$quarterly),'preview text incorrect '.$guide);
  requireB(str_contains(routeB($root,'/guides/?guide='.$guide),$oldText),'candidate leaked into public guides '.$guide);
 }
 $manager=new ReleaseDeploymentManager($root,$runtime);
 $manager->promote('qualification');
 foreach($checks as $guide=>[$correct,$oldText,$quarterly]){
  foreach(['','&embed=1'] as $embed){
   $html=routeB($root,'/guides/?guide='.$guide.$embed);
   requireB(str_contains($html,$correct)&&!str_contains($html,$oldText)&&str_contains($html,$quarterly),'promoted text incorrect '.$guide.$embed);
  }
 }
 requireB(str_contains(routeB($root,'/'),'Loading Match Assistant'),'root switched early');
 requireB(!str_contains(routeB($root,'/app/'),'member-guide-link'),'E1 guide removal regressed');
 $manager->rollback('qualification');
 foreach($checks as $guide=>[$correct,$oldText,$quarterly])requireB(str_contains(routeB($root,'/guides/?guide='.$guide),$oldText),'rollback did not restore E1 '.$guide);
 echo "PASS E2 actual E1 install, public and embedded guide correction, preview isolation, promotion and rollback\n";
}finally{cleanB($tmp);}
