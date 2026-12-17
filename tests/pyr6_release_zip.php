<?php
declare(strict_types=1);
// Exercise the exact delivered archive using the unchanged Release Control ZIP installer.
$src=dirname(__DIR__).'/server/release-control/src';
foreach(['ReleaseSlotPolicy.php','ReleaseSlotFilesystemProbe.php','ReleaseSlotStore.php','ReleaseSlotMaterializer.php','ReleaseCandidatePackage.php','ReleaseStateStore.php','ReleaseCandidateInstaller.php','ReleasePreviewTree.php','ReleasePackageUploadInstaller.php'] as $f)require_once $src.'/'.$f;
use P2K\ReleaseControl\{ReleasePackageUploadInstaller,ReleaseSlotMaterializer};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function writeFile(string $p,string $v):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);file_put_contents($p,$v);}
function clean(string $p):void{if(is_link($p)||is_file($p)){unlink($p);return;}if(!is_dir($p))return;chmod($p,0700);foreach(array_diff(scandir($p),['.','..']) as $n)clean($p.'/'.$n);rmdir($p);}
must($argc===2,'Exactly one installer archive required');$archive=realpath($argv[1]);must($archive!==false,'Missing installer ZIP');
$z=new ZipArchive();must($z->open($archive,ZipArchive::RDONLY)===true,'Archive unreadable');$roots=[];$metaPath=null;
for($i=0;$i<$z->numFiles;$i++){$n=$z->getNameIndex($i);$roots[explode('/',$n)[0]]=true;if(str_ends_with($n,'/CANDIDATE_RELEASE.json')){must($metaPath===null,'Multiple metadata roots');$metaPath=$n;}}
must(count($roots)===1&&$metaPath===array_key_first($roots).'/CANDIDATE_RELEASE.json','Exactly one explicit package root required');
$meta=json_decode($z->getFromName($metaPath),true,512,JSON_THROW_ON_ERROR);$z->close();$base=$meta['accepted_public_builds'][0];
$tmp=sys_get_temp_dir().'/pyr6-release-'.bin2hex(random_bytes(6));$root=$tmp.'/root';$runtime=$root.'/data/runtime-v280';
try{
 $baseKey='p2k-'.$base['version'].'-'.substr($base['source_head'],0,12).'-0123456789abcdef';
 writeFile($root.'/VERSION',$base['version']."\n");writeFile($root.'/ui-v2.html','<script src="x.js?v='.$baseKey.'"></script>');writeFile($root.'/index.html','public unchanged');
 $slot=(new ReleaseSlotMaterializer($root,$runtime))->materialize(['VERSION','ui-v2.html','index.html'],$base['version'],$base['source_head'],$baseKey);
 must(($slot['integrity_status']??'')==='valid','Base slot invalid');
 $state=$runtime.'/release-control/state.json';writeFile($state,json_encode(['schema_version'=>1,'mode'=>'slots','public_release'=>$slot['release_id'],'public_version'=>$base['version'],'public_source_head'=>$base['source_head'],'public_cache_key'=>$baseKey,'previous_public_release'=>null,'candidate_release'=>null,'transition_sequence'=>1],JSON_THROW_ON_ERROR));
 $before=hash_file('sha256',$root.'/ui-v2.html');
 $installer=new ReleasePackageUploadInstaller($root,$runtime);$result=$installer->installZipPath($archive,'qualification');
 $id=$meta['version'].'-'.substr($meta['source_head'],0,12);
 must(!empty($result['ok'])&&$result['release_id']===$id&&!$result['public_changed'],'Actual installer failed');
 $after=json_decode(file_get_contents($state),true);must($after['public_release']===$slot['release_id']&&$after['candidate_release']===$id,'Unexpected release pointers');
 must(hash_file('sha256',$root.'/ui-v2.html')===$before&&is_dir($runtime.'/release-control/previews/'.$id.'/app'),'Public changed or preview missing');
 $g3=str_starts_with((string)($meta['build_id']??''),'p2k-pra-g3-');
 $g2=$g3||str_starts_with((string)($meta['build_id']??''),'p2k-pra-g2-');
 must($result['recovery_files']===($g2?7:4)&&is_dir($result['recovery_backup']),'Recovery plane verification failed');
 if($g2){
     foreach(['.htaccess','PublicRouter.php','PreviewRouter.php'] as $route){
         must(hash_file('sha256',$root.'/'.$route)===hash_file('sha256',dirname(__DIR__).'/'.$route),'Recovery router bytes differ: '.$route);
     }
     must(is_file($runtime.'/release-control/previews/'.$id.'/app/server/emailalerts/bin/delivery.php'),'Dedicated worker missing in actual preview');
 }
 if($g3)must(is_file($runtime.'/release-control/previews/'.$id.'/app/assets/js/pages/emailalerts-capacity.js'),'Capacity tab script missing');
 if(str_starts_with((string)($meta['build_id']??''),'p2k-pra-g3-feedback-'))must(is_file($runtime.'/release-control/previews/'.$id.'/app/assets/js/pages/emailalerts-feedback.js'),'Public feedback script missing');
 if(str_contains((string)($meta['build_id']??''),'g3-1'))must(is_file($runtime.'/release-control/previews/'.$id.'/app/server/emailalerts/src/Performance.php'),'Historical performance missing');
 if(str_contains((string)($meta['build_id']??''),'g3-2'))must(is_file($runtime.'/release-control/previews/'.$id.'/app/assets/js/pages/emailalerts-feedback.js')&&is_file($runtime.'/release-control/previews/'.$id.'/app/server/emailalerts/src/Performance.php'),'G3.2 inherited member feedback/telemetry missing');
 if(str_contains((string)($meta['build_id']??''),'g3-3')){
     foreach(['server/team-points-green/src/PlayerClubMemberships.php','server/team-points-green/src/GreenWorker.php','server/team-points/public/player-clubs.php','server/team-points/public/recruitment-pool.php','assets/js/pages/recruit-match.js','RecruitMatch.html'] as $path){
         must(hash_file('sha256',$runtime.'/release-control/previews/'.$id.'/app/'.$path)===hash_file('sha256',dirname(__DIR__).'/'.$path),'Green club membership preview bytes differ: '.$path);
     }
 }
 // A GitHub-style outer ZIP containing the actual installer must be rejected.
 $outer=$tmp.'/outer.zip';$z=new ZipArchive();must($z->open($outer,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Outer test creation failed');$z->addFile($archive,basename($archive));$z->close();$rejected=false;
 try{$installer->installZipPath($outer,'qualification');}catch(RuntimeException $e){$rejected=str_contains($e->getMessage(),'exactly one package root');}
 must($rejected,'Outer ZIP must not be accepted');
 echo "PASS actual Release Control ZIP upload, candidate, preview, recovery, unchanged public and outer ZIP rejection: ".$id."\n";
}finally{clean($tmp);}
