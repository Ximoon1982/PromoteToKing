<?php
declare(strict_types=1);
use P2K\EmailAlerts\MessageRenderer as R;
require dirname(__DIR__).'/server/emailalerts/src/MessageRenderer.php';
function mustD(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL D '.$why);}
$m=['matchId'=>'900','name'=>'Match <script>alert(1)</script>','opponentName'=>'Team & club','localTime'=>'Tue, 15 Dec 2026 14:00:00 CET','reason'=>'One eligible player needed <safe>','category'=>'league','variantLabel'=>'Chess960','timeControlLabel'=>'3 d/m','ratingRangeLabel'=>'1100+','url'=>'javascript:alert(1)'];
$logo='https://images.chesscomfiles.com/uploads/v1/test.png';
foreach(['daily','weekly','critical'] as $kind){
 $r=R::render($kind,'alpha & beta',[$m],'Join <safe>',$kind==='daily'?[]:[900=>$logo]);
 mustD(str_contains($r['subject'],match($kind){'daily'=>'daily','weekly'=>'weekly','critical'=>'Critical'}),'distinct subject');
 foreach(['https://www.chess.com/club/matches/900',R::MANAGE,'Tue, 15 Dec 2026 14:00:00 CET','Variant: Chess960','Time control: 3 days per move','Rating range: 1100 and above','Why you are needed'] as $v)mustD(str_contains($r['html'],$v)&&str_contains($r['text'],$v),'content parity '.$v);
 mustD(!str_contains($r['html'],'<script>')&&!str_contains($r['html'],'javascript:')&&str_contains($r['html'],'&lt;script&gt;')&&str_contains($r['html'],'alpha &amp; beta'),'escaping and canonical match URL');
 mustD(str_contains($r['html'],'Join &lt;safe&gt;')===($kind==='critical')&&str_contains($r['text'],'Join <safe>')===($kind==='critical'),'critical note only');
 mustD(str_contains($r['html'],$logo)===($kind!=='daily'),'optional cached logo');
 mustD(!str_contains($r['html'],'max-width:600px')&&str_contains($r['html'],'width="100%"')&&str_contains($r['html'],R::LOGO)&&!str_contains($r['html'],'float:right'),'full-width responsive table branding');
 mustD(substr_count($r['html'],'text-decoration:underline!important')===3&&str_contains($r['html'],'<u>Unsubscribe from recruitment emails</u>'),'visible footer links even in token-free preview');
 mustD(str_contains($r['html'],'background:#eee9df')&&str_contains($r['html'],'color:#665d50;font-size:13px'),'restored distinct compact footer');
}
foreach(['https://images.chesscomfiles.com.evil.test/a','http://images.chesscomfiles.com/a','https://evil@images.chesscomfiles.com/a','https://images.chesscomfiles.com:444/a','javascript:alert(1)','https://images.chesscomfiles.com/a b'] as $bad)mustD(R::logo($bad)==='','reject unsafe logo');
try{R::render('daily','alpha',[]);throw new RuntimeException('Rendered empty digest');}catch(InvalidArgumentException){}
try{R::render('daily','alpha',[['matchId'=>'<script>']]);throw new RuntimeException('Rendered invalid ID');}catch(InvalidArgumentException){}
echo "PASS PRA-D HTML/plain text renderer, branded digest/critical distinctions, escaped content, cache-logo allowlist and empty-digest refusal\n";

use P2K\EmailAlerts\MemberReason as M;
$manual=['manualCritical'=>true,'reason'=>'Administrator-requested reinforcement'];
$odds=['before'=>.1,'after'=>.15,'evidence'=>'complete-registration-v1','boardsBefore'=>2,'boardsAfter'=>2,'scoreShareGain'=>.02,'full'=>true];
mustD(!str_contains(M::describe($manual+['winOdds'=>$odds]),'%')&&str_contains(M::describe($manual+['winOdds'=>$odds]),'strengthen'),'exact five pp omitted, qualitative impact preserved');
$odds['after']=.1501;
mustD(str_contains(M::describe($manual+['winOdds'=>$odds]),'10% to 15%')&&str_contains(M::describe($manual+['winOdds'=>$odds]),'administration'),'strictly above five pp displays reliable projection');
$odds['before']=.91;$odds['after']=.942;
mustD(!str_contains(M::describe($manual+['winOdds'=>$odds]),'%'),'high win chance with small gain remains qualitative');
$odds['before']=-.2;$odds['after']=.7;
mustD(!str_contains(M::describe($manual+['winOdds'=>$odds]),'%'),'invalid odds not presented');
$d=['rosterComplete'=>true,'oursCount'=>2,'opponentCount'=>2,'oursRatings'=>[1600,1300],'opponentRatings'=>[1500,1400]];
$l=['minimumPlayers'=>2,'maximumPlayers'=>2,'minRating'=>0,'maxRating'=>1800];
$need=['priority'=>false,'below'=>false,'fitMode'=>'none','projectedOpponent'=>0];
mustD(M::project($d,$l,1800,$need)===null,'automatic relevance unchanged');
$impact=M::project($d,$l,1800,$need,true);
mustD(is_array($impact)&&$impact['after']>$impact['before']+.05&&str_contains(M::describe($manual+['winOdds'=>$impact]),'%'),'manual contribution independent of Radar relevance');
$d['oursCount']=3;mustD(M::project($d,$l,1800,$need,true)===null,'missing rating never manufactures projection');
$one=array_replace($m,['timeControlLabel'=>'1 d/m','ratingRangeLabel'=>'0–1800']);
$r=R::render('critical','alpha',[$one]);
foreach(['Time control: 1 day per move','Rating range: 0–1800','Starts:'] as $label)mustD(str_contains($r['html'],$label)&&str_contains($r['text'],$label),'explicit fact label '.$label);
echo "PASS F refinement explicit facts, restored footer, actual manual contribution and strict five percentage-point threshold\n";
