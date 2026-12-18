<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;

/** Presentation-only, same four half-point trials per board as the dashboard.
 * No hypothetical opponents or extra recruits; bound the exact calculation. */
final class MemberReason
{
    public static function odds(array $ours,array $other,int $max):?float
    {
        $n=min(count($ours),count($other),$max);
        if($n<1||$n>64)return null;
        $dist=[1.0];
        for($b=0;$b<$n;$b++){
            $p=1/(1+pow(10,($other[$b]-$ours[$b])/400));
            for($t=0;$t<4;$t++){
                $next=array_fill(0,count($dist)+1,0.0);
                foreach($dist as $i=>$v){$next[$i]+=$v*(1-$p);$next[$i+1]+=$v*$p;}
                $dist=$next;
            }
        }
        return max(0.0,min(1.0,array_sum(array_slice($dist,2*$n+1))));
    }
    /** Actual registered lineups only. Manual calls do not require Radar
     * relevance, but the same evidence and bounded odds model still apply. */
    public static function project(array $d,array $limits,float $rating,array $need,bool $critical=false):?array
    {
        if(empty($d['rosterComplete'])||!is_finite($rating)||$rating<=0||$rating<$limits['minRating']||($limits['maxRating']&&$rating>$limits['maxRating']))return null;
        if(!$critical&&(!$need['priority']||$need['below']||$need['fitMode']==='portfolio'||$need['projectedOpponent']>0))return null;
        $rawOurs=$d['oursRatings']??[];$rawOther=$d['opponentRatings']??[];
        if(count($rawOurs)!==(int)($d['oursCount']??-1)||count($rawOther)!==(int)($d['opponentCount']??-1))return null;
        foreach(array_merge($rawOurs,$rawOther) as $r)if(!is_numeric($r)||!is_finite((float)$r)||$r<=0)return null;
        $filter=static function(array $ratings)use($limits):array{
            $out=array_values(array_filter($ratings,static fn($r)=>$r>=$limits['minRating']&&(!$limits['maxRating']||$r<=$limits['maxRating'])));
            rsort($out,SORT_NUMERIC);return $out;
        };
        $ours=$filter($rawOurs);$other=$filter($rawOther);$max=$limits['maximumPlayers']?:PHP_INT_MAX;
        $n=min(count($ours),count($other),$max);$added=$ours;$added[]=$rating;rsort($added,SORT_NUMERIC);
        $n2=min(count($added),count($other),$max);
        if($n2<1||$n2>64)return null;
        $share=static function(array $a,array $b,int $n):?float{
            if(!$n)return null;$sum=0.;
            for($i=0;$i<$n;$i++)$sum+=1/(1+pow(10,($b[$i]-$a[$i])/400));
            return $sum/$n;
        };
        $beforeShare=$share($ours,$other,$n);$afterShare=$share($added,$other,$n2);
        // Never use hypothetical recruits or opponents to manufacture odds.
        $before=$n>=max(1,$limits['minimumPlayers'])?self::odds($ours,$other,$max):null;
        $after=$before!==null?self::odds($added,$other,$max):null;
        return ['before'=>$before,'after'=>$after,'evidence'=>'complete-registration-v1',
            'boardsBefore'=>$n,'boardsAfter'=>$n2,'minimumPlayers'=>$limits['minimumPlayers'],
            'ourEligibleBefore'=>count($ours),'full'=>$limits['maximumPlayers']>0&&(int)$d['oursCount']>=$limits['maximumPlayers'],
            'scoreShareGain'=>$beforeShare===null?null:$afterShare-$beforeShare];
    }
    private static function probabilityText(array $odds):string
    {
        if(($odds['evidence']??null)!=='complete-registration-v1'||!is_numeric($odds['before']??null)||!is_numeric($odds['after']??null))return '';
        $a=(float)$odds['before'];$b=(float)$odds['after'];
        // Existing presentation rule: strictly more than five percentage
        // points of improvement, not absolute probability > 5%.
        if(!is_finite($a)||!is_finite($b)||$a<0||$a>1||$b<0||$b>1||$b-$a<=0.050000000001)return '';
        $x=(int)round($a*100);$y=(int)round($b*100);
        return "Your participation could increase our estimated chances of winning from {$x}% to {$y}%.";
    }
    /** Critical calls may be deliberately selected outside Radar priority.
     * Complete, verified registration counts are still useful even when
     * registered ratings are missing. Counts are registrations, not eligible
     * rating-filtered boards or hypothetical recruits. */
    public static function criticalLineup(array $d,array $limits,bool $completeRatings):string
    {
        if(empty($d['verified'])||empty($d['rosterComplete'])||!is_int($d['oursCount']??null)||!is_int($d['opponentCount']??null))return '';
        $ours=$d['oursCount'];$other=$d['opponentCount'];
        if($ours<0||$other<0)return '';
        $min=max(0,(int)($limits['minimumPlayers']??0));$max=max(0,(int)($limits['maximumPlayers']??0));
        $text="Current registrations: P2K {$ours}, opponent {$other}.";
        if($ours<$min){$gap=$min-$ours;$text.=' We need '.$gap.' more '.($gap===1?'registration':'registrations').' to reach the match minimum.';}
        elseif($max>0&&$ours>=$max)$text.=' Our lineup has reached the maximum team size.';
        else{
            $gap=max(0,min($other,$max?:PHP_INT_MAX)-$ours);
            if($gap>0)$text.=' There is room for '.$gap.' more '.($gap===1?'registration':'registrations').' against the opponent’s current lineup.';
        }
        if(!$completeRatings)$text.=' Some registered player ratings are missing, so a personalized rating-based estimate is unavailable.';
        return $text;
    }
    public static function describe(array $m,bool $critical=false):string
    {
        $reason=(string)($m['reason']??'');$odds=$m['winOdds']??null;
        $manual=$critical||!empty($m['manualCritical'])||$reason==='Administrator-requested reinforcement';
        $purpose=$manual?'The club administration has requested reinforcements for this match.':'';
        $detail='';
        if(str_starts_with($reason,'Minimum lineup shortage'))$detail='Help us reach the minimum number of players.';
        elseif(str_starts_with($reason,'Lineup improvement (full team)'))$detail='Your rating could strengthen our lineup even though the team is full.';
        elseif(str_starts_with($reason,'Lineup expansion'))$detail='Help us field a stronger, larger team.';
        elseif(str_starts_with($reason,'Lineup improvement'))$detail='Your rating could strengthen our lineup.';
        elseif($manual&&is_array($odds)&&($odds['evidence']??null)==='complete-registration-v1'){
            $n=$odds['boardsBefore']??null;$n2=$odds['boardsAfter']??null;
            $gain=$odds['scoreShareGain']??null;
            if(is_int($odds['ourEligibleBefore']??null)&&$odds['ourEligibleBefore']<($odds['minimumPlayers']??0))$detail='Help us reach the minimum number of players.';
            elseif(is_int($n)&&is_int($n2)&&$n2>$n)$detail='Your participation could add a paired board to our lineup.';
            elseif(is_numeric($gain)&&$gain>0.005)$detail=!empty($odds['full'])?'Your rating could strengthen our lineup even though the team is full.':'Your rating could strengthen our lineup.';
        }
        elseif(!$manual)$detail='Your participation would strengthen our lineup.';
        $percentage=is_array($odds)?self::probabilityText($odds):'';
        $lineup=$manual&&is_string($m['criticalLineup']??null)?$m['criticalLineup']:'';
        return implode(' ',array_filter([$purpose,$detail,$lineup,$percentage],static fn($v)=>$v!==''));
    }
}
