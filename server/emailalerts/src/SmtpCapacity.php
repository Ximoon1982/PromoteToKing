<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use RuntimeException;

/** Shared persistent rolling-hour reservation budget, provider policy and
 * redacted outcomes. Additive migration; G1/G2 continue to read the old columns. */
final class SmtpCapacity
{
    public const MAX_CAPACITY=400;
    public const MAX_BATCH=7;
    private $lock=null;
    private bool $reserved=false;
    private int $attemptId=0;
    private float $started=0.0;
    public function __construct(private PDO $db,private string $privateRoot)
    {
        if((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('pra_smtp_capacity','pra_smtp_attempts','pra_smtp_policy','pra_smtp_policy_events')")->fetchColumn()===4&&in_array('outcome',array_column($db->query('PRAGMA table_info(pra_smtp_attempts)')->fetchAll(PDO::FETCH_ASSOC),'name'),true))return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_smtp_capacity(id INTEGER PRIMARY KEY CHECK(id=1),paused_until INTEGER NOT NULL DEFAULT 0);
                INSERT OR IGNORE INTO pra_smtp_capacity(id) VALUES(1);
                CREATE TABLE IF NOT EXISTS pra_smtp_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT NOT NULL CHECK(kind IN ('verification','recruitment')),attempted INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS pra_smtp_attempt_age ON pra_smtp_attempts(attempted);
                CREATE TABLE IF NOT EXISTS pra_smtp_policy(id INTEGER PRIMARY KEY CHECK(id=1),mailbox TEXT NOT NULL DEFAULT '',created_day TEXT NOT NULL DEFAULT '',ceiling INTEGER NOT NULL DEFAULT 400,penalty INTEGER NOT NULL DEFAULT 0,penalty_at INTEGER NOT NULL DEFAULT 0,observed_limit INTEGER NOT NULL DEFAULT 0,observed_fast INTEGER NOT NULL DEFAULT 0);
                INSERT OR IGNORE INTO pra_smtp_policy(id) VALUES(1);
                CREATE TABLE IF NOT EXISTS pra_smtp_policy_events(id INTEGER PRIMARY KEY AUTOINCREMENT,at INTEGER NOT NULL,kind TEXT NOT NULL,capacity INTEGER NOT NULL,actor TEXT NOT NULL DEFAULT '');
                CREATE INDEX IF NOT EXISTS pra_smtp_policy_event_age ON pra_smtp_policy_events(at)");
            $cols=array_column($this->db->query('PRAGMA table_info(pra_smtp_attempts)')->fetchAll(PDO::FETCH_ASSOC),'name');
            foreach(['message_kind'=>"TEXT NOT NULL DEFAULT ''",'outcome'=>"TEXT NOT NULL DEFAULT 'legacy_unknown'",'finished'=>'INTEGER NOT NULL DEFAULT 0','duration_ms'=>'INTEGER NOT NULL DEFAULT 0'] as $name=>$spec)if(!in_array($name,$cols,true))$this->db->exec("ALTER TABLE pra_smtp_attempts ADD COLUMN $name $spec");
            $this->db->exec("CREATE INDEX IF NOT EXISTS pra_smtp_attempt_finished ON pra_smtp_attempts(finished)");
        });
    }
    private function write(callable $fn):mixed
    {
        $old=umask(0077);
        try{$this->db->exec('BEGIN IMMEDIATE');try{$v=$fn();$this->db->exec('COMMIT');return $v;}catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}}finally{umask($old);}
    }
    private static function mailbox(array $cfg):string
    {return hash('sha256',strtolower($cfg['host'])."\0".strtolower($cfg['username'])."\0".strtolower($cfg['from']));}
    private function policy():array
    {return $this->db->query('SELECT * FROM pra_smtp_policy WHERE id=1')->fetch(PDO::FETCH_ASSOC);}
    /** Date-only input: assume the latest possible creation time (end of day
     * UTC), then add 48 hours beyond the documented threshold. */
    public static function tiers(string $day,int $now):array
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$day,new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d')!==$day||$d->getTimestamp()>$now)throw new \InvalidArgumentException('Invalid mailbox creation date.');
        $start=$d->getTimestamp()+86400;
        $age=max(0,intdiv(max(0,$now-$start),86400));
        $provider=$age>=31?500:($age>=15?400:($age>=8?100:50));
        $safe=40;$next=0;$nextLimit=0;
        foreach([10=>80,17=>320,33=>400] as $days=>$limit){
            $at=$start+$days*86400;
            if($now>=$at)$safe=$limit;else{$next=$at;$nextLimit=$limit;break;}
        }
        return ['age'=>$age,'provider'=>$provider,'safe'=>$safe,'next_at'=>$next,'next_limit'=>$nextLimit];
    }
    public function profile(array $cfg,int $now):array
    {
        $p=$this->policy();$legacy=(int)$cfg['hourly_attempt_limit'];
        $configured=$p['mailbox']!==''&&hash_equals($p['mailbox'],self::mailbox($cfg))&&$p['created_day']!=='';
        $base=['configured'=>$configured,'creation_day'=>$configured?$p['created_day']:'','admin_ceiling'=>$configured?(int)$p['ceiling']:400,'provider'=>0,'safe'=>0,'age'=>0,'next_at'=>0,'next_limit'=>0];
        if($configured)$base=array_replace($base,self::tiers($p['created_day'],$now));
        $nominal=$configured?min($base['safe'],$base['admin_ceiling'],self::MAX_CAPACITY):$legacy;
        $steps=max(0,(int)$p['penalty']);
        $effective=max(1,intdiv($nominal,2**min(6,$steps)));
        return $base+['nominal'=>$nominal,'limit'=>$effective,'fast'=>$configured,'penalty_steps'=>$steps,'operational_ceiling'=>self::MAX_CAPACITY,'policy_key'=>hash('sha256',json_encode([$p['mailbox'],$p['created_day'],(int)$p['ceiling'],(int)$p['penalty'],(int)$p['penalty_at']],JSON_THROW_ON_ERROR))];
    }
    /** Caller enforces production admin authentication, CSRF, explicit product
     * and dedicated mailbox acknowledgement, and preview isolation. */
    public function configure(array $cfg,string $day,int $ceiling,int $now,string $actor):void
    {
        self::tiers($day,$now);
        if($ceiling<1||$ceiling>self::MAX_CAPACITY)throw new \InvalidArgumentException('Invalid administrator capacity ceiling.');
        $this->write(function()use($cfg,$day,$ceiling,$now,$actor){
            $this->db->prepare('UPDATE pra_smtp_policy SET mailbox=?,created_day=?,ceiling=?,observed_limit=0,observed_fast=0 WHERE id=1')->execute([self::mailbox($cfg),$day,$ceiling]);
            $this->event('policy_configured',$this->profile($cfg,$now)['limit'],$now,$actor);
        });
    }
    public function disable(int $now,string $actor):void
    {$this->write(function()use($now,$actor){$this->db->exec("UPDATE pra_smtp_policy SET mailbox='',created_day='',observed_limit=0,observed_fast=0 WHERE id=1");$this->event('policy_disabled',0,$now,$actor);});}
    private function event(string $kind,int $limit,int $now,string $actor=''):void
    {$this->db->prepare('INSERT INTO pra_smtp_policy_events(at,kind,capacity,actor) VALUES(?,?,?,?)')->execute([$now,$kind,$limit,$actor]);}
    public function observe(array $profile,int $now):void
    {
        if(PHP_SAPI!=='cli')return;
        $p=$this->policy();if((int)$p['observed_limit']===$profile['limit']&&(int)$p['observed_fast']===(int)$profile['fast'])return;
        $this->write(function()use($profile,$now){
            $p=$this->policy();if((int)$p['observed_limit']===$profile['limit']&&(int)$p['observed_fast']===(int)$profile['fast'])return;
            $this->db->prepare('UPDATE pra_smtp_policy SET observed_limit=?,observed_fast=? WHERE id=1')->execute([$profile['limit'],(int)$profile['fast']]);
            $this->event('effective_capacity_changed',$profile['limit'],$now);
            $this->db->prepare('DELETE FROM pra_smtp_policy_events WHERE id IN (SELECT id FROM pra_smtp_policy_events WHERE at<? LIMIT 100)')->execute([$now-90*86400]);
        });
    }
    /** Exactly L allowances in each aligned hour. A rolling-hour limit remains
     * authoritative; manual reservations also consume the minute allowance. */
    public static function minuteAllowance(int $now,int $limit):int
    {
        $m=intdiv($now,60)%60;
        return intdiv(($m+1)*$limit,60)-intdiv($m*$limit,60);
    }
    public function remainingMinute(int $now,int $limit):int
    {
        $q=$this->db->prepare('SELECT COUNT(*) FROM pra_smtp_attempts WHERE attempted>=?');$q->execute([intdiv($now,60)*60]);
        return max(0,self::minuteAllowance($now,$limit)-(int)$q->fetchColumn());
    }
    public function status(int $now,int $limit):array
    {
        if($limit<1||$limit>self::MAX_CAPACITY)throw new RuntimeException('Invalid SMTP capacity.');
        $q=$this->db->prepare('SELECT kind,COUNT(*) n FROM pra_smtp_attempts WHERE attempted>? GROUP BY kind');
        $q->execute([$now-3600]);$counts=array_replace(['verification'=>0,'recruitment'=>0],array_map('intval',array_column($q->fetchAll(PDO::FETCH_ASSOC),'n','kind')));
        return $counts+['total'=>array_sum($counts),'limit'=>$limit,'paused_until'=>(int)$this->db->query('SELECT paused_until FROM pra_smtp_capacity WHERE id=1')->fetchColumn()];
    }
    public function available(int $now,int $limit,bool $paced=false):bool
    {
        $s=$this->status($now,$limit);return $s['paused_until']<=$now&&$s['total']<$limit&&(!$paced||$this->remainingMinute($now,$limit)>0);
    }
    /** Lock is held through SMTP completion. All reservations count even after
     * a race, failure, ambiguous response or interrupted process. */
    public function reserve(string $kind,int $now,int $limit,bool $paced=false,string $messageKind='',?array $config=null,string $policyKey=''):bool
    {
        if(PHP_SAPI!=='cli'||$this->reserved||!in_array($kind,['verification','recruitment'],true))return false;
        if(!in_array($messageKind,['','critical','digest','verification'],true)||($kind==='verification'&&$messageKind!==''&&$messageKind!=='verification')||($kind==='recruitment'&&$messageKind==='verification'))return false;
        if(!$this->available($now,$limit,$paced))return false;
        $dir=$this->privateRoot;
        if(is_link($dir)||!is_dir($dir)||(fileperms($dir)&0777)!==0700)throw new RuntimeException('Private SMTP lock directory unavailable.');
        $path=$dir.'/smtp-capacity.lock';
        if(is_link($path))throw new RuntimeException('Unsafe SMTP lock.');
        $old=umask(0077);
        try{$this->lock=@fopen($path,'c+b');}finally{umask($old);}
        if(!is_resource($this->lock))return false;
        try{
            $st=fstat($this->lock);
            if(!$st||($st['mode']&0170000)!==0100000||($st['mode']&0777)!==0600||!flock($this->lock,LOCK_EX|LOCK_NB))return false;
            $this->reserved=$this->write(function()use($kind,$now,$limit,$paced,$messageKind,$config,$policyKey){
                if($config!==null&&!$this->policyCurrent($config,$policyKey,$limit,$paced,$now))return false;
                if(!$this->available($now,$limit,$paced))return false;
                $this->db->prepare('DELETE FROM pra_smtp_attempts WHERE id IN (SELECT id FROM pra_smtp_attempts WHERE attempted<=? LIMIT 500)')->execute([$now-7*86400]);
                $this->db->prepare("INSERT INTO pra_smtp_attempts(kind,attempted,message_kind,outcome) VALUES(?,?,?,'reserved')")->execute([$kind,$now,$messageKind?:($kind==='verification'?'verification':'')]);
                $this->attemptId=(int)$this->db->lastInsertId();$this->started=microtime(true);return true;
            });
            return $this->reserved;
        }finally{if(!$this->reserved)$this->release();}
    }
    public function pause(int $now):void
    {
        if(PHP_SAPI!=='cli'||!$this->reserved)throw new RuntimeException('SMTP reservation required.');
        $this->write(function()use($now){
            $this->db->prepare('UPDATE pra_smtp_capacity SET paused_until=MAX(paused_until,?) WHERE id=1')->execute([$now+3600]);
            $p=$this->policy();$steps=max(0,(int)$p['penalty']);
            $this->db->prepare('UPDATE pra_smtp_policy SET penalty=?,penalty_at=? WHERE id=1')->execute([min(6,$steps+1),$now]);
            $this->event('provider_backoff',0,$now);
        });
    }
    public function policyCurrent(array $cfg,string $key,int $limit,bool $paced,int $now):bool
    {
        $p=$this->profile($cfg,$now);
        return hash_equals($p['policy_key'],$key)&&$p['limit']>=$limit&&(!$paced||$p['fast']);
    }
    public function outcome(bool $accepted,int $now):void
    {
        if(!$this->reserved||!$this->attemptId)return;
        $this->write(function()use($accepted,$now){
            $q=$this->db->prepare("UPDATE pra_smtp_attempts SET outcome=?,finished=?,duration_ms=? WHERE id=? AND outcome='reserved'");
            $q->execute([$accepted?'accepted':'not_confirmed',$now,max(0,(int)round((microtime(true)-$this->started)*1000)),$this->attemptId]);
            if($accepted&&$q->rowCount()===1){
                $p=$this->policy();
                if((int)$p['penalty']>0&&$now-(int)$p['penalty_at']>=86400){
                    $this->db->prepare('UPDATE pra_smtp_policy SET penalty=penalty-1,penalty_at=? WHERE id=1')->execute([$now]);
                    $this->event('provider_recovery_step',0,$now);
                }
            }
        });
    }
    public function performance(int $now,int $limit):array
    {
        $s=$this->status($now,$limit);
        $q=$this->db->prepare("SELECT message_kind,outcome,COUNT(*) n FROM pra_smtp_attempts WHERE attempted>? GROUP BY message_kind,outcome");$q->execute([$now-3600]);
        $accepted=['verification'=>0,'critical'=>0,'digest'=>0,'unknown'=>0];$other=0;$legacy=0;
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            if($r['outcome']==='accepted')$accepted[array_key_exists($r['message_kind'],$accepted)?$r['message_kind']:'unknown']+=(int)$r['n'];
            elseif($r['outcome']==='legacy_unknown')$legacy+=(int)$r['n'];else $other+=(int)$r['n'];
        }
        $acceptedReservations=array_sum($accepted);$accepted=array_fill_keys(array_keys($accepted),0);
        $q=$this->db->prepare("SELECT message_kind,COUNT(*) n FROM pra_smtp_attempts WHERE outcome='accepted' AND finished>? AND finished<=? GROUP BY message_kind");$q->execute([$now-3600,$now]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$accepted[array_key_exists($r['message_kind'],$accepted)?$r['message_kind']:'unknown']+=(int)$r['n'];
        $q=$this->db->prepare("SELECT CAST(attempted/3600 AS INTEGER)*3600 AS hour,COUNT(*) AS total,SUM(CASE WHEN outcome='accepted' THEN 1 ELSE 0 END) AS accepted FROM pra_smtp_attempts WHERE attempted>=? AND attempted<=? GROUP BY hour");$end=intdiv($now,3600)*3600;$q->execute([$end-23*3600,$now]);$rows=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'hour');
        $hours=[];for($t=$end-23*3600;$t<=$end;$t+=3600){$r=$rows[$t]??['total'=>0,'accepted'=>0];$hours[]=['at'=>$t,'total'=>(int)$r['total'],'accepted'=>(int)$r['accepted']];}
        $q=$this->db->prepare("SELECT AVG(duration_ms) FROM pra_smtp_attempts WHERE outcome='accepted' AND attempted>?");$q->execute([$now-3600]);$avg=$q->fetchColumn();
        $events=$this->db->query('SELECT at,kind,capacity,actor FROM pra_smtp_policy_events ORDER BY id DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
        return $s+['accepted'=>$accepted,'accepted_total'=>array_sum($accepted),'accepted_reservations'=>$acceptedReservations,'other'=>$other,'legacy_unknown'=>$legacy,'remaining'=>max(0,$limit-$s['total']),'hours'=>$hours,'avg_ms'=>$avg===null?null:(int)$avg,'events'=>$events];
    }
    /** Optimistic upper bound: current cap, rolling reservations, backoff and
     * queued priority work. A bounded worker or stale data may reduce throughput. */
    public function estimate(int $now,int $limit,bool $fast,int $ahead,int $recipients,int $window):array
    {
        $s=$this->status($now,$limit);$q=$this->db->prepare('SELECT attempted FROM pra_smtp_attempts WHERE attempted>? ORDER BY attempted');$q->execute([$now-3600]);
        $used=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));$start=max($now,(int)$s['paused_until']);$end=$now+min(86400,max(0,$window));$done=0;$last=0;
        $step=$fast?60:300;$t=(int)ceil($start/$step)*$step;
        for(;$t<$end&&$done<$ahead+$recipients;$t+=$step){
            $used=array_values(array_filter($used,static fn($a)=>$a>$t-3600));
            $minuteUsed=count(array_filter($used,static fn($a)=>$a>=$t));
            $n=min(max(0,$limit-count($used)),max(0,($fast?self::minuteAllowance($t,$limit):1)-$minuteUsed),$ahead+$recipients-$done);
            for($i=0;$i<$n;$i++)$used[]=$t;
            if($n){$done+=$n;$last=$t;}
        }
        $deliverable=max(0,min($recipients,$done-$ahead));
        return ['deliverable'=>$deliverable,'at_risk'=>$recipients-$deliverable,'seconds'=>$deliverable===$recipients&&$recipients>0?max(0,$last-$now):null,'ahead'=>$ahead];
    }
    public function release():void
    {
        if($this->reserved)try{$this->outcome(false,time());}catch(\Throwable){}
        if(is_resource($this->lock)){flock($this->lock,LOCK_UN);fclose($this->lock);}
        $this->lock=null;$this->reserved=false;$this->attemptId=0;$this->started=0.0;
    }
    public function __destruct(){$this->release();}
}
