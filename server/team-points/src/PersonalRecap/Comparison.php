<?php
declare(strict_types=1);
namespace P2K\TeamPoints\PersonalRecap;
final class Comparison {
    public static function values(array $r):array{
        $d=$r['daily'];$a=$r['arena'];
        return ['activity'=>(float)$d['games'],'performance'=>$d['games']>=10?100*$d['points']/$d['games']:null,'league'=>(float)$d['league_games'],'arena'=>$a['undated_arenas']?null:(float)$a['points'],'consistency'=>(float)$d['active_days'],'diversity'=>(float)($d['started_clubs']??$d['opposing_clubs']),'daily_points'=>(float)$d['points']];
    }
    public static function reference(iterable $recaps):array{
        $axes=[];$count=0;foreach($recaps as $r){$count++;foreach(self::values($r) as $k=>$v)if($v!==null)$axes[$k][]=$v;}
        foreach($axes as &$a)sort($a,SORT_NUMERIC);unset($a);return ['schema'=>Metrics::SCHEMA,'members'=>$count,'axes'=>$axes];
    }
    public static function apply(array $recap,?array $ref):array{
        $out=[];foreach(self::values($recap) as $k=>$v){$list=$ref['axes'][$k]??[];$n=count($list);$p=null;if($v!==null&&$n>=2){$below=0;$equal=0;foreach($list as $x){if($x<$v)$below++;elseif(abs($x-$v)<1e-8)$equal++;}$p=round(100*($below+$equal/2)/$n,1);}$out[$k]=['value'=>$v,'percentile'=>$p,'members'=>$n,'estimated'=>$k==='arena'&&!empty($recap['arena']['rank_end']['estimated'])];}
        $recap['comparison']=['members'=>$ref['members']??0,'axes'=>$out,'ready'=>($ref['members']??0)>=2,'source'=>$ref['source']??'completed-campaign','observed_at'=>$ref['observed_at']??null];return $recap;
    }
}
