<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use RuntimeException;
use InvalidArgumentException;

/** Private planning ledger. No recipient address, encryption key or transport.
 * All states are dry-run/plan only. "planned" is not a send authorization.
 */
final class PlanningStore
{
    private PDO $db;
    public function __construct(PDO $db)
    {
        $this->db=$db;
        // Already initialized registries should not take a write lock for
        // every status read or paused maintenance invocation.
        $ready=(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('pra_plan_settings','pra_runs','pra_plans','pra_plan_events','pra_cancel_changed_subscription','pra_campaign_meta','pra_campaign_diagnostics','pra_digest_check','pra_digest_assessments')")->fetchColumn()===9;
        if($ready&&$db->query("SELECT 1 FROM pra_plan_settings WHERE club='promote-to-king'")->fetchColumn()!==false)return;
        // Additive and idempotent. Shared transaction/trigger with registry.
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_plan_settings (club TEXT PRIMARY KEY,automatic INTEGER NOT NULL DEFAULT 0);
            CREATE TABLE IF NOT EXISTS pra_runs (id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT NOT NULL,status TEXT NOT NULL,actor TEXT NOT NULL,created INTEGER NOT NULL,updated INTEGER NOT NULL,selection TEXT NOT NULL,message TEXT NOT NULL,cursor TEXT NOT NULL DEFAULT '',plan_cursor INTEGER NOT NULL DEFAULT 0,checked INTEGER NOT NULL DEFAULT 0,skipped INTEGER NOT NULL DEFAULT 0,deferred INTEGER NOT NULL DEFAULT 0,authorized_by TEXT,authorized_at INTEGER);
            CREATE TABLE IF NOT EXISTS pra_plans (id INTEGER PRIMARY KEY AUTOINCREMENT,run_id INTEGER NOT NULL REFERENCES pra_runs(id),record_key TEXT NOT NULL,revision INTEGER NOT NULL,kind TEXT NOT NULL,slot TEXT, due INTEGER NOT NULL,status TEXT NOT NULL,matches TEXT NOT NULL,reason TEXT NOT NULL,created INTEGER NOT NULL,updated INTEGER NOT NULL,dedupe TEXT UNIQUE,UNIQUE(run_id,record_key));
            CREATE INDEX IF NOT EXISTS pra_plans_run ON pra_plans(run_id,id);
            CREATE INDEX IF NOT EXISTS pra_plans_recipient ON pra_plans(record_key,status);
            CREATE INDEX IF NOT EXISTS pra_runs_kind ON pra_runs(kind,status,id);
            CREATE TABLE IF NOT EXISTS pra_digest_check (id INTEGER PRIMARY KEY CHECK(id=1),checked_at INTEGER NOT NULL DEFAULT 0,status TEXT NOT NULL DEFAULT 'never',scanned INTEGER NOT NULL DEFAULT 0,due INTEGER NOT NULL DEFAULT 0,complete INTEGER NOT NULL DEFAULT 0,next_due INTEGER,run_id INTEGER);
            INSERT OR IGNORE INTO pra_digest_check(id) VALUES(1);
            CREATE TABLE IF NOT EXISTS pra_digest_assessments(record_key TEXT PRIMARY KEY,revision INTEGER NOT NULL,slot TEXT NOT NULL,due INTEGER NOT NULL,assessed_at INTEGER NOT NULL,outcome TEXT NOT NULL,reason TEXT NOT NULL,next_check INTEGER NOT NULL DEFAULT 0,rating_signature TEXT NOT NULL DEFAULT '',run_id INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS pra_digest_assessments_at ON pra_digest_assessments(assessed_at);
            CREATE TABLE IF NOT EXISTS pra_plan_events (id INTEGER PRIMARY KEY AUTOINCREMENT,run_id INTEGER,at INTEGER NOT NULL,actor TEXT NOT NULL,kind TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS pra_campaign_meta (run_id INTEGER PRIMARY KEY REFERENCES pra_runs(id) ON DELETE CASCADE,names TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS pra_campaign_diagnostics (id INTEGER PRIMARY KEY AUTOINCREMENT,run_id INTEGER NOT NULL REFERENCES pra_runs(id) ON DELETE CASCADE,record_key TEXT NOT NULL,revision INTEGER NOT NULL,reason TEXT NOT NULL,details TEXT NOT NULL,UNIQUE(run_id,record_key));
            CREATE INDEX IF NOT EXISTS pra_campaign_diagnostics_run ON pra_campaign_diagnostics(run_id,id);
            CREATE TRIGGER IF NOT EXISTS pra_cancel_changed_subscription AFTER UPDATE OF revision ON subscriptions WHEN NEW.revision<>OLD.revision BEGIN
              UPDATE pra_plans SET status='cancelled',reason='Subscription changed; new evaluation required',updated=CAST(strftime('%s','now') AS INTEGER)
              WHERE record_key=OLD.username AND status IN ('candidate','planned','preview_pending','preview_active');
            END;");
            $this->db->prepare('INSERT OR IGNORE INTO pra_plan_settings(club,automatic) VALUES (?,0)')->execute([Registry::CLUB]);
        });
    }
    private function write(callable $fn):mixed
    {
        $old=umask(0077);
        try{
            $this->db->exec('BEGIN IMMEDIATE');
            try{$v=$fn();$this->db->exec('COMMIT');return $v;}
            catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
        }finally{umask($old);}
    }
    public function automatic():bool{return (int)$this->db->query("SELECT automatic FROM pra_plan_settings WHERE club='promote-to-king'")->fetchColumn()===1;}
    private function event(?int $run,string $actor,string $kind,int $now):void
    {$this->db->prepare('INSERT INTO pra_plan_events(run_id,at,actor,kind) VALUES(?,?,?,?)')->execute([$run,$now,$actor,$kind]);}
    public function setAutomatic(bool $on,string $actor,int $now):void
    {
        $actor=Registry::username($actor);
        $this->write(function()use($on,$actor,$now){
            $this->db->prepare('UPDATE pra_plan_settings SET automatic=? WHERE club=?')->execute([(int)$on,Registry::CLUB]);
            $this->event(null,$actor,$on?'automatic_planning_enabled':'automatic_planning_paused',$now);
        });
    }
    private static function decode(array $row):array
    {
        $row['selection']=json_decode($row['selection'],true,16,JSON_THROW_ON_ERROR);
        return $row;
    }
    public function run(int $id):array
    {
        $q=$this->db->prepare('SELECT * FROM pra_runs WHERE id=?');$q->execute([$id]);$row=$q->fetch();
        if(!$row)throw new InvalidArgumentException('Planning run not found.');
        return self::decode($row);
    }
    public function begin(string $kind,array $selection,string $message,string $actor,int $now,array $selectionNames=[]):int
    {
        if(!in_array($kind,['digest','digest_preview','critical'],true))throw new InvalidArgumentException('Invalid planning type.');
        if($kind==='critical'&&(!$selection||count($selection)>10))throw new InvalidArgumentException('Select one to ten upcoming matches.');
        if(strlen($message)>1000||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$message))throw new InvalidArgumentException('Campaign message must be plain text, at most 1000 bytes.');
        if($kind!=='critical'&&($selection||$message!==''))throw new InvalidArgumentException('Digest selection is automatic.');
        $actor=Registry::username($actor);
        return $this->write(function()use($kind,$selection,$message,$actor,$now,$selectionNames){
            if($kind==='digest'){
                $id=$this->db->query("SELECT id FROM pra_runs WHERE kind='digest' AND status='building' ORDER BY id DESC LIMIT 1")->fetchColumn();
                if($id!==false)return (int)$id;
            }
            $q=$this->db->prepare("INSERT INTO pra_runs(kind,status,actor,created,updated,selection,message) VALUES(?,'building',?,?,?,?,?)");
            $q->execute([$kind,$actor,$now,$now,json_encode(array_values($selection),JSON_THROW_ON_ERROR),$message]);
            $id=(int)$this->db->lastInsertId();
            if($kind==='critical')$this->db->prepare('INSERT INTO pra_campaign_meta(run_id,names) VALUES(?,?)')->execute([$id,json_encode($selectionNames,JSON_THROW_ON_ERROR)]);
            $this->event($id,$actor,'created',$now);return $id;
        });
    }
    /** Compare-and-swap cursor: concurrent manual/CRON steps cannot duplicate or
     * skip subscribers. Results use current revision inside the SQLite lock. */
    public function commitBatch(int $run,string $expected,string $cursor,array $items,int $skipped,int $deferred,bool $done,int $now,array $diagnostics=[],array $assessments=[]):bool
    {
        return $this->write(function()use($run,$expected,$cursor,$items,$skipped,$deferred,$done,$now,$diagnostics,$assessments){
            $r=$this->run($run);
            if($r['status']!=='building'||$r['cursor']!==$expected)return false;
            $processed=count($items)+$skipped+$deferred;
            $insert=$this->db->prepare('INSERT OR IGNORE INTO pra_plans(run_id,record_key,revision,kind,slot,due,status,matches,reason,created,updated,dedupe) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
            $check=$this->db->prepare('SELECT revision,status,onboarding,(email_cipher IS NOT NULL) AS email_set FROM subscriptions WHERE club=? AND username=?');
            foreach($items as $item){
                $check->execute([Registry::CLUB,$item['record_key']]);$s=$check->fetch();
                if(!$s||!$s['email_set']||(int)$s['onboarding']!==0||(int)$s['revision']!==$item['revision']||!in_array($s['status'],['active','pending_verification'],true)){ $deferred++;continue; }
                if(in_array($item['status'],['planned','candidate','empty'],true)&&$s['status']!=='active'){$deferred++;continue;}
                // Repeat the slot check inside BEGIN IMMEDIATE so a concurrent
                // claim, planner, or preference update cannot authorize a duplicate.
                $released=[];
                if($r['kind']==='digest'&&$item['dedupe']!==null&&is_string($item['slot'])){
                    $pending=$s['status']==='pending_verification';
                    $oldRows=$this->digestSlotRows($item['record_key'],$item['slot'],$pending);
                    foreach($oldRows as $old)if(!$this->replaceableDigest($old,(int)$item['due'],(int)$item['revision'])){$skipped++;continue 2;}
                    foreach($oldRows as $old){
                        $this->db->prepare('UPDATE pra_plans SET dedupe=NULL WHERE id=?')->execute([$old['id']]);
                        $released[]=$old;
                    }
                }
                $insert->execute([$run,$item['record_key'],$item['revision'],$r['kind'],$item['slot'],$item['due'],$item['status'],json_encode($item['matches'],JSON_THROW_ON_ERROR),$item['reason'],$now,$now,$item['dedupe']]);
                if($insert->rowCount()===0){
                    foreach($released as $old)$this->db->prepare('UPDATE pra_plans SET dedupe=? WHERE id=?')->execute([$old['dedupe'],$old['id']]);
                    $skipped++;
                }
            }
            // The diagnostic ledger is separate from the audience and cannot authorize a plan.
            if($r['kind']==='critical'){
                $diag=$this->db->prepare('INSERT OR IGNORE INTO pra_campaign_diagnostics(run_id,record_key,revision,reason,details) VALUES(?,?,?,?,?)');
                foreach($diagnostics as $d){
                    $check->execute([Registry::CLUB,$d['record_key']]);$current=$check->fetch();
                    if(!$current||(int)$current['revision']!==$d['revision'])continue;
                    $diag->execute([$run,$d['record_key'],$d['revision'],$d['reason'],json_encode($d['details'],JSON_THROW_ON_ERROR)]);
                }
            }
            if($r['kind']==='digest'){
                $assessment=$this->db->prepare('INSERT INTO pra_digest_assessments(record_key,revision,slot,due,assessed_at,outcome,reason,next_check,rating_signature,run_id) VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(record_key) DO UPDATE SET revision=excluded.revision,slot=excluded.slot,due=excluded.due,assessed_at=excluded.assessed_at,outcome=excluded.outcome,reason=excluded.reason,next_check=excluded.next_check,rating_signature=excluded.rating_signature,run_id=excluded.run_id WHERE excluded.assessed_at>=pra_digest_assessments.assessed_at');
                foreach($assessments as $a){
                    $check->execute([Registry::CLUB,$a['record_key']]);$current=$check->fetch();
                    if(!$current||(int)$current['revision']!==$a['revision']||!in_array($current['status'],['active','pending_verification','suspended_membership'],true))continue;
                    $assessment->execute([$a['record_key'],$a['revision'],$a['slot'],$a['due'],$now,$a['outcome'],$a['reason'],$a['next_check'],$a['rating_signature'],$run]);
                }
            }
            $state=$done?($r['kind']==='digest'?'completed':'previewed'):'building';
            $this->db->prepare('UPDATE pra_runs SET cursor=?,status=?,updated=?,checked=checked+?,skipped=skipped+?,deferred=deferred+? WHERE id=?')->execute([$cursor,$state,$now,$processed,$skipped,$deferred,$run]);
            if($done)$this->event($run,$r['actor'],$state,$now);
            return true;
        });
    }
    /** Existing run resumes even if the last slice was interrupted.
     * Avoid creating empty scan histories every five minutes.
     */
    public function scheduledActive():?int
    {
        $id=$this->db->query("SELECT id FROM pra_runs WHERE kind='digest' AND status='building' ORDER BY id DESC LIMIT 1")->fetchColumn();
        return $id===false?null:(int)$id;
    }
    public function scheduledCooldown(int $now):bool
    {
        $last=$this->db->query("SELECT MAX(updated) FROM pra_runs WHERE kind='digest' AND status='completed'")->fetchColumn();
        return $last!==null&&$last!==false&&(int)$last>$now-900;
    }
    public function scheduledRun(int $now):?int
    {
        $id=$this->scheduledActive();
        if($id!==null)return $id;
        if($this->scheduledCooldown($now))return null;
        return $this->begin('digest',[],'','scheduler',$now);
    }
    public function digestCheck():array
    {return $this->db->query('SELECT * FROM pra_digest_check WHERE id=1')->fetch();}
    public function recordDigestCheck(int $now,string $status,array $scan,?int $run=null):void
    {
        $this->db->prepare('UPDATE pra_digest_check SET checked_at=?,status=?,scanned=?,due=?,complete=?,next_due=?,run_id=? WHERE id=1')->execute([$now,$status,$scan['scanned'],$scan['due'],(int)$scan['complete'],$scan['next_due'],$run]);
    }
    public function nextLiveReview(int $now):?int
    {
        if((int)$this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('pra_sender_intents','pra_sender_modes','pra_sender_controls')")->fetchColumn()!==3)return null;
        $expiry=in_array('valid_until',array_column($this->db->query('PRAGMA table_info(pra_sender_intents)')->fetchAll(PDO::FETCH_ASSOC),'name'),true)?'(CASE WHEN i.valid_until>0 THEN i.valid_until ELSE i.authorized_at+3600 END)':'(i.authorized_at+3600)';
        $q=$this->db->prepare("SELECT r.id FROM pra_runs r JOIN pra_sender_intents i ON i.run_id=r.id AND i.authorized_at=r.authorized_at JOIN pra_sender_controls c ON c.kind='critical' AND c.epoch=i.epoch JOIN pra_sender_modes m ON m.kind=c.kind AND m.epoch=c.epoch AND m.mode<>'paused' WHERE r.kind='critical' AND r.status='authorizing' AND ".$expiry.">CAST(? AS INTEGER) AND r.authorized_at<=? ORDER BY r.id LIMIT 1");
        $q->execute([$now,$now]);$id=$q->fetchColumn();return $id===false?null:(int)$id;
    }
    public function hasSlot(string $key):bool
    {
        $q=$this->db->prepare('SELECT 1 FROM pra_plans WHERE dedupe=? LIMIT 1');$q->execute([$key]);return $q->fetchColumn()!==false;
    }
    /** A local-day receipt normally consumes the slot across all presets.
     * Only a revision-invalidated, never-attempted plan may be replaced at a
     * strictly later eligible scheduled instant. Empty receipts, in-flight,
     * ambiguous and accepted sends always remain consumed. */
    private function digestSlotRows(string $key,string $slot,bool $pending):array
    {
        $date=substr($slot,strpos($slot,':')+1);$prefix=($pending?'pending|':'').$key.'|';
        $q=$this->db->prepare('SELECT id,dedupe,status,reason,revision,due FROM pra_plans WHERE dedupe IN (?,?,?)');
        $q->execute([$prefix.'daily:'.$date,$prefix.'weekly:'.$date,$prefix.'custom:'.$date]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private function replaceableDigest(array $old,?int $due,?int $revision):bool
    {
        if($due===null||$revision===null||$old['status']!=='cancelled'||$old['reason']!=='Subscription changed; new evaluation required'||(int)$old['revision']>=$revision||(int)$old['due']>=$due)return false;
        // A sender claim changes state atomically. Also honor surviving match reservations.
        if($this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_sender_jobs'")->fetchColumn()){
            $q=$this->db->prepare("SELECT 1 FROM pra_sender_jobs WHERE plan_id=? AND state NOT IN ('queued','cancelled','expired')");$q->execute([$old['id']]);if($q->fetchColumn())return false;
        }
        if($this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_sender_matches'")->fetchColumn()){
            $q=$this->db->prepare('SELECT 1 FROM pra_sender_matches WHERE plan_id=? LIMIT 1');$q->execute([$old['id']]);if($q->fetchColumn())return false;
        }
        return true;
    }
    public function hasDigestSlot(string $key,string $slot,bool $pending=false,?int $due=null,?int $revision=null):bool
    {
        foreach($this->digestSlotRows($key,$slot,$pending) as $old)if(!$this->replaceableDigest($old,$due,$revision))return true;
        return false;
    }
    public function digestAssessments(array $keys):array
    {
        $keys=array_slice(array_values(array_unique($keys)),0,100);if(!$keys)return [];
        $q=$this->db->prepare('SELECT * FROM pra_digest_assessments WHERE record_key IN ('.implode(',',array_fill(0,count($keys),'?')).')');
        $q->execute($keys);return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'record_key');
    }
    public function approve(int $id,string $actor,int $now):void
    {
        $actor=Registry::username($actor);
        $this->write(function()use($id,$actor,$now){
            $r=$this->run($id);
            if($r['kind']!=='critical'||$r['status']!=='previewed')throw new InvalidArgumentException('Complete the critical audience preview first.');
            if($now-(int)$r['updated']>3600)throw new InvalidArgumentException('Audience preview expired; create a fresh campaign.');
            // Approval is explicit, never invoked by scheduled digests.
            // Pending subscribers stay preview-only. Active candidates still
            // require fresh revalidation in the separate authorization step.
            $this->db->prepare("UPDATE pra_runs SET status='authorizing',authorized_by=?,authorized_at=?,updated=?,plan_cursor=0 WHERE id=?")->execute([$actor,$now,$now,$id]);
            $this->event($id,$actor,'critical_planning_authorized',$now);
        });
    }
    public function plans(int $run,int $after=0,int $limit=50):array
    {
        $q=$this->db->prepare('SELECT p.*,COALESCE(s.display_username,s.username,p.record_key) AS username FROM pra_plans p LEFT JOIN subscriptions s ON s.club=? AND s.username=p.record_key WHERE p.run_id=? AND p.id>? ORDER BY p.id LIMIT ?');
        $q->bindValue(1,Registry::CLUB);$q->bindValue(2,$run,PDO::PARAM_INT);$q->bindValue(3,$after,PDO::PARAM_INT);$q->bindValue(4,max(1,min(100,$limit)),PDO::PARAM_INT);$q->execute();
        $rows=$q->fetchAll();foreach($rows as &$row)$row['matches']=json_decode($row['matches'],true,32,JSON_THROW_ON_ERROR);unset($row);return $rows;
    }
    public function campaignNames(int $run):array
    {
        $q=$this->db->prepare('SELECT names FROM pra_campaign_meta WHERE run_id=?');$q->execute([$run]);$v=$q->fetchColumn();
        return $v===false?[]:json_decode($v,true,16,JSON_THROW_ON_ERROR);
    }
    public function campaignDiagnostics(int $run,int $after=0,int $limit=50):array
    {
        $q=$this->db->prepare('SELECT d.*,COALESCE(s.display_username,s.username,d.record_key) AS username,s.revision AS current_revision FROM pra_campaign_diagnostics d LEFT JOIN subscriptions s ON s.club=? AND s.username=d.record_key WHERE d.run_id=? AND d.id>? ORDER BY d.id LIMIT ?');
        $q->bindValue(1,Registry::CLUB);$q->bindValue(2,$run,PDO::PARAM_INT);$q->bindValue(3,$after,PDO::PARAM_INT);$q->bindValue(4,max(1,min(100,$limit)),PDO::PARAM_INT);$q->execute();
        $rows=$q->fetchAll();foreach($rows as &$row)$row['details']=json_decode($row['details'],true,16,JSON_THROW_ON_ERROR);unset($row);return $rows;
    }
    public function plan(int $run,int $id):?array
    {
        $rows=$this->plans($run,max(0,$id-1),1);
        return isset($rows[0])&&(int)$rows[0]['id']===$id?$rows[0]:null;
    }
    public function commitReview(int $run,int $expected,int $cursor,array $updates,bool $done,int $now):bool
    {
        return $this->write(function()use($run,$expected,$cursor,$updates,$done,$now){
            $r=$this->run($run);
            if(!in_array($r['status'],['authorizing','reviewing'],true)||(int)$r['plan_cursor']!==$expected)return false;
            $q=$this->db->prepare("UPDATE pra_plans SET status=?,matches=?,reason=?,updated=? WHERE id=? AND run_id=? AND status IN ('planned','candidate') AND EXISTS(SELECT 1 FROM subscriptions s WHERE s.club=? AND s.username=pra_plans.record_key AND s.revision=pra_plans.revision AND s.status='active' AND s.onboarding=0 AND s.email_cipher IS NOT NULL)");
            // Planning-only cooldown remains unchanged. Live intents use
            // the atomic actual-attempt ledger, not abandoned held/test plans.
            $live=false;
            if($r['kind']==='critical'&&(int)$this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='pra_sender_intents'")->fetchColumn()){
                $i=$this->db->prepare('SELECT 1 FROM pra_sender_intents WHERE run_id=?');$i->execute([$run]);$live=$i->fetchColumn()!==false;
            }
            foreach($updates as $u){
                if(!$live&&$r['kind']==='critical'&&$u['status']==='planned'){
                    $dupes=$this->db->prepare("SELECT matches FROM pra_plans WHERE kind='critical' AND status='planned' AND run_id<>? AND updated>=? AND record_key=(SELECT record_key FROM pra_plans WHERE id=?)");
                    $dupes->execute([$run,$now-86400,$u['id']]);$seen=[];
                    foreach($dupes->fetchAll(PDO::FETCH_COLUMN) as $json)foreach(json_decode($json,true,32,JSON_THROW_ON_ERROR) as $m)$seen[(string)$m['matchId']]=true;
                    $original=$u['matches'];
                    $u['matches']=array_values(array_filter($original,static fn($m)=>!isset($seen[(string)$m['matchId']])));
                    if(!$u['matches']){$u['status']='cancelled';$u['matches']=$original;$u['reason']='Duplicate critical plan within 24 hours';}
                }
                $q->execute([$u['status'],json_encode($u['matches'],JSON_THROW_ON_ERROR),$u['reason'],$now,$u['id'],$run,Registry::CLUB]);
            }
            $state=$done?($r['kind']==='critical'?'authorized':'completed'):$r['status'];
            $this->db->prepare('UPDATE pra_runs SET status=?,plan_cursor=?,updated=? WHERE id=?')->execute([$state,$cursor,$now,$run]);
            if($done)$this->event($run,$r['authorized_by']??$r['actor'],'revalidation_complete',$now);
            return true;
        });
    }
    public function startReview(int $id,string $actor,int $now):void
    {
        $actor=Registry::username($actor);
        $this->write(function()use($id,$actor,$now){
            $r=$this->run($id);if(!in_array($r['status'],['authorized','completed'],true))throw new InvalidArgumentException('Run is not ready for revalidation.');
            $this->db->prepare("UPDATE pra_runs SET status='reviewing',plan_cursor=0,updated=? WHERE id=?")->execute([$now,$id]);
            $this->event($id,$actor,'revalidation_requested',$now);
        });
    }
    public function cancel(int $id,string $actor,int $now,bool $onlyPreview=false):void
    {
        $actor=Registry::username($actor);
        $this->write(function()use($id,$actor,$now,$onlyPreview){
            $r=$this->run($id);
            if($onlyPreview&&($r['kind']!=='critical'||!in_array($r['status'],['building','previewed'],true)))throw new InvalidArgumentException('The earlier preview is no longer editable. No authorized run was cancelled.');
            $this->db->prepare("UPDATE pra_runs SET status='cancelled',updated=? WHERE id=?")->execute([$now,$id]);
            $this->db->prepare("UPDATE pra_plans SET status='cancelled',reason='Administrator cancelled planning run',updated=? WHERE run_id=? AND status IN ('candidate','planned','preview_pending','preview_active')")->execute([$now,$id]);
            $this->event($id,$actor,'cancelled',$now);
        });
    }
    public function counts(int $id):array
    {
        $q=$this->db->prepare('SELECT status,COUNT(*) n FROM pra_plans WHERE run_id=? GROUP BY status');$q->execute([$id]);return array_map('intval',array_column($q->fetchAll(),'n','status'));
    }
    public function recent():array
    {return array_map([self::class,'decode'],$this->db->query('SELECT * FROM pra_runs ORDER BY id DESC LIMIT 20')->fetchAll());}
    public function events(int $id):array
    {$q=$this->db->prepare('SELECT at,actor,kind FROM pra_plan_events WHERE run_id=? ORDER BY id DESC LIMIT 30');$q->execute([$id]);return $q->fetchAll();}
    /** Display-only pagination. Worker keyset batches and retention stay unchanged. */
    public function adminPage(string $list,int $page,?int $run=null):array
    {
        [$table,$select,$join,$where,$params,$order]=match($list){
            'runs'=>['pra_runs','t.*','','',[],'t.id DESC'],
            'critical_runs'=>['pra_runs','t.*',''," WHERE t.kind='critical'",[],'t.id DESC'],
            'digest_runs'=>['pra_runs','t.*',''," WHERE t.kind IN ('digest','digest_preview')",[],'t.id DESC'],
            'digest_runs_actionable'=>['pra_runs','t.*',''," WHERE t.kind IN ('digest','digest_preview') AND (t.kind='digest_preview' OR t.status<>'completed' OR t.deferred>0 OR EXISTS(SELECT 1 FROM pra_plans p WHERE p.run_id=t.id AND p.status<>'empty'))",[],'t.id DESC'],
            'plans'=>['pra_plans','t.*,COALESCE(s.display_username,s.username,t.record_key) AS username',' LEFT JOIN subscriptions s ON s.club=? AND s.username=t.record_key',' WHERE t.run_id=?',[Registry::CLUB,$run],'t.id'],
            'eligible_plans'=>['pra_plans','t.*,COALESCE(s.display_username,s.username,t.record_key) AS username',' LEFT JOIN subscriptions s ON s.club=? AND s.username=t.record_key'," WHERE t.run_id=? AND t.status IN ('candidate','planned')",[Registry::CLUB,$run],"CASE WHEN t.record_key='@pid:97178750' THEN 0 ELSE 1 END,t.id"],
            'other_plans'=>['pra_plans','t.*,COALESCE(s.display_username,s.username,t.record_key) AS username',' LEFT JOIN subscriptions s ON s.club=? AND s.username=t.record_key'," WHERE t.run_id=? AND t.status NOT IN ('candidate','planned')",[Registry::CLUB,$run],'t.id'],
            'diagnostics'=>['pra_campaign_diagnostics','t.*,COALESCE(s.display_username,s.username,t.record_key) AS username,s.revision AS current_revision',' LEFT JOIN subscriptions s ON s.club=? AND s.username=t.record_key',' WHERE t.run_id=?',[Registry::CLUB,$run],'t.id'],
            'events'=>['pra_plan_events','t.at,t.actor,t.kind','',' WHERE t.run_id=?',[$run],'t.id DESC'],
            default=>throw new InvalidArgumentException('Unknown planning list.')
        };
        $count=$this->db->prepare('SELECT COUNT(*) FROM '.$table.' t'.$where);
        $count->execute(in_array($list,['runs','critical_runs','digest_runs','digest_runs_actionable'],true)?[]:[$run]);$total=(int)$count->fetchColumn();
        $page=max(1,min(max(1,(int)ceil($total/10)),$page));
        $q=$this->db->prepare('SELECT '.$select.' FROM '.$table.' t'.$join.$where.' ORDER BY '.$order.' LIMIT 10 OFFSET ?');
        $i=1;foreach($params as $p)$q->bindValue($i++,$p,is_int($p)?PDO::PARAM_INT:PDO::PARAM_STR);
        $q->bindValue($i,($page-1)*10,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll();
        if(in_array($list,['runs','critical_runs','digest_runs','digest_runs_actionable'],true))$rows=array_map([self::class,'decode'],$rows);
        if(in_array($list,['plans','eligible_plans','other_plans','diagnostics'],true)){
            $field=$list==='diagnostics'?'details':'matches';
            foreach($rows as &$row)$row[$field]=json_decode($row[$field],true,32,JSON_THROW_ON_ERROR);
            unset($row);
        }
        return ['rows'=>$rows,'total'=>$total,'page'=>$page,'size'=>10];
    }
    // Expire old planning-only data, never subscription or consent history.
    public function maintain(int $now):void
    {
        $this->write(function()use($now){
            $this->db->prepare("UPDATE pra_runs SET status='cancelled',updated=? WHERE id IN (SELECT id FROM pra_runs WHERE updated<? AND status IN ('building','authorizing','reviewing') LIMIT 20)")->execute([$now,$now-86400]);
            $this->db->prepare("UPDATE pra_plans SET status='cancelled',reason='Planning record expired',updated=? WHERE id IN (SELECT p.id FROM pra_plans p JOIN pra_runs r ON r.id=p.run_id WHERE (p.created<? OR r.status='cancelled') AND p.status IN ('candidate','planned','preview_pending','preview_active') LIMIT 100)")->execute([$now,$now-7*86400]);
            if($this->db->query("SELECT 1 FROM sqlite_master WHERE name='pra_perf_samples'")->fetchColumn())$this->db->prepare('DELETE FROM pra_perf_samples WHERE id IN (SELECT id FROM pra_perf_samples WHERE at<? ORDER BY at LIMIT 500)')->execute([$now-90*86400]);
            $this->db->prepare('DELETE FROM pra_digest_assessments WHERE record_key IN (SELECT record_key FROM pra_digest_assessments WHERE assessed_at<? LIMIT 100)')->execute([$now-90*86400]);
            // Retain a bounded 90-day planning history, preserving dedupe for
            // all live schedule slots and never deleting an unfinished run.
            $this->db->prepare("DELETE FROM pra_plans WHERE id IN (SELECT p.id FROM pra_plans p JOIN pra_runs r ON r.id=p.run_id WHERE r.updated<? AND r.status IN ('completed','previewed','authorized','cancelled') LIMIT 100)")->execute([$now-90*86400]);
            $this->db->prepare("DELETE FROM pra_plan_events WHERE id IN (SELECT id FROM pra_plan_events WHERE at<? LIMIT 100)")->execute([$now-90*86400]);
            $this->db->prepare("DELETE FROM pra_campaign_diagnostics WHERE id IN (SELECT d.id FROM pra_campaign_diagnostics d JOIN pra_runs r ON r.id=d.run_id WHERE r.updated<? AND r.status IN ('completed','previewed','authorized','cancelled') LIMIT 100)")->execute([$now-90*86400]);
            $this->db->prepare("DELETE FROM pra_runs WHERE id IN (SELECT id FROM pra_runs WHERE updated<? AND status IN ('completed','previewed','authorized','cancelled') AND NOT EXISTS(SELECT 1 FROM pra_plans p WHERE p.run_id=pra_runs.id) AND NOT EXISTS(SELECT 1 FROM pra_campaign_diagnostics d WHERE d.run_id=pra_runs.id) LIMIT 20)")->execute([$now-90*86400]);
        });
    }
}
