<?php
declare(strict_types=1);
namespace P2K\Green;

/** Complete registration evidence is independent of playable board count. */
final class RegistrationRoster
{
    /** Canonical rows for both sides, or null when the response is incomplete. */
    public static function observe(array $ours,array $other,int $boards):?array
    {
        $rows=[];$seen=[];
        foreach([[1,$ours],[0,$other]] as [$side,$team]){
            if(!isset($team['players'])||!is_array($team['players'])||!array_is_list($team['players']))return null;
            foreach($team['players'] as $i=>$p){
                if(!is_array($p)||!is_string($p['username']??null))return null;
                $name=trim($p['username']);$key=strtolower($name);
                if($key===''||strlen($key)>120||isset($seen[$key]))return null;
                $seen[$key]=true;
                $rating=$p['rating']??$p['start_rating']??null;
                $rating=is_numeric($rating)&&is_finite((float)$rating)&&(float)$rating===(float)(int)$rating&&(float)$rating>0&&(float)$rating<=2147483647?(int)$rating:null;
                $url=is_string($p['board']??null)?trim($p['board']):'';
                $board=$i+1;
                if($url!==''&&preg_match('/\/(\d+)\/?$/D',$url,$m))$board=(int)$m[1];
                // An unpaired registrant has no physical board. Do not invent one.
                if($board<1||$board>$boards){$board=null;$url='';}
                $rows[]=['username_key'=>$key,'username'=>$name,'is_p2k'=>$side,'board_no'=>$board,
                    'board_url'=>$url?:null,'start_rating'=>$rating,'played_as_white'=>$p['played_as_white']??null,
                    'played_as_black'=>$p['played_as_black']??null,'hint_hash'=>hash('sha256',json_encode([$p['played_as_white']??null,$p['played_as_black']??null,$rating,$p['status']??null,$p['result']??null],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))];
            }
        }
        return $rows;
    }

    /** Compare persisted identities, sides and ratings, not merely row counts. */
    public static function signature(array $rows):string
    {
        $canonical=[];
        foreach($rows as $r)$canonical[]=[(int)$r['is_p2k'],strtolower((string)$r['username_key']),$r['start_rating']===null?null:(int)$r['start_rating']];
        usort($canonical,static fn($a,$b)=>($a[0]<=>$b[0])?:strcmp($a[1],$b[1]));
        return hash('sha256',json_encode($canonical,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
}
