<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use InvalidArgumentException;
use RuntimeException;

/** Live transmission is a separate, opt-in, pilot-only ledger.
 * Legacy held entries never become sendable. All attempt reservations are terminal
 * on ambiguity, including worker death. No addresses, messages or tokens are stored. */
final class SenderStore
{
    public const PILOT='@pid:97178750';
    public const INTERVAL=300;
    public function __construct(private PDO $db)
    {
        if((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('pra_sender_controls','pra_sender_intents','pra_sender_jobs','pra_sender_matches','pra_sender_clock')")->fetchColumn()===5)return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_sender_controls(kind TEXT PRIMARY KEY CHECK(kind IN ('critical','digest')),enabled INTEGER NOT NULL DEFAULT 0,epoch INTEGER NOT NULL DEFAULT 0,armed_at INTEGER NOT NULL DEFAULT 0,actor TEXT NOT NULL DEFAULT '');
                INSERT OR IGNORE INTO pra_sender_controls(kind) VALUES('critical'),('digest');
                CREATE TABLE IF NOT EXISTS pra_sender_clock(id INTEGER PRIMARY KEY CHECK(id=1),last_attempt INTEGER NOT NULL DEFAULT 0);
                INSERT OR IGNORE INTO pra_sender_clock(id) VALUES(1);
                CREATE TABLE IF NOT EXISTS pra_sender_intents(run_id INTEGER PRIMARY KEY,epoch INTEGER NOT NULL,authorized_at INTEGER NOT NULL,actor TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS pra_sender_jobs(plan_id INTEGER PRIMARY KEY,run_id INTEGER NOT NULL,record_key TEXT NOT NULL,revision INTEGER NOT NULL,kind TEXT NOT NULL,epoch INTEGER NOT NULL,fingerprint TEXT NOT NULL,created INTEGER NOT NULL,expires INTEGER NOT NULL,state TEXT NOT NULL CHECK(state IN ('queued','sending','accepted','not_confirmed','cancelled','expired')),updated INTEGER NOT NULL,reason TEXT NOT NULL DEFAULT '');
                CREATE INDEX IF NOT EXISTS pra_sender_pending ON pra_sender_jobs(state,kind,created);
                CREATE TABLE IF NOT EXISTS pra_sender_matches(record_key TEXT NOT NULL,match_id TEXT NOT NULL,plan_id INTEGER NOT NULL,attempted INTEGER NOT NULL,PRIMARY KEY(record_key,match_id));
                CREATE INDEX IF NOT EXISTS pra_sender_attempt_age ON pra_sender_matches(attempted);");
        });
    }
    private function write(callable $fn):mixed
    {
        $old=umask(0077);
        try{$this->db->exec('BEGIN IMMEDIATE');try{$v=$fn();$this->db->exec('COMMIT');return $v;}catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}}finally{umask($old);}
    }
    private function one(string $sql,array $args=[]):?array
    {$q=$this->db->prepare($sql);$q->execute($args);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?:null;}
    public function controls():array
    {return array_column($this->db->query('SELECT * FROM pra_sender_controls')->fetchAll(PDO::FETCH_ASSOC),null,'kind');}
    public function pilotReady():bool
    {return $this->one("SELECT 1 FROM subscriptions WHERE club=? AND username=? AND player_id='97178750' AND status='active' AND onboarding=0 AND consent_version IS NOT NULL AND email_cipher LIKE 'v2:%'",[Registry::CLUB,self::PILOT])!==null;}
    public function setChannel(string $kind,bool $enabled,string $actor,int $now):void
    {
        if(!in_array($kind,['critical','digest','all'],true)||($kind==='all'&&$enabled))throw new InvalidArgumentException('Invalid delivery channel.');
        $actor=Registry::username($actor);
        $this->write(function()use($kind,$enabled,$actor,$now){
            if($enabled&&!$this->pilotReady())throw new InvalidArgumentException('The verified and configured ximoon pilot is not available.');
            foreach($kind==='all'?['critical','digest']:[$kind] as $k){
                $c=$this->controls()[$k];if((bool)$c['enabled']===$enabled)continue;
                $this->db->prepare('UPDATE pra_sender_controls SET enabled=?,epoch=epoch+1,armed_at=?,actor=? WHERE kind=?')->execute([(int)$enabled,$now,$actor,$k]);
                $this->db->prepare("UPDATE pra_sender_jobs SET state='cancelled',reason='Delivery control changed',updated=? WHERE kind=? AND state='queued'")->execute([$now,$k]);
            }
        });
    }
    /** A pre-enable preview cannot grant live permission. Held/cancelled queue
     * entries, existing authorized runs and replayed forms cannot be released. */
    public function pilotPlan(int $run):?array
    {
        return $this->one("SELECT p.id,p.status,p.revision FROM pra_plans p JOIN subscriptions s ON s.club=? AND s.username=p.record_key AND s.revision=p.revision WHERE p.run_id=? AND p.record_key=? AND p.status IN ('candidate','planned') AND p.matches<>'[]' AND s.status='active' AND s.onboarding=0 AND s.email_cipher IS NOT NULL AND s.consent_version IS NOT NULL",[Registry::CLUB,$run,self::PILOT]);
    }
    public function canAuthorize(array $run,int $now):bool
    {
        $c=$this->controls()['critical'];
        return (bool)$c['enabled']&&$this->pilotReady()&&$run['kind']==='critical'&&$run['status']==='previewed'&&$this->pilotPlan((int)$run['id'])!==null&&(int)$run['created']>(int)$c['armed_at']&&(int)$run['updated']>=$now-3600&&(int)$run['updated']<=$now;
    }
    public function authorize(int $id,int $expectedEpoch,string $actor,int $now):void
    {
        $actor=Registry::username($actor);
        $this->write(function()use($id,$expectedEpoch,$actor,$now){
            $c=$this->controls()['critical'];$r=$this->one("SELECT * FROM pra_runs WHERE id=?",[$id]);
            if(!$c['enabled']||(int)$c['epoch']!==$expectedEpoch||!$this->pilotReady()||!$r||$r['kind']!=='critical'||$r['status']!=='authorizing'||(int)$r['created']<=(int)$c['armed_at']||$r['authorized_by']!==$actor||(int)$r['authorized_at']!==$now)throw new InvalidArgumentException('Live authorization changed. Create a fresh preview.');
            $this->db->prepare('INSERT INTO pra_sender_intents(run_id,epoch,authorized_at,actor) VALUES(?,?,?,?)')->execute([$id,$expectedEpoch,$now,$actor]);
        });
    }
    public function hasIntent(int $id):bool{return $this->one('SELECT 1 FROM pra_sender_intents WHERE run_id=?',[$id])!==null;}
    public function admissionStatus(array $run,int $now):string
    {
        $c=$this->controls()['critical'];$i=$this->one('SELECT * FROM pra_sender_intents WHERE run_id=?',[$run['id']]);
        if(!$i||!$c['enabled']||(int)$i['epoch']!==(int)$c['epoch'])return 'Authorization paused or revoked';
        if((int)$i['authorized_at']<=$now-3600)return 'Authorization expired';
        if(!$this->pilotPlan((int)$run['id']))return 'No eligible pilot recipient after revalidation';
        return 'Authorized; awaiting maintenance admission';
    }
    private const SOURCE="SELECT p.id AS plan_id,p.run_id,p.record_key,p.revision,p.kind,p.matches,p.due,p.created AS plan_created,p.updated AS plan_updated,r.updated AS run_updated,r.message,r.selection,r.authorized_at,c.epoch,c.armed_at
        FROM pra_plans p JOIN pra_runs r ON r.id=p.run_id AND r.kind=p.kind
        JOIN pra_sender_controls c ON c.kind=p.kind AND c.enabled=1
        JOIN subscriptions s ON s.username=p.record_key AND s.club='promote-to-king' AND s.revision=p.revision
        LEFT JOIN pra_sender_intents i ON i.run_id=r.id
        WHERE p.record_key='@pid:97178750' AND s.player_id='97178750' AND s.status='active' AND s.onboarding=0 AND s.consent_version IS NOT NULL AND s.email_cipher LIKE 'v2:%'
        AND p.status='planned' AND p.matches<>'[]' AND p.created>? AND p.created<=? AND p.due>? AND p.due<=?
        AND NOT EXISTS(SELECT 1 FROM pra_delivery_queue h WHERE h.plan_id=p.id)
        AND ((p.kind='digest' AND r.status='completed' AND p.created>c.armed_at AND p.due>c.armed_at)
          OR (p.kind='critical' AND r.status='authorized' AND i.epoch=c.epoch AND i.authorized_at=r.authorized_at AND i.actor=r.authorized_by AND r.created>c.armed_at AND r.authorized_at>? AND r.authorized_at<=?))";
    private static function args(int $now):array{return [$now-86400,$now,$now-86400,$now,$now-3600,$now];}
    private static function fingerprint(array $r):string
    {return hash('sha256',json_encode($r,JSON_THROW_ON_ERROR));}
    private function source(int $id,int $now):?array
    {return $this->one(self::SOURCE.' AND p.id=?',[...self::args($now),$id]);}
    private function sourceMatches(array $source):array
    {$m=json_decode($source['matches'],true,32,JSON_THROW_ON_ERROR);return is_array($m)&&array_is_list($m)?$m:[];}
    private function validSource(array $job,int $now):?array
    {
        if((int)$job['expires']<=$now)return null;
        $r=$this->source((int)$job['plan_id'],$now);
        return $r&&hash_equals($job['fingerprint'],self::fingerprint($r))?$r:null;
    }
    /** Admit at most one plan per channel per maintenance tick, only after
     * explicit live authorization or an armed future scheduled digest. */
    public function refresh(int $now):void
    {
        $this->cli();$this->write(function()use($now){
            $this->db->prepare("UPDATE pra_sender_jobs SET state='not_confirmed',reason='Interrupted or unconfirmed attempt; never retried',updated=? WHERE state='sending' AND updated<?")->execute([$now,$now-900]);
            $this->db->prepare("UPDATE pra_sender_jobs SET state='expired',reason='Delivery window expired',updated=? WHERE state='queued' AND expires<=?")->execute([$now,$now]);
            foreach($this->db->query("SELECT * FROM pra_sender_jobs WHERE state='queued' ORDER BY plan_id LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $j){
                if(!$this->validSource($j,$now))$this->db->prepare("UPDATE pra_sender_jobs SET state='cancelled',reason='Subscription, plan or authorization changed',updated=? WHERE plan_id=? AND state='queued'")->execute([$now,$j['plan_id']]);
            }
            $this->db->prepare("DELETE FROM pra_sender_matches WHERE rowid IN (SELECT rowid FROM pra_sender_matches WHERE attempted<=? LIMIT 1000)")->execute([$now-86400]);
            $this->db->prepare("DELETE FROM pra_sender_jobs WHERE plan_id IN (SELECT plan_id FROM pra_sender_jobs WHERE state NOT IN ('queued','sending') AND updated<? LIMIT 100)")->execute([$now-90*86400]);
            $this->db->prepare("DELETE FROM pra_sender_intents WHERE run_id IN (SELECT run_id FROM pra_sender_intents WHERE authorized_at<? LIMIT 100)")->execute([$now-90*86400]);
            foreach(['critical','digest'] as $kind){
                $r=$this->one(self::SOURCE." AND p.kind=? AND NOT EXISTS(SELECT 1 FROM pra_sender_jobs j WHERE j.plan_id=p.id) ORDER BY p.id LIMIT 1",[...self::args($now),$kind]);
                if(!$r||!$this->sourceMatches($r))continue;
                $expires=min((int)$r['plan_created']+86400,(int)$r['due']+86400,$kind==='critical'?(int)$r['authorized_at']+3600:PHP_INT_MAX);
                $this->db->prepare("INSERT OR IGNORE INTO pra_sender_jobs(plan_id,run_id,record_key,revision,kind,epoch,fingerprint,created,expires,state,updated) VALUES(?,?,?,?,?,?,?,?,?,'queued',?)")->execute([$r['plan_id'],$r['run_id'],$r['record_key'],$r['revision'],$kind,$r['epoch'],self::fingerprint($r),$now,$expires,$now]);
            }
        });
    }
    private function cli():void{if(PHP_SAPI!=='cli')throw new RuntimeException('Live transport requires CLI.');}
    public function next(int $now):?array
    {
        $this->cli();$last=(int)$this->db->query('SELECT last_attempt FROM pra_sender_clock WHERE id=1')->fetchColumn();
        if($last>$now-self::INTERVAL)return null;
        $job=$this->one("SELECT * FROM pra_sender_jobs WHERE state='queued' AND expires>? ORDER BY CASE kind WHEN 'critical' THEN 0 ELSE 1 END,created,plan_id LIMIT 1",[$now]);
        if(!$job)return null;
        $r=$this->validSource($job,$now);if(!$r)return null;
        $job['matches']=$this->sourceMatches($r);$job['message']=$r['message'];return $job;
    }
    public function removeRecent(string $key,array $matches,int $now):array
    {
        return array_values(array_filter($matches,fn($m)=>!$this->one('SELECT 1 FROM pra_sender_matches WHERE record_key=? AND match_id=? AND attempted>?',[$key,(string)$m['matchId'],$now-86400])));
    }
    public function cancel(int $id,string $reason,int $now):void
    {
        $this->cli();$this->db->prepare("UPDATE pra_sender_jobs SET state='cancelled',reason=?,updated=? WHERE plan_id=? AND state='queued'")->execute([$reason,$now,$id]);
    }
    /** Atomic claim + match reservations + global cadence. Even an ambiguous
     * attempt suppresses the same match for this recipient for 24 hours. */
    public function claim(int $id,array $matches,int $now):bool
    {
        $this->cli();return $this->write(function()use($id,$matches,$now){
            $j=$this->one("SELECT * FROM pra_sender_jobs WHERE plan_id=? AND state='queued'",[$id]);
            if(!$j||!($r=$this->validSource($j,$now))||!$matches||(int)$this->db->query('SELECT last_attempt FROM pra_sender_clock WHERE id=1')->fetchColumn()>$now-self::INTERVAL)return false;
            $allowed=array_map('strval',array_column($this->sourceMatches($r),'matchId'));$ids=array_map('strval',array_column($matches,'matchId'));
            if(count($ids)!==count($matches)||count(array_unique($ids))!==count($ids)||array_diff($ids,$allowed)||count($this->removeRecent($j['record_key'],$matches,$now))!==count($matches))return false;
            foreach($ids as $mid)$this->db->prepare('INSERT INTO pra_sender_matches(record_key,match_id,plan_id,attempted) VALUES(?,?,?,?) ON CONFLICT(record_key,match_id) DO UPDATE SET plan_id=excluded.plan_id,attempted=excluded.attempted')->execute([$j['record_key'],$mid,$id,$now]);
            $this->db->prepare("UPDATE pra_sender_jobs SET state='sending',updated=? WHERE plan_id=? AND state='queued'")->execute([$now,$id]);
            $this->db->prepare('UPDATE pra_sender_clock SET last_attempt=? WHERE id=1')->execute([$now]);return true;
        });
    }
    public function stillCurrent(int $id,int $now):bool
    {
        $this->cli();$j=$this->one("SELECT * FROM pra_sender_jobs WHERE plan_id=? AND state='sending'",[$id]);return $j!==null&&$this->validSource($j,$now)!==null;
    }
    public function finish(int $id,bool $accepted,int $now):void
    {
        $this->cli();$this->db->prepare("UPDATE pra_sender_jobs SET state=?,reason=?,updated=? WHERE plan_id=? AND state='sending'")->execute([$accepted?'accepted':'not_confirmed',$accepted?'SMTP accepted':'Transport not confirmed; never retried',$now,$id]);
    }
    public function page(int $page):array
    {
        $total=(int)$this->db->query('SELECT COUNT(*) FROM pra_sender_jobs')->fetchColumn();$page=max(1,min(max(1,(int)ceil($total/10)),$page));
        $q=$this->db->prepare("SELECT j.plan_id,j.run_id,j.kind,j.created,j.expires,j.updated,j.state,j.reason,COALESCE(s.display_username,j.record_key) AS username FROM pra_sender_jobs j LEFT JOIN subscriptions s ON s.club=? AND s.username=j.record_key ORDER BY j.created DESC,j.plan_id DESC LIMIT 10 OFFSET ?");
        $q->bindValue(1,Registry::CLUB);$q->bindValue(2,($page-1)*10,PDO::PARAM_INT);$q->execute();return ['rows'=>$q->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'size'=>10];
    }
    public function runState(int $run):?array
    {
        $j=$this->one("SELECT state,reason,updated,expires FROM pra_sender_jobs WHERE run_id=? ORDER BY plan_id DESC LIMIT 1",[$run]);
        if(!$j)return null;
        if($j['state']==='sending'&&(int)$j['updated']<time()-900){$j['state']='not_confirmed';$j['reason']='Interrupted attempt; never retried';}
        if($j['state']==='queued'&&(int)$j['expires']<=time()){$j['state']='expired';$j['reason']='Delivery window expired';}
        return $j;
    }
}
