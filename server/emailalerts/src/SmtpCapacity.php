<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use RuntimeException;

/** Shared persistent rolling-hour reservation budget. No recipient data,
 * no SMTP credentials and no raw provider responses enter this ledger. */
final class SmtpCapacity
{
    private $lock=null;
    private bool $reserved=false;
    public function __construct(private PDO $db,private string $privateRoot)
    {
        if((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('pra_smtp_capacity','pra_smtp_attempts')")->fetchColumn()===2)return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_smtp_capacity(id INTEGER PRIMARY KEY CHECK(id=1),paused_until INTEGER NOT NULL DEFAULT 0);
                INSERT OR IGNORE INTO pra_smtp_capacity(id) VALUES(1);
                CREATE TABLE IF NOT EXISTS pra_smtp_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT NOT NULL CHECK(kind IN ('verification','recruitment')),attempted INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS pra_smtp_attempt_age ON pra_smtp_attempts(attempted)");
        });
    }
    private function write(callable $fn):mixed
    {
        $old=umask(0077);
        try{$this->db->exec('BEGIN IMMEDIATE');try{$v=$fn();$this->db->exec('COMMIT');return $v;}catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}}finally{umask($old);}
    }
    public function status(int $now,int $limit):array
    {
        if($limit<1||$limit>40)throw new RuntimeException('Invalid SMTP capacity.');
        $q=$this->db->prepare('SELECT kind,COUNT(*) n FROM pra_smtp_attempts WHERE attempted>? GROUP BY kind');
        $q->execute([$now-3600]);$counts=array_replace(['verification'=>0,'recruitment'=>0],array_map('intval',array_column($q->fetchAll(PDO::FETCH_ASSOC),'n','kind')));
        return $counts+['total'=>array_sum($counts),'limit'=>$limit,'paused_until'=>(int)$this->db->query('SELECT paused_until FROM pra_smtp_capacity WHERE id=1')->fetchColumn()];
    }
    public function available(int $now,int $limit):bool
    {
        $s=$this->status($now,$limit);return $s['paused_until']<=$now&&$s['total']<$limit;
    }
    /** Reserve before the channel-specific claim. A race or process death
     * consumes budget conservatively, but never changes queued permission. */
    public function reserve(string $kind,int $now,int $limit):bool
    {
        if(PHP_SAPI!=='cli'||$this->reserved||!in_array($kind,['verification','recruitment'],true))return false;
        if(!$this->available($now,$limit))return false;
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
            $this->reserved=$this->write(function()use($kind,$now,$limit){
                if(!$this->available($now,$limit))return false;
                $this->db->prepare('DELETE FROM pra_smtp_attempts WHERE id IN (SELECT id FROM pra_smtp_attempts WHERE attempted<=? LIMIT 500)')->execute([$now-7*86400]);
                $this->db->prepare('INSERT INTO pra_smtp_attempts(kind,attempted) VALUES(?,?)')->execute([$kind,$now]);return true;
            });
            return $this->reserved;
        }finally{if(!$this->reserved)$this->release();}
    }
    /** A recognized provider limit pauses new reservations across both
     * channels for an hour. Claimed jobs remain terminal, never retried. */
    public function pause(int $now):void
    {
        if(PHP_SAPI!=='cli'||!$this->reserved)throw new RuntimeException('SMTP reservation required.');
        $this->write(function()use($now){$this->db->prepare('UPDATE pra_smtp_capacity SET paused_until=MAX(paused_until,?) WHERE id=1')->execute([$now+3600]);});
    }
    public function release():void
    {
        if(is_resource($this->lock)){flock($this->lock,LOCK_UN);fclose($this->lock);}
        $this->lock=null;$this->reserved=false;
    }
    public function __destruct(){$this->release();}
}
