<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use RuntimeException;
use InvalidArgumentException;
final class Identity
{
    public const ROSTER_MAX_AGE=86400;
    public static function id(mixed $value):?string
    {
        if(!is_int($value)&&!is_string($value))return null;
        $v=(string)$value;return preg_match('/^[1-9][0-9]{0,19}$/D',$v)?$v:null;
    }
    public static function sessionId(array $session):?string
    {
        $claim=self::id($session['oauth_claims']['user_id']??null);
        $profile=self::id($session['oauth_profile']['player_id']??null);
        if($claim&&$profile&&$claim!==$profile)throw new InvalidArgumentException('Chess.com identity is inconsistent. Sign in again.');
        return $claim??$profile;
    }
    public static function rosterFresh(PDO $db,int $now):bool
    {
        $q=$db->prepare('SELECT last_roster_fetch FROM p2k_g_state WHERE club_slug=?');$q->execute([Registry::CLUB]);
        $v=$q->fetchColumn();$ts=is_string($v)?strtotime($v.' UTC'):false;
        return $ts!==false&&$ts<=$now+60&&$ts>=$now-self::ROSTER_MAX_AGE;
    }
    public static function resolve(PDO $db,string $id,?string $oauthName=null,?int $now=null):array
    {
        Registry::playerKey($id);$now=$now??time();
        $q=$db->prepare('SELECT chess_player_id,username_key,current_member,account_status,daily_rating,chess960_rating,stats_checked_at FROM p2k_g_players WHERE chess_player_id=?');
        $q->execute([$id]);$p=$q->fetch(PDO::FETCH_ASSOC);
        if(!$p||self::id($p['chess_player_id'])!==$id)throw new RuntimeException('Confirmed Green player identity unavailable.');
        $name=Registry::username($p['username_key']);$aliases=[$name=>null];
        $q=$db->prepare('SELECT username_key,first_seen_at FROM p2k_g_player_aliases WHERE chess_player_id=?');$q->execute([$id]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $a){$k=Registry::username($a['username_key']);$ts=strtotime((string)$a['first_seen_at'].' UTC');$aliases[$k]=$ts?:null;}
        foreach(array_chunk(array_keys($aliases),100) as $keys){
            $in=implode(',',array_fill(0,count($keys),'?'));
            foreach(["SELECT username_key,chess_player_id FROM p2k_g_players WHERE username_key IN ($in)",
                "SELECT username_key,chess_player_id FROM p2k_g_player_aliases WHERE username_key IN ($in)",
                "SELECT username_key,chess_player_id FROM p2k_g_identity_map WHERE trusted=1 AND username_key IN ($in)"] as $sql){
                $q=$db->prepare($sql);$q->execute($keys);
                foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                    $other=self::id($row['chess_player_id']);
                    if($other!==null&&$other!==$id){
                        if($row['username_key']===$name||$row['username_key']===$oauthName)throw new InvalidArgumentException('Conflicting Chess.com identity; review required.');
                        $aliases[$row['username_key']]=null;
                    }
                }
            }
        }
        if($oauthName!==null&&!array_key_exists(Registry::username($oauthName),$aliases))throw new RuntimeException('The OAuth identity and current Green name have not converged.');
        $account=strtolower((string)($p['account_status']??''));
        return ['player_id'=>$id,'username'=>$name,'aliases'=>$aliases,'roster_fresh'=>self::rosterFresh($db,$now),
            'current_member'=>(int)$p['current_member']===1&&!str_starts_with($account,'closed'),
            'classical'=>(int)($p['daily_rating']??0),'chess960'=>(int)($p['chess960_rating']??0),'stats_checked_at'=>$p['stats_checked_at']??null];
    }
}
