<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use InvalidArgumentException;
use RuntimeException;

/** Live transmission is a separate, opt-in, scope-controlled ledger.
 * Legacy held entries never become sendable. All attempt reservations are terminal
 * on ambiguity, including worker death. No addresses, messages or tokens are stored. */
final class SenderStore
{
    public const PILOT='@pid:97178750';
    public const INTERVAL=300;
    public const CRITICAL_VALIDITY=21600;
    private const CLUB_DEFER_REASON='Awaiting Green club membership refresh';
    public function __construct(private PDO $db)
    {
        if((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('pra_sender_controls','pra_sender_intents','pra_sender_jobs','pra_sender_matches','pra_sender_clock','pra_sender_modes','pra_sender_pilots','pra_sender_monitor','pra_critical_attempts')")->fetchColumn()===9&&!array_diff(['audience_count','valid_until'],array_column($db->query('PRAGMA table_info(pra_sender_intents)')->fetchAll(PDO::FETCH_ASSOC),'name')))return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_sender_controls(kind TEXT PRIMARY KEY CHECK(kind IN ('critical','digest')),enabled INTEGER NOT NULL DEFAULT 0,epoch INTEGER NOT NULL DEFAULT 0,armed_at INTEGER NOT NULL DEFAULT 0,actor TEXT NOT NULL DEFAULT '');
                INSERT OR IGNORE INTO pra_sender_controls(kind) VALUES('critical'),('digest');
                CREATE TABLE IF NOT EXISTS pra_sender_clock(id INTEGER PRIMARY KEY CHECK(id=1),last_attempt INTEGER NOT NULL DEFAULT 0);
                INSERT OR IGNORE INTO pra_sender_clock(id) VALUES(1);
                CREATE TABLE IF NOT EXISTS pra_sender_intents(run_id INTEGER PRIMARY KEY,epoch INTEGER NOT NULL,authorized_at INTEGER NOT NULL,actor TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS pra_sender_jobs(plan_id INTEGER PRIMARY KEY,run_id INTEGER NOT NULL,record_key TEXT NOT NULL,revision INTEGER NOT NULL,kind TEXT NOT NULL,epoch INTEGER NOT NULL,fingerprint TEXT NOT NULL,created INTEGER NOT NULL,expires INTEGER NOT NULL,state TEXT NOT NULL CHECK(state IN ('queued','sending','accepted','not_confirmed','cancelled','expired')),updated INTEGER NOT NULL,reason TEXT NOT NULL DEFAULT '');
                CREATE INDEX IF NOT EXISTS pra_sender_pending ON pra_sender_jobs(state,kind,created);
                CREATE TABLE IF NOT EXISTS pra_sender_matches(record_key TEXT NOT NULL,match_id TEXT NOT NULL,plan_id INTEGER NOT NULL,attempted INTEGER NOT NULL,PRIMARY KEY(record_key,match_id));
                CREATE INDEX IF NOT EXISTS pra_sender_attempt_age ON pra_sender_matches(attempted);
                CREATE TABLE IF NOT EXISTS pra_sender_modes(kind TEXT PRIMARY KEY,mode TEXT NOT NULL CHECK(mode IN ('paused','pilot','production')),epoch INTEGER NOT NULL);
                CREATE TABLE IF NOT EXISTS pra_sender_pilots(kind TEXT NOT NULL,record_key TEXT NOT NULL,PRIMARY KEY(kind,record_key));
                CREATE TABLE IF NOT EXISTS pra_sender_monitor(id INTEGER PRIMARY KEY CHECK(id=1),last_probe INTEGER NOT NULL DEFAULT 0,probe_status TEXT NOT NULL DEFAULT 'never',last_worker INTEGER NOT NULL DEFAULT 0,worker_status TEXT NOT NULL DEFAULT 'never');
                INSERT OR IGNORE INTO pra_sender_monitor(id) VALUES(1);");
            // Migrate only known critical attempts. Keep the legacy ledger intact
            // for rollback and do not let subsequent digests overwrite this history.
            if(!$this->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_critical_attempts'")){
                $this->db->exec("CREATE TABLE pra_critical_attempts(record_key TEXT NOT NULL,match_id TEXT NOT NULL,plan_id INTEGER NOT NULL,attempted INTEGER NOT NULL,PRIMARY KEY(record_key,match_id));
                    CREATE INDEX pra_critical_attempt_age ON pra_critical_attempts(attempted);
                    INSERT INTO pra_critical_attempts SELECT a.record_key,a.match_id,a.plan_id,a.attempted FROM pra_sender_matches a JOIN pra_sender_jobs j ON j.plan_id=a.plan_id WHERE j.kind='critical'");
            }
            // Preserve an already enabled E2 singleton pilot, never broaden it.
            foreach(['critical','digest'] as $kind){
                if($this->one('SELECT 1 FROM pra_sender_modes WHERE kind=?',[$kind]))continue;
                $old=$this->one('SELECT enabled,epoch FROM pra_sender_controls WHERE kind=?',[$kind]);
                $mode=!empty($old['enabled'])?'pilot':'paused';
                $this->db->prepare('INSERT INTO pra_sender_modes(kind,mode,epoch) VALUES(?,?,?)')->execute([$kind,$mode,$old['epoch']]);
                if($mode==='pilot')$this->db->prepare('INSERT OR IGNORE INTO pra_sender_pilots(kind,record_key) VALUES(?,?)')->execute([$kind,self::PILOT]);
            }
            if(!in_array('audience_count',array_column($this->db->query('PRAGMA table_info(pra_sender_intents)')->fetchAll(PDO::FETCH_ASSOC),'name'),true))$this->db->exec('ALTER TABLE pra_sender_intents ADD COLUMN audience_count INTEGER NOT NULL DEFAULT 1');
            if(!in_array('valid_until',array_column($this->db->query('PRAGMA table_info(pra_sender_intents)')->fetchAll(PDO::FETCH_ASSOC),'name'),true))$this->db->exec('ALTER TABLE pra_sender_intents ADD COLUMN valid_until INTEGER NOT NULL DEFAULT 0');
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
    {
        $rows=array_column($this->db->query("SELECT c.*,c.enabled AS legacy_enabled,m.epoch AS scope_epoch,CASE WHEN m.epoch=c.epoch THEN m.mode ELSE 'paused' END AS mode FROM pra_sender_controls c JOIN pra_sender_modes m ON m.kind=c.kind")->fetchAll(PDO::FETCH_ASSOC),null,'kind');
        foreach($rows as $kind=>&$row){
            $row['enabled']=$row['mode']!=='paused';
            $q=$this->db->prepare('SELECT p.record_key,COALESCE(s.display_username,p.record_key) AS username FROM pra_sender_pilots p LEFT JOIN subscriptions s ON s.club=? AND s.username=p.record_key WHERE p.kind=? ORDER BY p.record_key');
            $q->execute([Registry::CLUB,$kind]);$row['pilots']=$q->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($row);return $rows;
    }
    public static function modeLabel(array $channel):string
    {
        return match($channel['mode']??'paused'){
            'pilot'=>'Enabled for pilot — '.implode(', ',array_column($channel['pilots'],'username')),
            'production'=>'Production — all qualifying subscribers',
            default=>'Paused'
        };
    }
    private const ACTIVE="s.club='promote-to-king' AND s.player_id IS NOT NULL AND s.username='@pid:'||s.player_id AND s.status='active' AND s.onboarding=0 AND s.consent_version IS NOT NULL AND s.email_cipher LIKE 'v2:%'";
    private const SCOPED="m.epoch=(SELECT c0.epoch FROM pra_sender_controls c0 WHERE c0.kind=m.kind) AND (m.mode='production' OR (m.mode='pilot' AND EXISTS(SELECT 1 FROM pra_sender_pilots z WHERE z.kind=m.kind AND z.record_key=s.username)))";
    private function activeKey(string $key):bool
    {return $this->one('SELECT 1 FROM subscriptions s WHERE '.self::ACTIVE.' AND s.username=?',[$key])!==null;}
    public function pilotReady():bool{return $this->activeKey(self::PILOT);}
    /** Exact names or stable IDs, never addresses or fuzzy identity guesses. */
    public function resolvePilots(string $input):array
    {
        if(strlen($input)>1600)throw new InvalidArgumentException('Choose at most 20 pilot accounts.');
        $names=preg_split('/[\s,;]+/',strtolower(trim($input)),-1,PREG_SPLIT_NO_EMPTY);
        if(!$names||count($names)>20)throw new InvalidArgumentException('Choose one to 20 verified pilot accounts.');
        $out=[];
        foreach($names as $name){
            $q=$this->db->prepare('SELECT s.username FROM subscriptions s WHERE '.self::ACTIVE.' AND (LOWER(s.display_username)=? OR s.username=? OR s.player_id=?)');$q->execute([$name,$name,$name]);
            $keys=$q->fetchAll(PDO::FETCH_COLUMN);
            if(count($keys)!==1)throw new InvalidArgumentException('Every pilot account must uniquely identify a verified, configured subscriber.');
            $out[]=$keys[0];
        }
        return array_values(array_unique($out));
    }
    public function recipientAllowed(string $kind,string $key):bool
    {
        return $this->one('SELECT 1 FROM subscriptions s JOIN pra_sender_modes m ON m.kind=? WHERE '.self::ACTIVE.' AND '.self::SCOPED.' AND s.username=?',[$kind,$key])!==null;
    }
    /** Legacy exact-pilot opt-in, retained for earlier protected tests/forms. */
    public function setChannel(string $kind,bool $enabled,string $actor,int $now):void
    {$this->setMode($kind,$enabled?'pilot':'paused',$enabled?[self::PILOT]:[],$actor,$now);}
    public function setMode(string $kind,string $mode,array $pilots,string $actor,int $now):void
    {
        if(!in_array($kind,['critical','digest','all'],true)||!in_array($mode,['paused','pilot','production'],true)||($kind==='all'&&$mode!=='paused'))throw new InvalidArgumentException('Invalid delivery channel or mode.');
        if($mode!=='pilot')$pilots=[];
        $pilots=array_values(array_unique($pilots));sort($pilots);
        if($mode==='pilot'&&(!$pilots||count($pilots)>20))throw new InvalidArgumentException('Choose one to 20 verified pilot accounts.');
        $actor=Registry::username($actor);
        $this->write(function()use($kind,$mode,$pilots,$actor,$now){
            foreach($pilots as $key)if(!$this->activeKey($key))throw new InvalidArgumentException('A selected pilot is not currently verified and configured.');
            foreach($kind==='all'?['critical','digest']:[$kind] as $k){
                $c=$this->controls()[$k];$before=array_column($c['pilots'],'record_key');sort($before);
                if($c['mode']===$mode&&$before===$pilots&&(int)$c['scope_epoch']===(int)$c['epoch']&&($mode!=='paused'||!(bool)$c['legacy_enabled']))continue;
                // Old E2 code, if restored, may send only the original singleton pilot.
                // Keep its legacy switch off for any broader scope.
                $legacy=$mode==='pilot'&&$pilots===[self::PILOT];
                $this->db->prepare('UPDATE pra_sender_controls SET enabled=?,epoch=epoch+1,armed_at=?,actor=? WHERE kind=?')->execute([(int)$legacy,$now,$actor,$k]);
                $this->db->prepare('UPDATE pra_sender_modes SET mode=?,epoch=? WHERE kind=?')->execute([$mode,(int)$c['epoch']+1,$k]);
                $this->db->prepare('DELETE FROM pra_sender_pilots WHERE kind=?')->execute([$k]);
                foreach($pilots as $key)$this->db->prepare('INSERT INTO pra_sender_pilots(kind,record_key) VALUES(?,?)')->execute([$k,$key]);
                $this->db->prepare("UPDATE pra_sender_jobs SET state='cancelled',reason='Delivery scope changed',updated=? WHERE kind=? AND state='queued'")->execute([$now,$k]);
            }
        });
    }
    public function eligibleCount(int $run,string $kind='critical'):int
    {
        $r=$this->one("SELECT COUNT(*) AS n FROM pra_plans p JOIN subscriptions s ON s.username=p.record_key AND s.revision=p.revision JOIN pra_sender_modes m ON m.kind=p.kind WHERE p.run_id=? AND p.kind=? AND p.status IN ('candidate','planned') AND p.matches<>'[]' AND ".self::ACTIVE.' AND '.self::SCOPED,[$run,$kind]);
        return (int)($r['n']??0);
    }
    /** Current live-scope preview counts, not a new eligibility assessment.
     * Same attempt cutoff as the final sender, including unconfirmed attempts. */
    public function criticalPreviewCounts(int $run,int $now):array
    {
        $sql="WITH per_plan AS (SELECT p.id,COUNT(*) AS matches,SUM(CASE WHEN a.match_id IS NULL THEN 0 ELSE 1 END) AS recent FROM pra_plans p JOIN subscriptions s ON s.username=p.record_key AND s.revision=p.revision JOIN pra_sender_modes m ON m.kind=p.kind JOIN json_each(p.matches) j LEFT JOIN pra_critical_attempts a ON a.record_key=p.record_key AND a.match_id=CAST(json_extract(j.value,'$.matchId') AS TEXT) AND a.attempted>? WHERE p.run_id=? AND p.kind='critical' AND p.status IN ('candidate','planned') AND ".self::ACTIVE.' AND '.self::SCOPED." GROUP BY p.id) SELECT COUNT(*) AS eligible,COALESCE(SUM(CASE WHEN recent<matches THEN 1 ELSE 0 END),0) AS sendable,COALESCE(SUM(CASE WHEN recent=matches THEN 1 ELSE 0 END),0) AS duplicate_only,COALESCE(SUM(recent),0) AS suppressed FROM per_plan";
        return array_map('intval',$this->one($sql,[$now-86400,$run])??['eligible'=>0,'sendable'=>0,'duplicate_only'=>0,'suppressed'=>0]);
    }
    public function recentAttempts(string $key,int $now):array
    {
        $q=$this->db->prepare('SELECT a.match_id,a.attempted,j.state FROM pra_critical_attempts a LEFT JOIN pra_sender_jobs j ON j.plan_id=a.plan_id WHERE a.record_key=? AND a.attempted>? ORDER BY a.attempted DESC');
        $q->execute([$key,$now-86400]);return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'match_id');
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
        return (bool)$c['enabled']&&$run['kind']==='critical'&&$run['status']==='previewed'&&$this->criticalPreviewCounts((int)$run['id'],$now)['sendable']>0&&(int)$run['created']>(int)$c['armed_at']&&(int)$run['updated']>=$now-3600&&(int)$run['updated']<=$now;
    }
    public function authorize(int $id,int $expectedEpoch,string $actor,int $now):void
    {
        $actor=Registry::username($actor);
        $this->write(function()use($id,$expectedEpoch,$actor,$now){
            $c=$this->controls()['critical'];$r=$this->one("SELECT * FROM pra_runs WHERE id=?",[$id]);
            if(!$c['enabled']||(int)$c['epoch']!==$expectedEpoch||!$r||$r['kind']!=='critical'||$r['status']!=='authorizing'||(int)$r['created']<=(int)$c['armed_at']||$r['authorized_by']!==$actor||(int)$r['authorized_at']!==$now)throw new InvalidArgumentException('Live authorization changed. Create a fresh preview.');
            $count=$this->eligibleCount($id);
            if($count<1)throw new InvalidArgumentException('No current recipients in the selected live scope.');
            $this->db->prepare('INSERT INTO pra_sender_intents(run_id,epoch,authorized_at,actor,audience_count,valid_until) VALUES(?,?,?,?,?,?)')->execute([$id,$expectedEpoch,$now,$actor,$count,$now+self::CRITICAL_VALIDITY]);
        });
    }
    public function hasIntent(int $id):bool{return $this->one('SELECT 1 FROM pra_sender_intents WHERE run_id=?',[$id])!==null;}
    public function admissionStatus(array $run,int $now):string
    {
        $c=$this->controls()['critical'];$i=$this->one('SELECT * FROM pra_sender_intents WHERE run_id=?',[$run['id']]);
        if(!$i||!$c['enabled']||(int)$i['epoch']!==(int)$c['epoch'])return 'Authorization paused or revoked';
        if(self::intentExpiry($i)<=$now)return 'Authorization expired';
        $id=(int)$run['id'];$counts=$this->counts($now,$id);
        if($this->awaiting($now,$id)>0)return 'Authorized; awaiting maintenance admission';
        if($counts['queued']||$counts['sending'])return 'Delivery queued or in progress';
        if(array_sum($counts)>0)return 'Recorded delivery processing complete';
        if(!$this->eligibleCount($id))return 'No eligible live recipients after revalidation';
        return 'No current admissible plan';
    }
    private const SOURCE="SELECT p.id AS plan_id,p.run_id,p.record_key,p.revision,p.kind,p.matches,p.due,p.created AS plan_created,p.updated AS plan_updated,r.updated AS run_updated,r.message,r.selection,r.authorized_at,c.epoch,c.armed_at
        FROM pra_plans p JOIN pra_runs r ON r.id=p.run_id AND r.kind=p.kind
        JOIN pra_sender_controls c ON c.kind=p.kind JOIN pra_sender_modes m ON m.kind=p.kind
        JOIN subscriptions s ON s.username=p.record_key AND s.club='promote-to-king' AND s.revision=p.revision
        LEFT JOIN pra_sender_intents i ON i.run_id=r.id
        WHERE ".self::ACTIVE." AND ".self::SCOPED."
        AND p.status='planned' AND p.matches<>'[]' AND p.created>? AND p.created<=? AND p.due>? AND p.due<=?
        AND NOT EXISTS(SELECT 1 FROM pra_delivery_queue h WHERE h.plan_id=p.id)
        AND ((p.kind='digest' AND r.status='completed' AND p.created>c.armed_at AND p.due>c.armed_at)
          OR (p.kind='critical' AND r.status='authorized' AND i.epoch=c.epoch AND i.authorized_at=r.authorized_at AND i.actor=r.authorized_by AND r.created>c.armed_at AND (CASE WHEN i.valid_until>0 THEN i.valid_until ELSE i.authorized_at+3600 END)>CAST(? AS INTEGER) AND r.authorized_at<=?))";
    private static function args(int $now):array{return [$now-86400,$now,$now-86400,$now,$now,$now];}
    private static function intentExpiry(array $i):int
    {return (int)($i['valid_until']??0)>0?(int)$i['valid_until']:(int)$i['authorized_at']+3600;}
    public function authorizationExpiry(int $run):int
    {$i=$this->one('SELECT authorized_at,valid_until FROM pra_sender_intents WHERE run_id=?',[$run]);return $i?self::intentExpiry($i):0;}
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
    /** Admit at most 25 plans per channel per maintenance tick, only after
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
            $this->db->prepare("DELETE FROM pra_critical_attempts WHERE rowid IN (SELECT rowid FROM pra_critical_attempts WHERE attempted<=? LIMIT 1000)")->execute([$now-86400]);
            $this->db->prepare("DELETE FROM pra_sender_jobs WHERE plan_id IN (SELECT plan_id FROM pra_sender_jobs WHERE state NOT IN ('queued','sending') AND updated<? LIMIT 100)")->execute([$now-90*86400]);
            $this->db->prepare("DELETE FROM pra_sender_intents WHERE run_id IN (SELECT run_id FROM pra_sender_intents WHERE authorized_at<? LIMIT 100)")->execute([$now-90*86400]);
            foreach(['critical','digest'] as $kind){
                $q=$this->db->prepare(self::SOURCE." AND p.kind=? AND NOT EXISTS(SELECT 1 FROM pra_sender_jobs j WHERE j.plan_id=p.id) ORDER BY p.id LIMIT 25");
                $q->execute([...self::args($now),$kind]);
                foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
                    if(!$this->sourceMatches($r))continue;
                    $expires=min((int)$r['plan_created']+86400,(int)$r['due']+86400,$kind==='critical'?$this->authorizationExpiry((int)$r['run_id']):PHP_INT_MAX);
                    $this->db->prepare("INSERT OR IGNORE INTO pra_sender_jobs(plan_id,run_id,record_key,revision,kind,epoch,fingerprint,created,expires,state,updated) VALUES(?,?,?,?,?,?,?,?,?,'queued',?)")->execute([$r['plan_id'],$r['run_id'],$r['record_key'],$r['revision'],$kind,$r['epoch'],self::fingerprint($r),$now,$expires,$now]);
                }
            }
        });
    }
    private function cli():void{if(PHP_SAPI!=='cli')throw new RuntimeException('Live transport requires CLI.');}
    public function next(int $now,int $interval=self::INTERVAL):?array
    {
        $this->cli();$last=(int)$this->db->query('SELECT last_attempt FROM pra_sender_clock WHERE id=1')->fetchColumn();
        if($last>$now-$interval)return null;
        $job=$this->one("SELECT * FROM pra_sender_jobs WHERE state='queued' AND expires>? AND (reason NOT LIKE ? OR updated<=?) ORDER BY CASE WHEN kind='critical' THEN 0 ELSE 1 END,expires,created,plan_id LIMIT 1",[$now,self::CLUB_DEFER_REASON.'%',$now-300]);
        if(!$job)return null;
        $r=$this->validSource($job,$now);if(!$r)return null;
        $job['matches']=$this->sourceMatches($r);$job['message']=$r['message'];$job['due']=(int)$r['due'];$job['run_updated']=(int)$r['run_updated'];return $job;
    }
    public function removeRecent(string $key,array $matches,int $now,string $kind='critical'):array
    {
        if($kind==='digest')return array_values($matches);
        if($kind!=='critical')throw new InvalidArgumentException('Invalid delivery channel.');
        return array_values(array_filter($matches,fn($m)=>!$this->one('SELECT 1 FROM pra_critical_attempts WHERE record_key=? AND match_id=? AND attempted>?',[$key,(string)$m['matchId'],$now-86400])));
    }
    /** A pre-claim unknown club list consumes no SMTP slot and cannot
     * head-of-line block other queued recipients. Keep original expiry. */
    public function deferClubMembership(int $id,int $now,string $diagnostic=''):void
    {
        $this->cli();$this->db->prepare("UPDATE pra_sender_jobs SET reason=?,updated=? WHERE plan_id=? AND state='queued'")->execute([self::CLUB_DEFER_REASON.($diagnostic!==''?' · '.substr($diagnostic,0,240):''),$now,$id]);
    }
    public function cancel(int $id,string $reason,int $now):void
    {
        $this->cli();$this->db->prepare("UPDATE pra_sender_jobs SET state='cancelled',reason=?,updated=? WHERE plan_id=? AND state='queued'")->execute([$reason,$now,$id]);
    }
    /** Atomic claim + match reservations + global cadence. Even an ambiguous
     * critical attempt suppresses later critical calls for the same recipient/match for 24 hours. Digest slots remain unique. */
    public function claim(int $id,array $matches,int $now,int $interval=self::INTERVAL):bool
    {
        $this->cli();return $this->write(function()use($id,$matches,$now,$interval){
            $j=$this->one("SELECT * FROM pra_sender_jobs WHERE plan_id=? AND state='queued'",[$id]);
            if(!$j||(str_starts_with($j['reason'],self::CLUB_DEFER_REASON)&&(int)$j['updated']>$now-300)||!($r=$this->validSource($j,$now))||!$matches||(int)$this->db->query('SELECT last_attempt FROM pra_sender_clock WHERE id=1')->fetchColumn()>$now-$interval)return false;
            $allowed=array_map('strval',array_column($this->sourceMatches($r),'matchId'));$ids=array_map('strval',array_column($matches,'matchId'));
            if(count($ids)!==count($matches)||count(array_unique($ids))!==count($ids)||array_diff($ids,$allowed)||count($this->removeRecent($j['record_key'],$matches,$now,$j['kind']))!==count($matches))return false;
            foreach($ids as $mid)$this->db->prepare('INSERT INTO pra_sender_matches(record_key,match_id,plan_id,attempted) VALUES(?,?,?,?) ON CONFLICT(record_key,match_id) DO UPDATE SET plan_id=excluded.plan_id,attempted=excluded.attempted')->execute([$j['record_key'],$mid,$id,$now]);
            if($j['kind']==='critical')foreach($ids as $mid)$this->db->prepare('INSERT INTO pra_critical_attempts(record_key,match_id,plan_id,attempted) VALUES(?,?,?,?) ON CONFLICT(record_key,match_id) DO UPDATE SET plan_id=excluded.plan_id,attempted=excluded.attempted')->execute([$j['record_key'],$mid,$id,$now]);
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
    public function monitor(string $phase,string $status,int $now):void
    {
        $this->cli();
        if(!in_array($phase,['probe','worker'],true)||!preg_match('/^[a-z_]{1,48}$/D',$status))return;
        $column='last_'.$phase;$result=$phase.'_status';
        $this->db->prepare("UPDATE pra_sender_monitor SET $column=?,$result=? WHERE id=1")->execute([$now,$status]);
    }
    public function workerStatus():array
    {
        return $this->one('SELECT last_probe,probe_status,last_worker,worker_status FROM pra_sender_monitor WHERE id=1')+['last_attempt'=>(int)$this->db->query('SELECT last_attempt FROM pra_sender_clock WHERE id=1')->fetchColumn()];
    }
    public function counts(int $now,?int $run=null,?string $kind=null):array
    {
        $where=[];$args=[$now,$now-900];
        if($run!==null){$where[]='run_id=?';$args[]=$run;}
        if($kind!==null){$where[]='kind=?';$args[]=$kind;}
        $q=$this->db->prepare("SELECT CASE WHEN state='queued' AND expires<=? THEN 'expired' WHEN state='sending' AND updated<? THEN 'not_confirmed' ELSE state END AS effective,COUNT(*) AS n FROM pra_sender_jobs".($where?' WHERE '.implode(' AND ',$where):'').' GROUP BY effective');
        $q->execute($args);
        return array_replace(array_fill_keys(['queued','sending','accepted','not_confirmed','cancelled','expired'],0),array_map('intval',array_column($q->fetchAll(PDO::FETCH_ASSOC),'n','effective')));
    }
    public function awaiting(int $now,?int $run=null,?string $kind=null):int
    {
        $sql=self::SOURCE.' AND NOT EXISTS(SELECT 1 FROM pra_sender_jobs j WHERE j.plan_id=p.id)';$args=self::args($now);
        if($run!==null){$sql.=' AND p.run_id=?';$args[]=$run;}
        if($kind!==null){$sql.=' AND p.kind=?';$args[]=$kind;}
        return (int)($this->one('SELECT COUNT(*) AS n FROM ('.$sql.')',$args)['n']??0);
    }
    public function audienceCount(int $run):int
    {return (int)($this->one('SELECT audience_count FROM pra_sender_intents WHERE run_id=?',[$run])['audience_count']??0);}
    public function page(int $page):array
    {
        $total=(int)$this->db->query('SELECT COUNT(*) FROM pra_sender_jobs')->fetchColumn();$page=max(1,min(max(1,(int)ceil($total/10)),$page));
        $q=$this->db->prepare("SELECT j.plan_id,j.run_id,j.kind,j.created,j.expires,j.updated,CASE WHEN j.state='queued' AND j.expires<=CAST(strftime('%s','now') AS INTEGER) THEN 'expired' WHEN j.state='sending' AND j.updated<CAST(strftime('%s','now') AS INTEGER)-900 THEN 'not_confirmed' ELSE j.state END AS state,CASE WHEN j.state='queued' AND j.expires<=CAST(strftime('%s','now') AS INTEGER) THEN 'Delivery window expired' WHEN j.state='sending' AND j.updated<CAST(strftime('%s','now') AS INTEGER)-900 THEN 'Interrupted attempt; never retried' ELSE j.reason END AS reason,COALESCE(s.display_username,j.record_key) AS username FROM pra_sender_jobs j LEFT JOIN subscriptions s ON s.club=? AND s.username=j.record_key ORDER BY j.created DESC,j.plan_id DESC LIMIT 10 OFFSET ?");
        $q->bindValue(1,Registry::CLUB);$q->bindValue(2,($page-1)*10,PDO::PARAM_INT);$q->execute();return ['rows'=>$q->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'size'=>10];
    }
    public function canAdmitPlan(int $id,int $now):bool{return $this->source($id,$now)!==null;}
    public function planDeliveryState(int $id):?string
    {$j=$this->one('SELECT state,expires,updated FROM pra_sender_jobs WHERE plan_id=?',[$id]);if(!$j)return null;if($j['state']==='queued'&&(int)$j['expires']<=time())return 'expired';if($j['state']==='sending'&&(int)$j['updated']<time()-900)return 'not_confirmed';return $j['state'];}
    public function runState(int $run):?array
    {
        $j=$this->one("SELECT state,reason,updated,expires FROM pra_sender_jobs WHERE run_id=? ORDER BY plan_id DESC LIMIT 1",[$run]);
        if(!$j)return null;
        if($j['state']==='sending'&&(int)$j['updated']<time()-900){$j['state']='not_confirmed';$j['reason']='Interrupted attempt; never retried';}
        if($j['state']==='queued'&&(int)$j['expires']<=time()){$j['state']='expired';$j['reason']='Delivery window expired';}
        return $j;
    }
}
