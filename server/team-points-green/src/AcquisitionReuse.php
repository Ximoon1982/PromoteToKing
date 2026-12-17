<?php
declare(strict_types=1);
namespace P2K\Green;
use PDO;
require_once __DIR__.'/PlayerClubMemberships.php';
require_once __DIR__.'/RegistrationRoster.php';

/** Compact observations, not another acquisition lane. Independent timestamps
 * preserve the meaning of Green's existing profile/stats and PRA freshness. */
final class AcquisitionReuse
{
    public const RATING_MAX_AGE=259200;
    public const ACTIVITY_MAX_AGE=3600;
    public const TIMEOUT_MAX_AGE=86400;
    public const LOAD_MAX_AGE=3600;
    public const ACTIVE_MATCH_MAX_AGE=300;
    public const SCHEMA="CREATE TABLE IF NOT EXISTS p2k_g_recruitment_facts (
        chess_player_id BIGINT UNSIGNED NOT NULL,
        kind VARCHAR(16) NOT NULL,
        username_key VARCHAR(120) NOT NULL,
        observed_at BIGINT UNSIGNED NOT NULL,
        value_num DECIMAL(20,6) NOT NULL,
        PRIMARY KEY(chess_player_id,kind)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public static function validStamp(int $stamp,int $now,int $maxAge):bool
    {return $stamp>0&&$stamp<=$now+60&&$stamp>=$now-$maxAge;}

    /** Accept only complete values from existing worker or server-attested
     * payloads. Caller must never pass the browser-submitted payload. */
    public static function value(string $kind,array $payload,int $stamp):int|float|null
    {
        if($kind==='profile'){
            $v=$payload['last_online']??null;
            return is_numeric($v)&&(float)$v===(float)(int)$v&&(int)$v>0&&(int)$v<=$stamp+60?(int)$v:null;
        }
        if($kind==='stats'){
            $v=$payload['chess_daily']['record']['timeout_percent']??null;
            return is_numeric($v)&&is_finite((float)$v)&&(float)$v>=0&&(float)$v<=100?(float)$v:null;
        }
        if($kind!=='games'||!isset($payload['games'])||!is_array($payload['games'])||!array_is_list($payload['games'])||count($payload['games'])>10000)return null;
        $seen=[];
        foreach($payload['games'] as $g){
            if(!is_array($g)||!is_string($g['url']??null)||trim($g['url'])===''||isset($seen[$g['url']]))return null;
            $seen[$g['url']]=true;
        }
        return count($payload['games']);
    }

    public static function observe(PDO $db,string $username,string $kind,array $payload,int $stamp):bool
    {
        if(!self::validStamp($stamp,time(),120))return false;
        $value=self::value($kind,$payload,$stamp);
        if($value===null&&$kind==='games')return false;
        if(!in_array($kind,['profile','stats','games'],true))return false;
        $target=PlayerClubMemberships::target($db,$username);
        if(!$target)return false;
        $id=(string)$target['chess_player_id'];$key=(string)$target['username_key'];
        if($kind==='profile'&&((string)($payload['player_id']??'')!==$id||strtolower((string)($payload['username']??''))!==$key||empty($payload['status'])))return false;
        return self::write($db,$id,$key,$kind,$value??-1,$stamp);
    }

    /** Terminal 404/410 checkpoint is not a successful profile/stat observation. */
    public static function invalidate(PDO $db,string $username,string $kind,int $stamp):bool
    {
        if(!in_array($kind,['profile','stats'],true)||!self::validStamp($stamp,time(),120))return false;
        $target=PlayerClubMemberships::target($db,$username);
        return $target?self::write($db,(string)$target['chess_player_id'],(string)$target['username_key'],$kind,-1,$stamp):false;
    }

