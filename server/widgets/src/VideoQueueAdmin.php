<?php
declare(strict_types=1);
namespace P2K\Widgets;

final class VideoQueueAdmin {
    public const WIDGETS=['club-progress','trophy-spotlight','hall-of-fame','competition'];
    public const ACTIVE=['queued','dispatching','running','collecting'];
    public function __construct(private string $root) {}
    public function installed(): bool {
        return is_dir($this->root.'/jobs') && is_file($this->root.'/vwe-queue.py') && is_readable($this->root.'/token');
    }
    public function head(): ?string {
        $p=$this->root.'/trusted-head';
        $s=is_file($p)?trim((string)@file_get_contents($p)):'';
        return preg_match('/^[a-f0-9]{40}$/D',$s)?$s:null;
    }
    public static function validId(string $id): bool {return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,95}$/D',$id);}
    private function read(string $path): array {
        if(!is_file($path)||is_link($path)||filesize($path)>2000000)throw new \RuntimeException('Queue record unavailable.');
        $data=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data))throw new \RuntimeException('Invalid queue record.');
        return $data;
    }
    public function jobs(): array {
        $jobs=[];
        foreach(glob($this->root.'/jobs/*.json')?:[] as $p){
            $id=basename($p,'.json');
            if(!self::validId($id))continue;
            $j=$this->read($p);
            if(($j['request_id']??null)!==$id)throw new \RuntimeException('Queue identity mismatch.');
            $jobs[]=$j;
        }
        usort($jobs,static fn($a,$b)=>($b['created_at']??0)<=>($a['created_at']??0));
        return $jobs;
    }
    public function pump(): ?array {
        try {$x=$this->read($this->root.'/pump.json');return ['at'=>(int)($x['at']??0),'exit'=>(int)($x['exit']??1)];}
        catch(\Throwable){return null;}
    }
    public function status(): array {
        $jobs=$this->jobs();$active=0;$latest=[];
        foreach($jobs as $j){
            if(in_array($j['status']??'',self::ACTIVE,true))$active++;
            foreach($j['staged']??[] as $w=>$v){
                if(!in_array($w,self::WIDGETS,true)||isset($latest[$w]))continue;
                $latest[$w]=['request_id'=>$j['request_id'],'bytes'=>$v['bytes']??0,'sha256'=>$v['sha256']??'',
                  'renderer_seconds'=>$j['report']['results'][$w]['renderer_seconds']??null,
                  'generated_at'=>$j['report']['finished_at_utc']??null];
            }
        }
        $rows=[];
        foreach(array_slice($jobs,0,50) as $j){
            $staged=[];foreach($j['staged']??[] as $w=>$v)if(in_array($w,self::WIDGETS,true))$staged[$w]=['bytes'=>$v['bytes']??0,'sha256'=>$v['sha256']??''];
            $rows[]=['request_id'=>$j['request_id'],'widgets'=>$j['widgets']??[],'status'=>$j['status']??'unknown',
                'run_id'=>$j['run_id']??null,'remote_status'=>$j['remote_status']??null,'created_at'=>$j['created_at']??0,
                'updated_at'=>$j['updated_at']??0,'next_at'=>$j['next_at']??0,'attempt'=>$j['attempt']??1,
                'retry_of'=>$j['retry_of']??null,'errors'=>$j['errors']??0,'last_error'=>$j['last_error']??null,
                'widget_errors'=>$j['widget_errors']??[],'report_received'=>isset($j['report']),'staged'=>$staged];
        }
        return ['installed'=>$this->installed(),'head'=>$this->head(),'pump'=>$this->pump(),'active'=>$active,
            'total'=>count($jobs),'jobs'=>$rows,'latest'=>$latest];
    }
    public function enqueue(array $ws,?string $retry=null): array {
        if(!$this->installed()||!($head=$this->head()))throw new \RuntimeException('Private VWE queue or trusted source revision not configured.');
        $lock=fopen($this->root.'/queue.lock','c');
        if(!$lock)throw new \RuntimeException('Queue lock unavailable.');
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new \RuntimeException('Queue busy; retry shortly.');}
        try{
            $jobs=$this->jobs();$attempt=1;
            if($retry!==null){
                if(!self::validId($retry))throw new \InvalidArgumentException('Invalid request ID.');
                $old=null;
                foreach($jobs as $j){
                    if($j['request_id']===$retry)$old=$j;
                    if(($j['retry_of']??null)===$retry)throw new \InvalidArgumentException('Retry already created.');
                }
                if(!$old||!in_array($old['status'],['failed','partial_failure'],true)||($old['attempt']??1)>=3)
                    throw new \InvalidArgumentException('Request is not eligible for retry.');
                $ws=array_values(array_diff($old['widgets'],array_keys($old['staged']??[])));
                $attempt=(int)$old['attempt']+1;
            }
            if(!$ws||!array_is_list($ws)||count($ws)>4||count(array_unique($ws,SORT_REGULAR))!==count($ws))
                throw new \InvalidArgumentException('Select one or more distinct widgets.');
            foreach($ws as $w)if(!is_string($w)||!in_array($w,self::WIDGETS,true))throw new \InvalidArgumentException('Unknown widget.');
            $active=0;
            foreach($jobs as $j)if(in_array($j['status']??'',self::ACTIVE,true)){
                $active++;
                if(array_intersect($ws,$j['widgets']??[]))throw new \InvalidArgumentException('Selected widget already has a pending request.');
            }
            if($active>=4)throw new \InvalidArgumentException('Queue is full.');
            $id=bin2hex(random_bytes(16));$now=microtime(true);
            $j=['schema'=>1,'request_id'=>$id,'widgets'=>$ws,'source_head'=>$head,'status'=>'queued','run_id'=>null,
               'run_attempt'=>null,'created_at'=>$now,'updated_at'=>$now,'next_at'=>0,'errors'=>0,
               'staged'=>(object)[],'widget_errors'=>(object)[],'attempt'=>$attempt,'retry_of'=>$retry];
            $tmp=tempnam($this->root.'/jobs','.tmp-');
            if($tmp===false)throw new \RuntimeException('Queue staging unavailable.');
            try{
                $data=json_encode($j,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
                chmod($tmp,0600);
                if(file_put_contents($tmp,$data,LOCK_EX)!==strlen($data)||!rename($tmp,$this->root.'/jobs/'.$id.'.json'))
                    throw new \RuntimeException('Unable to persist generation request.');
            }finally{if(is_file($tmp))@unlink($tmp);}
            return ['request_id'=>$id,'status'=>'queued'];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function preview(string $id,string $w): string {
        if(!self::validId($id)||!in_array($w,self::WIDGETS,true))throw new \InvalidArgumentException('Invalid video reference.');
        $j=$this->read($this->root.'/jobs/'.$id.'.json');
        $entry=$j['staged'][$w]??null;
        $path=$this->root.'/staged/'.$id.'/'.$w.'/'.$w.'.mp4';
        if(($j['request_id']??null)!==$id||!is_array($entry)||!is_file($path)||is_link($path)
            ||filesize($path)>2000000||filesize($path)!==($entry['bytes']??null))
            throw new \InvalidArgumentException('Qualified staged video unavailable.');
        $b=(string)file_get_contents($path);
        if(!hash_equals((string)($entry['sha256']??''),hash('sha256',$b)))throw new \RuntimeException('Staged checksum mismatch.');
        return $b;
    }
}
