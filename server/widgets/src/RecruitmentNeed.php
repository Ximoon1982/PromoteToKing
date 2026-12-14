<?php
declare(strict_types=1);
namespace P2K\Widgets;
/** Shared pure server-side Recruitment Radar and PRA evaluator. */
final class RecruitmentNeed
{
    public static function variant(array $d):?string
    {
        $r=strtolower(trim((string)($d['rules']??'')));
        return match($r){'chess','standard'=>'standard','chess960','960'=>'chess960',default=>null};
    }
    public static function seconds(mixed $value):?int
    {
        $v=trim((string)$value);
        if(preg_match('/^(\d+)\/(\d+)$/D',$v,$m)&&$m[1]>0)return (int)($m[2]/$m[1]);
        if(preg_match('/^\d+$/D',$v)&&(int)$v>0)return (int)$v;
        return null;
    }
    private static function score(array $ours,array $other,int $max):float
    {
        $n=min(count($ours),count($other),$max);if($n===0)return .5;
        $sum=0.;for($i=0;$i<$n;$i++)$sum+=1/(1+pow(10,($other[$i]-$ours[$i])/400));
        return $sum/$n;
    }
    public static function evaluate(array $m,array $d,?float $rating,int $now,bool $personal=false):array
    {
        $out=['verified'=>false,'priority'=>false,'eligible'=>false,'count'=>0,'baseline'=>0,'score'=>0,'below'=>false,'strengthen'=>false,'full'=>false,'gain'=>0.0,'reason'=>'Unverified match'];
        if(empty($d['verified'])||($d['locked']??null)===true)return $out;
        $min=max(0,(int)($d['minRating']??0));$cap=(int)($d['maxRating']??0);
        $maximum=(int)($d['maximumPlayers']??0);$maximum=$maximum>0?$maximum:PHP_INT_MAX;
        $minimum=max(0,(int)($d['minimumPlayers']??0));
        $filter=static function($values)use($min,$cap){
            $out=[];foreach(is_array($values)?$values:[] as $r)if(is_numeric($r)&&is_finite((float)$r)&&$r>0&&$r>=$min&&(!$cap||$r<=$cap))$out[]=(float)$r;
            rsort($out,SORT_NUMERIC);return $out;
        };
        $ours=$filter($d['oursRatings']??[]);$other=$filter($d['opponentRatings']??[]);
        $league=($m['category']??'')==='league'||($m['isLeague']??false)===true;
        $baseline=max(0,min($maximum,max($minimum,count($other)))-count($ours));
        $below=count($ours)<$minimum;
        $full=(int)($d['oursCount']??count($ours))>=$maximum;
        $candidate=$personal?$rating:(float)max($min,min($cap?:PHP_INT_MAX,2000));
        $allowed=$candidate!==null&&is_finite($candidate)&&$candidate>0&&$candidate>=$min&&(!$cap||$candidate<=$cap);
        $strengthen=false;$gain=0.;
        if($allowed&&$other&&$ours){
            $projected=$ours;$projected[]=$candidate;rsort($projected,SORT_NUMERIC);
            $current=self::score($ours,$other,$maximum);$after=self::score($projected,$other,$maximum);$gain=$after-$current;
            // A full league lineup may still be strengthened even above the
            // usual target. Adding a lower-rated reserve never counts as a gain.
            $strengthen=$gain>.005&&(($full&&$league)||$current<($league?.55:.50)-.002);
        }
        $eligible=(!$personal||$allowed)&&empty($d['alreadyRegistered'])&&(!$full||$strengthen);
        $priority=$eligible&&((!$full&&$baseline>0)||$strengthen);
        $score=($baseline*15)+($league?70:0)+(((int)$m['startTime']-$now)<172800?80:0)+($below?100:0)+($strengthen?20:0);
        return ['verified'=>true,'priority'=>$priority,'eligible'=>$eligible,'count'=>$baseline,'baseline'=>$baseline,'score'=>$score,'below'=>$below,'strengthen'=>$strengthen,'full'=>$full,'gain'=>$gain,
            'reason'=>$priority?($full?'Lineup improvement (full team)':($below?'Minimum lineup shortage':($baseline>0?'Lineup expansion':'Lineup improvement'))):'No qualifying recruitment need'];
    }
}
