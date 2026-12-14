<?php
declare(strict_types=1);
namespace P2K\Widgets;
/** Shared pure server-side Recruitment Radar and PRA evaluator. */
final class RecruitmentNeed
{
    // Bounded cheap portfolio projection, adapted from the existing Demand
    // Planner's rating buckets, target tiers and practical cost model.
    public const MAX_MODELED_BOARDS=2048;
    public static function variant(array $d):?string
    {
        $r=strtolower(trim((string)($d['rules']??'')));
        return match($r){'chess','standard'=>'standard','chess960','960'=>'chess960',default=>null};
    }
    public static function seconds(mixed $value):?int
    {
        $v=trim((string)$value);
        if(preg_match('/^(\d+)\/(\d+)$/D',$v,$m)&&$m[1]>0&&$m[2]>0&&((int)$m[2]%(int)$m[1])===0)return (int)($m[2]/$m[1]);
        if(preg_match('/^\d+$/D',$v)&&(int)$v>0)return (int)$v;
        return null;
    }
    private static function compare(array $ours,array $other,int $max):array
    {
        $n=min(count($ours),count($other),$max);$sum=0.;$net=0;
        for($i=0;$i<$n;$i++){
            $sum+=1/(1+pow(10,($other[$i]-$ours[$i])/400));
            $net+=$ours[$i]<=>$other[$i];
        }
        return ['boards'=>$n,'share'=>$n?$sum/$n:.5,'margin'=>$sum-.5*$n,'net'=>$net];
    }
    private static function added(array $ours,array $recruits):array
    {
        $out=array_merge($ours,$recruits);rsort($out,SORT_NUMERIC);return $out;
    }
    private static function tier(array $cmp,int $target,bool $league,array $current):int
    {
        if($cmp['boards']<$target)return 0;
        $s=$cmp['share'];
        if($league){
            if($s>=.55&&$cmp['net']>0)return 4;
            if($s>=.525&&$cmp['net']>=0)return 3;
            if($s>=.5)return 2;
        }elseif($s>=.5)return 4;
        return ($s>$current['share']+.002||$cmp['net']>$current['net'])?1:0;
    }
    private static function buckets(int $min,int $cap):array
    {
        $out=[];
        // Same representative ratings and relative practical costs as
        // recruitment-lineup-core.js; clamp to the match's legal range.
        foreach([[800,1],[900,1.1],[1100,1.25],[1300,1.5],[1500,1.9],[1700,2.7],[1900,4.5],[2000,9]] as [$rep,$cost]){
            $r=max($min,min($cap?:PHP_INT_MAX,$rep));
            if(!isset($out[$r]))$out[$r]=['rating'=>$r,'cost'=>$cost];
        }
        return array_values($out);
    }
    private static function opponentProjection(array $other,int $target,int $min,int $cap):array
    {
        $out=array_slice($other,0,$target);
        if(!$out||count($out)>=$target)return $out;
        // Match the existing Demand Planner's explicit modeled opponent tail.
        $avg=array_sum($out)/count($out);$median=$out[intdiv(count($out),2)];
        $assumed=max($min,min($cap?:2000,(int)(ceil(max($avg,$median)/100)*100)));
        return self::added($out,array_fill(0,$target-count($out),$assumed));
    }
    /**
     * A shortage is not candidate eligibility. Require an additional paired
     * board whose expected net score is non-negative, including rearrangement
     * of existing pairings. A candidate may also fill a competitive slot in
     * a practical multi-recruit portfolio. Never use a hypothetical opponent
     * when no opposing rating evidence exists at all.
     */
    private static function shortageFit(array $ours,array $other,int $target,float $rating,int $min,int $cap,bool $league):array
    {
        $missing=max(0,$target-count($ours));
        $out=['fit'=>false,'mode'=>'none','gain'=>0.,'projectedOpponent'=>0,'targetTier'=>0];
        if(!$missing||!$other||$target>self::MAX_MODELED_BOARDS)return $out;
        $op=self::opponentProjection($other,$target,$min,$cap);
        $out['projectedOpponent']=max(0,$target-count($other));
        $cur=self::compare($ours,$op,$target);
        $direct=self::compare(self::added($ours,[$rating]),$op,$target);
        // Net expected match margin, not just average share: an extra weak
        // board cannot qualify solely because the club has a numerical gap.
        if($direct['boards']>$cur['boards']&&$direct['margin']>=$cur['margin']-1e-9){
            return array_replace($out,['fit'=>true,'mode'=>'direct','gain'=>$direct['margin']-$cur['margin']]);
        }
        if($missing===1)return $out;
        $b=self::buckets($min,$cap);$best=null;
        $consider=static function(array $ratings,float $cost)use(&$best,$ours,$op,$target,$league,$cur){
            $cmp=self::compare(self::added($ours,$ratings),$op,$target);
            $tier=self::tier($cmp,$target,$league,$cur);
            $quality=($cmp['share']-$cur['share'])*100+($cmp['net']-$cur['net'])*.2;
            $practical=$cost+count($ratings)*.08-$quality*.12;
            if($best===null||$tier>$best['tier']||($tier===$best['tier']&&$practical<$best['practical'])){
                $best=['ratings'=>$ratings,'tier'=>$tier,'practical'=>$practical];
            }
        };
        // Bounded representative mixed portfolios, rather than the expensive
        // exhaustive four-trial win-probability solver on every widget request.
        foreach($b as $bucket)$consider(array_fill(0,$missing,$bucket['rating']),$missing*$bucket['cost']);
        $mix=array_unique([1,intdiv($missing,2),$missing-1]);
        for($i=0;$i<count($b);$i++)for($j=$i+1;$j<count($b);$j++)foreach($mix as $hi){
            if($hi<1||$hi>=$missing)continue;
            $lo=$missing-$hi;
            $consider(array_merge(array_fill(0,$lo,$b[$i]['rating']),array_fill(0,$hi,$b[$j]['rating'])),$lo*$b[$i]['cost']+$hi*$b[$j]['cost']);
        }
        if(!$best||$best['tier']===0)return $out;
        $seen=[];
        foreach($best['ratings'] as $i=>$rep){
            if(isset($seen[$rep]))continue;$seen[$rep]=true;
            $remaining=$best['ratings'];array_splice($remaining,$i,1);
            $without=self::compare(self::added($ours,$remaining),$op,$target);
            $with=self::compare(self::added($ours,array_merge($remaining,[$rating])),$op,$target);
            if($with['boards']>$without['boards']&&$with['margin']>=$without['margin']-1e-9&&self::tier($with,$target,$league,$cur)>=$best['tier']){
                return array_replace($out,['fit'=>true,'mode'=>'portfolio','gain'=>$with['margin']-$without['margin'],'targetTier'=>$best['tier']]);
            }
        }
        return $out;
    }
    /** Recruitment defaults, independent of historical statistical provenance.
     * Zero means no restriction. An absent upper limit is not missing evidence
     * for recruitment. Preserve every positive explicit restriction.
     */
    public static function limits(array $d):array
    {
        $limits=[];
        foreach(['minRating','maxRating','minimumPlayers','maximumPlayers'] as $key){
            $limits[$key]=max(0,(int)($d[$key]??0));
        }
        return $limits;
    }
    public static function evaluate(array $m,array $d,?float $rating,int $now,bool $personal=false):array
    {
        $out=['verified'=>false,'priority'=>false,'eligible'=>false,'count'=>0,'baseline'=>0,'score'=>0,'below'=>false,'strengthen'=>false,'full'=>false,'gain'=>0.0,'reason'=>'Unverified match','reasonCode'=>'unverified_match','shortageFit'=>false,'fitMode'=>'none','projectedOpponent'=>0];
        if(empty($d['verified']))return $out;
        $out['verified']=true;
        if(($d['locked']??null)===true)return array_replace($out,['reason'=>'Registration locked','reasonCode'=>'registration_locked']);
        $limits=self::limits($d);
        $min=$limits['minRating'];$cap=$limits['maxRating'];
        $maximum=$limits['maximumPlayers']?:PHP_INT_MAX;
        $minimum=$limits['minimumPlayers'];
        $filter=static function($values)use($min,$cap){
            $out=[];foreach(is_array($values)?$values:[] as $r)if(is_numeric($r)&&is_finite((float)$r)&&$r>0&&$r>=$min&&(!$cap||$r<=$cap))$out[]=(float)$r;
            rsort($out,SORT_NUMERIC);return $out;
        };
        $ours=$filter($d['oursRatings']??[]);$other=$filter($d['opponentRatings']??[]);
        $league=($m['category']??'')==='league'||($m['isLeague']??false)===true;
        $target=min($maximum,max($minimum,count($other)));
        $baseline=max(0,$target-count($ours));$below=count($ours)<$minimum;
        $full=(int)($d['oursCount']??count($ours))>=$maximum;
        $candidate=$personal?$rating:(float)max($min,min($cap?:PHP_INT_MAX,2000));
        $out=array_replace($out,['count'=>$baseline,'baseline'=>$baseline,'below'=>$below,'full'=>$full]);
        if(!empty($d['alreadyRegistered']))return array_replace($out,['reason'=>'Already registered','reasonCode'=>'already_registered']);
        if($personal&&self::variant($d)===null)return array_replace($out,['reason'=>'Unknown chess variant','reasonCode'=>'unknown_variant']);
        if($candidate===null||!is_finite($candidate)||$candidate<=0)return array_replace($out,['reason'=>'Player rating unavailable','reasonCode'=>'rating_unavailable']);
        if($candidate<$min||($cap&&$candidate>$cap))return array_replace($out,['reason'=>'Outside match rating range','reasonCode'=>'rating_outside_range']);
        $out['eligible']=!$full;
        if($target>self::MAX_MODELED_BOARDS)return array_replace($out,['reason'=>'Lineup exceeds bounded model','reasonCode'=>'model_size_limit']);
        if(!$other)return array_replace($out,['reason'=>'No opposing rating evidence','reasonCode'=>'opponent_evidence_unavailable']);
        $strengthen=false;$gain=0.;$fit=['fit'=>false,'mode'=>'none','projectedOpponent'=>0];
        if($ours){
            $current=self::compare($ours,$other,$maximum);
            $after=self::compare(self::added($ours,[$candidate]),$other,$maximum);
            $gain=$after['share']-$current['share'];
            // A shortage must pass the competitive addition/portfolio test.
            // Full teams and balanced-size lineups use the existing material
            // score-share improvement criterion, including strong league teams.
            if($full||$baseline===0)$strengthen=$gain>.005&&(($full&&$league)||$current['share']<($league?.55:.50)-.002);
        }
        if(!$full&&$baseline>0)$fit=self::shortageFit($ours,$other,$target,$candidate,$min,$cap,$league);
        $eligible=!$full||$strengthen;
        $priority=$eligible&&($fit['fit']||$strengthen);
        $score=($baseline*15)+($league?70:0)+(((int)$m['startTime']-$now)<172800?80:0)+($below?100:0)+($strengthen?20:0);
        $reason=$priority?($full?'Lineup improvement (full team)':($below&&$fit['fit']?'Minimum lineup shortage':($fit['fit']?'Lineup expansion':'Lineup improvement'))):($baseline>0&&!$full?'Numerical shortage, but player is not a competitive fit':($full?'No material full-lineup improvement':'No qualifying recruitment need'));
        $code=$priority?'recommended':($baseline>0&&!$full?'not_competitive':($full?'no_full_lineup_improvement':'no_recruitment_need'));
        return array_replace($out,['priority'=>$priority,'eligible'=>$eligible,'score'=>$score,'strengthen'=>$strengthen,'gain'=>$gain,'reason'=>$reason,'reasonCode'=>$code,
            'shortageFit'=>$fit['fit'],'fitMode'=>$fit['mode'],'projectedOpponent'=>$fit['projectedOpponent'],'marginGain'=>$fit['gain']??0.]);
    }

    /** Browsing and simulation share the identical variant/rating selection. */
    public static function forPlayer(array $m,array $d,?array $player,int $now):array
    {
        $variant=self::variant($d);
        $rating=$player===null?null:($player[$variant==='chess960'?'chess960':'classical']??null);
        return self::evaluate($m,$d,is_numeric($rating)?(float)$rating:null,$now,$player!==null);
    }
}
