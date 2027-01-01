<?php
declare(strict_types=1);
// CLI only. Run against the candidate runtime source and explicitly configured
// production databases, never through an HTTP endpoint. No SQL writes.
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(!isset($argv[1])||!is_file(rtrim($argv[1],'/').'/server/team-points/src/bootstrap.php')){
    fwrite(STDERR,"Usage: php achievement-match-result-audit.php /path/to/release/app [--after=username] [--limit=20] [--users=one,two]\n");exit(2);
}
require_once rtrim($argv[1],'/').'/server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{AnalyticsBuilder,PublicReadDatabase};
$after='';$limit=20;$users=[];
foreach(array_slice($argv,2) as $arg){
    if(str_starts_with($arg,'--after='))$after=p2k_tp_username_key(substr($arg,8));
    elseif(str_starts_with($arg,'--limit='))$limit=(int)substr($arg,8);
    elseif(str_starts_with($arg,'--users='))$users=array_values(array_unique(array_filter(array_map('p2k_tp_username_key',explode(',',substr($arg,8))))));
    else throw new InvalidArgumentException('Unknown option: '.$arg);
}
if($limit<1||$limit>20||count($users)>20||($users&&$after!==''))throw new InvalidArgumentException('Limit 1–20; --users up to 20; do not combine --users and --after.');
$cfg=p2k_tp_config();$club=strtolower((string)($cfg['app']['club_slug']??'promote-to-king'));
$core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();
try{
    foreach([$core,$analytics] as $db){$db->exec('SET SESSION max_statement_time=20');$db->exec('START TRANSACTION READ ONLY');}
    $hasMore=false;$next=null;
    if(!$users){
        $n=$limit+1;
        $q=$core->prepare("SELECT DISTINCT BINARY COALESCE(im.canonical_username_key,u.username_key) username_key FROM p2k_tp_members u LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=u.club_slug AND im.username_key=u.username_key AND im.conflict=0 WHERE u.club_slug=? AND BINARY COALESCE(im.canonical_username_key,u.username_key)>BINARY ? ORDER BY username_key LIMIT $n");
        $q->execute([$club,$after]);$users=$q->fetchAll(PDO::FETCH_COLUMN);
        // Include former and ledger-only players, so missing replay evidence is visible.
        $q=$analytics->prepare("SELECT DISTINCT BINARY username_key username_key FROM p2k_an_achievement_unlocks WHERE club_slug=? AND BINARY username_key>BINARY ? ORDER BY username_key LIMIT $n");
        $q->execute([$club,$after]);$users=array_values(array_unique(array_merge($users,$q->fetchAll(PDO::FETCH_COLUMN))));
        sort($users,SORT_STRING);$hasMore=count($users)>$limit;$users=array_slice($users,0,$limit);if($hasMore)$next=end($users);
    }
    $report=$users?(new AnalyticsBuilder($core,$analytics))->previewMatchResultAchievementDates($club,$users):['read_only'=>true,'players'=>[],'counts'=>[],'differences'=>[]];
    echo json_encode($report+['club_slug'=>$club,'has_more'=>$hasMore,'next_after'=>$next],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}finally{
    foreach([$core,$analytics] as $db)if($db->inTransaction())$db->rollBack();
}
