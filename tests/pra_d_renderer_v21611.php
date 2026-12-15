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
 foreach(['https://www.chess.com/club/matches/900',R::MANAGE,'Tue, 15 Dec 2026 14:00:00 CET','Chess960','1100+','Why you are needed'] as $v)mustD(str_contains($r['html'],$v)&&str_contains($r['text'],$v),'content parity '.$v);
 mustD(!str_contains($r['html'],'<script>')&&!str_contains($r['html'],'javascript:')&&str_contains($r['html'],'&lt;script&gt;')&&str_contains($r['html'],'alpha &amp; beta'),'escaping and canonical match URL');
 mustD(str_contains($r['html'],'Join &lt;safe&gt;')===($kind==='critical')&&str_contains($r['text'],'Join <safe>')===($kind==='critical'),'critical note only');
 mustD(str_contains($r['html'],$logo)===($kind!=='daily'),'optional cached logo');
 mustD(!str_contains($r['html'],'max-width:600px')&&str_contains($r['html'],'width="100%"')&&str_contains($r['html'],R::LOGO)&&!str_contains($r['html'],'float:right'),'full-width responsive table branding');
 mustD(substr_count($r['html'],'text-decoration:underline!important')===3&&str_contains($r['html'],'<u>Unsubscribe from recruitment emails</u>'),'visible footer links even in token-free preview');
}
foreach(['https://images.chesscomfiles.com.evil.test/a','http://images.chesscomfiles.com/a','https://evil@images.chesscomfiles.com/a','https://images.chesscomfiles.com:444/a','javascript:alert(1)','https://images.chesscomfiles.com/a b'] as $bad)mustD(R::logo($bad)==='','reject unsafe logo');
try{R::render('daily','alpha',[]);throw new RuntimeException('Rendered empty digest');}catch(InvalidArgumentException){}
try{R::render('daily','alpha',[['matchId'=>'<script>']]);throw new RuntimeException('Rendered invalid ID');}catch(InvalidArgumentException){}
echo "PASS PRA-D HTML/plain text renderer, branded digest/critical distinctions, escaped content, cache-logo allowlist and empty-digest refusal\n";
