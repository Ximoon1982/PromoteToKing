<?php
declare(strict_types=1);
namespace P2K\Widgets;

use PDO;
require_once __DIR__.'/RecruitmentNeed.php';
require_once dirname(__DIR__,2).'/team-points-green/src/RegistrationRoster.php';
use P2K\Green\RegistrationRoster;
require_once dirname(__DIR__,2).'/team-points-green/src/PlayerClubMemberships.php';
use P2K\Green\PlayerClubMemberships;

/**
 * DB-only Recruitment Radar. Green's existing CRON owns ALL Chess.com traffic.
 * Public read paths must never make external requests, even on a cold cache.
 */
final class RecruitmentRadarGreenReadService
{
    public const MAX_WINDOW_DAYS=7;
    public const LEGACY_BATCH_MAX=4;

    public static function username(string $raw):string
    {
        $name=trim($raw);
        if($name!==''&&!preg_match('/^[A-Za-z0-9_-]{2,25}$/D',$name)){
            throw new \InvalidArgumentException('Enter a valid Chess.com username.');
        }
        return $name;
    }

    public static function player(PDO $core,string $raw):array
    {
        $username=self::username($raw);
        if($username==='')throw new \InvalidArgumentException('Chess.com username required.');
        $q=$core->prepare('SELECT username,daily_rating,chess960_rating,stats_checked_at,current_member
                           FROM p2k_g_players WHERE username_key=? LIMIT 1');
        $q->execute([strtolower($username)]);
        $row=$q->fetch(PDO::FETCH_ASSOC)?:null;
        $rating=static function($n):?int{return is_numeric($n)&& (int)$n>0?(int)$n:null;};
        return [
            'ok'=>true,'username'=>$row['username']??$username,
            'classical'=>$rating($row['daily_rating']??null),
            'chess960'=>$rating($row['chess960_rating']??null),
            'available'=>is_array($row),
            'statsCheckedAt'=>$row['stats_checked_at']??null,
            'source'=>'Green player statistics',
        ];
    }

    private static function rows(PDO $core,string $club,int $now,int $until,?array $onlyIds=null):array
    {
        $where=["m.club_verified=1","m.verified_club_slug=?","m.is_void=0",
            "COALESCE(NULLIF(m.time_class,''),NULLIF(m.index_time_class,''))='daily'",
            "(CASE WHEN m.status='unknown' THEN COALESCE(m.index_bucket,'unknown') ELSE m.status END)='registered'",
            "m.start_epoch>?",'m.start_epoch<=?'];
        $args=[$club,$now,$until];
        if(is_array($onlyIds)){
            $onlyIds=array_values(array_unique(array_filter(array_map('intval',$onlyIds),static fn(int $n):bool=>$n>0)));
            if($onlyIds===[])return [];
            $where[]='m.match_id IN ('.implode(',',array_fill(0,count($onlyIds),'?')).')';
            array_push($args,...$onlyIds);
        }
        $whereSql=implode(' AND ',$where);
        $base='SELECT m.match_id,m.web_url,m.name,m.opponent_name,m.opponent_url,
          m.start_epoch,m.rules,m.time_control,m.max_rating,m.max_rating_state,
          m.last_verified_at,m.board_count';
        $extras=',m.min_rating,m.min_team_players,m.max_team_players,m.registration_locked';
        $suffix=' FROM p2k_g_matches m WHERE '.$whereSql.' ORDER BY m.start_epoch ASC,m.match_id ASC';
        try{
            $q=$core->prepare($base.$extras.',m.registration_roster_hash'.$suffix);$q->execute($args);
        }catch(\PDOException $exception){
            // During same-version Release Control preview, the periodic Green worker
            // may not yet have applied the additive columns. Keep the public widget
            // read-only and visibly partial until the next schema convergence.
            if(!preg_match('/unknown column|no such column/i',$exception->getMessage()))throw $exception;
            try{
                $q=$core->prepare($base.$extras.',NULL AS registration_roster_hash'.$suffix);$q->execute($args);
            }catch(\PDOException $legacy){
                if(!preg_match('/unknown column|no such column/i',$legacy->getMessage()))throw $legacy;
                $q=$core->prepare($base.',NULL AS min_rating,NULL AS min_team_players,
                   NULL AS max_team_players,NULL AS registration_locked,NULL AS registration_roster_hash'.$suffix);
                $q->execute($args);
            }
        }
        return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
    }

    private static function isLeague(string $name):bool
    {
        if(function_exists('league_codes'))return \league_codes($name)!==[];
        return (bool)preg_match('/(?:^|[^A-Z0-9])(?:1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)(?:[^A-Z0-9]|$)/i',$name);
    }

    public static function catalog(PDO $core,string $club,string $username='',?int $now=null):array
    {
        $username=self::username($username);
        $now=$now??time();
        $result=self::assemble($core,$club,self::rows($core,$club,$now,$now+86400*self::MAX_WINDOW_DAYS),$username);
        return self::personalize($core,$club,$username,$now,$result);
    }

    private static function personalize(PDO $core,string $club,string $username,int $now,array $result):array
    {
        $player=$username!==''?self::player($core,$username):null;
        $membership=$username!==''?PlayerClubMemberships::forUsername($core,$username,$now,$club):null;
        if($membership!==null)$result['membershipFresh']=$membership['fresh'];
        $byId=[];foreach($result['matches'] as $m)$byId[(string)$m['matchId']]=$m;
        foreach($result['details'] as &$d){
            $d['recruitmentNeed']=RecruitmentNeed::forPlayer($byId[(string)$d['matchId']],$d,$player,$now);
            if($membership!==null){
                $opponent=PlayerClubMemberships::opponent($membership,$d['opponentSlug']);
                if($opponent!==false){
                    $reason=$opponent===true?'Member of opposing club':'Opposing club membership unverified';
                    $d['recruitmentNeed']=array_replace($d['recruitmentNeed'],['eligible'=>false,'priority'=>false,'verified'=>false,'reason'=>$reason,'reasonCode'=>$opponent===true?'opponent_membership':'opponent_membership_unknown']);
                    $d['verified']=false;$d['reason']=$reason;
                }
            }
        }
        unset($d);
        return $result;
    }

    /** Internal PRA read only. Registration names are never returned by public routes. */
    public static function privateCatalog(PDO $core,string $club,?int $now=null,int $windowDays=self::MAX_WINDOW_DAYS):array
    {
        if($windowDays<5||$windowDays>10)throw new \InvalidArgumentException('Invalid private recruitment window.');
        $now=$now??time();
        return self::assemble($core,$club,self::rows($core,$club,$now,$now+86400*$windowDays),'',true);
    }

    /** Legacy route remains DB-only for already cached iframe scripts. */
    public static function batch(PDO $core,string $club,array $ids,string $username='',?int $now=null):array
    {
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn(int $n):bool=>$n>0)));
        if(count($ids)>self::LEGACY_BATCH_MAX)throw new \InvalidArgumentException('Too many matches in one batch.');
        $now=$now??time();
        $username=self::username($username);
        $result=self::assemble($core,$club,self::rows($core,$club,$now,$now+86400*self::MAX_WINDOW_DAYS,$ids),$username);
        return ['ok'=>true,'rows'=>self::personalize($core,$club,$username,$now,$result)['details']];
    }

    private static function assemble(PDO $core,string $club,array $records,string $username,bool $private=false):array
    {
        $matches=[];$details=[];$rawIds=[];
        foreach($records as $m){
            $id=(int)$m['match_id'];if($id<=0)continue;
            $rawIds[]=$id;
            $name=trim((string)($m['name']??''))?:'Match #'.$id;
            $matchUrl=trim((string)($m['web_url']??''));
            if(!str_starts_with($matchUrl,'https://www.chess.com/club/matches/'))$matchUrl='https://www.chess.com/club/matches/'.$id;
            $league=self::isLeague($name);
            $matches[]=[
                'matchId'=>(string)$id,'name'=>$name,
                'url'=>$matchUrl,'opponentName'=>trim((string)($m['opponent_name']??''))?:'Opponent',
                'startTime'=>(int)$m['start_epoch'],
                'timeControl'=>$m['time_control']??null,
                'category'=>$league?'league':'friendly','isLeague'=>$league,
                'source'=>'Green',
            ];
            if($private)$matches[count($matches)-1]['opponentUrl']=(string)($m['opponent_url']??'');
            $maxState=strtolower((string)($m['max_rating_state']??'unknown'));
            $details[$id]=[
                'matchId'=>$id,'opponentSlug'=>PlayerClubMemberships::slug($m['opponent_url']??null),'verified'=>($m['last_verified_at']??null)!==null,
                'rules'=>(string)($m['rules']??''),
                'timeControl'=>(string)($m['time_control']??''),
                'minRating'=>$m['min_rating']===null?0:(int)$m['min_rating'],
                'maxRating'=>$m['max_rating']===null?null:(int)$m['max_rating'],
                'maxRatingState'=>$maxState,
                'minRatingKnown'=>true, // Chess.com omits minimum when the floor is 0.
                'maxRatingKnown'=>$maxState==='open'?((int)($m['max_rating']??0)<=0):((int)($m['max_rating']??0)>0),
                'minimumPlayers'=>$m['min_team_players']===null?null:(int)$m['min_team_players'],
                'maximumPlayers'=>$m['max_team_players']===null?null:(int)$m['max_team_players'],
                'locked'=>$m['registration_locked']===null?null:((int)$m['registration_locked']===1),
                'lastVerifiedAt'=>$m['last_verified_at']??null,
                'oursCount'=>0,'opponentCount'=>0,
                'oursRatings'=>[],'opponentRatings'=>[],
                'alreadyRegistered'=>false,
                'rosterComplete'=>false,
                '_rosterHash'=>$m['registration_roster_hash']??null,
                '_rosterRows'=>[],
            ];
        }
        foreach(array_chunk($rawIds,200) as $ids){
            if(!$ids)continue;
            $q=$core->prepare('SELECT match_id,username_key,is_p2k,start_rating FROM p2k_g_match_players
                WHERE match_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
            $q->execute($ids);
            foreach($q->fetchAll(PDO::FETCH_ASSOC)?:[] as $row){
                $id=(int)$row['match_id'];if(!isset($details[$id]))continue;
                $details[$id]['_rosterRows'][]=$row;
                $ours=(int)$row['is_p2k']===1;
                if($ours){
                    $details[$id]['oursCount']++;
                    if($private)$details[$id]['registeredNames'][]=strtolower((string)$row['username_key']);
                    if($username!==''&&strtolower((string)$row['username_key'])===strtolower($username)){
                        $details[$id]['alreadyRegistered']=true;
                    }
                }else $details[$id]['opponentCount']++;
                $rating=$row['start_rating'];
                if(is_numeric($rating)&& (float)$rating>0){
                    $details[$id][$ours?'oursRatings':'opponentRatings'][]=(float)$rating;
                }
            }
        }
        foreach($details as &$d){
            // Older snapshots and partial acquisitions are not evidence of a complete
            // registration roster. Explicitly observed empty sides are valid evidence.
            $hash=$d['_rosterHash'];
            $d['rosterComplete']=is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash)===1
                &&hash_equals($hash,RegistrationRoster::signature($d['_rosterRows']));
            if(!$d['rosterComplete'])$d['verified']=false;
            if(!$d['verified'])$d['reason']='green_match_snapshot_unavailable';
            unset($d['_rosterHash'],$d['_rosterRows']);
        }
        unset($d);
        return ['ok'=>true,'source'=>'Green synchronized DB','matches'=>$matches,
            'details'=>array_values($details),'generatedAt'=>gmdate(DATE_ATOM)];
    }
}
