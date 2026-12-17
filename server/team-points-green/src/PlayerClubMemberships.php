<?php
declare(strict_types=1);
namespace P2K\Green;
use PDO;
use PDOException;

/** Server-owned latest complete club snapshot, keyed by stable Chess.com ID.
 * No external acquisition in readers; unknown is distinct from non-membership. */
final class PlayerClubMemberships
{
    public const MAX_AGE=259200;
    public static function slug(mixed $ref):?string
    {
        if(!is_string($ref))return null;
        $ref=trim($ref);if($ref==='')return null;
        if(preg_match('/^[a-z0-9_-]{1,160}$/iD',$ref))return strtolower($ref);
        $url=parse_url($ref);if(!is_array($url)||!in_array(strtolower($url['host']??''),['api.chess.com','www.chess.com','chess.com'],true)||!in_array(strtolower($url['scheme']??''),['http','https'],true))return null;
        if(!preg_match('~^/(?:pub/)?club/([^/]+)/?$~iD',$url['path']??'',$m))return null;
        $slug=strtolower(rawurldecode($m[1]));
        return preg_match('/^[a-z0-9_-]{1,160}$/D',$slug)?$slug:null;
    }
    public static function parse(array $payload,string $ownClub):?array
    {
        if(!isset($payload['clubs'])||!is_array($payload['clubs'])||!array_is_list($payload['clubs'])||count($payload['clubs'])>10000)return null;
        $slugs=[];
        foreach($payload['clubs'] as $entry){
            if(!is_array($entry))return null;
            $refs=[];foreach(['@id','url'] as $key){
                if(!isset($entry[$key])||$entry[$key]==='')continue;
                $s=self::slug($entry[$key]);if($s===null)return null;$refs[$s]=true;
            }
            if(!$refs)return null;
            $slugs+=$refs;
        }
        // A current roster member must also appear in their own club list.
        // Conflicting/incomplete evidence is not an authoritative empty list.
        if(!isset($slugs[strtolower($ownClub)]))return null;
        $out=array_keys($slugs);sort($out,SORT_STRING);return $out;
    }
    public static function fresh(mixed $stamp,int $now):bool
    {return is_numeric($stamp)&&(int)$stamp>0&&(int)$stamp<=$now+60&&(int)$stamp>=$now-self::MAX_AGE;}
    public static function unknown():array{return ['fresh'=>false,'checked_at'=>null,'clubs'=>[]];}
    public static function forPlayer(PDO $db,string $id,int $now,string $ownClub='promote-to-king'):array
    {
        if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id))return self::unknown();
        try{
            // A single statement reads the header and its atomically replaced relationships.
            $q=$db->prepare('SELECT s.checked_at,c.club_slug FROM p2k_g_player_club_snapshots s JOIN p2k_g_players p ON p.chess_player_id=s.chess_player_id AND p.current_member=1 LEFT JOIN p2k_g_player_clubs c ON c.chess_player_id=s.chess_player_id WHERE s.chess_player_id=?');
            $q->execute([$id]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(!$rows)return self::unknown();
            $stamp=$rows[0]['checked_at'];$clubs=array_values(array_filter(array_column($rows,'club_slug'),'is_string'));sort($clubs,SORT_STRING);
            $fresh=self::fresh($stamp,$now)&&in_array(strtolower($ownClub),$clubs,true);
            return ['fresh'=>$fresh,'checked_at'=>$stamp===null?null:(int)$stamp,'clubs'=>$fresh?$clubs:[]];
        }catch(PDOException){return self::unknown();}
    }
    public static function forUsername(PDO $db,string $name,int $now,string $ownClub='promote-to-king'):array
    {
        $q=$db->prepare('SELECT chess_player_id FROM p2k_g_players WHERE username_key=? AND current_member=1');
        $q->execute([strtolower($name)]);$id=$q->fetchColumn();
        return $id?self::forPlayer($db,(string)$id,$now,$ownClub):self::unknown();
    }
    public static function opponent(array $snapshot,mixed $ref):?bool
    {
        $slug=self::slug($ref);
        if($slug===null||empty($snapshot['fresh']))return null;
        return in_array($slug,$snapshot['clubs'],true);
    }
    /** Bulk scans return only one opponent's membership state, not the full
     * membership lists of thousands of players. */
    public static function forOpponent(PDO $db,string $opponent,int $now,string $ownClub='promote-to-king'):array
    {
        $slug=self::slug($opponent);if($slug===null)return [];
        try{
            $q=$db->prepare('SELECT p.username_key,s.checked_at,c.club_slug AS opponent,own.club_slug AS own_club FROM p2k_g_players p JOIN p2k_g_player_club_snapshots s ON s.chess_player_id=p.chess_player_id JOIN p2k_g_player_clubs own ON own.chess_player_id=p.chess_player_id AND own.club_slug=? LEFT JOIN p2k_g_player_clubs c ON c.chess_player_id=p.chess_player_id AND c.club_slug=? WHERE p.current_member=1 AND s.checked_at>=? AND s.checked_at<=?');
            $q->execute([strtolower($ownClub),$slug,$now-self::MAX_AGE,$now+60]);
            $out=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$out[$r['username_key']]=$r['opponent']!==null;
            return $out;
        }catch(PDOException){return [];}
    }
    /** Existing worker lock serializes acquisitions. Never mark failed data as
     * fresh or modify rating timestamps. Missing identities wait for profiles. */
    public static function nextDue(PDO $db,int $now,array $priority=[]):?array
    {
        $priority=array_slice(array_values(array_unique(array_filter(array_map('strval',$priority),static fn($id)=>preg_match('/^[1-9][0-9]{0,19}$/D',$id)===1))),0,1000);
        // A provider throttle is not player-specific. Do not retry every other
        // player while the existing snapshot ledger records an active 429.
        $q=$db->prepare('SELECT 1 FROM p2k_g_player_club_snapshots WHERE last_http_status=429 AND retry_after>? LIMIT 1');$q->execute([$now]);if($q->fetchColumn())return null;
        $first=$priority?'CASE WHEN p.chess_player_id IN ('.implode(',',array_fill(0,count($priority),'?')).') THEN 0 ELSE 1 END,':'';
        $q=$db->prepare("SELECT p.chess_player_id,p.username,p.username_key FROM p2k_g_players p LEFT JOIN p2k_g_player_club_snapshots s ON s.chess_player_id=p.chess_player_id WHERE p.current_member=1 AND p.chess_player_id IS NOT NULL AND COALESCE(p.account_status,'') NOT LIKE 'closed%' AND COALESCE(s.retry_after,0)<=? AND (s.checked_at IS NULL OR s.checked_at<? OR s.checked_at>?) ORDER BY ".$first." CASE WHEN s.checked_at IS NULL THEN 0 ELSE 1 END,CASE WHEN s.checked_at IS NULL THEN COALESCE(p.joined_epoch,0) ELSE 0 END DESC,COALESCE(s.checked_at,0),p.id LIMIT 1");
        $q->execute(array_merge([$now,$now-self::MAX_AGE,$now+60],$priority));return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public static function observe(PDO $db,array $player,int $status,?array $payload,string $ownClub,int $now):bool
    {
        $id=(string)$player['chess_player_id'];$clubs=$status===200&&$payload!==null?self::parse($payload,$ownClub):null;
        $db->beginTransaction();
        try{
            $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$db->prepare('SELECT username_key,current_member FROM p2k_g_players WHERE chess_player_id=?'.$lock);$q->execute([$id]);$current=$q->fetch(PDO::FETCH_ASSOC);
            if(!$current||!(int)$current['current_member']||$current['username_key']!==$player['username_key']){$db->rollBack();return false;}
            $q=$db->prepare('SELECT checked_at,failures FROM p2k_g_player_club_snapshots WHERE chess_player_id=?'.$lock);$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
            if($old&&$old['checked_at']!==null&&(int)$old['checked_at']>=$now){$db->rollBack();return false;}
            if(!$old)$db->prepare('INSERT INTO p2k_g_player_club_snapshots(chess_player_id) VALUES(?)')->execute([$id]);
            if($clubs===null){
                $fail=min(8,(int)($old['failures']??0)+1);
                $retry=$now+min(43200,900*(2**($fail-1)));
                $db->prepare('UPDATE p2k_g_player_club_snapshots SET failures=?,retry_after=?,last_http_status=? WHERE chess_player_id=?')->execute([$fail,$retry,max(0,$status),$id]);
            }else{
                $db->prepare('DELETE FROM p2k_g_player_clubs WHERE chess_player_id=?')->execute([$id]);
                // Bound statement size and writes; no population-wide transaction.
                foreach(array_chunk($clubs,200) as $batch){
                    $args=[];foreach($batch as $slug){$args[]=$id;$args[]=$slug;}
                    $db->prepare('INSERT INTO p2k_g_player_clubs(chess_player_id,club_slug) VALUES '.implode(',',array_fill(0,count($batch),'(?,?)')))->execute($args);
                }
                $db->prepare('UPDATE p2k_g_player_club_snapshots SET checked_at=?,failures=0,retry_after=0,last_http_status=200 WHERE chess_player_id=?')->execute([$now,$id]);
            }
            $db->commit();return $clubs!==null;
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    public static function target(PDO $db,string $username):?array
    {
        $q=$db->prepare("SELECT chess_player_id,username_key FROM p2k_g_players WHERE username_key=? AND current_member=1 AND chess_player_id IS NOT NULL AND COALESCE(account_status,'') NOT LIKE 'closed%'");
        $q->execute([strtolower($username)]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public static function status(PDO $db,string $id,int $now):string
    {
        $s=self::forPlayer($db,$id,$now);
        if($s['fresh'])return 'Fresh · '.gmdate('Y-m-d H:i',$s['checked_at']).' UTC';
        $q=$db->prepare('SELECT failures,last_http_status,retry_after FROM p2k_g_player_club_snapshots WHERE chess_player_id=?');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        $label=$s['checked_at']?'Expired · '.gmdate('Y-m-d H:i',$s['checked_at']).' UTC':'Not yet acquired';
        if($r&&(int)$r['failures']>0)$label.=' · last acquisition failed (HTTP '.(int)$r['last_http_status'].')'.((int)$r['retry_after']>$now?' · retry '.gmdate('Y-m-d H:i',(int)$r['retry_after']).' UTC':'');
        return $label;
    }
    public static function coverage(PDO $db,int $now):array
    {
        $q=$db->prepare('SELECT COUNT(*) AS members,COALESCE(SUM(p.chess_player_id IS NULL),0) AS identity_pending,COALESCE(SUM(s.checked_at IS NULL),0) AS missing,COALESCE(SUM(s.checked_at BETWEEN ? AND ?),0) AS fresh,COALESCE(SUM(s.retry_after>?),0) AS retry_wait,MIN(s.checked_at) AS oldest_checked_at FROM p2k_g_players p LEFT JOIN p2k_g_player_club_snapshots s ON s.chess_player_id=p.chess_player_id WHERE p.current_member=1');
        $q->execute([$now-self::MAX_AGE,$now+60,$now]);$row=$q->fetch(PDO::FETCH_ASSOC)?:[];
        $row['stale']=max(0,(int)($row['members']??0)-(int)($row['fresh']??0)-(int)($row['missing']??0));$row['target_seconds']=self::MAX_AGE;return $row;
    }
}
