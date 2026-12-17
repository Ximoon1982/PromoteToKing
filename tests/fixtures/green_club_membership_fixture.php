<?php
declare(strict_types=1);
/** Synthetic complete snapshots for the pre-existing eligibility fixtures.
 * Nothing in application code may infer club membership from ratings. */
function fixtureClubSchema(PDO $db):void
{
    $db->exec('CREATE TABLE IF NOT EXISTS p2k_g_player_club_snapshots(chess_player_id TEXT PRIMARY KEY,checked_at INT,retry_after INT NOT NULL DEFAULT 0,failures INT NOT NULL DEFAULT 0,last_http_status INT NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS p2k_g_player_clubs(chess_player_id TEXT NOT NULL,club_slug TEXT NOT NULL,PRIMARY KEY(chess_player_id,club_slug));
        CREATE INDEX IF NOT EXISTS idx_fixture_club_players ON p2k_g_player_clubs(club_slug,chess_player_id)');
}
function fixtureClubSeed(PDO $db,int $now):void
{
    fixtureClubSchema($db);
    $db->prepare('INSERT OR REPLACE INTO p2k_g_player_club_snapshots(chess_player_id,checked_at,last_http_status) SELECT chess_player_id,?,200 FROM p2k_g_players WHERE current_member=1 AND chess_player_id IS NOT NULL')->execute([$now]);
    $db->exec("INSERT OR IGNORE INTO p2k_g_player_clubs SELECT chess_player_id,'promote-to-king' FROM p2k_g_players WHERE current_member=1 AND chess_player_id IS NOT NULL");
}
