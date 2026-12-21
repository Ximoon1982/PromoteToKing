<?php
declare(strict_types=1);
require __DIR__.'/../server/shared/FilesystemCache.php';
use P2K\Shared\FilesystemCache;
$root=sys_get_temp_dir().'/p2k-cache1-'.bin2hex(random_bytes(6));
function must($v,string $message):void{if(!$v)throw new RuntimeException($message);}
function clean(string $d):void{if(!is_dir($d))return;foreach(scandir($d) as $p){if($p==='.'||$p==='..')continue;$f=$d.'/'.$p;is_dir($f)?clean($f):unlink($f);}rmdir($d);}
try {
 $c=new FilesystemCache(['cache_dir'=>$root,'cache_shard_depth'=>0]);
 $good='https://api.chess.com/pub/tournament/healthy';$bad='https://api.chess.com/pub/tournament/broken';
 $file=$root.'/'.hash('sha256',$bad).'.json.gz';
 $c->put($good,200,'{"name":"existing"}','good',null,600);
 foreach(['{"partial":','', 'null','42','"not an object"'] as $body){
  $payload=['url_hash'=>hash('sha256',$bad),'status_code'=>200,'body_json'=>$body,'etag'=>'obsolete','fetched_at'=>time(),'expires_at'=>time()+600];
  file_put_contents($file,gzencode(json_encode($payload)));
  must($c->get($bad)===null,'corrupted body must be a miss, without its validators');
  must($c->get($good)['etag']==='good','unrelated cache preserved');
 }
 file_put_contents($file,'partial gzip');must($c->get($bad)===null,'partial gzip missed');
 file_put_contents($file,gzencode('{'));must($c->get($bad)===null,'partial wrapper missed');
 $c->put($bad,200,'{"name":"recovered"}','current',null,600);
 must($c->get($bad)['body_json']==='{"name":"recovered"}','normal atomic replacement');
 $c->put($bad,404,null,null,null,600);must($c->get($bad)['status_code']===404,'negative cache retained');
 must($c->get($good)['body_json']==='{"name":"existing"}','unrelated entry retained');
 echo "PASS CACHE1 corrupt body, wrapper, gzip, normal replacement and negative cache\n";
} finally {clean($root);}
