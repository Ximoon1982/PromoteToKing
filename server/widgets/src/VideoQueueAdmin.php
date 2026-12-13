<?php
declare(strict_types=1);
namespace P2K\Widgets;

final class VideoQueueAdmin {
    public const WIDGETS=['club-progress','trophy-spotlight','hall-of-fame','competition'];
    public const ACTIVE=['queued','dispatching','running','collecting'];
    public function __construct(private string $root,private ?string $releaseMarker=null) {}
    private function renderer(): ?array {
        if($this->releaseMarker===null)return null;
        try{
            $m=$this->read($this->releaseMarker);
            $head=$m['renderer_head']??'';
            if(($m['schema']??null)!==1||!is_string($head)||!preg_match('/^[a-f0-9]{40}$/D',$head)
                ||($m['dispatch_ref']??null)!=='vwe-render/'.$head)return null;
            return $m;
        }catch(\Throwable){return null;}
    }
    public function installed(): bool {
        return is_dir($this->root.'/jobs') && is_readable($this->root.'/token') && ($this->releaseMarker===null?is_file($this->root.'/vwe-queue.py'):($this->renderer()!==null&&is_file($this->root.'/launcher.json')&&is_file($this->root.'/vwe-release-launcher.py')));
    }
    public function head(): ?string {
        if($this->releaseMarker!==null)return $this->renderer()['renderer_head']??null;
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
            try{$j=$this->read($p);}catch(\Throwable $e){clearstatcache(true,$p);if(!file_exists($p)&&!is_link($p))continue;throw $e;}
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
    public const SCHEDULE_DEFAULTS=[
        'club-progress'=>['mode'=>'observe','check_minutes'=>360,'min_minutes'=>360,'max_minutes'=>0],
        'trophy-spotlight'=>['mode'=>'observe','check_minutes'=>60,'min_minutes'=>60,'max_minutes'=>0],
        'hall-of-fame'=>['mode'=>'observe','check_minutes'=>15,'min_minutes'=>15,'max_minutes'=>0],
        'competition'=>['mode'=>'observe','check_minutes'=>5,'min_minutes'=>15,'max_minutes'=>30],
    ];
    private function schedulerInstalled(): bool {
        $dir=$this->releaseMarker!==null?dirname($this->releaseMarker):$this->root;
        return $this->installed() && is_file($dir.'/vwe-schedule.py') && is_file($dir.'/vwe-sources.py');
    }
    private static function schedulePolicy(string $widget,array $p): array {
        if(!in_array($widget,self::WIDGETS,true)||count($p)!==4||
            !in_array($p['mode']??null,['off','observe','enabled'],true))
            throw new \InvalidArgumentException('Invalid scheduling policy.');
        foreach(['check_minutes','min_minutes'] as $k){
            if(!is_int($p[$k]??null)||$p[$k]<5||$p[$k]>1440)
                throw new \InvalidArgumentException('Intervals must be whole minutes between 5 and 1440.');
        }
        $max=$p['max_minutes']??null;
        if(!is_int($max)||($max!==0&&($max<$p['min_minutes']||$max>1440))||($widget==='competition'&&$max===0))
            throw new \InvalidArgumentException('Maximum refresh must be zero or at least the minimum interval; Competition requires a maximum.');
        return ['mode'=>$p['mode'],'check_minutes'=>$p['check_minutes'],'min_minutes'=>$p['min_minutes'],'max_minutes'=>$max];
    }
    private function scheduleConfig(): array {
        $path=$this->root.'/schedule-config.json';
        if(!file_exists($path))return self::SCHEDULE_DEFAULTS;
        $data=$this->read($path);
        if(($data['schema']??null)!==1||!is_array($data['widgets']??null)||count($data['widgets'])!==4)
            throw new \RuntimeException('Invalid scheduling configuration.');
        $result=[];
        foreach(self::WIDGETS as $w){
            if(!is_array($data['widgets'][$w]??null))throw new \RuntimeException('Missing scheduling policy.');
            $result[$w]=self::schedulePolicy($w,$data['widgets'][$w]);
        }
        return $result;
    }
    private function publicationConfig(): array {
        $path=$this->root.'/publication-config.json';
        if(!file_exists($path))return array_fill_keys(self::WIDGETS,false);
        $d=$this->read($path);
        if(($d['schema']??null)!==1||!is_array($d['widgets']??null)||count($d['widgets'])!==4)
            throw new \RuntimeException('Invalid publication configuration.');
        $out=[];
        foreach(self::WIDGETS as $w){
            if(!is_bool($d['widgets'][$w]??null))throw new \RuntimeException('Invalid publication policy.');
            $out[$w]=$d['widgets'][$w];
        }
        return $out;
    }
    public function setPublication(string $w,bool $enabled): array {
        if(!$this->schedulerInstalled()||!in_array($w,self::WIDGETS,true))throw new \InvalidArgumentException('Invalid publication widget.');
        $lock=fopen($this->root.'/schedule.lock','c');
        if(!$lock)throw new \RuntimeException('Scheduling lock unavailable.');
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new \RuntimeException('Scheduling check running; retry shortly.');}
        try{
            $cfg=$this->publicationConfig();$cfg[$w]=$enabled;
            $tmp=tempnam($this->root,'.publication-');
            if($tmp===false)throw new \RuntimeException('Publication configuration staging unavailable.');
            try{
                $data=json_encode(['schema'=>1,'widgets'=>$cfg],JSON_THROW_ON_ERROR)."\n";
                chmod($tmp,0600);
                if(file_put_contents($tmp,$data,LOCK_EX)!==strlen($data)||!rename($tmp,$this->root.'/publication-config.json'))
                    throw new \RuntimeException('Unable to persist publication policy.');
            }finally{if(is_file($tmp))@unlink($tmp);}
            return ['widget'=>$w,'enabled'=>$enabled];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function scheduleStatus(): array {
        if(!$this->schedulerInstalled())return ['installed'=>false,'policies'=>self::SCHEDULE_DEFAULTS,'widgets'=>[]];
        try{
            $config=$this->scheduleConfig();
            $s=file_exists($this->root.'/schedule-state.json')?$this->read($this->root.'/schedule-state.json'):[];
            if($s&&($s['schema']??null)!==1)throw new \RuntimeException('Invalid scheduling state.');
            $widgets=[];
            foreach(self::WIDGETS as $w){
                $row=$s['widgets'][$w]??[];
                if(!is_array($row))throw new \RuntimeException('Invalid widget scheduling state.');
                $widgets[$w]=array_intersect_key($row,array_flip(['last_check','next_check','decision','change','confidence','note','last_attempt','last_success','last_request','last_error','verification','blocked_request','publication','recovery','recovery_parent']));
            }
            return ['installed'=>true,'policies'=>$config,'publication_policies'=>$this->publicationConfig(),'widgets'=>$widgets,'at'=>$s['at']??null,
                'activity'=>$s['activity']??null,'last_activity'=>$s['last_activity']??null];
        }catch(\Throwable $e){
            // A scheduling state problem must not block manual generation.
            error_log('VWE schedule: '.$e->getMessage());
            return ['installed'=>true,'policies'=>[],'widgets'=>[],'error'=>'Scheduling state unavailable; inspect the private worker configuration.'];
        }
    }
    /** Request a worker recheck without bypassing the reconciliation interval,
     * cooldown, or identity checks. No GitHub network call in the web process. */
    public function requestRecovery(string $widget,string $id): array {
        if(!$this->schedulerInstalled()||!in_array($widget,self::WIDGETS,true)||!self::validId($id))throw new \InvalidArgumentException('Invalid recovery request.');
        $lock=fopen($this->root.'/schedule.lock','c');
        if(!$lock)throw new \RuntimeException('Scheduling lock unavailable.');
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new \RuntimeException('Scheduling check running; retry shortly.');}
        try{
            $s=$this->read($this->root.'/schedule-state.json');
            if(($s['widgets'][$widget]['blocked_request']??null)!==$id)throw new \InvalidArgumentException('Blocked request changed; refresh status.');
            if(($s['widgets'][$widget]['recovery']['state']??null)==='manual-review')throw new \InvalidArgumentException('Original identity needs private operator review.');
            $s['widgets'][$widget]['next_check']=0;
            $s['widgets'][$widget]['recovery_requested']=true;
            $tmp=tempnam($this->root,'.recovery-');if($tmp===false)throw new \RuntimeException('Recovery staging unavailable.');
            try{$data=json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";chmod($tmp,0600);
                if(file_put_contents($tmp,$data,LOCK_EX)!==strlen($data)||!rename($tmp,$this->root.'/schedule-state.json'))throw new \RuntimeException('Unable to request recovery.');
            }finally{if(is_file($tmp))@unlink($tmp);}
            return ['request_id'=>$id,'status'=>'recheck-requested'];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public static function publicationHealth(array $schedule,array $published,int $now): array {
        $rows=[];$overall='healthy';
        if(empty($schedule['installed'])||!empty($schedule['error']))return ['state'=>'warning','detail'=>'Video scheduling status unavailable.','widgets'=>[]];
        foreach(self::WIDGETS as $w){
            $p=$schedule['policies'][$w]??[];$r=$schedule['widgets'][$w]??[];
            $enabled=($p['mode']??'off')==='enabled'&&($schedule['publication_policies'][$w]??false);
            $stamp=strtotime((string)($published[$w]['published_at']??''));$age=$stamp===false?null:max(0,$now-$stamp);
            $state='healthy';$detail='No publication intervention required.';
            if(!$enabled){$state='disabled';$detail='Scheduled automatic publication is off.';}
            elseif(!empty($r['blocked_request'])){$state='critical';$detail='Uncertain dispatch · '.($r['recovery']['state']??'review pending');}
            elseif($age===null){$state='warning';$detail='No qualified published video.';}
            elseif(($p['max_minutes']??0)>0&&$age>60*($p['max_minutes']+($p['check_minutes']??5)+5)){
                $state=$age>120*$p['max_minutes']?'critical':'warning';$detail='Publication overdue · '.(int)floor($age/60).' min old.';
            }elseif(($r['decision']??'')==='source-error'||($r['publication']['status']??'')==='rejected'){
                $state='warning';$detail='Source or qualification needs attention.';
            }elseif(!empty($r['next_check'])&&$now>(float)$r['next_check']+max(300,60*($p['check_minutes']??5))){
                $state='warning';$detail='Scheduled source check overdue.';
            }
            $rows[$w]=['state'=>$state,'detail'=>$detail,'age_seconds'=>$age];
            if($state==='critical')$overall='critical';elseif($state==='warning'&&$overall==='healthy')$overall='warning';
        }
        $attention=array_keys(array_filter($rows,static fn($r)=>in_array($r['state'],['warning','critical'],true)));
        return ['state'=>$overall,'detail'=>$attention?implode(', ',$attention).' needs attention.':'Enabled video publications healthy.','widgets'=>$rows];
    }
    public function setSchedule(string $widget,array $p): array {
        if(!$this->schedulerInstalled())throw new \RuntimeException('Scheduling worker not installed.');
        $p=self::schedulePolicy($widget,$p);
        $lock=fopen($this->root.'/schedule.lock','c');
        if(!$lock)throw new \RuntimeException('Scheduling lock unavailable.');
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new \RuntimeException('Scheduling check running; retry shortly.');}
        try{
            $cfg=$this->scheduleConfig();
            $cfg[$widget]=$p;
            $tmp=tempnam($this->root,'.schedule-');
            if($tmp===false)throw new \RuntimeException('Scheduling configuration staging unavailable.');
            try{
                $data=json_encode(['schema'=>1,'widgets'=>$cfg],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
                chmod($tmp,0600);
                if(file_put_contents($tmp,$data,LOCK_EX)!==strlen($data)||!rename($tmp,$this->root.'/schedule-config.json'))
                    throw new \RuntimeException('Unable to persist scheduling policy.');
            }finally{if(is_file($tmp))@unlink($tmp);}
            return ['widget'=>$widget,'policy'=>$p];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function hasPreview(array $j,string $w): bool {
        $id=$j['request_id']??'';
        if(!is_string($id)||!self::validId($id)||!in_array($w,self::WIDGETS,true))return false;
        $entry=$j['staged'][$w]??null;
        $dir=$this->root.'/staged/'.$id.'/'.$w;$p=$dir.'/'.$w.'.mp4';
        clearstatcache(true,$p);
        return is_array($entry)&&!is_link($this->root.'/staged')&&!is_link(dirname($dir))&&!is_link($dir)&&!is_link($p)&&is_file($p)&&filesize($p)===($entry['bytes']??null);
    }
    private function retentionStatus(): array {
        $policy=['latest_per_widget'=>3,'stage_hours'=>24,'history_days'=>90,'github_artifact_days'=>7];
        try{
            $p=$this->root.'/retention-state.json';
            if(!is_file($p))return ['policy'=>$policy,'status'=>'pending'];
            $s=$this->read($p);
            if(($s['schema']??null)!==1)throw new \RuntimeException('Invalid retention status.');
            return ['policy'=>$policy]+array_intersect_key($s,array_flip(['status','started_at','last_completed','next_at','measured_at','storage','removed_stage_groups','removed_history','reclaimed_bytes','before','warnings','error','previous_completed']));
        }catch(\Throwable $e){
            return ['policy'=>$policy,'status'=>'unavailable','error'=>'Storage maintenance status unavailable.'];
        }
    }
    public function status(): array {
        $jobs=$this->jobs();$active=0;$latest=[];
        foreach($jobs as $j){
            if(in_array($j['status']??'',self::ACTIVE,true))$active++;
            foreach($j['staged']??[] as $w=>$v){
                if(!in_array($w,self::WIDGETS,true)||isset($latest[$w])||!$this->hasPreview($j,$w))continue;
                $latest[$w]=['request_id'=>$j['request_id'],'bytes'=>$v['bytes']??0,'sha256'=>$v['sha256']??'',
                  'renderer_seconds'=>$j['report']['results'][$w]['renderer_seconds']??null,
                  'generated_at'=>$j['report']['finished_at_utc']??null];
            }
        }
        $rows=[];
        foreach(array_slice($jobs,0,50) as $j){
            $staged=[];foreach($j['staged']??[] as $w=>$v)if(in_array($w,self::WIDGETS,true))$staged[$w]=['bytes'=>$v['bytes']??0,'sha256'=>$v['sha256']??'','preview_available'=>$this->hasPreview($j,$w)];
            $rows[]=['request_id'=>$j['request_id'],'widgets'=>$j['widgets']??[],'status'=>$j['status']??'unknown',
                'run_id'=>$j['run_id']??null,'remote_status'=>$j['remote_status']??null,'created_at'=>$j['created_at']??0,
                'updated_at'=>$j['updated_at']??0,'next_at'=>$j['next_at']??0,'attempt'=>$j['attempt']??1,
                'retry_of'=>$j['retry_of']??null,'errors'=>$j['errors']??0,'last_error'=>$j['last_error']??null,'dispatch_recovery'=>$j['dispatch_recovery']??null,
                'widget_errors'=>$j['widget_errors']??[],'report_received'=>isset($j['report']),'staged'=>$staged,
                'origin'=>isset($j['schedule'])?'scheduled':'manual','schedule_reasons'=>array_map(static fn($v)=>$v['reason']??'',is_array($j['schedule']??null)?$j['schedule']:[])];
        }
        return ['installed'=>$this->installed(),'head'=>$this->head(),'pump'=>$this->pump(),'active'=>$active,
            'total'=>count($jobs),'jobs'=>$rows,'latest'=>$latest,'schedule'=>$this->scheduleStatus(),'retention'=>$this->retentionStatus()];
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
                if(!$old||!in_array($old['status'],['failed','partial_failure'],true)||($old['attempt']??1)>=3||($old['dispatch_recovery']['state']??null)==='absent-confirmed')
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
            if($this->releaseMarker!==null)$j['dispatch_ref']='vwe-render/'.$head;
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
        $record=$this->root.'/jobs/'.$id.'.json';
        if(!is_file($record))throw new \InvalidArgumentException('Generation history expired or unavailable.');
        $j=$this->read($record);
        if(!$this->hasPreview($j,$w))throw new \InvalidArgumentException('Staged preview expired or unavailable.');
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
