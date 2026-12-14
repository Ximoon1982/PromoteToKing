<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/CareerProgression.php';
use P2K\TeamPoints\CareerProgression as C;
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$d=C::displayMonths([['month'=>'2024-05','points'=>10],['month'=>'2025-01','points'=>5]],'2024-03-15','2026-12-14');
$m=C::displayMonths([['month'=>'2026-05','points'=>80],['month'=>'2026-07','points'=>78]],null,'2026-12-14');
check(count($d)===34&&$d[0]['month']==='2024-03'&&$d[0]['points']===0.0,'Daily first participation');
check(count($m)===8&&$m[0]['month']==='2026-05'&&$m[1]['points']===0.0,'Independent MCA range and gap');
check(end($d)['cumulative_points']===15.0&&end($m)['cumulative_points']===158.0,'Totals preserved through current month');
check(C::displayMonths([],null,'2026-12-14')===[],'No fabricated activity');
check(count(C::displayMonths([],'2026-11-03','2026-12-14'))===2,'Started Daily without completed games');
echo "PASS CGR independent monthly ranges, gaps, no activity, totals\n";
