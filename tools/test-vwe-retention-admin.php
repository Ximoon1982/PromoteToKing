<?php
require __DIR__.'/../server/widgets/src/VideoQueueAdmin.php';
use P2K\Widgets\VideoQueueAdmin;
function check($b){if(!$b)throw new RuntimeException('check failed');}
$d=sys_get_temp_dir().'/vwe-retention-admin-'.bin2hex(random_bytes(8));mkdir($d,0700);mkdir($d.'/jobs',0700);
try{
  file_put_contents($d.'/vwe-queue.py','');file_put_contents($d.'/token','dummy');file_put_contents($d.'/trusted-head',str_repeat('a',40));
  $q=new VideoQueueAdmin($d);
  check($q->status()['retention']['status']==='pending');
  $id=$q->enqueue(['competition'])['request_id'];
  $path=$d.'/jobs/'.$id.'.json';$job=json_decode(file_get_contents($path),true);
  $bytes=str_repeat('x',32);
  $job['status']='ready';$job['staged']=['competition'=>['bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)]];
  file_put_contents($path,json_encode($job));
  $stage=$d.'/staged/'.$id.'/competition';mkdir($stage,0700,true);
  file_put_contents($stage.'/competition.mp4',$bytes);
  $s=$q->status();check($s['jobs'][0]['staged']['competition']['preview_available']===true);
  check($s['latest']['competition']['request_id']===$id);check($q->preview($id,'competition')===$bytes);
  unlink($stage.'/competition.mp4');
  $s=$q->status();check($s['jobs'][0]['status']==='ready');
  check($s['jobs'][0]['staged']['competition']['preview_available']===false);
  check(!isset($s['latest']['competition']));
  try{$q->preview($id,'competition');throw new RuntimeException('Expired preview accepted');}
  catch(InvalidArgumentException $e){check(str_contains($e->getMessage(),'expired'));}
  file_put_contents($d.'/retention-state.json',json_encode(['schema'=>1,'status'=>'complete','storage'=>['staged_bytes'=>0],'reclaimed_bytes'=>32]));
  $s=$q->status();check($s['retention']['reclaimed_bytes']===32&&$s['retention']['storage']['staged_bytes']===0);
  echo "VWE retention admin tests PASS\n";
}finally{
  $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
  foreach($it as $p){if($p->isDir())rmdir($p->getPathname());else unlink($p->getPathname());}rmdir($d);
}
