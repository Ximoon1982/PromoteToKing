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
    public static function project(array $d,array $limits,float $rating,array $need):?array
    {
        if(empty($d['rosterComplete'])||!$need['priority']||$need['below']||$need['fitMode']==='portfolio'||$need['projectedOpponent']>0||$rating<=0)return null;
        $filter=static function(array $ratings)use($limits):array{
            $out=array_values(array_filter($ratings,static fn($r)=>is_numeric($r)&&is_finite((float)$r)&&$r>0&&$r>=$limits['minRating']&&(!$limits['maxRating']||$r<=$limits['maxRating'])));
            rsort($out,SORT_NUMERIC);return $out;
        };
        $ours=$filter($d['oursRatings']??[]);$other=$filter($d['opponentRatings']??[]);$max=$limits['maximumPlayers']?:PHP_INT_MAX;
        if(min(count($ours),count($other),$max)<$limits['minimumPlayers'])return null;
        $before=self::odds($ours,$other,$max);$ours[]=$rating;rsort($ours,SORT_NUMERIC);$after=self::odds($ours,$other,$max);
        return $before===null||$after===null?null:['before'=>$before,'after'=>$after,'evidence'=>'complete-registration-v1'];
    }
    public static function describe(array $m):string
    {
        $reason=(string)($m['reason']??'');$odds=$m['winOdds']??null;
        if($reason==='Administrator-requested reinforcement')return 'The club administration has requested reinforcements for this match.';
        if(str_starts_with($reason,'Minimum lineup shortage'))return 'Help us reach the minimum number of players.';
        if(is_array($odds)&&($odds['evidence']??null)==='complete-registration-v1'&&is_numeric($odds['before']??null)&&is_numeric($odds['after']??null)){
            $a=(float)$odds['before'];$b=(float)$odds['after'];
            if($a>=0&&$b<=1&&$b-$a>0.050000000001){
                $x=(int)round($a*100);$y=(int)round($b*100);
                return "Your participation could increase our estimated chances of winning from {$x}% to {$y}%.";
            }
        }
        if(str_starts_with($reason,'Lineup improvement (full team)'))return 'Your rating could strengthen our lineup even though the team is full.';
        if(str_starts_with($reason,'Lineup expansion'))return 'Help us field a stronger, larger team.';
        return 'Your participation would strengthen our lineup.';
    }
}
