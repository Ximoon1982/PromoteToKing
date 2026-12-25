<?php
declare(strict_types=1);
// Exercise actual multiGet loop, admission, headers, response selection and attestation,
// replacing only cURL and the coordinator/telemetry dependencies with deterministic fixtures.
namespace P2K\Shared {
    final class SharedChessGateway {
        public static array $ingested=[];
        public function __construct(...$args){}
        public function ingestAttestedOAuth(...$args):bool{self::$ingested[]=$args;return true;}
    }
}
namespace P2K\TeamPoints {
    final class OAuthRateCoordinator {
        public static int $reservations=0;
        public static array $feedbacks=[];
        public function __construct(string $token){}
        public static function callerCeiling(float $rate):float{return 20;}
        public static function policy():array{return ['initial_rate_cps'=>20];}
        public function announceTraffic(string $traffic):void{}
        public function snapshot():array{return ['rate_target_cps'=>20,'effective_ceiling_cps'=>20,'cooldown_remaining_ms'=>0];}
        public function reserveLaunch(...$args):array{
            self::$reservations++;
            return ['reserved'=>true,'slot'=>microtime(true)-.01,'rate_target_cps'=>20,
                'cooldown_remaining_ms'=>Fixture::$defer&&count(Fixture::$calls)>0?3000:0];
        }
        public function recordLaunch():float{return 20;}
        public function feedback(array $statuses,...$args):array{self::$feedbacks=array_merge(self::$feedbacks,$statuses);return $this->snapshot();}
        public function diagnostics():array{return [];}
    }
    final class RuntimeTelemetry { public static array $events=[];public static function record(...$args):void{self::$events[]=$args;} }
    final class Fixture {
        public static array $calls=[],$replies=[];
        public static bool $defer=false;
    }
    function curl_multi_init(){return (object)['pending'=>[],'done'=>[]];}
    function curl_multi_setopt(...$args){return true;}
    function curl_init($url){return (object)['url'=>$url,'options'=>[],'reply'=>[]];}
    function curl_setopt_array($ch,$options){$ch->options=$options;return true;}
    function curl_multi_add_handle($mh,$ch){$mh->pending[]=$ch;return CURLM_OK;}
    function curl_multi_exec($mh,&$running){
        foreach($mh->pending as $ch){
            $ch->reply=array_shift(Fixture::$replies);
            if(!is_array($ch->reply))throw new \RuntimeException('unexpected extra request');
            Fixture::$calls[]=['url'=>$ch->url,'headers'=>$ch->options[CURLOPT_HTTPHEADER],'timeout'=>$ch->options[CURLOPT_TIMEOUT]];
            foreach($ch->reply['headers'] as $name=>$value)($ch->options[CURLOPT_HEADERFUNCTION])($ch,"$name: $value\r\n");
            $mh->done[]=['handle'=>$ch];
        }
        $mh->pending=[];$running=0;return CURLM_OK;
    }
    function curl_multi_info_read($mh){return array_shift($mh->done);}
    function curl_getinfo($ch,$key){return $key===CURLINFO_RESPONSE_CODE?$ch->reply['status']:0;}
    function curl_multi_getcontent($ch){return json_encode($ch->reply['body']);}
    function curl_multi_remove_handle(...$args){return CURLM_OK;}
    function curl_multi_select(...$args){return 0;}
    function curl_multi_close(...$args){}
    function curl_close(...$args){}
}
namespace {
    use P2K\TeamPoints\{OAuthSession,OAuthRateCoordinator,Fixture};
    use P2K\Shared\SharedChessGateway;
    function p2k_tp_config(){return ['app'=>[]];}
    require __DIR__.'/../server/team-points/src/OAuthSession.php';
    const URL='https://api.chess.com/pub/match/5011680';
    function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
    function reply(?int $age,int $count,int $status=200,?int $modified=null,string $id=URL,?int $dateLag=0):array{
        $h=['content-type'=>'application/json'];if($dateLag!==null)$h['date']=gmdate('D, d M Y H:i:s',time()-$dateLag).' GMT';
        if($age!==null)$h['age']=(string)$age;if($modified!==null)$h['last-modified']=gmdate('D, d M Y H:i:s',time()-$modified).' GMT';
        if($status===429)$h['retry-after']='3';
        return ['status'=>$status,'headers'=>$h,'body'=>['@id'=>$id,'teams'=>['team1'=>['players'=>array_fill(0,$count,['rating'=>1300])],'team2'=>['players'=>[]]]]];
    }
    function run(array $replies,bool $fresh=true,bool $defer=false,string $traffic='foreground'):array{
        Fixture::$replies=$replies;Fixture::$calls=[];Fixture::$defer=$defer;OAuthRateCoordinator::$reservations=0;OAuthRateCoordinator::$feedbacks=[];SharedChessGateway::$ingested=[];
        $method=new ReflectionMethod(OAuthSession::class,'multiGet');
        $headers=(new ReflectionMethod(OAuthSession::class,'freshMatchHeaders'))->invoke(null,URL,['if-none-match'=>'old'], $fresh);
        $r=$method->invoke(null,[['id'=>'1','url'=>URL,'headers'=>$headers,'fresh_match'=>$fresh]],'fake-token',1,20.0,$traffic);
        ck(count($r['results'])===1&&$r['batch_size']===1,'logical request accounting');
        ck($r['launched']===count(Fixture::$calls),'physical calls accounting');
        ck(count(Fixture::$replies)===0,'expected requests not made');
        return $r;
    }
    foreach([0,42,956,null] as $age){
        $r=run([reply($age,128)]);
        ck($r['launched']===1&&OAuthRateCoordinator::$reservations===1,'one admitted upstream request');
        ck($r['results'][0]['fresh_match']===true&&$r['results'][0]['upstream_checked_at_ms']>0,'scoped response metadata');
        ck(($r['results'][0]['headers']['age']??null)===($age===null?null:(string)$age),'age propagated');
        ck(in_array('Authorization: Bearer fake-token',Fixture::$calls[0]['headers'],true),'OAuth route unchanged');
        ck(in_array('if-none-match: old',Fixture::$calls[0]['headers'],true),'validator retained');
        ck(!array_filter(Fixture::$calls[0]['headers'],fn($h)=>str_starts_with($h,'cache-control:')||str_starts_with($h,'pragma:')),'no special cache-bypass headers');
        ck(count(SharedChessGateway::$ingested)===(in_array($age,[0,42],true)?1:0),'only recent explicit 200 attested');
    }
    $r=run([reply(0,128,304)]);
    ck($r['results'][0]['status']===304&&$r['results'][0]['fresh_match']===true,'304 metadata preserved');
    ck(count(SharedChessGateway::$ingested)===0,'no payload attestation on 304');
    foreach([401,403,429,503] as $status){
        $r=run([reply(956,127,$status)]);
        ck($r['launched']===1&&$r['results'][0]['status']===$status,'no bypass of failure '.$status);
    }
    $r=run([reply(0,127,200,null,URL,956)]);
    ck(count(SharedChessGateway::$ingested)===0,'old HTTP date prevents attestation');
    $r=run([reply(956,128)],false);
    ck($r['launched']===1&&count(SharedChessGateway::$ingested)===1&&in_array('if-none-match: old',Fixture::$calls[0]['headers'],true),'ordinary conditional unchanged');
    echo "PASS MAF5 actual multiGet: existing validators/admission, 200 and 304 metadata, scoped attestation and no duplicate route\n";
}
