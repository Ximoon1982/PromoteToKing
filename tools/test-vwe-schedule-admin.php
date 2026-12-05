<?php
require __DIR__.'/../server/widgets/src/VideoQueueAdmin.php';
use P2K\Widgets\VideoQueueAdmin;
function check($b){if(!$b)throw new RuntimeException('check failed');}
$d=sys_get_temp_dir().'/vwe-schedule-'.bin2hex(random_bytes(8));mkdir($d,0700);mkdir($d.'/jobs',0700);
try{
  foreach(['vwe-queue.py','token','vwe-schedule.py','vwe-sources.py'] as $f)file_put_contents($d.'/'.$f,'');
  file_put_contents($d.'/trusted-head',str_repeat('a',40));
  $q=new VideoQueueAdmin($d);$s=$q->scheduleStatus();
  check($s['installed']&&$s['policies']['hall-of-fame']['check_minutes']===15);
  foreach($s['policies'] as $p)check($p['mode']==='observe');
  $p=$s['policies']['hall-of-fame'];$p['mode']='enabled';
  $out=$q->setSchedule('hall-of-fame',$p);check($out['policy']['mode']==='enabled');
  $s=$q->scheduleStatus();check($s['policies']['hall-of-fame']['mode']==='enabled'&&$s['policies']['competition']['mode']==='observe');
  check((fileperms($d.'/schedule-config.json')&0777)===0600);
  $invalid=$p;$invalid['check_minutes']=1;
  try{$q->setSchedule('hall-of-fame',$invalid);throw new RuntimeException('bad interval accepted');}catch(InvalidArgumentException){}
  $invalid=$s['policies']['competition'];$invalid['max_minutes']=0;
  try{$q->setSchedule('competition',$invalid);throw new RuntimeException('bad max accepted');}catch(InvalidArgumentException){}
  $l=fopen($d.'/schedule.lock','c');flock($l,LOCK_EX);
  try{$q->setSchedule('hall-of-fame',$p);throw new LogicException('lock ignored');}catch(RuntimeException){}
  flock($l,LOCK_UN);fclose($l);
  $j=$q->enqueue(['hall-of-fame']);check($q->status()['jobs'][0]['origin']==='manual');
  file_put_contents($d.'/schedule-state.json',json_encode(['schema'=>1,'widgets'=>['hall-of-fame'=>['decision'=>'unchanged','last_check'=>123,'observed'=>'private-digest']]]));
  $s=$q->status()['schedule'];check($s['widgets']['hall-of-fame']['decision']==='unchanged'&&!isset($s['widgets']['hall-of-fame']['observed']));
  // Release-mode UI must never enqueue before the one-time launcher is installed.
  $marker=$d.'/vwe-release.json';
  $head=str_repeat('b',40);
  file_put_contents($marker,json_encode(['schema'=>1,'renderer_head'=>$head,'dispatch_ref'=>'vwe-render/'.$head]));
  $release=new VideoQueueAdmin($d,$marker);check(!$release->installed());
  file_put_contents($d.'/launcher.json','{}');file_put_contents($d.'/vwe-release-launcher.py','');
  check($release->installed()&&$release->head()===$head);
  $scheduled=$release->enqueue(['competition']);
  $job=json_decode(file_get_contents($d.'/jobs/'.$scheduled['request_id'].'.json'),true);
  check($job['source_head']===$head&&$job['dispatch_ref']==='vwe-render/'.$head);
  check($q->scheduleStatus()['publication_policies']['competition']===false);
  $p=$q->setPublication('competition',true);
  check($p['enabled']===true&&$q->scheduleStatus()['publication_policies']['competition']===true);
  check($q->scheduleStatus()['publication_policies']['hall-of-fame']===false);
  check((fileperms($d.'/publication-config.json')&0777)===0600);
  $q->setPublication('competition',false);
  check($q->scheduleStatus()['publication_policies']['competition']===false);
  file_put_contents($d.'/schedule-config.json','{broken');
  check(isset($q->status()['schedule']['error'])&&$q->status()['active']===2);
  echo "VWE scheduling admin tests PASS\n";
}finally{
  foreach(glob($d.'/jobs/*')?:[] as $f)unlink($f);rmdir($d.'/jobs');foreach(glob($d.'/*')?:[] as $f)unlink($f);rmdir($d);
}
