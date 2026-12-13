<?php
declare(strict_types=1);
namespace P2K\TeamPoints\PersonalRecap;
final class Store {
    public function __construct(private string $root){
        \P2K\Shared\FilesystemCache::ensureProtectedDirectory($root);
    }
    private function path(string $name):string{return $this->root.'/'.$name.'.json';}
    private function read(string $name):?array{$p=$this->path($name);if(!is_file($p))return null;$v=json_decode((string)file_get_contents($p),true,512,JSON_THROW_ON_ERROR);return is_array($v)?$v:null;}
    private function write(string $name,array $v):void{$p=$this->path($name);$tmp=tempnam($this->root,'.pyr-');if($tmp===false)throw new \RuntimeException('Temporary file failed.');try{if(file_put_contents($tmp,json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX)===false||!rename($tmp,$p))throw new \RuntimeException('Checkpoint write failed.');}finally{if(is_file($tmp))unlink($tmp);}}
    private function locked(callable $fn,string $lock='edition',bool $wait=false):mixed{$f=fopen($this->root.'/'.$lock.'.lock','c');if(!$f||!flock($f,LOCK_EX|($wait?0:LOCK_NB))){if($f)fclose($f);throw new \RuntimeException('Another recap operation is in progress.');}try{return $fn();}finally{flock($f,LOCK_UN);fclose($f);}}
    public function get(string $name):?array{$r=$this->read('member-'.Metrics::key($name));return ($r['schema']??null)===Metrics::SCHEMA?$r:null;}
    private function qualifiedComparison(array $s,?array $ref):bool{
        return Comparison::qualified($ref)&&
            (empty($s['excluded'])||($ref['campaign_identity']??null)===$this->comparisonIdentity($s));
    }
    public function decorate(array $r,bool $preview=false,?Metrics $metrics=null):array{$s=$this->status();$ref=$s['completed']===$s['total']&&$s['total']>0?$this->read('comparison'):null;$ref=($this->qualifiedComparison($s,$ref)?$ref:null)??Reference::cached();if($metrics!==null){$r['seniority']=$metrics->seniorityFor((string)$r['member']);$r=$metrics->refreshVariantBreakdown($r);}return Comparison::apply($r,$ref);}
    private function rebuildComparison(array $s):void{$ref=Comparison::reference((function()use($s){foreach($s['members'] as $key){$r=$this->get($key);if(!$r)throw new \RuntimeException('Recap reference incomplete.');yield $r;}})());$ref['campaign_identity']=$this->comparisonIdentity($s);$this->write('comparison',$ref);}
    private function comparisonIdentity(array $s):string{return hash('sha256',json_encode([Comparison::REVISION,$s['members'],$s['done']],JSON_THROW_ON_ERROR));}
    public function repairComparison():array{return $this->locked(function(){
        $s=$this->status();if(!$s['total']||$s['completed']!==$s['total']||$this->qualifiedComparison($s,$this->read('comparison')))return $s;
        $upgrade=Comparison::upgrade($this->read('comparison'));if($upgrade!==null&&empty($s['excluded'])){$this->write('comparison',$upgrade);@unlink($this->path('comparison-upgrade'));return $this->status();}
        $identity=$this->comparisonIdentity($s);$checkpoint=$this->read('comparison-upgrade');
        if(($checkpoint['identity']??null)!==$identity)$checkpoint=['identity'=>$identity,'cursor'=>0,'reference'=>Comparison::reference([])];
        $cursor=(int)$checkpoint['cursor'];$ref=$checkpoint['reference'];
        $batch=Comparison::reference((function()use($s,$cursor){foreach(array_slice($s['members'],$cursor,100) as $key){$r=$this->get($key);if(!$r)throw new \RuntimeException('Saved recap reference incomplete; no checkpoint advanced.');yield $r;}})());
        $ref['members']+=$batch['members'];foreach($batch['axes'] as $k=>$values)$ref['axes'][$k]=array_merge($ref['axes'][$k]??[],$values);
        $cursor=min($s['total'],$cursor+100);
        if($cursor===$s['total']){foreach($ref['axes'] as &$values)sort($values,SORT_NUMERIC);unset($values);$ref['source']='completed-campaign';$ref['observed_at']=gmdate(DATE_ATOM);$ref['campaign_identity']=$identity;$this->write('comparison',$ref);@unlink($this->path('comparison-upgrade'));}
        else $this->write('comparison-upgrade',['identity'=>$identity,'cursor'=>$cursor,'reference'=>$ref]);return $this->status();
    });}
    public function status():array{$s=$this->read('campaign')??['members'=>[],'done'=>[],'errors'=>[],'published'=>false];if(($s['schema']??null)!==Metrics::SCHEMA){$s['schema']=Metrics::SCHEMA;$s['done']=[];$s['errors']=[];$s['published']=false;}$s['excluded']=$s['excluded']??[];$s['excluded_count']=count($s['excluded']);$s['total']=count($s['members']);$s['completed']=count($s['done']);$s['failed']=count($s['errors']);$s['remaining']=$s['total']-$s['completed']-$s['failed'];$s['comparison_pending']=$s['total']>0&&$s['completed']===$s['total']&&!$this->qualifiedComparison($s,$this->read('comparison'));$s['comparison_cursor']=0;if($s['comparison_pending']){$p=$this->read('comparison-upgrade');if(($p['identity']??null)===$this->comparisonIdentity($s))$s['comparison_cursor']=(int)$p['cursor'];}return $s;}
    public function start(array $members,bool $onlyIfEmpty=false):array{return $this->locked(function()use($members,$onlyIfEmpty){$s=$this->status();if($onlyIfEmpty&&$s['total']>0&&($this->read('campaign')['schema']??null)===Metrics::SCHEMA)return $s;if(gmdate('Y-m-d')<Metrics::EXCLUSIVE)throw new \RuntimeException('The UTC cutoff has not passed. Preview is available; generation opens on 11 December UTC.');if($s['published'])throw new \RuntimeException('Unpublish before replacing the campaign.');$s=['schema'=>Metrics::SCHEMA,'members'=>array_values(array_unique(array_map(fn($m)=>Metrics::key($m['username_key']),$members))),'done'=>[],'errors'=>[],'published'=>false,'created_at'=>gmdate(DATE_ATOM)];$this->write('campaign',$s);return $this->status();});}
    public function step(Metrics $metrics,?string $name=null,bool $onlyIfMissing=false):array{return $this->locked(function()use($metrics,$name,$onlyIfMissing){if(gmdate('Y-m-d')<Metrics::EXCLUSIVE)throw new \RuntimeException('The UTC cutoff has not passed.');$s=$this->status();if($s['published'])throw new \RuntimeException('Unpublish before generation.');$pending=array_diff($s['members'],array_keys($s['done']),array_keys($s['errors']));$key=$name!==null?Metrics::key($name):(reset($pending)?:null);if($key===null)return $s;if($name!==null&&!in_array($key,$s['members'],true))throw new \InvalidArgumentException('Member not in campaign.');if($onlyIfMissing&&(isset($s['done'][$key])||isset($s['errors'][$key])))return $s;try{$data=$metrics->compute($key);$this->write('member-'.$key,$data);$s['done'][$key]=gmdate(DATE_ATOM);unset($s['errors'][$key]);}catch(\Throwable $e){error_log('PYR '.$key.': '.$e->getMessage());unset($s['done'][$key]);$s['errors'][$key]='Generation failed; retry after checking source availability.';}$s['last']=$key;if(count($s['done'])===count($s['members'])&&count($s['members'])>0)$this->rebuildComparison($s);$this->write('campaign',$s);return $this->status();});}
    /** Remove only failed entries positively confirmed absent from the current
     * roster. The campaign, successful datasets and audit history are retained. */
    public function excludeDeparted(Metrics $metrics):array{return $this->locked(function()use($metrics){
        $s=$this->status();if($s['published'])throw new \InvalidArgumentException('Cannot change a published campaign.');
        $failed=array_values(array_diff(array_intersect($s['members'],array_keys($s['errors'])),array_keys($s['done'])));
        $departed=$metrics->confirmedDepartures($failed);if(!$departed)return $s;
        foreach($departed as $key){
            $s['excluded'][$key]=['reason'=>'confirmed-departure','excluded_at'=>gmdate(DATE_ATOM),'previous_error'=>$s['errors'][$key]];
            unset($s['errors'][$key]);
        }
        $s['members']=array_values(array_diff($s['members'],$departed));
        // A single atomic campaign write; any old reference/checkpoint is
        // rejected by the new campaign identity, even after interruption.
        $this->write('campaign',$s);return $this->status();
    });}
    public function retry():array{return $this->locked(function(){$s=$this->status();$s['errors']=[];$this->write('campaign',$s);return $this->status();});}
    public function publication(bool $on):array{return $this->locked(function()use($on){$s=$this->status();if($on&&($s['total']===0||$s['completed']!==$s['total']||gmdate('Y-m-d')<Metrics::EXCLUSIVE))throw new \RuntimeException('Generate all campaign members after the cutoff before publication.');if($on){if(!empty($s['excluded'])){if(!$this->qualifiedComparison($s,$this->read('comparison')))throw new \InvalidArgumentException('Complete the active-member comparison update before publication.');}else $this->rebuildComparison($s);}$s['published']=$on;$this->write('campaign',$s);return $this->status();});}
    /** Published recaps are shareable by default; an owner may opt out without
     * modifying the frozen campaign, dataset, comparison, or access history. */
    public function isPublic(string $name):bool{return !is_file($this->path('private-'.Metrics::key($name)));}
    public function setPublic(string $name,bool $enabled):void{
        $key=Metrics::key($name);
        $this->locked(function()use($key,$enabled){
            $s=$this->status();if(!$s['published']||!isset($s['done'][$key])||!$this->get($key))throw new \InvalidArgumentException('Recap not published.');
            $path=$this->path('private-'.$key);
            if($enabled){if(is_file($path)&&!unlink($path))throw new \RuntimeException('Sharing update failed.');}
            else $this->write('private-'.$key,['disabled_at'=>gmdate(DATE_ATOM)]);
        },'sharing-'.$key,true);
    }
    public function publishedRecap(string $name,bool $owner):?array{
        $key=Metrics::key($name);$s=$this->status();
        if(!$s['published']||$s['comparison_pending']||!isset($s['done'][$key])||(!$owner&&!$this->isPublic($key)))return null;
        return $this->get($key);
    }
    /** Upgrade counters without guessing the identity of historical visitors.
     * Before PYR10 the endpoint was owner-only; PYR10 combined signed-in visits.
     * Keep the aggregate counters for readers from older releases and rollback. */
    private static function classifyViews(array $r):array{
        $total=(int)($r['views']??0);$anonymous=(int)($r['anonymous']??0);
        $ownerOnly=!array_key_exists('authenticated',$r)&&!array_key_exists('anonymous',$r)&&!array_key_exists('owner',$r)&&!array_key_exists('other_authenticated',$r);
        $owner=(int)($r['owner']??($ownerOnly?$total:0));
        $other=(int)($r['other_authenticated']??0);
        $historical=$total-$anonymous-$owner-$other;
        if(min($total,$anonymous,$owner,$other,$historical)<0)throw new \RuntimeException('Inconsistent recap access counters.');
        $r['views']=$total;$r['anonymous']=$anonymous;$r['owner']=$owner;
        $r['other_authenticated']=$other;$r['historical_signed_in']=$historical;
        $r['authenticated']=$total-$anonymous;
        return $r;
    }
    /** Count a successful access against the recap owner, not the visitor. */
    public function record(string $member,?string $viewer=null):void{
        $key=Metrics::key($member);
        $category=$viewer===''?'anonymous':($viewer===null||hash_equals($key,Metrics::key($viewer))?'owner':'other_authenticated');
        $this->locked(function()use($key,$category){
            $s=$this->read('views')??[];$r=self::classifyViews($s[$key]??['views'=>0,'first'=>gmdate(DATE_ATOM)]);
            $r['views']++;$r[$category]++;
            if($category!=='anonymous')$r['authenticated']++;
            $r['last']=gmdate(DATE_ATOM);
            $s[$key]=$r;$this->write('views',$s);
        },'views',true);
    }
    public function views():array{
        return array_map([self::class,'classifyViews'],$this->read('views')??[]);
    }
}
