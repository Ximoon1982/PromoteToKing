<?php
declare(strict_types=1);
namespace P2K\Green;
use PDO;
use P2K\Shared\FilesystemCache;
require_once __DIR__.'/GreenConfig.php';
require_once __DIR__.'/GreenRepository.php';
require_once __DIR__.'/GreenCompatibility.php';
require_once dirname(__DIR__,2).'/shared/FilesystemCache.php';

/** Bounded existing observation pipeline, using server-attested cache only. */
final class AttestedObservations
{
    public static function resource(string $url,string $club):?array
    {
        if(preg_match('~^https://api\.chess\.com/pub/player/([a-z0-9_-]+)(?:/(stats|clubs|games))?/?$~iD',$url,$m))
            return ['kind'=>$m[2]??'profile','key'=>strtolower($m[1])];
        if(preg_match('~^https://api\.chess\.com/pub/match/([1-9][0-9]*)/?$~D',$url,$m))
            return ['kind'=>'match','key'=>$m[1]];
        return null;
    }
    public static function trusted(?array $entry,int $now):?array
    {
        if(!$entry||(int)($entry['status_code']??0)!==200||!str_starts_with((string)($entry['consumer']??''),'oauth-attested'))return null;
        if(!preg_match('/^oauth-attested-v2917:([0-9]+)$/D',(string)$entry['consumer'],$m))return null;
        $stamp=(int)$m[1];
        if($stamp<=$now-120||$stamp>$now||$stamp>(int)($entry['_fetched_epoch']??0))return null;
        $body=json_decode((string)($entry['body_json']??''),true);
        return is_array($body)&&$body!==[]?['stamp'=>$stamp,'body'=>$body]:null;
    }
    public static function ingest(PDO $core,array $storage,string $club,array $observations):array
    {
        $answer=['ok'=>true,'accepted'=>0,'updated'=>0,'queued'=>0,'results'=>[]];
        if(class_exists(\P2K\TeamPoints\PreviewIsolation::class)&&\P2K\TeamPoints\PreviewIsolation::active())return $answer;
        $cache=new FilesystemCache($storage);$now=time();$work=[];
        foreach($observations as $i=>$o){
            $answer['results'][$i]=['accepted'=>false,'reason'=>'not_attested_or_unsupported'];
            if(!is_array($o)||!is_string($o['url']??null))continue;
            $url=$o['url'];$resource=self::resource($url,$club);if(!$resource)continue;
            $entry=self::trusted($cache->get($url),$now);if(!$entry)continue;
            $work[$i]=[$url,$resource,$entry];
        }
        if(!$work)return $answer;
        if((int)$core->query("SELECT GET_LOCK('p2k_green_worker',0)")->fetchColumn()!==1)
            return $answer+['deferred'=>true,'reason'=>'green_busy','retry_after_seconds'=>10];
        try{
            $repo=new GreenRepository($core,GreenConfig::analytics(),$club);
            $compat=new GreenCompatibility($repo);$deadline=microtime(true)+2.0;
            foreach($work as $i=>[$url,$res,$entry]){
                if(microtime(true)>=$deadline){$answer['deferred']=true;$answer['reason']='green_busy';break;}
                try{
                    $result=self::apply($repo,$res,$url,$entry);
                    $answer['results'][$i]=$result;
                    if(empty($result['accepted']))continue;
                    $answer['accepted']++;$answer['updated']+=(int)($result['changed']??0);
                    try{
                        if($res['kind']==='match')$compat->projectMatch((int)$res['key'],false);
                        elseif(!in_array($res['kind'],['clubs','games'],true))$compat->projectMember($res['key']);
                    }catch(\Throwable){}
                }catch(\Throwable){$answer['results'][$i]=['accepted'=>false,'reason'=>'green_ingest_failed'];}
            }
        }finally{$core->query("SELECT RELEASE_LOCK('p2k_green_worker')");}
        return $answer;
    }
    public static function apply(GreenRepository $repo,array $res,string $url,array $entry):array
    {
        $db=$repo->core;$stamp=$entry['stamp'];$payload=$entry['body'];$key=$res['key'];$kind=$res['kind'];$when=gmdate('Y-m-d H:i:s',$stamp);
        $skip=static fn($reason)=>['accepted'=>false,'reason'=>$reason];
        if($kind==='games'){
            $ok=AcquisitionReuse::observe($db,$key,'games',$payload,$stamp);
            return ['accepted'=>$ok,'changed'=>$ok?1:0,'type'=>'player_current_games','reason'=>$ok?'':'invalid_or_older_games'];
        }
        if($kind==='clubs'){
            $p=PlayerClubMemberships::target($db,$key);
            if(!$p||PlayerClubMemberships::parse($payload,$repo->clubSlug)===null)return $skip('invalid_membership');
            $ok=PlayerClubMemberships::observe($db,$p,200,$payload,$repo->clubSlug,$stamp);
            return ['accepted'=>$ok,'changed'=>$ok?1:0,'type'=>'player_clubs','reason'=>$ok?'':'older_or_duplicate'];
        }
        if($kind==='match'){
            $q=$db->prepare('SELECT last_verified_at,last_observed_at FROM p2k_g_matches WHERE match_id=? AND club_verified=1 AND verified_club_slug=?');
            $q->execute([$key,$repo->clubSlug]);$old=$q->fetch(PDO::FETCH_ASSOC);
            if(!$old||count((array)($payload['teams']??[]))!==2||(string)($payload['id']??'')!==$key)return $skip('unknown_or_invalid_match');
            $own=0;foreach($payload['teams'] as $team)if(is_array($team)&&PlayerClubMemberships::slug($team['@id']??$team['url']??null)===$repo->clubSlug)$own++;
            if($own!==1)return $skip('club_mismatch');
            if(max((string)$old['last_verified_at'],(string)$old['last_observed_at'])>=$when)return $skip('older_or_duplicate');
            $r=$repo->ingestObservation($url,$payload,'oauth_attested');
            if(empty($r['result']['retry_pending'])&&empty($r['result']['observation_rejected'])){
                $db->prepare('UPDATE p2k_g_matches SET last_verified_at=?,last_observed_at=?,updated_at=updated_at WHERE match_id=?')->execute([$when,$when,$key]);
            }else return $skip('match_rejected');
            return $r;
        }
        $q=$db->prepare('SELECT chess_player_id,profile_checked_at,stats_checked_at FROM p2k_g_players WHERE username_key=? AND current_member=1');
        $q->execute([$key]);$old=$q->fetch(PDO::FETCH_ASSOC);if(!$old)return $skip('not_current_member');
        $field=$kind==='stats'?'stats_checked_at':'profile_checked_at';
        if((string)$old[$field]>=$when)return $skip('older_or_duplicate');
        if($kind==='profile'){
            if(!is_numeric($payload['player_id']??null)||strtolower((string)($payload['username']??''))!==$key||empty($payload['status']))return $skip('invalid_profile');
            if($old['chess_player_id']!==null&&(string)$old['chess_player_id']!==(string)$payload['player_id'])return $skip('identity_conflict');
        }elseif(!is_numeric($payload['chess_daily']['last']['rating']??null)&&!is_numeric($payload['chess960_daily']['last']['rating']??$payload['chess960']['last']['rating']??null))return $skip('invalid_stats');
        $r=$repo->ingestObservation($url,$payload,'oauth_attested');
        $db->prepare("UPDATE p2k_g_players SET $field=?,updated_at=updated_at WHERE username_key=?")->execute([$when,$key]);
        try{AcquisitionReuse::observe($db,$key,$kind,$payload,$stamp);}catch(\Throwable){}
        return $r;
    }
}
