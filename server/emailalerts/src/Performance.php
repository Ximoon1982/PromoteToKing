<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
/** Privacy-minimal, best-effort monotonic timing samples. No addresses, match
 * content, subscriber identifiers or changes to transport authority. */
final class Performance
{
    private const LIMIT=1000000;
    public const LABELS=['planning_run_ms'=>'Planning run (active execution)','planning_slice_ms'=>'Planning slice','planning_rate'=>'Subscribers checked / second','eligibility_ms'=>'Eligibility assessment','generation_ms'=>'Email generation incl. image preparation','smtp_ms'=>'Recruitment SMTP incl. final revalidation','verification_smtp_ms'=>'Verification SMTP incl. final checks','queue_ms'=>'Plan completion to processing','latency_ms'=>'Digest due to SMTP acceptance'];
    public function __construct(private PDO $db)
    {
        if(!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_perf_samples'")->fetchColumn()){
            $db->exec("CREATE TABLE IF NOT EXISTS pra_perf_samples(id INTEGER PRIMARY KEY AUTOINCREMENT,at INTEGER NOT NULL,metric TEXT NOT NULL,value REAL NOT NULL,run_id INTEGER NOT NULL DEFAULT 0);
                CREATE INDEX IF NOT EXISTS pra_perf_metric_at ON pra_perf_samples(metric,at);
                CREATE INDEX IF NOT EXISTS pra_perf_run ON pra_perf_samples(run_id,metric);
                CREATE INDEX IF NOT EXISTS pra_perf_age ON pra_perf_samples(at)");
        }
    }
    public function record(array $samples,int $now,int $run=0):void
    {
        if(!$samples)return;
        $old=(int)$this->db->query('PRAGMA busy_timeout')->fetchColumn();
        $this->db->exec('PRAGMA busy_timeout=100');
        try{
            $this->db->exec('BEGIN IMMEDIATE');
            try{
                $q=$this->db->prepare('INSERT INTO pra_perf_samples(at,metric,value,run_id) VALUES(?,?,?,?)');
                foreach(array_slice($samples,0,110) as [$metric,$value]){
                    if(!isset(self::LABELS[$metric])&&!in_array($metric,['digest_accepted','critical_accepted','verification_accepted'],true))continue;
                    if(is_numeric($value)&&is_finite((float)$value)&&$value>=0)$q->execute([$now,$metric,(float)$value,$run]);
                }
                $this->db->prepare('DELETE FROM pra_perf_samples WHERE id IN (SELECT id FROM pra_perf_samples WHERE at<? ORDER BY at LIMIT 500)')->execute([$now-90*86400]);
                $this->db->exec('DELETE FROM pra_perf_samples WHERE id<=(SELECT MAX(id)-'.self::LIMIT.' FROM pra_perf_samples)');
                $this->db->exec('COMMIT');
            }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
        }finally{$this->db->exec('PRAGMA busy_timeout='.$old);}
    }
    public function planning(int $run,int $started,int $checked,bool $done,array $eligibility,int $now):void
    {
        $ms=max(.001,(hrtime(true)-$started)/1e6);
        $samples=[['planning_slice_ms',$ms]];
        if($checked)$samples[]=['planning_rate',$checked*1000/$ms];
        foreach($eligibility as $value)$samples[]=['eligibility_ms',$value];
        if($done){
            $q=$this->db->prepare("SELECT COALESCE(SUM(value),0) FROM pra_perf_samples WHERE run_id=? AND metric='planning_slice_ms'");
            $q->execute([$run]);$samples[]=['planning_run_ms',$ms+(float)$q->fetchColumn()];
        }
        $this->record($samples,$now,$run);
    }
    public function summary(int $now,int $days):array
    {
        $days=in_array($days,[1,7,30,90],true)?$days:7;$since=$now-$days*86400;
        $stats=[];$q=$this->db->prepare('SELECT metric,COUNT(*) n,AVG(value) avg,MAX(value) maximum FROM pra_perf_samples WHERE at>=? AND at<=? GROUP BY metric');$q->execute([$since,$now]);
        $latest=$this->db->prepare('SELECT value FROM pra_perf_samples WHERE metric=? AND at>=? AND at<=? ORDER BY at DESC,id DESC LIMIT 1');
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            $n=(int)$r['n'];$latest->execute([$r['metric'],$since,$now]);$r['latest']=(float)$latest->fetchColumn();$r['p95']=null;
            if($n>=20&&$n<=10000&&isset(self::LABELS[$r['metric']])){
                $p=$this->db->prepare('SELECT value FROM pra_perf_samples WHERE metric=? AND at>=? AND at<=? ORDER BY value LIMIT 1 OFFSET '.(int)max(0,ceil($n*.95)-1));$p->execute([$r['metric'],$since,$now]);$r['p95']=(float)$p->fetchColumn();
            }
            $stats[$r['metric']]=$r;
        }
        $q=$this->db->prepare('SELECT metric,CAST(at/86400 AS INTEGER)*86400 AS day,COUNT(*) n,AVG(value) avg FROM pra_perf_samples WHERE at>=? AND at<=? GROUP BY metric,day ORDER BY day');$q->execute([$since,$now]);
        return ['stats'=>$stats,'days'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }
}
