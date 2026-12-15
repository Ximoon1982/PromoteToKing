<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use InvalidArgumentException;

/** Private held queue. This increment has no claim, release or SMTP path. */
final class DeliveryStore
{
    public function __construct(private PDO $db)
    {
        $ready=(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('pra_delivery_queue','pra_unsubscribe_tokens','pra_delivery_subscription_changed','pra_delivery_plan_changed','pra_delivery_plan_deleted','pra_delivery_run_changed','pra_unsubscribe_address_changed','pra_unsubscribe_subscription_deleted')")->fetchColumn()===8;
        if($ready)return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_delivery_queue (
                plan_id INTEGER PRIMARY KEY,run_id INTEGER NOT NULL,record_key TEXT NOT NULL,revision INTEGER NOT NULL,kind TEXT NOT NULL CHECK(kind IN ('digest','critical')),
                state TEXT NOT NULL CHECK(state IN ('held','cancelled','expired')),created INTEGER NOT NULL,expires INTEGER NOT NULL,updated INTEGER NOT NULL,actor TEXT NOT NULL,reason TEXT NOT NULL DEFAULT '');
                CREATE INDEX IF NOT EXISTS pra_delivery_run ON pra_delivery_queue(run_id,state);
                CREATE INDEX IF NOT EXISTS pra_delivery_recipient ON pra_delivery_queue(record_key,state);
                CREATE INDEX IF NOT EXISTS pra_delivery_expiry ON pra_delivery_queue(state,expires);
                CREATE TABLE IF NOT EXISTS pra_unsubscribe_tokens (record_key TEXT PRIMARY KEY,token_hash TEXT NOT NULL UNIQUE);
                CREATE TRIGGER IF NOT EXISTS pra_delivery_subscription_changed AFTER UPDATE ON subscriptions
                WHEN NEW.revision<>OLD.revision OR NEW.status<>OLD.status OR NEW.email_cipher IS NOT OLD.email_cipher OR NEW.username<>OLD.username OR NEW.onboarding<>OLD.onboarding
                BEGIN UPDATE pra_delivery_queue SET state='cancelled',reason='Subscription changed',updated=CAST(strftime('%s','now') AS INTEGER) WHERE record_key=OLD.username AND state='held'; END;
                CREATE TRIGGER IF NOT EXISTS pra_delivery_plan_changed AFTER UPDATE ON pra_plans
                WHEN NEW.status<>'planned' OR NEW.matches<>OLD.matches OR NEW.revision<>OLD.revision OR NEW.record_key<>OLD.record_key OR NEW.due<>OLD.due
                BEGIN UPDATE pra_delivery_queue SET state='cancelled',reason='Plan changed',updated=CAST(strftime('%s','now') AS INTEGER) WHERE plan_id=OLD.id AND state='held'; END;
                CREATE TRIGGER IF NOT EXISTS pra_delivery_plan_deleted AFTER DELETE ON pra_plans
                BEGIN UPDATE pra_delivery_queue SET state='cancelled',reason='Plan removed',updated=CAST(strftime('%s','now') AS INTEGER) WHERE plan_id=OLD.id AND state='held'; END;
                CREATE TRIGGER IF NOT EXISTS pra_delivery_run_changed AFTER UPDATE ON pra_runs
                WHEN NEW.status<>OLD.status OR NEW.authorized_at IS NOT OLD.authorized_at OR NEW.message<>OLD.message OR NEW.selection<>OLD.selection
                BEGIN UPDATE pra_delivery_queue SET state='cancelled',reason='Planning run changed',updated=CAST(strftime('%s','now') AS INTEGER) WHERE run_id=OLD.id AND state='held'; END;
                CREATE TRIGGER IF NOT EXISTS pra_unsubscribe_address_changed AFTER UPDATE ON subscriptions
                WHEN NEW.email_cipher IS NOT OLD.email_cipher OR NEW.username<>OLD.username OR NEW.status='unsubscribed'
                BEGIN DELETE FROM pra_unsubscribe_tokens WHERE record_key=OLD.username; END;
                CREATE TRIGGER IF NOT EXISTS pra_unsubscribe_subscription_deleted AFTER DELETE ON subscriptions
                BEGIN DELETE FROM pra_unsubscribe_tokens WHERE record_key=OLD.username;
                UPDATE pra_delivery_queue SET state='cancelled',reason='Subscription removed',updated=CAST(strftime('%s','now') AS INTEGER) WHERE record_key=OLD.username AND state='held'; END;");
        });
    }
    private function write(callable $fn):mixed
    {
        $old=umask(0077);
        try{$this->db->exec('BEGIN IMMEDIATE');try{$v=$fn();$this->db->exec('COMMIT');return $v;}catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}}finally{umask($old);}
    }
    /** Only explicit admin staging of a finalized, current run. Never preview plans.
     * At most 50 new entries per request. No copied messages, addresses or tokens. */
    public function stageRun(int $run,string $actor,int $now):int
    {
        $actor=Registry::username($actor);
        return $this->write(function()use($run,$actor,$now){
            $q=$this->db->prepare('SELECT kind,status,authorized_by,authorized_at FROM pra_runs WHERE id=?');$q->execute([$run]);$r=$q->fetch();
            $critical=($r['kind']??'')==='critical';
            if(!$critical&&(int)$this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='pra_sender_modes'")->fetchColumn()&&$this->db->query("SELECT mode FROM pra_sender_modes WHERE kind='digest'")->fetchColumn()!=='paused')throw new InvalidArgumentException('Pause live digest delivery before staging a held digest run.');
            if((int)$this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='pra_sender_intents'")->fetchColumn()){
                $live=$this->db->prepare('SELECT 1 FROM pra_sender_intents WHERE run_id=? UNION ALL SELECT 1 FROM pra_sender_jobs WHERE run_id=? LIMIT 1');$live->execute([$run,$run]);
                if($live->fetchColumn()!==false)throw new InvalidArgumentException('This run has live delivery history. It cannot be staged in the held queue.');
            }
            if(!$r)throw new InvalidArgumentException('Planning run #'.$run.' does not exist.');
            if($critical){
                if($r['status']!=='authorized'||$r['authorized_by']===null)throw new InvalidArgumentException('Critical run #'.$run.' is not authorized. Preview and authorize the audience first.');
                if((int)$r['authorized_at']<=$now-3600||(int)$r['authorized_at']>$now)throw new InvalidArgumentException('Authorization for critical run #'.$run.' is no longer current. Create and authorize a fresh preview.');
            }elseif($r['kind']!=='digest'||$r['status']!=='completed')throw new InvalidArgumentException('Run #'.$run.' is not a completed scheduled digest. Preview runs cannot be staged.');
            $q=$this->db->prepare("SELECT p.id,p.record_key,p.revision,p.created,p.due,p.matches FROM pra_plans p JOIN subscriptions s ON s.club=? AND s.username=p.record_key AND s.revision=p.revision WHERE p.run_id=? AND p.kind=? AND p.status='planned' AND p.matches<>'[]' AND p.due<=? AND p.due>? AND p.created<=? AND p.created>? AND s.status='active' AND s.onboarding=0 AND s.player_id IS NOT NULL AND s.email_cipher IS NOT NULL AND s.consent_version IS NOT NULL AND NOT EXISTS(SELECT 1 FROM pra_delivery_queue d WHERE d.plan_id=p.id) ORDER BY p.id LIMIT 50");
            $q->execute([Registry::CLUB,$run,$r['kind'],$now,$now-86400,$now,$now-86400]);$rows=$q->fetchAll();
            $insert=$this->db->prepare("INSERT OR IGNORE INTO pra_delivery_queue(plan_id,run_id,record_key,revision,kind,state,created,expires,updated,actor) VALUES(?,?,?,?,?,'held',?,?,?,?)");$n=0;
            foreach($rows as $p){
                $matches=json_decode($p['matches'],true,32,JSON_THROW_ON_ERROR);
                if(!is_array($matches)||!array_is_list($matches)||!$matches)continue;
                $expires=min((int)$p['created']+86400,(int)$p['due']+86400,$critical?(int)$r['authorized_at']+3600:PHP_INT_MAX);
                if($expires<=$now)continue;
                $insert->execute([(int)$p['id'],$run,$p['record_key'],(int)$p['revision'],$r['kind'],$now,$expires,$now,$actor]);$n+=$insert->rowCount();
            }
            $this->sweep($now);return $n;
        });
    }
    private function sweep(int $now):void
    {
        $this->db->prepare("UPDATE pra_delivery_queue SET state='expired',reason='Staging window expired',updated=? WHERE plan_id IN (SELECT plan_id FROM pra_delivery_queue WHERE state='held' AND expires<=? LIMIT 100)")->execute([$now,$now]);
        $this->db->prepare("DELETE FROM pra_delivery_queue WHERE plan_id IN (SELECT plan_id FROM pra_delivery_queue WHERE state<>'held' AND updated<? LIMIT 100)")->execute([$now-90*86400]);
    }
    public function cancelRun(int $run,string $actor,int $now):int
    {
        $actor=Registry::username($actor);
        return $this->write(function()use($run,$actor,$now){
            $this->sweep($now);$q=$this->db->prepare("UPDATE pra_delivery_queue SET state='cancelled',reason=?,updated=? WHERE run_id=? AND state='held'");$q->execute(['Staging cancelled by '.$actor,$now,$run]);return $q->rowCount();
        });
    }
    public function counts(int $now):array
    {
        $q=$this->db->prepare("SELECT CASE WHEN state='held' AND expires<=? THEN 'expired' ELSE state END AS effective_state,COUNT(*) n FROM pra_delivery_queue GROUP BY effective_state");$q->execute([$now]);return array_replace(['held'=>0,'cancelled'=>0,'expired'=>0],array_map('intval',array_column($q->fetchAll(),'n','effective_state')));
    }
    public function page(int $page,int $now):array
    {
        $total=(int)$this->db->query('SELECT COUNT(*) FROM pra_delivery_queue')->fetchColumn();$page=max(1,min(max(1,(int)ceil($total/10)),$page));
        $q=$this->db->prepare("SELECT d.plan_id,d.run_id,d.kind,d.created,d.expires,d.updated,d.actor,COALESCE(s.display_username,s.username,d.record_key) AS username,CASE WHEN d.state='held' AND d.expires<=? THEN 'expired' ELSE d.state END AS state,d.reason FROM pra_delivery_queue d LEFT JOIN subscriptions s ON s.club=? AND s.username=d.record_key ORDER BY d.created DESC,d.plan_id DESC LIMIT 10 OFFSET ?");
        $q->bindValue(1,$now,PDO::PARAM_INT);$q->bindValue(2,Registry::CLUB);$q->bindValue(3,($page-1)*10,PDO::PARAM_INT);$q->execute();return ['rows'=>$q->fetchAll(),'total'=>$total,'page'=>$page,'size'=>10];
    }
}
