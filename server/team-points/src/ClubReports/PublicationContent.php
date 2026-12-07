<?php
declare(strict_types=1);
namespace P2K\TeamPoints\ClubReports;

/** Pure publication projections. Never change canonical scores or eligibility. */
final class PublicationContent {
    public static function mention(mixed $value):string {
        if(is_array($value))$value=$value['text']??$value['username']??'';
        $name=ltrim(trim((string)$value),'@');
        return $name===''?'':'@'.$name;
    }
    public static function mentions(array $values):array {
        $out=[];foreach($values as $v){$name=self::mention($v);if($name!=='')$out[strtolower($name)]??=$name;}return array_values($out);
    }
    /** Upgrade old stored presentation data without losing recognition fingerprints. */
    public static function normalize(string $section,array $data):array {
        $tables=[];
        foreach($data['tables']??[] as $table){
            $columns=$table['columns']??[];
            if($section==='daily'&&($table['title']??'')==='Top 32 KO candidates'){
                $i=array_search('Player',$columns,true);$names=[];
                if($i!==false)foreach(array_slice($table['rows']??[],0,32) as $row)$names[]=$row[$i]??'';
                $data['name_lists']=[['title'=>'Top 32 KO candidates','names'=>self::mentions($names)]];
                continue;
            }
            $player=array_search('Player',$columns,true);
            if(in_array($section,['daily','arena'],true)&&$player!==false)
                foreach($table['rows'] as &$row)$row[$player]=self::mention($row[$player]??'');
            unset($row);
            if($section==='tournaments'){
                foreach(['Gold','Silver','Bronze'] as $metal){
                    $i=array_search($metal,$columns,true);if($i===false)continue;
                    foreach($table['rows'] as &$row){
                        $raw=$row[$i]??null;
                        $row[$i]=$raw===null?null:(implode(', ',self::mentions(is_array($raw)?$raw:explode(',',$raw)))?:null);
                    }unset($row);
                }
            }
            if($section==='trophies'){
                $i=array_search('Description',$columns,true);
                if($i!==false){array_splice($table['columns'],$i,1);foreach($table['rows'] as &$row)array_splice($row,$i,1);unset($row);}
            }
            $tables[]=$table;
        }
        if(isset($data['tables']))$data['tables']=$tables;
        return $data;
    }
    /** Achievement keys correspond to the canonical daily/live definitions. */
    public static function rankCatalog(string $section,array $definitions):array {
        $out=[];
        foreach($definitions as $def){
            $live=$section==='live-promotions';
            $key=$live?'live-rank-'.preg_replace('/^live_/','',(string)$def['key']):'daily-'.$def['key'];
            $out[$key]=['title'=>(string)$def['name'],'minimum'=>(float)$def['minimum'],'artwork'=>'https://www.promotetoking.org/assets/images/'.($live?'live-ranks':'ranks').'/'.rawurlencode((string)$def['framed_image'])];
        }
        return $out;
    }
    /** One highest verifiably dated newly earned rank per canonical identity and family. */
    public static function promotions(iterable $records,array $catalog,string $section,array $period,RecognitionPolicy $policy,bool $currentOnly):array {
        $best=[];$uncertain=[];
        $precision=$section==='live-promotions'?'mca-event-date':'game-time';
        foreach($records as $row){
            $key=(string)($row['achievement_key']??'');$rank=$catalog[$key]??null;if(!$rank)continue;
            $name=(string)($row['username_key']??'');if(!$policy->allows($name,$currentOnly))continue;
            $canonical=$policy->canonicalUsername($name);if(!$policy->allows($canonical,$currentOnly))continue;
            $when=(string)($row['earned_at']??'');
            if(!ReportPeriod::contains($period,$when))continue;
            if(($row['earned_at_precision']??'')!==$precision){$uncertain[$canonical]=true;continue;}
            if(!isset($best[$canonical])||$rank['minimum']>$catalog[$best[$canonical]]['minimum'])$best[$canonical]=$key;
        }
        $groups=[];foreach($best as $user=>$key)$groups[$key][]=$user;
        uasort($catalog,static fn($a,$b)=>$b['minimum']<=>$a['minimum']);
        $lists=[];foreach($catalog as $key=>$rank)if(isset($groups[$key])){
            $names=$groups[$key];natcasesort($names);
            $lists[]=['title'=>$rank['title'],'artwork'=>$rank['artwork'],'names'=>self::mentions(array_values($names))];
        }
        return ['name_lists'=>$lists,'uncertain_players'=>count($uncertain)];
    }
}
