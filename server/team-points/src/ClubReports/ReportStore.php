<?php
declare(strict_types=1);
namespace P2K\TeamPoints\ClubReports;

final class ReportStore {
    public const SECTIONS=[
        'opening'=>['Opening editorial','manual'],
        'recruitment'=>['Matches to join','assisted'],
        'daily'=>['Daily Match Points','automatic'],
        'arena'=>['Multi Club Arena Points','automatic'],
        'daily-promotions'=>['Daily rank promotions','automatic'],
        'live-promotions'=>['Live rank promotions','automatic'],
        'performance'=>['Club performance','automatic'],
        'leagues'=>['League match results','automatic'],
        'arena-summary'=>['Arena activity and results','automatic'],
        'members'=>['Membership and demographics','automatic'],
        'ratings'=>['Rating and country snapshot (current)','automatic'],
        'trophies'=>['Trophies','automatic'],
        'achievements'=>['Player achievements','automatic'],
        'leaderboard'=>['External leaderboard observation and outlook (current)','automatic'],
        'tournaments'=>['Internal tournaments','automatic'],
        'vote-chess'=>['Vote Chess and other events','manual'],
        'review'=>['Previous objectives and assessment','manual'],
        'objectives'=>['New objectives and priorities','manual'],
        'links'=>['Previous announcements and links','manual'],
    ];
    public function __construct(private readonly string $root) {}
    private function ensure():void {
        \P2K\Shared\FilesystemCache::ensureProtectedDirectory($this->root);
        if(!is_file($this->root.'/.htaccess'))throw new \RuntimeException('Report storage protection unavailable.');
    }
    private function path(string $id):string {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \InvalidArgumentException('Invalid report ID.');
        return $this->root.'/'.$id.'.json';
    }
    private function write(array $r):void {
        $target=$this->path($r['id']);$tmp=tempnam($this->root,'.draft-');
        if($tmp===false)throw new \RuntimeException('Could not allocate draft.');
        try {
            $bytes=json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            if(strlen($bytes)>12582912)throw new \RuntimeException('Report exceeds storage limit.');
            if(file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)||!chmod($tmp,0600)||!rename($tmp,$target))throw new \RuntimeException('Report save failed.');
        } finally {if(is_file($tmp))@unlink($tmp);}
    }
    public static function template(array $p,string $eligibility):array {
        if(!in_array($eligibility,['current','all'],true))throw new \InvalidArgumentException('Invalid contributor policy.');
        $sections=[];
        foreach(self::SECTIONS as $key=>[$title,$mode]){
            $enabled=$p['type']!=='monthly'||!in_array($key,['leagues','arena-summary','members','ratings'],true);
            if(in_array($key,['ratings','leaderboard'],true))$enabled=false;
            $sections[$key]=['title'=>$title,'mode'=>$mode,'enabled'=>$enabled,'note'=>$key==='opening'?'Promoters!':'','state'=>$mode==='manual'?'manual':'pending','data'=>null,'selected'=>[],'generated_at'=>null,'error'=>null];
        }
        $r=['schema'=>1,'id'=>bin2hex(random_bytes(16)),'revision'=>1,'period'=>$p,'eligibility'=>$eligibility,'title'=>'Promote to King — '.$p['label'],'sections'=>$sections,'order'=>array_keys($sections),'created_at'=>gmdate(DATE_ATOM),'updated_at'=>gmdate(DATE_ATOM)];
        return $r;
    }
    public function create(array $p,string $eligibility):array {
        $this->ensure();$r=self::template($p,$eligibility);
        $prior=ReportPeriod::previous($p);
        if($prior!==null)foreach($this->listing() as $candidate){
            $cp=$candidate['period'];
            if($cp['type']!==$prior['type']||$cp['year']!==$prior['year']||$cp['number']!==$prior['number'])continue;
            $old=$this->get($candidate['id']);$objectives=trim((string)($old['sections']['objectives']['note']??''));
            if($objectives!=='')$r['sections']['review']['note']="Objectives carried forward from ".$cp['label'].":\n".$objectives."\n\nAssessment: ";
            break;
        }
        $this->write($r);return $r;
    }
    public function get(string $id):array {
        $path=$this->path($id);
        if(!is_file($path))throw new \InvalidArgumentException('Report not found.');
        $raw=file_get_contents($path);if($raw===false)throw new \RuntimeException('Report unavailable.');
        $r=json_decode($raw,true,128,JSON_THROW_ON_ERROR);
        if(!is_array($r)||($r['schema']??null)!==1||($r['id']??null)!==$id)throw new \RuntimeException('Invalid stored report.');
        return self::upgrade($r);
    }
    public static function upgrade(array $r):array {
        // Preserve the user's ordering, inserting only newly introduced sections.
        $after='arena';
        foreach(['daily-promotions','live-promotions'] as $key){
            if(!isset($r['sections'][$key])){
                [$title,$mode]=self::SECTIONS[$key];
                $r['sections'][$key]=['title'=>$title,'mode'=>$mode,'enabled'=>true,'note'=>'','state'=>'pending','data'=>null,'selected'=>[],'generated_at'=>null,'error'=>null];
                $pos=array_search($after,$r['order'],true);
                array_splice($r['order'],$pos===false?count($r['order']):$pos+1,0,[$key]);
            }$after=$key;
        }
        foreach($r['sections'] as $key=>&$section)if(is_array($section['data']??null))$section['data']=PublicationContent::normalize($key,$section['data']);
        unset($section);
        return $r;
    }
    public function listing():array {
        if(!is_dir($this->root))return [];
        $paths=glob($this->root.'/*.json')?:[];
        usort($paths,static fn($a,$b)=>filemtime($b)<=>filemtime($a));$out=[];
        foreach(array_slice($paths,0,250) as $path){
            $id=basename($path,'.json');if(!preg_match('/^[a-f0-9]{32}$/D',$id))continue;
            try{$r=$this->get($id);$out[]=['id'=>$id,'title'=>$r['title'],'period'=>$r['period'],'revision'=>$r['revision'],'updated_at'=>$r['updated_at']];}catch(\Throwable $e){error_log('CRG history: '.$e->getMessage());}
        }return $out;
    }
    public function change(string $id,int $expected,callable $fn):array {
        $this->ensure();$path=$this->path($id);$lock=fopen($path.'.lock','c');
        if(!$lock)throw new \RuntimeException('Report lock unavailable.');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))throw new \P2K\TeamPoints\ApiException('Report is busy. Reload and retry.',409,'REPORT_BUSY');
            $r=$this->get($id);
            if($r['revision']!==$expected)throw new \P2K\TeamPoints\ApiException('Report changed. Reload before saving.',409,'REPORT_CONFLICT');
            $r=$fn($r);$r['revision']++;$r['updated_at']=gmdate(DATE_ATOM);$this->write($r);return $r;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public static function edit(array $r,array $body):array {
        if(isset($body['title'])){$v=trim((string)$body['title']);if($v===''||strlen($v)>300)throw new \InvalidArgumentException('Invalid report title.');$r['title']=$v;}
        foreach(($body['sections']??[]) as $key=>$v){
            if(!isset($r['sections'][$key])||!is_array($v))throw new \InvalidArgumentException('Invalid section.');
            $s=&$r['sections'][$key];
            if(array_key_exists('title',$v)){$t=trim((string)$v['title']);if($t===''||strlen($t)>300)throw new \InvalidArgumentException('Invalid section title.');$s['title']=$t;}
            if(array_key_exists('note',$v)){if(!is_string($v['note'])||strlen($v['note'])>40000)throw new \InvalidArgumentException('Section note too long.');$s['note']=$v['note'];}
            if(array_key_exists('enabled',$v)){if(!is_bool($v['enabled']))throw new \InvalidArgumentException('Invalid visibility.');$s['enabled']=$v['enabled'];}
            if($key==='recruitment'&&isset($v['selected'])){
                if(!is_array($v['selected'])||count($v['selected'])>200)throw new \InvalidArgumentException('Invalid match selection.');
                $allowed=array_column($s['data']['candidates']??[],'id');$chosen=[];
                foreach($v['selected'] as $id){if(!is_string($id)||!in_array($id,$allowed,true))throw new \InvalidArgumentException('Unknown recruitment match.');$chosen[]=$id;}
                $s['selected']=array_values(array_unique($chosen));
            }unset($s);
        }
        if(isset($body['order'])){
            $order=$body['order'];if(!is_array($order)||count($order)!==count($r['sections'])||array_filter($order,static fn($k)=>!is_string($k))||count(array_unique($order))!==count($order)||array_diff($order,array_keys($r['sections'])))throw new \InvalidArgumentException('Invalid section order.');
            $r['order']=array_values($order);
        }
        return $r;
    }
}
