<?php
declare(strict_types=1);
$root=__DIR__.'/../server/team-points/src/';
foreach(['Repository.php','LiveRanksService.php','ClubReports/ReportPeriod.php','ClubReports/RecognitionPolicy.php','ClubReports/PublicationContent.php'] as $f)require_once $root.$f;
use P2K\TeamPoints\{Repository,LiveRanksService};
use P2K\TeamPoints\ClubReports\{PublicationContent as P,RecognitionPolicy,ReportPeriod};
function check(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
$daily=['tables'=>[['title'=>'Daily','columns'=>['#','Player','Points'],'rows'=>[[1,['text'=>'ximoon','url'=>'https://www.chess.com/member/ximoon'],50]]],['title'=>'Top 32 KO candidates','columns'=>['#','Player','Points','Net wins'],'rows'=>[[1,['text'=>'ximoon','url'=>'https://www.chess.com/member/ximoon'],50,40],[2,'@other',30,20]]]],'recognition_policy'=>'keep'];
$n=P::normalize('daily',$daily);check(count($n['tables'])===1&&$n['tables'][0]['rows'][0][1]==='@ximoon'&&$n['name_lists'][0]['names']===['@ximoon','@other']&&$n['recognition_policy']==='keep','Legacy KO and player links');check(P::normalize('daily',$n)===$n,'Idempotent projection');
$t=P::normalize('tournaments',['tables'=>[['columns'=>['Date','Tournament','Gold','Silver','Bronze'],'rows'=>[['2026-11-01',['text'=>'Match','url'=>'https://www.chess.com/tournament/test'],'Ximoon, @other',null,'third']]]]]);
check($t['tables'][0]['rows'][0][2]==='@Ximoon, @other'&&$t['tables'][0]['rows'][0][3]===null&&is_array($t['tables'][0]['rows'][0][1]),'Medal mentions, match links preserved');
$t=P::normalize('trophies',['tables'=>[['columns'=>['Date','Award','League','Competition','Description'],'rows'=>[['date','award','league','competition','remove']]]]]);
check(count($t['tables'][0]['columns'])===4&&count($t['tables'][0]['rows'][0])===4,'Remove description');
$p=ReportPeriod::make('monthly',2026,11);
$policy=RecognitionPolicy::fromEvidence([['username_key'=>'ximoon','current_member'=>1],['username_key'=>'other','current_member'=>1],['username_key'=>'closed','current_member'=>1,'account_status'=>'closed:fair_play']],[],[],[],[['username_key'=>'oldname','canonical_username_key'=>'ximoon','trusted'=>1]]);
$catalog=P::rankCatalog('daily-promotions',Repository::dailyRankDefinitions());$live=P::rankCatalog('live-promotions',LiveRanksService::thresholds());
check(count($catalog)===16&&count($live)===6,'Canonical rank families');
foreach(array_merge($catalog,$live) as $r)check(is_file(__DIR__.'/../'.str_replace('https://www.promotetoking.org/','',$r['artwork'])),'Artwork exists: '.$r['artwork']);
$row=static fn($u,$k,$d,$precision)=>['username_key'=>$u,'achievement_key'=>$k,'earned_at'=>$d,'earned_at_precision'=>$precision];
$rows=[$row('ximoon','daily-pawn','2026-11-01','game-time'),$row('oldname','daily-king','2026-11-12','game-time'),$row('other','daily-rook','2026-11-03','first-recorded'),$row('other','daily-knight','2026-12-01','game-time'),$row('closed','daily-diamond-king','2026-11-10','game-time'),$row('former','daily-bishop','2026-11-02','game-time')];
$r=P::promotions($rows,$catalog,'daily-promotions',$p,$policy,true);check(count($r['name_lists'])===1&&$r['name_lists'][0]['title']==='King'&&$r['name_lists'][0]['names']===['@ximoon']&&$r['uncertain_players']===1,'Highest verified rank, date, identity and current membership');
$r=P::promotions([$row('ximoon','live-rank-pawn','2026-11-02','mca-event-date'),$row('ximoon','live-rank-knight','2026-11-03','mca-upload-fallback'),$row('other','live-rank-bishop','2026-11-03','mca-interpolated')],$live,'live-promotions',$p,$policy,true);
check(count($r['name_lists'])===1&&$r['name_lists'][0]['title']==='Live Pawn'&&$r['uncertain_players']===2,'Only known MCA event dates');
echo "PASS: mentions, compact KO, trophy columns, canonical rank art, verified dated promotions, alias deduplication and eligibility\n";
