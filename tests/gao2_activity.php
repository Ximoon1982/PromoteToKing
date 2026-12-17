<?php
require_once dirname(__DIR__).'/server/team-points-green/src/StartedActivity.php';
require_once __DIR__.'/gao1_reuse.php';
$db=new PDO('sqlite::memory:');setup($db);$db->exec("CREATE TABLE p2k_g_identity_map(username_key TEXT,canonical_username_key TEXT)");
$now=time();
foreach([['in_progress',0,$now-60,'chess'],['finished',0,$now-3600,'chess960'],['registered',0,$now-5,'chess'],['finished',1,$now-1,'chess'],['in_progress',0,$now+60,'chess']] as $i=>$v){
$q=$db->prepare("INSERT INTO p2k_g_matches(match_id,verified_club_slug,club_verified,time_class,status,is_void,start_epoch,rules) VALUES(?,'promote-to-king',1,'daily',?,?,?,?)");$q->execute(array_merge([$i+1],$v));$db->exec("INSERT INTO p2k_g_match_players(match_id,username_key,is_p2k) VALUES(".($i+1).",'alpha',1)");
}
$a=\P2K\Green\StartedActivity::rows($db,'promote-to-king',$now)['alpha'];
must($a['overall']===gmdate('Y-m-d H:i:s',$now-60)&&$a['chess960']===gmdate('Y-m-d H:i:s',$now-3600),'started dates ignore registration void future');
echo "PASS GAO2 started activity\n";
