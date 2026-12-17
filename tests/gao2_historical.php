<?php
use P2K\Green\AcquisitionReuse as R;
require_once __DIR__.'/gao1_reuse.php';
$now=time();$m=['match_id'=>12,'status'=>'in_progress','index_bucket'=>'in_progress','verified_club_slug'=>'promote-to-king','club_verified'=>1,'is_void'=>0,'fact_source'=>'api','trusted_legacy'=>0,'payload_hash'=>str_repeat('a',64),'time_class'=>'daily','opponent_url'=>'https://www.chess.com/club/rivals','last_http_status'=>404,'last_verified_at'=>gmdate('Y-m-d H:i:s',$now-7200),'start_epoch'=>$now-86400,'board_count'=>2,'p2k_score'=>1,'opponent_score'=>0.5];
$p=R::analyzerHistorical($m,[],'promote-to-king',$now);
must($p['partial']===true&&$p['detail']['boards']===2&&!isset($p['detail']['teams']['team1']['players']),'404 partial board reuse');
must(R::analyzerHistorical(array_replace($m,['last_http_status'=>410]),[],'promote-to-king',$now)===null,'410 rejected');
must(R::analyzerHistorical(array_replace($m,['index_bucket'=>'finished']),[],'promote-to-king',$now)===null,'status conflict rejected');
$players=[['username_key'=>'alpha','username'=>'Alpha','is_p2k'=>1,'board_no'=>1],['username_key'=>'rival','username'=>'Rival','is_p2k'=>0,'board_no'=>1]];
$full=array_replace($m,['board_count'=>1,'last_http_status'=>200,'last_verified_at'=>gmdate('Y-m-d H:i:s',$now-1800)]);
must(!isset(R::analyzerHistorical($full,$players,'promote-to-king',$now)['partial']),'60 minute complete ongoing');
must(R::analyzerHistorical(array_replace($full,['last_verified_at'=>gmdate('Y-m-d H:i:s',$now-3700)]),$players,'promote-to-king',$now)['partial']===true,'expired score only historical');
echo "PASS GAO2 historical match facts\n";
