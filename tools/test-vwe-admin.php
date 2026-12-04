<?php
require __DIR__.'/../server/widgets/src/VideoQueueAdmin.php';
use P2K\Widgets\VideoQueueAdmin;
function check($b){if(!$b)throw new RuntimeException('check failed');}
$d=sys_get_temp_dir().'/vwe-admin-'.bin2hex(random_bytes(8));mkdir($d,0700);mkdir($d.'/jobs',0700);
file_put_contents($d.'/vwe-queue.py','');file_put_contents($d.'/token','dummy');file_put_contents($d.'/trusted-head',str_repeat('a',40));
$q=new VideoQueueAdmin($d);check($q->installed());$j=$q->enqueue(['hall-of-fame','competition']);
$s=$q->status();check($s['active']===1&&$s['total']===1&&$s['jobs'][0]['request_id']===$j['request_id']);
$p=$d.'/jobs/'.$j['request_id'].'.json';$raw=file_get_contents($p);check(str_contains($raw,'"staged":{}'));
try{$q->enqueue(['hall-of-fame']);throw new RuntimeException('duplicate accepted');}catch(InvalidArgumentException){}
try{$q->preview('../bad','competition');throw new RuntimeException('unsafe preview accepted');}catch(InvalidArgumentException){}
$x=json_decode($raw,true);$x['status']='partial_failure';$x['staged']=['hall-of-fame'=>['bytes'=>32,'sha256'=>str_repeat('a',64)]];
file_put_contents($p,json_encode($x));$r=$q->enqueue([],$j['request_id']);$s=$q->status();
check($s['jobs'][0]['widgets']===['competition']&&$s['jobs'][0]['attempt']===2);
try{$q->enqueue([],$j['request_id']);throw new RuntimeException('repeat retry accepted');}catch(InvalidArgumentException){}
foreach(glob($d.'/jobs/*') as $f)unlink($f);rmdir($d.'/jobs');foreach(glob($d.'/*') as $f)unlink($f);rmdir($d);
echo "VWE admin queue tests PASS\n";
