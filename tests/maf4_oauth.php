<?php
declare(strict_types=1);
require __DIR__.'/../server/team-points/src/OAuthSession.php';
$method=new ReflectionMethod(\P2K\TeamPoints\OAuthSession::class,'freshMatchHeaders');
$match='https://api.chess.com/pub/match/5012416';
$headers=['accept'=>'application/json','if-none-match'=>'old','if-modified-since'=>'yesterday'];
function check(bool $value,string $message):void {if(!$value)throw new RuntimeException($message);}
check($method->invoke(null,$match,$headers,true)===['accept'=>'application/json','cache-control'=>'no-cache, max-age=0','pragma'=>'no-cache'],'fresh match must revalidate full representation');
check($method->invoke(null,$match,$headers,false)===$headers,'ordinary match must retain validators');
foreach(['https://api.chess.com/pub/club/promote-to-king/matches',$match.'?x=1',$match.'/2','https://other.invalid/pub/match/5012416'] as $url)
 check($method->invoke(null,$url,$headers,true)===$headers,'unrelated request must remain unmodified: '.$url);
echo "PASS MAF4 scoped upstream OAuth request headers\n";