    private static function write(PDO $db,string $id,string $key,string $kind,int|float $value,int $stamp):bool
    {
        // Username binding and current membership are rechecked in the insert.
        // On duplicate, update only a strictly newer acquisition, not its replay.
        $base="INSERT INTO p2k_g_recruitment_facts(chess_player_id,kind,username_key,observed_at,value_num)
               SELECT chess_player_id,?,username_key,?,? FROM p2k_g_players
               WHERE chess_player_id=? AND username_key=? AND current_member=1";
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $sql=$base.' ON CONFLICT(chess_player_id,kind) DO UPDATE SET username_key=excluded.username_key,observed_at=excluded.observed_at,value_num=excluded.value_num WHERE excluded.observed_at>p2k_g_recruitment_facts.observed_at';
        }else{
            $sql=$base.' ON DUPLICATE KEY UPDATE username_key=IF(VALUES(observed_at)>p2k_g_recruitment_facts.observed_at,VALUES(username_key),p2k_g_recruitment_facts.username_key),value_num=IF(VALUES(observed_at)>p2k_g_recruitment_facts.observed_at,VALUES(value_num),p2k_g_recruitment_facts.value_num),observed_at=GREATEST(p2k_g_recruitment_facts.observed_at,VALUES(observed_at))';
        }
        $q=$db->prepare($sql);$q->execute([$kind,$stamp,$value,$id,$key]);return $q->rowCount()>0;
    }

    private static function epoch(mixed $v):int
    {return is_string($v)&&$v!==''?(strtotime($v.' UTC')?:0):0;}

    /** One bounded population query, never per-player acquisition. The optional
     * facts table may be absent until the first normal Green schema convergence. */
    public static function recruitment(PDO $db,string $rules,int $now):array
    {
        $rating=str_contains(strtolower($rules),'960')?'chess960_rating':'daily_rating';
        $base="SELECT p.username_key,p.chess_player_id,p.$rating AS rating,p.stats_checked_at,p.account_status";
        $from=" FROM p2k_g_players p";
        $where=" WHERE p.current_member=1";
        try{
            $q=$db->query($base.",f.kind,f.observed_at,f.value_num".$from." LEFT JOIN p2k_g_recruitment_facts f ON f.chess_player_id=p.chess_player_id AND f.username_key=p.username_key".$where);
        }catch(\PDOException){
            $q=$db->query($base.",NULL AS kind,NULL AS observed_at,NULL AS value_num".$from.$where);
        }
        $out=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            $key=(string)$r['username_key'];
            if(!isset($out[$key])){
                $stamp=self::epoch($r['stats_checked_at']);
                $n=$r['rating'];
                $out[$key]=['rating'=>$r['chess_player_id']!==null&&!str_starts_with((string)$r['account_status'],'closed')&&is_numeric($n)&&(int)$n>0&&self::validStamp($stamp,$now,self::RATING_MAX_AGE)?(int)$n:null,'rating_at'=>$stamp?:null];
            }
            if($r['chess_player_id']===null||str_starts_with((string)$r['account_status'],'closed'))continue;
            $kind=$r['kind'];$stamp=(int)$r['observed_at'];$value=$r['value_num'];
            if(!is_numeric($value))continue;
            if($kind==='stats'&&(float)$value<0&&$stamp>=($out[$key]['rating_at']??0))$out[$key]['rating']=null;
            if($kind==='profile'&&self::validStamp($stamp,$now,self::RATING_MAX_AGE)&&(float)$value===(float)(int)$value&&(int)$value>0&&(int)$value<=$stamp+60)$out[$key]['activity']=['value'=>(int)$value,'at'=>$stamp];
            elseif($kind==='stats'&&self::validStamp($stamp,$now,self::TIMEOUT_MAX_AGE)&&(float)$value>=0&&(float)$value<=100)$out[$key]['timeout']=['value'=>(float)$value,'at'=>$stamp];
            elseif($kind==='games'&&self::validStamp($stamp,$now,self::LOAD_MAX_AGE)&&(float)$value===(float)(int)$value&&(int)$value>=0&&(int)$value<=10000)$out[$key]['load']=['value'=>(int)$value,'at'=>$stamp];
        }
        return $out;
    }

    /** The Analyzer consumes only the projected fields below. Do not fabricate
     * PubAPI responses or make them available to other (eligibility) tools. */
    public static function analyzerProjection(array $m,array $players,string $club,int $now,bool $extended=false):?array
    {
        $id=(string)($m['match_id']??'');$status=(string)($m['status']??'');
        $stamp=self::epoch($m['last_verified_at']??null);
        $opponent=PlayerClubMemberships::slug($m['opponent_url']??null);
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$id)||($m['verified_club_slug']??null)!==$club||(int)($m['club_verified']??0)!==1||(int)($m['is_void']??1)!==0||($m['fact_source']??null)!=='api'||(int)($m['trusted_legacy']??1)!==0||((int)($m['last_http_status']??0)!==200&&!(($status==='finished'||($extended&&$status==='in_progress'))&&(int)($m['last_http_status']??0)===404))||!preg_match('/^[a-f0-9]{64}$/D',(string)($m['payload_hash']??''))||($m['time_class']??null)!=='daily'||!in_array($status,['registered','in_progress','finished'],true)||!$opponent||$opponent===$club||!self::validStamp($stamp,$now,$status==='finished'||($extended&&$status==='in_progress'&&(int)$m['last_http_status']===404)?PHP_INT_MAX:($extended&&$status==='in_progress'?3600:self::ACTIVE_MATCH_MAX_AGE)))return null;
        // Reject conflict between the match index and detail state.
        if(!empty($m['index_bucket'])&&$m['index_bucket']!==$status)return null;
        $boards=is_numeric($m['board_count']??null)?(int)$m['board_count']:null;
        if($boards!==null&&($boards<0||$boards>10000))return null;
        $sides=[0=>[],1=>[]];$seen=[];$boardSeen=[0=>[],1=>[]];
        foreach($players as $p){
            $side=(int)($p['is_p2k']??-1);$key=(string)($p['username_key']??'');$name=(string)($p['username']??'');
            if(!isset($sides[$side])||!preg_match('/^[a-z0-9_-]{1,120}$/D',$key)||strtolower($name)!==$key||isset($seen[$key]))return null;
            $seen[$key]=true;$r=$p['start_rating']??null;
            if($status==='registered'&&(!is_numeric($r)||(int)$r<=0))return null;
            $sides[$side][]=['username'=>$name,'rating'=>is_numeric($r)?(int)$r:null];
            if($status!=='registered'){
                $b=(int)($p['board_no']??0);
                if(!$boards||$b<1||$b>$boards||isset($boardSeen[$side][$b]))return null;
                $boardSeen[$side][$b]=true;
            }
        }
        $settings=['time_class'=>'daily','rules'=>$m['rules']??'','time_control'=>$m['time_control']??''];
        if($status==='registered'){
            $signature=(string)($m['registration_roster_hash']??'');
            if(!preg_match('/^[a-f0-9]{64}$/D',$signature)||!hash_equals($signature,RegistrationRoster::signature($players)))return null;
            // Do not turn unknown restrictions into unrestricted settings.
            foreach(['min_rating','min_team_players','max_team_players'] as $f){
                if(!is_numeric($m[$f]??null)||(int)$m[$f]<0)return null;
                $settings[$f]=(int)$m[$f];
            }
            $cap=$m['max_rating_state']??'';
            if($cap==='open')$settings['max_rating']=0;
            elseif($cap==='capped'&&is_numeric($m['max_rating']??null)&&(int)$m['max_rating']>0)$settings['max_rating']=(int)$m['max_rating'];
            else return null;
            // Green's existing NULL board_count does not attest zero. Unknown
            // stays unknown; the complete signed roster still supports forecasts.
        }else{
            if(!$boards||count($sides[0])!==$boards||count($sides[1])!==$boards)return null;
            $a=$m['p2k_score']??null;$b=$m['opponent_score']??null;
            if(!is_numeric($a)||!is_numeric($b)||(float)$a<0||(float)$b<0||(float)$a+(float)$b>2*$boards+.001)return null;
            if($status==='finished'&&abs((float)$a+(float)$b-2*$boards)>.001)return null;
        }
        $team=static function(string $slug,string $name,array $players,mixed $score):array{
            $t=['@id'=>'https://api.chess.com/pub/club/'.$slug,'url'=>'https://www.chess.com/club/'.$slug,'name'=>$name,'players'=>$players];
            if(is_numeric($score))$t['score']=(float)$score;
            return $t;
        };
        $detail=['id'=>(int)$id,'@id'=>'https://api.chess.com/pub/match/'.$id,'url'=>'https://www.chess.com/club/matches/'.$id,'status'=>$status,'name'=>(string)($m['name']??''),'start_time'=>is_numeric($m['start_epoch']??null)?(int)$m['start_epoch']:null,'settings'=>$settings,'teams'=>['team1'=>$team($club,'Promote to King',$sides[1],$m['p2k_score']??null),'team2'=>$team($opponent,(string)($m['opponent_name']??$opponent),$sides[0],$m['opponent_score']??null)]];
        if($boards!==null)$detail['boards']=$boards;
        return ['detail'=>$detail,'verified_at'=>$stamp,'prior_http_status'=>(int)$m['last_http_status']];
    }

    /** Analyzer-only historical facts. Incomplete player sets never become
     * complete rosters. Registration still requires the strict projection. */
    public static function analyzerHistorical(array $m,array $players,string $club,int $now):?array
    {
        $full=self::analyzerProjection($m,$players,$club,$now,true);
        if($full!==null)return $full;
        $status=(string)($m['status']??'');$id=(string)($m['match_id']??'');
        $stamp=self::epoch($m['last_verified_at']??null);
        $opponent=PlayerClubMemberships::slug($m['opponent_url']??null);
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$id)||($m['verified_club_slug']??null)!==$club||(int)($m['club_verified']??0)!==1||(int)($m['is_void']??1)!==0||($m['fact_source']??null)!=='api'||(int)($m['trusted_legacy']??1)!==0||!in_array((int)($m['last_http_status']??0),[200,404],true)||!preg_match('/^[a-f0-9]{64}$/D',(string)($m['payload_hash']??''))||($m['time_class']??null)!=='daily'||!in_array($status,['in_progress','finished'],true)||!$opponent||$opponent===$club||!self::validStamp($stamp,$now,PHP_INT_MAX)||(!empty($m['index_bucket'])&&$m['index_bucket']!==$status))return null;
        $d=['id'=>(int)$id,'status'=>$status,'teams'=>['team1'=>['@id'=>'https://api.chess.com/pub/club/'.$club],'team2'=>['@id'=>'https://api.chess.com/pub/club/'.$opponent]]];
        $start=$m['start_epoch']??null;if(is_numeric($start)&&(int)$start>0&&(int)$start<=$now)$d['start_time']=(int)$start;
        $boards=$m['board_count']??null;
        if(is_numeric($boards)&&(float)$boards===(float)(int)$boards&&(int)$boards>0&&(int)$boards<=10000){
            $d['boards']=(int)$boards;
            $a=$m['p2k_score']??null;$b=$m['opponent_score']??null;
            if(is_numeric($a)&&is_numeric($b)&&(float)$a>=0&&(float)$b>=0&&(float)$a+(float)$b<=2*$boards+.001&&($status!=='finished'||abs((float)$a+(float)$b-2*$boards)<=.001)){
                $d['teams']['team1']['score']=(float)$a;$d['teams']['team2']['score']=(float)$b;
            }
            $sides=[0=>[],1=>[]];$seen=[];$numbers=[0=>[],1=>[]];$valid=true;
            foreach($players as $p){
                $side=(int)($p['is_p2k']??-1);$key=(string)($p['username_key']??'');$name=(string)($p['username']??'');$n=(int)($p['board_no']??0);
                if(!isset($sides[$side])||!preg_match('/^[a-z0-9_-]{1,120}$/D',$key)||strtolower($name)!==$key||isset($seen[$key])||$n<1||$n>$boards||isset($numbers[$side][$n])){$valid=false;break;}
                $seen[$key]=true;$numbers[$side][$n]=true;$sides[$side][]=['username'=>$name,'rating'=>is_numeric($p['start_rating']??null)?(int)$p['start_rating']:null];
            }
            if($valid&&count($sides[0])===$boards&&count($sides[1])===$boards){$d['teams']['team1']['players']=$sides[1];$d['teams']['team2']['players']=$sides[0];}
        }
        if(!isset($d['boards'])&&!isset($d['start_time']))return null;
        return ['detail'=>$d,'verified_at'=>$stamp,'prior_http_status'=>(int)$m['last_http_status'],'partial'=>true];
    }

    public static function analyzerBatch(PDO $db,string $club,array $ids,int $now,bool $extended=false):array
    {
        if(!$ids||count($ids)>50)throw new \InvalidArgumentException('Request 1–50 match IDs.');
        foreach($ids as $id)if(!preg_match('/^[1-9][0-9]{0,15}$/D',(string)$id))throw new \InvalidArgumentException('Invalid match ID.');
        $ids=array_values(array_unique(array_map('strval',$ids)));$marks=implode(',',array_fill(0,count($ids),'?'));
        // Single statement snapshot: metadata and complete rosters cannot be
        // read from two different states during worker updates.
        $q=$db->prepare("SELECT m.match_id,m.name,m.opponent_name,m.opponent_url,m.status,m.index_bucket,m.club_verified,m.verified_club_slug,m.trusted_legacy,m.fact_source,m.rules,m.time_class,m.time_control,m.max_rating,m.max_rating_state,m.min_rating,m.min_team_players,m.max_team_players,m.registration_roster_hash,m.start_epoch,m.board_count,m.p2k_score,m.opponent_score,m.is_void,m.payload_hash,m.last_http_status,m.last_verified_at,p.username_key,p.username,p.is_p2k,p.board_no,p.start_rating FROM p2k_g_matches m LEFT JOIN p2k_g_match_players p ON p.match_id=m.match_id WHERE m.verified_club_slug=? AND m.match_id IN ($marks) ORDER BY m.match_id,p.is_p2k,p.board_no,p.username_key");
        $q->execute(array_merge([$club],$ids));$groups=[];$out=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            $id=(string)$r['match_id'];
            if(!isset($groups[$id]))$groups[$id]=['match'=>$r,'players'=>[]];
            if($r['username_key']!==null)$groups[$id]['players'][]=$r;
        }
        foreach($groups as $id=>$g){$p=$extended?self::analyzerHistorical($g['match'],$g['players'],$club,$now):self::analyzerProjection($g['match'],$g['players'],$club,$now);if($p!==null)$out[$id]=$p;}
        return $out;
    }
}
