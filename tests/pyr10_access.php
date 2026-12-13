<?php
declare(strict_types=1);
// Execute the real view/sharing endpoint with a deterministic membership and
// OAuth boundary; all storage, comparison and publication checks are real.
namespace P2K\TeamPoints {
    class ApiException extends \Exception {public int $httpStatus=403;public string $errorCode='DENIED';}
    class Auth {static function requireAdmin():void{if(getenv('PYR_VIEWER')!=='admin')\api_error(403,'ADMIN_REQUIRED','Denied');}}
    class PreviewIsolation {static function active():bool{return getenv('PYR_PREVIEW')==='1';}}
    class OAuthSession {
        static function authenticatedUsername(bool $close=true):string{return (string)getenv('PYR_VIEWER');}
        static function assertCsrf(string $value):void{if($value!=='csrf-test')\api_error(403,'OAUTH_CSRF','Denied');}
    }
}
namespace P2K\Shared {
    class FilesystemCache {static function runtimeRoot(array $cfg):string{return (string)getenv('PYR_ROOT');}static function ensureProtectedDirectory(string $r):void{if(!is_dir($r))mkdir($r,0700,true);}}
}
namespace P2K\TeamPoints\PersonalRecap {
    class Metrics {
        const SCHEMA=4,EXCLUSIVE='2026-12-11';
        static function key(string $s):string{if(!preg_match('/^[a-z0-9_-]{1,80}$/D',strtolower($s)))throw new \InvalidArgumentException('Invalid username');return strtolower($s);}
        static function open():self{return new self;}
        function member(string $n):?array{return in_array($n,['ximoon','other','admin'],true)?['username'=>$n]:null;}
        function seniorityFor(string $n):array{return ['days'=>20];}
        function refreshVariantBreakdown(array $r):array{return $r;}
        function compute(string $n):array{throw new \RuntimeException('Unexpected generation');}
    }
    class Reference {static function cached():array{throw new \RuntimeException('Unexpected reference rebuild');}}
}
namespace {
    use P2K\TeamPoints\PersonalRecap\Store;
    require __DIR__.'/../server/team-points/src/PersonalRecap/Store.php';
    require __DIR__.'/../server/team-points/src/PersonalRecap/Comparison.php';
    function p2k_tp_config():array{return [];}
    function json_response(int $code,array $value):never{echo json_encode([$code,$value],JSON_THROW_ON_ERROR);exit;}
    function api_error(int $code,string $key,string $message):never{json_response($code,['ok'=>false,'error'=>['code'=>$key,'message'=>$message]]);}
    function require_write_header(string $v):void{if(getenv('PYR_HEADER')!==$v)api_error(403,'HEADER','Denied');}
    function require_admin_write(string $v):void{api_error(403,'ADMIN_REQUIRED','Denied');}
    function body_json(int $n):array{return json_decode((string)getenv('PYR_BODY'),true)?:[];}
    function check(bool $c,string $m):void{if(!$c)throw new RuntimeException($m);}
    if(($argv[1]??'')==='endpoint'){
        $_GET=json_decode((string)getenv('PYR_QUERY'),true);$_SERVER['REQUEST_METHOD']=getenv('PYR_METHOD')?:'GET';
        $src=file_get_contents(__DIR__.'/../server/team-points/public/personal-recap.php');
        $src=preg_replace('/^require_once .*;\r?$/m','',$src,-1,$n);check($n===2,'Endpoint bootstrap changed');
        eval(substr($src,5));exit;
    }
    $root=sys_get_temp_dir().'/pyr10-'.bin2hex(random_bytes(6));$dir=$root.'/personal-recap/2026';mkdir($dir,0700,true);
    $fixture=json_decode(file_get_contents(__DIR__.'/personal_recap_v2165_fixture.json'),true);
    $members=['ximoon','other','former'];$done=array_fill_keys($members,'done');
    foreach($members as $n){$r=$fixture;$r['member']=$n;$r['checks']=['secret'=>true];$r['warnings']=['internal'];file_put_contents($dir.'/member-'.$n.'.json',json_encode($r));}
    file_put_contents($dir.'/campaign.json',json_encode(['schema'=>4,'members'=>$members,'done'=>$done,'errors'=>[],'published'=>true]));
    file_put_contents($dir.'/comparison.json',json_encode(['schema'=>4,'revision'=>4,'members'=>2,'axes'=>[]]));
    file_put_contents($dir.'/views.json',json_encode(['ximoon'=>['views'=>5,'first'=>'legacy','last'=>'legacy']]));
    $campaign=hash_file('sha256',$dir.'/campaign.json');$recap=hash_file('sha256',$dir.'/member-ximoon.json');$ref=hash_file('sha256',$dir.'/comparison.json');
    function request(string $viewer,array $query=[],string $method='GET',array $body=[],string $header='',bool $preview=false):array{
        global $root;
        $env=['PYR_ROOT'=>$root,'PYR_VIEWER'=>$viewer,'PYR_QUERY'=>json_encode($query),'PYR_METHOD'=>$method,'PYR_BODY'=>json_encode($body),'PYR_HEADER'=>$header,'PYR_PREVIEW'=>$preview?'1':'0'];
        $proc=proc_open([PHP_BINARY,__FILE__,'endpoint'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);foreach($pipes as $p)fclose($p);check(proc_close($proc)===0,'Endpoint execution: '.$err);
        $v=json_decode($out,true);check(is_array($v),'Invalid response '.$out.' '.$err);return $v;
    }
    try{
        check(request('')[0]===401,'Generic route still authenticates');
        [$code,$v]=request('',['member'=>'XIMOON']);check($code===200&&!$v['sharing']['owner']&&$v['sharing']['public']&&!array_key_exists('checks',$v['recap'])&&!array_key_exists('warnings',$v['recap']),'Public named link and no diagnostics');
        check(request('other',['member'=>'ximoon'])[0]===200,'Authenticated other viewer can view public');
        check(request('',['member'=>'former'])[0]===404,'Departed member unavailable');
        check(request('',['member'=>'missing'])[0]===404,'Missing member unavailable');
        $q=['action'=>'sharing'];$b=['public'=>false,'csrf'=>'csrf-test','member'=>'other'];$h='personal-recap-sharing';
        check(request('',$q,'POST',$b,$h)[0]===401,'Anonymous sharing denied');
        check(request('ximoon',$q,'POST',$b)[0]===403,'Same-origin header required');
        check(request('ximoon',$q,'POST',['public'=>false,'csrf'=>'wrong'],$h)[0]===403,'CSRF required');
        check(request('ximoon',$q,'POST',$b,$h,true)[0]===403,'Preview write denied');
        check(request('ximoon',$q,'POST',$b,$h)[0]===200,'Owner opted out');
        check(request('',['member'=>'ximoon'])[0]===404,'Private link denied anonymously');
        check(request('other',['member'=>'ximoon'])[0]===404,'Private link denied to another user');
        check(request('ximoon')[0]===200,'Private owner access retained');
        check(request('',['member'=>'other'])[0]===200,'Other member sharing unaffected by spoofed body member');
        check(request('ximoon',$q,'POST',['public'=>true,'csrf'=>'csrf-test'],$h)[0]===200,'Owner re-enabled sharing');
        check(request('',['member'=>'ximoon'])[0]===200,'Public access restored');
        $s=new Store($dir);$v=$s->views()['ximoon'];check($v['anonymous']===2&&$v['authenticated']===7&&$v['views']===9&&$v['owner']===6&&$v['other_authenticated']===1&&$v['historical_signed_in']===0&&$v['first']==='legacy','Legacy views retained and access classes tracked');
        check(hash_file('sha256',$dir.'/campaign.json')===$campaign&&hash_file('sha256',$dir.'/member-ximoon.json')===$recap&&hash_file('sha256',$dir.'/comparison.json')===$ref,'No regeneration or campaign/reference change');
        $s->publication(false);check(request('',['member'=>'ximoon'])[0]===404,'Unpublished data protected');
        echo "PASS PYR10 anonymous named view, owner-only opt-out, CSRF, preview guard, current membership, analytics, unchanged saved data and publication gate\n";
    }finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);rmdir(dirname($dir));rmdir($root);}
}
