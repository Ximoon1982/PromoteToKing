<?php
declare(strict_types=1);
namespace P2K\TeamPoints\PersonalRecap;
final class Comparison {
    public const REVISION=4;
    public static function active(array $r):bool{return (float)($r['daily']['points']??0)>0||(float)($r['arena']['points']??0)>0;}
    public static function qualified(?array $ref):bool{return ($ref['schema']??null)===Metrics::SCHEMA&&($ref['revision']??null)===self::REVISION;}
    /** Earlier sorted references cannot recover new participation or day-union axes. */
    public static function upgrade(?array $ref):?array{return self::qualified($ref)?$ref:null;}
    public static function values(array $r):array{
        $d=$r['daily'];$a=$r['arena'];$days=$r['activity']??[];
        // Count only completed daily game days and verified arena dates; a day
        // shared by both disciplines is counted exactly once.
        $activityDays=is_array($days['daily']??null)&&is_array($days['arena']??null)
            ?(float)count($days['daily']+$days['arena']):null;
        return ['activity'=>(float)$d['games'],'daily_points'=>(float)$d['points'],
            'league'=>(float)$d['league_games'],'consistency'=>$activityDays,
            'arenas'=>isset($a['arenas'])?(float)$a['arenas']:null,
            'arena'=>!empty($a['undated_arenas'])?null:(float)$a['points']];
    }
    public static function reference(iterable $recaps):array{
        $axes=[];$count=0;foreach($recaps as $r){if(!self::active($r))continue;$count++;foreach(self::values($r) as $k=>$v)if($v!==null&&(!in_array($k,['daily_points','arena'],true)||$v>0))$axes[$k][]=$v;}
        foreach($axes as &$a)sort($a,SORT_NUMERIC);unset($a);return ['schema'=>Metrics::SCHEMA,'revision'=>self::REVISION,'members'=>$count,'axes'=>$axes];
    }
    public static function apply(array $recap,?array $ref):array{
        $ref=self::upgrade($ref);$out=[];foreach(self::values($recap) as $k=>$v){$list=$ref['axes'][$k]??[];$n=count($list);$p=null;if($v!==null&&$n>=2){$below=0;$equal=0;foreach($list as $x){if($x<$v)$below++;elseif(abs($x-$v)<1e-8)$equal++;}$p=round(100*($below+$equal/2)/$n,1);}$out[$k]=['value'=>$v,'percentile'=>$p,'members'=>$n,'population'=>match($k){'daily_points'=>'daily-positive-points','arena'=>'arena-positive-points',default=>'annual-positive-points'},'estimated'=>($k==='arena'&&!empty($recap['arena']['rank_end']['estimated']))||($k==='arenas'&&(!empty($recap['arena']['approximate_arenas'])||!empty($recap['arena']['undated_arenas'])))];}
        $recap['comparison']=['members'=>$ref['members']??0,'population'=>'annual-positive-points','revision'=>self::REVISION,'axes'=>$out,'ready'=>($ref['members']??0)>=2,'source'=>$ref['source']??'completed-campaign','observed_at'=>$ref['observed_at']??null];return $recap;
    }
}
