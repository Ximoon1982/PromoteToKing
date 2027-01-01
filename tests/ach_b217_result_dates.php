<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/CareerProgression.php';
use P2K\TeamPoints\CareerProgression as C;
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function row(int $id,string $start,?string $end,string $result='win',string $opp='rival',string $status='finished'):array{
    return ['match_id'=>$id,'start_time'=>$start,'end_time'=>$end,'result'=>$result,'opponent_slug'=>$opp,'status'=>$status,
        'p2k_score'=>$result==='loss'?0:2,'opponent_score'=>$result==='win'?1:($result==='draw'?2:1),
        'player_points_x2'=>4,'match_name'=>"Match $id",'match_url'=>"https://www.chess.com/club/matches/$id"];
}
$cutoff='2027-01-01 10:00:00';$rows=[];
for($i=1;$i<=10;$i++)$rows[]=row($i,sprintf('2026-01-%02d 00:00:00',$i),sprintf('2026-02-%02d 00:00:00',11-$i));
$a=C::matchResultAwards($rows,$cutoff);
must($a['winning-side-10']['at']==='2026-02-10 00:00:00'&&$a['winning-side-10']['source_name']==='Match 1','Tenth finish, not tenth start');
must($a['photo-finish-5']['at']==='2026-02-05 00:00:00'&&$a['photo-finish-5']['source_name']==='Match 6','Fifth close finish');
must($a['match-winner-1']['source_name']==='Match 10'&&$a['match-winner-5']['source_name']==='Match 6','Decisive result chronology');
$rows[]=row(11,'2026-01-01 00:00:00',null);
$a=C::matchResultAwards($rows,$cutoff);
must($a['winning-side-10']['at']===null&&$a['winning-side-10']['precision']==='threshold-reconciled','Undated qualifying event prevents exact first crossing');
must(C::matchResultAwards([row(12,'2026-01-01 00:00:00',null,'draw')],$cutoff)['match-saver-1']['at']===null,'Undated draw is ownership only');
$loss=row(13,'2026-01-02 00:00:00','2026-02-01 00:00:00','loss');
$win=row(14,'2026-01-01 00:00:00','2026-02-02 00:00:00');
$a=C::matchResultAwards([$win,$loss],$cutoff);
must($a['rivalry-turnaround']['at']===$win['end_time'],'Earlier-starting win after completed loss');
$win['end_time']=$loss['end_time'];must(!isset(C::matchResultAwards([$loss,$win],$cutoff)['rivalry-turnaround']),'Same-second events do not prove prior loss');
$win['end_time']='2026-01-30 00:00:00';must(!isset(C::matchResultAwards([$loss,$win],$cutoff)['rivalry-turnaround']),'Loss after win does not count');
must(C::matchResultAwards([row(21,'2026-01-02 00:00:00','2026-01-01 00:00:00'),row(22,'2026-01-02 00:00:00','2027-01-02 00:00:00'),row(23,'2026-01-02 00:00:00','2026-02-01 00:00:00','win','rival','in_progress'),row(24,'2026-01-02 00:00:00','2026-02-01 00:00:00','unknown')],$cutoff)===[],'Invalid, future, ongoing, unknown results excluded');
echo "PASS ACH-B deterministic results chronology, tie, uncertainty and eligibility\n";
