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
    private function locked(callable $fn):mixed{$f=fopen($this->root.'/edition.lock','c');if(!$f||!flock($f,LOCK_EX|LOCK_NB)){if($f)fclose($f);throw new \RuntimeException('Another recap operation is in progress.');}try{return $fn();}finally{flock($f,LOCK_UN);fclose($f);}}
    public function get(string $name):?array{return $this->read('member-'.Metrics::key($name));}
    public function status():array{$s=$this->read('campaign')??['members'=>[],'done'=>[],'errors'=>[],'published'=>false];$s['total']=count($s['members']);$s['completed']=count($s['done']);$s['failed']=count($s['errors']);$s['remaining']=$s['total']-$s['completed']-$s['failed'];return $s;}
    public function start(array $members):array{return $this->locked(function()use($members){$s=$this->status();if($s['published'])throw new \RuntimeException('Unpublish before replacing the campaign.');$s=['members'=>array_values(array_unique(array_map(fn($m)=>Metrics::key($m['username_key']),$members))),'done'=>[],'errors'=>[],'published'=>false,'created_at'=>gmdate(DATE_ATOM)];$this->write('campaign',$s);return $this->status();});}
    public function step(Metrics $metrics,?string $name=null):array{return $this->locked(function()use($metrics,$name){$s=$this->status();if($s['published'])throw new \RuntimeException('Unpublish before generation.');$pending=array_diff($s['members'],array_keys($s['done']),array_keys($s['errors']));$key=$name!==null?Metrics::key($name):(reset($pending)?:null);if($key===null)return $s;if($name!==null&&!in_array($key,$s['members'],true))throw new \InvalidArgumentException('Member not in campaign.');try{$data=$metrics->compute($key);$this->write('member-'.$key,$data);$s['done'][$key]=gmdate(DATE_ATOM);unset($s['errors'][$key]);}catch(\Throwable $e){error_log('PYR '.$key.': '.$e->getMessage());unset($s['done'][$key]);$s['errors'][$key]='Generation failed; retry after checking source availability.';}$s['last']=$key;$this->write('campaign',$s);return $this->status();});}
    public function retry():array{return $this->locked(function(){$s=$this->status();$s['errors']=[];$this->write('campaign',$s);return $this->status();});}
    public function publication(bool $on):array{return $this->locked(function()use($on){$s=$this->status();if($on&&($s['total']===0||$s['completed']!==$s['total']||gmdate('Y-m-d')<Metrics::EXCLUSIVE))throw new \RuntimeException('Generate all campaign members after the cutoff before publication.');$s['published']=$on;$this->write('campaign',$s);return $this->status();});}
    public function record(string $viewer):void{$key=Metrics::key($viewer);$this->locked(function()use($key){$s=$this->read('views')??[];$r=$s[$key]??['views'=>0,'first'=>gmdate(DATE_ATOM)];$r['views']++;$r['last']=gmdate(DATE_ATOM);$s[$key]=$r;$this->write('views',$s);});}
    public function views():array{return $this->read('views')??[];}
}
