<?php
declare(strict_types=1);
function check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
function rmTree(string $p):void{if(!is_dir($p))return;foreach(new FilesystemIterator($p) as $f){if($f->isDir()&&!$f->isLink())rmTree($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
$root=sys_get_temp_dir().'/p2k-vwe-sources-'.bin2hex(random_bytes(6));mkdir($root,0700);
try{
 foreach(['TeamFrance'=>'team-france','TGP'=>'the-golden-phoenix'] as $club=>$slug){
    $base=dirname(__DIR__).'/'.$club.'/Widget';$target=$root.'/'.$club;mkdir($target.'/src',0700,true);mkdir($target.'/data/cache',0700,true);
    foreach(['api.php','config.php','src/Store.php','src/ChessApi.php','src/Auth.php'] as $name)copy($base.'/'.$name,$target.'/'.$name);
    $run=function(string $action)use($target):array{
        $code='$_GET=["action"=>'.var_export($action,true).']; require '.var_export($target.'/api.php',true).';';
        $out=shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code));
        return json_decode((string)$out,true,512,JSON_THROW_ON_ERROR);
    };
    $state=['schemaVersion'=>4,'revision'=>7,'updatedAt'=>null,'items'=>[['matchId'=>'100','enabled'=>true,'urgent'=>true]],'liveItems'=>[],'arenas'=>[],'layout'=>['arenaRows'=>1,'dailyRows'=>2,'liveRows'=>1]];
    $stateFile=$target.'/data/showcase.json';file_put_contents($stateFile,json_encode($state));$original=file_get_contents($stateFile);
    $url='https://api.chess.com/pub/match/100';
    $cache=$target.'/data/cache/'.hash('sha256',$url).'.json';
    $m=['@id'=>$url,'name'=>'1WL fixture','status'=>'registered','start_time'=>time()+7200,'settings'=>['time_class'=>'daily','time_control'=>'1/259200','max_rating'=>1800,'min_team_players'=>2],
      'teams'=>['team1'=>['@id'=>'https://api.chess.com/pub/club/'.$slug,'name'=>$club,'players'=>[['username'=>'PrivateName','rating'=>1500]]],
      'team2'=>['@id'=>'https://api.chess.com/pub/club/opponent','name'=>'Opponent','players'=>[['username'=>'Other','rating'=>1600]]]]];
    file_put_contents($cache,json_encode($m));
    $r=$run('video-source');check($r['ok']===true&&count($r['cards'])===1&&$r['selectionRevision']===7,$club.' valid cache snapshot');
    check(!isset($r['cards'][0]['ourTeam']['players'][0]['username']),$club.' projected rating only');
    check(file_get_contents($stateFile)===$original,$club.' no state writes');
    touch($cache,time()-901);$r=$run('video-source');check($r['ok']===false,$club.' stale roster refused');
    $m['teams']['team2']['players'][0]['rating']=null;file_put_contents($cache,json_encode($m));touch($cache);
    check($run('video-source')['ok']===false,$club.' missing rating refused');
    $m['teams']['team2']['players'][0]['rating']=1600;$m['status']='finished';file_put_contents($cache,json_encode($m));
    $r=$run('video-source');check($r['ok']===true&&$r['cards']===[],$club.' finished omitted');
    check(file_get_contents($stateFile)===$original,$club.' no prune on GET');
    check($run('video-refresh')['ok']===false,$club.' query cannot invoke refresh');
    $out=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($target.'/api.php').' --video-refresh');
    $r=json_decode((string)$out,true,512,JSON_THROW_ON_ERROR);check($r['ok']===true&&$r['requests']===0&&$r['pruned']===1,$club.' CLI prunes only positive evidence');
    echo "PASS $club: cache-only, strict stale/partial rejection, no GET mutation, CLI confirmed prune\n";
 }
}finally{rmTree($root);}
