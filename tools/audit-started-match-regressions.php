<?php
declare(strict_types=1);
// Run via CLI inside the selected active runtime. Read-only and bounded.
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../server/team-points-green/src/bootstrap.php';
$db=\P2K\Green\GreenConfig::core();
$db->exec('SET SESSION max_statement_time=8');
$db->exec('START TRANSACTION READ ONLY');
try{
    $sql="SELECT m.match_id,m.name,m.status,m.index_bucket,m.board_count,m.p2k_score,m.opponent_score,m.last_http_status,m.exclusion_reason,m.fact_source,m.last_verified_at,m.retry_after,
          (SELECT COUNT(*) FROM p2k_g_boards b WHERE b.match_id=m.match_id) AS stored_boards,
          (SELECT COUNT(*) FROM p2k_g_point_events e WHERE e.match_id=m.match_id) AS stored_points_rows
          FROM p2k_g_matches m WHERE m.club_verified=1 AND m.time_class='daily' AND m.board_count>0
          AND ((m.status IN ('in_progress','finished') AND NOT EXISTS(SELECT 1 FROM p2k_g_boards b WHERE b.match_id=m.match_id))
          OR (m.status IN ('cancelled','unavailable') AND (m.exclusion_reason IN ('http_404','http_410') OR m.fact_source='api_404') AND (COALESCE(m.p2k_score,0)+COALESCE(m.opponent_score,0)>0 OR m.index_bucket='in_progress')))
          ORDER BY m.match_id DESC LIMIT 1000";
    echo json_encode(['database'=>$db->query('SELECT DATABASE()')->fetchColumn(),'candidates'=>$db->query($sql)->fetchAll(PDO::FETCH_ASSOC),'limit'=>1000],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
}finally{$db->exec('ROLLBACK');}
